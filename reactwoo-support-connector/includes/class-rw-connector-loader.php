<?php
/**
 * Decides, per request, whether the connector needs to load at all.
 *
 * A logged-out visitor viewing a page needs nothing from the connector, so on
 * those requests only this small class is read and a few hooks are added. The
 * rest of the plugin loads for admin, cron, WP-CLI and REST requests and for
 * logged-in visitors (the admin bar shows update counts), or as soon as one of
 * the connector's own scheduled hooks fires.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Loader {

	/** Hooks that need the full plugin. A priority-0 callback loads it; the real handler runs at its usual later priority in the same call. */
	const LAZY_HOOKS = array( 'rest_api_init', 'rw_connector_heartbeat', 'rw_connector_snapshot_run' );

	/** @var bool */
	private static $loaded = false;

	/**
	 * @param string $file Main plugin file.
	 * @return void
	 */
	public static function boot( $file ) {
		register_activation_hook( $file, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( $file, array( __CLASS__, 'deactivate' ) );

		if ( self::needs_full_load() ) {
			self::load();
			return;
		}

		add_action( 'init', array( __CLASS__, 'load_for_logged_in_user' ), 0 );
		// The login page is public, so the full plugin does not load there.
		// Only the branding class is read, to style the login logo.
		add_action( 'login_init', array( __CLASS__, 'load_login_branding' ), 0 );
		foreach ( self::LAZY_HOOKS as $hook ) {
			add_action( $hook, array( __CLASS__, 'load' ), 0 );
		}
	}

	/**
	 * @return bool
	 */
	public static function needs_full_load() {
		return ( function_exists( 'is_admin' ) && is_admin() )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * @return void
	 */
	public static function load_for_logged_in_user() {
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			self::load();
		}
	}

	/**
	 * wp-login.php: only the login branding.
	 *
	 * @return void
	 */
	public static function load_login_branding() {
		if ( self::$loaded ) {
			return;
		}
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-branding.php';
		RW_Connector_Branding::register_login();
	}

	/**
	 * Load and register the whole plugin, once.
	 *
	 * @return void
	 */
	public static function load() {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector.php';
		RW_Connector::register();
	}

	/**
	 * @return bool
	 */
	public static function is_loaded() {
		return self::$loaded;
	}

	/**
	 * @return void
	 */
	public static function activate() {
		self::load();
		RW_Connector::activate();
	}

	/**
	 * Stop the hourly heartbeat while the plugin is inactive; it is scheduled
	 * again on activation if the site is enrolled.
	 *
	 * @return void
	 */
	public static function deactivate() {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'rw_connector_heartbeat' );
		}
	}
}
