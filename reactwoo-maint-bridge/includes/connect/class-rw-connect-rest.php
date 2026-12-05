<?php
/**
 * REST API for the Connect gateway (namespace reactwoo-connect/v1).
 *
 * Only the Support Portal can call it, signed with the shared hub secret.
 * Every call is a POST so the tenant id is inside the signed body.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connect_Rest {

	const NS = 'reactwoo-connect/v1';

	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/jobs',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create' ),
				'permission_callback' => array( 'RW_Maint_Security', 'verify_signed_request' ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<job_id>[a-f0-9]{26})/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( 'RW_Maint_Security', 'verify_signed_request' ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<job_id>[a-f0-9]{26})/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cancel' ),
				'permission_callback' => array( 'RW_Maint_Security', 'verify_signed_request' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create( WP_REST_Request $request ) {
		return self::respond( RW_Connect_Gateway::create( (array) $request->get_json_params() ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function status( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();

		return self::respond( RW_Connect_Gateway::get( (string) $request->get_param( 'job_id' ), isset( $body['tenant_id'] ) ? absint( $body['tenant_id'] ) : 0 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();

		return self::respond( RW_Connect_Gateway::cancel( (string) $request->get_param( 'job_id' ), isset( $body['tenant_id'] ) ? absint( $body['tenant_id'] ) : 0 ) );
	}

	/**
	 * @param array|WP_Error $result Gateway result.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result[1], (int) $result[0] );
	}
}
