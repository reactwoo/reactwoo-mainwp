<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RW_Portal {
	const DB_VERSION = '1.0';

	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'init' ) );
	}

	public static function init() {
		self::load_dependencies();
		RW_DB::maybe_upgrade();
		RW_Site_Authority::register(); // Dormant: records authority epochs only.
		RW_Tokens::register();
		RW_Subscriptions::register();
		RW_Support_Allowance::register();
		RW_Support_Credits::register();
		RW_Support_Offers::register();
		RW_Support_Purchase::register();
		RW_Portal_Admin_Menu::register();
		RW_Portal_Settings::register();
		RW_Portal_Account::register();
		RW_Portal_Reports::register();
		RW_Security_Assessments::register();
		RW_Portal_Customer_Actions::register();
		RW_Portal_Identity_Sync::register();
		RW_Portal_Audit_Admin::register();
		RW_Portal_Dashboard::register();
		RW_Portal_Sites_Admin::register();
		RW_Site_Profile::register();
		RW_Site_Reconcile::register();
		RW_Agency_Branding::register();
		RW_Email_Sender::register();
		RW_Support_Site_Admin::register();
		RW_Connection_Orchestrator::register();
		RW_Maintenance_Emails::register();
		RW_Temporary_Access::register();
		add_action( 'rest_api_init', array( 'RW_Rest_Controller', 'register_routes' ) );
	}

	public static function activate() {
		self::load_dependencies();
		RW_DB::create_tables();
		RW_Portal_Account::activate();
	}

	/**
	 * Plugin deactivated: remove scheduled work (security checks tick, QA L3).
	 *
	 * @return void
	 */
	public static function deactivate() {
		if ( class_exists( 'RW_Security_Assessments' ) ) {
			RW_Security_Assessments::unschedule();
		} else {
			wp_clear_scheduled_hook( 'rw_security_assessments_tick' );
		}
	}

	private static function load_dependencies() {
		require_once RW_PORTAL_DIR . 'includes/class-rw-db.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-connection-state.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-maintenance-plans.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-balance.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-ledger.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-sites.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-site-admin.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-allowance.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-credits.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-offers.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-purchase.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-subscription-policy.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-account-access.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-redact.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-rest-url.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-maintenance-entitlements.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-url.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-wordpress-client.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-connection-attempts.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-credential-vault.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-maintenance-emails.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-temporary-access.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-connection-orchestrator.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-sites.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-secret-box.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-nonce-store.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-secrets.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-origin.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-profile.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-reconcile.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-diagnostics.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-hub-events.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-agency-branding.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-email-sender.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-backup-destination.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-entitlement.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-site-authority.php'; // Dormant: records epochs; no route or fence uses it.
		require_once RW_PORTAL_DIR . 'includes/class-rw-authority-publisher.php'; // Dormant: used only when RW_AUTHORITY_FENCED_WRITERS is on (QA #110 M110-1).
		require_once RW_PORTAL_DIR . 'includes/class-rw-authority-scheduled.php'; // Dormant: registered only when RW_AUTHORITY_FENCED_WRITERS is on.
		require_once RW_PORTAL_DIR . 'includes/class-rw-authority-marker-sender.php'; // Dormant: never scheduled; sends only when RW_AUTHORITY_MARKER_OUTBOX and fenced writers are on.
		require_once RW_PORTAL_DIR . 'includes/class-rw-tokens.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-identity.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-security.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-audit.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-subscriptions.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-maint-client.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-maintenance-status.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-reports.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-admin-menu.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-settings.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-account.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-customer-actions.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-support-requests.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-identity-sync.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-audit-admin.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-dashboard.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-portal-sites-admin.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-security-assessments.php';
		require_once RW_PORTAL_DIR . 'includes/class-rw-security-checks-panel.php';
		require_once RW_PORTAL_DIR . 'includes/rest/class-rw-rest-controller.php';
	}
}
