<?php
/**
 * Connection-secret rotation, started by the portal over the signed channel.
 *
 * The portal sends a new secret signed with the current one. The connector
 * makes the new secret current and keeps the old one valid for incoming
 * requests for RW_Connector_Signing::ROTATION_GRACE seconds. Repeating the
 * same rotation (a lost response) is harmless.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Rotation {

	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/rotate-secret',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rotate' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Signed request.
	 * @return array|WP_Error
	 */
	public static function rotate( WP_REST_Request $request ) {
		$params = json_decode( (string) $request->get_body(), true );
		$new    = is_array( $params ) && isset( $params['new_secret'] ) && is_string( $params['new_secret'] ) ? strtolower( trim( $params['new_secret'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $new ) ) {
			return new WP_Error( 'rw_rotation_invalid', 'The new connection key is not valid.', array( 'status' => 400 ) );
		}

		$current = RW_Connector_Signing::site_secret();
		if ( hash_equals( $current, $new ) ) {
			// Already rotated; the portal is retrying after a lost response.
			return self::answer( $new );
		}

		if ( '' !== $current ) {
			RW_Connector_Secret_Box::store( RW_Connector_Signing::PREVIOUS_OPTION, $current );
			update_option( RW_Connector_Signing::PREVIOUS_UNTIL, time() + RW_Connector_Signing::ROTATION_GRACE, false );
		}
		RW_Connector_Secret_Box::store( RW_Connector_Signing::SECRET_OPTION, $new );
		delete_option( RW_Connector_Signing::SECRET_STATE );

		return self::answer( $new );
	}

	/**
	 * Proof of the new key without revealing it.
	 *
	 * @param string $secret New secret.
	 * @return string
	 */
	public static function fingerprint( $secret ) {
		return substr( hash( 'sha256', 'rw-rotation|' . (string) $secret ), 0, 16 );
	}

	/**
	 * @param string $secret New secret.
	 * @return array
	 */
	private static function answer( $secret ) {
		return array(
			'rotated'     => true,
			'fingerprint' => self::fingerprint( $secret ),
		);
	}
}
