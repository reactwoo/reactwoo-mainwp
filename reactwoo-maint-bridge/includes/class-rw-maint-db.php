<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_DB {
	const DB_VERSION = '1.8';

	/**
	 * True once this request knows the audit table is present.
	 *
	 * @var bool
	 */
	private static $audit_log_known = false;

	public static function table( $suffix ) {
		global $wpdb;

		return $wpdb->prefix . 'rw_maint_' . $suffix;
	}

	public static function maybe_upgrade() {
		$installed = get_option( 'rw_maint_db_version' );
		if ( self::DB_VERSION !== $installed || ! self::audit_log_ready() ) {
			self::create_tables();
			self::mark_audit_log_ready();
		}
	}

	/**
	 * Whether the audit table is known to exist without a SHOW TABLES on later requests.
	 *
	 * @return bool
	 */
	private static function audit_log_ready() {
		if ( self::$audit_log_known ) {
			return true;
		}

		$cached = get_transient( 'rw_maint_audit_log_ready' );
		if ( $cached ) {
			self::$audit_log_known = true;
			return true;
		}

		if ( self::table_exists( self::table( 'audit_log' ) ) ) {
			self::mark_audit_log_ready();
			return true;
		}

		return false;
	}

	private static function mark_audit_log_ready() {
		self::$audit_log_known = true;
		$ttl                   = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		set_transient( 'rw_maint_audit_log_ready', 1, $ttl );
	}

	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();

		$sites_table = self::table( 'sites' );
		$audit_table = self::table( 'audit_log' );
		$idem_table  = self::table( 'idempotency' );
		$jobs_table  = self::table( 'connect_jobs' );
		$model_table = self::table( 'read_model' );
		$obs_table   = self::table( 'observations' );
		$roll_table  = self::table( 'rollups' );
		$out_table   = self::table( 'event_outbox' );

		$sites_sql = "CREATE TABLE {$sites_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			subscription_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			site_url VARCHAR(255) NOT NULL,
			mainwp_site_id BIGINT(20) UNSIGNED DEFAULT NULL,
			status ENUM('active','suspended','disconnected','error') NOT NULL DEFAULT 'active',
			client_name VARCHAR(190) DEFAULT NULL,
			client_email VARCHAR(190) DEFAULT NULL,
			client_company VARCHAR(190) DEFAULT NULL,
			client_locale VARCHAR(10) DEFAULT NULL,
			report_email VARCHAR(190) DEFAULT NULL,
			report_enabled TINYINT(1) NOT NULL DEFAULT 1,
			last_backup_ref VARCHAR(64) DEFAULT NULL,
			last_backup_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY portal_site_id (portal_site_id),
			KEY subscription_id (subscription_id),
			KEY user_id (user_id),
			KEY status (status)
		) {$charset_collate};";

		$audit_sql = "CREATE TABLE {$audit_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(190) NOT NULL,
			portal_site_id BIGINT(20) UNSIGNED DEFAULT NULL,
			subscription_id BIGINT(20) UNSIGNED DEFAULT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			message LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY portal_site_id (portal_site_id),
			KEY subscription_id (subscription_id),
			KEY user_id (user_id)
		) {$charset_collate};";

		$idem_sql = "CREATE TABLE {$idem_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			idempotency_key VARCHAR(128) NOT NULL,
			body_hash CHAR(64) NOT NULL,
			http_status SMALLINT NOT NULL DEFAULT 0,
			response_body LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idempotency_key (idempotency_key)
		) {$charset_collate};";

		$jobs_sql = "CREATE TABLE {$jobs_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id CHAR(26) NOT NULL,
			idempotency_key VARCHAR(128) NOT NULL,
			args_hash CHAR(64) NOT NULL,
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			tenant_id BIGINT(20) UNSIGNED NOT NULL,
			capability VARCHAR(48) NOT NULL,
			args LONGTEXT DEFAULT NULL,
			state VARCHAR(20) NOT NULL,
			attempts INT(10) UNSIGNED NOT NULL DEFAULT 0,
			actor VARCHAR(64) DEFAULT NULL,
			error_code VARCHAR(64) DEFAULT NULL,
			result LONGTEXT DEFAULT NULL,
			run_after DATETIME NOT NULL,
			started_at DATETIME DEFAULT NULL,
			finished_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_id (job_id),
			UNIQUE KEY idempotency_key (idempotency_key),
			KEY state_run (state, run_after),
			KEY site_state (portal_site_id, state)
		) {$charset_collate};";

		$model_sql = "CREATE TABLE {$model_table} (
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			mainwp_site_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			freshness VARCHAR(10) NOT NULL,
			source_synced_at DATETIME DEFAULT NULL,
			fetched_at DATETIME NOT NULL,
			summary_hash CHAR(64) NOT NULL,
			summary LONGTEXT NOT NULL,
			PRIMARY KEY  (portal_site_id),
			KEY fetched_at (fetched_at),
			KEY freshness (freshness)
		) {$charset_collate};";

		$obs_sql = "CREATE TABLE {$obs_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			kind VARCHAR(20) NOT NULL,
			state VARCHAR(16) NOT NULL,
			source VARCHAR(32) NOT NULL,
			detail VARCHAR(191) NOT NULL DEFAULT '',
			value_num DECIMAL(10,2) DEFAULT NULL,
			observed_at DATETIME DEFAULT NULL,
			recorded_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY site_kind_time (portal_site_id, kind, recorded_at),
			KEY recorded_at (recorded_at)
		) {$charset_collate};";

		$roll_sql = "CREATE TABLE {$roll_table} (
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			kind VARCHAR(20) NOT NULL,
			hour_start DATETIME NOT NULL,
			up_s INT UNSIGNED NOT NULL DEFAULT 0,
			down_s INT UNSIGNED NOT NULL DEFAULT 0,
			unknown_s INT UNSIGNED NOT NULL DEFAULT 0,
			unmonitored_s INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (portal_site_id, kind, hour_start),
			KEY hour_start (hour_start)
		) {$charset_collate};";

		// M5: durable event outbox. A row is deleted only when the portal
		// acknowledges the event; dead rows are kept for a person to look at.
		$out_sql = "CREATE TABLE {$out_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			dedupe_key VARCHAR(64) NOT NULL,
			event_type VARCHAR(32) NOT NULL,
			portal_site_id BIGINT(20) UNSIGNED NOT NULL,
			payload LONGTEXT NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'pending',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME NOT NULL,
			lease_token VARCHAR(32) DEFAULT NULL,
			lease_until DATETIME DEFAULT NULL,
			last_error VARCHAR(191) NOT NULL DEFAULT '',
			dead_reason VARCHAR(20) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY status_next (status, next_attempt_at)
		) {$charset_collate};";

		dbDelta( $sites_sql );
		dbDelta( $audit_sql );
		dbDelta( $idem_sql );
		dbDelta( $jobs_sql );
		dbDelta( $model_sql );
		dbDelta( $obs_sql );
		dbDelta( $roll_sql );
		dbDelta( $out_sql );

		update_option( 'rw_maint_db_version', self::DB_VERSION );
	}

	public static function table_exists( $table ) {
		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return $found === $table;
	}
}
