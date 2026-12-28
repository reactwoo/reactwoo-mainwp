<?php
/**
 * Support-minute reservations for approved remediation quotes.
 *
 * A reservation holds minutes for one quote (quote_uid) on one website
 * until the work is done. It never touches the existing balance arithmetic:
 *
 * - reserve: under a per-customer lock, checks what is still free for that
 *   website (included minutes only for the plan's own website, plus packs
 *   bought for that website, minus every other active reservation on the
 *   same website) and records a reservation. Idempotent on quote_uid.
 * - settle: writes ordinary `usage` rows through the existing spending path
 *   (RW_Support_Balance::usage_for_site), capped at the reserved minutes
 *   unless more were re-approved, and tags them with reservation_id. A
 *   settlement interrupted after the usage rows were written is finished on
 *   retry without spending twice.
 * - release: frees the minutes (declined, cancelled, superseded).
 * - A reservation past expires_at is no longer counted and cannot be
 *   settled; expire() marks such rows.
 *
 * Not registered with any hook and not reachable from requests. Callers
 * pass facts they have verified themselves (owner, plan, website, period).
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rw-support-balance.php';

/**
 * Reservation, settlement and release of support minutes.
 */
final class RW_Support_Reservations {

	const LOCK_TIMEOUT = 5;
	const MAX_MINUTES  = 100000;
	const UID_RE       = '/^[a-z0-9][a-z0-9:._-]{7,63}$/';

	/**
	 * Minutes still free for one website.
	 *
	 * @param array<int,array<string,mixed>> $rows        Complete customer ledger.
	 * @param string                         $host        Website.
	 * @param string                         $plan_host   Plan website ('' when none).
	 * @param int                            $subscription_id Plan.
	 * @param string                         $now         Ledger-local datetime.
	 * @param int                            $reserved    Minutes held by other active reservations on this website.
	 * @return array{included:int,purchased:int,reserved:int,free:int}
	 */
	public static function free_minutes( array $rows, $host, $plan_host, $subscription_id, $now, $reserved ) {
		$host     = RW_Support_Sites::host_key( $host );
		$included = 0;
		if ( '' !== $host && '' !== (string) $plan_host && RW_Support_Sites::hosts_match( $host, (string) $plan_host ) ) {
			$plan_rows = array_values(
				array_filter(
					$rows,
					static function ( $r ) use ( $subscription_id ) {
						return (string) ( isset( $r['subscription_id'] ) ? $r['subscription_id'] : '' ) === (string) $subscription_id;
					}
				)
			);
			$included  = max( 0, (int) RW_Support_Balance::included_remainder( $plan_rows, $now ) );
		}
		$purchased = '' === $host ? 0 : max( 0, (int) RW_Support_Balance::purchased_remainder_for_host( $rows, $now, $host ) );
		$reserved  = max( 0, (int) $reserved );

		return array(
			'included'  => $included,
			'purchased' => $purchased,
			'reserved'  => $reserved,
			'free'      => max( 0, $included + $purchased - $reserved ),
		);
	}

	/**
	 * Hold minutes for a quote.
	 *
	 * @param array<string,mixed> $scope  user_id, subscription_id, managed_site_id, host, plan_host (verified by the caller).
	 * @param string              $quote_uid Quote identity (unique per quote version).
	 * @param int                 $minutes   Approved estimate.
	 * @param string              $expires_at Ledger-local datetime the hold lapses.
	 * @param int                 $actor     User who approved.
	 * @param string              $now       Ledger-local datetime.
	 * @return array{ok:bool,state:string,reservation_id:int,free:int,shortfall:int}
	 */
	public static function reserve( array $scope, $quote_uid, $minutes, $expires_at, $actor, $now ) {
		$out = array( 'ok' => false, 'state' => 'invalid', 'reservation_id' => 0, 'free' => 0, 'shortfall' => 0 );
		if ( ! self::valid_uid( $quote_uid ) || ! is_int( $minutes ) || $minutes <= 0 || $minutes > self::MAX_MINUTES || ! self::valid_time( $expires_at ) || ! self::valid_time( $now ) || strtotime( $expires_at ) <= strtotime( $now ) ) {
			return $out;
		}
		$user = isset( $scope['user_id'] ) ? (int) $scope['user_id'] : 0;
		$site = isset( $scope['managed_site_id'] ) ? (int) $scope['managed_site_id'] : 0;
		$sub  = isset( $scope['subscription_id'] ) ? (int) $scope['subscription_id'] : 0;
		$host = RW_Support_Sites::host_key( isset( $scope['host'] ) ? (string) $scope['host'] : '' );
		if ( $user <= 0 || $site <= 0 || '' === $host ) {
			return $out;
		}

		$existing = self::get( $quote_uid );
		if ( null !== $existing ) {
			return self::same_request( $existing, $user, $site, $host, $minutes )
				? array( 'ok' => 'reserved' === $existing['status'], 'state' => 'reserved' === $existing['status'] ? 'already_reserved' : 'closed_' . $existing['status'], 'reservation_id' => (int) $existing['id'], 'free' => 0, 'shortfall' => 0 )
				: array_merge( $out, array( 'state' => 'conflict' ) );
		}

		if ( ! self::lock( $user ) ) {
			return array_merge( $out, array( 'state' => 'busy' ) );
		}
		try {
			// Re-check inside the lock: another request may have won the race.
			$existing = self::get( $quote_uid );
			if ( null !== $existing ) {
				return self::same_request( $existing, $user, $site, $host, $minutes )
					? array( 'ok' => 'reserved' === $existing['status'], 'state' => 'already_reserved', 'reservation_id' => (int) $existing['id'], 'free' => 0, 'shortfall' => 0 )
					: array_merge( $out, array( 'state' => 'conflict' ) );
			}
			$rows = RW_Support_Ledger::rows_for_user( $user );
			if ( ! is_array( $rows ) ) {
				return array_merge( $out, array( 'state' => 'ledger_unavailable' ) );
			}
			$free = self::free_minutes( $rows, $host, isset( $scope['plan_host'] ) ? (string) $scope['plan_host'] : '', $sub, $now, self::reserved_on( $user, $host, $now ) );
			if ( $free['free'] < $minutes ) {
				return array( 'ok' => false, 'state' => 'insufficient', 'reservation_id' => 0, 'free' => $free['free'], 'shortfall' => $minutes - $free['free'] );
			}
			global $wpdb;
			$ok = $wpdb->insert(
				RW_DB::table( 'support_reservations' ),
				array(
					'quote_uid'       => (string) $quote_uid,
					'user_id'         => $user,
					'subscription_id' => $sub,
					'managed_site_id' => $site,
					'service_host'    => $host,
					'minutes'         => $minutes,
					'status'          => 'reserved',
					'expires_at'      => (string) $expires_at,
					'created_at'      => (string) $now,
					'created_by'      => (int) $actor,
				),
				array( '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%d' )
			);
			if ( ! $ok ) {
				// The unique key on quote_uid lost a race outside this lock.
				return array_merge( $out, array( 'state' => 'conflict' ) );
			}
			$id = (int) $wpdb->insert_id;
			self::audit( 'support_minutes_reserved', array( 'reservation_id' => $id, 'managed_site_id' => $site, 'minutes' => $minutes ) );

			return array( 'ok' => true, 'state' => 'reserved', 'reservation_id' => $id, 'free' => $free['free'] - $minutes, 'shortfall' => 0 );
		} finally {
			self::unlock( $user );
		}
	}

	/**
	 * Spend the minutes actually used. Capped at the reservation unless a
	 * higher figure was re-approved ($approved_minutes).
	 *
	 * @param string               $quote_uid        Quote.
	 * @param int                  $actual           Minutes used.
	 * @param array<string,string> $period           Current service period (RW_Support_Balance::period_containing).
	 * @param string               $plan_host        Plan website ('' when none).
	 * @param int                  $actor            Operator.
	 * @param string               $now              Ledger-local datetime.
	 * @param int                  $approved_minutes Re-approved ceiling, 0 for the reservation.
	 * @return array{ok:bool,state:string,settled:int,unallocated:int}
	 */
	public static function settle( $quote_uid, $actual, array $period, $plan_host, $actor, $now, $approved_minutes = 0 ) {
		$out = array( 'ok' => false, 'state' => 'invalid', 'settled' => 0, 'unallocated' => 0 );
		if ( ! self::valid_uid( $quote_uid ) || ! is_int( $actual ) || $actual < 0 || $actual > self::MAX_MINUTES || ! self::valid_time( $now ) ) {
			return $out;
		}
		$res = self::get( $quote_uid );
		if ( null === $res ) {
			return array_merge( $out, array( 'state' => 'not_found' ) );
		}
		if ( 'settled' === $res['status'] ) {
			return array( 'ok' => true, 'state' => 'already_settled', 'settled' => (int) $res['settled_minutes'], 'unallocated' => (int) $res['unallocated_minutes'] );
		}
		$user = (int) $res['user_id'];
		if ( ! self::lock( $user ) ) {
			return array_merge( $out, array( 'state' => 'busy' ) );
		}
		try {
			$res = self::get( $quote_uid );
			if ( 'settled' === $res['status'] ) {
				return array( 'ok' => true, 'state' => 'already_settled', 'settled' => (int) $res['settled_minutes'], 'unallocated' => (int) $res['unallocated_minutes'] );
			}
			if ( 'reserved' !== $res['status'] ) {
				return array_merge( $out, array( 'state' => 'closed_' . $res['status'] ) );
			}
			$id      = (int) $res['id'];
			$written = self::spent_for( $id );
			if ( null === $written ) {
				// Not interrupted: check expiry and cap, then spend.
				if ( strtotime( (string) $res['expires_at'] ) <= strtotime( (string) $now ) ) {
					return array_merge( $out, array( 'state' => 'expired' ) );
				}
				$ceiling = max( (int) $res['minutes'], (int) $approved_minutes );
				if ( $actual > $ceiling ) {
					return array_merge( $out, array( 'state' => 'exceeds_approval' ) );
				}
				$rows   = RW_Support_Ledger::rows_for_user( $user );
				$result = RW_Support_Balance::usage_for_site( is_array( $rows ) ? $rows : array(), $actual, $period, $now, (string) $res['service_host'], (string) $plan_host );
				foreach ( $result['slices'] as $slice ) {
					$slice['reservation_id']  = $id;
					$slice['managed_site_id'] = (int) $res['managed_site_id'];
					RW_Support_Ledger::append( $user, (int) $res['subscription_id'], $slice, (int) $actor );
				}
				$spent       = $actual - (int) $result['unallocated'];
				$unallocated = (int) $result['unallocated'];
			} else {
				// Interrupted after the usage rows were written: finish, never spend twice.
				$spent       = $written;
				$unallocated = max( 0, $actual - $written );
			}
			$closing = array( 'settled_minutes' => $spent, 'unallocated_minutes' => $unallocated );
			// The usage is written, so settle it. expire() can only have marked
			// it in the moment before the rows were written; that marker gives
			// way to the settlement. Any other change is a conflict (QA R1).
			if ( ! self::close( $id, 'settled', (int) $actor, (string) $now, $closing ) && ! self::close( $id, 'settled', (int) $actor, (string) $now, $closing, 'expired' ) ) {
				$now_res = self::get( $quote_uid );
				self::audit( 'support_minutes_settle_conflict', array( 'reservation_id' => $id, 'managed_site_id' => (int) $res['managed_site_id'], 'minutes' => $spent, 'status' => null === $now_res ? 'missing' : (string) $now_res['status'] ) );

				return array( 'ok' => false, 'state' => 'conflict', 'settled' => $spent, 'unallocated' => $unallocated );
			}
			self::audit( 'support_minutes_settled', array( 'reservation_id' => $id, 'managed_site_id' => (int) $res['managed_site_id'], 'minutes' => $spent, 'unallocated' => $unallocated ) );

			return array( 'ok' => true, 'state' => $unallocated > 0 ? 'settled_short' : 'settled', 'settled' => $spent, 'unallocated' => $unallocated );
		} finally {
			self::unlock( $user );
		}
	}

	/**
	 * Free the minutes without spending them.
	 *
	 * @param string $quote_uid Quote.
	 * @param string $reason    declined, cancelled, superseded, operator.
	 * @param int    $actor     User.
	 * @param string $now       Ledger-local datetime.
	 * @return array{ok:bool,state:string}
	 */
	public static function release( $quote_uid, $reason, $actor, $now ) {
		if ( ! self::valid_uid( $quote_uid ) || ! in_array( $reason, array( 'declined', 'cancelled', 'superseded', 'operator' ), true ) ) {
			return array( 'ok' => false, 'state' => 'invalid' );
		}
		$res = self::get( $quote_uid );
		if ( null === $res ) {
			return array( 'ok' => false, 'state' => 'not_found' );
		}
		if ( 'released' === $res['status'] ) {
			return array( 'ok' => true, 'state' => 'already_released' );
		}
		$user = (int) $res['user_id'];
		// Same per-customer lock as settle(), so a release cannot land in the
		// middle of a settlement that is writing usage (QA R1).
		if ( ! self::lock( $user ) ) {
			return array( 'ok' => false, 'state' => 'busy' );
		}
		try {
			$res = self::get( $quote_uid );
			if ( null === $res ) {
				return array( 'ok' => false, 'state' => 'not_found' );
			}
			if ( 'released' === $res['status'] ) {
				return array( 'ok' => true, 'state' => 'already_released' );
			}
			if ( 'reserved' !== $res['status'] ) {
				return array( 'ok' => false, 'state' => 'closed_' . $res['status'] );
			}
			if ( null !== self::spent_for( (int) $res['id'] ) ) {
				// Usage was written by an interrupted settlement: finish that instead.
				return array( 'ok' => false, 'state' => 'settlement_pending' );
			}
			if ( ! self::close( (int) $res['id'], 'released', (int) $actor, (string) $now, array( 'release_reason' => $reason ) ) ) {
				return array( 'ok' => false, 'state' => 'changed' );
			}
			self::audit( 'support_minutes_released', array( 'reservation_id' => (int) $res['id'], 'managed_site_id' => (int) $res['managed_site_id'], 'reason' => $reason ) );

			return array( 'ok' => true, 'state' => 'released' );
		} finally {
			self::unlock( $user );
		}
	}

	/**
	 * Mark lapsed reservations. They already stop counting at expires_at;
	 * this only makes the state visible. Interrupted settlements are left
	 * for settle() to finish.
	 *
	 * @param string $now Ledger-local datetime.
	 * @return int
	 */
	public static function expire( $now ) {
		global $wpdb;
		$t = RW_DB::table( 'support_reservations' );
		$l = RW_DB::table( 'support_ledger' );

		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'expired', closed_at = %s WHERE status = 'reserved' AND expires_at <= %s AND id NOT IN ( SELECT reservation_id FROM {$l} WHERE reservation_id IS NOT NULL )", $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own tables.
	}

	/**
	 * @param string $quote_uid Quote.
	 * @return array<string,mixed>|null
	 */
	public static function get( $quote_uid ) {
		global $wpdb;
		$t   = RW_DB::table( 'support_reservations' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE quote_uid = %s", (string) $quote_uid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Minutes held on one website by active reservations.
	 *
	 * @param int    $user_id Customer.
	 * @param string $host    Website.
	 * @param string $now     Ledger-local datetime.
	 * @return int
	 */
	public static function reserved_on( $user_id, $host, $now ) {
		global $wpdb;
		$t = RW_DB::table( 'support_reservations' );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(minutes), 0) FROM {$t} WHERE user_id = %d AND service_host = %s AND status = 'reserved' AND expires_at > %s", (int) $user_id, RW_Support_Sites::host_key( $host ), (string) $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	// ----- Internals --------------------------------------------------

	/**
	 * Minutes already written for a reservation, or null when none.
	 *
	 * @param int $id Reservation.
	 * @return int|null
	 */
	private static function spent_for( $id ) {
		global $wpdb;
		$l = RW_DB::table( 'support_ledger' );
		$n = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(minutes_delta), 0) AS m FROM {$l} WHERE reservation_id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.

		return is_array( $n ) && (int) $n['n'] > 0 ? 0 - (int) $n['m'] : null;
	}

	/**
	 * Conditional close: only a reservation still in $from changes.
	 *
	 * @param int                 $id     Reservation.
	 * @param string              $status settled, released.
	 * @param int                 $actor  User.
	 * @param string              $now    Datetime.
	 * @param array<string,mixed> $extra  Columns.
	 * @param string              $from   Required current status.
	 * @return bool
	 */
	private static function close( $id, $status, $actor, $now, array $extra, $from = 'reserved' ) {
		global $wpdb;
		$fields = array_merge( array( 'status' => $status, 'closed_at' => $now, 'closed_by' => $actor ), $extra );

		return 1 === (int) $wpdb->update( RW_DB::table( 'support_reservations' ), $fields, array( 'id' => (int) $id, 'status' => (string) $from ) );
	}

	/**
	 * @param array<string,mixed> $res     Stored reservation.
	 * @param int                 $user    Customer.
	 * @param int                 $site    Website.
	 * @param string              $host    Host.
	 * @param int                 $minutes Minutes.
	 * @return bool
	 */
	private static function same_request( array $res, $user, $site, $host, $minutes ) {
		return (int) $res['user_id'] === $user && (int) $res['managed_site_id'] === $site && (string) $res['service_host'] === $host && (int) $res['minutes'] === $minutes;
	}

	/**
	 * Per-customer lock so two approvals cannot both take the last minutes.
	 * MySQL GET_LOCK; tests replace it with the rw_support_reservation_lock filter.
	 *
	 * @param int $user_id Customer.
	 * @return bool
	 */
	private static function lock( $user_id ) {
		$custom = apply_filters( 'rw_support_reservation_lock', null, (int) $user_id, 'lock' );
		if ( null !== $custom ) {
			return (bool) $custom;
		}
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $user_id ), self::LOCK_TIMEOUT ) );
	}

	/**
	 * @param int $user_id Customer.
	 * @return void
	 */
	private static function unlock( $user_id ) {
		$custom = apply_filters( 'rw_support_reservation_lock', null, (int) $user_id, 'unlock' );
		if ( null !== $custom ) {
			return;
		}
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $user_id ) ) );
	}

	/**
	 * @param int $user_id Customer.
	 * @return string
	 */
	private static function lock_name( $user_id ) {
		global $wpdb;

		return substr( (string) $wpdb->prefix . 'rw_resv_' . (int) $user_id, 0, 64 );
	}

	/**
	 * @param mixed $uid Quote uid.
	 * @return bool
	 */
	private static function valid_uid( $uid ) {
		return is_string( $uid ) && 1 === preg_match( self::UID_RE, $uid );
	}

	/**
	 * @param mixed $value Datetime.
	 * @return bool
	 */
	private static function valid_time( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) && false !== strtotime( $value );
	}

	/**
	 * @param string              $event Event.
	 * @param array<string,mixed> $data  Context.
	 * @return void
	 */
	private static function audit( $event, array $data ) {
		if ( class_exists( 'RW_Audit' ) ) {
			RW_Audit::log( $event, $data );
		}
	}
}
