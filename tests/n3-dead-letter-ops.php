<?php
/**
 * N3 (QA of #76–#79): long portal outages do not dead-letter events;
 * dead and held events are monitored, alerted and shown to admins; dead
 * events come back only through a controlled, filtered, paced replay.
 *
 * Runs against SQLite (RW_SQLite_Wpdb from tests/event-outbox.php).
 */

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $t ) {
		return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' );
	}
}

rw_test(
	'N3 failures are classed outage, auth, rejected or other',
	'outage' === RW_Maint_Events::failure_class( 502, 'rw_maint_portal_unreachable' ) && 'outage' === RW_Maint_Events::failure_class( 503, 'x' ) && 'outage' === RW_Maint_Events::failure_class( 429, 'x' ) && 'outage' === RW_Maint_Events::failure_class( 0, 'rw_maint_portal_unreachable' )
	&& 'auth' === RW_Maint_Events::failure_class( 401, 'rw_hub_signature' ) && 'rejected' === RW_Maint_Events::failure_class( 400, 'rw_event_invalid' ) && 'other' === RW_Maint_Events::failure_class( 409, 'x' ) && 'other' === RW_Maint_Events::failure_class( 0, 'not_acknowledged' ) && 'other' === RW_Maint_Events::failure_class( 0, 'rw_maint_portal_secret' )
);
$n3_db_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
rw_test( 'N3 dead rows record why (DB 1.8)', false !== strpos( $n3_db_src, "const DB_VERSION = '1.8';" ) && false !== strpos( $n3_db_src, "dead_reason VARCHAR(20) NOT NULL DEFAULT ''" ) );

$n3_file = sys_get_temp_dir() . '/rw-n3-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$n3_db   = new RW_SQLite_Wpdb( $n3_file );
$n3_t    = RW_Maint_DB::table( 'event_outbox' );
$n3_db->pdo->exec( "CREATE TABLE {$n3_t} ( id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe_key VARCHAR(64) NOT NULL UNIQUE, event_type VARCHAR(32) NOT NULL, portal_site_id INTEGER NOT NULL, payload TEXT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token VARCHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, last_error VARCHAR(191) NOT NULL DEFAULT '', dead_reason VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$n3_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$n3_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$n3_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$n3_saved_caps    = isset( $GLOBALS['rw_user_caps'] ) ? $GLOBALS['rw_user_caps'] : array();
$GLOBALS['wpdb']  = $n3_db;
$GLOBALS['rw_filters']['rw_maint_event_outbox_ready'] = static function () {
	return true;
};
$GLOBALS['rw_filters']['rw_maint_events_get'] = static function () {
	return static function () {
		return RW_Hub_Events::capabilities();
	};
};
$n3_posts = array();
$n3_reply = array( 'received' => true );
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$n3_posts, &$n3_reply ) {
	return static function ( $route, $body ) use ( &$n3_posts, &$n3_reply ) {
		unset( $route );
		$n3_posts[] = $body;
		return $n3_reply;
	};
};
$n3_ev = static function ( $n, $type = 'monitor_down', $site = 801 ) {
	return array(
		'schema'         => 'maint.event/v1',
		'type'           => $type,
		'portal_site_id' => $site,
		'occurred_at'    => '2026-12-23T08:00:00Z',
		'dedupe_key'     => RW_Maint_Events::dedupe_key( $type, $site, 'n3-' . $n ),
		'details'        => array( 'checked_at' => '2026-12-23T08:00:00Z' ),
	);
};
$n3_q = static function ( $sql ) use ( $n3_db ) {
	return $n3_db->get_var( $sql );
};
$n3_due = static function () use ( $n3_db, $n3_t ) {
	$n3_db->pdo->exec( "UPDATE {$n3_t} SET next_attempt_at = '2000-01-01 00:00:00' WHERE status = 'pending'" );
};
$n3_reset = static function () use ( $n3_db, $n3_t, &$n3_posts, &$n3_reply ) {
	$n3_db->pdo->exec( "DELETE FROM {$n3_t}" );
	delete_option( RW_Maint_Events::MONITOR );
	delete_option( RW_Maint_Events::ALERT_EMAIL );
	update_option( 'admin_email', 'ops@example.com' );
	$n3_posts               = array();
	$n3_reply               = array( 'received' => true );
	$GLOBALS['rw_mail']     = array();
	$GLOBALS['rw_mail_fail'] = false;
	RW_Maint_Audit::$events = array();
};
$n3_dead = static function ( $n, $reason, $type = 'monitor_down', $site = 801, $created = '2026-12-01 00:00:00' ) use ( $n3_db, $n3_t, $n3_ev ) {
	$e = $n3_ev( $n, $type, $site );
	$st = $n3_db->pdo->prepare( "INSERT INTO {$n3_t} (dedupe_key, event_type, portal_site_id, payload, status, attempts, next_attempt_at, last_error, dead_reason, created_at, updated_at) VALUES (?, ?, ?, ?, 'dead', 20, ?, 'x', ?, ?, ?)" );
	$st->execute( array( $e['dedupe_key'], $type, $site, json_encode( $e ), $created, $reason, $created, $created ) );
	return $e['dedupe_key'];
};
$n3_audit = static function ( $what ) {
	$out = array();
	foreach ( RW_Maint_Audit::$events as $e ) {
		if ( $what === $e['event'] ) {
			$out[] = $e['data'];
		}
	}
	return $out;
};

// A long outage does not dead-letter anything.
$n3_reset();
$n3_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
RW_Maint_Events::send( $n3_ev( 'outage' ) );
for ( $n3_i = 0; $n3_i < RW_Maint_Events::MAX_ATTEMPTS + 15; $n3_i++ ) {
	$n3_due();
	RW_Maint_Events::flush();
}
rw_test( 'N3 an outage keeps retrying past MAX_ATTEMPTS: still pending, not dead', 'pending' === $n3_q( "SELECT status FROM {$n3_t}" ) && (int) $n3_q( "SELECT attempts FROM {$n3_t}" ) > RW_Maint_Events::MAX_ATTEMPTS );
$n3_db->pdo->exec( "UPDATE {$n3_t} SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - RW_Maint_Events::OUTAGE_KEEP - 60 ) . "'" );
$n3_due();
RW_Maint_Events::flush();
rw_test( 'N3 only after 30 days does an outage event become dead, marked "expired"', 'dead' === $n3_q( "SELECT status FROM {$n3_t}" ) && 'expired' === $n3_q( "SELECT dead_reason FROM {$n3_t}" ) );

// Other failures still stop, and say why.
$n3_reset();
$n3_reply = new WP_Error( 'rw_hub_signature', 'no', array( 'status' => 401 ) );
RW_Maint_Events::send( $n3_ev( 'auth' ) );
for ( $n3_i = 1; $n3_i < RW_Maint_Events::MAX_ATTEMPTS; $n3_i++ ) {
	$n3_due();
	RW_Maint_Events::flush();
}
$n3_reply = new WP_Error( 'rw_event_invalid', 'no', array( 'status' => 400 ) );
RW_Maint_Events::send( $n3_ev( 'bad' ) );
rw_test( 'N3 auth failures stop after MAX_ATTEMPTS ("auth"); a malformed event is "rejected" at once', 'auth' === $n3_q( "SELECT dead_reason FROM {$n3_t} WHERE dedupe_key = '" . $n3_ev( 'auth' )['dedupe_key'] . "'" ) && 'rejected' === $n3_q( "SELECT dead_reason FROM {$n3_t} WHERE dedupe_key = '" . $n3_ev( 'bad' )['dedupe_key'] . "'" ) );
$n3_st = RW_Maint_Events::stats();
rw_test( 'N3 status counts dead events by reason', array( 'auth' => 1, 'rejected' => 1 ) == $n3_st['dead_reasons'] );

// 5bn: a site the portal no longer has (404 rw_site_missing) is dead at once, not retried for days.
rw_test( '5bn a 404 rw_site_missing is classed site_missing; other 404s are not', 'site_missing' === RW_Maint_Events::failure_class( 404, 'rw_site_missing' ) && 'other' === RW_Maint_Events::failure_class( 404, 'rest_no_route' ) && 'other' === RW_Maint_Events::failure_class( 0, 'rw_site_missing' ) );
$n3_reset();
$n3_reply = new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
RW_Maint_Events::send( $n3_ev( 'gone', 'vuln_found', 11 ) );
$n3_gone = $n3_ev( 'gone', 'vuln_found', 11 )['dedupe_key'];
$n3_mon  = get_option( RW_Maint_Events::MONITOR, array() );
rw_test( '5bn an event for a missing site is dead after one attempt, marked "site_missing", and is not retried', 'dead' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_gone}'" ) && 'site_missing' === $n3_q( "SELECT dead_reason FROM {$n3_t} WHERE dedupe_key = '{$n3_gone}'" ) && 1 === (int) $n3_q( "SELECT attempts FROM {$n3_t} WHERE dedupe_key = '{$n3_gone}'" ) && 1 === count( $n3_audit( 'event_dead_letter' ) ) );
$n3_posts_before = count( $n3_posts );
$n3_due();
RW_Maint_Events::flush();
rw_test( '5bn a site_missing dead event is not sent again by the next flush', $n3_posts_before === count( $n3_posts ) );
rw_test( '5bn a missing site does not count as a delivery failure for outage monitoring', empty( $n3_mon['consecutive_failures'] ) );
rw_test( '5bn status lists site_missing dead events by reason', array( 'site_missing' => 1 ) == RW_Maint_Events::stats()['dead_reasons'] );
$n3_reset();
$n3_reply = new WP_Error( 'rest_no_route', 'No route.', array( 'status' => 404 ) );
RW_Maint_Events::send( $n3_ev( 'noroute' ) );
rw_test( '5bn a 404 without rw_site_missing (for example a missing route during a deploy) still retries', 'pending' === $n3_q( "SELECT status FROM {$n3_t}" ) && 1 === (int) $n3_q( "SELECT attempts FROM {$n3_t}" ) );

// Monitoring: an outage.
$n3_reset();
$n3_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
RW_Maint_Events::send( $n3_ev( 'm1' ) );
$n3_h = RW_Maint_Events::evaluate();
rw_test( 'N3 a fresh failure is not yet an outage, and pages nobody', 'ok' === $n3_h['state'] && array() === $GLOBALS['rw_mail'] );
$n3_m                 = get_option( RW_Maint_Events::MONITOR );
$n3_m['outage_since'] = time() - RW_Maint_Events::OUTAGE_AFTER - 5;
update_option( RW_Maint_Events::MONITOR, $n3_m );
$n3_h = RW_Maint_Events::evaluate();
rw_test( 'N3 30 minutes without an acknowledgement is an outage: audited and emailed once', 'outage' === $n3_h['state'] && 1 === count( $n3_audit( 'event_delivery_state' ) ) && 1 === count( $GLOBALS['rw_mail'] ) && 'ops@example.com' === $GLOBALS['rw_mail'][0]['to'] && false !== strpos( $GLOBALS['rw_mail'][0]['subject'], 'outage' ) && false !== strpos( $GLOBALS['rw_mail'][0]['message'], 'wp rw-maint events replay --dry-run' ) );
RW_Maint_Events::evaluate();
rw_test( 'N3 the same outage is not emailed again within a day', 1 === count( $GLOBALS['rw_mail'] ) );
$n3_m               = get_option( RW_Maint_Events::MONITOR );
$n3_m['alerted_at'] = time() - RW_Maint_Events::REMIND_EVERY - 5;
update_option( RW_Maint_Events::MONITOR, $n3_m );
RW_Maint_Events::evaluate();
rw_test( 'N3 a daily reminder is sent while it lasts', 2 === count( $GLOBALS['rw_mail'] ) );
$n3_reply = array( 'received' => true );
$n3_due();
RW_Maint_Events::flush();
$n3_h = RW_Maint_Events::evaluate( false );
rw_test( 'N3 the first acknowledgement ends the outage, and recovery is emailed', 'ok' === $n3_h['state'] && 3 === count( $GLOBALS['rw_mail'] ) && false !== strpos( $GLOBALS['rw_mail'][2]['subject'], 'delivered again' ) && $n3_h['last_ack_at'] > 0 );

// Monitoring: dead and held events need a person.
$n3_reset();
$n3_dead( 'd1', 'expired' );
$n3_h = RW_Maint_Events::evaluate();
rw_test( 'N3 a dead event puts delivery in "attention" and emails once', 'attention' === $n3_h['state'] && 1 === count( $GLOBALS['rw_mail'] ) && false !== strpos( $GLOBALS['rw_mail'][0]['message'], '1 dead' ) );

// 5bp: a dead event for a site the portal no longer has needs no one.
$n3_reset();
$n3_dead( 'gone1', 'site_missing', 'vuln_found', 11 );
$n3_h = RW_Maint_Events::evaluate();
rw_test( '5bp a site_missing dead event alone leaves delivery "ok", sends no email, and is still counted', 'ok' === $n3_h['state'] && 0 === count( $GLOBALS['rw_mail'] ) && 1 === $n3_h['dead'] && array( 'site_missing' => 1 ) == $n3_h['dead_reasons'] );
$n3_dead( 'd2', 'expired' );
$n3_h = RW_Maint_Events::evaluate();
rw_test( '5bp with another dead event as well, delivery is "attention" and the email counts only the one that needs a person', 'attention' === $n3_h['state'] && 1 === count( $GLOBALS['rw_mail'] ) && false !== strpos( $GLOBALS['rw_mail'][0]['message'], '1 dead' ) && 2 === $n3_h['dead'] );

// A slow queue is visible but not paged.
$n3_reset();
$n3_reply = new WP_Error( 'rw_conflict', 'busy', array( 'status' => 409 ) );
RW_Maint_Events::send( $n3_ev( 'slow' ) );
$n3_db->pdo->exec( "UPDATE {$n3_t} SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - RW_Maint_Events::DEGRADED_AT - 60 ) . "'" );
$n3_h = RW_Maint_Events::evaluate();
rw_test( 'N3 an event waiting over 2 hours is "degraded", shown but not emailed', 'degraded' === $n3_h['state'] && array() === $GLOBALS['rw_mail'] );

// Alerts can be switched off.
$n3_reset();
update_option( RW_Maint_Events::ALERT_EMAIL, '' );
$n3_dead( 'd2', 'auth' );
RW_Maint_Events::evaluate();
rw_test( 'N3 an empty rw_maint_event_alert_email sends no email (the audit row stays)', array() === $GLOBALS['rw_mail'] && 1 === count( $n3_audit( 'event_delivery_state' ) ) );

// Admin notice.
$n3_reset();
$n3_dead( 'd3', 'expired' );
RW_Maint_Events::evaluate();
$GLOBALS['rw_user_caps'] = array();
ob_start();
RW_Maint_Events::render_notice();
$n3_none = ob_get_clean();
$GLOBALS['rw_user_caps'] = array( 'manage_options' );
ob_start();
RW_Maint_Events::render_notice();
$n3_html = ob_get_clean();
rw_test( 'N3 admins see a notice while delivery needs attention; others do not', '' === $n3_none && false !== strpos( $n3_html, 'ReactWoo maintenance events: attention' ) && false !== strpos( $n3_html, '1 dead and 0 held' ) && false !== strpos( $n3_html, 'replay --dry-run' ) );

// Controlled replay.
$n3_reset();
$n3_k1 = $n3_dead( 'r1', 'expired', 'monitor_down', 801, '2026-11-01 00:00:00' );
$n3_k2 = $n3_dead( 'r2', 'expired', 'backup_failed', 801, '2026-12-10 00:00:00' );
$n3_k3 = $n3_dead( 'r3', 'expired', 'monitor_down', 802, '2026-12-11 00:00:00' );
$n3_k4 = $n3_dead( 'r4', 'rejected', 'monitor_down', 801, '2026-12-12 00:00:00' );
$n3_dry = RW_Maint_Events::replay( array( 'reason' => 'expired', 'dry-run' => true ) );
rw_test( 'N3 a dry run lists what would be replayed and changes nothing', true === $n3_dry['dry_run'] && 3 === $n3_dry['matched'] && 3 === $n3_dry['replayed'] && 4 === (int) $n3_q( "SELECT COUNT(*) FROM {$n3_t} WHERE status = 'dead'" ) );
$n3_f = RW_Maint_Events::replay( array( 'reason' => 'expired', 'site' => 801, 'since' => '2026-12-01' ) );
rw_test( 'N3 replay filters by reason, site and date', 1 === $n3_f['matched'] && 'pending' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k2}'" ) && 'dead' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k1}'" ) && 'dead' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k4}'" ) );
$n3_db->pdo->exec( "DELETE FROM {$n3_t} WHERE dedupe_key = '{$n3_k2}'" );
$n3_p = RW_Maint_Events::replay( array( 'reason' => 'expired', 'limit' => 2, 'spread' => 600 ) );
$n3_next = $n3_db->get_results( "SELECT next_attempt_at FROM {$n3_t} WHERE status = 'pending' ORDER BY id ASC" );
rw_test( 'N3 replay is limited and spread out in time, oldest first', 2 === $n3_p['replayed'] && 2 === count( $n3_next ) && 600 === strtotime( $n3_next[1]->next_attempt_at . ' UTC' ) - strtotime( $n3_next[0]->next_attempt_at . ' UTC' ) && 2 === count( $n3_audit( 'event_replayed' ) ) && 2 === $n3_audit( 'event_replayed' )[1]['events'] );
$n3_posts = array();
RW_Maint_Events::flush();
rw_test( 'N3 a flush sends only the replayed events that are due', 1 === count( $n3_posts ) && $n3_k1 === $n3_posts[0]['dedupe_key'] && 'pending' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k3}'" ) );
rw_test( 'N3 retry-dead for one key replays just that event', 1 === RW_Maint_Events::retry_dead( $n3_k4 ) && 'pending' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k4}'" ) );
$n3_db->pdo->exec( "UPDATE {$n3_t} SET status = 'dead', dead_reason = 'expired', created_at = '2026-01-01 00:00:00' WHERE dedupe_key = '{$n3_k4}'" );
RW_Maint_Events::replay( array( 'key' => $n3_k4 ) );
$n3_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
$n3_db->pdo->exec( "UPDATE {$n3_t} SET next_attempt_at = '2000-01-01 00:00:00' WHERE dedupe_key = '{$n3_k4}'" );
RW_Maint_Events::flush();
rw_test( 'N3 a replayed event gets a fresh 30 days, so one more failure does not expire it again', 'pending' === $n3_q( "SELECT status FROM {$n3_t} WHERE dedupe_key = '{$n3_k4}'" ) );

$GLOBALS['wpdb']         = $n3_saved_wpdb;
$GLOBALS['rw_filters']   = $n3_saved_filters;
$GLOBALS['rw_options']   = $n3_saved_options;
$GLOBALS['rw_user_caps'] = $n3_saved_caps;
$GLOBALS['rw_mail']      = array();
RW_Maint_Audit::$events  = array();
$n3_db                   = null;
@unlink( $n3_file );
