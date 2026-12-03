<?php
/**
 * Connection-key rotation with overlap (connector and portal).
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-secrets.php';

$sr_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;

rw_test( 'portal and connector compute the same key fingerprint', RW_Site_Secrets::fingerprint( 'abc' ) === RW_Connector_Rotation::fingerprint( 'abc' ) );

// ---- Connector ----
$sr_old = str_repeat( '1a', 32 );
$sr_new = str_repeat( '2b', 32 );
RW_Connector_Secret_Box::store( 'rw_connector_site_secret', $sr_old );
$GLOBALS['rw_options']['rw_connector_site_id'] = 41;
$sr_signed = static function ( $route, $body, $secret, $nonce ) {
	$ts      = (string) time();
	$payload = 'POST|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-signature' => hash_hmac( 'sha256', $payload, $secret ),
			'x-rw-timestamp' => $ts,
			'x-rw-nonce'     => $nonce,
			'x-rw-site-id'   => '41',
		),
		'POST',
		$route
	);
};
$sr_route = '/reactwoo-connector/v2/rotate-secret';
$sr_req   = $sr_signed( $sr_route, wp_json_encode( array( 'new_secret' => $sr_new ) ), $sr_old, 'sr-1' );
rw_test( 'the rotate request is signed with the current key', true === RW_Connector_Signing::verify_request( $sr_req ) );
$sr_answer = RW_Connector_Rotation::rotate( $sr_req );
rw_test( 'the connector confirms with a fingerprint, not the key', is_array( $sr_answer ) && true === $sr_answer['rotated'] && RW_Site_Secrets::fingerprint( $sr_new ) === $sr_answer['fingerprint'] && false === strpos( wp_json_encode( $sr_answer ), $sr_new ) );
rw_test( 'the new key is current and stored encrypted', $sr_new === RW_Connector_Signing::site_secret() && 0 === strpos( (string) get_option( 'rw_connector_site_secret' ), 'rwsb1:' ) );
rw_test( 'the old key is kept encrypted for the grace period', 0 === strpos( (string) get_option( 'rw_connector_site_secret_previous' ), 'rwsb1:' ) && (int) get_option( 'rw_connector_site_secret_previous_until' ) > time() + 800 );
rw_test( 'during the grace period the old key still verifies', true === RW_Connector_Signing::verify_request( $sr_signed( '/reactwoo-connector/v2/status', '{}', $sr_old, 'sr-2' ) ) );
rw_test( 'the new key verifies', true === RW_Connector_Signing::verify_request( $sr_signed( '/reactwoo-connector/v2/status', '{}', $sr_new, 'sr-3' ) ) );
$sr_again = RW_Connector_Rotation::rotate( $sr_signed( $sr_route, wp_json_encode( array( 'new_secret' => $sr_new ) ), $sr_new, 'sr-4' ) );
rw_test( 'repeating the same rotation changes nothing', is_array( $sr_again ) && $sr_new === RW_Connector_Signing::site_secret() && (int) get_option( 'rw_connector_site_secret_previous_until' ) > time() );
$GLOBALS['rw_options']['rw_connector_site_secret_previous_until'] = time() - 1;
$sr_late = RW_Connector_Signing::verify_request( $sr_signed( '/reactwoo-connector/v2/status', '{}', $sr_old, 'sr-5' ) );
rw_test( 'after the grace period the old key is refused', is_wp_error( $sr_late ) && 'rw_connector_signature_invalid' === $sr_late->get_error_code() );
$sr_bad = RW_Connector_Rotation::rotate( $sr_signed( $sr_route, '{"new_secret":"short"}', $sr_new, 'sr-6' ) );
rw_test( 'a malformed new key is refused and nothing changes', is_wp_error( $sr_bad ) && 400 === $sr_bad->get_error_data()['status'] && $sr_new === RW_Connector_Signing::site_secret() );
RW_Connector::persist_enrolment( 'https://reactwoo.com', 41, str_repeat( '3c', 32 ), array() );
rw_test( 're-enrolling drops any previous key', false === get_option( 'rw_connector_site_secret_previous' ) && false === get_option( 'rw_connector_site_secret_previous_until' ) );
RW_Connector::clear_enrolment();

// ---- Portal ----
$sr_site = (object) array( 'id' => 55, 'site_url' => 'https://example.com' );
RW_Portal_Secret_Box::store( 'rw_site_secret_55', $sr_old );
$sr_c = RW_Site_Secrets::candidates( 55 );
rw_test( 'normally only the current key is accepted', array( 'current' ) === array_keys( $sr_c ) && $sr_old === $sr_c['current'] );

// Unconfirmed: the HTTP stub does not answer like a connector.
$sr_res     = RW_Site_Secrets::rotate( $sr_site );
$sr_pending = RW_Portal_Secret_Box::read( 'rw_site_secret_55_pending' );
rw_test( 'an unconfirmed rotation keeps the old key current and the new one pending', is_wp_error( $sr_res ) && 'rw_rotation_unconfirmed' === $sr_res->get_error_code() && 1 === preg_match( '/^[a-f0-9]{64}$/', $sr_pending['value'] ) && $sr_old === RW_Portal_Secret_Box::read( 'rw_site_secret_55' )['value'] );
rw_test( 'the pending key is stored encrypted', 0 === strpos( (string) get_option( 'rw_site_secret_55_pending' ), 'rwsb1:' ) );
$sr_retry_before = $sr_pending['value'];
RW_Site_Secrets::rotate( $sr_site );
rw_test( 'a retry repeats the same rotation instead of inventing another key', $sr_retry_before === RW_Portal_Secret_Box::read( 'rw_site_secret_55_pending' )['value'] );
rw_test( 'both keys are accepted while unconfirmed', array( 'current', 'pending' ) === array_keys( RW_Site_Secrets::candidates( 55 ) ) );

// Self-heal: the site signs with the pending key, which is then promoted.
$sr_ts      = (string) time();
$sr_body    = '{"site_id":55}';
$sr_payload = 'POST|/reactwoo/v1/sites/heartbeat|' . $sr_ts . '|sr-hb|' . hash( 'sha256', $sr_body );
$sr_hb      = new WP_REST_Request( $sr_body, array( 'x-rw-signature' => hash_hmac( 'sha256', $sr_payload, $sr_pending['value'] ), 'x-rw-timestamp' => $sr_ts, 'x-rw-nonce' => 'sr-hb', 'x-rw-site-id' => '55' ), 'POST', '/reactwoo/v1/sites/heartbeat' );
rw_test( 'a heartbeat signed with the pending key is accepted', true === RW_Security::verify_signed_request( $sr_hb, 55 ) );
rw_test( 'and finishes the rotation: pending becomes current', $sr_pending['value'] === RW_Portal_Secret_Box::read( 'rw_site_secret_55' )['value'] && false === get_option( 'rw_site_secret_55_pending' ) );
$sr_after = RW_Site_Secrets::candidates( 55 );
rw_test( 'the old key stays valid for the grace period', array( 'current', 'previous' ) === array_keys( $sr_after ) && $sr_old === $sr_after['previous'] );
$GLOBALS['rw_options']['rw_site_secret_55_previous_until'] = time() - 1;
rw_test( 'after the grace period only the new key is accepted', array( 'current' ) === array_keys( RW_Site_Secrets::candidates( 55 ) ) );

// Refused: remote actions paused means nothing was sent, so nothing is pending.
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
$sr_paused = RW_Site_Secrets::rotate( $sr_site );
unset( $GLOBALS['rw_options']['rw_portal_remote_actions_paused'] );
rw_test( 'a paused rotation is refused and leaves no pending key', is_wp_error( $sr_paused ) && 'rw_remote_actions_paused' === $sr_paused->get_error_code() && false === get_option( 'rw_site_secret_55_pending' ) );

RW_Site_Secrets::revoke_all( 55 );
rw_test( 'revoking removes every key for the site', false === get_option( 'rw_site_secret_55' ) && false === get_option( 'rw_site_secret_55_previous' ) && false === get_option( 'rw_site_secret_55_previous_until' ) );

$sr_admin = file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-sites-admin.php' );
rw_test( 'the admin rotate action is nonce-checked', false !== strpos( $sr_admin, "wp_verify_nonce( \$nonce, 'rw_rotate_key_' . \$site_id )" ) );

unset( $GLOBALS['rw_options']['rw_connector_site_id'], $GLOBALS['rw_wp_rand'] );
$GLOBALS['wpdb'] = $sr_wpdb;
