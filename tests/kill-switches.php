<?php
/**
 * Kill switches: site owner (connector), portal-wide and hub-side pauses.
 * They block only actions that change customer sites.
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-settings.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-settings.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php';

$rw_ks_wpdb      = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;

// ---- Connector: site-owner switch ----
$GLOBALS['rw_options']['rw_connector_site_secret'] = 'conn-secret';
$GLOBALS['rw_options']['rw_connector_site_id']     = 31;
$rw_ks_conn = static function ( $nonce ) {
	$ts      = (string) time();
	$body    = '{}';
	$payload = 'POST|/reactwoo-connector/v2/snapshot|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-signature' => hash_hmac( 'sha256', $payload, 'conn-secret' ),
			'x-rw-timestamp' => $ts,
			'x-rw-nonce'     => $nonce,
			'x-rw-site-id'   => '31',
		),
		'POST',
		'/reactwoo-connector/v2/snapshot'
	);
};
rw_test( 'remote access is on by default', false === RW_Connector_Signing::remote_disabled() );
rw_test( 'a signed request is accepted while remote access is on', true === RW_Connector_Signing::verify_request( $rw_ks_conn( 'ks-1' ) ) );
$GLOBALS['rw_options']['rw_connector_remote_disabled'] = '1';
$rw_ks_off = RW_Connector_Signing::verify_request( $rw_ks_conn( 'ks-2' ) );
rw_test( 'the site owner can refuse every signed request', is_wp_error( $rw_ks_off ) && 'rw_connector_remote_disabled' === $rw_ks_off->get_error_code() && 403 === $rw_ks_off->get_error_data()['status'] );
rw_test( 'a refused request does not use up its nonce', ! isset( $GLOBALS['wpdb']->nonce_rows[ RW_Connector_Nonce_Store::option_name( 'connector|ks-2' ) ] ) );
$GLOBALS['rw_options']['rw_connector_portal_url'] = 'https://reactwoo.com';
$GLOBALS['rw_requests'] = array();
RW_Connector::send_heartbeat();
$rw_ks_hb = end( $GLOBALS['rw_requests'] );
$rw_ks_hb_body = is_array( $rw_ks_hb ) ? json_decode( $rw_ks_hb['args']['body'], true ) : array();
rw_test( 'heartbeats keep running and report that remote access is off', is_array( $rw_ks_hb_body ) && true === $rw_ks_hb_body['remote_disabled'] );
unset( $GLOBALS['rw_options']['rw_connector_remote_disabled'] );
rw_test( 'turning it back on restores signed access', true === RW_Connector_Signing::verify_request( $rw_ks_conn( 'ks-3' ) ) );
unset( $GLOBALS['rw_options']['rw_connector_site_secret'], $GLOBALS['rw_options']['rw_connector_site_id'], $GLOBALS['rw_options']['rw_connector_portal_url'] );

// ---- Portal: global pause ----
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
rw_test( 'the portal pause reads its setting', true === RW_Portal_Settings::remote_actions_paused() );
$GLOBALS['rw_requests'] = array();
$rw_ks_write = RW_WordPress_Client::signed_connector_request( 'https://customer.example/wp-json/', '/reactwoo-connector/v2/snapshot', 'POST', '{}', 9, 'secret', 20 );
rw_test( 'while paused the portal sends no connector write', is_wp_error( $rw_ks_write ) && 'rw_remote_actions_paused' === $rw_ks_write->get_error_code() && array() === $GLOBALS['rw_requests'] );
$rw_ks_install = RW_WordPress_Client::signed_connector_request( 'https://customer.example/wp-json/', '/reactwoo-connector/v1/install-components', 'POST', '{}', 9, 'secret', 20 );
rw_test( 'while paused component installs are refused', is_wp_error( $rw_ks_install ) && 'rw_remote_actions_paused' === $rw_ks_install->get_error_code() );
$rw_ks_read = RW_WordPress_Client::signed_connector_request( 'https://customer.example/wp-json/', '/reactwoo-connector/v2/status', 'GET', '', 9, 'secret', 20 );
rw_test( 'while paused status reads still go out', ! ( is_wp_error( $rw_ks_read ) && 'rw_remote_actions_paused' === $rw_ks_read->get_error_code() ) );

$rw_ks_post = new ReflectionMethod( 'RW_Maint_Client', 'post' );
$rw_ks_post->setAccessible( true );
foreach ( array( 'backup', 'run-updates', 'security-scan', 'enroll', 'resume', 'reconnect' ) as $rw_ks_action ) {
	$rw_ks_res = $rw_ks_post->invoke( null, $rw_ks_action, array( 'site_id' => 9 ) );
	rw_test( "while paused the portal does not ask the hub to {$rw_ks_action}", is_wp_error( $rw_ks_res ) && 'rw_remote_actions_paused' === $rw_ks_res->get_error_code() );
}
$rw_ks_suspend = $rw_ks_post->invoke( null, 'suspend', array( 'site_id' => 9 ) );
rw_test( 'while paused suspend still reaches the hub', ! ( is_wp_error( $rw_ks_suspend ) && 'rw_remote_actions_paused' === $rw_ks_suspend->get_error_code() ) );
unset( $GLOBALS['rw_options']['rw_portal_remote_actions_paused'] );
rw_test( 'unpaused, the portal sends connector writes again', ! ( ( $r = RW_WordPress_Client::signed_connector_request( 'https://customer.example/wp-json/', '/reactwoo-connector/v2/snapshot', 'POST', '{}', 9, 'secret', 20 ) ) instanceof WP_Error && 'rw_remote_actions_paused' === $r->get_error_code() ) );

// ---- Bridge: hub-side pause ----
$rw_ks_bridge = static function ( $route, $nonce ) {
	$ts      = (string) time();
	$body    = '{"portal_site_id":9}';
	$payload = 'POST|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-signature' => hash_hmac( 'sha256', $payload, str_repeat( 'ab', 32 ) ),
			'x-rw-timestamp' => $ts,
			'x-rw-nonce'     => $nonce,
			'x-rw-path'      => $route,
		),
		'POST',
		$route
	);
};
$GLOBALS['rw_options']['rw_maint_portal_secret'] = str_repeat( 'ab', 32 );
rw_test( 'unpaused, the hub accepts a signed backup request', true === RW_Maint_Rest_Controller::authorize_request( $rw_ks_bridge( '/reactwoo-maint/v1/backup', 'kb-1' ) ) );
$GLOBALS['rw_options']['rw_maint_remote_actions_paused'] = 1;
foreach ( array( 'backup', 'run-updates', 'security-scan', 'enroll', 'resume', 'reconnect' ) as $i => $rw_ks_route ) {
	$rw_ks_res = RW_Maint_Rest_Controller::authorize_request( $rw_ks_bridge( '/reactwoo-maint/v1/' . $rw_ks_route, 'kb-p' . $i ) );
	rw_test( "while paused the hub refuses {$rw_ks_route}", is_wp_error( $rw_ks_res ) && 'rw_remote_actions_paused' === $rw_ks_res->get_error_code() && 503 === $rw_ks_res->get_error_data()['status'] );
}
foreach ( array( 'suspend', 'disconnect', 'offboard', 'check', 'sync', 'status', 'test' ) as $i => $rw_ks_route ) {
	rw_test( "while paused the hub still allows {$rw_ks_route}", true === RW_Maint_Rest_Controller::authorize_request( $rw_ks_bridge( '/reactwoo-maint/v1/' . $rw_ks_route, 'kb-a' . $i ) ) );
}
$rw_ks_forged = RW_Maint_Rest_Controller::authorize_request( new WP_REST_Request( '{}', array( 'x-rw-signature' => str_repeat( 'f', 64 ), 'x-rw-timestamp' => (string) time(), 'x-rw-nonce' => 'kb-f', 'x-rw-path' => '/reactwoo-maint/v1/backup' ), 'POST', '/reactwoo-maint/v1/backup' ) );
rw_test( 'a forged request is still rejected as unauthorised, not as paused', is_wp_error( $rw_ks_forged ) && 'rw_remote_actions_paused' !== $rw_ks_forged->get_error_code() );
unset( $GLOBALS['rw_options']['rw_maint_remote_actions_paused'] );

$rw_ks_actions_src = file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-customer-actions.php' );
rw_test( 'customers see the paused and turned-off messages, not a generic failure', false !== strpos( $rw_ks_actions_src, "'rw_remote_actions_paused'," ) && false !== strpos( $rw_ks_actions_src, "'rw_connector_remote_disabled'," ) );

$GLOBALS['rw_options']['rw_maint_portal_secret'] = str_repeat( 'ab', 32 );
unset( $GLOBALS['rw_wp_rand'] );
$GLOBALS['wpdb'] = $rw_ks_wpdb;
