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
 * - settle: works out the usage once, through the existing spending path
 *   (RW_Support_Balance::usage_for_site), capped at the reserved minutes
 *   unless more were re-approved and never taking minutes another active
 *   reservation holds. It stores that plan on the reservation before writing
 *   anything (R2). Each planned usage row has its own slice_key, unique in the
 *   ledger, so a retry writes only the planned rows still missing and never
 *   allocates again from a later ledger. Every insert is checked. A plan that
 *   no longer fits (other actual minutes, another period or plan website, a
 *   pool that has expired, or ledger rows that do not match the plan) is held
 *   for reconciliation; it is never closed short.
 * - spend (R3): ordinary usage on a website, under the same lock, cannot use
 *   minutes held by an active reservation there. With no active reservation
 *   it spends exactly as before.
 * - release: frees the minutes (declined, cancelled, superseded).
 * - A reservation past expires_at is no longer counted and cannot be
 *   settled; expire() marks such rows. A reservation with a settlement plan
 *   keeps counting until it is settled or reconciled.
 * - One per-customer lock covers reserve, spend, settle and release, and it is
 *   never taken twice in one request (R1-b).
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

	/** @var array<int,true> Customer locks this request holds (R1-b: never re-entered). */
	private static $held = array();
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
	 * Minutes that balance screens must take off what they show for one
	 * website (N5-2): unwritten minutes of pending settlement plans, per pool,
	 * plus plain and unreadable reservations on the website (or each website
	 * when the host is empty), taken from its
	 * included minutes first and then its purchased minutes, as spending does.
	 * With no reservations (the dormant default) both are 0.
	 *
	 * @param int    $user_id         Customer.
	 * @param int    $subscription_id Plan.
	 * @param string $host            Website ('' for the customer's totals).
	 * @param string $plan_host       Plan website ('' when none).
	 * @param string $now             Ledger-local datetime.
	 * @return array{included:int,purchased:int}
	 */
	public static function view_holds( $user_id, $subscription_id, $host, $plan_host, $now ) {
		$out     = array( 'included' => 0, 'purchased' => 0 );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! class_exists( 'RW_Support_Ledger' ) || ! class_exists( 'RW_Support_Balance' ) ) {
			return $out;
		}
		$rows = RW_Support_Ledger::rows_for_user( $user_id );
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		$holds     = self::pending_holds( $user_id, $now );
		$host      = RW_Support_Sites::host_key( $host );
		$plan_host = RW_Support_Sites::host_key( $plan_host );
		$mine      = static function ( array $list ) use ( $subscription_id ) {
			return array_values(
				array_filter(
					$list,
					static function ( $r ) use ( $subscription_id ) {
						return (int) ( $r['subscription_id'] ?? 0 ) === (int) $subscription_id;
					}
				)
			);
		};
		$plan_rows = $mine( $rows );
		$inc_now   = max( 0, (int) RW_Support_Balance::included_remainder( $plan_rows, $now ) );
		$inc_left  = max( 0, (int) RW_Support_Balance::included_remainder( array_merge( $plan_rows, $mine( $holds ) ), $now ) );
		if ( '' === $host ) {
			$pur_now  = max( 0, (int) RW_Support_Balance::purchased_remainder( $rows, $now ) );
			$pur_left = max( 0, (int) RW_Support_Balance::purchased_remainder( array_merge( $rows, $holds ), $now ) );
		} else {
			$pur_now  = max( 0, (int) RW_Support_Balance::purchased_remainder_for_host( $rows, $now, $host ) );
			$pur_left = max( 0, (int) RW_Support_Balance::purchased_remainder_for_host( array_merge( $rows, $holds ), $now, $host ) );
		}
		$out['included']  = $inc_now - $inc_left;
		$out['purchased'] = $pur_now - $pur_left;
		if ( '' !== $host ) {
			$reserved  = self::reserved_on( $user_id, $host, $now );
			$included  = '' === $plan_host || RW_Support_Sites::hosts_match( $host, $plan_host );
			$take      = $included ? min( $reserved, $inc_left ) : 0;
			$out['included']  += $take;
			$out['purchased'] += min( $reserved - $take, $pur_left );
		} else {
			// N102-1: the empty-host fallback shows totals, not a site.
			// Preserve each website's allocation and don't consume another
			// website's or unassigned purchased packs to cover its hold.
			global $wpdb;
			$t         = RW_DB::table( 'support_reservations' );
			$sites     = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT service_host FROM {$t} WHERE user_id = %d AND status = 'reserved' AND ( expires_at > %s OR settle_plan IS NOT NULL )", $user_id, (string) $now ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			$available = array_merge( $rows, $holds );
			foreach ( (array) $sites as $site ) {
				$site_host = RW_Support_Sites::host_key( $site['service_host'] );
				if ( '' === $site_host ) {
					continue;
				}
				$reserved = self::reserved_on( $user_id, $site_host, $now );
				// N103-1: with no resolved plan site, included minutes apply to
				// every website (as the views show them), so the hold draws on
				// them first, like the single-site branch above.
				$take     = ( '' === $plan_host || RW_Support_Sites::hosts_match( $site_host, $plan_host ) ) ? min( $reserved, $inc_left ) : 0;
				$inc_left -= $take;
				$out['included'] += $take;
				$site_left = max( 0, (int) RW_Support_Balance::purchased_remainder_for_host( $available, $now, $site_host ) );
				$take      = min( $reserved - $take, $site_left, $pur_left );
				$pur_left -= $take;
				$out['purchased'] += $take;
			}
		}

		return $out;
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
			$rows = self::rows_with_holds( $user, $now );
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
		if ( ! self::valid_uid( $quote_uid ) || ! is_int( $actual ) || $actual < 0 || $actual > self::MAX_MINUTES || ! self::valid_time( $now ) || empty( $period['start_date'] ) ) {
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
			$id   = (int) $res['id'];
			$plan = self::plan_of( $res );
			if ( null === $plan ) {
				if ( null !== self::spent_for( $id ) ) {
					// Usage rows with no plan: nothing says what was meant. Hold.
					return self::reconcile( $res, 'rows_without_plan', $out );
				}
				if ( strtotime( (string) $res['expires_at'] ) <= strtotime( (string) $now ) ) {
					return array_merge( $out, array( 'state' => 'expired' ) );
				}
				$ceiling = max( (int) $res['minutes'], (int) $approved_minutes );
				if ( $actual > $ceiling ) {
					return array_merge( $out, array( 'state' => 'exceeds_approval' ) );
				}
				$rows = self::rows_with_holds( $user, $now );
				if ( ! is_array( $rows ) ) {
					return array_merge( $out, array( 'state' => 'ledger_unavailable' ) );
				}
				$plan = self::make_plan( $res, $rows, $actual, $period, (string) $plan_host, $now );
				if ( ! self::store_plan( $id, $plan ) ) {
					return self::conflict( $res, 0, $out );
				}
			} elseif ( ! self::plan_fits( $plan, $res, $actual, $period, (string) $plan_host ) ) {
				return self::reconcile( $res, 'plan_mismatch', $out );
			}

			// Write the planned rows still missing; never anything else.
			$written = self::written_keys( $id );
			$missing = array_values(
				array_filter(
					$plan['slices'],
					static function ( $slice ) use ( $written ) {
						return ! isset( $written[ $slice['slice_key'] ] );
					}
				)
			);
			// R2-b: each missing row's pool must still cover it, counting real
			// usage and every other pending plan (not this one). Never below zero.
			$pool_rows = array() === $missing ? array() : self::rows_with_holds( $user, $now, $id );
			$need      = array();
			foreach ( $missing as $slice ) {
				if ( ! empty( $slice['expires_at'] ) && strtotime( (string) $slice['expires_at'] ) <= strtotime( (string) $now ) ) {
					return self::reconcile( $res, 'pool_expired', $out );
				}
				$ref          = (string) $slice['reference'];
				$need[ $ref ] = ( $need[ $ref ] ?? 0 ) - (int) $slice['minutes_delta'];
			}
			foreach ( $need as $ref => $minutes ) {
				if ( RW_Support_Balance::pool_left( is_array( $pool_rows ) ? $pool_rows : array(), $now, $ref ) < $minutes ) {
					return self::reconcile( $res, 'pool_short', $out );
				}
			}
			foreach ( $missing as $slice ) {
				$row                    = $slice;
				$row['reservation_id']  = $id;
				$row['managed_site_id'] = (int) $res['managed_site_id'];
				if ( RW_Support_Ledger::append( $user, (int) $res['subscription_id'], $row, (int) $actor ) <= 0 && ! isset( self::written_keys( $id )[ $slice['slice_key'] ] ) ) {
					self::audit( 'support_minutes_settle_write_failed', array( 'reservation_id' => $id, 'managed_site_id' => (int) $res['managed_site_id'] ) );

					return array_merge( $out, array( 'state' => 'ledger_write_failed' ) );
				}
			}
			if ( ! self::ledger_matches_plan( $id, $plan ) ) {
				return self::reconcile( $res, 'ledger_mismatch', $out );
			}

			$spent       = (int) $plan['spent'];
			$unallocated = (int) $plan['unallocated'];
			$closing     = array( 'settled_minutes' => $spent, 'unallocated_minutes' => $unallocated );
			// expire() may only have marked it in the moment before the plan
			// was stored; that marker gives way. Any other change is a conflict (R1).
			if ( ! self::close( $id, 'settled', (int) $actor, (string) $now, $closing ) && ! self::close( $id, 'settled', (int) $actor, (string) $now, $closing, 'expired' ) ) {
				return self::conflict( $res, $spent, array_merge( $out, array( 'settled' => $spent, 'unallocated' => $unallocated ) ) );
			}
			self::audit( 'support_minutes_settled', array( 'reservation_id' => $id, 'managed_site_id' => (int) $res['managed_site_id'], 'minutes' => $spent, 'unallocated' => $unallocated ) );

			return array( 'ok' => true, 'state' => $unallocated > 0 ? 'settled_short' : 'settled', 'settled' => $spent, 'unallocated' => $unallocated );
		} finally {
			self::unlock( $user );
		}
	}

	/**
	 * Ordinary support usage on one website (R3). Same per-customer lock as
	 * reservations, fresh ledger read, and minutes held by active
	 * reservations on that website are not spent. With no active reservation
	 * there it spends exactly what RW_Support_Balance::usage_for_site() gives.
	 * Every insert is checked; only rows actually written count as spent.
	 *
	 * @param int                  $user_id         Customer.
	 * @param int                  $subscription_id Plan (0 for standalone minutes).
	 * @param int                  $minutes         Minutes used.
	 * @param mixed                $host            Website.
	 * @param mixed                $plan_host       Plan website ('' when none).
	 * @param array<string,string> $period          Service period.
	 * @param string               $now             Ledger-local datetime.
	 * @return array{slices:array<int,array<string,mixed>>,unallocated:int,refused:string}
	 */
	public static function spend( $user_id, $subscription_id, $minutes, $host, $plan_host, array $period, $now ) {
		$user_id = (int) $user_id;
		$minutes = max( 0, (int) $minutes );
		$none    = array( 'slices' => array(), 'unallocated' => $minutes, 'refused' => '' );
		if ( $user_id <= 0 || $minutes <= 0 ) {
			return $none;
		}
		if ( ! self::lock( $user_id ) ) {
			return array_merge( $none, array( 'refused' => 'busy' ) );
		}
		try {
			$rows = RW_Support_Ledger::rows_for_user( $user_id );
			if ( empty( $rows ) && (int) $subscription_id > 0 ) {
				$rows = RW_Support_Ledger::rows_for_subscription( $subscription_id );
			}
			$rows     = array_merge( is_array( $rows ) ? $rows : array(), self::pending_holds( $user_id, $now ) );
			$key      = RW_Support_Sites::host_key( $host );
			$reserved = '' === $key ? 0 : self::reserved_on( $user_id, $key, $now );
			$allowed  = $minutes;
			if ( $reserved > 0 ) {
				$free    = self::free_minutes( $rows, $key, (string) $plan_host, (int) $subscription_id, $now, $reserved );
				$allowed = min( $minutes, (int) $free['free'] );
			}
			$result = RW_Support_Balance::usage_for_site( $rows, $allowed, $period, $now, $host, $plan_host );
			$done   = array();
			foreach ( $result['slices'] as $slice ) {
				if ( RW_Support_Ledger::append( $user_id, (int) $subscription_id, $slice, 0 ) <= 0 ) {
					self::audit( 'support_minutes_spend_write_failed', array( 'user_id' => $user_id ) );
					$spent = 0 - array_sum( array_map( 'intval', array_column( $done, 'minutes_delta' ) ) );

					return array( 'slices' => $done, 'unallocated' => $minutes - $spent, 'refused' => 'ledger_write_failed' );
				}
				$done[] = $slice;
			}
			$spent   = 0 - array_sum( array_map( 'intval', array_column( $done, 'minutes_delta' ) ) );
			$refused = (string) $result['refused'];
			if ( '' === $refused && $allowed < $minutes && $spent < $minutes ) {
				$refused = 'reserved_for_quote';
			}

			return array( 'slices' => $done, 'unallocated' => $minutes - $spent, 'refused' => $refused );
		} finally {
			self::unlock( $user_id );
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
			if ( null !== self::plan_of( $res ) || null !== self::spent_for( (int) $res['id'] ) ) {
				// A settlement has started: finish or reconcile that instead.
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

		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'expired', closed_at = %s WHERE status = 'reserved' AND expires_at <= %s AND settle_plan IS NULL AND id NOT IN ( SELECT reservation_id FROM {$l} WHERE reservation_id IS NOT NULL )", $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own tables.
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
	 * Minutes held on one website by active reservations: plain ones, plus
	 * (N5-1) the unwritten minutes of any reservation whose stored plan can no
	 * longer be read. Its pools are unknown, so those minutes are held across
	 * the website until the settlement is reconciled, whatever its expiry.
	 *
	 * @param int    $user_id Customer.
	 * @param string $host    Website.
	 * @param string $now     Ledger-local datetime.
	 * @return int
	 */
	public static function reserved_on( $user_id, $host, $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'support_reservations' );
		$host = RW_Support_Sites::host_key( $host );

		$plain = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(minutes), 0) FROM {$t} WHERE user_id = %d AND service_host = %s AND status = 'reserved' AND expires_at > %s AND settle_plan IS NULL", (int) $user_id, $host, (string) $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.

		$planned = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND service_host = %s AND status = 'reserved' AND settle_plan IS NOT NULL", (int) $user_id, $host ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$broken  = 0;
		foreach ( (array) $planned as $res ) {
			$plan = self::plan_of( $res );
			if ( null === $plan || empty( $plan['unreadable'] ) ) {
				continue; // A readable plan is held row by row (pending_holds).
			}
			$written = 0 - array_sum( array_map( 'intval', self::written_keys( (int) $res['id'] ) ) );
			$broken += max( 0, (int) $res['minutes'] - $written );
		}

		return $plain + $broken;
	}

	// ----- Internals --------------------------------------------------

	/**
	 * The plan for this settlement (R2): the usage worked out once, with one
	 * slice_key per row. Other active reservations on the website keep their
	 * minutes; what does not fit is unallocated.
	 *
	 * @param array<string,mixed>            $res       Reservation.
	 * @param array<int,array<string,mixed>> $rows      Fresh customer ledger.
	 * @param int                            $actual    Minutes used.
	 * @param array<string,string>           $period    Period.
	 * @param string                         $plan_host Plan website.
	 * @param string                         $now       Datetime.
	 * @return array<string,mixed>
	 */
	private static function make_plan( array $res, array $rows, $actual, array $period, $plan_host, $now ) {
		$id     = (int) $res['id'];
		$host   = (string) $res['service_host'];
		// Plain reservations still hold their minutes; pending plans are already
		// in $rows as holds (R2-b). This reservation has no plan yet, so it is
		// one of the plain ones: leave it out.
		$others = max( 0, self::reserved_on( (int) $res['user_id'], $host, $now ) - ( strtotime( (string) $res['expires_at'] ) > strtotime( (string) $now ) ? (int) $res['minutes'] : 0 ) );
		$free   = self::free_minutes( $rows, $host, $plan_host, (int) $res['subscription_id'], $now, $others );
		$take   = min( (int) $actual, (int) $free['free'] );
		$result = RW_Support_Balance::usage_for_site( $rows, $take, $period, $now, $host, $plan_host );
		$slices = array();
		foreach ( array_values( $result['slices'] ) as $n => $slice ) {
			$slice['slice_key'] = 'resv:' . $id . ':' . ( $n + 1 );
			$slices[]           = $slice;
		}
		$spent = 0 - array_sum( array_map( 'intval', array_column( $slices, 'minutes_delta' ) ) );

		return array(
			'v'            => 1,
			'reservation'  => $id,
			'user_id'      => (int) $res['user_id'],
			'site'         => (int) $res['managed_site_id'],
			'host'         => $host,
			'plan_host'    => RW_Support_Sites::host_key( $plan_host ),
			'period_start' => (string) $period['start_date'],
			'actual'       => (int) $actual,
			'spent'        => $spent,
			'unallocated'  => (int) $actual - $spent,
			'slices'       => $slices,
		);
	}

	/**
	 * R2-b: the unwritten rows of every pending settlement plan of a customer,
	 * as usage rows, so the pools they will draw from are held pool by pool
	 * until they are written (or the settlement is reconciled).
	 *
	 * @param int    $user_id Customer.
	 * @param string $now     Datetime.
	 * @param int    $except  Reservation whose plan to leave out (its own retry).
	 * @return array<int,array<string,mixed>>
	 */
	private static function pending_holds( $user_id, $now, $except = 0 ) {
		global $wpdb;
		$t    = RW_DB::table( 'support_reservations' );
		$list = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND status = 'reserved' AND settle_plan IS NOT NULL", (int) $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$out  = array();
		foreach ( (array) $list as $res ) {
			if ( (int) $res['id'] === (int) $except ) {
				continue;
			}
			$plan    = self::plan_of( $res );
			$written = self::written_keys( (int) $res['id'] );
			foreach ( null === $plan ? array() : $plan['slices'] as $slice ) {
				if ( isset( $written[ (string) $slice['slice_key'] ] ) ) {
					continue;
				}
				$out[] = array(
					'user_id'         => (int) $res['user_id'],
					'subscription_id' => (int) $res['subscription_id'],
					'minutes_delta'   => (int) $slice['minutes_delta'],
					'credit_type'     => 'usage',
					'reference'       => (string) $slice['reference'],
					'service_host'    => isset( $slice['service_host'] ) ? (string) $slice['service_host'] : '',
					'expires_at'      => isset( $slice['expires_at'] ) ? $slice['expires_at'] : null,
					'order_item_id'   => null,
					'created_at'      => (string) $now,
					'reservation_id'  => (int) $res['id'],
				);
			}
		}

		return $out;
	}

	/**
	 * The customer's ledger plus pending plan holds (R2-b).
	 *
	 * @param int    $user_id Customer.
	 * @param string $now     Datetime.
	 * @param int    $except  Reservation whose plan to leave out.
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function rows_with_holds( $user_id, $now, $except = 0 ) {
		$rows = RW_Support_Ledger::rows_for_user( (int) $user_id );
		if ( ! is_array( $rows ) ) {
			return null;
		}

		return array_merge( $rows, self::pending_holds( (int) $user_id, $now, $except ) );
	}

	/**
	 * Store the plan once, before any usage row is written.
	 *
	 * @param int                 $id   Reservation.
	 * @param array<string,mixed> $plan Plan.
	 * @return bool
	 */
	private static function store_plan( $id, array $plan ) {
		global $wpdb;
		$t    = RW_DB::table( 'support_reservations' );
		$json = wp_json_encode( $plan );

		return is_string( $json ) && 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET settle_plan = %s WHERE id = %d AND status = 'reserved' AND settle_plan IS NULL", $json, (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param array<string,mixed> $res Reservation.
	 * @return array<string,mixed>|null
	 */
	private static function plan_of( array $res ) {
		// Only NULL means "no plan" (N101-1): store_plan() always writes JSON, so
		// '' or '0' is damage, not absence. It is unreadable, keeps its hold and
		// cannot be released, like the SQL (settle_plan IS NULL) already treats it.
		if ( ! isset( $res['settle_plan'] ) ) {
			return null;
		}
		$plan = json_decode( (string) $res['settle_plan'], true );

		return is_array( $plan ) && isset( $plan['slices'], $plan['spent'], $plan['unallocated'], $plan['actual'] ) && is_array( $plan['slices'] ) ? $plan : array( 'v' => 0, 'slices' => array(), 'spent' => 0, 'unallocated' => 0, 'actual' => -1, 'unreadable' => true );
	}

	/**
	 * A stored plan still describes this settlement.
	 *
	 * @param array<string,mixed>  $plan      Plan.
	 * @param array<string,mixed>  $res       Reservation.
	 * @param int                  $actual    Minutes used (this call).
	 * @param array<string,string> $period    Period (this call).
	 * @param string               $plan_host Plan website (this call).
	 * @return bool
	 */
	private static function plan_fits( array $plan, array $res, $actual, array $period, $plan_host ) {
		return 1 === (int) ( $plan['v'] ?? 0 )
			&& (int) $plan['actual'] === (int) $actual
			&& (int) ( $plan['reservation'] ?? 0 ) === (int) $res['id']
			&& (int) ( $plan['user_id'] ?? 0 ) === (int) $res['user_id']
			&& (int) ( $plan['site'] ?? 0 ) === (int) $res['managed_site_id']
			&& (string) ( $plan['host'] ?? '' ) === (string) $res['service_host']
			&& (string) ( $plan['period_start'] ?? '' ) === (string) $period['start_date']
			&& (string) ( $plan['plan_host'] ?? '' ) === RW_Support_Sites::host_key( $plan_host );
	}

	/**
	 * slice_key => minutes_delta of the rows written for a reservation.
	 *
	 * @param int $id Reservation.
	 * @return array<string,int>
	 */
	private static function written_keys( $id ) {
		global $wpdb;
		$l    = RW_DB::table( 'support_ledger' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT slice_key, minutes_delta FROM {$l} WHERE reservation_id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['slice_key'] ] = (int) $r['minutes_delta'];
		}

		return $out;
	}

	/**
	 * Exactly the planned rows, with the planned minutes, are in the ledger.
	 *
	 * @param int                 $id   Reservation.
	 * @param array<string,mixed> $plan Plan.
	 * @return bool
	 */
	private static function ledger_matches_plan( $id, array $plan ) {
		$written = self::written_keys( $id );
		if ( count( $written ) !== count( $plan['slices'] ) ) {
			return false;
		}
		foreach ( $plan['slices'] as $slice ) {
			if ( ! array_key_exists( (string) $slice['slice_key'], $written ) || (int) $written[ (string) $slice['slice_key'] ] !== (int) $slice['minutes_delta'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Hold a settlement that cannot be finished safely (R2).
	 *
	 * @param array<string,mixed>                                      $res    Reservation.
	 * @param string                                                   $why    Reason.
	 * @param array{ok:bool,state:string,settled:int,unallocated:int} $out    Result shape.
	 * @return array{ok:bool,state:string,settled:int,unallocated:int,reason:string}
	 */
	private static function reconcile( array $res, $why, array $out ) {
		self::audit( 'support_minutes_settle_reconcile', array( 'reservation_id' => (int) $res['id'], 'managed_site_id' => (int) $res['managed_site_id'], 'reason' => (string) $why ) );

		return array_merge( $out, array( 'state' => 'reconcile', 'reason' => (string) $why ) );
	}

	/**
	 * The reservation changed under the settlement (R1).
	 *
	 * @param array<string,mixed>                                      $res   Reservation.
	 * @param int                                                      $spent Minutes written.
	 * @param array{ok:bool,state:string,settled:int,unallocated:int} $out   Result shape.
	 * @return array{ok:bool,state:string,settled:int,unallocated:int}
	 */
	private static function conflict( array $res, $spent, array $out ) {
		$now_res = self::get( (string) $res['quote_uid'] );
		self::audit( 'support_minutes_settle_conflict', array( 'reservation_id' => (int) $res['id'], 'managed_site_id' => (int) $res['managed_site_id'], 'minutes' => (int) $spent, 'status' => null === $now_res ? 'missing' : (string) $now_res['status'] ) );

		return array_merge( $out, array( 'ok' => false, 'state' => 'conflict' ) );
	}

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
		$user_id = (int) $user_id;
		if ( isset( self::$held[ $user_id ] ) ) {
			// R1-b: MySQL GET_LOCK is re-entrant on one connection. A nested
			// call from inside a settlement (same request) must not proceed.
			return false;
		}
		$custom = apply_filters( 'rw_support_reservation_lock', null, $user_id, 'lock' );
		if ( null !== $custom ) {
			$got = (bool) $custom;
		} else {
			global $wpdb;
			$got = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $user_id ), self::LOCK_TIMEOUT ) );
		}
		if ( $got ) {
			self::$held[ $user_id ] = true;
		}

		return $got;
	}

	/**
	 * @param int $user_id Customer.
	 * @return void
	 */
	private static function unlock( $user_id ) {
		unset( self::$held[ (int) $user_id ] );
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
