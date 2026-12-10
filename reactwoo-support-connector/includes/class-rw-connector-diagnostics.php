<?php
/**
 * Read-only diagnostics (ReactWoo Connect P2-09, capability diagnostics.read,
 * contract connect.diagnostics/v1).
 *
 * A signed GET that answers "is anything on this site obviously wrong?":
 * configuration and health facts only. No secrets, no personal data, no file
 * contents, no plugin list. It changes nothing.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Diagnostics {

	const SCHEMA = 'connect.diagnostics/v1';
	const ROUTE  = '/reactwoo-connector/v2/diagnostics';

	/** Cron events this late count as overdue. */
	const CRON_LATE = 3600;

	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/diagnostics',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function handle() {
		return self::build();
	}

	/**
	 * @param int|null $now Time.
	 * @return array<string,mixed>
	 */
	public static function build( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$home = function_exists( 'home_url' ) ? (string) home_url() : '';

		$checks = array(
			self::check( 'https', 0 === stripos( $home, 'https://' ), 'The website address uses HTTPS.', 'The website address does not use HTTPS.', 'warning' ),
			self::check( 'debug_display', ! ( self::truthy( 'WP_DEBUG' ) && self::debug_display_on() ), 'Errors are not shown to visitors.', 'WP_DEBUG is on and errors are shown to visitors.', 'critical' ),
			self::check( 'debug_log_public', ! self::debug_log_in_web_root(), 'The debug log is not in a public folder.', 'WP_DEBUG_LOG writes to wp-content/debug.log, which can be public.', 'warning' ),
			self::check( 'file_editor', self::truthy( 'DISALLOW_FILE_EDIT' ) || self::truthy( 'DISALLOW_FILE_MODS' ), 'The theme and plugin file editor is off.', 'The theme and plugin file editor is on.', 'notice' ),
			self::check( 'cron', self::cron_overdue( $now ) < 5, 'Scheduled tasks are running.', 'Several scheduled tasks are over an hour late.', 'warning' ),
			self::check( 'php_supported', version_compare( PHP_VERSION, '8.1', '>=' ), 'PHP is a supported version.', 'PHP is older than 8.1.', 'warning' ),
			self::check( 'search_visible', ! self::search_hidden(), 'Search engines can index the site.', 'The site asks search engines not to index it.', 'notice' ),
		);

		$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;

		return array(
			'schema'       => self::SCHEMA,
			'site_id'      => (int) get_option( 'rw_connector_site_id' ),
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'environment'  => array(
				'wp_version'         => (string) get_bloginfo( 'version' ),
				'php_version'        => PHP_VERSION,
				'memory_limit'       => (string) ( defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : ini_get( 'memory_limit' ) ),
				'max_execution_time' => (int) ini_get( 'max_execution_time' ),
				'multisite'          => function_exists( 'is_multisite' ) && is_multisite(),
				'object_cache'       => function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache(),
				'cron_disabled'      => self::truthy( 'DISABLE_WP_CRON' ),
				'theme'              => $theme ? substr( (string) $theme->get( 'Name' ), 0, 100 ) : '',
				'active_plugins'     => count( (array) get_option( 'active_plugins', array() ) ),
			),
			'cron'         => array(
				'overdue' => self::cron_overdue( $now ),
			),
			'checks'       => $checks,
		);
	}

	/**
	 * @param string $id       Check id.
	 * @param bool   $ok       Passed.
	 * @param string $pass     Text when it passes.
	 * @param string $fail     Text when it fails.
	 * @param string $severity notice|warning|critical when it fails.
	 * @return array{id:string,status:string,severity:string,message:string}
	 */
	private static function check( $id, $ok, $pass, $fail, $severity ) {
		return array(
			'id'       => $id,
			'status'   => $ok ? 'pass' : 'fail',
			'severity' => $ok ? 'none' : $severity,
			'message'  => $ok ? $pass : $fail,
		);
	}

	/**
	 * @param string $constant Constant.
	 * @return bool
	 */
	private static function truthy( $constant ) {
		return defined( $constant ) && (bool) constant( $constant );
	}

	/**
	 * WP_DEBUG_DISPLAY defaults to on when WP_DEBUG is on.
	 *
	 * @return bool
	 */
	private static function debug_display_on() {
		return ! defined( 'WP_DEBUG_DISPLAY' ) || (bool) constant( 'WP_DEBUG_DISPLAY' );
	}

	/**
	 * WP_DEBUG_LOG true (not a path) writes to wp-content/debug.log.
	 *
	 * @return bool
	 */
	private static function debug_log_in_web_root() {
		if ( ! self::truthy( 'WP_DEBUG' ) || ! defined( 'WP_DEBUG_LOG' ) ) {
			return false;
		}
		// Read through constant() so the value is not fixed by analysis stubs.
		$log = constant( 'WP_DEBUG_LOG' );
		if ( true === $log || '1' === (string) $log ) {
			return true;
		}
		if ( is_string( $log ) && '' !== $log && defined( 'ABSPATH' ) ) {
			$root = rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' );
			return 0 === strpos( str_replace( '\\', '/', $log ), $root . '/' );
		}

		return false;
	}

	/**
	 * Cron events more than an hour late.
	 *
	 * @param int $now Time.
	 * @return int
	 */
	private static function cron_overdue( $now ) {
		if ( self::truthy( 'DISABLE_WP_CRON' ) && ! function_exists( '_get_cron_array' ) ) {
			return 0;
		}
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$late  = 0;
		foreach ( (array) $crons as $time => $hooks ) {
			if ( is_numeric( $time ) && (int) $time < $now - self::CRON_LATE ) {
				$late += is_array( $hooks ) ? count( $hooks ) : 1;
			}
		}

		return $late;
	}

	/**
	 * @return bool
	 */
	private static function search_hidden() {
		return '0' === (string) get_option( 'blog_public', '1' );
	}
}
