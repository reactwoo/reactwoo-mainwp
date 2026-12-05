<?php
/**
 * Clone and move detection (connector and portal).
 */

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-origin.php';

$or_saved_home   = isset( $GLOBALS['rw_home_url'] ) ? $GLOBALS['rw_home_url'] : null;
$or_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;

// ---- Normalisation, identical on both sides ----
$or_cases = array(
	'https://www.Example.com/'        => 'example.com',
	'http://example.com'              => 'example.com',
	'https://example.com:443/'        => 'example.com',
	'https://example.com:8443/shop/'  => 'example.com:8443/shop',
	'https://staging.example.com'     => 'staging.example.com',
	'https://example.com/Shop'        => 'example.com/shop',
	'not a url'                       => '',
);
$or_all = true;
foreach ( $or_cases as $in => $want ) {
	$or_all = $or_all && $want === RW_Connector_Origin::normalise( $in ) && $want === RW_Site_Origin::normalise( $in );
}
rw_test( 'scheme, www, default port and trailing slash do not count as a move', $or_all );
$or_norm_src = static function ( $path ) {
	$src = file_get_contents( $path );
	$a   = strpos( $src, 'public static function normalise(' );
	return substr( $src, $a, strpos( $src, "\n\t}\n", $a ) - $a );
};
rw_test( 'the portal and connector normalise addresses with the same code', $or_norm_src( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-origin.php' ) === $or_norm_src( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-origin.php' ) );

// ---- Connector ----
$GLOBALS['rw_home_url'] = 'https://shop.example.com';
delete_option( 'rw_connector_enrolled_origin' );
$GLOBALS['rw_options']['rw_connector_site_id']     = 61;
RW_Connector_Secret_Box::store( 'rw_connector_site_secret', str_repeat( '4d', 32 ) );
rw_test( 'a site connected before this check records its address on first use', 'shop.example.com' === RW_Connector_Origin::enrolled() && 'shop.example.com' === get_option( 'rw_connector_enrolled_origin' ) );
rw_test( 'an unchanged site is not flagged', false === RW_Connector_Origin::changed() );
$GLOBALS['rw_home_url'] = 'http://www.shop.example.com/';
rw_test( 'switching to https or www is not a move', false === RW_Connector_Origin::changed() );

$or_signed = static function ( $route, $nonce ) {
	$ts      = (string) time();
	$payload = 'POST|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', '{}' );
	return new WP_REST_Request( '{}', array( 'x-rw-signature' => hash_hmac( 'sha256', $payload, str_repeat( '4d', 32 ) ), 'x-rw-timestamp' => $ts, 'x-rw-nonce' => $nonce, 'x-rw-site-id' => '61' ), 'POST', $route );
};
rw_test( 'before a move, remote actions are accepted', true === RW_Connector_Signing::verify_request( $or_signed( '/reactwoo-connector/v2/snapshot', 'or-1' ) ) );

$GLOBALS['rw_home_url'] = 'https://staging.shop.example.com';
rw_test( 'a copy on another address is flagged', true === RW_Connector_Origin::changed() );
$or_write = RW_Connector_Signing::verify_request( $or_signed( '/reactwoo-connector/v2/snapshot', 'or-2' ) );
rw_test( 'on the copy, remote actions are refused with 409', is_wp_error( $or_write ) && 'rw_connector_origin_changed' === $or_write->get_error_code() && 409 === $or_write->get_error_data()['status'] );
rw_test( 'the refusal does not use up the nonce', ! isset( $GLOBALS['wpdb']->nonce_rows[ RW_Connector_Nonce_Store::option_name( 'connector|or-2' ) ] ) );
rw_test( 'the rotate-key route is refused on the copy too', is_wp_error( RW_Connector_Signing::verify_request( $or_signed( '/reactwoo-connector/v2/rotate-secret', 'or-3' ) ) ) );
rw_test( 'status reads still work on the copy', true === RW_Connector_Signing::verify_request( $or_signed( '/reactwoo-connector/v2/status', 'or-4' ) ) );

$GLOBALS['rw_options']['rw_connector_portal_url'] = 'https://reactwoo.com';
$GLOBALS['rw_requests'] = array();
RW_Connector::send_heartbeat();
$or_hb   = end( $GLOBALS['rw_requests'] );
$or_body = is_array( $or_hb ) ? json_decode( $or_hb['args']['body'], true ) : array();
rw_test( 'the heartbeat reports the new address and the change', 'https://staging.shop.example.com' === $or_body['site_url'] && true === $or_body['origin_changed'] );

RW_Connector::persist_enrolment( 'https://reactwoo.com', 61, str_repeat( '5e', 32 ), array() );
rw_test( 'reconnecting at the new address records it and clears the flag', 'staging.shop.example.com' === get_option( 'rw_connector_enrolled_origin' ) && false === RW_Connector_Origin::changed() );
RW_Connector::clear_enrolment();
rw_test( 'disconnecting forgets the recorded address', false === get_option( 'rw_connector_enrolled_origin' ) );
rw_test( 'a site that is not connected is never flagged', false === RW_Connector_Origin::changed() );

// ---- Portal ----
$or_site = (object) array( 'id' => 62, 'site_url' => 'https://www.shop.example.com/' );
rw_test( 'older connectors without an address are not checked', true === RW_Site_Origin::check_heartbeat( $or_site, array( 'connector_version' => '0.5.17' ) ) );
rw_test( 'a heartbeat from the right address is accepted', true === RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://shop.example.com', 'origin_changed' => false ) ) );
RW_Audit::$events = array();
$or_clone = RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://staging.shop.example.com', 'origin_changed' => true ) );
rw_test( 'a copy that reports its own move is refused with 409', is_wp_error( $or_clone ) && 'rw_site_origin_mismatch' === $or_clone->get_error_code() && 409 === $or_clone->get_error_data()['status'] );
rw_test( 'the mismatch is audited', 'site_origin_mismatch' === RW_Audit::$events[0]['event'] && 'staging.shop.example.com' === RW_Audit::$events[0]['context']['reported'] );
rw_test( 'the admin table shows a warning', false !== strpos( RW_Site_Origin::admin_label( 62 ), 'staging.shop.example.com' ) );
RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://staging.shop.example.com', 'origin_changed' => true ) );
rw_test( 'repeated mismatches are audited once a day, not every heartbeat', 1 === count( RW_Audit::$events ) );
RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://shop.example.com', 'origin_changed' => false ) );
rw_test( 'the warning does not flicker off while a copy may still be checking in', '' !== RW_Site_Origin::admin_label( 62 ) );
$GLOBALS['rw_options'][ RW_Site_Origin::option( 62 ) ]['at'] = time() - 8 * DAY_IN_SECONDS;
rw_test( 'the warning expires after seven days', '' === RW_Site_Origin::admin_label( 62 ) );

delete_option( RW_Site_Origin::option( 62 ) );
$or_record = RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://shop.example.com/blog', 'origin_changed' => false ) );
rw_test( 'when only the portal record differs, the heartbeat is accepted but flagged', true === $or_record && false !== strpos( RW_Site_Origin::admin_label( 62 ), 'shop.example.com/blog' ) );
$GLOBALS['rw_filters']['rw_portal_refuse_origin_mismatch'] = static function () {
	return true;
};
$or_strict = RW_Site_Origin::check_heartbeat( $or_site, array( 'site_url' => 'https://shop.example.com/blog', 'origin_changed' => false ) );
rw_test( 'strict mode refuses record mismatches too', is_wp_error( $or_strict ) );
unset( $GLOBALS['rw_filters']['rw_portal_refuse_origin_mismatch'] );
delete_option( RW_Site_Origin::option( 62 ) );

$or_rest = file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
$or_hb_fn = substr( $or_rest, strpos( $or_rest, 'public static function heartbeat(' ) );
rw_test( 'the heartbeat handler checks the address before updating last seen', strpos( $or_hb_fn, 'RW_Site_Origin::check_heartbeat' ) < strpos( $or_hb_fn, "'last_seen' => current_time" ) );

unset( $GLOBALS['rw_options']['rw_connector_site_id'], $GLOBALS['rw_options']['rw_connector_portal_url'], $GLOBALS['rw_wp_rand'] );
delete_option( 'rw_connector_site_secret' );
if ( null === $or_saved_home ) {
	unset( $GLOBALS['rw_home_url'] );
} else {
	$GLOBALS['rw_home_url'] = $or_saved_home;
}
$GLOBALS['wpdb'] = $or_wpdb;
