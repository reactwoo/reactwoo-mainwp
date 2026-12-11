<?php
/**
 * P3-02: observation history and hourly uptime rollups.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observations.php';

$ob_h = 1765296000; // An exact UTC hour.

// States from the read model.
rw_test( 'P3-02 an unmonitored site is "unmonitored", not up', 'unmonitored' === RW_Maint_Observations::uptime_state( array( 'uptime' => array( 'monitored' => false, 'status' => 'up' ) ) ) );
rw_test( 'P3-02 a monitored site with no trusted reading is "unknown"', 'unknown' === RW_Maint_Observations::uptime_state( array( 'uptime' => array( 'monitored' => true, 'status' => null ) ) ) );
rw_test( 'P3-02 up and down readings pass through', 'down' === RW_Maint_Observations::uptime_state( array( 'uptime' => array( 'monitored' => true, 'status' => 'down' ) ) ) && 'up' === RW_Maint_Observations::uptime_state( array( 'uptime' => array( 'monitored' => true, 'status' => 'up' ) ) ) );
rw_test( 'P3-02 backup results are normalised and odd values are unknown', 'ok' === RW_Maint_Observations::backup_state( 'success' ) && 'failed' === RW_Maint_Observations::backup_state( 'Error' ) && 'unknown' === RW_Maint_Observations::backup_state( null ) && 'unknown' === RW_Maint_Observations::backup_state( 'weird' ) );

// Rollup: samples every 15 minutes, all up.
$ob_s = array();
for ( $i = 0; $i < 4; $i++ ) {
	$ob_s[] = array( 't' => $ob_h + $i * 900, 'state' => 'up' );
}
$ob_r = RW_Maint_Observations::rollup( $ob_s, $ob_h, $ob_h + 3600 );
rw_test( 'P3-02 a fully sampled hour is all up', array( 'up' => 3600, 'down' => 0, 'unknown' => 0, 'unmonitored' => 0 ) === $ob_r[ $ob_h ] );

// A down sample in the middle.
$ob_s[2]['state'] = 'down';
$ob_r             = RW_Maint_Observations::rollup( $ob_s, $ob_h, $ob_h + 3600 );
rw_test( 'P3-02 a down sample holds until the next sample', 2700 === $ob_r[ $ob_h ]['up'] && 900 === $ob_r[ $ob_h ]['down'] );

// A gap longer than the cap is unknown, not up.
$ob_r = RW_Maint_Observations::rollup( array( array( 't' => $ob_h, 'state' => 'up' ) ), $ob_h, $ob_h + 3 * 3600 );
rw_test( 'P3-02 one sample covers at most an hour; the rest of a gap is unknown', 3600 === $ob_r[ $ob_h ]['up'] && 3600 === $ob_r[ $ob_h + 3600 ]['unknown'] && 3600 === $ob_r[ $ob_h + 7200 ]['unknown'] );

// No samples at all.
$ob_r = RW_Maint_Observations::rollup( array(), $ob_h, $ob_h + 3600 );
rw_test( 'P3-02 an hour with no samples is all unknown', 3600 === $ob_r[ $ob_h ]['unknown'] && 0 === $ob_r[ $ob_h ]['up'] );

// A sample before the period carries in, and spans split across hours.
$ob_r = RW_Maint_Observations::rollup( array( array( 't' => $ob_h - 600, 'state' => 'down' ), array( 't' => $ob_h + 1800, 'state' => 'up' ), array( 't' => $ob_h + 4500, 'state' => 'up' ) ), $ob_h, $ob_h + 7200 );
rw_test( 'P3-02 a sample just before the period carries in, and spans split across hours', 1800 === $ob_r[ $ob_h ]['down'] && 1800 === $ob_r[ $ob_h ]['up'] && 3600 === $ob_r[ $ob_h + 3600 ]['up'] );
rw_test( 'P3-02 every hour adds up to 3600 seconds', 3600 === array_sum( $ob_r[ $ob_h ] ) && 3600 === array_sum( $ob_r[ $ob_h + 3600 ] ) );

// Summary.
$ob_sum = RW_Maint_Observations::uptime_summary( array( array( 'up' => 3000, 'down' => 0, 'unknown' => 600, 'unmonitored' => 0 ), array( 'up' => 3500, 'down' => 100, 'unknown' => 0, 'unmonitored' => 0 ) ) );
rw_test( 'P3-02 uptime % is over the time we could see, with coverage beside it', 7200 === $ob_sum['period_s'] && 98.485 === $ob_sum['uptime_pct'] && 91.7 === $ob_sum['coverage_pct'] && 600 === $ob_sum['unknown_s'] );
$ob_none = RW_Maint_Observations::uptime_summary( array( array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 ) ) );
rw_test( 'P3-02 with no known time there is no uptime figure, never 100%', null === $ob_none['uptime_pct'] && 0.0 === $ob_none['coverage_pct'] );

// Wiring.
$ob_rm  = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-read-model.php' );
$ob_db  = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
$ob_brg = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-bridge.php' );
rw_test( 'P3-02 every read-model refresh is announced for recording', false !== strpos( $ob_rm, "do_action( 'rw_maint_read_model_refreshed', \$site, \$summary, \$now );" ) );
rw_test( 'P3-02 observations and rollups have their own tables (DB 1.5+)', 1 === preg_match( "/const DB_VERSION = '1\\.[5-9]';/", $ob_db ) && false !== strpos( $ob_db, 'dbDelta( $obs_sql );' ) && false !== strpos( $ob_db, 'dbDelta( $roll_sql );' ) && false !== strpos( $ob_db, 'PRIMARY KEY  (portal_site_id, kind, hour_start)' ) );
rw_test( 'P3-02 the bridge registers observations', false !== strpos( $ob_brg, 'RW_Maint_Observations::register();' ) );
rw_test( 'P3-02 retention is 35 days raw and about 13 months of rollups', 35 === RW_Maint_Observations::RAW_DAYS && 400 === RW_Maint_Observations::ROLLUP_DAYS );
