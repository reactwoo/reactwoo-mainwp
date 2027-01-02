<?php
/**
 * Dormant portal -> API authority marker sender (decision
 * RW-AUTH-2027-01-01-02, piece 1; design docs/security/D3-ACTIVATION-DESIGN.md
 * section 1 in react-cloud).
 *
 * NOT scheduled: nothing registers a hook, cron or Action Scheduler job.
 * send_once() sends the oldest outbox rows (at most 50, in commit order)
 * in one signed request and deletes exactly those rows only after a
 * verified, attempt-bound ACK. Anything else (network error, non-200,
 * unsigned, mismatched or duplicate-header ACK) leaves the rows for the
 * next attempt. The API (piece 2, ChatGPT) applies rows monotonically.
 *
 * Request: the existing portal -> API contract (RW_Security_Submissions::
 * api_signature: METHOD|route|timestamp|nonce|sha256(body), keyed with the
 * portal credential RW_SECURITY_CORE_KEY). HTTPS only, no redirects,
 * certificate verification, bounded timeout and response size.
 *
 * Body (exact bytes):
 *   {"schema":"security.authority-markers/v1","installation_id":"…",
 *    "rows":[{"id":N,"marker":{…outbox payload…}}, …]}
 * ACK (HTTP 200, exact bytes, one X-RW-Marker-Ack-Signature header):
 *   {"schema":"security.authority-marker-ack/v1","installation_id":"…",
 *    "through_id":<last id in batch>,"batch_sha256":"<sha256(body)>"}
 *   signature = HMAC-SHA256(key, "rw-security-authority-marker-ack/v1|200|
 *     <route>|<installation>|<timestamp>|<nonce>|<sha256(body)>|<sha256(ack)>")
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Authority_Marker_Sender {
	const ROUTE        = '/v1/security/authority/markers';
	const BATCH_SCHEMA = 'security.authority-markers/v1';
	const ACK_SCHEMA   = 'security.authority-marker-ack/v1';
	const ACK_DOMAIN   = 'rw-security-authority-marker-ack/v1';
	const BATCH        = 50;
	const TIMEOUT      = 10;
	const MAX_ACK      = 1024;

	/** @var callable|null fn( string $url, array $args ): array|WP_Error. Tests only; default wp_remote_request. */
	public static $transport = null;

	/** @var callable|null fn(): string. Tests only; default RW_SECURITY_CORE_KEY. */
	public static $key_reader = null;

	/** @var callable|null fn(): string. Tests only; default the Security Core URL option. */
	public static $url_reader = null;

	/** @return bool Sender allowed: outbox enabled AND fenced writers on. */
	public static function enabled() {
		return class_exists( 'RW_Authority_Publisher' ) && RW_Authority_Publisher::marker_outbox_enabled() &&
			class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers();
	}

	/**
	 * Send one batch. Never called automatically.
	 *
	 * @param int $now Unix time.
	 * @return string disabled | unconfigured | empty | sent | retry | unavailable
	 */
	public static function send_once( $now ) {
		if ( ! self::enabled() ) {
			return 'disabled';
		}
		$key          = self::key();
		$url          = self::url();
		$installation = class_exists( 'RW_Security_Submissions' ) ? RW_Security_Submissions::installation_id() : '';
		if ( '' === $key || '' === $url || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $installation ) ) {
			return 'unconfigured';
		}
		$rows = RW_Authority_Publisher::marker_rows( self::BATCH );
		if ( null === $rows ) {
			return 'unavailable';
		}
		if ( array() === $rows ) {
			return 'empty';
		}
		$body = self::body( $installation, $rows );
		if ( null === $body ) {
			return 'unavailable'; // A corrupt row blocks the queue: never skip or reorder.
		}
		$ts    = (string) (int) $now;
		$nonce = bin2hex( random_bytes( 16 ) );
		$args  = array(
			'method'              => 'POST',
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => self::MAX_ACK + 1,
			'headers'             => array(
				'Accept'            => 'application/json',
				'Content-Type'      => 'application/json',
				'X-RW-Installation' => $installation,
				'X-RW-Route'        => self::ROUTE,
				'X-RW-Timestamp'    => $ts,
				'X-RW-Nonce'        => $nonce,
				'X-RW-Signature'    => RW_Security_Submissions::api_signature( 'POST', self::ROUTE, $ts, $nonce, $body, $key ),
			),
			'body'                => $body,
		);
		try {
			$response = is_callable( self::$transport ) ? call_user_func( self::$transport, $url . self::ROUTE, $args ) : wp_remote_request( $url . self::ROUTE, $args );
		} catch ( Throwable $e ) {
			return 'retry';
		}
		$last = end( $rows );
		if ( ! self::verify_ack( $response, $installation, $ts, $nonce, $body, (int) $last['id'], $key ) ) {
			return 'retry';
		}
		return RW_Authority_Publisher::marker_delete( array_column( $rows, 'id' ) ) ? 'sent' : 'unavailable';
	}

	/**
	 * Exact canonical batch bytes, or null if any stored row is not a valid
	 * marker payload (it is then never sent and never silently dropped).
	 *
	 * @param string                                 $installation Installation.
	 * @param array<int,array{id:int,payload:string}> $rows        Rows.
	 * @return string|null
	 */
	public static function body( $installation, array $rows ) {
		$out  = array();
		$prev = 0;
		foreach ( $rows as $r ) {
			$m = json_decode( $r['payload'], true, 6 );
			if ( $r['id'] <= $prev || ! is_array( $m ) || json_encode( $m, JSON_UNESCAPED_SLASHES ) !== $r['payload'] ||
				$installation !== ( $m['installation_id'] ?? null ) || ! self::known( $m ) ) {
				return null;
			}
			$prev  = $r['id'];
			$out[] = array( 'id' => $r['id'], 'marker' => $m );
		}
		$body = json_encode( array( 'schema' => self::BATCH_SCHEMA, 'installation_id' => $installation, 'rows' => $out ), JSON_UNESCAPED_SLASHES );
		return is_string( $body ) && strlen( $body ) <= 131072 ? $body : null;
	}

	/**
	 * An ordinary marker, or a site retirement under its own schema. Nothing
	 * may claim retirement under the ordinary one, or the reverse.
	 *
	 * @param array<string,mixed> $m Decoded payload.
	 * @return bool
	 */
	private static function known( array $m ) {
		if ( RW_Authority_Publisher::RETIREMENT_SCHEMA === ( $m['schema'] ?? null ) ) {
			return 'site' === ( $m['scope'] ?? null ) && 'retire' === ( $m['state'] ?? null ) && array_key_exists( 'stamp', $m ) && null === $m['stamp'];
		}
		return RW_Authority_Publisher::MARKER_SCHEMA === ( $m['schema'] ?? null ) &&
			in_array( $m['scope'] ?? null, array( 'portal', 'installation', 'site' ), true ) && in_array( $m['state'] ?? null, array( 'grant', 'revoke' ), true );
	}

	/**
	 * Verify the ACK for THIS attempt only.
	 *
	 * @param mixed  $response     wp_remote_request() result.
	 * @param string $installation Installation.
	 * @param string $ts           Request timestamp.
	 * @param string $nonce        Request nonce.
	 * @param string $body         Exact request body.
	 * @param int    $through      Last row id sent.
	 * @param string $key          Portal credential.
	 * @return bool
	 */
	public static function verify_ack( $response, $installation, $ts, $nonce, $body, $through, $key ) {
		if ( ! is_array( $response ) || 200 !== (int) ( $response['response']['code'] ?? 0 ) ) {
			return false; // Includes WP_Error, redirects and every non-200.
		}
		$ack = $response['body'] ?? null;
		if ( ! is_string( $ack ) || '' === $ack || strlen( $ack ) > self::MAX_ACK ) {
			return false;
		}
		$headers = $response['headers'] ?? array();
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		$sig = null;
		foreach ( (array) $headers as $name => $value ) {
			if ( 'x-rw-marker-ack-signature' === strtolower( (string) $name ) ) {
				// Requests' header dictionary keeps every value in a list;
				// a folded duplicate arrives as "a, b" and fails the hex check.
				if ( is_array( $value ) ) {
					$value = 1 === count( $value ) ? reset( $value ) : null;
				}
				if ( null !== $sig || ! is_string( $value ) ) {
					return false; // Duplicate or ambiguous.
				}
				$sig = $value;
			}
		}
		if ( ! is_string( $sig ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $sig ) ) {
			return false;
		}
		$digest   = hash( 'sha256', $body );
		$expected = hash_hmac( 'sha256', implode( '|', array( self::ACK_DOMAIN, '200', self::ROUTE, $installation, $ts, $nonce, $digest, hash( 'sha256', $ack ) ) ), $key );
		if ( ! hash_equals( $expected, $sig ) ) {
			return false;
		}
		$a = json_decode( $ack, true, 3 );
		return is_array( $a ) && array( 'schema', 'installation_id', 'through_id', 'batch_sha256' ) === array_keys( $a ) &&
			json_encode( $a, JSON_UNESCAPED_SLASHES ) === $ack && self::ACK_SCHEMA === $a['schema'] &&
			$installation === $a['installation_id'] && $through === $a['through_id'] && $digest === $a['batch_sha256'];
	}

	/** @return string */
	private static function key() {
		$k = is_callable( self::$key_reader ) ? (string) call_user_func( self::$key_reader ) : ( defined( 'RW_SECURITY_CORE_KEY' ) && is_string( constant( 'RW_SECURITY_CORE_KEY' ) ) ? (string) constant( 'RW_SECURITY_CORE_KEY' ) : '' );
		return strlen( $k ) >= 32 ? $k : '';
	}

	/** @return string HTTPS origin only. */
	private static function url() {
		$u = is_callable( self::$url_reader ) ? (string) call_user_func( self::$url_reader ) : ( function_exists( 'get_option' ) ? (string) get_option( 'rw_security_core_url', '' ) : '' );
		return 1 === preg_match( '#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#', rtrim( $u, '/' ) ) ? rtrim( $u, '/' ) : '';
	}
}
