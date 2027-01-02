<?php
/**
 * Dormant: move the hub's working record of a website from a retired portal
 * site id to the new id its new customer reconnected with.
 *
 * Nothing calls this. It adds no route, hook or timer, and its table exists
 * only after install() is run by hand. When it is mounted, it must sit behind
 * RW_Maint_Rest_Controller::authorize_request().
 *
 * One transaction does all of it, so there is never a moment with two working
 * records for one website, or none:
 * - the old row becomes disconnected and lets go of the MainWP entry;
 * - the new row is created active, holding that same entry;
 * - the pair is written down, for good.
 *
 * Nothing about the earlier customer is copied. An id that was replaced can
 * never come back, so A, then B, then A again is three ids.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Handover {
	const SCHEMA = 'maint.site-handover/v1';
	const CLIENT = array(
		'client_name'    => 190,
		'client_email'   => 190,
		'client_company' => 190,
		'client_locale'  => 10,
		'report_email'   => 190,
	);

	/** @return string */
	private static function ledger() {
		return RW_Maint_DB::table( 'site_handovers' );
	}

	/**
	 * Create the table. Run by hand before activation, never automatically.
	 *
	 * @return bool
	 */
	public static function install() {
		global $wpdb;

		$wpdb->query( 'CREATE TABLE IF NOT EXISTS ' . self::ledger() . ' (old_site_id BIGINT UNSIGNED NOT NULL, new_site_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, subscription_id BIGINT UNSIGNED NOT NULL, mainwp_site_id BIGINT UNSIGNED NOT NULL, attempt VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (old_site_id), UNIQUE KEY new_site_id (new_site_id)) ENGINE=InnoDB' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table, constants only.

		return self::ready();
	}

	/**
	 * Both tables present and transactional.
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;

		return '2' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (%s, %s)", self::ledger(), RW_Maint_DB::table( 'sites' ) ) );
	}

	/**
	 * Check a request body exactly: no missing, extra or loosely typed fields.
	 *
	 * @param mixed $b Decoded body.
	 * @return array<string,mixed>|null
	 */
	public static function parse( $b ) {
		$keys = array( 'attempt', 'client', 'new_portal_site_id', 'old_portal_site_id', 'schema', 'site_url', 'subscription_id', 'user_id' );
		if ( ! is_array( $b ) ) {
			return null;
		}
		$have = array_keys( $b );
		sort( $have );
		if ( $have !== $keys || self::SCHEMA !== $b['schema'] || ! is_array( $b['client'] ) ) {
			return null;
		}
		foreach ( array( 'new_portal_site_id', 'old_portal_site_id', 'subscription_id', 'user_id' ) as $k ) {
			if ( ! is_int( $b[ $k ] ) || $b[ $k ] <= 0 ) {
				return null;
			}
		}
		if ( $b['new_portal_site_id'] === $b['old_portal_site_id'] || ! is_string( $b['attempt'] ) || 1 !== preg_match( '/\A[A-Za-z0-9-]{1,64}\z/', $b['attempt'] )
			|| ! is_string( $b['site_url'] ) || strlen( $b['site_url'] ) > 255 || 1 !== preg_match( '#\Ahttps://[^\s/]+#', $b['site_url'] ) ) {
			return null;
		}
		$client = $b['client'];
		if ( array() !== array_diff_key( $client, self::CLIENT ) || array() !== array_diff_key( self::CLIENT, $client ) ) {
			return null;
		}
		foreach ( self::CLIENT as $k => $max ) {
			if ( ! is_string( $client[ $k ] ) || strlen( $client[ $k ] ) > $max ) {
				return null;
			}
		}

		return $b;
	}

	/**
	 * Hand over. Safe to repeat: the same pair for the same customer answers
	 * 'already' and changes nothing.
	 *
	 * @param array<string,mixed> $r parse() result.
	 * @return string handed_over | already | unavailable | error, or why not:
	 *                replaced (the old id already went to another new one),
	 *                retired_id (the new id was itself replaced before),
	 *                id_in_use, unknown_site, not_working, wrong_site, shared.
	 */
	public static function run( array $r ) {
		global $wpdb;

		if ( ! self::ready() ) {
			return 'unavailable';
		}
		$sites = RW_Maint_DB::table( 'sites' );
		$book  = self::ledger();
		$old   = $r['old_portal_site_id'];
		$new   = $r['new_portal_site_id'];
		$open  = false;
		try {
			self::must( $wpdb->query( 'START TRANSACTION' ) );
			$open = true;
			// WordPress reconnects by itself after a lost connection, and a new
			// connection has no transaction. Every write is tied to this one,
			// so after a reconnect none of them matches anything.
			$conn = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
			self::must( $conn > 0 );

			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$sites} WHERE portal_site_id = %d FOR UPDATE", $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
			self::must( '' === (string) $wpdb->last_error );
			$done = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$book} WHERE old_site_id IN (%d, %d) OR new_site_id = %d FOR UPDATE", $old, $new, $new ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
			self::must( is_array( $done ) && '' === (string) $wpdb->last_error );
			foreach ( $done as $d ) {
				if ( (int) $d->old_site_id === $old && (int) $d->new_site_id === $new && (int) $d->user_id === $r['user_id'] && (int) $d->subscription_id === $r['subscription_id'] ) {
					return self::close( 'already' );
				}
			}
			foreach ( $done as $d ) {
				return self::close( (int) $d->old_site_id === $new ? 'retired_id' : ( (int) $d->old_site_id === $old ? 'replaced' : 'id_in_use' ) );
			}
			if ( ! is_object( $row ) ) {
				return self::close( 'unknown_site' );
			}
			$entry = (int) $row->mainwp_site_id;
			if ( $entry <= 0 || ! in_array( (string) $row->status, array( 'active', 'suspended' ), true ) ) {
				return self::close( 'not_working' );
			}
			if ( ! RW_Maint_MainWP::urls_match( $row->site_url, $r['site_url'] ) || ! RW_Maint_MainWP::current_mainwp_target( $row ) ) {
				return self::close( 'wrong_site' );
			}
			$others = $wpdb->get_results( $wpdb->prepare( "SELECT portal_site_id FROM {$sites} WHERE portal_site_id = %d OR (mainwp_site_id = %d AND portal_site_id <> %d) FOR UPDATE", $new, $entry, $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
			self::must( is_array( $others ) && '' === (string) $wpdb->last_error );
			foreach ( $others as $o ) {
				return self::close( (int) $o->portal_site_id === $new ? 'id_in_use' : 'shared' );
			}

			$c   = $r['client'];
			$now = gmdate( 'Y-m-d H:i:s' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table names.
			self::must( 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$sites} SET status = 'disconnected', mainwp_site_id = 0, updated_at = %s WHERE portal_site_id = %d AND mainwp_site_id = %d AND CONNECTION_ID() = %d", $now, $old, $entry, $conn ) ) );
			self::must( 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$sites} (portal_site_id, subscription_id, user_id, site_url, mainwp_site_id, status, client_name, client_email, client_company, client_locale, report_email, report_enabled, created_at, updated_at) SELECT %d, %d, %d, %s, %d, 'active', %s, %s, %s, %s, %s, %d, %s, %s FROM DUAL WHERE CONNECTION_ID() = %d", $new, $r['subscription_id'], $r['user_id'], $r['site_url'], $entry, $c['client_name'], $c['client_email'], $c['client_company'], $c['client_locale'], $c['report_email'], '' === $c['report_email'] ? 0 : 1, $now, $now, $conn ) ) );
			self::must( 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$book} (old_site_id, new_site_id, user_id, subscription_id, mainwp_site_id, attempt, created_at) SELECT %d, %d, %d, %d, %d, %s, %s FROM DUAL WHERE CONNECTION_ID() = %d", $old, $new, $r['user_id'], $r['subscription_id'], $entry, $r['attempt'], $now, $conn ) ) );
			// phpcs:enable
			self::must( $conn === (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
			self::must( $wpdb->query( 'COMMIT' ) );
			$open = false;
			// On a new connection COMMIT also succeeds, having saved nothing.
			self::must( $new === (int) $wpdb->get_var( $wpdb->prepare( "SELECT new_site_id FROM {$book} WHERE old_site_id = %d", $old ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
		} catch ( RuntimeException $e ) {
			if ( $open ) {
				$wpdb->query( 'ROLLBACK' );
			}
			// A commit whose answer was lost is settled by repeating the request.
			return 'error';
		}
		RW_Maint_Audit::log(
			'site_handed_over',
			array(
				'portal_site_id'     => $new,
				'subscription_id'    => $r['subscription_id'],
				'user_id'            => $r['user_id'],
				'old_portal_site_id' => $old,
				'mainwp_site_id'     => $entry,
				'attempt'            => $r['attempt'],
			)
		);

		return 'handed_over';
	}

	/**
	 * Request handler, for when the route is mounted.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$r = self::parse( $request->get_json_params() );
		if ( null === $r ) {
			return new WP_Error( 'rw_maint_handover_malformed', 'Not a site hand-over request.', array( 'status' => 400 ) );
		}
		$result = self::run( $r );
		if ( 'handed_over' === $result || 'already' === $result ) {
			return new WP_REST_Response(
				array(
					'result'             => $result,
					'old_portal_site_id' => $r['old_portal_site_id'],
					'new_portal_site_id' => $r['new_portal_site_id'],
				),
				200
			);
		}

		return new WP_Error( 'rw_maint_handover_' . $result, 'The site was not handed over.', array( 'status' => in_array( $result, array( 'unavailable', 'error' ), true ) ? 503 : 409 ) );
	}

	/**
	 * Nothing to change: end the transaction and give the answer.
	 *
	 * @param string $result Answer.
	 * @return string
	 */
	private static function close( $result ) {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );

		return $result;
	}

	/**
	 * @param mixed $ok Result; false stops the hand-over.
	 * @return void
	 * @throws RuntimeException When false.
	 */
	private static function must( $ok ) {
		if ( false === $ok ) {
			throw new RuntimeException( 'storage' );
		}
	}
}
