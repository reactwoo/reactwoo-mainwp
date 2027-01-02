<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Sites {
	public static function create_pending_site( array $data ) {
		global $wpdb;

		$now   = current_time( 'mysql', true );
		$table = RW_DB::table( 'managed_sites' );

		$defaults = array(
			'status'        => 'pending',
			'report_enabled'=> 1,
			'created_at'    => $now,
			'updated_at'    => $now,
		);

		$payload = array_merge( $defaults, $data );
		$formats = self::build_formats( $payload );

		$inserted = $wpdb->insert( $table, $payload, $formats );
		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	public static function get_site( $site_id ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $site_id )
		);
	}

	/**
	 * Sites that use one of the plan's website slots: live sites and sites with
	 * a setup in progress. A site that never connected and has no open setup
	 * (a failed or abandoned attempt, a mistyped address) does not.
	 *
	 * @param int $subscription_id Subscription.
	 * @return int
	 */
	public static function count_sites_for_subscription( $subscription_id ) {
		$split = self::slot_split_for_subscription( $subscription_id );

		return count( $split['holding'] );
	}

	/**
	 * @param int $subscription_id Subscription.
	 * @return array{holding:object[],abandoned:object[]}
	 */
	public static function slot_split_for_subscription( $subscription_id ) {
		$rows = self::get_sites_by_subscription( (int) $subscription_id );
		$rows = is_array( $rows ) ? $rows : array();
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row->id;
		}
		$open = class_exists( 'RW_Connection_Attempts' ) ? RW_Connection_Attempts::open_site_ids( $ids ) : array();

		$split = RW_Connection_Orchestrator::slot_split( $rows, $open );

		// Dormant: the class is not loaded until customer reconnection is activated.
		return class_exists( 'RW_Site_Replacement', false ) ? RW_Site_Replacement::adjust_split( $split ) : $split;
	}

	public static function count_other_sites_for_subscription( $subscription_id, $except_site_id ) {
		global $wpdb;

		if ( class_exists( 'RW_Site_Replacement', false ) ) { // Dormant, as above.
			$others = array_filter(
				(array) self::get_sites_by_subscription( (int) $subscription_id ),
				static function ( $r ) use ( $except_site_id ) {
					return 'disconnected' !== $r->status && (int) $r->id !== (int) $except_site_id;
				}
			);
			return count( RW_Site_Replacement::without_replaced( $others ) );
		}

		$table = RW_DB::table( 'managed_sites' );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE subscription_id = %d AND id != %d AND status != %s",
				$subscription_id,
				$except_site_id,
				'disconnected'
			)
		);
	}

	public static function get_sites_by_user( $user_id ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id )
		);
	}

	public static function get_sites_by_subscription( $subscription_id, array $statuses = array() ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );

		$where  = array( 'subscription_id = %d' );
		$params = array( (int) $subscription_id );

		if ( ! empty( $statuses ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$where[]      = "status IN ({$placeholders})";
			$params       = array_merge( $params, array_map( 'strval', $statuses ) );
		}

		$where_sql = implode( ' AND ', $where );

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql}", $params )
		);
	}

	public static function update_user_by_subscription( $subscription_id, $user_id ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );
		$now   = current_time( 'mysql', true );

		$query = $wpdb->prepare(
			"UPDATE {$table} SET user_id = %d, updated_at = %s WHERE subscription_id = %d",
			(int) $user_id,
			$now,
			(int) $subscription_id
		);

		// Fenced writers (dormant, off by default): one deny-first run per site.
		if ( class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers() ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE subscription_id = %d", (int) $subscription_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			return class_exists( 'RW_Authority_Publisher' ) && is_array( $ids ) ? RW_Authority_Publisher::update_sites( $ids, array( 'user_id' => (int) $user_id, 'updated_at' => $now ) ) : 0;
		}

		// Authority transitions for every site of the subscription (dormant fence).
		$opened = class_exists( 'RW_Site_Authority' ) ? RW_Site_Authority::begin_subscription( (int) $subscription_id ) : array();
		if ( false === $opened ) {
			return 0; // Could not fence: refuse the change.
		}
		$changed = (int) $wpdb->query( $query );
		if ( class_exists( 'RW_Site_Authority' ) ) {
			RW_Site_Authority::end_all( $opened );
		}

		return $changed;
	}

	public static function get_stale_sites( $max_age_seconds ) {
		global $wpdb;

		$table  = RW_DB::table( 'managed_sites' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $max_age_seconds );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE (last_seen IS NULL OR last_seen < %s) AND status = %s ORDER BY last_seen ASC",
				$cutoff,
				'connected'
			)
		);
	}

	public static function query_sites( array $filters, $limit, $offset ) {
		global $wpdb;

		$table  = RW_DB::table( 'managed_sites' );
		$where  = array();
		$params = array();

		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$params[] = sanitize_text_field( $filters['status'] );
		}

		if ( ! empty( $filters['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = absint( $filters['user_id'] );
		}

		if ( ! empty( $filters['subscription_id'] ) ) {
			$where[]  = 'subscription_id = %d';
			$params[] = absint( $filters['subscription_id'] );
		}

		if ( ! empty( $filters['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[] = '(site_url LIKE %s OR site_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$count_sql = "SELECT COUNT(*) FROM {$table} {$where_sql}";
		$total     = $params ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : (int) $wpdb->get_var( $count_sql );

		$query_sql = "SELECT * FROM {$table} {$where_sql} ORDER BY updated_at DESC LIMIT %d OFFSET %d";
		$params_with_limit = array_merge( $params, array( (int) $limit, (int) $offset ) );
		$sites = $wpdb->get_results( $wpdb->prepare( $query_sql, $params_with_limit ) );

		return array( $sites, $total );
	}

	public static function update_site( $site_id, array $data ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );
		// Fenced writers (dormant, off by default): the whole update runs
		// deny-first on the shared authority rows, or is refused.
		if ( class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers() && RW_Site_Authority::touches_authority( $data ) ) {
			$data['updated_at'] = current_time( 'mysql', true );
			return class_exists( 'RW_Authority_Publisher' ) && RW_Authority_Publisher::update_site( (int) $site_id, $data );
		}

		// Authority transition around an authority change (dormant fence):
		// denial committed before the write, cleared only after it.
		$authority = class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::touches_authority( $data );
		$token     = $authority ? RW_Site_Authority::begin( (int) $site_id ) : '';
		if ( false === $token ) {
			return false; // Could not fence: refuse the change rather than leave old authority standing.
		}

		$data['updated_at'] = current_time( 'mysql', true );
		$formats            = self::build_formats( $data );

		$ok = (bool) $wpdb->update(
			$table,
			$data,
			array( 'id' => $site_id ),
			$formats,
			array( '%d' )
		);
		if ( $authority ) {
			RW_Site_Authority::end( (int) $site_id, $token );
		}

		return $ok;
	}

	public static function update_status_by_subscription( $subscription_id, $status, array $exclude_statuses = array( 'disconnected' ) ) {
		global $wpdb;

		$table = RW_DB::table( 'managed_sites' );
		$now   = current_time( 'mysql', true );

		$where_parts = array( 'subscription_id = %d' );
		$params      = array( (int) $subscription_id );

		if ( ! empty( $exclude_statuses ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $exclude_statuses ), '%s' ) );
			$where_parts[] = "status NOT IN ({$placeholders})";
			$params        = array_merge( $params, array_map( 'strval', $exclude_statuses ) );
		}

		if ( 'connected' === $status ) {
			$where_parts[] = '( connection_method IS NULL OR connection_method <> %s OR connection_state = %s )';
			$params[]      = 'v2';
			$params[]      = RW_Connection_State::CONNECTED;
		}

		$where_sql = implode( ' AND ', $where_parts );
		$values    = array_merge( array( $status, $now ), $params );
		$query     = $wpdb->prepare(
			"UPDATE {$table} SET status = %s, updated_at = %s WHERE {$where_sql}",
			$values
		);

		// Fenced writers (dormant, off by default): one deny-first run per
		// matching site. (A site whose status changes between this selection
		// and its own fenced write is still updated; its denial covers it.)
		if ( class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers() ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$where_sql}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table; placeholders built above.
			return class_exists( 'RW_Authority_Publisher' ) && is_array( $ids ) ? RW_Authority_Publisher::update_sites( $ids, array( 'status' => (string) $status, 'updated_at' => $now ) ) : 0;
		}

		// Authority transitions for every site of the subscription (dormant fence).
		$opened = class_exists( 'RW_Site_Authority' ) ? RW_Site_Authority::begin_subscription( (int) $subscription_id ) : array();
		if ( false === $opened ) {
			return 0; // Could not fence: refuse the change.
		}
		$changed = (int) $wpdb->query( $query );
		if ( class_exists( 'RW_Site_Authority' ) ) {
			RW_Site_Authority::end_all( $opened );
		}

		return $changed;
	}

	public static function update_identity( $site_id, array $identity ) {
		$allowed = array(
			'client_name',
			'client_email',
			'client_company',
			'client_phone',
			'client_locale',
			'report_email',
			'report_enabled',
		);

		$update = array();
		foreach ( $allowed as $field ) {
			if ( array_key_exists( $field, $identity ) ) {
				$update[ $field ] = $identity[ $field ];
			}
		}

		if ( empty( $update ) ) {
			return false;
		}

		return self::update_site( $site_id, $update );
	}

	public static function set_url_override( $site_id, $enabled ) {
		return self::update_site(
			$site_id,
			array(
				'enroll_url_override' => $enabled ? 1 : 0,
			)
		);
	}

	private static function column_formats() {
		return array(
			'id'               => '%d',
			'user_id'          => '%d',
			'subscription_id'  => '%d',
			'site_url'         => '%s',
			'site_name'        => '%s',
			'status'           => '%s',
			'fingerprint'      => '%s',
			'maint_site_id'    => '%d',
			'connector_version'=> '%s',
			'wp_version'       => '%s',
			'php_version'      => '%s',
			'timezone_string'  => '%s',
			'last_seen'        => '%s',
			'last_check_at'    => '%s',
			'last_sync_at'     => '%s',
			'last_reconnect_at'=> '%s',
			'enroll_url_override' => '%d',
			'client_name'      => '%s',
			'client_email'     => '%s',
			'client_company'   => '%s',
			'client_phone'     => '%s',
			'client_locale'    => '%s',
			'report_email'     => '%s',
			'report_enabled'   => '%d',
			'connection_state' => '%s',
			'connection_method'=> '%s',
			'connected_at'     => '%s',
			'last_connection_attempt_at' => '%s',
			'connection_error_code' => '%s',
			'connection_error_message' => '%s',
			'connector_protocol' => '%s',
			'mainwp_child_version' => '%s',
			'last_bootstrap_at'=> '%s',
			'created_at'       => '%s',
			'updated_at'       => '%s',
		);
	}

	private static function build_formats( array $data ) {
		$formats = self::column_formats();
		$result  = array();

		foreach ( $data as $key => $value ) {
			if ( isset( $formats[ $key ] ) ) {
				$result[] = $formats[ $key ];
				continue;
			}

			$result[] = is_int( $value ) ? '%d' : '%s';
		}

		return $result;
	}
}
