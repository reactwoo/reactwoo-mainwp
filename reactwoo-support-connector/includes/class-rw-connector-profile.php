<?php
/**
 * Site profile and capability registry (Connect contract C1,
 * connect.site_profile/v1).
 *
 * A signed, read-only answer to "what is this site and what may ReactWoo do
 * on it". It holds versions and supported-product details only: no secrets,
 * no personal data, no full plugin list. Each capability carries a state so
 * the gateway can decide before it offers or runs anything.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Profile {

	const SCHEMA = 'connect.site_profile/v1';
	const ROUTE  = '/reactwoo-connector/v2/profile';

	/**
	 * Capability ids, their version, and whether they change the site.
	 */
	const CAPABILITIES = array(
		'diagnostics.read'   => array( 'version' => 1, 'writes' => false ),
		'snapshot.create'    => array( 'version' => 1, 'writes' => true ),
		'security.scan'      => array( 'version' => 1, 'writes' => true ),
		'components.install' => array( 'version' => 1, 'writes' => true ),
		'key.rotate'         => array( 'version' => 1, 'writes' => true ),
	);

	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/profile',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * @return array
	 */
	public static function handle() {
		return self::build();
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function build() {
		$origin_changed = class_exists( 'RW_Connector_Origin' ) && RW_Connector_Origin::changed();

		return array(
			'schema'            => self::SCHEMA,
			'site_id'           => (int) get_option( 'rw_connector_site_id' ),
			'protocol'          => 'v3',
			'connector_version' => RW_CONNECTOR_VERSION,
			'origin'            => function_exists( 'home_url' ) ? (string) home_url() : '',
			'environment'       => $origin_changed ? 'clone' : self::environment(),
			'wp_version'        => (string) get_bloginfo( 'version' ),
			'php_version'       => PHP_VERSION,
			'multisite'         => function_exists( 'is_multisite' ) && is_multisite(),
			'builder'           => array(
				'elementor'     => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '',
				'elementor_pro' => defined( 'ELEMENTOR_PRO_VERSION' ) ? (string) ELEMENTOR_PRO_VERSION : '',
				'atomic'        => defined( 'RWA_VERSION' ) ? (string) RWA_VERSION : '',
				'atomic_pro'    => defined( 'RWAP_VERSION' ) ? (string) RWAP_VERSION : '',
			),
			'woocommerce'       => array(
				'version' => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
				'hpos'    => self::hpos_enabled(),
			),
			'maintenance'       => array(
				'child_active'   => class_exists( 'RW_MainWP_Child_Adapter' ) && RW_MainWP_Child_Adapter::is_active(),
				'child_version'  => defined( 'MAINWP_CHILD_VERSION' ) ? (string) MAINWP_CHILD_VERSION : '',
				'reports_active' => self::plugin_active( 'mainwp-child-reports/mainwp-child-reports.php' ),
			),
			'capabilities'      => self::capabilities( $origin_changed ),
			'generated_at'      => gmdate( 'c' ),
		);
	}

	/**
	 * @param bool $origin_changed Clone or move detected.
	 * @return array<int,array<string,mixed>>
	 */
	public static function capabilities( $origin_changed = false ) {
		$owner_off = class_exists( 'RW_Connector_Signing' ) && RW_Connector_Signing::remote_disabled();
		$out       = array();
		foreach ( self::CAPABILITIES as $id => $meta ) {
			$state = self::base_state( $id );
			if ( 'enabled' === $state && $meta['writes'] ) {
				if ( $owner_off ) {
					$state = 'disabled_by_owner';
				} elseif ( $origin_changed ) {
					$state = 'disabled_origin_changed';
				}
			}
			$out[] = array(
				'id'      => $id,
				'version' => (int) $meta['version'],
				'state'   => $state,
			);
		}
		// Native policy assessment (MainWP #73): opt-in by wp-config constant.
		// Advertises the result revision and response-signature version. A
		// capability is not authorisation to scan.
		if ( class_exists( 'RW_Connector_Native_Assessment_Route' ) ) {
			$state = RW_Connector_Native_Assessment_Route::enabled() ? 'enabled' : 'available_not_enabled';
			if ( 'enabled' === $state && $owner_off ) {
				$state = 'disabled_by_owner';
			} elseif ( 'enabled' === $state && $origin_changed ) {
				$state = 'disabled_origin_changed';
			}
			$out[] = array(
				'id'                 => 'security.native_policy',
				'version'            => 1,
				'state'              => $state,
				'revision'           => RW_Connector_Security_Assessment::REVISION,
				'response_signature' => RW_Connector_Native_Assessment_Route::SIGNATURE_VERSION,
			);
		}

		return $out;
	}

	/**
	 * Whether this site can perform a capability at all.
	 *
	 * @param string $id Capability.
	 * @return string enabled|unsupported
	 */
	private static function base_state( $id ) {
		switch ( $id ) {
			case 'snapshot.create':
				return class_exists( 'ZipArchive' ) ? 'enabled' : 'unsupported';
			case 'security.scan':
				return class_exists( 'wfScanEngine' ) && method_exists( 'wfScanEngine', 'startScan' ) ? 'enabled' : 'unsupported';
			default:
				return 'enabled';
		}
	}

	/**
	 * @return string production|staging|development|local
	 */
	private static function environment() {
		$type = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';

		return in_array( $type, array( 'production', 'staging', 'development', 'local' ), true ) ? $type : 'production';
	}

	/**
	 * @return bool
	 */
	private static function hpos_enabled() {
		$util = 'Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( class_exists( $util ) && method_exists( $util, 'custom_orders_table_usage_is_enabled' ) ) {
			return (bool) call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) );
		}

		return false;
	}

	/**
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private static function plugin_active( $file ) {
		$active = (array) get_option( 'active_plugins', array() );

		return in_array( $file, $active, true );
	}
}
