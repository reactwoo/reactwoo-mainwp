<?php
/**
 * N2 (QA of #76–#79): portal/bridge event compatibility. The hub asks the
 * portal which event types it files; events the portal would refuse are
 * held (never sent, never dead-lettered) and released once it files them.
 *
 * Runs against SQLite (RW_SQLite_Wpdb from tests/event-outbox.php).
 */

// Portal side.
$n2_caps = RW_Hub_Events::capabilities();
rw_contract_sample( 'event-capabilities.v1', 'portal', $n2_caps );
rw_test( 'N2 the portal lists the event types and detail fields it files', 'maint.event-capabilities/v1' === $n2_caps['schema'] && in_array( 'vuln_needs_review', $n2_caps['types'], true ) && in_array( 'monitor_still_down', $n2_caps['types'], true ) && array( 'occurrence', 'previous_dedupe_key' ) === $n2_caps['details'] );
$n2_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
rw_test( 'N2 the capabilities route is a hub-signed GET', 1 === preg_match( "#'/hub/events/capabilities',\s+array\(\s+'methods'\s+=> 'GET',\s+'callback'\s+=> array\( 'RW_Hub_Events', 'receive_capabilities' \),\s+'permission_callback' => array\( 'RW_Security', 'verify_hub_request' \),#", $n2_rest ) );
$n2_base = array(
	'schema'         => 'maint.event/v1',
	'type'           => 'brand_new_type',
	'portal_site_id' => 801,
	'occurred_at'    => '2026-12-23T08:00:00Z',
	'dedupe_key'     => 'hub:brand_new_type:801:0123456789abcdef',
	'details'        => array(),
);
$n2_unsup = RW_Hub_Events::file( $n2_base );
$n2_bad   = RW_Hub_Events::file( array_merge( $n2_base, array( 'dedupe_key' => 'nope' ) ) );
rw_test( 'N2 a well-formed event of an unknown type is refused as unsupported, not invalid', is_wp_error( $n2_unsup ) && 'rw_event_type_unsupported' === $n2_unsup->get_error_code() && 400 === $n2_unsup->get_error_data()['status'] && in_array( 'vuln_found', $n2_unsup->get_error_data()['supported_types'], true ) && is_wp_error( $n2_bad ) && 'rw_event_invalid' === $n2_bad->get_error_code() );

// Hub side.
$n2_file = sys_get_temp_dir() . '/rw-n2-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$n2_db   = new RW_SQLite_Wpdb( $n2_file );
$n2_t    = RW_Maint_DB::table( 'event_outbox' );
$n2_db->pdo->exec( "CREATE TABLE {$n2_t} ( id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe_key VARCHAR(64) NOT NULL UNIQUE, event_type VARCHAR(32) NOT NULL, portal_site_id INTEGER NOT NULL, payload TEXT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token VARCHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, last_error VARCHAR(191) NOT NULL DEFAULT '', dead_reason VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$n2_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$n2_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$n2_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$GLOBALS['wpdb']  = $n2_db;
$GLOBALS['rw_filters']['rw_maint_event_outbox_ready'] = static function () {
	return true;
};
$n2_posts = array();
$n2_reply = array( 'received' => true );
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$n2_posts, &$n2_reply ) {
	return static function ( $route, $body ) use ( &$n2_posts, &$n2_reply ) {
		unset( $route );
		$n2_posts[] = $body;
		return is_callable( $n2_reply ) ? call_user_func( $n2_reply, $body ) : $n2_reply;
	};
};
$n2_gets   = 0;
$n2_portal = 'old'; // old: no capabilities route; new: answers; down: unreachable.
$GLOBALS['rw_filters']['rw_maint_events_get'] = static function () use ( &$n2_gets, &$n2_portal ) {
	return static function ( $route ) use ( &$n2_gets, &$n2_portal ) {
		unset( $route );
		++$n2_gets;
		if ( 'new' === $n2_portal ) {
			return RW_Hub_Events::capabilities();
		}
		if ( 'old' === $n2_portal ) {
			return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
		}
		return new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
	};
};
$n2_f      = array(
	'site'     => 4,
	'vuln_id'  => 'nr-1',
	'type'     => 'plugin',
	'slug'     => 'example',
	'version'  => '1.0',
	'title'    => 'Example <= 1.0 - No score',
	'score'    => null,
	'fixed_in' => '1.1',
	'cve'      => '',
);
$n2_review = RW_Maint_Events::build_vuln_needs_review( $n2_f );
$n2_found  = RW_Maint_Events::build_vuln_found( array_merge( $n2_f, array( 'vuln_id' => 'hi-1', 'score' => 8.1, 'rating' => 'High' ) ) );
$n2_status = static function ( $key ) use ( $n2_db, $n2_t ) {
	$v = $n2_db->get_var( $n2_db->prepare( "SELECT status FROM {$n2_t} WHERE dedupe_key = %s", $key ) );
	return null === $v ? 'gone' : $v;
};
$n2_reset = static function () use ( $n2_db, $n2_t, &$n2_posts, &$n2_reply, &$n2_gets, &$n2_portal ) {
	$n2_db->pdo->exec( "DELETE FROM {$n2_t}" );
	delete_option( RW_Maint_Events::CAPS );
	$n2_posts  = array();
	$n2_reply  = array( 'received' => true );
	$n2_gets   = 0;
	$n2_portal = 'old';
	RW_Maint_Audit::$events = array();
};
$n2_age_caps = static function () {
	$c = get_option( RW_Maint_Events::CAPS );
	$c['checked_at'] = time() - RW_Maint_Events::CAPS_TTL - 1;
	$c['asked_at']   = time() - RW_Maint_Events::HELD_RECHECK - 1;
	update_option( RW_Maint_Events::CAPS, $c );
};
$n2_audit = static function ( $what ) {
	foreach ( RW_Maint_Audit::$events as $e ) {
		if ( $what === $e['event'] ) {
			return true;
		}
	}
	return false;
};

// An old portal (no capabilities route).
$n2_reset();
$n2_sent = RW_Maint_Events::send( $n2_review );
$n2_caps = get_option( RW_Maint_Events::CAPS );
rw_test( 'N2 an old portal is assumed to file only the P3-07 types', false === $n2_caps['known'] && RW_Maint_Events::LEGACY_TYPES === $n2_caps['types'] && 1 === $n2_gets );
rw_test( 'N2 an event the old portal would refuse is held: not sent, not dead', false === $n2_sent && array() === $n2_posts && 'held' === $n2_status( $n2_review['dedupe_key'] ) && $n2_audit( 'event_held' ) );
rw_test( 'N2 events the old portal files are still sent', true === RW_Maint_Events::send( $n2_found ) && 1 === count( $n2_posts ) && 'vuln_found' === $n2_posts[0]['type'] );
RW_Maint_Events::flush();
$n2_st = RW_Maint_Events::stats();
rw_test( 'N2 held events stay held while the portal is old, and are reported', 'held' === $n2_status( $n2_review['dedupe_key'] ) && 1 === count( $n2_posts ) && 1 === $n2_st['held'] && array( 'vuln_needs_review' => 1 ) === $n2_st['held_types'] && 0 === $n2_st['dead'] );

// The portal is upgraded.
$n2_portal = 'new';
$n2_gets   = 0;
RW_Maint_Events::flush();
rw_test( 'N2 within 15 minutes of the last check the portal is not asked again', 0 === $n2_gets && 'held' === $n2_status( $n2_review['dedupe_key'] ) );
$n2_age_caps();
$n2_n = RW_Maint_Events::flush();
rw_test( 'N2 once the portal files the type, held events are released and sent once', 1 === $n2_gets && 1 === $n2_n && 'gone' === $n2_status( $n2_review['dedupe_key'] ) && 2 === count( $n2_posts ) && 'vuln_needs_review' === $n2_posts[1]['type'] && $n2_audit( 'event_released' ) );
RW_Maint_Events::flush();
rw_test( 'N2 nothing is sent twice afterwards', 2 === count( $n2_posts ) );

// The portal refuses a type the hub thought it accepted (e.g. a downgrade).
$n2_reset();
$n2_portal = 'new';
$n2_reply  = static function ( $body ) {
	return 'vuln_needs_review' === $body['type'] ? new WP_Error( 'rw_event_type_unsupported', 'no', array( 'status' => 400 ) ) : array( 'received' => true );
};
RW_Maint_Events::send( $n2_review );
rw_test( 'N2 a 400 "unsupported type" holds the event and forgets the cached answer', 'held' === $n2_status( $n2_review['dedupe_key'] ) && false === get_option( RW_Maint_Events::CAPS ) );

// An old portal's generic 400 for a new type: held. For an old type: dead.
$n2_reset();
$n2_portal = 'new';
$n2_reply  = new WP_Error( 'rw_event_invalid', 'no', array( 'status' => 400 ) );
RW_Maint_Events::send( $n2_review );
RW_Maint_Events::send( $n2_found );
rw_test( 'N2 an old portal\'s 400 for a new type holds it; for an old type it is dead (malformed)', 'held' === $n2_status( $n2_review['dedupe_key'] ) && 'dead' === $n2_status( $n2_found['dedupe_key'] ) );

// An unreachable portal is not asked once per event.
$n2_reset();
$n2_portal = 'down';
RW_Maint_Events::send( $n2_found );
RW_Maint_Events::send( RW_Maint_Events::build_vuln_found( array_merge( $n2_f, array( 'vuln_id' => 'hi-2', 'score' => 8.1 ) ) ) );
RW_Maint_Events::send( RW_Maint_Events::build_vuln_found( array_merge( $n2_f, array( 'vuln_id' => 'hi-3', 'score' => 8.1 ) ) ) );
rw_test( 'N2 with the portal unreachable, it is asked once, not for every event', 1 === $n2_gets && 3 === count( $n2_posts ) );

// A held event seen again by the scan is not duplicated.
$n2_reset();
RW_Maint_Events::send( $n2_review );
RW_Maint_Events::send( $n2_review );
rw_test( 'N2 sending a held event again keeps one held row', 1 === (int) $n2_db->get_var( "SELECT COUNT(*) FROM {$n2_t}" ) && 'held' === $n2_status( $n2_review['dedupe_key'] ) );

$GLOBALS['wpdb']       = $n2_saved_wpdb;
$GLOBALS['rw_filters'] = $n2_saved_filters;
$GLOBALS['rw_options'] = $n2_saved_options;
RW_Maint_Audit::$events = array();
$n2_db                 = null;
@unlink( $n2_file );
