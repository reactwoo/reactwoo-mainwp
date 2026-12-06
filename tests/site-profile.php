<?php
/**
 * Site profile and capability registry (contract C1).
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-profile.php';

$sp_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;
$sp_home = isset( $GLOBALS['rw_home_url'] ) ? $GLOBALS['rw_home_url'] : null;
$GLOBALS['rw_home_url'] = 'https://shop.example.com';
$GLOBALS['rw_options']['rw_connector_site_id'] = 71;
delete_option( 'rw_connector_enrolled_origin' );
RW_Connector_Secret_Box::store( 'rw_connector_site_secret', str_repeat( '6f', 32 ) );

// ---- Connector ----
$sp = RW_Connector_Profile::build();
rw_contract_sample( 'site-profile.v1', 'default', $sp );
$sp_required = array( 'schema', 'site_id', 'protocol', 'connector_version', 'origin', 'environment', 'wp_version', 'php_version', 'multisite', 'builder', 'woocommerce', 'maintenance', 'capabilities', 'generated_at' );
rw_test( 'the profile has every contract field', array() === array_diff( $sp_required, array_keys( $sp ) ) && 'connect.site_profile/v1' === $sp['schema'] && 71 === $sp['site_id'] );
$sp_json = wp_json_encode( $sp );
rw_test( 'the profile contains no secret, admin login or plugin list', false === strpos( $sp_json, str_repeat( '6f', 32 ) ) && false === strpos( $sp_json, 'admin' ) && false === strpos( $sp_json, 'active_plugins' ) );
$sp_caps = array_column( $sp['capabilities'], 'state', 'id' );
rw_test( 'reads are enabled', 'enabled' === $sp_caps['diagnostics.read'] && 'enabled' === $sp_caps['key.rotate'] );
rw_test( 'a scan is unsupported without Wordfence', 'unsupported' === $sp_caps['security.scan'] );
rw_test( 'snapshots follow ZipArchive', ( class_exists( 'ZipArchive' ) ? 'enabled' : 'unsupported' ) === $sp_caps['snapshot.create'] );

$GLOBALS['rw_options']['rw_connector_remote_disabled'] = '1';
$sp_off = array_column( RW_Connector_Profile::build()['capabilities'], 'state', 'id' );
rw_test( 'the owner switch turns write capabilities off but keeps reads', 'disabled_by_owner' === $sp_off['key.rotate'] && 'enabled' === $sp_off['diagnostics.read'] );
unset( $GLOBALS['rw_options']['rw_connector_remote_disabled'] );

RW_Connector_Origin::enrolled();
$GLOBALS['rw_home_url'] = 'https://copy.example.com';
$sp_clone = RW_Connector_Profile::build();
rw_contract_sample( 'site-profile.v1', 'address-changed', $sp_clone );
$sp_cc    = array_column( $sp_clone['capabilities'], 'state', 'id' );
rw_test( 'a clone reports environment clone and write capabilities off', 'clone' === $sp_clone['environment'] && 'disabled_origin_changed' === $sp_cc['key.rotate'] && 'enabled' === $sp_cc['diagnostics.read'] );
$sp_ts      = (string) time();
$sp_payload = 'GET|/reactwoo-connector/v2/profile|' . $sp_ts . '|sp-1|' . hash( 'sha256', '' );
$sp_req     = new WP_REST_Request( '', array( 'x-rw-signature' => hash_hmac( 'sha256', $sp_payload, str_repeat( '6f', 32 ) ), 'x-rw-timestamp' => $sp_ts, 'x-rw-nonce' => 'sp-1', 'x-rw-site-id' => '71' ), 'GET', '/reactwoo-connector/v2/profile' );
rw_test( 'the profile can still be read on a clone (read-only route)', true === RW_Connector_Signing::verify_request( $sp_req ) );
$GLOBALS['rw_home_url'] = 'https://shop.example.com';
$GLOBALS['rw_registered_routes'] = array();
RW_Connector::register_routes();
rw_test( 'the profile route is registered as a signed GET', isset( $GLOBALS['rw_registered_routes']['reactwoo-connector/v2/profile'] ) && 'GET' === $GLOBALS['rw_registered_routes']['reactwoo-connector/v2/profile']['methods'] && array( 'RW_Connector_Signing', 'verify_request' ) === $GLOBALS['rw_registered_routes']['reactwoo-connector/v2/profile']['permission_callback'] );

// ---- Portal ----
$sp_clean = RW_Site_Profile::sanitize( $sp );
rw_test( 'a real connector profile passes the portal check unchanged in shape', is_array( $sp_clean ) && array_keys( $sp_clean['builder'] ) === array_keys( $sp['builder'] ) && count( $sp_clean['capabilities'] ) === count( $sp['capabilities'] ) );
rw_test( 'an answer without the schema is rejected', null === RW_Site_Profile::sanitize( array( 'wp_version' => '6.9' ) ) );
$sp_evil = $sp;
$sp_evil['secret']          = 'leak';
$sp_evil['wp_version']      = '<script>x</script>6.9';
$sp_evil['environment']     = 'pwned';
$sp_evil['capabilities'][]  = array( 'id' => 'Bad Id!', 'state' => 'enabled' );
$sp_evil['capabilities'][]  = array( 'id' => 'content.post.update_text', 'version' => 1, 'state' => 'root' );
$sp_evil_clean = RW_Site_Profile::sanitize( $sp_evil );
rw_test(
	'unknown fields are dropped and values are cleaned',
	! isset( $sp_evil_clean['secret'] ) && false === strpos( $sp_evil_clean['wp_version'], '<' ) && 'production' === $sp_evil_clean['environment']
		&& ! in_array( 'Bad Id!', array_column( $sp_evil_clean['capabilities'], 'id' ), true )
		&& 'unsupported' === array_column( $sp_evil_clean['capabilities'], 'state', 'id' )['content.post.update_text']
);

delete_option( RW_Site_Profile::option( 72 ) );
$GLOBALS['rw_scheduled'] = array();
rw_test( 'a stale profile queues one background refresh', true === RW_Site_Profile::maybe_schedule( 72, 1000000 ) && false === RW_Site_Profile::maybe_schedule( 72, 1000060 ) );
update_option( RW_Site_Profile::option( 72 ), array( 'profile' => $sp_clean, 'fetched_at' => 1000000 ), false );
rw_test( 'a fresh profile is not fetched again', false === RW_Site_Profile::maybe_schedule( 72, 1000000 + 3600 ) );
rw_test( 'after 12 hours it is refreshed', true === RW_Site_Profile::maybe_schedule( 72, 1000000 + 43201 ) );
update_option( RW_Site_Profile::option( 72 ), array( 'profile' => $sp_clean, 'fetched_at' => time() ), false );
rw_test( 'the admin line summarises the site', false !== strpos( RW_Site_Profile::summary( 72 ), 'PHP ' . PHP_VERSION ) && false !== strpos( RW_Site_Profile::summary( 72 ), 'actions available' ) );
rw_test( 'capability state can be looked up', 'enabled' === RW_Site_Profile::capability_state( 72, 'diagnostics.read' ) && '' === RW_Site_Profile::capability_state( 72, 'nope.missing' ) );
update_option( RW_Site_Profile::option( 72 ), array( 'unsupported' => true, 'fetched_at' => time() ), false );
rw_test( 'an old connector is shown as unable to report', 0 === strpos( RW_Site_Profile::summary( 72 ), 'Profile: connector too old' ) );
delete_option( RW_Site_Profile::option( 72 ) );

$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
rw_test( 'profile reads are allowed while remote actions are paused', in_array( '/reactwoo-connector/v2/profile', RW_WordPress_Client::PAUSE_READ_ROUTES, true ) );
unset( $GLOBALS['rw_options']['rw_portal_remote_actions_paused'] );

$sp_rest = file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
$sp_hb   = substr( $sp_rest, strpos( $sp_rest, 'public static function heartbeat(' ), 4000 );
rw_test( 'heartbeats only queue the fetch, never call the site inline', false !== strpos( $sp_hb, 'RW_Site_Profile::maybe_schedule' ) && false === strpos( $sp_hb, 'RW_Site_Profile::refresh' ) );
$sp_src = file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-profile.php' );
rw_test( 'the connector profile adds no front-end hooks', false === strpos( $sp_src, 'wp_enqueue' ) && false === strpos( $sp_src, "add_action( 'wp" ) && false === strpos( $sp_src, 'template_redirect' ) );

unset( $GLOBALS['rw_options']['rw_connector_site_id'], $GLOBALS['rw_wp_rand'] );
delete_option( 'rw_connector_site_secret' );
delete_option( 'rw_connector_enrolled_origin' );
if ( null === $sp_home ) {
	unset( $GLOBALS['rw_home_url'] );
} else {
	$GLOBALS['rw_home_url'] = $sp_home;
}
$GLOBALS['wpdb'] = $sp_wpdb;

// The connector output matches the published JSON Schema (required keys, enums, no extras).
$sp_schema = json_decode( file_get_contents( __DIR__ . '/../docs/contracts/site-profile.v1.schema.json' ), true );
$sp_doc    = RW_Connector_Profile::build();
$sp_ok     = array() === array_diff( $sp_schema['required'], array_keys( $sp_doc ) ) && array() === array_diff( array_keys( $sp_doc ), array_keys( $sp_schema['properties'] ) );
foreach ( array( 'builder', 'woocommerce', 'maintenance' ) as $sp_obj ) {
	$sp_ok = $sp_ok && array_keys( $sp_doc[ $sp_obj ] ) == $sp_schema['properties'][ $sp_obj ]['required'];
}
$sp_ok = $sp_ok && in_array( $sp_doc['environment'], $sp_schema['properties']['environment']['enum'], true );
foreach ( $sp_doc['capabilities'] as $sp_cap ) {
	$sp_ok = $sp_ok && 1 === preg_match( '/' . $sp_schema['properties']['capabilities']['items']['properties']['id']['pattern'] . '/', $sp_cap['id'] )
		&& in_array( $sp_cap['state'], $sp_schema['properties']['capabilities']['items']['properties']['state']['enum'], true );
}
rw_test( 'the connector profile matches the published JSON Schema', $sp_ok );
$sp_states_ok = $sp_schema['properties']['capabilities']['items']['properties']['state']['enum'] === RW_Site_Profile::STATES;
rw_test( 'the portal accepts exactly the states the schema allows', $sp_states_ok );
