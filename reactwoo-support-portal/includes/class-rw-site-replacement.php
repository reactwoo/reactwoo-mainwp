<?php
/**
 * Dormant: the new site record a new customer reconnects a website with.
 *
 * A managed-site id whose customer changed after security was granted is
 * retired for good (RW_Authority_Publisher). Its website carries on under a
 * new id. This class creates that record, once per retired id, and lets it
 * take over the retired record's place in the plan.
 *
 * The plugin does not load this file, and the table exists only after
 * install() is run by hand. The callers in RW_Sites and the connection
 * orchestrator do nothing while the class is not loaded.
 *
 * States: pending (created, not connected; may be cancelled), switching (the
 * hub may have been told; only forwards from here), held (stopped as unsafe,
 * staff must look), complete. RW_Site_Switch moves it along.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Replacement {
	/** @return string */
	public static function table() {
		return RW_DB::table( 'site_replacements' );
	}

	/**
	 * Create the table. Run by hand before activation, never automatically.
	 *
	 * @return bool
	 */
	public static function install() {
		global $wpdb;

		$wpdb->query( 'CREATE TABLE IF NOT EXISTS ' . self::table() . " (old_site_id BIGINT UNSIGNED NOT NULL, new_site_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, subscription_id BIGINT UNSIGNED NOT NULL, state ENUM('pending','switching','held','complete') NOT NULL DEFAULT 'pending', attempt VARCHAR(64) NOT NULL DEFAULT '', tries INT UNSIGNED NOT NULL DEFAULT 0, switching_at DATETIME DEFAULT NULL, next_at DATETIME DEFAULT NULL, lease_token CHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, alerted TINYINT UNSIGNED NOT NULL DEFAULT 0, last_code VARCHAR(64) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (old_site_id), UNIQUE KEY new_site_id (new_site_id)) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table, constants only.

		return self::ready();
	}

	/**
	 * Both tables present and transactional.
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;

		return '2' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (%s, %s)", self::table(), RW_DB::table( 'managed_sites' ) ) );
	}

	/**
	 * Whether a record may go through the ordinary connection journey. A
	 * retired one may not: the website needs a new record. Its
	 * new record may, if the switch-over that must follow is loaded too.
	 *
	 * @param object $site Managed site.
	 * @return true|WP_Error
	 */
	public static function may_connect( $site ) {
		$retired = RW_Authority_Publisher::site_retired( (int) $site->id );
		if ( null === $retired ) {
			return new WP_Error( 'rw_reconnect_unknown', 'We couldn’t verify your account. Try again or contact support.', array( 'status' => 503 ) );
		}

		if ( ! $retired ) {
			$pairs = self::pairs( array( (int) $site->id ) );
			return array() === $pairs || ( is_array( $pairs ) && class_exists( 'RW_Site_Switch', false ) ) ? true : new WP_Error( 'rw_reconnect_not_ready', 'This website can’t be reconnected yet. Contact support.', array( 'status' => 503 ) );
		}

		return new WP_Error( 'rw_reconnect_needed', 'This website needs to be reconnected to your account before security monitoring can resume.', array( 'status' => 409 ) );
	}

	/**
	 * Find or create the record that replaces a retired one. Repeating it
	 * gives the same record.
	 *
	 * @param int $user_id     Signed-in customer.
	 * @param int $old_site_id Retired site.
	 * @return int|WP_Error New site id.
	 */
	public static function prepare( $user_id, $old_site_id ) {
		global $wpdb;

		$user_id     = (int) $user_id;
		$old_site_id = (int) $old_site_id;
		$no          = static function ( $code, $status ) {
			return new WP_Error( $code, 'We couldn’t verify your account. Try again or contact support.', array( 'status' => $status ) );
		};
		if ( $user_id <= 0 || $old_site_id <= 0 || ! self::ready() ) {
			return $no( 'rw_reconnect_unavailable', 503 );
		}
		$site = RW_Sites::get_site( $old_site_id );
		if ( ! $site || (int) $site->user_id !== $user_id ) {
			return $no( 'rw_reconnect_not_yours', 404 ); // The same for a site that does not exist.
		}
		$sub_id = (int) $site->subscription_id;
		$sub    = RW_Subscriptions::validate_subscription_for_user( $sub_id, $user_id );
		if ( is_wp_error( $sub ) ) {
			return $sub;
		}
		$retired = RW_Authority_Publisher::site_retired( $old_site_id );
		if ( true !== $retired ) {
			return $no( null === $retired ? 'rw_reconnect_unavailable' : 'rw_reconnect_not_needed', null === $retired ? 503 : 409 );
		}
		$identity = RW_Identity::from_user( $user_id );

		$sites = RW_DB::table( 'managed_sites' );
		$book  = self::table();
		$open  = false;
		try {
			self::must( $wpdb->query( 'START TRANSACTION' ) );
			$open = true;
			// Writes are tied to this connection: see RW_Maint_Handover::run().
			$conn = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
			self::must( $conn > 0 );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table names.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, subscription_id, site_url, status FROM {$sites} WHERE id = %d FOR UPDATE", $old_site_id ) );
			self::must( is_object( $row ) && '' === (string) $wpdb->last_error );
			$was = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$book} WHERE old_site_id = %d FOR UPDATE", $old_site_id ) );
			self::must( '' === (string) $wpdb->last_error );
			if ( (int) $row->user_id !== $user_id || (int) $row->subscription_id !== $sub_id ) {
				$wpdb->query( 'ROLLBACK' );
				return $no( 'rw_reconnect_not_yours', 404 ); // Changed hands just now.
			}
			if ( is_object( $was ) ) {
				if ( (int) $was->user_id === $user_id && (int) $was->subscription_id === $sub_id ) {
					$wpdb->query( 'ROLLBACK' );
					return (int) $was->new_site_id;
				}
				if ( 'pending' !== $was->state ) {
					$wpdb->query( 'ROLLBACK' );
					return $no( 'rw_reconnect_in_progress', 409 ); // Begun for someone else: staff must look.
				}
				self::must( self::drop( $was, $conn ) );
			}
			if ( ! in_array( (string) $row->status, array( 'connected', 'suspended', 'error' ), true ) ) {
				$wpdb->query( 'ROLLBACK' );
				return $no( 'rw_reconnect_not_connected', 409 ); // An ordinary new connection will do.
			}
			$now  = gmdate( 'Y-m-d H:i:s' );
			$host = (string) wp_parse_url( (string) $row->site_url, PHP_URL_HOST );
			self::must( 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$sites} (user_id, subscription_id, site_url, site_name, status, client_name, client_email, client_company, client_phone, client_locale, report_email, report_enabled, connection_state, connection_method, created_at, updated_at) SELECT %d, %d, %s, %s, 'pending', %s, %s, %s, %s, %s, %s, %d, %s, 'v2', %s, %s FROM DUAL WHERE CONNECTION_ID() = %d", $user_id, $sub_id, $row->site_url, substr( '' !== $host ? $host : (string) $row->site_url, 0, 190 ), $identity['client_name'], $identity['client_email'], $identity['client_company'], $identity['client_phone'], $identity['client_locale'], $identity['report_email'], (int) $identity['report_enabled'], RW_Connection_State::AWAITING_SITE, $now, $now, $conn ) ) );
			$new = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
			self::must( $new > 0 );
			self::must( 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$book} (old_site_id, new_site_id, user_id, subscription_id, state, created_at, updated_at) SELECT %d, %d, %d, %d, 'pending', %s, %s FROM DUAL WHERE CONNECTION_ID() = %d", $old_site_id, $new, $user_id, $sub_id, $now, $now, $conn ) ) );
			self::must( $wpdb->query( 'COMMIT' ) );
			$open = false;
			self::must( $new === (int) $wpdb->get_var( $wpdb->prepare( "SELECT new_site_id FROM {$book} WHERE old_site_id = %d", $old_site_id ) ) );
			// phpcs:enable
		} catch ( RuntimeException $e ) {
			if ( $open ) {
				$wpdb->query( 'ROLLBACK' );
			}
			return $no( 'rw_reconnect_unavailable', 503 );
		}
		RW_Audit::log(
			'site_replacement_created',
			array(
				'user_id'         => $user_id,
				'subscription_id' => $sub_id,
				'managed_site_id' => $new,
				'old_site_id'     => $old_site_id,
			)
		);

		return $new;
	}

	/**
	 * Give up a replacement that was never connected. The retired record
	 * takes its place in the plan back.
	 *
	 * @param int $old_site_id Retired site.
	 * @return bool False when there is none, it has gone further, or on error.
	 */
	public static function cancel( $old_site_id ) {
		global $wpdb;

		if ( ! self::ready() || ! $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		$conn = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$was  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE old_site_id = %d AND state = 'pending' FOR UPDATE", (int) $old_site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- own table name.
		if ( $conn > 0 && is_object( $was ) && self::drop( $was, $conn ) ) {
			return (bool) $wpdb->query( 'COMMIT' );
		}
		$wpdb->query( 'ROLLBACK' );

		return false;
	}

	/**
	 * Inside a transaction: close an unconnected replacement. Its id is not
	 * used again.
	 *
	 * @param object $was  Table row, locked.
	 * @param int    $conn Connection id.
	 * @return bool
	 */
	private static function drop( $was, $conn ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- own table names.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE ' . RW_DB::table( 'managed_sites' ) . " SET status = 'disconnected', connection_error_code = 'superseded', updated_at = %s WHERE id = %d AND connected_at IS NULL AND CONNECTION_ID() = %d", gmdate( 'Y-m-d H:i:s' ), (int) $was->new_site_id, $conn ) )
			&& 1 === $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE old_site_id = %d AND state = 'pending' AND CONNECTION_ID() = %d", (int) $was->old_site_id, $conn ) );
		// phpcs:enable
	}

	/**
	 * Replacement pairs that involve any of these sites.
	 *
	 * @param int[] $ids Site ids.
	 * @return array<int,object>|null Null when they cannot be read.
	 */
	private static function pairs( array $ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( 'SELECT old_site_id, new_site_id, state FROM ' . self::table() . " WHERE old_site_id IN ({$in}) OR new_site_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name and integers.

		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	/**
	 * The replacement a site is part of, as the old or the new record.
	 *
	 * @param int $site_id Site.
	 * @return array{old:int,new:int,state:string}|null|false Null: none. False: not known.
	 */
	public static function find( $site_id ) {
		$pairs = self::pairs( array( (int) $site_id ) );
		if ( null === $pairs ) {
			return false;
		}
		$open = null;
		foreach ( $pairs as $p ) {
			$found = array(
				'old'   => (int) $p->old_site_id,
				'new'   => (int) $p->new_site_id,
				'state' => (string) $p->state,
			);
			if ( 'complete' !== $found['state'] || null === $open ) {
				$open = $found; // A site replaced twice: the unfinished one matters.
			}
		}

		return $open;
	}

	/**
	 * Which sites use the plan: a replacement stands in for the retired
	 * record from the moment it exists, so the two never use two places and
	 * nobody else can take the one they share.
	 *
	 * @param array{holding:object[],abandoned:object[]} $split RW_Connection_Orchestrator::slot_split().
	 * @return array{holding:object[],abandoned:object[]}
	 */
	public static function adjust_split( array $split ) {
		$all   = array_merge( $split['holding'], $split['abandoned'] );
		$pairs = self::pairs(
			array_map(
				static function ( $r ) {
					return (int) $r->id;
				},
				$all
			)
		);
		if ( null === $pairs ) { // Not known: give nothing away and close nothing.
			return array(
				'holding'   => $all,
				'abandoned' => array(),
			);
		}
		$old = array();
		$new = array();
		foreach ( $pairs as $p ) {
			$old[ (int) $p->old_site_id ] = true;
			$new[ (int) $p->new_site_id ] = true;
		}
		$out = array(
			'holding'   => array(),
			'abandoned' => array(),
		);
		foreach ( $split as $kind => $rows ) {
			foreach ( $rows as $r ) {
				if ( ! isset( $old[ (int) $r->id ] ) ) {
					$out[ isset( $new[ (int) $r->id ] ) ? 'holding' : $kind ][] = $r;
				}
			}
		}

		return $out;
	}

	/**
	 * The sites without those a replacement stands in for.
	 *
	 * @param object[] $rows Managed sites.
	 * @return object[] All of them when that cannot be read.
	 */
	public static function without_replaced( array $rows ) {
		$split = self::adjust_split(
			array(
				'holding'   => $rows,
				'abandoned' => array(),
			)
		);

		return $split['holding'];
	}

	/**
	 * @param mixed $ok Result; false stops the work.
	 * @return void
	 * @throws RuntimeException When false.
	 */
	private static function must( $ok ) {
		if ( false === $ok ) {
			throw new RuntimeException( 'storage' );
		}
	}
}
