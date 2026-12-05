<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Signing {
	const SECRET_OPTION   = 'rw_connector_site_secret';
	const SECRET_STATE    = 'rw_connector_secret_state';
	const DISABLED_OPTION = 'rw_connector_remote_disabled';
	const PREVIOUS_OPTION = 'rw_connector_site_secret_previous';
	const PREVIOUS_UNTIL  = 'rw_connector_site_secret_previous_until';
	const ROTATION_GRACE  = 900;

	/**
	 * Secrets that may sign an incoming request: the current one, and for
	 * ROTATION_GRACE seconds after a rotation the previous one, so requests
	 * already in flight from the portal still verify.
	 *
	 * @return string[]
	 */
	public static function verification_secrets() {
		$secrets = array();
		$current = self::site_secret();
		if ( '' !== $current ) {
			$secrets[] = $current;
		}
		if ( (int) get_option( self::PREVIOUS_UNTIL, 0 ) > time() ) {
			$previous = RW_Connector_Secret_Box::read( self::PREVIOUS_OPTION );
			if ( 'unreadable' !== $previous['state'] && '' !== $previous['value'] && $previous['value'] !== $current ) {
				$secrets[] = $previous['value'];
			}
		}

		return $secrets;
	}

	/**
	 * Site-owner kill switch. When on, every signed ReactWoo request to this
	 * site is refused; the site keeps serving visitors and keeps sending
	 * heartbeats. Turn on with define( 'RW_CONNECTOR_REMOTE_DISABLED', true )
	 * in wp-config.php or by setting the rw_connector_remote_disabled option.
	 *
	 * @return bool
	 */
	public static function remote_disabled() {
		if ( defined( 'RW_CONNECTOR_REMOTE_DISABLED' ) && RW_CONNECTOR_REMOTE_DISABLED ) {
			return true;
		}

		return '1' === (string) get_option( self::DISABLED_OPTION, '0' );
	}

	/**
	 * The decrypted site secret, or '' when missing or unreadable. An unreadable
	 * secret (for example after the wp-config salts were changed) is recorded so
	 * an administrator is asked to reconnect.
	 *
	 * @return string
	 */
	public static function site_secret() {
		$opened = RW_Connector_Secret_Box::read( self::SECRET_OPTION );
		if ( 'unreadable' === $opened['state'] ) {
			if ( 'unreadable' !== get_option( self::SECRET_STATE ) ) {
				update_option( self::SECRET_STATE, 'unreadable', false );
			}
			return '';
		}

		return $opened['value'];
	}

	/**
	 * Sign a request to a ReactWoo REST route. Every verifier (portal, bridge,
	 * connector) checks the route from WP_REST_Request::get_route(), never the
	 * URL path, so the signature is independent of pretty or query-style URLs
	 * and of subdirectory installs.
	 *
	 * @param string $method  HTTP method.
	 * @param string $route   REST route, e.g. /reactwoo/v1/sites/heartbeat.
	 * @param string $body    Raw request body.
	 * @param int    $site_id Portal site ID.
	 * @param string $secret  Site secret.
	 * @return array
	 */
	public static function build_route_headers( $method, $route, $body, $site_id, $secret ) {
		$timestamp = (string) time();
		$nonce     = self::random_nonce();
		$path      = '/' . ltrim( (string) $route, '/' );

		$payload  = strtoupper( $method ) . '|' . $path . '|' . $timestamp . '|' . $nonce . '|' . hash( 'sha256', (string) $body );
		$signature = hash_hmac( 'sha256', $payload, $secret );

		return array(
			'X-RW-Site-ID'   => (string) $site_id,
			'X-RW-Timestamp' => $timestamp,
			'X-RW-Nonce'     => $nonce,
			'X-RW-Signature' => $signature,
		);
	}

	/**
	 * Back-compat wrapper: sign by URL. The route is read from `rest_route=`
	 * or from the segment after `/wp-json`.
	 */
	public static function build_headers( $method, $url, $body, $site_id, $secret ) {
		return self::build_route_headers( $method, self::route_from_url( $url ), $body, $site_id, $secret );
	}

	/**
	 * @param string $url Request URL.
	 * @return string REST route beginning with a slash.
	 */
	public static function route_from_url( $url ) {
		$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $args );
			if ( ! empty( $args['rest_route'] ) && is_string( $args['rest_route'] ) ) {
				return '/' . ltrim( $args['rest_route'], '/' );
			}
		}

		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$pos  = strpos( $path, '/wp-json/' );
		if ( false !== $pos ) {
			return '/' . ltrim( substr( $path, $pos + strlen( '/wp-json/' ) ), '/' );
		}

		return '/' . ltrim( $path, '/' );
	}

	public static function verify_request( WP_REST_Request $request ) {
		if ( self::remote_disabled() ) {
			return new WP_Error( 'rw_connector_remote_disabled', 'Remote access to this site has been turned off by the site owner.', array( 'status' => 403 ) );
		}

		if ( class_exists( 'RW_Connector_Origin' ) ) {
			$origin = RW_Connector_Origin::guard( $request->get_route() );
			if ( is_wp_error( $origin ) ) {
				return $origin;
			}
		}

		$site_id = (int) get_option( 'rw_connector_site_id' );
		$secrets = self::verification_secrets();

		if ( ! $site_id || array() === $secrets ) {
			return new WP_Error( 'rw_connector_secret_missing', 'Connector secret unavailable.', array( 'status' => 401 ) );
		}

		$signature = (string) $request->get_header( 'x-rw-signature' );
		$timestamp = (string) $request->get_header( 'x-rw-timestamp' );
		$nonce     = (string) $request->get_header( 'x-rw-nonce' );
		$header_id = (int) $request->get_header( 'x-rw-site-id' );

		if ( '' === $signature || '' === $timestamp || '' === $nonce ) {
			return new WP_Error( 'rw_connector_signature_missing', 'Missing signature headers.', array( 'status' => 401 ) );
		}

		if ( $header_id && $header_id !== $site_id ) {
			return new WP_Error( 'rw_connector_site_mismatch', 'Site header mismatch.', array( 'status' => 401 ) );
		}

		if ( ! ctype_digit( $timestamp ) ) {
			return new WP_Error( 'rw_connector_timestamp', 'Invalid timestamp.', array( 'status' => 401 ) );
		}

		$timestamp_int = (int) $timestamp;
		if ( abs( time() - $timestamp_int ) > 300 ) {
			return new WP_Error( 'rw_connector_skew', 'Timestamp skew too large.', array( 'status' => 401 ) );
		}

		$body_hash = hash( 'sha256', (string) $request->get_body() );
		$payload   = strtoupper( $request->get_method() ) . '|' . $request->get_route() . '|' . $timestamp . '|' . $nonce . '|' . $body_hash;
		$matched   = false;
		foreach ( $secrets as $secret ) {
			if ( hash_equals( hash_hmac( 'sha256', $payload, $secret ), $signature ) ) {
				$matched = true;
				break;
			}
		}

		if ( ! $matched ) {
			return new WP_Error( 'rw_connector_signature_invalid', 'Signature mismatch.', array( 'status' => 401 ) );
		}

		// Claimed only after the signature checks out, so a forged request cannot burn a nonce.
		if ( ! RW_Connector_Nonce_Store::claim( 'connector|' . $nonce ) ) {
			return new WP_Error( 'rw_connector_replay', 'Nonce already used.', array( 'status' => 401 ) );
		}

		return true;
	}

	private static function random_nonce() {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			return wp_generate_password( 32, false, false );
		}
	}
}
