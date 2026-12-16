<?php
/**
 * P3-04: maintenance windows hold downtime alerts while we work on a site.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-windows.php';

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand() {
		return mt_rand();
	}
}

$mw_saved = isset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] ) ? $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] : null;
unset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] );
$mw_audit = RW_Maint_Audit::$events;
$mw_now   = time();

// Opening, finding and ending windows.
$mw_w = RW_Maint_Windows::open( 11, 1800, 'Theme switch <b>now</b>', 'manual', $mw_now );
rw_test( 'P3-04 a window opens for a site with a cleaned reason', is_array( $mw_w ) && 11 === $mw_w['site'] && $mw_now + 1800 === $mw_w['end'] && 'Theme switch now' === $mw_w['reason'] && 'manual' === $mw_w['source'] );
rw_test( 'P3-04 the window covers that site only, and only while open', null !== RW_Maint_Windows::active( 11, $mw_now + 60 ) && null === RW_Maint_Windows::active( 12, $mw_now + 60 ) && null === RW_Maint_Windows::active( 11, $mw_now + 1800 ) && null === RW_Maint_Windows::active( 11, $mw_now - 1 ) );
rw_test( 'P3-04 bad sites and lengths are refused (at most a day)', null === RW_Maint_Windows::open( 0, 600, 'x' ) && null === RW_Maint_Windows::open( 11, 0, 'x' ) && null === RW_Maint_Windows::open( 11, 86401, 'x' ) );
rw_test( 'P3-04 opening and closing are audited', 'maintenance_window_opened' === end( RW_Maint_Audit::$events )['event'] );
rw_test( 'P3-04 closing ends the window now; ended windows are pruned', 1 === RW_Maint_Windows::close( 11 ) && null === RW_Maint_Windows::active( 11 ) && array() === RW_Maint_Windows::all() && 'maintenance_window_closed' === end( RW_Maint_Audit::$events )['event'] );

// Bridge-run updates get a window automatically: up to an hour while running, then 10 minutes' grace.
RW_Maint_Windows::open( 11, 7200, 'Planned work', 'manual' );
RW_Maint_Windows::before_update( 11 );
$mw_upd = null;
foreach ( RW_Maint_Windows::all()[11] as $mw_x ) {
	if ( 'update' === $mw_x['source'] ) {
		$mw_upd = $mw_x;
	}
}
rw_test( 'P3-04 an update opens a window before it starts, for at most an hour', is_array( $mw_upd ) && abs( $mw_upd['end'] - time() - RW_Maint_Windows::UPDATE_MAX ) <= 2 && 'Updates in progress' === $mw_upd['reason'] );
RW_Maint_Windows::after_update( 11 );
$mw_ends = array();
foreach ( RW_Maint_Windows::all()[11] as $mw_x ) {
	$mw_ends[ $mw_x['source'] ] = $mw_x['end'] - time();
}
rw_test( 'P3-04 when the update returns its window is cut to 10 minutes; a manual window is left alone', abs( $mw_ends['update'] - RW_Maint_Windows::UPDATE_GRACE ) <= 2 && $mw_ends['manual'] > 7000 );
RW_Maint_Windows::close( 11 );
$mw_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-windows.php' );
rw_test( 'P3-04 the update window wraps the bridge update hook (before priority 10, after it)', false !== strpos( $mw_src, "add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'before_update' ), 5, 2 )" ) && false !== strpos( $mw_src, "add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'after_update' ), 20, 2 )" ) );

// Holding the confirmed-down alert (pure).
$mw_t  = 1765296000;
$mw_s1 = RW_Maint_Uptime_Checks::hold( array(), RW_Maint_Uptime_Checks::step( array(), 'down', $mw_t ), true );
$mw_s2 = RW_Maint_Uptime_Checks::hold( $mw_s1['state'], RW_Maint_Uptime_Checks::step( $mw_s1['state'], 'down', $mw_t + 300 ), true );
rw_test( 'P3-04 confirmed down inside a window is held: no incident', 'down_held' === $mw_s2['event'] && 1 === $mw_s2['state']['held'] && 'down' === $mw_s2['state']['status'] );
$mw_s3 = RW_Maint_Uptime_Checks::hold( $mw_s2['state'], RW_Maint_Uptime_Checks::step( $mw_s2['state'], 'down', $mw_t + 600 ), true );
rw_test( 'P3-04 still down, still inside the window: still held, nothing raised', '' === $mw_s3['event'] && 1 === $mw_s3['state']['held'] );
$mw_s4 = RW_Maint_Uptime_Checks::hold( $mw_s3['state'], RW_Maint_Uptime_Checks::step( $mw_s3['state'], 'down', $mw_t + 900 ), false );
rw_test( 'P3-04 still down when the window ends: the held incident is raised once, from the first failure', 'down_released' === $mw_s4['event'] && ! isset( $mw_s4['state']['held'] ) && $mw_t === $mw_s4['state']['down_since'] );
$mw_s5 = RW_Maint_Uptime_Checks::hold( $mw_s4['state'], RW_Maint_Uptime_Checks::step( $mw_s4['state'], 'down', $mw_t + 1200 ), false );
rw_test( 'P3-04 after release the outage continues quietly, like any other', '' === $mw_s5['event'] );
$mw_r = RW_Maint_Uptime_Checks::hold( $mw_s3['state'], RW_Maint_Uptime_Checks::step( $mw_s3['state'], 'up', $mw_t + 900 ), true );
rw_test( 'P3-04 back up inside the window: recovery recorded, the hold dropped, no incident', 'recovered' === $mw_r['event'] && ! isset( $mw_r['state']['held'] ) );
$mw_n = RW_Maint_Uptime_Checks::hold( array(), RW_Maint_Uptime_Checks::step( array( 'status' => 'suspect', 'fails' => 1, 'down_since' => $mw_t ), 'down', $mw_t + 300 ), false );
rw_test( 'P3-04 without a window, confirmed down raises the incident as before', 'down' === $mw_n['event'] && ! isset( $mw_n['state']['held'] ) );

$mw_up = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-uptime-checks.php' );
$mw_ev = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-events.php' );
rw_test( 'P3-04 a held outage is still recorded, and the release raises the usual incident', false !== strpos( $mw_up, "case 'down_held':" ) && false !== strpos( $mw_up, 'Confirmed down during a maintenance window' ) && 2 === substr_count( $mw_up, 'RW_Maint_Events::confirmed_down( $site, $since );' ) );
rw_test( 'P3-04 MainWP monitor readings are held by a window too', false !== strpos( $mw_ev, "RW_Maint_Windows::active( (int) \$event['portal_site_id'] )" ) );

RW_Maint_Audit::$events = $mw_audit;
if ( null === $mw_saved ) {
	unset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] );
} else {
	$GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] = $mw_saved;
}
