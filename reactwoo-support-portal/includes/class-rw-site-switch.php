<?php
/**
 * Dormant: once the new customer's website has paired with its new record,
 * move everything over from the retired one.
 *
 * In order: the hub hands the website over to the new id, the new id is
 * enrolled and checked, the retired record is closed, and its key is deleted.
 * Every step can be repeated, and nothing ever goes back to the retired id.
 *
 * Customer, plan, retirement and key are checked again before each step. A
 * failure that may pass is tried again, less and less often, for a day.
 * Anything that looks unsafe stops at once and waits for staff.
 *
 * The plugin does not load this file, and nothing schedules run_due().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Switch {
	const LEASE    = 420;   // Longer than both hub requests together.
	const WARN     = 600;
	const ESCALATE = 3600;
	const GIVE_UP  = 86400;

	/**
	 * Whether a site is a replacement still to be switched to.
	 *
	 * @param int $new_site_id Site.
	 * @return bool
	 */
	public static function waiting_for( $new_site_id ) {
		$p = self::pair( 'new_site_id', $new_site_id );

		return is_object( $p ) && 'complete' !== $p->state;
	}

	/**
	 * The website has paired with the new record: start, and go as far as
	 * possible now. Also the customer's Retry.
	 *
	 * @param int                 $new_site_id New site.
	 * @param string              $attempt     Connection attempt reference.
	 * @param array<string,mixed> $extra       Connection fields for enrolment.
	 * @return array<string,mixed>|WP_Error The hub's enrolment answer.
	 */
	public static function begin( $new_site_id, $attempt, array $extra = array() ) {
		global $wpdb;

		$p = self::pair( 'new_site_id', $new_site_id );
		if ( ! is_object( $p ) ) {
			return self::still_working();
		}
		if ( 'held' === $p->state ) {
			return self::held();
		}
		if ( 'pending' === $p->state ) {
			$now = self::at( time() );
			$n   = $wpdb->query( $wpdb->prepare( 'UPDATE ' . RW_Site_Replacement::table() . " SET state = 'switching', attempt = %s, switching_at = %s, next_at = %s, updated_at = %s WHERE old_site_id = %d AND new_site_id = %d AND state = 'pending'", preg_replace( '/[^A-Za-z0-9-]/', '', substr( (string) $attempt, 0, 64 ) ), $now, $now, $now, (int) $p->old_site_id, (int) $new_site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
			if ( 1 !== $n ) {
				return self::still_working();
			}
		}

		return self::advance( (int) $p->old_site_id, time(), $extra );
	}

	/**
	 * Try again wherever a retry is due. Not scheduled by anything.
	 *
	 * @param int $now   Time.
	 * @param int $limit Most sites per run.
	 * @return int Sites tried.
	 */
	public static function run_due( $now, $limit = 5 ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT old_site_id FROM ' . RW_Site_Replacement::table() . " WHERE state = 'switching' AND next_at <= %s ORDER BY next_at LIMIT %d", self::at( $now ), (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
		foreach ( (array) $rows as $r ) {
			self::advance( (int) $r->old_site_id, $now );
		}

		return count( (array) $rows );
	}

	/**
	 * Staff have looked at a held switch: let it try again from now.
	 *
	 * @param int $old_site_id Retired site.
	 * @param int $now         Time.
	 * @return bool
	 */
	public static function release( $old_site_id, $now ) {
		global $wpdb;

		$ok = 1 === $wpdb->query( $wpdb->prepare( 'UPDATE ' . RW_Site_Replacement::table() . " SET state = 'switching', switching_at = %s, next_at = %s, tries = 0, alerted = 0, updated_at = %s WHERE old_site_id = %d AND state = 'held'", self::at( $now ), self::at( $now ), self::at( $now ), (int) $old_site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
		if ( $ok ) {
			RW_Audit::log( 'site_switch_released', array( 'managed_site_id' => (int) $old_site_id ) );
		}

		return $ok;
	}

	/**
	 * One go at finishing a switch. Only one runs at a time per site.
	 *
	 * @param int                 $old_site_id Retired site.
	 * @param int                 $now         Time.
	 * @param array<string,mixed> $extra       Connection fields for enrolment.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function advance( $old_site_id, $now, array $extra = array() ) {
		global $wpdb;

		$table = RW_Site_Replacement::table();
		$token = bin2hex( random_bytes( 16 ) );
		$got   = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET lease_token = %s, lease_until = %s, tries = tries + 1, updated_at = %s WHERE old_site_id = %d AND state = 'switching' AND (lease_until IS NULL OR lease_until < %s)", $token, self::at( $now + self::LEASE ), self::at( $now ), (int) $old_site_id, self::at( $now ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
		$p     = 1 === $got ? self::pair( 'old_site_id', $old_site_id ) : null;
		if ( ! is_object( $p ) ) {
			return self::still_working();
		}
		$new_id = (int) $p->new_site_id;

		$stop = self::check( $p );
		if ( ! $stop ) {
			$stop = self::handed_over( $p, RW_Maint_Client::hand_over_site( self::payload( $p, RW_Sites::get_site( $new_id ) ) ) );
		}
		$stop   = $stop ? $stop : self::check( $p );
		$enroll = array();
		if ( ! $stop ) {
			$enroll = RW_Maint_Client::enroll_site( RW_Sites::get_site( $new_id ), $extra, 'switch-' . $new_id . '-' . (int) $p->tries . '-' . substr( $token, 0, 8 ) );
			if ( is_wp_error( $enroll ) ) {
				$stop = array( 'retry', 'enrol_failed' );
			} elseif ( empty( $enroll['management_connected'] ) || empty( $enroll['initial_check'] ) || empty( $enroll['initial_sync'] ) ) {
				$stop = array( 'retry', 'enrol_not_checked' );
			}
		}
		$stop = $stop ? $stop : self::check( $p );
		$stop = $stop ? $stop : self::finish( $p, $token, $enroll );
		if ( $stop ) {
			self::stopped( $p, $token, $stop, $now );
			return 'held' === $stop[0] ? self::held() : self::still_working();
		}

		return $enroll;
	}

	/**
	 * Is it still right to go on? Nothing here trusts an earlier answer.
	 *
	 * @param object $p Pair.
	 * @return array{0:string,1:string}|null Null when it is.
	 */
	private static function check( $p ) {
		$old = RW_Sites::get_site( (int) $p->old_site_id );
		$new = RW_Sites::get_site( (int) $p->new_site_id );
		if ( ! $old || ! $new ) {
			return array( 'held', 'record_missing' );
		}
		if ( (int) $new->user_id !== (int) $p->user_id || (int) $new->subscription_id !== (int) $p->subscription_id || (int) $old->user_id !== (int) $p->user_id ) {
			return array( 'held', 'customer_changed' );
		}
		if ( ! RW_Site_Url::same_site( $old->site_url, $new->site_url ) ) {
			return array( 'held', 'address_changed' );
		}
		if ( 'disconnected' === $new->status ) {
			return array( 'held', 'new_record_closed' );
		}
		$sub = RW_Subscriptions::validate_subscription_for_user( (int) $p->subscription_id, (int) $p->user_id );
		if ( is_wp_error( $sub ) ) {
			return 'rw_subscription_owner' === $sub->get_error_code() ? array( 'held', 'customer_changed' ) : array( 'retry', 'plan_not_active' );
		}
		$retired = RW_Authority_Publisher::site_retired( (int) $p->old_site_id );
		if ( true !== $retired ) {
			return null === $retired ? array( 'retry', 'authority_unreadable' ) : array( 'held', 'not_retired' );
		}

		return RW_Tokens::get_site_secret( (int) $p->new_site_id ) ? null : array( 'held', 'no_key' );
	}

	/**
	 * @param object $p    Pair.
	 * @param object $site New site.
	 * @return array<string,mixed> maint.site-handover/v1.
	 */
	private static function payload( $p, $site ) {
		$client = array();
		foreach ( array( 'client_name' => 190, 'client_email' => 190, 'client_company' => 190, 'client_locale' => 10, 'report_email' => 190 ) as $k => $max ) {
			$v            = isset( $site->$k ) ? (string) $site->$k : '';
			$client[ $k ] = strlen( $v ) <= $max ? $v : ''; // The enrolment that follows sends it in full.
		}

		return array(
			'schema'             => 'maint.site-handover/v1',
			'attempt'            => '' !== (string) $p->attempt ? (string) $p->attempt : 'none',
			'old_portal_site_id' => (int) $p->old_site_id,
			'new_portal_site_id' => (int) $p->new_site_id,
			'user_id'            => (int) $p->user_id,
			'subscription_id'    => (int) $p->subscription_id,
			'site_url'           => (string) $site->site_url,
			'client'             => $client,
		);
	}

	/**
	 * @param object $p Pair.
	 * @param mixed  $r The hub's answer.
	 * @return array{0:string,1:string}|null Null when the hub has moved this very pair.
	 */
	private static function handed_over( $p, $r ) {
		if ( is_wp_error( $r ) ) {
			$data = (array) $r->get_error_data();
			$code = isset( $data['body']['code'] ) ? (string) $data['body']['code'] : '';
			if ( isset( $data['status'] ) && 409 === (int) $data['status'] && 0 === strpos( $code, 'rw_maint_handover_' ) ) {
				return array( 'held', 'hub_' . substr( $code, 18 ) );
			}
			return array( 'retry', 'hub_unavailable' );
		}
		$ok = is_array( $r ) && isset( $r['result'], $r['old_portal_site_id'], $r['new_portal_site_id'] ) && in_array( $r['result'], array( 'handed_over', 'already' ), true )
			&& (int) $r['old_portal_site_id'] === (int) $p->old_site_id && (int) $r['new_portal_site_id'] === (int) $p->new_site_id;

		return $ok ? null : array( 'retry', 'hub_answer' );
	}

	/**
	 * The hub works with the new id: close the retired record here.
	 *
	 * @param object              $p      Pair.
	 * @param string              $token  Lease.
	 * @param array<string,mixed> $enroll Enrolment answer.
	 * @return array{0:string,1:string}|null
	 */
	private static function finish( $p, $token, array $enroll ) {
		global $wpdb;

		$old = (int) $p->old_site_id;
		$new = (int) $p->new_site_id;
		$now = gmdate( 'Y-m-d H:i:s' );
		RW_Sites::update_site(
			$new,
			array(
				'status'                   => 'connected',
				'connection_state'         => RW_Connection_State::CONNECTED,
				'connection_method'        => 'unique_id',
				'connection_error_code'    => '',
				'connection_error_message' => '',
				'connector_protocol'       => 'v2',
				'connected_at'             => $now,
				'last_check_at'            => $now,
				'last_sync_at'             => $now,
				'maint_site_id'            => isset( $enroll['maint_site_id'] ) ? (int) $enroll['maint_site_id'] : 0,
			)
		);
		RW_Sites::update_site(
			$old,
			array(
				'status'                => 'disconnected',
				'connection_state'      => RW_Connection_State::NOT_STARTED,
				'connection_error_code' => 'replaced',
			)
		);
		$a = RW_Sites::get_site( $old );
		$b = RW_Sites::get_site( $new );
		if ( ! $a || ! $b || 'disconnected' !== $a->status || 'connected' !== $b->status ) {
			return array( 'retry', 'not_saved' );
		}
		RW_Tokens::delete_site_secret( $old );
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE ' . RW_Site_Replacement::table() . " SET state = 'complete', lease_token = NULL, lease_until = NULL, next_at = NULL, last_code = '', updated_at = %s WHERE old_site_id = %d AND state = 'switching' AND lease_token = %s", $now, $old, $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
		if ( 1 !== $done ) {
			return array( 'retry', 'not_saved' );
		}
		RW_Audit::log(
			'site_switched',
			array(
				'user_id'         => (int) $p->user_id,
				'subscription_id' => (int) $p->subscription_id,
				'managed_site_id' => $new,
				'old_site_id'     => $old,
				'tries'           => (int) $p->tries,
			)
		);

		return null;
	}

	/**
	 * Plan the next try, or hold; tell staff once at each level.
	 *
	 * @param object                    $p     Pair.
	 * @param string                    $token Lease.
	 * @param array{0:string,1:string} $stop  What happened.
	 * @param int                       $now   Time.
	 * @return void
	 */
	private static function stopped( $p, $token, array $stop, $now ) {
		global $wpdb;

		$age  = $now - (int) strtotime( (string) $p->switching_at . ' UTC' );
		$held = 'held' === $stop[0] || $age >= self::GIVE_UP;
		$wait = min( 900, 60 * ( 2 ** min( 4, max( 0, (int) $p->tries - 1 ) ) ) );
		$wait = $wait + random_int( 0, intdiv( $wait, 4 ) );
		// 1: slow. 2: an hour. 3: held.
		$level = $held ? 3 : ( $age >= self::ESCALATE ? 2 : ( $age >= self::WARN ? 1 : 0 ) );
		$tell  = $level > (int) $p->alerted;
		$n     = $wpdb->query( $wpdb->prepare( 'UPDATE ' . RW_Site_Replacement::table() . " SET state = %s, next_at = %s, last_code = %s, alerted = %d, lease_token = NULL, lease_until = NULL, updated_at = %s WHERE old_site_id = %d AND state = 'switching' AND lease_token = %s", $held ? 'held' : 'switching', self::at( $now + $wait ), $stop[1], max( $level, (int) $p->alerted ), self::at( $now ), (int) $p->old_site_id, $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
		if ( 1 !== $n || ! $tell ) {
			return; // Someone else has taken over, or staff already know.
		}
		$alert = array(
			'managed_site_id' => (int) $p->new_site_id,
			'old_site_id'     => (int) $p->old_site_id,
			'level'           => array( 1 => 'warning', 2 => 'escalated', 3 => 'held' )[ $level ],
			'reason'          => $stop[1],
		);
		RW_Audit::log( 'site_switch_alert', $alert );
		do_action( 'rw_portal_site_switch_alert', $alert );
	}

	/**
	 * @param string $column old_site_id or new_site_id.
	 * @param int    $id     Site.
	 * @return object|null
	 */
	private static function pair( $column, $id ) {
		global $wpdb;

		$column = 'new_site_id' === $column ? 'new_site_id' : 'old_site_id';

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . RW_Site_Replacement::table() . " WHERE {$column} = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, fixed column.
	}

	/** @return WP_Error */
	private static function held() {
		return new WP_Error( 'rw_reconnect_held', 'We couldn’t finish connecting this website. Contact support.', array( 'status' => 409 ) );
	}

	/** @return WP_Error */
	private static function still_working() {
		return new WP_Error( 'rw_reconnect_working', 'We’re still finishing the connection. We’ll keep trying, and you can check back here.', array( 'status' => 202 ) );
	}

	/**
	 * @param int $t Time.
	 * @return string
	 */
	private static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}
}
