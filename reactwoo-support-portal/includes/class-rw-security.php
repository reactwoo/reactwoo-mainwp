<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Security {
	public static function verify_signed_request( WP_REST_Request $request, $site_id ) {
		$signature = (string) $request->get_header( 'x-rw-signature' );
		$timestamp = (string) $request->get_header( 'x-rw-timestamp' );
		$nonce     = (string) $request->get_header( 'x-rw-nonce' );

		if ( '' === $signature || '' === $timestamp || '' === $nonce ) {
			return new WP_Error( 'rw_signature_missing', 'Missing signature headers.', array( 'status' => 401 ) );
		}

		if ( ! ctype_digit( $timestamp ) ) {
			return new WP_Error( 'rw_signature_timestamp', 'Invalid timestamp.', array( 'status' => 401 ) );
		}

		$timestamp_int = (int) $timestamp;
		if ( abs( time() - $timestamp_int ) > 300 ) {
			return new WP_Error( 'rw_signature_skew', 'Timestamp skew too large.', array( 'status' => 401 ) );
		}

		$nonce_key = 'rw_nonce_' . (int) $site_id . '_' . md5( $nonce );

		// Current key, plus a pending key during rotation and the previous key
		// for a short grace period afterwards (RW_Site_Secrets).
		if ( class_exists( 'RW_Site_Secrets' ) ) {
			$secrets = RW_Site_Secrets::candidates( (int) $site_id );
		} else {
			$single  = RW_Tokens::get_site_secret( $site_id );
			$secrets = empty( $single ) ? array() : array( 'current' => $single );
		}
		if ( array() === $secrets ) {
			return new WP_Error( 'rw_signature_secret', 'Site secret unavailable.', array( 'status' => 401 ) );
		}

		$body_hash = hash( 'sha256', (string) $request->get_body() );
		$matched   = false;
		$slot      = '';
		foreach ( $secrets as $slot_name => $secret ) {
			foreach ( self::candidate_paths( (string) $request->get_route() ) as $path ) {
				$payload  = strtoupper( $request->get_method() ) . '|' . $path . '|' . $timestamp . '|' . $nonce . '|' . $body_hash;
				$expected = hash_hmac( 'sha256', $payload, $secret );
				if ( hash_equals( $expected, $signature ) ) {
					$matched = true;
					$slot    = (string) $slot_name;
					break 2;
				}
			}
		}

		if ( ! $matched ) {
			return new WP_Error( 'rw_signature_invalid', 'Signature mismatch.', array( 'status' => 401 ) );
		}

		if ( ! self::claim_nonce( $nonce_key ) ) {
			return new WP_Error( 'rw_signature_replay', 'Nonce already used.', array( 'status' => 401 ) );
		}

		if ( 'pending' === $slot && class_exists( 'RW_Site_Secrets' ) ) {
			// The site already uses the new key; finish an unconfirmed rotation.
			RW_Site_Secrets::promote_pending( (int) $site_id );
		}

		return true;
	}

	/**
	 * Paths a request may have been signed with.
	 *
	 * Connector 0.5.13+ signs the REST route. Connectors up to 0.5.12, still in
	 * the field until they update, signed the public URL path: /wp-json plus the
	 * route, with the portal's directory in front on a subdirectory install
	 * (e.g. /staging/wp-json/...). Every candidate still needs the site's HMAC.
	 * Ported from PR #13.
	 *
	 * @param string $route REST route from the request.
	 * @return string[]
	 */
	public static function candidate_paths( $route ) {
		$route = '/' . ltrim( (string) $route, '/' );
		$paths = array( $route, '/wp-json' . $route );

		$home      = function_exists( 'home_url' ) ? (string) home_url() : '';
		$home_path = (string) wp_parse_url( $home, PHP_URL_PATH );
		$prefix    = trim( $home_path, '/' );
		if ( '' !== $prefix ) {
			$paths[] = '/' . $prefix . '/wp-json' . $route;
		}

		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$uri_path = (string) wp_parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$uri_path = rawurldecode( $uri_path );
			if ( '' !== $uri_path && strlen( $uri_path ) > strlen( $route ) && substr( $uri_path, -strlen( $route ) ) === $route ) {
				$extra = rtrim( substr( $uri_path, 0, -strlen( $route ) ), '/' );
				if ( '/wp-json' === $extra || ( strlen( $extra ) > strlen( '/wp-json' ) && substr( $extra, -strlen( '/wp-json' ) ) === '/wp-json' ) ) {
					$paths[] = $uri_path;
				}
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Reserve a nonce once. A failed signature does not consume it.
	 *
	 * @param string $key Scoped nonce key.
	 * @return bool
	 */
	private static function claim_nonce( $key ) {
		return RW_Portal_Nonce_Store::claim( $key, 5 * MINUTE_IN_SECONDS );
	}
}
