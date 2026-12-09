<?php
/**
 * P2-10: maintenance events (hub) into Flow incidents (portal).
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-events.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php';

$he_base = array(
	'schema'           => 'maint.read-model/v1',
	'portal_site_id'   => 801,
	'freshness'        => 'fresh',
	'source_synced_at' => '2026-12-09T10:00:00Z',
	'fetched_at'       => '2026-12-09T10:15:00Z',
	'uptime'           => array( 'monitored' => true, 'status' => 'up', 'checked_at' => '2026-12-09T10:10:00Z' ),
	'backups'          => array( 'last_at' => '2026-12-08T02:00:00Z', 'last_status' => 'success', 'overdue' => false ),
);
$he_with = static function ( array $over ) use ( $he_base ) {
	return array_replace_recursive( $he_base, $over );
};

rw_test( 'P2-10 the first read of a site only sets the baseline', array() === RW_Maint_Events::detect( null, $he_with( array( 'uptime' => array( 'status' => 'down' ) ) ) ) );
rw_test( 'P2-10 no change, no events', array() === RW_Maint_Events::detect( $he_base, $he_base ) );
$he_down = RW_Maint_Events::detect( $he_base, $he_with( array( 'uptime' => array( 'status' => 'down', 'checked_at' => '2026-12-09T10:14:00Z' ) ) ) );
rw_contract_sample( 'event.v1', 'monitor-down', $he_down[0] );
rw_test( 'P2-10 up to down is a monitor_down event', 1 === count( $he_down ) && 'monitor_down' === $he_down[0]['type'] && 801 === $he_down[0]['portal_site_id'] && 1 === preg_match( '/^hub:monitor_down:801:[0-9a-f]{16}$/', $he_down[0]['dedupe_key'] ) );
rw_test( 'P2-10 staying down is not a new event', array() === RW_Maint_Events::detect( $he_with( array( 'uptime' => array( 'status' => 'down' ) ) ), $he_with( array( 'uptime' => array( 'status' => 'down' ) ) ) ) );
$he_bf = RW_Maint_Events::detect( $he_base, $he_with( array( 'backups' => array( 'last_at' => '2026-12-09T02:00:00Z', 'last_status' => 'Failed' ) ) ) );
rw_test( 'P2-10 a new failed backup is a backup_failed event', 1 === count( $he_bf ) && 'backup_failed' === $he_bf[0]['type'] && '2026-12-09T02:00:00Z' === $he_bf[0]['details']['backup_at'] );
rw_test( 'P2-10 the same failed backup again is not a new event', array() === RW_Maint_Events::detect( $he_with( array( 'backups' => array( 'last_at' => 'x', 'last_status' => 'failed' ) ) ), $he_with( array( 'backups' => array( 'last_at' => 'x', 'last_status' => 'failed' ) ) ) ) );
$he_od = RW_Maint_Events::detect( $he_base, $he_with( array( 'backups' => array( 'overdue' => true ) ) ) );
rw_test( 'P2-10 a backup becoming overdue is an event', 1 === count( $he_od ) && 'backup_overdue' === $he_od[0]['type'] );
$he_lc = RW_Maint_Events::detect( $he_base, $he_with( array( 'freshness' => 'unknown' ) ) );
rw_test( 'P2-10 losing contact with the site is an event', 1 === count( $he_lc ) && 'hub_lost_contact' === $he_lc[0]['type'] );
$he_again = RW_Maint_Events::detect( $he_base, $he_with( array( 'uptime' => array( 'status' => 'down', 'checked_at' => '2026-12-09T10:14:00Z' ) ) ) );
rw_test( 'P2-10 the same occurrence always gets the same dedupe key', $he_down[0]['dedupe_key'] === $he_again[0]['dedupe_key'] );

// Delivery and outbox.
$he_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$he_posts   = array();
$he_reply   = new WP_Error( 'rw_maint_portal_unreachable', 'down' );
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$he_posts, &$he_reply ) {
	return static function ( $route, $body ) use ( &$he_posts, &$he_reply ) {
		$he_posts[] = array( $route, $body );
		return $he_reply;
	};
};
delete_option( RW_Maint_Events::OUTBOX );
RW_Maint_Audit::$events = array();
RW_Maint_Events::on_change( (object) array( 'portal_site_id' => 801 ), $he_base, $he_with( array( 'uptime' => array( 'status' => 'down' ) ) ) );
rw_test( 'P2-10 an event is posted to the portal hub route', 1 === count( $he_posts ) && '/reactwoo/v1/hub/events' === $he_posts[0][0] );
$he_box = get_option( RW_Maint_Events::OUTBOX );
rw_test( 'P2-10 an undelivered event waits in the outbox and is audited', is_array( $he_box ) && 1 === count( $he_box ) && 'event_queued' === RW_Maint_Audit::$events[0]['event'] );
$he_reply = array( 'received' => true, 'filed' => true );
rw_test( 'P2-10 the outbox is retried and emptied once delivered', 1 === RW_Maint_Events::flush() && array() === get_option( RW_Maint_Events::OUTBOX ) && 'event_sent' === RW_Maint_Audit::$events[1]['event'] );
$GLOBALS['rw_filters'] = $he_filters;
delete_option( RW_Maint_Events::OUTBOX );

// Portal side.
$he_sites = RW_Sites::$sites;
RW_Sites::$sites = array(
	(object) array( 'id' => 801, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 802, 'user_id' => 62, 'subscription_id' => 9102, 'status' => 'disconnected', 'site_url' => 'https://example.org' ),
);
$he_flow = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$he_flow ) {
	return static function ( $args ) use ( &$he_flow ) {
		$he_flow[] = $args;
		return array( 'item_id' => 9000, 'created' => 1 === count( $he_flow ) );
	};
};
RW_Audit::$events = array();
$he_r = RW_Hub_Events::file( $he_down[0] );
$he_a = isset( $he_flow[0] ) ? $he_flow[0] : array();
rw_test( 'P2-10 a hub event becomes a critical Flow incident for that site', is_array( $he_r ) && true === $he_r['filed'] && 'RW-9000' === $he_r['reference'] && 'system_event' === $he_a['source'] && 'critical' === $he_a['priority'] && 'Website down: example.com' === $he_a['title'] && 801 === $he_a['managed_site_id'] && 61 === $he_a['customer_user_id'] && $he_down[0]['dedupe_key'] === $he_a['dedupe_key'] );
rw_test( 'P2-10 the filing is audited', isset( RW_Audit::$events[0] ) && 'hub_event_filed' === RW_Audit::$events[0]['event'] && 9000 === RW_Audit::$events[0]['context']['flow_item_id'] );
$he_r2 = RW_Hub_Events::file( $he_down[0] );
rw_test( 'P2-10 a resent event returns the same incident', true === $he_r2['duplicate'] && 'RW-9000' === $he_r2['reference'] );
rw_test( 'P2-10 an event for a disconnected site is accepted but not filed', array( 'received' => true, 'filed' => false ) === RW_Hub_Events::file( array_merge( $he_down[0], array( 'portal_site_id' => 802, 'dedupe_key' => 'hub:monitor_down:802:0123456789abcdef' ) ) ) && 2 === count( $he_flow ) );
rw_test( 'P2-10 malformed events are refused', is_wp_error( RW_Hub_Events::file( array_merge( $he_down[0], array( 'type' => 'drop_tables' ) ) ) ) && is_wp_error( RW_Hub_Events::file( array_merge( $he_down[0], array( 'dedupe_key' => 'x' ) ) ) ) && is_wp_error( RW_Hub_Events::file( array_merge( $he_down[0], array( 'portal_site_id' => 999 ) ) ) ) );
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () { return 'No_Such_Class::create_item'; };
$he_u = RW_Hub_Events::file( $he_down[0] );
rw_test( 'P2-10 without Flow the portal answers 503 so the hub keeps the event', is_wp_error( $he_u ) && 503 === $he_u->get_error_data()['status'] );
RW_Sites::$sites       = $he_sites;
$GLOBALS['rw_filters'] = $he_filters;
RW_Audit::$events      = array();
RW_Maint_Audit::$events = array();

$he_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
rw_test( 'P2-10 the events route is hub-signed', 1 === preg_match( "#'/hub/events',\s+array\(\s+'methods'\s+=> WP_REST_Server::CREATABLE,\s+'callback'\s+=> array\( 'RW_Hub_Events', 'receive' \),\s+'permission_callback' => array\( 'RW_Security', 'verify_hub_request' \),#", $he_rest ) );
$he_client = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-portal-client.php' );
rw_test( 'P2-10 hub POSTs are signed over the body', false !== strpos( $he_client, "\$payload   = \$method . '|' . \$route . '|' . \$timestamp . '|' . \$nonce . '|' . hash( 'sha256', \$json );" ) );
