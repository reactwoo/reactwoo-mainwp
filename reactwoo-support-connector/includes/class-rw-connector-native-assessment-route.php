<?php
/**
 * Opt-in, signed, on-demand native security policy assessment.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rw-connector-security-assessment.php';

final class RW_Connector_Native_Assessment_Route {
	const ROUTE = '/reactwoo-connector/v2/native-security-policy';
	const MAX_BODY = 512;
	const MAX_AGE = 60;
	const MAX_SITE_ID = 9007199254740991;
	const FUTURE_SKEW = 5; // Seconds a portal clock may run ahead (this route only).
	const SIGNATURE_HEADER = 'X-RW-Response-Signature';
	const SIGNATURE_DOMAIN = 'reactwoo-native-policy-response/v1';
	const SIGNATURE_VERSION = 'connector_hmac_v1';

	/**
	 * Exact response bytes for the current request, served unchanged by
	 * serve() so the signature covers what is actually sent.
	 *
	 * @var string|null
	 */
	private static $bytes = null;

	/** @return bool */
	public static function enabled() {
		return defined( 'RW_CONNECTOR_NATIVE_ASSESSMENT_ENABLED' ) && true === constant( 'RW_CONNECTOR_NATIVE_ASSESSMENT_ENABLED' );
	}

	/** @return void */
	public static function register_routes() {
		if ( ! self::enabled() ) {
			return;
		}
		register_rest_route(
			'reactwoo-connector/v2',
			'/native-security-policy',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve' ), 10, 4 );
	}

	/**
	 * Validate scope and canonical signed JSON body before the existing
	 * verifier claims a nonce. Unlike older read routes, a copied site or
	 * missing enrollment origin must not be able to assess the original site.
	 * Keep timestamp strictly within the nonce store's replay horizon.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function preflight( WP_REST_Request $request ) {
		if ( ! self::enabled() || RW_Connector_Signing::remote_disabled() ) {
			return new WP_Error( 'rw_native_assessment_disabled', 'Native policy assessment is disabled.', array( 'status' => 403 ) );
		}
		if ( 'POST' !== $request->get_method() || self::ROUTE !== $request->get_route() ||
			strlen( $request->get_body() ) > self::MAX_BODY ) {
			return new WP_Error( 'rw_native_assessment_request', 'Invalid native assessment request.', array( 'status' => 400 ) );
		}
		$site = get_option( 'rw_connector_site_id', 0 );
		if ( ! ( is_int( $site ) || is_string( $site ) ) ||
			! preg_match( '/\A[1-9][0-9]{0,15}\z/', (string) $site ) ||
			(string) (int) $site !== (string) $site || (int) $site > self::MAX_SITE_ID ) {
			return new WP_Error( 'rw_native_assessment_scope', 'Native assessment scope unavailable.', array( 'status' => 409 ) );
		}
		// Check an already recorded origin without triggering legacy first-use
		// enrollment writes. Do not add this route to Origin::READ_ROUTES.
		$enrolled = get_option( RW_Connector_Origin::OPTION, '' );
		$current  = RW_Connector_Origin::current();
		if ( ! is_string( $enrolled ) || '' === $enrolled || '' === $current || $current !== $enrolled ) {
			return new WP_Error( 'rw_native_assessment_scope', 'Native assessment scope unavailable.', array( 'status' => 409 ) );
		}
		if ( (string) $site !== $request->get_header( 'x-rw-site-id' ) ) {
			return new WP_Error( 'rw_native_assessment_scope', 'Native assessment scope unavailable.', array( 'status' => 401 ) );
		}
		$timestamp = $request->get_header( 'x-rw-timestamp' );
		$now       = time();
		if ( ! is_string( $timestamp ) || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $timestamp ) ||
			(int) $timestamp > $now + self::FUTURE_SKEW || $now - (int) $timestamp > self::MAX_AGE ) {
			return new WP_Error( 'rw_native_assessment_time', 'Native assessment request time is outside the allowed window.', array( 'status' => 401 ) );
		}
		$body = json_decode( $request->get_body(), true, 8 );
		if ( ! is_array( $body ) || 3 !== count( $body ) ||
			'security.native-policy-request/v1' !== ( $body['schema'] ?? null ) ||
			(int) $site !== ( $body['portal_site_id'] ?? null ) ||
			! is_string( $body['request_id'] ?? null ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $body['request_id'] ) ) {
			return new WP_Error( 'rw_native_assessment_request', 'Invalid native assessment request.', array( 'status' => 400 ) );
		}
		// Require one canonical encoding to reject duplicate JSON keys,
		// ambiguous numbers and bodies differing from the signed request shape.
		$canonical = wp_json_encode(
			array( 'schema' => 'security.native-policy-request/v1', 'portal_site_id' => (int) $site, 'request_id' => $body['request_id'] ),
			JSON_UNESCAPED_SLASHES
		);
		if ( $canonical !== $request->get_body() ) {
			return new WP_Error( 'rw_native_assessment_request', 'Invalid native assessment request.', array( 'status' => 400 ) );
		}
		return $body;
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function authorize( WP_REST_Request $request ) {
		$body = self::preflight( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return RW_Connector_Signing::verify_request( $request );
	}

	/**
	 * Called by WP REST only after permission_callback authorizes and claims
	 * the nonce. Recheck scope/flag and do NOT claim the nonce a second time.
	 *
	 * @param WP_REST_Request $request Authorized request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$body = self::preflight( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$data   = RW_Connector_Security_Assessment::collect_policy( $body['request_id'] );
		$bytes  = (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		$secret = self::request_secret( $request );
		if ( '' === $bytes || '' === $secret ) {
			return new WP_Error( 'rw_native_assessment_unsigned', 'The answer could not be signed.', array( 'status' => 500 ) );
		}
		self::$bytes = $bytes;

		return new WP_REST_Response(
			$data,
			200,
			array(
				'Cache-Control'        => 'no-store, private',
				'Content-Type'         => 'application/json; charset=utf-8',
				self::SIGNATURE_HEADER => self::sign( $secret, (string) $body['request_id'], 200, $bytes ),
			)
		);
	}

	/**
	 * Response signature agreed with the API owner: HMAC-SHA256 (lowercase
	 * hex) over "reactwoo-native-policy-response/v1\n{request_id}\n{status}\n{sha256(body)}",
	 * where body is the exact bytes sent.
	 *
	 * @param string $secret     Connection key that verified the request.
	 * @param string $request_id Request id.
	 * @param int    $status     HTTP status.
	 * @param string $bytes      Exact body bytes.
	 * @return string
	 */
	public static function sign( $secret, $request_id, $status, $bytes ) {
		return hash_hmac( 'sha256', self::SIGNATURE_DOMAIN . "\n" . $request_id . "\n" . (int) $status . "\n" . hash( 'sha256', $bytes ), $secret );
	}

	/**
	 * Serve the exact signed bytes for this route instead of letting
	 * WordPress encode the data again (which could differ, e.g. with
	 * _fields, _envelope or other filters).
	 *
	 * @param bool                  $served  Already served.
	 * @param mixed                 $result  Response.
	 * @param WP_REST_Request|mixed $request Request.
	 * @param mixed                 $server  Server.
	 * @return bool
	 */
	public static function serve( $served, $result, $request, $server ) {
		unset( $server );
		if ( $served || null === self::$bytes || ! ( $request instanceof WP_REST_Request ) || self::ROUTE !== $request->get_route() ||
			! ( $result instanceof WP_REST_Response ) || 200 !== $result->get_status() ) {
			return $served;
		}
		echo self::$bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- signed JSON body, sent byte-for-byte.
		self::$bytes = null;

		return true;
	}

	/**
	 * The connection key that verified this request (current, or the
	 * previous one during a key rotation), re-derived the same way as
	 * RW_Connector_Signing::verify_request() without changing it.
	 *
	 * @param WP_REST_Request $request Authorized request.
	 * @return string
	 */
	private static function request_secret( WP_REST_Request $request ) {
		$payload = strtoupper( $request->get_method() ) . '|' . $request->get_route() . '|' . (string) $request->get_header( 'x-rw-timestamp' ) . '|' . (string) $request->get_header( 'x-rw-nonce' ) . '|' . hash( 'sha256', (string) $request->get_body() );
		$given   = (string) $request->get_header( 'x-rw-signature' );
		foreach ( RW_Connector_Signing::verification_secrets() as $secret ) {
			if ( hash_equals( hash_hmac( 'sha256', $payload, $secret ), $given ) ) {
				return $secret;
			}
		}

		return '';
	}
}
