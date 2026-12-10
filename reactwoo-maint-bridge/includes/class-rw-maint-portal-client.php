<?php
/**
 * Calls from the hub to the Support Portal, signed with the shared hub
 * secret. Used by the Connect gateway to ask what a site's plan allows
 * (connect.entitlement/v1) before any remote write.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Portal_Client {

	const CACHE_TTL = 300;
	const SCHEMA    = 'connect.entitlement/v1';

	/**
	 * Entitlement for a portal site. Fails closed: any problem is a WP_Error,
	 * and callers must not write without a successful answer.
	 *
	 * @param int  $portal_site_id Portal managed-site id.
	 * @param bool $fresh          Skip the cache.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function entitlement( $portal_site_id, $fresh = false ) {
		$portal_site_id = absint( $portal_site_id );
		if ( ! $portal_site_id ) {
			return new WP_Error( 'rw_maint_portal_site', 'Portal site id is required.' );
		}

		$cache_key = 'rw_maint_entitlement_' . $portal_site_id;
		if ( ! $fresh ) {
			$cached = get_option( $cache_key );
			if ( is_array( $cached ) && isset( $cached['cached_until'], $cached['entitlement'] ) && (int) $cached['cached_until'] > time() ) {
				return $cached['entitlement'];
			}
		}

		$route  = '/reactwoo/v1/hub/sites/' . $portal_site_id . '/entitlement';
		$result = self::signed_get( $route );
		if ( is_wp_error( $result ) ) {
			delete_option( $cache_key );
			return $result;
		}
		if ( ! isset( $result['schema'] ) || self::SCHEMA !== $result['schema'] || (int) ( isset( $result['site_id'] ) ? $result['site_id'] : 0 ) !== $portal_site_id ) {
			delete_option( $cache_key );
			return new WP_Error( 'rw_maint_entitlement_invalid', 'The portal answered with an unexpected entitlement.' );
		}

		$valid_until = isset( $result['valid_until'] ) ? strtotime( (string) $result['valid_until'] ) : false;
		$until       = min( time() + self::CACHE_TTL, false === $valid_until ? time() : (int) $valid_until );
		if ( $until > time() ) {
			update_option( $cache_key, array( 'entitlement' => $result, 'cached_until' => $until ), false );
		}

		return $result;
	}

	/**
	 * POST JSON to the portal, signed like signed_get() (body hash included).
	 *
	 * @param string              $route REST route on the portal.
	 * @param array<string,mixed> $body  Body.
	 * @return array|WP_Error
	 */
	public static function signed_post( $route, array $body ) {
		return self::signed_request( 'POST', $route, (string) wp_json_encode( $body ) );
	}

	/**
	 * @param string $route REST route on the portal.
	 * @return array|WP_Error
	 */
	public static function signed_get( $route ) {
		return self::signed_request( 'GET', $route, '' );
	}

	/**
	 * @param string $method GET or POST.
	 * @param string $route  REST route on the portal.
	 * @param string $json   Body.
	 * @return array|WP_Error
	 */
	private static function signed_request( $method, $route, $json ) {
		$portal = RW_Maint_Settings::portal_url();
		if ( '' === $portal ) {
			return new WP_Error( 'rw_maint_portal_url', 'Set the Support Portal URL in Settings > MainWP Bridge.' );
		}
		$opened = RW_Maint_Secret_Box::read( RW_Maint_Settings::OPTION_PORTAL_SECRET );
		$secret = (string) $opened['value'];
		if ( '' === $secret ) {
			return new WP_Error( 'rw_maint_portal_secret', 'The shared secret is not set or cannot be read.' );
		}

		$timestamp = (string) time();
		$nonce     = bin2hex( random_bytes( 16 ) );
		$payload   = $method . '|' . $route . '|' . $timestamp . '|' . $nonce . '|' . hash( 'sha256', $json );
		$args      = array(
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array(
				'Accept'         => 'application/json',
				'X-RW-Signature' => hash_hmac( 'sha256', $payload, $secret ),
				'X-RW-Timestamp' => $timestamp,
				'X-RW-Nonce'     => $nonce,
				'X-RW-Path'      => $route,
			),
		);
		$url = $portal . '/index.php?rest_route=' . rawurlencode( $route );
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $json;
			$response                        = wp_remote_post( $url, $args );
		} else {
			$response = wp_remote_get( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'rw_maint_portal_unreachable', 'The Support Portal could not be reached.', array( 'status' => 502 ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$error = is_array( $body ) && isset( $body['code'] ) ? sanitize_key( (string) $body['code'] ) : 'rw_maint_portal_error';
			return new WP_Error( $error, 'The Support Portal refused the request.', array( 'status' => $code ) );
		}

		return $body;
	}
}
