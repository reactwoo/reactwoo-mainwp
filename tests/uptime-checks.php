<?php
/**
 * P3-03: confirmed uptime checks every five minutes.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-uptime-checks.php';

rw_test( 'P3-03 2xx, 3xx and protected (401/403) answers count as up', 'up' === RW_Maint_Uptime_Checks::classify( 200 ) && 'up' === RW_Maint_Uptime_Checks::classify( 301 ) && 'up' === RW_Maint_Uptime_Checks::classify( 401 ) && 'up' === RW_Maint_Uptime_Checks::classify( 403 ) );
rw_test( 'P3-03 no answer, errors, 404 and 5xx count as down', 'down' === RW_Maint_Uptime_Checks::classify( 0 ) && 'down' === RW_Maint_Uptime_Checks::classify( 200, 'SSL certificate problem' ) && 'down' === RW_Maint_Uptime_Checks::classify( 404 ) && 'down' === RW_Maint_Uptime_Checks::classify( 503 ) );

$uc_t = 1765296000;
$uc_1 = RW_Maint_Uptime_Checks::step( array(), 'down', $uc_t );
rw_test( 'P3-03 one failed check is only suspect, with no incident', 'suspect' === $uc_1['state']['status'] && '' === $uc_1['event'] && $uc_t === $uc_1['state']['down_since'] );
$uc_f = RW_Maint_Uptime_Checks::step( $uc_1['state'], 'up', $uc_t + 300 );
rw_test( 'P3-03 a single failure followed by success is a flap', 'flap' === $uc_f['event'] && 'up' === $uc_f['state']['status'] && 0 === $uc_f['state']['fails'] );
$uc_2 = RW_Maint_Uptime_Checks::step( $uc_1['state'], 'down', $uc_t + 300 );
rw_test( 'P3-03 two failures in a row confirm the outage, from the first failure', 'down' === $uc_2['event'] && 'down' === $uc_2['state']['status'] && $uc_t === $uc_2['state']['down_since'] );
$uc_3 = RW_Maint_Uptime_Checks::step( $uc_2['state'], 'down', $uc_t + 600 );
rw_test( 'P3-03 a continuing outage raises nothing more', '' === $uc_3['event'] && 'down' === $uc_3['state']['status'] && $uc_t === $uc_3['state']['down_since'] );
$uc_4 = RW_Maint_Uptime_Checks::step( $uc_3['state'], 'up', $uc_t + 1800 );
rw_test( 'P3-03 recovery is recorded with the outage length', 'recovered' === $uc_4['event'] && 1800 === $uc_4['outage_s'] && 'up' === $uc_4['state']['status'] );
rw_test( 'P3-03 an up site stays quiet', '' === RW_Maint_Uptime_Checks::step( array( 'status' => 'up' ), 'up', $uc_t )['event'] );

// Our checks are preferred for uptime figures.
rw_test( 'P3-03 our own checks win over MainWP and samples when they saw the hour', array( 'up' => 3000, 'down' => 600, 'unknown' => 0, 'unmonitored' => 0 ) === RW_Maint_Observations::preferred_hour( array( 'uptime_mainwp' => array( 'up' => 3600, 'down' => 0, 'unknown' => 0, 'unmonitored' => 0 ), 'uptime_check' => array( 'up' => 3000, 'down' => 600, 'unknown' => 0, 'unmonitored' => 0 ) ) ) );
rw_test( 'P3-03 a source that saw nothing gives way to the next', 3600 === RW_Maint_Observations::preferred_hour( array( 'uptime_check' => array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 ), 'uptime' => array( 'up' => 3600, 'down' => 0, 'unknown' => 0, 'unmonitored' => 0 ) ) )['up'] );

$uc_ev  = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-events.php' );
$uc_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-uptime-checks.php' );
$uc_obs = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observations.php' );
rw_test( 'P3-03 while our checks run, a single MainWP reading no longer raises "down"', false !== strpos( $uc_ev, "'monitor_down' === \$event['type'] && class_exists( 'RW_Maint_Uptime_Checks' ) && RW_Maint_Uptime_Checks::enabled()" ) );
rw_test( 'P3-03 one incident per outage (outage start is the dedupe key)', false !== strpos( $uc_ev, "'confirmed-' . \$at" ) && false !== strpos( $uc_src, 'RW_Maint_Events::confirmed_down( $site, $since );' ) );
rw_test( 'P3-03 checks only run with a real system cron', false !== strpos( $uc_src, "defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON" ) && 300 === RW_Maint_Uptime_Checks::schedules( array() )['rw_maint_five_minutes']['interval'] );
rw_test( 'P3-03 our checks are rolled up hourly like the samples', false !== strpos( $uc_obs, "foreach ( array( 'uptime', 'uptime_check' ) as \$kind )" ) );
