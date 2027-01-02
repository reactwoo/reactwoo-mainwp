<?php
/**
 * RW_Authority_Marker_Sender (dormant; RW-AUTH-2027-01-01-02 piece 1):
 * batch bytes, request signing, attempt-bound ACK verification and
 * delete-only-after-verified-ACK, against stubbed publisher storage.
 * The outbox itself is covered by tests/authority-publisher-db.php (MK).
 *
 * Usage: php tests/authority-marker-sender.php
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', sys_get_temp_dir() . '/' );
const MS_ID  = '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
define( 'MS_KEY', str_repeat( 'k', 40 ) ); // Synthetic fixture (same shape as API #62's 'k' x 40 vector), not a credential.

final class RW_Authority_Publisher {
	const MARKER_SCHEMA = 'security.authority-marker/v1';
	const RETIREMENT_SCHEMA = 'security.authority-site-retirement/v1';
	public static $on      = true;
	public static $rows    = array();
	public static $deleted = array();
	public static function marker_outbox_enabled() {
		return self::$on;
	}
	public static function marker_rows( $limit ) {
		return array_slice( self::$rows, 0, $limit );
	}
	public static function marker_delete( array $ids ) {
		self::$deleted[] = $ids;
		self::$rows      = array_values( array_filter( self::$rows, function ( $r ) use ( $ids ) {
			return ! in_array( $r['id'], $ids, true );
		} ) );
		return true;
	}
}
final class RW_Site_Authority {
	public static $on = true;
	public static function fenced_writers() {
		return self::$on;
	}
}
final class RW_Security_Submissions {
	public static function installation_id() {
		return MS_ID;
	}
	public static function api_signature( $method, $path, $ts, $nonce, $body, $key ) {
		return hash_hmac( 'sha256', strtoupper( (string) $method ) . '|' . (string) $path . '|' . (string) $ts . '|' . (string) $nonce . '|' . hash( 'sha256', (string) $body ), (string) $key );
	}
}
require dirname( __DIR__ ) . '/reactwoo-support-portal/includes/class-rw-authority-marker-sender.php';

$failures = 0;
function ms_test( $name, $ok ) {
	global $failures;
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'MARKER ' . $name . "\n";
	if ( ! $ok ) {
		++$failures;
	}
}
function ms_row( $id, $scope = 'site', $state = 'grant' ) {
	$m = array( 'schema' => 'security.authority-marker/v1', 'scope' => $scope, 'state' => $state, 'installation_id' => MS_ID, 'portal_site_id' => 42, 'site_epoch' => 100 + $id, 'portal_epoch' => 3, 'stamp' => null );
	return array( 'id' => $id, 'payload' => json_encode( $m, JSON_UNESCAPED_SLASHES ) );
}
/** A well-behaved API: records the request, returns the exact signed ACK (optionally tampered). */
function ms_api( $tamper = null ) {
	return function ( $url, $args ) use ( $tamper ) {
		$GLOBALS['ms_req'] = array( $url, $args );
		$body              = $args['body'];
		$h                 = $args['headers'];
		$rows              = json_decode( $body, true )['rows'];
		$ack               = json_encode( array( 'schema' => 'security.authority-marker-ack/v1', 'installation_id' => MS_ID, 'through_id' => end( $rows )['id'], 'batch_sha256' => hash( 'sha256', $body ) ), JSON_UNESCAPED_SLASHES );
		$sig               = hash_hmac( 'sha256', implode( '|', array( 'rw-security-authority-marker-ack/v1', '200', $h['X-RW-Route'], MS_ID, $h['X-RW-Timestamp'], $h['X-RW-Nonce'], hash( 'sha256', $body ), hash( 'sha256', $ack ) ) ), MS_KEY );
		$r                 = array( 'response' => array( 'code' => 200 ), 'headers' => array( 'x-rw-marker-ack-signature' => $sig ), 'body' => $ack );
		return $tamper ? $tamper( $r, $body, $h ) : $r;
	};
}
RW_Authority_Marker_Sender::$key_reader = function () {
	return MS_KEY;
};
RW_Authority_Marker_Sender::$url_reader = function () {
	return 'https://api.example.test';
};

// Site retirement: its own schema, site scope, no stamp.
$ms_ret  = static function ( array $change = array() ) {
	$m = array_merge( array( 'schema' => 'security.authority-site-retirement/v1', 'seq' => 9, 'scope' => 'site', 'state' => 'retire', 'installation_id' => MS_ID, 'portal_site_id' => 42, 'site_epoch' => 101, 'portal_epoch' => 3, 'stamp' => null ), $change );
	return RW_Authority_Marker_Sender::body( MS_ID, array( array( 'id' => 1, 'payload' => json_encode( $m, JSON_UNESCAPED_SLASHES ) ) ) );
};
ms_test( 'a site retirement is sent byte for byte', is_string( $ms_ret() ) && false !== strpos( $ms_ret(), '"marker":{"schema":"security.authority-site-retirement/v1","seq":9,"scope":"site","state":"retire",' ) );
$ms_bad = array( array( 'schema' => 'security.authority-marker/v1' ), array( 'state' => 'revoke' ), array( 'scope' => 'portal' ), array( 'stamp' => array( 'tenant_id' => 1 ) ) );
ms_test( 'a mixed retirement and ordinary marker blocks the queue', array( null, null, null, null ) === array_map( $ms_ret, $ms_bad ) );

// Dormant gates.
RW_Authority_Publisher::$on = false;
ms_test( 'disabled unless the outbox is enabled', 'disabled' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );
RW_Authority_Publisher::$on = true;
RW_Site_Authority::$on      = false;
ms_test( 'disabled unless fenced writers are on', 'disabled' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );
RW_Site_Authority::$on = true;
ms_test( 'nothing to send', 'empty' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );
RW_Authority_Marker_Sender::$url_reader = function () {
	return 'http://api.example.test';
};
RW_Authority_Publisher::$rows = array( ms_row( 1 ) );
ms_test( 'HTTPS origin only', 'unconfigured' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );
RW_Authority_Marker_Sender::$url_reader = function () {
	return 'https://api.example.test';
};

// Happy path.
RW_Authority_Publisher::$rows      = array( ms_row( 1, 'site', 'revoke' ), ms_row( 2 ), ms_row( 5, 'portal', 'grant' ) );
RW_Authority_Marker_Sender::$transport = ms_api();
ms_test( 'a verified ACK deletes exactly the sent rows', 'sent' === RW_Authority_Marker_Sender::send_once( 1798617600 ) && array( array( 1, 2, 5 ) ) === RW_Authority_Publisher::$deleted && array() === RW_Authority_Publisher::$rows );
list( $url, $args ) = $GLOBALS['ms_req'];
$h                  = $args['headers'];
ms_test( 'request: fixed route over HTTPS, no redirects, TLS verified, bounded', 'https://api.example.test/v1/security/authority/markers' === $url && 0 === $args['redirection'] && true === $args['sslverify'] && 10 === $args['timeout'] && '/v1/security/authority/markers' === $h['X-RW-Route'] );
ms_test( 'request signed with the existing portal -> API contract', hash_hmac( 'sha256', 'POST|/v1/security/authority/markers|' . $h['X-RW-Timestamp'] . '|' . $h['X-RW-Nonce'] . '|' . hash( 'sha256', $args['body'] ), MS_KEY ) === $h['X-RW-Signature'] && 1 === preg_match( '/^[0-9a-f]{32}$/', $h['X-RW-Nonce'] ) );
$b = json_decode( $args['body'], true );
ms_test( 'body: exact canonical batch, rows in commit order carrying the stored payloads verbatim', array( 'schema', 'installation_id', 'rows' ) === array_keys( $b ) && 'security.authority-markers/v1' === $b['schema'] && array( 1, 2, 5 ) === array_column( $b['rows'], 'id' ) && json_encode( $b['rows'][1]['marker'], JSON_UNESCAPED_SLASHES ) === ms_row( 2 )['payload'] && json_encode( $b, JSON_UNESCAPED_SLASHES ) === $args['body'] );

// Every bad ACK keeps the rows.
$bad = array(
	'non-200'               => function ( $r ) { $r['response']['code'] = 202; return $r; },
	'redirect'              => function ( $r ) { $r['response']['code'] = 302; return $r; },
	'transport error'       => function () { return new stdClass(); },
	'no signature'          => function ( $r ) { $r['headers'] = array(); return $r; },
	'duplicate signature'   => function ( $r ) { $r['headers']['x-rw-marker-ack-signature'] = array( $r['headers']['x-rw-marker-ack-signature'], $r['headers']['x-rw-marker-ack-signature'] ); return $r; },
	'wrong key'             => function ( $r, $body, $h ) { $r['headers']['x-rw-marker-ack-signature'] = hash_hmac( 'sha256', implode( '|', array( 'rw-security-authority-marker-ack/v1', '200', $h['X-RW-Route'], MS_ID, $h['X-RW-Timestamp'], $h['X-RW-Nonce'], hash( 'sha256', $body ), hash( 'sha256', $r['body'] ) ) ), str_repeat( 'x', 40 ) ); return $r; },
	'other attempt nonce'   => function ( $r, $body, $h ) { $r['headers']['x-rw-marker-ack-signature'] = hash_hmac( 'sha256', implode( '|', array( 'rw-security-authority-marker-ack/v1', '200', $h['X-RW-Route'], MS_ID, $h['X-RW-Timestamp'], str_repeat( 'c', 32 ), hash( 'sha256', $body ), hash( 'sha256', $r['body'] ) ) ), MS_KEY ); return $r; },
	'body changed'          => function ( $r ) { $r['body'] .= ' '; return $r; },
	'oversized'             => function ( $r ) { $r['body'] = str_repeat( 'x', 1025 ); return $r; },
);
foreach ( $bad as $name => $tamper ) {
	RW_Authority_Publisher::$rows      = array( ms_row( 1 ), ms_row( 2 ) );
	RW_Authority_Publisher::$deleted   = array();
	RW_Authority_Marker_Sender::$transport = ms_api( $tamper );
	ms_test( "bad ACK ({$name}) keeps the rows for retry", 'retry' === RW_Authority_Marker_Sender::send_once( 1798617600 ) && array() === RW_Authority_Publisher::$deleted && 2 === count( RW_Authority_Publisher::$rows ) );
}
// WordPress (Requests) returns each header as a list of values.
RW_Authority_Publisher::$rows      = array( ms_row( 1 ) );
RW_Authority_Publisher::$deleted   = array();
RW_Authority_Marker_Sender::$transport = ms_api( function ( $r ) {
	$r['headers'] = new class( $r['headers']['x-rw-marker-ack-signature'] ) {
		private $v;
		public function __construct( $v ) {
			$this->v = $v;
		}
		public function getAll() {
			return array( 'x-rw-marker-ack-signature' => array( $this->v ) );
		}
	};
	return $r;
} );
ms_test( 'a Requests-style header dictionary with one signature value verifies', 'sent' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );
RW_Authority_Publisher::$rows      = array( ms_row( 1 ) );
RW_Authority_Marker_Sender::$transport = ms_api( function ( $r ) {
	$r['headers']['x-rw-marker-ack-signature'] .= ', ' . $r['headers']['x-rw-marker-ack-signature'];
	return $r;
} );
ms_test( 'a folded duplicate signature ("a, b") is refused', 'retry' === RW_Authority_Marker_Sender::send_once( 1798617600 ) );

// A correctly signed ACK that covers a different batch.
foreach ( array( 'through_id' => 1, 'batch_sha256' => str_repeat( '0', 64 ), 'installation_id' => '4f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' ) as $field => $value ) {
	RW_Authority_Publisher::$rows      = array( ms_row( 1 ), ms_row( 2 ) );
	RW_Authority_Publisher::$deleted   = array();
	RW_Authority_Marker_Sender::$transport = ms_api( function ( $r, $body, $h ) use ( $field, $value ) {
		$a           = json_decode( $r['body'], true );
		$a[ $field ] = $value;
		$r['body']   = json_encode( $a, JSON_UNESCAPED_SLASHES );
		$r['headers']['x-rw-marker-ack-signature'] = hash_hmac( 'sha256', implode( '|', array( 'rw-security-authority-marker-ack/v1', '200', $h['X-RW-Route'], MS_ID, $h['X-RW-Timestamp'], $h['X-RW-Nonce'], hash( 'sha256', $body ), hash( 'sha256', $r['body'] ) ) ), MS_KEY );
		return $r;
	} );
	ms_test( "signed ACK for another batch ({$field}) keeps the rows", 'retry' === RW_Authority_Marker_Sender::send_once( 1798617600 ) && array() === RW_Authority_Publisher::$deleted );
}
// Corrupt or out-of-order stored rows are never sent or skipped.
foreach ( array( 'corrupt' => array( ms_row( 1 ), array( 'id' => 2, 'payload' => '{"x":1}' ) ), 'reordered' => array( ms_row( 2 ), ms_row( 1 ) ), 'foreign installation' => array( array( 'id' => 1, 'payload' => str_replace( MS_ID, '4f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c', ms_row( 1 )['payload'] ) ) ) ) as $name => $rows ) {
	RW_Authority_Publisher::$rows      = $rows;
	RW_Authority_Publisher::$deleted   = array();
	$GLOBALS['ms_req']                 = null;
	RW_Authority_Marker_Sender::$transport = ms_api();
	ms_test( "{$name} outbox rows block the queue (nothing sent, nothing deleted)", 'unavailable' === RW_Authority_Marker_Sender::send_once( 1798617600 ) && null === $GLOBALS['ms_req'] && array() === RW_Authority_Publisher::$deleted );
}

if ( $failures > 0 ) {
	echo $failures . " failed\n";
	exit( 1 );
}
echo "Authority marker sender tests passed\n";
