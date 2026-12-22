<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RW_Maint_Bridge {
	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'init' ) );
	}

	public static function init() {
		self::load_dependencies();
		RW_Maint_DB::maybe_upgrade();
		RW_Maint_Cleanup::register();
		RW_Maint_Read_Model::register();
		RW_Maint_Events::register();
		RW_Maint_Observations::register();
		RW_Maint_Observation_Sources::register();
		RW_Maint_Backup_Storage::register();
		RW_Maint_Restore_Drill::register();
		RW_Maint_Uptime_Checks::register();
		RW_Maint_Vulnerabilities::register();
		RW_Maint_Windows::register();
		RW_Maint_MainWP::register();
		RW_Maint_MainWP_Client::register();
		RW_Maint_Update_Guard::register();
		RW_Connect_Gateway::register();
		RW_Connect_Diagnostics::register();
		RW_Maint_Settings::register();
		RW_Maint_Audit_Admin::register();
		RW_Maint_Dashboard::register();
		add_action( 'rest_api_init', array( 'RW_Maint_Rest_Controller', 'register_routes' ) );
		add_action( 'rest_api_init', array( 'RW_Connect_Rest', 'register_routes' ) );
	}

	public static function activate() {
		self::load_dependencies();
		RW_Maint_DB::create_tables();
	}

	private static function load_dependencies() {
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-db.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-sites.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-audit.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-redact.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-secret-box.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-nonce-store.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-security.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-idempotency.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-cleanup.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-mainwp.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-mainwp-client.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-mainwp-clients.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-site-snapshot.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-mainwp-status.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-read-model.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-events.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-observations.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-observation-sources.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-backup-storage.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-s3.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-restore-drill.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-uptime-checks.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-vulnerabilities.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-windows.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-health.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-report.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-update-guard.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-portal-client.php';
		require_once RW_MAINT_DIR . 'includes/connect/class-rw-connect-job-store.php';
		require_once RW_MAINT_DIR . 'includes/connect/class-rw-connect-gateway.php';
		require_once RW_MAINT_DIR . 'includes/connect/class-rw-connect-diagnostics.php';
		require_once RW_MAINT_DIR . 'includes/connect/class-rw-connect-rest.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-settings.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-audit-admin.php';
		require_once RW_MAINT_DIR . 'includes/class-rw-maint-dashboard.php';
		require_once RW_MAINT_DIR . 'includes/rest/class-rw-maint-rest-controller.php';
	}
}
