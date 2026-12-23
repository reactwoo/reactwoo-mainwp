<?php
/**
 * N1 (QA of #76–#79): the alert ledger and the outbox cannot disagree after
 * a crash. Each alert is stored in the outbox before the ledger records it
 * as sent; a failed store leaves the ledger as it was.
 *
 * Runs against SQLite (RW_SQLite_Wpdb from tests/event-outbox.php) and the
 * fixtures from tests/vulnerabilities.php.
 */

$n1_file = sys_get_temp_dir() . '/rw-n1-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$n1_db   = new RW_SQLite_Wpdb( $n1_file );
$n1_t    = RW_Maint_DB::table( 'event_outbox' );
$n1_db->pdo->exec( "CREATE TABLE {$n1_t} ( id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe_key VARCHAR(64) NOT NULL UNIQUE, event_type VARCHAR(32) NOT NULL, portal_site_id INTEGER NOT NULL, payload TEXT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token VARCHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, last_error VARCHAR(191) NOT NULL DEFAULT '', dead_reason VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );

$n1_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$n1_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$n1_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$GLOBALS['wpdb']  = $n1_db;
$n1_table         = true;
$GLOBALS['rw_filters']['rw_maint_event_outbox_ready'] = static function () use ( &$n1_table ) {
	return $n1_table;
};
$n1_posts = array();
$n1_reply = array( 'received' => true );
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$n1_posts, &$n1_reply ) {
	return static function ( $route, $body ) use ( &$n1_posts, &$n1_reply ) {
		unset( $route );
		$n1_posts[] = $body;
		return $n1_reply;
	};
};
$n1_store_ok = true;
$GLOBALS['rw_filters']['rw_maint_event_queue_allowed'] = static function () use ( &$n1_store_ok ) {
	return $n1_store_ok;
};
$n1_dir = sys_get_temp_dir() . '/rw-n1-' . bin2hex( random_bytes( 4 ) );
mkdir( $n1_dir, 0700, true );
file_put_contents( $n1_dir . '/wfi-scanner-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_cf7_scan ) ) );
file_put_contents( $n1_dir . '/wfi-production-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_prod ) ) );
$GLOBALS['rw_filters']['rw_maint_vuln_dir'] = static function () use ( $n1_dir ) {
	return $n1_dir;
};
unset( $GLOBALS['rw_filters']['rw_maint_vuln_inventory'] );
$n1_version = '5.3.1';
$GLOBALS['rw_filters']['rw_maint_vuln_inventory_report'] = static function () use ( &$n1_version ) {
	return array(
		'installs' => array( 'plugin:contact-form-7' => array( array( 'site' => 4, 'version' => $n1_version ) ) ),
		'sites'    => array(
			4 => array(
				'state'     => 'complete',
				'collected' => array( 'plugin' => true, 'theme' => true, 'core' => true ),
				'unknown'   => array( 'plugin' => array(), 'theme' => array() ),
				'synced_at' => time(),
			),
		),
	);
};
$n1_run = static function () {
	$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 60, 'production_fetched' => time() - 60 );
	return RW_Maint_Vulnerabilities::run();
};
$n1_crash_run = static function () use ( $n1_run ) {
	$GLOBALS['rw_test_hooks']['rw_maint_vuln_alerts_queued'] = array(
		static function () {
			throw new RuntimeException( 'process died before the ledger was saved' );
		},
	);
	try {
		$n1_run();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	unset( $GLOBALS['rw_test_hooks']['rw_maint_vuln_alerts_queued'] );
};
$n1_reset = static function () use ( $n1_db, $n1_t, &$n1_posts, &$n1_reply, &$n1_store_ok, &$n1_version ) {
	$n1_db->pdo->exec( "DELETE FROM {$n1_t}" );
	unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::ALERTS ], $GLOBALS['rw_options'][ RW_Maint_Events::OUTBOX ] );
	$n1_posts    = array();
	$n1_reply    = array( 'received' => true );
	$n1_store_ok = true;
	$n1_version  = '5.3.1';
};
$n1_rows = static function () use ( $n1_db, $n1_t ) {
	return (int) $n1_db->get_var( "SELECT COUNT(*) FROM {$n1_t}" );
};
$n1_k      = '4|cf7-2020-35489|plugin:contact-form-7';
$n1_ledger = static function () use ( $n1_k ) {
	$l = get_option( RW_Maint_Vulnerabilities::ALERTS, array() );
	return is_array( $l ) && isset( $l[ $n1_k ] ) ? $l[ $n1_k ] : null;
};

// A failed store does not record the alert as sent.
$n1_reset();
$n1_store_ok = false;
$n1_r        = $n1_run();
$n1_f        = get_option( RW_Maint_Vulnerabilities::FINDINGS );
rw_test( 'N1 when the outbox cannot store the alert, the ledger does not record it', 1 === (int) $n1_r['queue_failed'] && 0 === (int) $n1_r['alerted'] && null === $n1_ledger() && empty( $n1_f[ $n1_k ]['alerted'] ) && array() === $n1_posts && 0 === $n1_rows() );
$n1_store_ok = true;
$n1_r2       = $n1_run();
rw_test( 'N1 the next scan stores and sends it, once', 1 === (int) $n1_r2['alerted'] && 1 === count( $n1_posts ) && true === $n1_ledger()['open'] && 0 === $n1_rows() );

// Crash after the store, before the ledger is saved.
$n1_reset();
$n1_crash_run();
rw_test( 'N1 a crash before the ledger is saved leaves the alert stored and unsent', 1 === $n1_rows() && null === $n1_ledger() && array() === $n1_posts );
$n1_run();
rw_test( 'N1 the next scan sends it exactly once, under the same key', 1 === count( $n1_posts ) && 0 === $n1_rows() && $n1_posts[0]['dedupe_key'] === $n1_ledger()['dedupe_key'] );
$n1_run();
RW_Maint_Events::flush();
rw_test( 'N1 later scans and flushes do not send it again', 1 === count( $n1_posts ) );

// Ledger saved, delivery failed: the stored event is delivered by the flush.
$n1_reset();
$n1_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
$n1_run();
rw_test( 'N1 with the portal down, the ledger is saved and the event waits in the outbox', true === $n1_ledger()['open'] && 1 === $n1_rows() && 1 === count( $n1_posts ) );
$n1_reply = array( 'received' => true );
$n1_db->pdo->exec( "UPDATE {$n1_t} SET next_attempt_at = '2000-01-01 00:00:00'" );
RW_Maint_Events::flush();
rw_test( 'N1 the flush delivers it; nothing is lost between ledger and outbox', 2 === count( $n1_posts ) && 0 === $n1_rows() && $n1_posts[0]['dedupe_key'] === $n1_posts[1]['dedupe_key'] );

// A recurrence (occurrence 2) that crashes keeps the same new key on retry.
$n1_reset();
$n1_run();
$n1_version = '5.3.2';
$n1_run();
$n1_version = '5.3.1';
$n1_posts   = array();
$n1_crash_run();
$n1_stored = $n1_db->get_var( "SELECT dedupe_key FROM {$n1_t}" );
$n1_run();
rw_test( 'N1 a returning vulnerability that crashes mid-scan is sent once, as occurrence 2', 1 === count( $n1_posts ) && 2 === $n1_posts[0]['details']['occurrence'] && $n1_stored === $n1_posts[0]['dedupe_key'] && 2 === $n1_ledger()['occurrence'] );

// Before the table exists: the option outbox is the store.
$n1_reset();
$n1_table = false;
$n1_crash_run();
$n1_box = get_option( RW_Maint_Events::OUTBOX );
rw_test( 'N1 without the table, a crash leaves the alert in the option outbox', is_array( $n1_box ) && 1 === count( $n1_box ) && null === $n1_ledger() && array() === $n1_posts );
$n1_run();
rw_test( 'N1 without the table, the next scan sends it once and clears it', 1 === count( $n1_posts ) && array() === get_option( RW_Maint_Events::OUTBOX ) && true === $n1_ledger()['open'] );

$src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-vulnerabilities.php' );
rw_test( 'N1 events are queued before the ledger is written', strpos( $src, 'RW_Maint_Events::queue( $event )' ) < strpos( $src, 'update_option( self::ALERTS, $plan[\'ledger\'], false );' ) && strpos( $src, 'update_option( self::ALERTS, $plan[\'ledger\'], false );' ) < strpos( $src, 'RW_Maint_Events::deliver_queued( $queued );' ) );

foreach ( glob( $n1_dir . '/*' ) ?: array() as $n1_x ) {
	unlink( $n1_x );
}
@rmdir( $n1_dir );
$GLOBALS['wpdb']       = $n1_saved_wpdb;
$GLOBALS['rw_filters'] = $n1_saved_filters;
$GLOBALS['rw_options'] = $n1_saved_options;
$n1_db                 = null;
@unlink( $n1_file );
