<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_DB {
	const DB_VERSION = '1.14'; // 1.11: Security Core outbox (#90); 1.12: support reservations (#93); 1.13: settlement plans and ledger slice keys (#93 R2); 1.14: site authority epochs (dormant).

	public static function table( $suffix ) {
		global $wpdb;

		return $wpdb->prefix . 'rw_' . $suffix;
	}

	public static function maybe_upgrade() {
		$installed = (string) get_option( 'rw_portal_db_version' );
		if ( self::DB_VERSION === $installed ) {
			return;
		}

		$upgrade = static function () use ( $installed ) {
			self::create_tables();

			if ( '' === $installed || version_compare( $installed, '1.4', '<' ) ) {
				self::backfill_connection_state();
			}
		};
		// Fenced writers (dormant switch, off by default): a schema upgrade
		// and its backfill change authority data outside the fenced writers,
		// so they run inside a maintenance window (every site denied, then
		// republished from fresh facts). If the window cannot be opened the
		// upgrade waits for a later request.
		if ( class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers() ) {
			if ( class_exists( 'RW_Authority_Publisher' ) && RW_Authority_Publisher::connection() ) {
				// QA #110 M110-3: closing the window republishes every site,
				// which reads subscriptions. On plugins_loaded WooCommerce
				// Subscriptions is not initialised (wcs_get_subscription()
				// throws), every republish rolls back, and all sites stay
				// denied. Run the windowed upgrade once WordPress has loaded.
				if ( function_exists( 'did_action' ) && ! did_action( 'wp_loaded' ) ) {
					if ( function_exists( 'add_action' ) && false === has_action( 'wp_loaded', array( __CLASS__, 'maybe_upgrade' ) ) ) { // Priority 0 is a valid result.
						add_action( 'wp_loaded', array( __CLASS__, 'maybe_upgrade' ), 0, 0 );
					}
					return;
				}
				if ( RW_Authority_Publisher::maintenance( 'db-upgrade', $upgrade ) ) {
					delete_option( 'rw_portal_db_upgrade_deferred' );
				} else {
					update_option( 'rw_portal_db_upgrade_deferred', self::DB_VERSION, false );
				}
				return;
			}
			// QA #110 M110-1: with the authority store present but no usable
			// publisher (class not loaded, or no verified connection), an
			// upgrade would change authority data unfenced. Fail closed: wait,
			// and leave a visible marker. With no store there is nothing to fence.
			if ( self::authority_store_present() ) {
				update_option( 'rw_portal_db_upgrade_deferred', self::DB_VERSION, false );
				return;
			}
		}
		$upgrade();
	}

	/**
	 * Whether the shared authority store (Flow #15) exists in this database.
	 *
	 * @return bool
	 */
	private static function authority_store_present() {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'rwf_sec_authority_portal';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema probe, must not be cached.
		return is_string( $found ) && $table === $found;
	}

	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate     = $wpdb->get_charset_collate();
		$managed_sites_table = self::table( 'managed_sites' );
		$tokens_table        = self::table( 'site_tokens' );
		$audit_table         = self::table( 'audit_log' );
		$ledger_table        = self::table( 'support_ledger' );
		$sec_sites_table     = self::table( 'security_sites' );
		$sec_runs_table      = self::table( 'security_runs' );
		$sec_outbox_table    = self::table( 'security_outbox' );

		$managed_sites_sql = "CREATE TABLE {$managed_sites_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL,
			site_url VARCHAR(255) NOT NULL,
			site_name VARCHAR(190) NOT NULL,
			status ENUM('pending','connected','suspended','disconnected','error') NOT NULL DEFAULT 'pending',
			fingerprint VARCHAR(128) DEFAULT NULL,
			maint_site_id BIGINT(20) UNSIGNED DEFAULT NULL,
			connector_version VARCHAR(50) DEFAULT NULL,
			wp_version VARCHAR(50) DEFAULT NULL,
			php_version VARCHAR(50) DEFAULT NULL,
			timezone_string VARCHAR(64) DEFAULT NULL,
			last_seen DATETIME DEFAULT NULL,
			last_check_at DATETIME DEFAULT NULL,
			last_sync_at DATETIME DEFAULT NULL,
			last_reconnect_at DATETIME DEFAULT NULL,
			enroll_url_override TINYINT(1) NOT NULL DEFAULT 0,
			client_name VARCHAR(190) DEFAULT NULL,
			client_email VARCHAR(190) DEFAULT NULL,
			client_company VARCHAR(190) DEFAULT NULL,
			client_phone VARCHAR(50) DEFAULT NULL,
			client_locale VARCHAR(10) DEFAULT NULL,
			report_email TEXT DEFAULT NULL,
			report_enabled TINYINT(1) NOT NULL DEFAULT 1,
			connection_state VARCHAR(32) NOT NULL DEFAULT 'not_started',
			connection_method VARCHAR(32) DEFAULT NULL,
			connected_at DATETIME DEFAULT NULL,
			last_connection_attempt_at DATETIME DEFAULT NULL,
			connection_error_code VARCHAR(64) DEFAULT NULL,
			connection_error_message VARCHAR(255) DEFAULT NULL,
			connector_protocol VARCHAR(16) DEFAULT NULL,
			mainwp_child_version VARCHAR(50) DEFAULT NULL,
			last_bootstrap_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY subscription_id (subscription_id),
			KEY status (status),
			KEY connection_state (connection_state)
		) {$charset_collate};";

		$attempts_table    = self::table( 'connection_attempts' );
		$attempts_sql      = "CREATE TABLE {$attempts_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			public_id CHAR(36) NOT NULL,
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL,
			expected_site_url VARCHAR(255) NOT NULL,
			rest_root VARCHAR(255) DEFAULT NULL,
			app_id CHAR(36) DEFAULT NULL,
			state_hash CHAR(64) NOT NULL,
			challenge_hash CHAR(64) DEFAULT NULL,
			challenge_used_at DATETIME DEFAULT NULL,
			status VARCHAR(32) NOT NULL DEFAULT 'awaiting_authorisation',
			attempt_count INT UNSIGNED NOT NULL DEFAULT 1,
			expires_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			completed_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY public_id (public_id),
			UNIQUE KEY state_hash (state_hash),
			KEY managed_site_id (managed_site_id),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		$tokens_sql = "CREATE TABLE {$tokens_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			token_hash CHAR(64) NOT NULL,
			expires_at DATETIME NOT NULL,
			used_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY managed_site_id (managed_site_id),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		$audit_sql = "CREATE TABLE {$audit_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(190) NOT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			subscription_id BIGINT(20) UNSIGNED DEFAULT NULL,
			managed_site_id BIGINT(20) UNSIGNED DEFAULT NULL,
			message LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY user_id (user_id),
			KEY subscription_id (subscription_id),
			KEY managed_site_id (managed_site_id)
		) {$charset_collate};";

		$ledger_sql = "CREATE TABLE {$ledger_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			managed_site_id BIGINT(20) UNSIGNED DEFAULT NULL,
			order_id BIGINT(20) UNSIGNED DEFAULT NULL,
			order_item_id BIGINT(20) UNSIGNED DEFAULT NULL,
			minutes_delta INT NOT NULL,
			credit_type ENUM('plan_allowance','purchased','usage','adjustment','expiry') NOT NULL,
			reference VARCHAR(190) NOT NULL DEFAULT '',
			service_host VARCHAR(190) NOT NULL DEFAULT '',
			expires_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			reservation_id BIGINT(20) UNSIGNED DEFAULT NULL,
			slice_key VARCHAR(80) DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slice_key (slice_key),
			KEY user_id (user_id),
			KEY subscription_id (subscription_id),
			KEY credit_lookup (subscription_id, credit_type, reference),
			KEY order_item_id (order_item_id),
			KEY reservation_id (reservation_id)
		) {$charset_collate};";

		// Native security assessments (RW_Security_Assessments): per-site
		// opt-in and cadence, and the run history.
		$sec_sites_sql = "CREATE TABLE {$sec_sites_table} (
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			enabled TINYINT(1) NOT NULL DEFAULT 0,
			consent_user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			consent_at DATETIME DEFAULT NULL,
			cadence VARCHAR(16) NOT NULL DEFAULT 'off',
			next_due_at DATETIME DEFAULT NULL,
			connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown',
			last_run_id BIGINT(20) UNSIGNED DEFAULT NULL,
			last_success_at DATETIME DEFAULT NULL,
			consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
			paused_reason VARCHAR(190) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (managed_site_id),
			KEY due (enabled, next_due_at)
		) {$charset_collate};";

		$sec_runs_sql = "CREATE TABLE {$sec_runs_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			run_uid CHAR(32) NOT NULL,
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL,
			kind VARCHAR(32) NOT NULL,
			run_trigger VARCHAR(16) NOT NULL,
			slot VARCHAR(40) NOT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			attempt INT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME NOT NULL,
			lease_token CHAR(32) DEFAULT NULL,
			lease_until DATETIME DEFAULT NULL,
			request_id CHAR(32) DEFAULT NULL,
			started_at DATETIME DEFAULT NULL,
			received_at DATETIME DEFAULT NULL,
			finished_at DATETIME DEFAULT NULL,
			observed_at DATETIME DEFAULT NULL,
			result TEXT DEFAULT NULL,
			response_sha256 CHAR(64) DEFAULT NULL,
			submission_result TEXT DEFAULT NULL,
			error_code VARCHAR(64) NOT NULL DEFAULT '',
			submission_state VARCHAR(16) NOT NULL DEFAULT 'none',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY run_uid (run_uid),
			UNIQUE KEY site_slot (managed_site_id, kind, slot),
			KEY due (status, next_attempt_at),
			KEY site_created (managed_site_id, created_at)
		) {$charset_collate};";

		// Results waiting for Security Core (RW_Security_Submissions): deleted
		// only on an acknowledgement; dead rows keep their reason.
		$sec_outbox_sql = "CREATE TABLE {$sec_outbox_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			run_id BIGINT(20) UNSIGNED NOT NULL,
			run_uid CHAR(32) NOT NULL,
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			source_revision VARCHAR(40) NOT NULL,
			payload TEXT NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'pending',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME NOT NULL,
			lease_token CHAR(32) DEFAULT NULL,
			lease_until DATETIME DEFAULT NULL,
			last_error VARCHAR(191) NOT NULL DEFAULT '',
			dead_reason VARCHAR(20) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY run_id (run_id),
			KEY status_next (status, next_attempt_at)
		) {$charset_collate};";

		dbDelta( $managed_sites_sql );
		dbDelta( $attempts_sql );
		dbDelta( $tokens_sql );
		dbDelta( $audit_sql );
		dbDelta( $ledger_sql );
		dbDelta( $sec_sites_sql );
		dbDelta( $sec_runs_sql );
		dbDelta( $sec_outbox_sql );

		// Minutes held for an approved quote until the work is done (1.12).
		// Settlement writes ordinary usage rows tagged with reservation_id.
		$reservations_table = self::table( 'support_reservations' );
		$reservations_sql   = "CREATE TABLE {$reservations_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			quote_uid VARCHAR(64) NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			managed_site_id BIGINT(20) UNSIGNED NOT NULL,
			service_host VARCHAR(190) NOT NULL,
			minutes INT NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'reserved',
			settled_minutes INT DEFAULT NULL,
			unallocated_minutes INT DEFAULT NULL,
			release_reason VARCHAR(40) NOT NULL DEFAULT '',
			expires_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			closed_at DATETIME DEFAULT NULL,
			closed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			settle_plan LONGTEXT DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY quote_uid (quote_uid),
			KEY owner_status (user_id, status),
			KEY host_status (service_host, status)
		) {$charset_collate};";
		dbDelta( $reservations_sql );

		// Security authority for the Flow fence (1.14, dormant): row 0 is the
		// portal (pause epoch, credential generation, epoch counter); other
		// rows are sites. Transitions are writer-owned denials. Nothing is
		// provisioned here, and the degraded flag is never cleared here:
		// only RW_Site_Authority::provision() does either.
		$authority_table = self::table( 'site_authority' );
		$authority_sql   = "CREATE TABLE {$authority_table} (
			site_id BIGINT(20) UNSIGNED NOT NULL,
			epoch BIGINT(20) UNSIGNED NOT NULL DEFAULT 1,
			fingerprint VARCHAR(64) NOT NULL DEFAULT '',
			credential_generation CHAR(32) NOT NULL DEFAULT '',
			issued BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (site_id)
		) ENGINE=InnoDB {$charset_collate};";
		dbDelta( $authority_sql );
		$transitions_table = self::table( 'site_authority_transitions' );
		$transitions_sql   = "CREATE TABLE {$transitions_table} (
			token CHAR(32) NOT NULL,
			site_id BIGINT(20) UNSIGNED NOT NULL,
			started_at DATETIME NOT NULL,
			PRIMARY KEY  (token),
			KEY site_id (site_id)
		) ENGINE=InnoDB {$charset_collate};";
		dbDelta( $transitions_sql );

		update_option( 'rw_portal_db_version', self::DB_VERSION );
	}

	/**
	 * Existing V1 rows keep their customer meaning. New provisioning uses connection_state.
	 */
	public static function backfill_connection_state() {
		global $wpdb;

		$table = self::table( 'managed_sites' );
		if ( ! self::table_exists( $table ) ) {
			return;
		}

		$wpdb->query(
			"UPDATE {$table}
			SET connection_state = 'connected', connection_method = 'v1_token'
			WHERE status IN ('connected','suspended')
				AND (connection_state = '' OR connection_state = 'not_started')"
		);

		$wpdb->query(
			"UPDATE {$table}
			SET connection_state = 'failed'
			WHERE status = 'error'
				AND (connection_state = '' OR connection_state = 'not_started')"
		);
	}

	public static function table_exists( $table ) {
		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return $found === $table;
	}
}
