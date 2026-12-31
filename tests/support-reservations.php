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
$sr_db->pdo->exec( "CREATE TABLE rw_support_ledger ( id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL DEFAULT 0, managed_site_id INTEGER, order_id INTEGER, order_item_id INTEGER, minutes_delta INTEGER NOT NULL, credit_type VARCHAR(20) NOT NULL, reference VARCHAR(190) NOT NULL DEFAULT '', service_host VARCHAR(190) NOT NULL DEFAULT '', expires_at DATETIME, created_at DATETIME NOT NULL, created_by INTEGER NOT NULL DEFAULT 0, reservation_id INTEGER, slice_key VARCHAR(80) UNIQUE )" );
$sr_db->pdo->exec( "CREATE TABLE rw_support_reservations ( id INTEGER PRIMARY KEY AUTOINCREMENT, quote_uid VARCHAR(64) NOT NULL UNIQUE, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL DEFAULT 0, managed_site_id INTEGER NOT NULL, service_host VARCHAR(190) NOT NULL, minutes INTEGER NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'reserved', settled_minutes INTEGER, unallocated_minutes INTEGER, release_reason VARCHAR(40) NOT NULL DEFAULT '', expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, created_by INTEGER NOT NULL DEFAULT 0, closed_at DATETIME, closed_by INTEGER NOT NULL DEFAULT 0, settle_plan TEXT )" );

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

// Usage rows with no settlement plan (written outside settle()): held, never closed short (R2).
$sr_reset();
$sr_c = RW_Support_Reservations::reserve( $sr_scope, 'q-gggggggg-v1', 30, $sr_exp, 61, $sr_now );
RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -25, 'credit_type' => 'usage', 'reference' => 'included:' . $sr_period['start_date'], 'expires_at' => $sr_period['end'], 'reservation_id' => $sr_c['reservation_id'], 'service_host' => 'plan.example.com' ), 7 );
rw_test( 'SR an interrupted settlement cannot be released or expired away', 'settlement_pending' === RW_Support_Reservations::release( 'q-gggggggg-v1', 'cancelled', 7, $sr_now )['state'] && 0 === RW_Support_Reservations::expire( '2027-02-01 00:00:00' ) );
$sr_s = RW_Support_Reservations::settle( 'q-gggggggg-v1', 25, $sr_period, $sr_plan, 7, '2027-02-01 00:00:00' );
rw_test( 'SR R2 usage rows without a settlement plan are held for reconciliation, not closed', 'reconcile' === $sr_s['state'] && 'rows_without_plan' === $sr_s['reason'] && 'reserved' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-gggggggg-v1'" ) && 1 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) && in_array( 'support_minutes_settle_reconcile', array_column( RW_Audit::$events, 'event' ), true ) );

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

// ---- R2: deterministic settlement recovery ------------------------------------------
$sr_fail_slice = static function ( $n ) use ( $sr_db ) {
	$sr_db->pdo->exec( "CREATE TRIGGER sr_fail AFTER INSERT ON rw_support_ledger WHEN NEW.slice_key LIKE 'resv:%:" . (int) $n . "' BEGIN SELECT RAISE(ABORT, 'injected'); END" );
};
$sr_heal = static function () use ( $sr_db ) {
	$sr_db->pdo->exec( 'DROP TRIGGER IF EXISTS sr_fail' );
};
$sr_usage = static function ( $uid ) use ( $sr_db ) {
	return $sr_db->get_results( "SELECT l.slice_key, l.minutes_delta, l.reference FROM rw_support_ledger l JOIN rw_support_reservations r ON r.id = l.reservation_id WHERE r.quote_uid = '" . $uid . "' ORDER BY l.slice_key", ARRAY_A );
};
// Three planned rows on the plan site: 60 included, 30 from pack 501, 10 from pack 503.
$sr_three = static function () use ( $sr_reset, $sr_ins, $sr_scope, $sr_exp, $sr_now ) {
	$sr_reset();
	$sr_ins( array( 'minutes_delta' => 20, 'credit_type' => 'purchased', 'order_item_id' => 503, 'service_host' => 'plan.example.com', 'expires_at' => '2027-09-01 00:00:00' ) );
	return RW_Support_Reservations::reserve( $sr_scope, 'q-r2r2r2r2-v1', 100, $sr_exp, 61, $sr_now );
};
foreach ( array( 1 => 'first', 2 => 'middle', 3 => 'last' ) as $sr_n => $sr_where ) {
	$sr_three();
	$sr_fail_slice( $sr_n );
	$sr_f = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
	$sr_heal();
	$sr_after_fail = $sr_usage( 'q-r2r2r2r2-v1' );
	$sr_rel        = RW_Support_Reservations::release( 'q-r2r2r2r2-v1', 'cancelled', 7, $sr_now );
	$sr_g          = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
	$sr_done       = $sr_usage( 'q-r2r2r2r2-v1' );
	rw_test(
		"SR R2 a failed {$sr_where} insert is reported (never as spent), the hold stays, and a retry writes only the missing planned rows",
		false === $sr_f['ok'] && 'ledger_write_failed' === $sr_f['state'] && $sr_n - 1 === count( $sr_after_fail ) && 'settlement_pending' === $sr_rel['state']
			&& 'settled' === $sr_g['state'] && 100 === $sr_g['settled'] && 3 === count( $sr_done ) && -100 === array_sum( array_map( 'intval', array_column( $sr_done, 'minutes_delta' ) ) )
			&& array( 'included:' . $sr_period['start_date'], 'purchased:501', 'purchased:503' ) === array_column( $sr_done, 'reference' )
	);
}

$sr_three();
$sr_fail_slice( 2 );
RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
// Something else changes the ledger before the retry: a recalculation would now allocate differently.
$sr_ins( array( 'minutes_delta' => -30, 'credit_type' => 'adjustment', 'reference' => 'included:' . $sr_period['start_date'], 'expires_at' => $sr_period['end'] ) );
$sr_g    = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
$sr_done = $sr_usage( 'q-r2r2r2r2-v1' );
rw_test( 'SR R2 a retry resumes the stored plan; it never allocates again from a later ledger', 'settled' === $sr_g['state'] && array( -60, -30, -10 ) === array_map( 'intval', array_column( $sr_done, 'minutes_delta' ) ) );

$sr_three();
$sr_fail_slice( 2 );
RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
$sr_m1 = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 90, $sr_period, $sr_plan, 7, $sr_now );
$sr_m2 = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, array_merge( $sr_period, array( 'start_date' => '2027-02-03' ) ), $sr_plan, 7, $sr_now );
$sr_m3 = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, 'other.example.com', 7, $sr_now );
rw_test(
	'SR R2 a retry with other minutes, another service period (rollover) or another plan website is held for reconciliation and writes nothing',
	'reconcile' === $sr_m1['state'] && 'plan_mismatch' === $sr_m1['reason'] && 'reconcile' === $sr_m2['state'] && 'reconcile' === $sr_m3['state'] && 1 === count( $sr_usage( 'q-r2r2r2r2-v1' ) )
);
$sr_m4 = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, '2027-07-01 00:00:00' );
rw_test( 'SR R2 a planned row whose pool has expired before the retry is held, not written', 'reconcile' === $sr_m4['state'] && 'pool_expired' === $sr_m4['reason'] && 1 === count( $sr_usage( 'q-r2r2r2r2-v1' ) ) );
RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -5, 'credit_type' => 'usage', 'reference' => 'x', 'reservation_id' => (int) $sr_q( "SELECT id FROM rw_support_reservations WHERE quote_uid = 'q-r2r2r2r2-v1'" ), 'slice_key' => 'stray:1' ), 7 );
$sr_m5 = RW_Support_Reservations::settle( 'q-r2r2r2r2-v1', 100, $sr_period, $sr_plan, 7, $sr_now );
rw_test( 'SR R2 ledger rows that do not match the plan hold the settlement for reconciliation', 'reconcile' === $sr_m5['state'] && 'ledger_mismatch' === $sr_m5['reason'] && 'reserved' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-r2r2r2r2-v1'" ) );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-plan0000-v1', 30, $sr_exp, 61, $sr_now );
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = '{broken' WHERE quote_uid = 'q-plan0000-v1'" );
rw_test( 'SR R2 an unreadable plan is held, never re-planned', 'reconcile' === RW_Support_Reservations::settle( 'q-plan0000-v1', 20, $sr_period, $sr_plan, 7, $sr_now )['state'] && 0 === (int) $sr_q( 'SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = \'usage\'' ) );

$sr_reset();
RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -1, 'credit_type' => 'usage', 'reference' => 'ok' ), 7 );
$sr_fail_slice( 9 );
$sr_db->pdo->exec( "DROP TRIGGER sr_fail; CREATE TRIGGER sr_fail AFTER INSERT ON rw_support_ledger WHEN NEW.reference = 'boom' BEGIN SELECT RAISE(ABORT, 'injected'); END" );
$sr_bad = RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -1, 'credit_type' => 'usage', 'reference' => 'boom' ), 7 );
$sr_heal();
rw_test( 'SR R2 a failed ledger insert returns 0, not the id of an earlier row', 0 === $sr_bad && 1 === (int) $sr_q( "SELECT COUNT(*) FROM rw_support_ledger WHERE reference IN ('ok','boom')" ) );

$sr_reset();
$sr_db->pdo->exec( "CREATE TRIGGER sr_dup BEFORE INSERT ON rw_support_ledger WHEN NEW.slice_key = 'dup:1' AND EXISTS ( SELECT 1 FROM rw_support_ledger WHERE slice_key = 'dup:1' ) BEGIN SELECT RAISE(ABORT, 'dup'); END" );
$sr_d1 = RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -1, 'credit_type' => 'usage', 'slice_key' => 'dup:1' ), 7 );
$sr_d2 = RW_Support_Ledger::append( 61, 9101, array( 'minutes_delta' => -1, 'credit_type' => 'usage', 'slice_key' => 'dup:1' ), 7 );
$sr_db->pdo->exec( 'DROP TRIGGER sr_dup' );
rw_test( 'SR R2 a slice key is written once (unique)', $sr_d1 > 0 && 0 === $sr_d2 && 1 === (int) $sr_q( "SELECT COUNT(*) FROM rw_support_ledger WHERE slice_key = 'dup:1'" ) );

// ---- R3: protected reservations ----------------------------------------------------
$sr_reset();
$sr_rows0 = RW_Support_Ledger::rows_for_user( 61 );
$sr_plain = RW_Support_Balance::usage_for_site( $sr_rows0, 75, $sr_period, $sr_now, 'plan.example.com', $sr_plan );
$sr_sp    = RW_Support_Ledger::consume_for_site( 61, 9101, 75, 'plan.example.com', $sr_plan, $sr_period, $sr_now );
rw_test( 'SR R3 with no active reservation, ordinary usage spends exactly as before', $sr_plain['slices'] === $sr_sp['slices'] && $sr_plain['unallocated'] === $sr_sp['unallocated'] && '' === $sr_sp['refused'] && -75 === (int) $sr_q( "SELECT SUM(minutes_delta) FROM rw_support_ledger WHERE credit_type = 'usage'" ) );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-r3r3r3r3-v1', 70, $sr_exp, 61, $sr_now );
$sr_sp = RW_Support_Ledger::consume_for_site( 61, 9101, 40, 'https://plan.example.com/', $sr_plan, $sr_period, $sr_now );
rw_test( 'SR R3 ordinary usage cannot take minutes an approved quote holds (only the 20 free are spent)', 20 === 0 - array_sum( array_map( 'intval', array_column( $sr_sp['slices'], 'minutes_delta' ) ) ) && 20 === $sr_sp['unallocated'] && 'reserved_for_quote' === $sr_sp['refused'] );
$sr_s = RW_Support_Reservations::settle( 'q-r3r3r3r3-v1', 70, $sr_period, $sr_plan, 7, $sr_now );
rw_test( 'SR R3 the protected quote still settles in full', 'settled' === $sr_s['state'] && 70 === $sr_s['settled'] && 0 === $sr_s['unallocated'] );
$sr_sp = RW_Support_Ledger::consume_for_site( 61, 9101, 45, 'other.example.com', $sr_plan, $sr_period, $sr_now );
rw_test( 'SR R3 a reservation on one website does not limit another website', 0 === $sr_sp['unallocated'] && '' === $sr_sp['refused'] );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-aaaa3333-v1', 50, $sr_exp, 61, $sr_now );
RW_Support_Reservations::reserve( $sr_scope, 'q-bbbb3333-v1', 40, $sr_exp, 61, $sr_now );
$sr_a = RW_Support_Reservations::settle( 'q-aaaa3333-v1', 80, $sr_period, $sr_plan, 7, $sr_now, 80 );
$sr_b = RW_Support_Reservations::settle( 'q-bbbb3333-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
rw_test( 'SR R3 a re-approved larger settlement never takes another quote\'s held minutes; the rest is unallocated', 'settled_short' === $sr_a['state'] && 50 === $sr_a['settled'] && 30 === $sr_a['unallocated'] && 'settled' === $sr_b['state'] && 40 === $sr_b['settled'] );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-cccc3333-v1', 70, $sr_exp, 61, $sr_now );
$sr_c3 = RW_Support_Reservations::settle( 'q-cccc3333-v1', 100, $sr_period, $sr_plan, 7, $sr_now, 100 );
rw_test( 'SR R3 genuinely unavailable minutes are reported unallocated, not charged', 'settled_short' === $sr_c3['state'] && 90 === $sr_c3['settled'] && 10 === $sr_c3['unallocated'] && -90 === (int) $sr_q( "SELECT SUM(minutes_delta) FROM rw_support_ledger WHERE credit_type = 'usage'" ) && 'already_settled' === RW_Support_Reservations::settle( 'q-cccc3333-v1', 100, $sr_period, $sr_plan, 7, $sr_now, 100 )['state'] );

$sr_reset();
$sr_ins( array( 'user_id' => 62, 'subscription_id' => 9102, 'minutes_delta' => 20, 'credit_type' => 'purchased', 'order_item_id' => 601, 'service_host' => 'plan.example.com', 'expires_at' => '2027-06-01 00:00:00' ) );
RW_Support_Reservations::reserve( $sr_scope, 'q-dddd3333-v1', 90, $sr_exp, 61, $sr_now );
$sr_sp = RW_Support_Ledger::consume_for_site( 62, 9102, 20, 'plan.example.com', '', $sr_period, $sr_now );
rw_test( 'SR R3 another customer\'s reservation on the same host does not limit this customer', 0 === $sr_sp['unallocated'] && '' === $sr_sp['refused'] );

$sr_reset();
$sr_locked = true;
$sr_sp     = RW_Support_Ledger::consume_for_site( 61, 9101, 10, 'plan.example.com', $sr_plan, $sr_period, $sr_now );
$sr_locked = false;
rw_test( 'SR R3 ordinary usage takes the same customer lock: busy while a settlement holds it, nothing written', 'busy' === $sr_sp['refused'] && 10 === $sr_sp['unallocated'] && 0 === (int) $sr_q( "SELECT COUNT(*) FROM rw_support_ledger WHERE credit_type = 'usage'" ) );

$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-eeee3333-v1', 70, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
RW_Support_Reservations::settle( 'q-eeee3333-v1', 70, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
$sr_late = '2027-02-01 00:00:00'; // The reservation's own expiry has passed; its plan still holds the minutes.
$sr_sp   = RW_Support_Ledger::consume_for_site( 61, 9101, 90, 'plan.example.com', $sr_plan, array_merge( $sr_period, array() ), '2027-01-30 00:00:00' );
rw_test( 'SR R3 a started settlement keeps its minutes held after the reservation expiry, until settled or reconciled', 20 === 0 - array_sum( array_map( 'intval', array_column( $sr_sp['slices'], 'minutes_delta' ) ) ) && 0 === RW_Support_Reservations::expire( $sr_late ) );

// ---- R2-b: pending plans hold their pools; a retry never overspends ----------------
$sr_b_scope = array( 'user_id' => 61, 'subscription_id' => 9101, 'managed_site_id' => 15, 'host' => 'b.example.com', 'plan_host' => $sr_plan );
$sr_b_packs = static function ( array $packs ) use ( $sr_reset, $sr_ins ) {
	$sr_reset();
	foreach ( $packs as $item => $minutes ) {
		$sr_ins( array( 'minutes_delta' => $minutes, 'credit_type' => 'purchased', 'order_item_id' => $item, 'service_host' => 'b.example.com', 'expires_at' => '2027-0' . ( $item - 696 ) . '-01 00:00:00' ) );
	}
};
$sr_left = static function ( $item ) use ( $sr_now ) {
	return RW_Support_Balance::pool_left( RW_Support_Ledger::rows_for_user( 61 ), $sr_now, 'purchased:' . $item );
};
$sr_b_usage = static function () use ( $sr_q ) {
	return (int) $sr_q( "SELECT COALESCE(SUM(minutes_delta), 0) FROM rw_support_ledger WHERE credit_type = 'usage' AND service_host = 'b.example.com'" );
};

// Repro A: packs X30 (701) and Y30 (702); a 40-minute plan pins X-30, Y-10 and fails at its first row.
$sr_b_packs( array( 701 => 30, 702 => 30 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-b2b2aaaa-v1', 40, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
$sr_fa = RW_Support_Reservations::settle( 'q-b2b2aaaa-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
rw_test( 'SR R2-b (I3) while its plan is pending, a reservation is held by its planned rows only, not counted again in reserved_on', 0 === RW_Support_Reservations::reserved_on( 61, 'b.example.com', $sr_now ) );
$sr_sp1 = RW_Support_Ledger::consume_for_site( 61, 9101, 20, 'b.example.com', $sr_plan, $sr_period, $sr_now );
$sr_ra  = RW_Support_Reservations::settle( 'q-b2b2aaaa-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
$sr_sp2 = RW_Support_Ledger::consume_for_site( 61, 9101, 20, 'b.example.com', $sr_plan, $sr_period, $sr_now );
rw_test(
	'SR R2-b repro A: usage between a failed settlement row and its retry cannot take the pinned pack; the retry settles and no pack goes below zero',
	'ledger_write_failed' === $sr_fa['state'] && 20 === 0 - array_sum( array_map( 'intval', array_column( $sr_sp1['slices'], 'minutes_delta' ) ) ) && array( 'purchased:702' ) === array_column( $sr_sp1['slices'], 'reference' )
		&& 'settled' === $sr_ra['state'] && 40 === $sr_ra['settled'] && 20 === $sr_sp2['unallocated'] && -60 === $sr_b_usage() && 0 === $sr_left( 701 ) && 0 === $sr_left( 702 )
);

// N5-1: a plan that can no longer be read still holds its unwritten minutes (pools unknown, so across the website).
$sr_b_packs( array( 701 => 30, 702 => 30 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-n51aaaa-v1', 40, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
RW_Support_Reservations::settle( 'q-n51aaaa-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = '{corrupt' WHERE quote_uid = 'q-n51aaaa-v1'" );
$sr_n51  = RW_Support_Reservations::reserved_on( 61, 'b.example.com', $sr_now );
$sr_n51s = RW_Support_Ledger::consume_for_site( 61, 9101, 60, 'b.example.com', $sr_plan, $sr_period, $sr_now );
rw_test( 'SR N5-1 an unreadable plan with nothing written holds all its minutes; other usage gets only the rest', 40 === $sr_n51 && 20 === 0 - array_sum( array_map( 'intval', array_column( $sr_n51s['slices'], 'minutes_delta' ) ) ) && 40 === $sr_n51s['unallocated'] );
rw_test( 'SR N5-1 the hold does not lapse at the reservation\'s expiry', 40 === RW_Support_Reservations::reserved_on( 61, 'b.example.com', '2027-12-31 00:00:00' ) );
rw_test( 'SR N5-1 the unreadable plan is still never re-planned', 'reconcile' === RW_Support_Reservations::settle( 'q-n51aaaa-v1', 40, $sr_period, $sr_plan, 7, $sr_now )['state'] );

$sr_b_packs( array( 701 => 30, 702 => 30 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-n51bbbb-v1', 40, $sr_exp, 61, $sr_now );
$sr_fail_slice( 2 );
RW_Support_Reservations::settle( 'q-n51bbbb-v1', 40, $sr_period, $sr_plan, 7, $sr_now ); // Writes 30, fails at the second row.
$sr_heal();
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = 'null' WHERE quote_uid = 'q-n51bbbb-v1'" );
rw_test( 'SR N5-1 with part written, only the unwritten minutes are held', -30 === $sr_b_usage() && 10 === RW_Support_Reservations::reserved_on( 61, 'b.example.com', $sr_now ) );
rw_test( 'SR N5-1 a readable pending plan is still not counted in reserved_on (I3)', 0 === ( function () use ( $sr_b_packs, $sr_b_scope, $sr_exp, $sr_now, $sr_fail_slice, $sr_heal, $sr_period, $sr_plan ) {
	$sr_b_packs( array( 701 => 30, 702 => 30 ) );
	RW_Support_Reservations::reserve( $sr_b_scope, 'q-n51cccc-v1', 40, $sr_exp, 61, $sr_now );
	$sr_fail_slice( 1 );
	RW_Support_Reservations::settle( 'q-n51cccc-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
	$sr_heal();
	return RW_Support_Reservations::reserved_on( 61, 'b.example.com', $sr_now );
} )() );

// N101-1: a present but empty plan ('' or '0') is damage, not "no plan": it keeps its hold and cannot be released.
foreach ( array( '', '0' ) as $sr_n101 ) {
	$sr_reset();
	RW_Support_Reservations::reserve( $sr_scope, 'q-n101aaa-v1', 40, $sr_exp, 61, $sr_now );
	$sr_db->pdo->prepare( "UPDATE rw_support_reservations SET settle_plan = ? WHERE quote_uid = 'q-n101aaa-v1'" )->execute( array( $sr_n101 ) );
	$sr_n101r = RW_Support_Reservations::release( 'q-n101aaa-v1', 'cancelled', 7, $sr_now );
	rw_test( "SR N101-1 settle_plan '{$sr_n101}' holds its minutes and cannot be released", 40 === RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_now ) && true !== $sr_n101r['ok'] && 'reserved' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-n101aaa-v1'" ) && 'reconcile' === RW_Support_Reservations::settle( 'q-n101aaa-v1', 40, $sr_period, $sr_plan, 7, $sr_now )['state'] );
	rw_test( "SR N101-1 settle_plan '{$sr_n101}' is not expired away", 0 === RW_Support_Reservations::expire( '2027-12-31 00:00:00' ) );
}

// N5-2: balance screens take off reservations and pending holds, so what they show is what spending allows.
$sr_reset();
rw_test( 'SR N5-2 with no reservations (dormant) nothing is taken off', array( 'included' => 0, 'purchased' => 0 ) === RW_Support_Reservations::view_holds( 61, 9101, 'plan.example.com', $sr_plan, $sr_now ) && array( 'included' => 0, 'purchased' => 0 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
RW_Support_Reservations::reserve( $sr_scope, 'q-n52aaaa-v1', 70, $sr_exp, 61, $sr_now );
RW_Support_Reservations::reserve( $sr_other, 'q-n52bbbb-v1', 30, $sr_exp, 61, $sr_now );
$sr_v1   = RW_Support_Reservations::view_holds( 61, 9101, 'plan.example.com', $sr_plan, $sr_now );
$sr_v2   = RW_Support_Reservations::view_holds( 61, 9101, 'other.example.com', $sr_plan, $sr_now );
$sr_rows = RW_Support_Ledger::rows_for_user( 61 );
$sr_ff1  = RW_Support_Reservations::free_minutes( $sr_rows, 'plan.example.com', $sr_plan, 9101, $sr_now, RW_Support_Reservations::reserved_on( 61, 'plan.example.com', $sr_now ) );
$sr_ff2  = RW_Support_Reservations::free_minutes( $sr_rows, 'other.example.com', $sr_plan, 9101, $sr_now, RW_Support_Reservations::reserved_on( 61, 'other.example.com', $sr_now ) );
rw_test( 'SR N5-2 a plain reservation is taken from included minutes first, then purchased (plan site)', array( 'included' => 60, 'purchased' => 10 ) === $sr_v1 );
rw_test( 'SR N5-2 on another site it comes from that site\'s purchased minutes only', array( 'included' => 0, 'purchased' => 30 ) === $sr_v2 );
rw_test( 'SR N5-2 shown minutes equal the free minutes spending allows', ( 60 - $sr_v1['included'] ) + ( 30 - $sr_v1['purchased'] ) === $sr_ff1['free'] && ( 45 - $sr_v2['purchased'] ) === $sr_ff2['free'] );
$sr_ent = RW_Site_Entitlement::support_minutes( (object) array( 'subscription_id' => 9101, 'user_id' => 61, 'site_url' => 'https://plan.example.com/' ), strtotime( $sr_now . ' UTC' ) );
rw_test( 'SR N5-2 the site entitlement view shows what is left after the hold', array( 'included' => 0, 'purchased' => 20 ) === $sr_ent );

rw_test( 'SR N102-1 empty-host totals subtract plan-site and other-site plain holds once', array( 'included' => 60, 'purchased' => 40 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
// Keep the plan-site hold even when its settlement plan is unreadable and expired.
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = '', expires_at = '2027-01-01 00:00:00' WHERE quote_uid = 'q-n52aaaa-v1'" );
rw_test( 'SR N102-1 unreadable expired plan keeps the customer total hold', array( 'included' => 60, 'purchased' => 40 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET expires_at = '2027-01-01 00:00:00' WHERE quote_uid = 'q-n52bbbb-v1'" );
rw_test( 'SR N102-1 expired plain hold is not subtracted from customer totals', array( 'included' => 60, 'purchased' => 10 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET status = 'released' WHERE quote_uid = 'q-n52aaaa-v1'" );
rw_test( 'SR N102-1 released damaged fixture does not affect customer totals', array( 'included' => 0, 'purchased' => 0 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
$sr_reset();
RW_Support_Reservations::reserve( $sr_other, 'q-n102aaa-v1', 30, $sr_exp, 61, $sr_now );
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = '0', minutes = 60 WHERE quote_uid = 'q-n102aaa-v1'" );
$sr_ins( array( 'minutes_delta' => 25, 'credit_type' => 'purchased', 'order_item_id' => 503, 'service_host' => '', 'expires_at' => '2027-06-01 00:00:00' ) );
rw_test( 'SR N102-1 an oversized damaged hold cannot draw included, unassigned or another site purchased minutes', array( 'included' => 0, 'purchased' => 45 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-n102bbb-v1', 40, $sr_exp, 61, $sr_now );
$sr_db->pdo->exec( "UPDATE rw_support_reservations SET settle_plan = '0' WHERE quote_uid = 'q-n102bbb-v1'" );
$sr_n102_id = (int) $sr_q( "SELECT id FROM rw_support_reservations WHERE quote_uid = 'q-n102bbb-v1'" );
$sr_db->pdo->exec( "INSERT INTO rw_support_ledger (user_id, subscription_id, minutes_delta, credit_type, reference, service_host, expires_at, created_at, reservation_id, slice_key) VALUES (61, 9101, -30, 'usage', 'included:{$sr_period['start_date']}', 'plan.example.com', '{$sr_period['end']}', '{$sr_now}', {$sr_n102_id}, 'resv:n102:1')" );
rw_test( 'SR N102-1 partially written unreadable plan subtracts only its unwritten minutes', array( 'included' => 10, 'purchased' => 0 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );


// Exercise the actual empty-site admin label and entitlement fallback with a live-clock fixture.
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-sites-admin.php';
$sr_db->pdo->exec( 'DELETE FROM rw_support_ledger' );
$sr_db->pdo->exec( 'DELETE FROM rw_support_reservations' );
$sr_live_now = current_time( 'mysql' );
$sr_live_exp = gmdate( 'Y-m-d H:i:s', strtotime( $sr_live_now . ' UTC' ) + 86400 * 7 );
$sr_ins( array( 'minutes_delta' => 60, 'credit_type' => 'purchased', 'order_item_id' => 502, 'service_host' => 'other.example.com', 'expires_at' => $sr_live_exp ) );
$sr_label = new ReflectionMethod( 'RW_Portal_Sites_Admin', 'support_label' );
$sr_label->setAccessible( true );
rw_test( 'SR N102-1 dormant empty-site label stays unchanged', '60 purchased' === $sr_label->invoke( null, 9101, '', 61 ) );
$sr_r = RW_Support_Reservations::reserve( $sr_other, 'q-n102ddd-v1', 40, $sr_live_exp, 61, $sr_live_now );
rw_test( 'SR N102-1 empty-site admin label displays only the unreserved purchased minutes', true === $sr_r['ok'] && '20 purchased' === $sr_label->invoke( null, 9101, '', 61 ) );
rw_test( 'SR N102-1 empty-site entitlement displays only the unreserved purchased minutes', array( 'included' => 0, 'purchased' => 20 ) === RW_Site_Entitlement::support_minutes( (object) array( 'subscription_id' => 9101, 'user_id' => 61, 'site_url' => '' ), strtotime( $sr_live_now . ' UTC' ) ) );

$sr_b_packs( array( 701 => 30, 702 => 30 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-n52cccc-v1', 40, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
RW_Support_Reservations::settle( 'q-n52cccc-v1', 40, $sr_period, $sr_plan, 7, $sr_now ); // Plan pins 701 -30 and 702 -10, nothing written.
$sr_heal();
rw_test( 'SR N5-2 a pending settlement plan is taken off per pool, without double counting', array( 'included' => 0, 'purchased' => 40 ) === RW_Support_Reservations::view_holds( 61, 9101, 'b.example.com', $sr_plan, $sr_now ) && 0 === RW_Support_Reservations::reserved_on( 61, 'b.example.com', $sr_now ) );
rw_test( 'SR N5-2 the customer-wide total also takes off pending holds', 40 === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now )['purchased'] );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-n102ccc-v1', 10, $sr_exp, 61, $sr_now );
rw_test( 'SR N102-1 aggregate combines a pending plan and plain hold without counting plan twice', array( 'included' => 0, 'purchased' => 50 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );

// N103-1: managed-site URL and plan site both unresolved: plain holds draw on included minutes first.
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-n103aaa-v1', 70, $sr_exp, 61, $sr_now );
RW_Support_Reservations::reserve( $sr_other, 'q-n103bbb-v1', 30, $sr_exp, 61, $sr_now );
rw_test( 'SR N103-1 with no plan site, the empty-site total takes plain holds from included minutes first', array( 'included' => 60, 'purchased' => 40 ) === RW_Support_Reservations::view_holds( 61, 9101, '', '', $sr_now ) );
rw_test( 'SR N103-1 a resolved plan site is unchanged (only its own website draws included)', array( 'included' => 60, 'purchased' => 40 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) && array( 'included' => 0, 'purchased' => 30 ) === RW_Support_Reservations::view_holds( 61, 9101, 'other.example.com', $sr_plan, $sr_now ) );
$sr_reset();
RW_Support_Reservations::reserve( $sr_other, 'q-n103ccc-v1', 30, $sr_exp, 61, $sr_now );
rw_test( 'SR N103-1 with no plan site, a hold on any website draws included first; another site\'s purchased minutes stay untouched', array( 'included' => 30, 'purchased' => 0 ) === RW_Support_Reservations::view_holds( 61, 9101, '', '', $sr_now ) && array( 'included' => 0, 'purchased' => 30 ) === RW_Support_Reservations::view_holds( 61, 9101, '', $sr_plan, $sr_now ) );
rw_test( 'SR N103-1 the empty-site entitlement view (no plan site) shows included minutes net of the hold', array( 'included' => 30, 'purchased' => 75 ) === RW_Site_Entitlement::support_minutes( (object) array( 'subscription_id' => 9101, 'user_id' => 61, 'site_url' => '' ), strtotime( $sr_now . ' UTC' ) ) );
$sr_src_acc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
$sr_src_adm = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-sites-admin.php' );
rw_test( 'SR N102-1 the empty-URL admin and entitlement resolve the plan host for holds without changing label context', false !== strpos( $sr_src_adm, '$host, $hold_plan_host, $now' ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-entitlement.php' ), '$host, $hold_plan_host, $mysql' ) );
rw_test( 'SR N5-2 the account page and the sites admin also take holds off', false !== strpos( $sr_src_acc, 'RW_Support_Reservations::view_holds(' ) && false !== strpos( $sr_src_acc, '$purchased_remaining = max( 0, (int) $purchased_remaining - $held[\'purchased\'] );' ) && false !== strpos( $sr_src_adm, 'RW_Support_Reservations::view_holds(' ) && false !== strpos( $sr_src_adm, "purchased_remainder_for_host( \$rows, \$now, \$host ) - \$held['purchased'] )" ) );

// The same, but something writes usage against the pinned pack outside spend(): the retry holds instead of overspending.
$sr_b_packs( array( 701 => 30, 702 => 30 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-b2b2bbbb-v1', 40, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
RW_Support_Reservations::settle( 'q-b2b2bbbb-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
$sr_heal();
$sr_ins( array( 'minutes_delta' => -20, 'credit_type' => 'usage', 'reference' => 'purchased:701', 'service_host' => 'b.example.com', 'expires_at' => '2027-05-01 00:00:00' ) );
$sr_rb = RW_Support_Reservations::settle( 'q-b2b2bbbb-v1', 40, $sr_period, $sr_plan, 7, $sr_now );
rw_test( 'SR R2-b a retry whose pinned pack no longer covers it is held as reconcile/pool_short and writes nothing', 'reconcile' === $sr_rb['state'] && 'pool_short' === $sr_rb['reason'] && 10 === $sr_left( 701 ) && -20 === $sr_b_usage() && 'reserved' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-b2b2bbbb-v1'" ) );

// Repro B: 120 minutes (X30, Y30, Z60); a 50-minute quote re-approved to 100 fails at its first row.
$sr_b_packs( array( 701 => 30, 702 => 30, 703 => 60 ) );
RW_Support_Reservations::reserve( $sr_b_scope, 'q-b2b2cccc-v1', 50, $sr_exp, 61, $sr_now );
$sr_fail_slice( 1 );
$sr_fc = RW_Support_Reservations::settle( 'q-b2b2cccc-v1', 100, $sr_period, $sr_plan, 7, $sr_now, 100 );
$sr_heal();
$sr_r40 = RW_Support_Reservations::reserve( $sr_b_scope, 'q-b2b2dddd-v1', 40, $sr_exp, 61, $sr_now );
$sr_r20 = RW_Support_Reservations::reserve( $sr_b_scope, 'q-b2b2eeee-v1', 20, $sr_exp, 61, $sr_now );
$sr_s20 = RW_Support_Reservations::settle( 'q-b2b2eeee-v1', 20, $sr_period, $sr_plan, 7, $sr_now );
$sr_rc  = RW_Support_Reservations::settle( 'q-b2b2cccc-v1', 100, $sr_period, $sr_plan, 7, $sr_now, 100 );
rw_test(
	'SR R2-b repro B: a pending re-approved plan holds all 100 planned minutes, not the 50 reserved; another quote cannot take them; total usage stays within credit',
	'ledger_write_failed' === $sr_fc['state'] && 'insufficient' === $sr_r40['state'] && 20 === $sr_r40['free'] && 'reserved' === $sr_r20['state'] && 'settled' === $sr_s20['state']
		&& 'settled' === $sr_rc['state'] && 100 === $sr_rc['settled'] && -120 === $sr_b_usage() && 0 === $sr_left( 701 ) && 0 === $sr_left( 702 ) && 0 === $sr_left( 703 )
);

// ---- R1-b: no re-entry from the same request ---------------------------------------
$sr_reset();
RW_Support_Reservations::reserve( $sr_scope, 'q-ffff1111-v1', 30, $sr_exp, 61, $sr_now );
$sr_reentrant = true; // Like MySQL GET_LOCK on one connection.
$GLOBALS['rw_filters']['rw_support_reservation_lock'] = static function ( $default, $user, $op ) use ( &$sr_locked, &$sr_lock_ok, &$sr_reentrant ) {
	unset( $default, $user );
	if ( 'lock' === $op ) {
		if ( ! $sr_lock_ok || ( $sr_locked && ! $sr_reentrant ) ) {
			return false;
		}
		$sr_locked = true;
		return true;
	}
	$sr_locked = false;
	return true;
};
$sr_nested = array();
$sr_proxy  = new class( $sr_db, $sr_nested, $sr_scope, $sr_exp, $sr_now, $sr_period, $sr_plan ) {
	public $inner; public $hook_done = false; public $out; private $a;
	public function __construct( $inner, &$out, ...$a ) { $this->inner = $inner; $this->out = &$out; $this->a = $a; }
	public function __get( $n ) { return $this->inner->$n; }
	public function __set( $n, $v ) { $this->inner->$n = $v; }
	public function __call( $m, $args ) { return $this->inner->$m( ...$args ); }
	public function insert( $table, $data, $formats = array() ) {
		if ( ! $this->hook_done && 'rw_support_ledger' === $table && ! empty( $data['reservation_id'] ) ) {
			$this->hook_done = true; // Code inside the settlement's ledger write, same connection.
			list( $scope, $exp, $now, $period, $plan ) = $this->a;
			$this->out['release'] = RW_Support_Reservations::release( 'q-ffff1111-v1', 'cancelled', 7, $now );
			$this->out['reserve'] = RW_Support_Reservations::reserve( $scope, 'q-gggg1111-v1', 10, $exp, 61, $now );
			$this->out['spend']   = RW_Support_Ledger::consume_for_site( 61, 9101, 10, 'plan.example.com', $plan, $period, $now );
		}
		return $this->inner->insert( $table, $data, $formats );
	}
};
$GLOBALS['wpdb'] = $sr_proxy;
$sr_s = RW_Support_Reservations::settle( 'q-ffff1111-v1', 25, $sr_period, $sr_plan, 7, $sr_now );
$GLOBALS['wpdb'] = $sr_db;
$sr_reentrant    = false;
rw_test(
	'SR R1-b release, reserve and ordinary usage called from inside a settlement on the same connection are refused as busy; the settlement completes',
	true === $sr_proxy->hook_done && 'busy' === $sr_nested['release']['state'] && 'busy' === $sr_nested['reserve']['state'] && 'busy' === $sr_nested['spend']['refused']
		&& 'settled' === $sr_s['state'] && 'settled' === $sr_q( "SELECT status FROM rw_support_reservations WHERE quote_uid = 'q-ffff1111-v1'" ) && null === $sr_q( "SELECT id FROM rw_support_reservations WHERE quote_uid = 'q-gggg1111-v1'" ) && false === $sr_locked
);
rw_test( 'SR R2 the DB version is 1.13 or later with plan and slice key columns', 1 === preg_match( "/DB_VERSION = '1\\.1[3-9]'/", (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' ) ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' ), 'UNIQUE KEY slice_key (slice_key)' ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' ), 'settle_plan LONGTEXT DEFAULT NULL' ) );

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
