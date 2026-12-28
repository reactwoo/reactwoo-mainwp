<?php
/**
 * Support-minute reservations for approved quotes (RW_Support_Reservations):
 * free minutes per website, idempotent reserve, no double-spend under the
 * lock, settlement through the existing spending path (capped, tagged,
 * crash-safe), release and expiry. SQLite.
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-support-sites.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-support-ledger.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-support-reservations.php';

$sr_file = sys_get_temp_dir() . '/rw-sr-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$sr_db   = new RW_SQLite_Wpdb( $sr_file );
$sr_db->pdo->exec( "CREATE TABLE rw_support_ledger ( id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL DEFAULT 0, managed_site_id INTEGER, order_id INTEGER, order_item_id INTEGER, minutes_delta INTEGER NOT NULL, credit_type VARCHAR(20) NOT NULL, reference VARCHAR(190) NOT NULL DEFAULT '', service_host VARCHAR(190) NOT NULL DEFAULT '', expires_at DATETIME, created_at DATETIME NOT NULL, created_by INTEGER NOT NULL DEFAULT 0, reservation_id INTEGER )" );
$sr_db->pdo->exec( "CREATE TABLE rw_support_reservations ( id INTEGER PRIMARY KEY AUTOINCREMENT, quote_uid VARCHAR(64) NOT NULL UNIQUE, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL DEFAULT 0, managed_site_id INTEGER NOT NULL, service_host VARCHAR(190) NOT NULL, minutes INTEGER NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'reserved', settled_minutes INTEGER, unallocated_minutes INTEGER, release_reason VARCHAR(40) NOT NULL DEFAULT '', expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, created_by INTEGER NOT NULL DEFAULT 0, closed_at DATETIME, closed_by INTEGER NOT NULL DEFAULT 0 )" );

$sr_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$sr_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$GLOBALS['wpdb']            = $sr_db;
$GLOBALS['rw_tables_exist'] = array( 'rw_support_ledger', 'rw_support_reservations' );
$sr_locked = false;
$sr_lock_ok = true;
$GLOBALS['rw_filters']['rw_support_reservation_lock'] = static function ( $default, $user, $op ) use ( &$sr_locked, &$sr_lock_ok ) {
	unset( $default, $user );
	if ( 'lock' === $op ) {
		if ( ! $sr_lock_ok || $sr_locked ) {
			return false;
		}
		$sr_locked = true;
		return true;
	}
	$sr_locked = false;
	return true;
};

$sr_now    = '2027-01-15 10:00:00';
$sr_period = RW_Support_Balance::period_containing( '2026-11-03 00:00:00', $sr_now );
$sr_plan   = 'plan.example.com';
$sr_scope  = array( 'user_id' => 61, 'subscription_id' => 9101, 'managed_site_id' => 13, 'host' => 'https://plan.example.com/', 'plan_host' => $sr_plan );
$sr_other  = array( 'user_id' => 61, 'subscription_id' => 9101, 'managed_site_id' => 14, 'host' => 'other.example.com', 'plan_host' => $sr_plan );
$sr_exp    = '2027-01-29 10:00:00';
$sr_ins    = static function ( array $r ) use ( $sr_db ) {
	$r  = array_merge( array( 'user_id' => 61, 'subscription_id' => 9101, 'reference' => '', 'service_host' => '', 'expires_at' => null, 'created_at' => '2026-12-01 00:00:00', 'order_item_id' => null ), $r );
	$st = $sr_db->pdo->prepare( 'INSERT INTO rw_support_ledger (user_id, subscription_id, order_item_id, minutes_delta, credit_type, reference, service_host, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' );
	$st->execute( array( $r['user_id'], $r['subscription_id'], $r['order_item_id'], $r['minutes_delta'], $r['credit_type'], $r['reference'], $r['service_host'], $r['expires_at'], $r['created_at'] ) );
};
$sr_reset = static function () use ( $sr_db, $sr_ins, $sr_period ) {
	$sr_db->pdo->exec( 'DELETE FROM rw_support_ledger' );
	$sr_db->pdo->exec( 'DELETE FROM rw_support_reservations' );
	RW_Audit::$events = array();
	// 60 included minutes this period (plan site), a 30-minute pack for the plan site, a 45-minute pack for another site.
	$sr_ins( array( 'minutes_delta' => 60, 'credit_type' => 'plan_allowance', 'reference' => 'period:' . $sr_period['start_date'], 'expires_at' => $sr_period['end'] ) );
	$sr_ins( array( 'minutes_delta' => 30, 'credit_type' => 'purchased', 'order_item_id' => 501, 'service_host' => 'plan.example.com', 'expires_at' => '2027-06-01 00:00:00' ) );
	$sr_ins( array( 'minutes_delta' => 45, 'credit_type' => 'purchased', 'order_item_id' => 502, 'service_host' => 'other.example.com', 'expires_at' => '2027-06-01 00:00:00' ) );
};
$sr_q = static function ( $sql ) use ( $sr_db ) {
	return $sr_db->get_var( $sql );
};

// Free minutes per website.
$sr_reset();
$sr_rows = RW_Support_Ledger::rows_for_user( 61 );
$sr_f1   = RW_Support_Reservations::free_minutes( $sr_rows, 'plan.example.com', $sr_plan, 9101, $sr_now, 0 );
$sr_f2   = RW_Support_Reservations::free_minutes( $sr_rows, 'other.example.com', $sr_plan, 9101, $sr_now, 0 );
rw_test( 'SR included minutes count only for the plan\'s own website; packs only for their website', 60 === $sr_f1['included'] && 30 === $sr_f1['purchased'] && 90 === $sr_f1['free'] && 0 === $sr_f2['included'] && 45 === $sr_f2['purchased'] && 45 === $sr_f2['free'] );

// Reserve.
$sr_r = RW_Support_Reservations::reserve( $sr_scope, 'q-aaaaaaaa-v1', 70, $sr_exp, 61, $sr_now );
rw_test( 'SR reserving within the free minutes holds them and says what is left', true === $sr_r['ok'] && 'reserved' === $sr_r['state'] && 20 === $sr_r['free'] && 70 === RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_now ) && 0 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );
$sr_again = RW_Support_Reservations::reserve( $sr_scope, 'q-aaaaaaaa-v1', 70, $sr_exp, 61, $sr_now );
rw_test( 'SR approving the same quote again does not hold the minutes twice', true === $sr_again['ok'] && 'already_reserved' === $sr_again['state'] && $sr_again['reservation_id'] === $sr_r['reservation_id'] && 1 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_reservations' ) );
rw_test( 'SR the same quote id with different minutes or website is a conflict', 'conflict' === RW_Support_Reservations::reserve( $sr_scope, 'q-aaaaaaaa-v1', 71, $sr_exp, 61, $sr_now )['state'] && 'conflict' === RW_Support_Reservations::reserve( $sr_other, 'q-aaaaaaaa-v1', 70, $sr_exp, 61, $sr_now )['state'] );
$sr_short = RW_Support_Reservations::reserve( $sr_scope, 'q-bbbbbbbb-v1', 30, $sr_exp, 61, $sr_now );
rw_test( 'SR a second quote cannot take minutes already held: it reports the shortfall', false === $sr_short['ok'] && 'insufficient' === $sr_short['state'] && 20 === $sr_short['free'] && 10 === $sr_short['shortfall'] );
rw_test( 'SR holds on one website do not reduce another website\'s minutes', true === RW_Support_Reservations::reserve( $sr_other, 'q-cccccccc-v1', 45, $sr_exp, 61, $sr_now )['ok'] );
$sr_lock_ok = false;
rw_test( 'SR when the customer lock is held elsewhere nothing is reserved', 'busy' === RW_Support_Reservations::reserve( $sr_scope, 'q-dddddddd-v1', 5, $sr_exp, 61, $sr_now )['state'] && null === RW_Support_Reservations::get( 'q-dddddddd-v1' ) );
$sr_lock_ok = true;
rw_test( 'SR the lock is always released, including on early returns', false === $sr_locked );
rw_test(
	'SR bad input is refused: quote id, minutes, expiry in the past, missing website',
	'invalid' === RW_Support_Reservations::reserve( $sr_scope, 'Q 1', 5, $sr_exp, 61, $sr_now )['state']
		&& 'invalid' === RW_Support_Reservations::reserve( $sr_scope, 'q-eeeeeeee-v1', 0, $sr_exp, 61, $sr_now )['state']
		&& 'invalid' === RW_Support_Reservations::reserve( $sr_scope, 'q-eeeeeeee-v1', '5', $sr_exp, 61, $sr_now )['state']
		&& 'invalid' === RW_Support_Reservations::reserve( $sr_scope, 'q-eeeeeeee-v1', 5, '2027-01-01 00:00:00', 61, $sr_now )['state']
		&& 'invalid' === RW_Support_Reservations::reserve( array_merge( $sr_scope, array( 'host' => '' ) ), 'q-eeeeeeee-v1', 5, $sr_exp, 61, $sr_now )['state']
);
rw_test( 'SR a lapsed hold stops counting at its expiry', 0 === RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_exp ) );

// Settle.
$sr_s = RW_Support_Reservations::settle( 'q-aaaaaaaa-v1', 50, $sr_period, $sr_plan, 7, $sr_now );
$sr_u = $sr_db->get_results( 'SELECT * FROM rw_support_ledger WHERE credit_type = \'usage\' ORDER BY id', ARRAY_A );
rw_test( 'SR settling spends the minutes used through the normal path (included first), tagged with the reservation', true === $sr_s['ok'] && 'settled' === $sr_s['state'] && 50 === $sr_s['settled'] && 1 === count( $sr_u ) && -50 === (int) $sr_u[0]['minutes_delta'] && 0 === strpos( $sr_u[0]['reference'], 'included:' ) && (int) $sr_r['reservation_id'] === (int) $sr_u[0]['reservation_id'] && 13 === (int) $sr_u[0]['managed_site_id'] );
rw_test( 'SR the unused 20 minutes go back: the website has 40 free again', 40 === RW_Support_Reservations::free_minutes( RW_Support_Ledger::rows_for_user( 61 ), 'plan.example.com', $sr_plan, 9101, $sr_now, RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_now ) )['free'] );
rw_test( 'SR settling twice spends once', 'already_settled' === RW_Support_Reservations::settle( 'q-aaaaaaaa-v1', 50, $sr_period, $sr_plan, 7, $sr_now )['state'] && 1 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );
rw_test( 'SR a settled hold cannot be released', 'closed_settled' === RW_Support_Reservations::release( 'q-aaaaaaaa-v1', 'cancelled', 7, $sr_now )['state'] );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-ffffffff-v1', 40, $sr_exp, 61, $sr_now );
rw_test( 'SR using more than was approved is refused unless re-approved', 'exceeds_approval' === RW_Support_Reservations::settle( 'q-ffffffff-v1', 41, $sr_period, $sr_plan, 7, $sr_now )['state'] && 0 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );
$sr_s = RW_Support_Reservations::settle( 'q-ffffffff-v1', 75, $sr_period, $sr_plan, 7, $sr_now, 75 );
rw_test( 'SR with a re-approved ceiling it spends included minutes then the website\'s pack', 'settled' === $sr_s['state'] && 75 === $sr_s['settled'] && -60 === (int) $sr_q( 'SELECT SUM(minutes_delta) FROM rw_support_ledger WHERE reference LIKE \'included:%\'' ) && -15 === (int) $sr_q( 'SELECT SUM(minutes_delta) FROM rw_support_ledger WHERE reference = \'purchased:501\'' ) );

// Crash after usage rows were written, before the reservation was closed.
$sr_reset();
$sr_c = RW_Support_Reservations::reserve( $sr_scope, 'q-gggggggg-v1', 30, $sr_exp, 61, $sr_now );
RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -25, 'credit_type' => 'usage', 'reference' => 'included:' . $sr_period['start_date'], 'expires_at' => $sr_period['end'], 'reservation_id' => $sr_c['reservation_id'], 'service_host' => 'plan.example.com' ), 7 );
rw_test( 'SR an interrupted settlement cannot be released or expired away', 'settlement_pending' === RW_Support_Reservations::release( 'q-gggggggg-v1', 'cancelled', 7, $sr_now )['state'] && 0 === RW_Support_Reservations::expire( '2027-02-01 00:00:00' ) );
$sr_s = RW_Support_Reservations::settle( 'q-gggggggg-v1', 25, $sr_period, $sr_plan, 7, '2027-02-01 00:00:00' );
rw_test( 'SR retrying an interrupted settlement finishes it without spending again (even after expiry)', 'settled' === $sr_s['state'] && 25 === $sr_s['settled'] && 1 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );

// Release and expiry.
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-hhhhhhhh-v1', 80, $sr_exp, 61, $sr_now );
$sr_rel = RW_Support_Reservations::release( 'q-hhhhhhhh-v1', 'declined', 61, $sr_now );
rw_test( 'SR releasing frees the minutes, is audited and is idempotent', true === $sr_rel['ok'] && 0 === RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_now ) && in_array( 'support_minutes_released', array_column( RW_Audit::$events, 'event' ), true ) && 'already_released' === RW_Support_Reservations::release( 'q-hhhhhhhh-v1', 'declined', 61, $sr_now )['state'] );
rw_test( 'SR only known release reasons are accepted', 'invalid' === RW_Support_Reservations::release( 'q-hhhhhhhh-v1', 'whatever', 61, $sr_now )['state'] );

RW_Support_Reservations::reserve( $sr_scope, 'q-iiiiiiii-v1', 10, '2027-01-16 10:00:00', 61, $sr_now );
rw_test( 'SR an expired hold is marked expired and cannot be settled', 1 === RW_Support_Reservations::expire( '2027-01-17 00:00:00' ) && 'closed_expired' === RW_Support_Reservations::settle( 'q-iiiiiiii-v1', 5, $sr_period, $sr_plan, 7, '2027-01-17 00:00:00' )['state'] );
RW_Support_Reservations::reserve( $sr_scope, 'q-jjjjjjjj-v1', 10, '2027-01-16 10:00:00', 61, $sr_now );
rw_test( 'SR a lapsed but unmarked hold is refused at settlement too', 'expired' === RW_Support_Reservations::settle( 'q-jjjjjjjj-v1', 5, $sr_period, $sr_plan, 7, '2027-01-17 00:00:00' )['state'] && 0 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );

// QA R1: release() and settle() cannot interleave.
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-kkkkkkkk-v1', 30, $sr_exp, 61, $sr_now );
$sr_locked = true; // A settlement for this customer holds the lock.
$sr_r1 = RW_Support_Reservations::release( 'q-kkkkkkkk-v1', 'cancelled', 61, $sr_now );
$sr_locked = false;
rw_test( 'SR R1 a release while a settlement holds the customer lock is refused as busy and changes nothing', 'busy' === $sr_r1['state'] && false === $sr_r1['ok'] && 'reserved' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-kkkkkkkk-v1'" ) );
$sr_r1b = RW_Support_Reservations::release( 'q-kkkkkkkk-v1', 'cancelled', 61, $sr_now );
rw_test( 'SR R1 release takes and frees the lock (released, lock free afterwards)', 'released' === $sr_r1b['state'] && false === $sr_locked );

// The reservation changes while usage is being written (simulated with a trigger on the ledger insert).
$sr_reset();
$sr_k = RW_Support_Reservations::reserve( $sr_scope, 'q-llllllll-v1', 30, $sr_exp, 61, $sr_now );
$sr_db->pdo->exec( "CREATE TRIGGER sr_r1 AFTER INSERT ON rw_support_ledger WHEN NEW.reservation_id IS NOT NULL BEGIN UPDATE rw_support_reservations SET status = 'released' WHERE id = NEW.reservation_id; END" );
RW_Audit::$events = array();
$sr_s = RW_Support_Reservations::settle( 'q-llllllll-v1', 20, $sr_period, $sr_plan, 7, $sr_now );
$sr_db->pdo->exec( 'DROP TRIGGER sr_r1' );
rw_test( 'SR R1 settle() checks close(): a reservation changed under it is reported as a conflict and audited, never as settled', false === $sr_s['ok'] && 'conflict' === $sr_s['state'] && 20 === $sr_s['settled'] && in_array( 'support_minutes_settle_conflict', array_column( RW_Audit::$events, 'event' ), true ) && ! in_array( 'support_minutes_settled', array_column( RW_Audit::$events, 'event' ), true ) && false === $sr_locked );
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-mmmmmmmm-v1', 30, $sr_exp, 61, $sr_now );
$sr_db->pdo->exec( "CREATE TRIGGER sr_r1e AFTER INSERT ON rw_support_ledger WHEN NEW.reservation_id IS NOT NULL BEGIN UPDATE rw_support_reservations SET status = 'expired' WHERE id = NEW.reservation_id; END" );
$sr_s = RW_Support_Reservations::settle( 'q-mmmmmmmm-v1', 20, $sr_period, $sr_plan, 7, $sr_now );
$sr_db->pdo->exec( 'DROP TRIGGER sr_r1e' );
rw_test( 'SR R1 an expiry marker set just as usage was written gives way: the usage is settled', 'settled' === $sr_s['state'] && 'settled' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-mmmmmmmm-v1'" ) );
rw_test( 'SR R4 the DB comment names 1.12 for reservations', false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' ), 'until the work is done (1.12).' ) );

// Wiring.
$sr_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-support-reservations.php' );
$sr_dbs = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' );
rw_test( 'SR reservations live in their own table (unique quote id) and only add a nullable column to the ledger', false !== strpos( $sr_dbs, 'UNIQUE KEY quote_uid (quote_uid)' ) && false !== strpos( $sr_dbs, 'reservation_id BIGINT(20) UNSIGNED DEFAULT NULL,' ) && false !== strpos( $sr_src, "GET_LOCK(%s, %d)" ) && false === strpos( $sr_src, 'add_action' ) );

$GLOBALS['wpdb']       = $sr_saved_wpdb;
$GLOBALS['rw_filters'] = $sr_saved_filters;
unset( $GLOBALS['rw_tables_exist'] );
RW_Audit::$events = array();
$sr_db            = null;
@unlink( $sr_file );
