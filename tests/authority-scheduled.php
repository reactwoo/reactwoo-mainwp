<?php
/**
 * RW_Authority_Scheduled (decision RW-AUTH-2026-12-31-03 A): hook-level
 * behaviour with a WP_Hook-like dispatcher (callbacks removed mid-run do not
 * run; callbacks added mid-run at earlier priorities do not run this time).
 * The real publisher fence is covered by tests/authority-publisher-db.php.
 *
 * Runs in its own process. Usage: php tests/authority-scheduled.php
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', sys_get_temp_dir() . '/' );

final class SC_Hook {
	/** @var array<int,array<string,array{function:mixed,accepted_args:int}>> */
	public $callbacks = array();
}
$GLOBALS['wp_filter']  = array();
$GLOBALS['sc_current'] = array();
function sc_key( $fn ) {
	return is_array( $fn ) ? ( is_object( $fn[0] ) ? spl_object_hash( $fn[0] ) : $fn[0] ) . '::' . $fn[1] : ( is_string( $fn ) ? $fn : spl_object_hash( $fn ) );
}
function add_action( $hook, $fn, $priority = 10, $args = 1 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_filter'][ $hook ] = new SC_Hook();
	}
	$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ sc_key( $fn ) ] = array(
		'function'      => $fn,
		'accepted_args' => $args,
	);
	ksort( $GLOBALS['wp_filter'][ $hook ]->callbacks );
	return true;
}
function remove_action( $hook, $fn, $priority = 10 ) {
	unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ sc_key( $fn ) ] );
	if ( empty( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ) ) {
		unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] );
	}
	return true;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['sc_fired'][] = array( $hook, $args );
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		return;
	}
	$GLOBALS['sc_current'][] = $hook;
	try {
		$last = null;
		while ( true ) {
			$next = null;
			foreach ( array_keys( $GLOBALS['wp_filter'][ $hook ]->callbacks ) as $p ) {
				if ( null === $last || $p > $last ) {
					$next = $p;
					break;
				}
			}
			if ( null === $next ) {
				break;
			}
			$last = $next;
			foreach ( array_keys( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $next ] ?? array() ) as $k ) {
				if ( ! isset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $next ][ $k ] ) ) {
					continue; // Removed earlier in this run.
				}
				$cb = $GLOBALS['wp_filter'][ $hook ]->callbacks[ $next ][ $k ];
				call_user_func_array( $cb['function'], array_slice( $args, 0, $cb['accepted_args'] ) );
			}
		}
	} finally {
		array_pop( $GLOBALS['sc_current'] );
	}
}
function current_action() {
	return end( $GLOBALS['sc_current'] );
}
$GLOBALS['sc_options'] = array();
function get_option( $k, $d = false ) {
	return array_key_exists( $k, $GLOBALS['sc_options'] ) ? $GLOBALS['sc_options'][ $k ] : $d;
}
function update_option( $k, $v ) {
	$GLOBALS['sc_options'][ $k ] = $v;
	return true;
}
function delete_option( $k ) {
	unset( $GLOBALS['sc_options'][ $k ] );
	return true;
}
function sc_attempts_option( $hook, $args ) {
	ksort( $args );
	return RW_Authority_Scheduled::ATTEMPTS_OPTION . md5( $hook . '|' . json_encode( $args ) );
}
function wp_json_encode( $v ) {
	return json_encode( $v );
}

// Action Scheduler.
$GLOBALS['sc_pending'] = array();
$GLOBALS['sc_now']     = 1000000;
$GLOBALS['sc_as_fail'] = false;
$GLOBALS['sc_race'] = null;
function as_schedule_single_action( $ts, $hook, $args, $group ) {
	if ( $GLOBALS['sc_as_fail'] ) {
		return 0;
	}
	if ( is_callable( $GLOBALS['sc_race'] ) ) {
		$race              = $GLOBALS['sc_race'];
		$GLOBALS['sc_race'] = null;
		$race(); // Another process arrives while this one is inserting.
	}
	$GLOBALS['sc_pending'][] = compact( 'ts', 'hook', 'args', 'group' );
	return count( $GLOBALS['sc_pending'] );
}
function as_get_scheduled_actions( $q, $ret ) {
	$out = array();
	foreach ( $GLOBALS['sc_pending'] as $i => $a ) {
		if ( 'pending' === $q['status'] && $a['hook'] === $q['hook'] && $a['args'] === $q['args'] && $a['group'] === $q['group'] ) {
			$out[] = $i + 1;
		}
	}
	return $out;
}
final class SC_Action {
	public $g;
	public $a;
	public function get_group() {
		return $this->g;
	}
	public function get_args() {
		return $this->a;
	}
}
final class ActionScheduler {
	public static $running = null;
	public static function store() {
		return new self();
	}
	public function fetch_action( $id ) {
		return self::$running;
	}
}
/** Run a pending copy as Action Scheduler would: pop it, mark it running, fire. */
function sc_run_pending() {
	$a                          = array_shift( $GLOBALS['sc_pending'] );
	ActionScheduler::$running    = new SC_Action();
	ActionScheduler::$running->g = $a['group'];
	ActionScheduler::$running->a = $a['args'];
	do_action( 'action_scheduler_begin_execute', 7 );
	do_action( $a['hook'], ...array_values( $a['args'] ) );
	do_action( 'action_scheduler_after_execute', 7 );
	return $a;
}
function wcs_get_subscriptions_for_renewal_order( $order_id ) {
	return 77 === $order_id ? array( 5 => 'sub5', 3 => 'sub3' ) : array();
}

final class RW_Authority_Publisher {
	public static $events    = array();
	public static $abandoned = array();
	public static function record( $sub, $site, $code ) {
		self::$events[] = $code;
	}
	public static function woo_abandon( $sub ) {
		self::$abandoned[] = $sub;
	}
}

require dirname( __DIR__ ) . '/reactwoo-support-portal/includes/class-rw-authority-scheduled.php';

$failures = 0;
function sc_test( $name, $ok ) {
	global $failures;
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'SCHED ' . $name . "\n";
	if ( ! $ok ) {
		++$failures;
	}
}

// WCS 9.6.0's renewal callbacks (priorities 0, 1, 10) and a retry callback.
$GLOBALS['sc_log'] = array();
add_action( 'woocommerce_scheduled_subscription_payment', function ( $id ) {
	$GLOBALS['sc_log'][] = 'repair:' . $id;
}, 0, 1 );
add_action( 'woocommerce_scheduled_subscription_payment', function ( $id ) {
	$GLOBALS['sc_log'][] = 'prepare_renewal:' . $id; // Would create the renewal order.
}, 1, 1 );
add_action( 'woocommerce_scheduled_subscription_payment', function ( $id ) {
	$GLOBALS['sc_log'][] = 'gateway_charge:' . $id;
}, 10, 1 );
add_action( 'woocommerce_scheduled_subscription_payment_retry', function ( $id ) {
	$GLOBALS['sc_log'][] = 'retry_charge:' . $id;
}, 10, 1 );

// Dormant: before register(), WCS runs as it does today.
do_action( 'woocommerce_scheduled_subscription_payment', 41 );
sc_test( 'dormant (not registered): WCS callbacks run unchanged', array( 'repair:41', 'prepare_renewal:41', 'gateway_charge:41' ) === $GLOBALS['sc_log'] );

RW_Authority_Scheduled::register();
// A named-lock model: a second caller for a held name waits, then runs after the holder releases.
$GLOBALS['sc_locks']   = array();
$GLOBALS['sc_waiting'] = array();
$GLOBALS['sc_lock_ok'] = true;
RW_Authority_Scheduled::$locker = function ( $name, $work ) {
	if ( ! $GLOBALS['sc_lock_ok'] ) {
		return false;
	}
	if ( isset( $GLOBALS['sc_locks'][ $name ] ) ) {
		$GLOBALS['sc_waiting'][ $name ][] = $work; // Blocks until the holder releases.
		return true;
	}
	$GLOBALS['sc_locks'][ $name ] = true;
	$work();
	unset( $GLOBALS['sc_locks'][ $name ] );
	while ( ! empty( $GLOBALS['sc_waiting'][ $name ] ) ) {
		$next                         = array_shift( $GLOBALS['sc_waiting'][ $name ] );
		$GLOBALS['sc_locks'][ $name ] = true;
		$next();
		unset( $GLOBALS['sc_locks'][ $name ] );
	}
	return true;
};
$GLOBALS['sc_fence']        = true;
RW_Authority_Scheduled::$begin = function ( $subs ) {
	$GLOBALS['sc_log'][] = 'fence_begin:' . implode( ',', $subs );
	return $GLOBALS['sc_fence'];
};
RW_Authority_Scheduled::$end = function ( $subs ) {
	$GLOBALS['sc_log'][] = 'fence_end:' . implode( ',', $subs );
};

// 1. Fence succeeds: deny before priority 0, close after the last callback.
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment', 41 );
sc_test( 'cond 1/4: the fence opens before the priority 0 repair path and closes after the last callback', array( 'fence_begin:41', 'repair:41', 'prepare_renewal:41', 'gateway_charge:41', 'fence_end:41' ) === $GLOBALS['sc_log'] );

// 2. Fence fails (admin "Process renewal": no running action).
$GLOBALS['sc_fence'] = false;
$GLOBALS['sc_log']   = array();
$threw               = false;
try {
	do_action( 'woocommerce_scheduled_subscription_payment', 41 );
} catch ( Throwable $e ) {
	$threw = true;
}
sc_test( 'cond 2: a failed fence runs none of the action\'s callbacks and throws nothing', array( 'fence_begin:41' ) === $GLOBALS['sc_log'] && false === $threw );
sc_test( 'cond 3: exactly one deferred copy, same hook and args, WCS group, 5 min backoff', 1 === count( $GLOBALS['sc_pending'] ) && array( 'subscription_id' => 41 ) === $GLOBALS['sc_pending'][0]['args'] && 'wc_subscription_scheduled_event' === $GLOBALS['sc_pending'][0]['group'] && abs( $GLOBALS['sc_pending'][0]['ts'] - time() - 300 ) <= 2 && in_array( 'action_deferred', RW_Authority_Publisher::$events, true ) );
sc_test( 'the detached callbacks are restored after the deferred run', 3 === count( $GLOBALS['wp_filter']['woocommerce_scheduled_subscription_payment']->callbacks ) - 2 );
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment', 41 );
sc_test( 'cond 3: deferring again while a copy is pending adds no second copy', 1 === count( $GLOBALS['sc_pending'] ) );

// 3. The deferred copy runs and fails repeatedly: bounded backoff, then exhausted with an alert.
$delays = array();
$prev   = $GLOBALS['sc_pending'][0]['ts'];
$GLOBALS['sc_fired'] = array();
for ( $i = 0; $i < 6; $i++ ) {
	$run = sc_run_pending();
	if ( array() !== $GLOBALS['sc_pending'] ) {
		$delays[] = $GLOBALS['sc_pending'][0]['ts'] - time();
	}
}
sc_test( 'cond 3: backoff doubles from 5 min to a 1 h cap', array( 600, 1200, 2400, 3600, 3600 ) === array_map( function ( $d ) {
	return (int) ( round( $d / 300 ) * 300 );
}, $delays ) );
sc_test( 'cond 3: after the maximum attempts nothing is rescheduled; defer_exhausted is recorded and operators alerted; never run unfenced', array() === $GLOBALS['sc_pending'] && in_array( 'defer_exhausted', RW_Authority_Publisher::$events, true ) && in_array( array( 'rw_authority_scheduled_action_alert', array( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 41 ), 'defer_exhausted' ) ), $GLOBALS['sc_fired'], true ) && false === strpos( implode( ' ', $GLOBALS['sc_log'] ), 'gateway_charge' ) );

// 4. Success clears the attempt count.
$GLOBALS['sc_fence'] = true;
$GLOBALS['sc_log']   = array();
ActionScheduler::$running    = new SC_Action();
ActionScheduler::$running->g = 'wc_subscription_scheduled_event';
ActionScheduler::$running->a = array( 'subscription_id' => 41 );
do_action( 'action_scheduler_begin_execute', 8 );
do_action( 'woocommerce_scheduled_subscription_payment', 41 );
do_action( 'action_scheduler_after_execute', 8 );
sc_test( 'cond 5: once the fence is available the action runs exactly once and the attempt count is cleared', array( 'fence_begin:41', 'repair:41', 'prepare_renewal:41', 'gateway_charge:41', 'fence_end:41' ) === $GLOBALS['sc_log'] && false === get_option( sc_attempts_option( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 41 ) ) ) );

// 5. Payment retry: subscriptions come from the renewal order; deferral keeps the retry's own group and args.
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment_retry', 77 );
sc_test( 'cond 1: a payment retry fences every subscription of its renewal order', array( 'fence_begin:3,5', 'retry_charge:77', 'fence_end:3,5' ) === $GLOBALS['sc_log'] );
$GLOBALS['sc_fence']         = false;
$GLOBALS['sc_log']           = array();
ActionScheduler::$running    = new SC_Action();
ActionScheduler::$running->g = 'wcs_payment_retry';
ActionScheduler::$running->a = array( 'order_id' => 77 );
do_action( 'action_scheduler_begin_execute', 9 );
do_action( 'woocommerce_scheduled_subscription_payment_retry', 77 );
do_action( 'action_scheduler_after_execute', 9 );
sc_test( 'cond 6: a deferred retry does not charge and is rescheduled once in its own group with its own args', array( 'fence_begin:3,5' ) === $GLOBALS['sc_log'] && 1 === count( $GLOBALS['sc_pending'] ) && 'wcs_payment_retry' === $GLOBALS['sc_pending'][0]['group'] && array( 'order_id' => 77 ) === $GLOBALS['sc_pending'][0]['args'] );
$GLOBALS['sc_pending'] = array();

// 6. Scheduling the deferred copy fails: recorded and alerted, still nothing runs.
$GLOBALS['sc_as_fail'] = true;
$GLOBALS['sc_log']     = array();
$GLOBALS['sc_fired']   = array();
do_action( 'woocommerce_scheduled_subscription_expiration', 42 );
sc_test( 'cond 3: if the deferred copy cannot be scheduled, defer_failed is recorded and operators alerted', in_array( 'defer_failed', RW_Authority_Publisher::$events, true ) && in_array( 'rw_authority_scheduled_action_alert', array_column( $GLOBALS['sc_fired'], 0 ), true ) );
$GLOBALS['sc_as_fail'] = false;

// 7. A callback throws inside a fenced action: Action Scheduler catches it.
$GLOBALS['sc_fence'] = true;
$GLOBALS['sc_log']   = array();
add_action( 'woocommerce_scheduled_subscription_trial_end', function () {
	throw new RuntimeException( 'boom' );
}, 10, 1 );
try {
	do_action( 'woocommerce_scheduled_subscription_trial_end', 43 );
} catch ( RuntimeException $e ) {
	do_action( 'action_scheduler_failed_execution', 10, $e );
}
sc_test( 'cond 4: a callback that throws leaves the tokens denied (no fence_end) and the action is abandoned to an owned release', array( 'fence_begin:43' ) === $GLOBALS['sc_log'] && array( 43 ) === RW_Authority_Publisher::$abandoned );
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment', 44 );
sc_test( 'the next action fences normally afterwards', array( 'fence_begin:44', 'repair:44', 'prepare_renewal:44', 'gateway_charge:44', 'fence_end:44' ) === $GLOBALS['sc_log'] );

// 8. Publisher fence errors are failures, never an unfenced run.
RW_Authority_Scheduled::$begin = function () {
	throw new RuntimeException( 'no publisher connection' );
};
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment', 45 );
sc_test( 'cond 7: an error opening the fence defers the action instead of running it', array() === $GLOBALS['sc_log'] && 1 === count( $GLOBALS['sc_pending'] ) );

RW_Authority_Scheduled::$begin = function ( $subs ) {
	$GLOBALS['sc_log'][] = 'fence_begin:' . implode( ',', $subs );
	return $GLOBALS['sc_fence'];
};
$GLOBALS['sc_pending'] = array();
$GLOBALS['sc_fence']   = true;

// 9. Payment retry whose renewal order maps to no subscription: fail closed.
$GLOBALS['sc_log'] = array();
do_action( 'woocommerce_scheduled_subscription_payment_retry', 88 );
sc_test( 'review (2): a retry with no mapped subscription runs no callback (no charge), opens no fence and is deferred', array() === $GLOBALS['sc_log'] && 1 === count( $GLOBALS['sc_pending'] ) && array( 'order_id' => 88 ) === $GLOBALS['sc_pending'][0]['args'] );
$GLOBALS['sc_pending'] = array();

// 10. Overlapping deferrals of the same action (AS worker + admin "Process renewal").
$GLOBALS['sc_fence'] = false;
$GLOBALS['sc_race']  = function () {
	do_action( 'woocommerce_scheduled_subscription_payment', 46 ); // Arrives mid-insert of the first.
};
do_action( 'woocommerce_scheduled_subscription_payment', 46 );
$pd_46 = array_values( array_filter( $GLOBALS['sc_pending'], function ( $a ) {
	return array( 'subscription_id' => 46 ) === $a['args'];
} ) );
sc_test( 'review (1): overlapping deferrals are serialised by the lock: exactly one pending copy, counter 1 (not 2)', 1 === count( $pd_46 ) && 1 === (int) get_option( sc_attempts_option( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 46 ) ) ) );

// 11. Lock unavailable: never insert blind.
$GLOBALS['sc_pending'] = array();
$GLOBALS['sc_lock_ok'] = true;
$GLOBALS['sc_lock_ok'] = false;
$GLOBALS['sc_fired']   = array();
do_action( 'woocommerce_scheduled_subscription_payment', 47 );
$GLOBALS['sc_lock_ok'] = true;
sc_test( 'review (1): if the deferral lock cannot be taken, nothing is inserted; defer_failed is recorded and operators alerted', array() === $GLOBALS['sc_pending'] && 'defer_failed' === end( RW_Authority_Publisher::$events ) && in_array( 'rw_authority_scheduled_action_alert', array_column( $GLOBALS['sc_fired'], 0 ), true ) );

// 12. Counters are per action: deferring one action does not touch another's count.
$GLOBALS['sc_pending'] = array();
do_action( 'woocommerce_scheduled_subscription_payment', 48 );
sc_test( 'counters are per action (no shared read-modify-write option)', 1 === (int) get_option( sc_attempts_option( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 48 ) ) ) && 1 === (int) get_option( sc_attempts_option( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 46 ) ) ) );

if ( $failures > 0 ) {
	echo $failures . " failed\n";
	exit( 1 );
}
echo "Scheduled action fence tests passed\n";
