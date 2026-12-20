<?php
/** Native assessment signed route opt-in and scope fixtures. */
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-native-assessment-route.php';
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-origin.php';

$nr_route = RW_Connector_Native_Assessment_Route::ROUTE;
$nr_registered = $GLOBALS['rw_registered_routes'] ?? array();
$GLOBALS['rw_registered_routes'] = array();
RW_Connector::register_routes();
rw_test( 'native policy route is absent without explicit opt-in', ! isset( $GLOBALS['rw_registered_routes'][ ltrim( $nr_route, '/' ) ] ) && ! RW_Connector_Native_Assessment_Route::enabled() );

$nr_opts = $GLOBALS['rw_options'];
$nr_wpdb = $GLOBALS['wpdb'];
$nr_prior_home = $GLOBALS['rw_home_url'] ?? null;
$nr_prior_rand = $GLOBALS['rw_wp_rand'] ?? null;
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;
$GLOBALS['rw_home_url'] = 'https://fixture.example';
$GLOBALS['rw_options']['rw_connector_site_id'] = '42';
$GLOBALS['rw_options']['rw_connector_site_secret'] = 'fixture-native-signing';
$GLOBALS['rw_options'][ RW_Connector_Origin::OPTION ] = RW_Connector_Origin::current();
unset( $GLOBALS['rw_options']['rw_connector_remote_disabled'], $GLOBALS['rw_options']['rw_connector_site_secret_previous_until'] );

$nr_body = wp_json_encode( array( 'schema' => 'security.native-policy-request/v1', 'portal_site_id' => 42, 'request_id' => str_repeat( 'a', 32 ) ), JSON_UNESCAPED_SLASHES );
$nr_request = static function ( $nonce, $body, $header = '42', $time = null, $forge = false ) use ( $nr_route ) {
	$ts = (string) ( $time ?? time() );
	$signed = 'POST|' . $nr_route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-site-id' => $header,
			'x-rw-timestamp' => $ts,
			'x-rw-nonce' => $nonce,
			'x-rw-signature' => $forge ? str_repeat( 'f', 64 ) : hash_hmac( 'sha256', $signed, 'fixture-native-signing' ),
		),
		'POST', $nr_route
	);
};
$nr_before = $GLOBALS['wpdb']->nonce_rows;
rw_test( 'disabled native route refuses even a signed request and does not claim a nonce',
	is_wp_error( RW_Connector_Native_Assessment_Route::authorize( $nr_request( 'nr-off', $nr_body ) ) ) &&
	$nr_before === $GLOBALS['wpdb']->nonce_rows );

define( 'RW_CONNECTOR_NATIVE_ASSESSMENT_ENABLED', true );
RW_Connector::register_routes();
$nr_registered_route = $GLOBALS['rw_registered_routes'][ ltrim( $nr_route, '/' ) ] ?? array();
rw_test( 'opted-in route is a POST with dedicated permission callback and no GET', array( 'RW_Connector_Native_Assessment_Route', 'authorize' ) === ( $nr_registered_route['permission_callback'] ?? null ) && WP_REST_Server::CREATABLE === ( $nr_registered_route['methods'] ?? null ) );
$nr_valid = $nr_request( 'nr-valid', $nr_body );
rw_test( 'native policy authorizes a site-bound canonical signed request', true === RW_Connector_Native_Assessment_Route::authorize( $nr_valid ) );
$nr_replay = RW_Connector_Native_Assessment_Route::authorize( $nr_valid );
rw_test( 'native policy rejects replay via existing nonce store', is_wp_error( $nr_replay ) && 'rw_connector_replay' === $nr_replay->get_error_code() );

$nr_before = $GLOBALS['wpdb']->nonce_rows;
foreach ( array(
	'wrong signed body site' => $nr_request( 'nr-body', str_replace( ':42,', ':43,', $nr_body ) ),
	'missing site header' => $nr_request( 'nr-header-empty', $nr_body, '' ),
	'wrong site header' => $nr_request( 'nr-header-wrong', $nr_body, '43' ),
	'non-canonical site header' => $nr_request( 'nr-header-leading-zero', $nr_body, '042' ),
	'future timestamp' => $nr_request( 'nr-future', $nr_body, '42', time() + 90 ),
	'stale timestamp' => $nr_request( 'nr-stale', $nr_body, '42', time() - 90 ),
	'forged signature' => $nr_request( 'nr-forged', $nr_body, '42', null, true ),
	'oversized body' => $nr_request( 'nr-big', str_repeat( ' ', 513 ) ),
	'duplicate JSON key' => $nr_request( 'nr-dupe', str_replace( '"portal_site_id":42,', '"portal_site_id":42,"portal_site_id":42,', $nr_body ) ),
	'noncanonical JSON' => $nr_request( 'nr-space', ' ' . $nr_body ),
	'extra fields' => $nr_request( 'nr-extra', substr( $nr_body, 0, -1 ) . ',"inventory":true}' ),
) as $nr_label => $nr_bad ) {
	rw_test( 'native policy refuses ' . $nr_label, is_wp_error( RW_Connector_Native_Assessment_Route::authorize( $nr_bad ) ) );
}
rw_test( 'invalid native requests do not claim a nonce', $nr_before === $GLOBALS['wpdb']->nonce_rows );

$GLOBALS['rw_options']['rw_connector_remote_disabled'] = '1';
rw_test( 'native opt-in still respects site-owner kill switch', is_wp_error( RW_Connector_Native_Assessment_Route::authorize( $nr_request( 'nr-kill', $nr_body ) ) ) );
unset( $GLOBALS['rw_options']['rw_connector_remote_disabled'] );
$GLOBALS['rw_home_url'] = 'https://clone.example';
rw_test( 'native policy refuses cloned installation even with original signing credentials', is_wp_error( RW_Connector_Native_Assessment_Route::authorize( $nr_request( 'nr-clone', $nr_body ) ) ) );
$GLOBALS['rw_home_url'] = 'https://fixture.example';
unset( $GLOBALS['rw_options'][ RW_Connector_Origin::OPTION ] );
rw_test( 'native policy refuses unknown enrollment origin without creating one', is_wp_error( RW_Connector_Native_Assessment_Route::authorize( $nr_request( 'nr-unknown-origin', $nr_body ) ) ) && ! isset( $GLOBALS['rw_options'][ RW_Connector_Origin::OPTION ] ) );
$GLOBALS['rw_options'][ RW_Connector_Origin::OPTION ] = RW_Connector_Origin::current();

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['rw_native_fixture_multisite'] );
	}
}
if ( ! function_exists( 'force_ssl_admin' ) ) {
	function force_ssl_admin() {
		return true;
	}
}
$nr_execute = $nr_request( 'nr-execute', $nr_body );
$nr_execute_allowed = RW_Connector_Native_Assessment_Route::authorize( $nr_execute );
$nr_response = true === $nr_execute_allowed ? RW_Connector_Native_Assessment_Route::handle( $nr_execute ) : $nr_execute_allowed;
$nr_data = $nr_response instanceof WP_REST_Response ? $nr_response->get_data() : array();
rw_test( 'authorized native response echoes correlation ID with fixed checks and no inventory or site identity',
	$nr_response instanceof WP_REST_Response && 200 === $nr_response->get_status() &&
	'security.native-policy-result/v1' === ( $nr_data['schema'] ?? null ) &&
	str_repeat( 'a', 32 ) === ( $nr_data['request_id'] ?? null ) &&
	3 === count( $nr_data['checks'] ?? array() ) && ! isset( $nr_data['inventory'] ) && ! isset( $nr_data['portal_site_id'] ) );
rw_test( 'native policy response is private and not cacheable', $nr_response instanceof WP_REST_Response && 'no-store, private' === ( $nr_response->get_headers()['Cache-Control'] ?? null ) );
rw_contract_sample( 'security-native-policy-request.v1', 'canonical-request', json_decode( $nr_body, true ) );
rw_contract_sample( 'security-native-policy-result.v1', 'signed-route', $nr_data );
$GLOBALS['rw_native_fixture_multisite'] = true;
$nr_multi = $nr_request( 'nr-multi', $nr_body );
$nr_multi_ok = RW_Connector_Native_Assessment_Route::authorize( $nr_multi );
$nr_multi_response = true === $nr_multi_ok ? RW_Connector_Native_Assessment_Route::handle( $nr_multi ) : $nr_multi_ok;
$nr_multi_data = $nr_multi_response instanceof WP_REST_Response ? $nr_multi_response->get_data() : array();
rw_test( 'multisite returns only manual-required checks', 'multisite_unverified' === ( $nr_multi_data['scope'] ?? null ) &&
	array( 'manual_required', 'manual_required', 'manual_required' ) === array_column( $nr_multi_data['checks'] ?? array(), 'state' ) );
rw_contract_sample( 'security-native-policy-result.v1', 'multisite-route', $nr_multi_data );
unset( $GLOBALS['rw_native_fixture_multisite'] );
$GLOBALS['rw_options'] = $nr_opts;
$GLOBALS['wpdb'] = $nr_wpdb;
$GLOBALS['rw_registered_routes'] = $nr_registered;
if ( null === $nr_prior_home ) {
	unset( $GLOBALS['rw_home_url'] );
} else {
	$GLOBALS['rw_home_url'] = $nr_prior_home;
}
if ( null === $nr_prior_rand ) {
	unset( $GLOBALS['rw_wp_rand'] );
} else {
	$GLOBALS['rw_wp_rand'] = $nr_prior_rand;
}
