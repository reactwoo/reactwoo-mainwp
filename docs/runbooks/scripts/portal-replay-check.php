<?php
/**
 * Phase 1 gate: replay, tampering and cross-site checks run FROM the staging
 * portal against CHILD and maint. Read-only: every request either reads status
 * or must be refused.
 *
 * wp eval-file portal-replay-check.php <child_portal_site_id> <other_portal_site_id> <other_tenant_user_id>
 *
 * Prints PASS/FAIL per check. Never prints secrets.
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'RW_WordPress_Client' ) ) {
	fwrite( STDERR, "Run with wp eval-file on the staging portal.\n" );
	return;
}
list( $child_id, $other_id, $other_tenant ) = array_map( 'absint', array_slice( $args, 0, 3 ) + array( 0, 0, 0 ) );
if ( ! $child_id || ! $other_id || ! $other_tenant ) {
	fwrite( STDERR, "Usage: wp eval-file portal-replay-check.php <child_site_id> <other_site_id> <other_tenant_user_id>\n" );
	return;
}

$fails = 0;
$check = static function ( $label, $ok, $detail ) use ( &$fails ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ' (' . $detail . ")\n";
	$fails += $ok ? 0 : 1;
};
$code = static function ( $r ) {
	return is_wp_error( $r ) ? 'error:' . $r->get_error_code() : (string) wp_remote_retrieve_response_code( $r );
};
$refused = static function ( $r ) {
	if ( is_wp_error( $r ) ) {
		return false; // A transport error is not a refusal; investigate.
	}
	$c = (int) wp_remote_retrieve_response_code( $r );
	return $c >= 400 && $c < 500;
};
$sign = static function ( $method, $route, $body, $site_id, $secret, $timestamp, $nonce ) {
	return array(
		'Accept'         => 'application/json',
		'X-RW-Site-ID'   => (string) $site_id,
		'X-RW-Timestamp' => (string) $timestamp,
		'X-RW-Nonce'     => $nonce,
		'X-RW-Signature' => hash_hmac( 'sha256', strtoupper( $method ) . '|' . $route . '|' . $timestamp . '|' . $nonce . '|' . hash( 'sha256', (string) $body ), (string) $secret ),
	);
};

// ---- Portal -> CHILD connector ----
$child = RW_Sites::get_site( $child_id );
$child_secret = RW_Tokens::get_site_secret( $child_id );
$other_secret = RW_Tokens::get_site_secret( $other_id );
if ( ! $child || ! $child_secret || ! $other_secret ) {
	fwrite( STDERR, "Both sites must exist on the portal and have connection keys.\n" );
	return;
}
$root   = trailingslashit( (string) ( ! empty( $child->rest_root ) ? $child->rest_root : untrailingslashit( $child->site_url ) . '/wp-json/' ) );
$status = '/reactwoo-connector/v2/status';
$url    = $root . ltrim( $status, '/' );
$get    = static function ( $u, $h ) {
	return wp_remote_get( $u, array( 'headers' => $h, 'timeout' => 20, 'redirection' => 0 ) );
};

$nonce = bin2hex( random_bytes( 16 ) );
$h     = $sign( 'GET', $status, '', $child_id, $child_secret, time(), $nonce );
$r1    = $get( $url, $h );
$check( 'C1 a correctly signed status request is accepted', 200 === (int) wp_remote_retrieve_response_code( $r1 ), $code( $r1 ) );
$r2 = $get( $url, $h );
$check( 'C2 the identical request replayed is refused', $refused( $r2 ), $code( $r2 ) );
$r3 = $get( $url, $sign( 'GET', $status, '', $child_id, $child_secret, time() - 600, bin2hex( random_bytes( 16 ) ) ) );
$check( 'C3 a request timestamped 10 minutes ago is refused', $refused( $r3 ), $code( $r3 ) );
$r4 = $get( $root . 'reactwoo-connector/v2/identity', $sign( 'GET', $status, '', $child_id, $child_secret, time(), bin2hex( random_bytes( 16 ) ) ) );
$check( 'C4 a signature for one route used on another is refused', $refused( $r4 ), $code( $r4 ) );
$r5 = $get( $url, $sign( 'GET', $status, '', $child_id, $other_secret, time(), bin2hex( random_bytes( 16 ) ) ) );
$check( 'C5 a request signed with another site\'s key is refused', $refused( $r5 ), $code( $r5 ) );

// ---- Portal -> maint bridge ----
$client = new ReflectionClass( 'RW_Maint_Client' );
$hdrs   = $client->getMethod( 'build_signature_headers' );
$hdrs->setAccessible( true );
$base   = $client->getMethod( 'endpoint_url' );
$base->setAccessible( true );
$test_url = $base->invoke( null, 'test' );
$body     = '{}';
$bh       = $hdrs->invoke( null, 'POST', 'test', $body );
$bh['Content-Type'] = 'application/json';
$post = static function ( $u, $h, $b ) {
	return wp_remote_post( $u, array( 'headers' => $h, 'body' => $b, 'timeout' => 20, 'redirection' => 0 ) );
};
$b1 = $post( $test_url, $bh, $body );
$check( 'H1 a correctly signed hub request is accepted', 200 === (int) wp_remote_retrieve_response_code( $b1 ), $code( $b1 ) );
$b2 = $post( $test_url, $bh, $body );
$check( 'H2 the identical hub request replayed is refused', $refused( $b2 ), $code( $b2 ) );
$b3 = $post( $test_url, $bh, '{"x":1}' );
$check( 'H3 a hub request with a changed body is refused', $refused( $b3 ), $code( $b3 ) );

// ---- Cross-tenant through the Connect gateway on maint ----
$base_url  = $client->getMethod( 'get_base_url' );
$base_url->setAccessible( true );
$jobs_url  = RW_Rest_Url::build( (string) $base_url->invoke( null ), '/reactwoo-connect/v1/jobs', RW_Rest_Url::configured_style() );
$job_body  = wp_json_encode( array( 'portal_site_id' => $child_id, 'tenant_id' => $other_tenant, 'capability' => 'diagnostics.read', 'idempotency_key' => 'gate-xt-' . time(), 'args' => (object) array() ) );
$path      = RW_Rest_Url::sign_path( '/reactwoo-connect/v1/jobs' );
$ts        = (string) time();
$jn        = bin2hex( random_bytes( 16 ) );
$secret_m  = $client->getMethod( 'get_secret' );
$secret_m->setAccessible( true );
$jh = array(
	'Content-Type'   => 'application/json',
	'X-RW-Timestamp' => $ts,
	'X-RW-Nonce'     => $jn,
	'X-RW-Path'      => $path,
	'X-RW-Signature' => hash_hmac( 'sha256', 'POST|' . $path . '|' . $ts . '|' . $jn . '|' . hash( 'sha256', $job_body ), (string) $secret_m->invoke( null ) ),
);
$g1   = $post( (string) $jobs_url, $jh, $job_body );
$data = json_decode( (string) wp_remote_retrieve_body( $g1 ), true );
$g1_code = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
if ( 503 === (int) wp_remote_retrieve_response_code( $g1 ) && 'rw_connect_entitlement_unavailable' === $g1_code ) {
	// Refused, but for the wrong reason: the hub could not ask the portal who owns the site.
	echo "BLOCKED G1 the hub could not confirm the site's owner (503 rw_connect_entitlement_unavailable). Set maint Settings > MainWP Bridge > Support Portal URL (92b) and rerun.\n";
	++$fails;
} else {
	$check( 'G1 a job for CHILD on behalf of another customer is refused (tenant mismatch)', 403 === (int) wp_remote_retrieve_response_code( $g1 ) && 'rw_connect_tenant_mismatch' === $g1_code, $code( $g1 ) . ' ' . $g1_code );
}
$g2 = wp_remote_post( (string) $jobs_url, array( 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => $job_body, 'timeout' => 20, 'redirection' => 0 ) );
$check( 'G2 an unsigned gateway request is refused', $refused( $g2 ), $code( $g2 ) );

echo $fails ? "\n{$fails} check(s) failed.\n" : "\nAll checks passed.\n";
