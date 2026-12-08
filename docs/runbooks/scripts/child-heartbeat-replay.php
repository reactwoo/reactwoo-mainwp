<?php
/**
 * Phase 1 gate: replay and site-spoofing checks run FROM a connected CHILD
 * site against the staging portal's heartbeat endpoint.
 *
 * wp eval-file child-heartbeat-replay.php <other_portal_site_id>
 *
 * Prints PASS/FAIL per check. Never prints secrets.
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'RW_Connector_Signing' ) ) {
	if ( class_exists( 'RW_Connector_Loader' ) ) {
		RW_Connector_Loader::load();
	} else {
		fwrite( STDERR, "Run with wp eval-file on a site with the connector enrolled.\n" );
		return;
	}
}
$other_id = isset( $args[0] ) ? absint( $args[0] ) : 0;
$site_id  = (int) get_option( 'rw_connector_site_id' );
$secret   = RW_Connector::get_site_secret();
$portal   = (string) get_option( 'rw_connector_portal_url' );
if ( ! $site_id || ! $secret || ! $portal || ! $other_id ) {
	fwrite( STDERR, "This site must be enrolled, and pass another portal site id.\n" );
	return;
}

$fails = 0;
$check = static function ( $label, $ok, $detail ) use ( &$fails ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ' (' . $detail . ")\n";
	$fails += $ok ? 0 : 1;
};
$route = '/reactwoo/v1/sites/heartbeat';
$url   = rtrim( $portal, '/' ) . '/index.php?rest_route=' . rawurlencode( $route );
$body  = wp_json_encode( array( 'connector_version' => RW_CONNECTOR_VERSION, 'site_url' => home_url(), 'wp_version' => get_bloginfo( 'version' ), 'php_version' => PHP_VERSION ) );
$send  = static function ( $headers, $b ) use ( $url ) {
	$headers['Content-Type'] = 'application/json';
	$r = wp_remote_post( $url, array( 'headers' => $headers, 'body' => $b, 'timeout' => 20, 'redirection' => 0 ) );
	return array( is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r ), is_wp_error( $r ) ? $r->get_error_code() : '' );
};

$h        = RW_Connector_Signing::build_route_headers( 'POST', $route, $body, $site_id, $secret );
list( $c1 ) = $send( $h, $body );
$check( 'P1 a correctly signed heartbeat is accepted', $c1 >= 200 && $c1 < 300, (string) $c1 );
list( $c2 ) = $send( $h, $body );
$check( 'P2 the identical heartbeat replayed is refused', $c2 >= 400 && $c2 < 500, (string) $c2 );
$spoof = RW_Connector_Signing::build_route_headers( 'POST', $route, $body, $other_id, $secret );
list( $c3 ) = $send( $spoof, $body );
$check( 'P3 a heartbeat claiming to be another site is refused', $c3 >= 400 && $c3 < 500, (string) $c3 );
$h4 = RW_Connector_Signing::build_route_headers( 'POST', $route, $body, $site_id, $secret );
list( $c4 ) = $send( $h4, str_replace( 'php_version', 'php_versiom', $body ) );
$check( 'P4 a heartbeat with a changed body is refused', $c4 >= 400 && $c4 < 500, (string) $c4 );

echo $fails ? "\n{$fails} check(s) failed.\n" : "\nAll checks passed.\n";
