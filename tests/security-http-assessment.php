<?php
/** Bounded HTTP security-policy fixtures. No outbound traffic. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-security-http-assessment.php';

$sh_now = 1700000000;
$sh_html = array( 'name' => 'Content-Type', 'value' => 'text/html; charset=UTF-8' );
$sh_headers = array(
	$sh_html,
	array( 'name' => 'Strict-Transport-Security', 'value' => 'max-age=31536000; includeSubDomains' ),
	array( 'name' => 'X-Content-Type-Options', 'value' => 'nosniff' ),
	array( 'name' => 'Referrer-Policy', 'value' => 'strict-origin-when-cross-origin' ),
	array( 'name' => 'Content-Security-Policy', 'value' => "default-src 'self'; script-src 'nonce-fixture-never-exported'" ),
);
$sh_capture = array(
	'captured_at' => $sh_now,
	'scope_verified' => true,
	'tls_verified' => true,
	'headers_complete' => true,
	'redirect_followed' => false,
	'scheme' => 'https',
	'status' => 200,
	'headers' => $sh_headers,
);
$sh_assess = static function ( $changes ) use ( $sh_capture, $sh_now ) {
	return RW_Maint_Security_HTTP_Assessment::assess( array_merge( $sh_capture, $changes ), $sh_now );
};
$sh_good = $sh_assess( array() );
$sh_missing = $sh_assess( array( 'headers' => array( $sh_html ) ) );
$sh_cases = array(
	'HTTPS HTML response verifies three narrow policies but CSP requires review' => array_column( $sh_good['checks'], 'state' ) === array( 'pass', 'pass', 'pass', 'manual_required' ),
	'fixed evidence and source revision are timestamped' => '2023-11-14T22:13:20Z' === $sh_good['observed_at'] && 'http-headers.v1' === $sh_good['source_revision'] && 'hsts_max_age_meets_policy' === $sh_good['checks'][0]['evidence_code'],
	'missing headers remain scoped hardening findings, referrer browser default unverified' => array_column( $sh_missing['checks'], 'state' ) === array( 'fail', 'fail', 'manual_required', 'fail' ),
	'no raw CSP nonce, directives, header values or request target exported' => false === strpos( json_encode( $sh_good ), 'fixture-never-exported' ) && false === strpos( json_encode( $sh_good ), 'default-src' ) && false === strpos( json_encode( $sh_good ), '31536000' ),
);
foreach ( array(
	'wrong scope' => array( 'scope_verified' => false ),
	'unverified TLS' => array( 'tls_verified' => false ),
	'partial capture' => array( 'headers_complete' => false ),
	'followed redirect' => array( 'redirect_followed' => true ),
	'HTTP not HTTPS' => array( 'scheme' => 'http' ),
	'non-success status' => array( 'status' => 302 ),
	'error page' => array( 'status' => 403 ),
	'future capture' => array( 'captured_at' => $sh_now + 1 ),
	'stale capture' => array( 'captured_at' => $sh_now - 901 ),
	'missing capture time' => array( 'captured_at' => null ),
	'non-HTML content' => array( 'headers' => array( array( 'name' => 'Content-Type', 'value' => 'application/json' ) ) ),
	'duplicate content type' => array( 'headers' => array_merge( $sh_headers, array( $sh_html ) ) ),
	'too many lines' => array( 'headers' => array_fill( 0, 65, $sh_html ) ),
	'oversized field' => array( 'headers' => array( $sh_html, array( 'name' => 'Content-Security-Policy', 'value' => str_repeat( 'x', 4097 ) ) ) ),
	'oversized capture' => array( 'headers' => array_merge( array( $sh_html ), array_fill( 0, 9, array( 'name' => 'Content-Security-Policy', 'value' => str_repeat( 'x', 4096 ) ) ) ) ),
	'unexpected sensitive header' => array( 'headers' => array( $sh_html, array( 'name' => 'Set-Cookie', 'value' => 'fixture-not-exported' ) ) ),
	'folded header value' => array( 'headers' => array( $sh_html, array( 'name' => 'X-Content-Type-Options', 'value' => "nosniff\r\nx: y" ) ) ),
) as $sh_label => $sh_change ) {
	$sh_check = $sh_assess( $sh_change );
	$sh_cases[ $sh_label . ' cannot produce pass or fail' ] = array_column( $sh_check['checks'], 'state' ) === array( 'unknown', 'unknown', 'unknown', 'unknown' );
}
foreach ( array(
	array( 'max-age=0', 'fail', 'hsts_disabled' ),
	array( 'max-age=60', 'fail', 'hsts_max_age_below_policy' ),
	array( 'max-age="31536000"; preload', 'pass', 'hsts_max_age_meets_policy' ),
	array( 'MAX-AGE=63072000; includeSubDomains', 'pass', 'hsts_max_age_meets_policy' ),
	array( 'max-age=31536000; max-age=0', 'unknown', 'hsts_header_ambiguous' ),
	array( 'max-age=31536000; includeSubDomains; includeSubDomains', 'unknown', 'hsts_header_ambiguous' ),
	array( 'max-age=31536000, max-age=0', 'unknown', 'hsts_header_unrecognized' ),
	array( 'includeSubDomains', 'unknown', 'hsts_max_age_unverified' ),
	array( 'max-age=-1', 'unknown', 'hsts_header_unrecognized' ),
) as $sh_case ) {
	$sh_check = $sh_assess( array( 'headers' => array( $sh_html, array( 'name' => 'Strict-Transport-Security', 'value' => $sh_case[0] ) ) ) );
	$sh_cases[ 'HSTS fixture ' . count( $sh_cases ) ] = $sh_case[1] === $sh_check['checks'][0]['state'] && $sh_case[2] === $sh_check['checks'][0]['evidence_code'];
}
$sh_check = $sh_assess( array( 'headers' => array_merge( $sh_headers, array( array( 'name' => 'strict-transport-security', 'value' => 'max-age=0' ), array( 'name' => 'X-Content-Type-Options', 'value' => 'nosniff' ) ) ) ) );
$sh_cases['case-insensitive duplicate HSTS and nosniff never pass'] = array_column( $sh_check['checks'], 'state' ) === array( 'unknown', 'unknown', 'pass', 'manual_required' );
$sh_check = $sh_assess( array( 'headers' => array( $sh_html, array( 'name' => 'Referrer-Policy', 'value' => 'unsafe-url' ), array( 'name' => 'Content-Security-Policy-Report-Only', 'value' => "default-src 'none'" ) ) ) );
$sh_cases['unsafe referrer and report-only CSP produce narrow recommendations'] = 'fail' === $sh_check['checks'][2]['state'] && 'csp_report_only' === $sh_check['checks'][3]['evidence_code'];
$sh_check = $sh_assess( array( 'headers' => array( $sh_html, array( 'name' => 'Referrer-Policy', 'value' => 'no-referrer, strict-origin-when-cross-origin' ) ) ) );
$sh_cases['referrer fallback list requires review'] = 'manual_required' === $sh_check['checks'][2]['state'];

foreach ( $sh_cases as $sh_label => $sh_passed ) {
	if ( function_exists( 'rw_test' ) ) {
		rw_test( 'security HTTP assessment: ' . $sh_label, $sh_passed );
		continue;
	}
	if ( ! $sh_passed ) {
		fwrite( STDERR, 'HTTP assessment fixture failed: ' . $sh_label . "\n" );
		exit( 1 );
	}
}
if ( ! function_exists( 'rw_test' ) ) {
	echo "HTTP security assessment fixtures passed\n";
}
