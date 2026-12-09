<?php
/**
 * First gateway executor: diagnostics.read (ReactWoo Connect P2-09).
 *
 * Read-only. Runs through the Phase 1 job lifecycle (entitlement and tenant
 * checks, one job per site, pause switch) and asks the portal, over the
 * signed hub channel, to fetch the site's connect.diagnostics/v1.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connect_Diagnostics {

	const CAPABILITY = 'diagnostics.read';
	const SCHEMA     = 'connect.diagnostics/v1';

	public static function register() {
		RW_Connect_Gateway::register_executor( self::CAPABILITY, array( __CLASS__, 'run' ) );
	}

	/**
	 * @param array<string,mixed> $job Job row.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function run( array $job ) {
		$site_id = isset( $job['portal_site_id'] ) ? (int) $job['portal_site_id'] : 0;
		if ( $site_id <= 0 ) {
			return new WP_Error( 'rw_connect_site', 'The job has no site.' );
		}

		$result = call_user_func( apply_filters( 'rw_connect_diagnostics_fetch', array( 'RW_Maint_Portal_Client', 'signed_get' ) ), '/reactwoo/v1/hub/sites/' . $site_id . '/diagnostics' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) || ! isset( $result['schema'], $result['site_id'] ) || self::SCHEMA !== $result['schema'] || (int) $result['site_id'] !== $site_id ) {
			return new WP_Error( 'rw_connect_diagnostics_invalid', 'The portal answered with unexpected diagnostics.' );
		}

		return $result;
	}
}
