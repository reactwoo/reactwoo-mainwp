<?php
/**
 * P3-02 part 2: MainWP uptime stats, Page Speed, backups, Wordfence, TLS and domain expiry.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observation-sources.php';

$os_now = 1765296000;

rw_test( 'P3-02b MainWP hourly checks become seconds in proportion', array( 'up' => 3300, 'down' => 300, 'unknown' => 0, 'unmonitored' => 0 ) === RW_Maint_Observation_Sources::stat_hour( 11, 1 ) );
rw_test( 'P3-02b an hour MainWP did not check is unknown, not up', array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 ) === RW_Maint_Observation_Sources::stat_hour( 0, 0 ) && 3600 === RW_Maint_Observation_Sources::stat_hour( '5', null )['up'] );

$os_ps = RW_Maint_Observation_Sources::pagespeed_observations( array( 'bad_api_key' => 0, 'mobile_last_checked' => $os_now - 100, 'desktop_last_checked' => 0, 'score_mobile' => 72, 'score_desktop' => 0 ) );
rw_test( 'P3-02b Page Speed scores are recorded with their check time, and unchecked strategies are skipped', 1 === count( $os_ps ) && 'pagespeed_mobile' === $os_ps[0]['kind'] && 72.0 === $os_ps[0]['value'] && $os_now - 100 === $os_ps[0]['observed_at'] );
$os_ps = RW_Maint_Observation_Sources::pagespeed_observations( array( 'bad_api_key' => 1, 'mobile_last_checked' => $os_now, 'desktop_last_checked' => $os_now, 'score_mobile' => 0, 'score_desktop' => 0 ) );
rw_test( 'P3-02b a rejected PageSpeed key gives unknown, not a score of 0', 2 === count( $os_ps ) && 'unknown' === $os_ps[0]['state'] && null === $os_ps[0]['value'] );

rw_test( 'P3-02b certificate states: ok, expiring under 14 days, expired, unknown', 'ok' === RW_Maint_Observation_Sources::tls_state( $os_now + 40 * 86400, $os_now )['state'] && 'expiring' === RW_Maint_Observation_Sources::tls_state( $os_now + 5 * 86400, $os_now )['state'] && 'expired' === RW_Maint_Observation_Sources::tls_state( $os_now - 60, $os_now )['state'] && 'unknown' === RW_Maint_Observation_Sources::tls_state( null, $os_now )['state'] );
rw_test( 'P3-02b certificate days left are recorded', 40.0 === RW_Maint_Observation_Sources::tls_state( $os_now + 40 * 86400, $os_now )['days'] );
rw_test( 'P3-02b domain states: expiring under 30 days', 'expiring' === RW_Maint_Observation_Sources::domain_state( $os_now + 20 * 86400, $os_now )['state'] && 'ok' === RW_Maint_Observation_Sources::domain_state( $os_now + 200 * 86400, $os_now )['state'] && 'unknown' === RW_Maint_Observation_Sources::domain_state( null, $os_now )['state'] );

rw_test( 'P3-02b RDAP names for .co.za never ask about the bare suffix', array( 'shop.example.co.za', 'example.co.za' ) === RW_Maint_Observation_Sources::rdap_candidates( 'www.shop.example.co.za' ) );
rw_test( 'P3-02b RDAP names for .com', array( 'shop.example.com', 'example.com' ) === RW_Maint_Observation_Sources::rdap_candidates( 'shop.example.com' ) && array( 'example.com' ) === RW_Maint_Observation_Sources::rdap_candidates( 'www.example.com' ) );
rw_test( 'P3-02b no RDAP lookup for IP addresses or single labels', array() === RW_Maint_Observation_Sources::rdap_candidates( '203.0.113.5' ) && array() === RW_Maint_Observation_Sources::rdap_candidates( 'localhost' ) );
rw_test( 'P3-02b RDAP expiry is read from the expiration event', strtotime( '2027-03-01T00:00:00Z' ) === RW_Maint_Observation_Sources::rdap_expiry( array( 'events' => array( array( 'eventAction' => 'registration', 'eventDate' => '2015-01-01T00:00:00Z' ), array( 'eventAction' => 'expiration', 'eventDate' => '2027-03-01T00:00:00Z' ) ) ) ) && null === RW_Maint_Observation_Sources::rdap_expiry( array( 'events' => array() ) ) && null === RW_Maint_Observation_Sources::rdap_expiry( 'x' ) );

$os_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observation-sources.php' );
rw_test( 'P3-02b only allow-listed MainWP tables are read', false !== strpos( $os_src, "array( 'monitors', 'monitor_stat_hourly', 'pagespeed', 'updraftplus', 'wordfence', 'wp_backup_run_history' )" ) );
rw_test( 'P3-02b certificate checks read expiry even of an invalid certificate, from maint only', false !== strpos( $os_src, "'verify_peer'       => false" ) && false !== strpos( $os_src, "'capture_peer_cert' => true" ) );
$os_ob = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observations.php' );
rw_test( "P3-02b MainWP's hourly stats are preferred over our samples", array( 'up' => 10, 'down' => 0, 'unknown' => 3590, 'unmonitored' => 0 ) === RW_Maint_Observations::preferred_hour( array( 'uptime' => array( 'up' => 3600, 'down' => 0, 'unknown' => 0, 'unmonitored' => 0 ), 'uptime_mainwp' => array( 'up' => 10, 'down' => 0, 'unknown' => 3590, 'unmonitored' => 0 ) ) ) );
$os_db = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
rw_test( 'P3-02b observations carry a number (DB 1.6+)', 1 === preg_match( "/const DB_VERSION = '1\\.([6-9]|[1-9][0-9])';/", $os_db ) && false !== strpos( $os_db, 'value_num DECIMAL(10,2) DEFAULT NULL' ) );
