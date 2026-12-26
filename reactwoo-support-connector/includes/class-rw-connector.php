<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector {
	const HEARTBEAT_HOOK = 'rw_connector_heartbeat';
	const SECRET_OPTION  = RW_Connector_Signing::SECRET_OPTION;
	const SECRET_STATE   = RW_Connector_Signing::SECRET_STATE;

	public static function register() {
		self::load_dependencies();
		RW_Connector_Snapshot::register_hooks();
		RW_Connector_Updater::init();
		RW_Whitelabel::register();
		RW_Connector_Status_Page::register();
		RW_Connector_Support_Page::register();
		RW_Connector_Branding::register();
		RW_Connector_Backup_Destination::register();
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( self::HEARTBEAT_HOOK, array( __CLASS__, 'send_heartbeat' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_secret_notice' ) );
	}

	public static function activate() {
		// A site that is not enrolled has nothing to report.
		if ( self::get_site_id() ) {
			self::schedule_heartbeat();
		}
	}

	private static function load_dependencies() {
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-secret-box.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-nonce-store.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-rotation.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-origin.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-profile.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-diagnostics.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-signing.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-mainwp-child-adapter.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-component-installer.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-whitelabel.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-status-page.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-support-page.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-branding.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-backup-destination.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-bootstrap.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-updater.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-security-scan.php';
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-snapshot.php';
		// Loaded always so the site profile can say whether the native policy
		// check is available; the route itself is registered only on opt-in.
		require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-native-assessment-route.php';
	}

	public static function register_routes() {
		RW_Connector_Bootstrap::register_routes();
		RW_Component_Installer::register_routes();
		RW_Connector_Security_Scan::register_routes();
		// Only a site owner explicitly opting into staging QA exposes this route.
		if ( defined( 'RW_CONNECTOR_NATIVE_ASSESSMENT_ENABLED' ) && true === constant( 'RW_CONNECTOR_NATIVE_ASSESSMENT_ENABLED' ) ) {
			require_once RW_CONNECTOR_DIR . 'includes/class-rw-connector-native-assessment-route.php';
			RW_Connector_Native_Assessment_Route::register_routes();
		}

		RW_Connector_Snapshot::register_routes();
		RW_Connector_Rotation::register_routes();
		RW_Connector_Profile::register_routes();
		RW_Connector_Diagnostics::register_routes();
		RW_Connector_Branding::register_routes();
		RW_Connector_Backup_Destination::register_routes();

		register_rest_route(
			'reactwoo-connector/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function status( WP_REST_Request $request ) {
		$site_id = self::get_site_id();
		if ( ! $site_id ) {
			return new WP_Error( 'rw_connector_not_connected', 'Connector is not enrolled.', array( 'status' => 404 ) );
		}

		$verified = RW_Connector_Signing::verify_request( $request );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		return rest_ensure_response(
			array(
				'site_id'           => $site_id,
				'connector_version' => RW_CONNECTOR_VERSION,
				'remote_disabled'   => RW_Connector_Signing::remote_disabled(),
				'wp_version'        => get_bloginfo( 'version' ),
				'php_version'       => PHP_VERSION,
			)
		);
	}

	public static function send_heartbeat() {
		$site_id   = self::get_site_id();
		$secret    = self::get_site_secret();
		$portal_url = self::get_portal_url();

		if ( ! $site_id || ! $secret || ! $portal_url ) {
			return;
		}

		// A copy of a website (staging, a clone, a restored backup elsewhere)
		// still holds the original's connection key. It must not report as the
		// original, so it stays silent until it is reconnected or disconnected.
		if ( self::heartbeat_paused_for_copy() ) {
			return;
		}

		$route    = '/reactwoo/v1/sites/heartbeat';
		$endpoint = rtrim( $portal_url, '/' ) . '/index.php?rest_route=' . rawurlencode( $route );
		$timezone = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : (string) get_option( 'timezone_string' );
		$body     = wp_json_encode(
			array(
				'connector_version' => RW_CONNECTOR_VERSION,
				'remote_disabled'   => RW_Connector_Signing::remote_disabled(),
				'site_url'          => home_url(),
				'origin_changed'    => RW_Connector_Origin::changed(),
				'wp_version'        => get_bloginfo( 'version' ),
				'php_version'       => PHP_VERSION,
				'timezone_string'   => $timezone,
				'gmt_offset'        => (float) get_option( 'gmt_offset' ),
			)
		);

		$headers = RW_Connector_Signing::build_route_headers( 'POST', $route, $body, $site_id, $secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		self::handle_heartbeat_response( $response );
	}

	/**
	 * If the portal says this website was disconnected (for example while it was
	 * offline when the customer disconnected it), forget the connection. Only
	 * that exact answer clears anything; other errors are ignored.
	 *
	 * @param array|WP_Error $response Heartbeat response.
	 * @return bool Whether the enrolment was cleared.
	 */
	/**
	 * @return bool Whether this website's address differs from the one it was
	 *              connected at, so heartbeats are paused.
	 */
	public static function heartbeat_paused_for_copy() {
		return class_exists( 'RW_Connector_Origin' ) && RW_Connector_Origin::changed();
	}

	public static function handle_heartbeat_response( $response ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return false;
		}
		$code = isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
		if ( 403 !== $code ) {
			return false;
		}
		$data = json_decode( isset( $response['body'] ) ? (string) $response['body'] : '', true );
		if ( ! is_array( $data ) || ! isset( $data['code'] ) || 'rw_site_disconnected' !== $data['code'] ) {
			return false;
		}
		self::clear_enrolment();

		return true;
	}

	private static function schedule_heartbeat() {
		if ( wp_next_scheduled( self::HEARTBEAT_HOOK ) ) {
			return;
		}

		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HEARTBEAT_HOOK );
	}

	public static function persist_enrolment( $portal_url, $site_id, $secret, array $payload ) {
		self::store_connection( $portal_url, $site_id, $secret, $payload );
		self::schedule_heartbeat();
	}

	public static function clear_enrolment() {
		delete_option( 'rw_connector_portal_url' );
		delete_option( 'rw_connector_site_id' );
		delete_option( self::SECRET_OPTION );
		delete_option( self::SECRET_STATE );
		delete_option( RW_Connector_Signing::PREVIOUS_OPTION );
		delete_option( RW_Connector_Signing::PREVIOUS_UNTIL );
		delete_option( 'rw_connector_payload' );
		delete_option( 'rw_connector_connected_at' );
		delete_option( 'rw_connector_admin_login' );
		delete_option( RW_Connector_Origin::OPTION );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
		}
	}

	private static function store_connection( $portal_url, $site_id, $secret, array $payload ) {
		update_option( 'rw_connector_portal_url', esc_url_raw( $portal_url ), false );
		update_option( 'rw_connector_site_id', (int) $site_id, false );
		RW_Connector_Secret_Box::store( self::SECRET_OPTION, $secret );
		delete_option( self::SECRET_STATE );
		RW_Connector_Origin::record();
		delete_option( RW_Connector_Signing::PREVIOUS_OPTION );
		delete_option( RW_Connector_Signing::PREVIOUS_UNTIL );
		update_option( 'rw_connector_payload', wp_json_encode( $payload ), false );
		update_option( 'rw_connector_connected_at', current_time( 'mysql', true ), false );
	}

	private static function get_site_id() {
		return (int) get_option( 'rw_connector_site_id' );
	}

	/**
	 * The decrypted site secret, or '' when missing or unreadable.
	 *
	 * @return string
	 */
	public static function get_site_secret() {
		return RW_Connector_Signing::site_secret();
	}

	/**
	 * Admin notice when the stored connection key can no longer be read.
	 *
	 * @return void
	 */
	public static function render_secret_notice() {
		if ( (int) get_option( 'rw_connector_site_id' ) > 0 && RW_Connector_Origin::changed() && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'This website address has changed since it was connected to ReactWoo, so ReactWoo maintenance actions are paused here. If the site has moved, reconnect it from your ReactWoo account. If this is a copy (for example a staging site), disconnect it so it is not mistaken for the original.', 'reactwoo-support-connector' );
			echo '</p></div>';
		}

		if ( RW_Connector_Signing::remote_disabled() && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'ReactWoo remote access is turned off on this site. Maintenance actions from your ReactWoo account will be refused until it is turned back on.', 'reactwoo-support-connector' );
			echo '</p></div>';
		}

		if ( 'unreadable' !== get_option( self::SECRET_STATE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'ReactWoo maintenance is disconnected: the stored connection key can no longer be read, usually because the security keys in wp-config.php were changed. Reconnect this site from your ReactWoo account.', 'reactwoo-support-connector' );
		echo '</p></div>';
	}

	private static function get_portal_url() {
		return (string) get_option( 'rw_connector_portal_url' );
	}
}
