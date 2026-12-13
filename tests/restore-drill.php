<?php
/**
 * P3-06: restore drill (hub side, S3 signing, and the drill agent's pure parts).
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-s3.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-restore-drill.php';
if ( ! defined( 'RW_DRILL_AGENT_NO_RUN' ) ) {
	define( 'RW_DRILL_AGENT_NO_RUN', true );
}
require_once __DIR__ . '/../reactwoo-drill-agent/run.php';

// SigV4: AWS's published presigned URL example.
$rd_url = RW_Maint_S3::presign_url( 'examplebucket.s3.amazonaws.com', '/test.txt', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 86400, strtotime( '2013-05-24T00:00:00Z' ), 'us-east-1' );
rw_test( 'P3-06 presigned links match the AWS Signature V4 reference example', false !== strpos( $rd_url, 'X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404' ) );
$rd_r2 = RW_Maint_S3::presign_get( str_repeat( 'a', 32 ) . '.r2.cloudflarestorage.com', 'rw-backup-prd-c58', 'site.com-s11/backup_x-db.gz', 'KEYID', 'secret', 3600, 1765296000 );
rw_test( 'P3-06 R2 links are path style, region auto, and expire in an hour', 0 === strpos( $rd_r2, 'https://' . str_repeat( 'a', 32 ) . '.r2.cloudflarestorage.com/rw-backup-prd-c58/site.com-s11/backup_x-db.gz?' ) && false !== strpos( $rd_r2, '%2Fauto%2Fs3%2Faws4_request' ) && false !== strpos( $rd_r2, 'X-Amz-Expires=3600' ) );

$rd_xml = '<?xml version="1.0"?><ListBucketResult><IsTruncated>true</IsTruncated><NextContinuationToken>abc</NextContinuationToken><Contents><Key>f/backup_1-db.gz</Key><Size>42</Size><LastModified>2026-12-12T17:25:39.000Z</LastModified></Contents></ListBucketResult>';
$rd_p   = RW_Maint_S3::parse_list( $rd_xml );
rw_test( 'P3-06 bucket listings are parsed, with paging', is_array( $rd_p ) && 'f/backup_1-db.gz' === $rd_p['objects'][0]['key'] && 42 === $rd_p['objects'][0]['size'] && 'abc' === $rd_p['next'] && null === RW_Maint_S3::parse_list( 'not xml' ) );

// Choosing the backup.
$rd_objs = array(
	array( 'key' => 'h-s11/backup_2026-12-10-0200_Site_aaaaaaaaaaaa-db.gz', 'size' => 10, 'modified' => 1 ),
	array( 'key' => 'h-s11/backup_2026-12-10-0200_Site_aaaaaaaaaaaa-plugins.zip', 'size' => 20, 'modified' => 1 ),
	array( 'key' => 'h-s11/backup_2026-12-12-1725_Site_bbbbbbbbbbbbb-db.gz', 'size' => 30, 'modified' => 2 ),
	array( 'key' => 'h-s11/backup_2026-12-12-1725_Site_bbbbbbbbbbbbb-uploads.zip', 'size' => 40, 'modified' => 2 ),
	array( 'key' => 'h-s11/backup_2026-12-12-1725_Site_bbbbbbbbbbbbb-uploads2.zip', 'size' => 41, 'modified' => 2 ),
	array( 'key' => 'h-s11/backup_2026-12-13-0200_Site_cccccccccccc-plugins.zip', 'size' => 50, 'modified' => 3 ),
	array( 'key' => 'h-s11/log.txt', 'size' => 1, 'modified' => 3 ),
);
$rd_set = RW_Maint_Restore_Drill::latest_set( $rd_objs );
rw_test( 'P3-06 the newest backup set with a database is chosen, with all its parts', is_array( $rd_set ) && '2026-12-12-1725' === $rd_set['stamp'] && 3 === count( $rd_set['files'] ) && false === $rd_set['encrypted'] );
rw_test( 'P3-06 a set without a database dump is never used', null === RW_Maint_Restore_Drill::latest_set( array( $rd_objs[5] ) ) );
$rd_enc = RW_Maint_Restore_Drill::latest_set( array( array( 'key' => 'x/backup_2026-12-12-1725_S_dddddddddddd-db.gz.crypt', 'size' => 1, 'modified' => 1 ) ) );
rw_test( 'P3-06 encrypted backups are recognised (and skipped with a reason)', is_array( $rd_enc ) && true === $rd_enc['encrypted'] );

// Signed requests and results.
$rd_sig = RW_Maint_Restore_Drill::signature( 's3cret', 'post', '/reactwoo-maint/v1/drill/next', '1765296000', 'abcdefabcdefabcd', '{}' );
rw_test( 'P3-06 drill requests are signed over method, route, time, nonce and body', hash_hmac( 'sha256', 'POST|/reactwoo-maint/v1/drill/next|1765296000|abcdefabcdefabcd|' . hash( 'sha256', '{}' ), 's3cret' ) === $rd_sig );
$rd_res = RW_Maint_Restore_Drill::clean_result( array( 'job_id' => 'drill-0123456789abcdef', 'status' => 'pass', 'mode' => 'full', 'checks' => array( 'home_page' => 1, 'bogus' => true ), 'reason' => '<b>x</b>', 'duration_s' => 99999999 ) );
rw_test( 'P3-06 results are cleaned: known checks only, bounded duration, plain-text reason', is_array( $rd_res ) && array( 'home_page' => true ) === $rd_res['checks'] && 86400 === $rd_res['duration_s'] && 'x' === $rd_res['reason'] );
rw_test( 'P3-06 malformed results are refused', null === RW_Maint_Restore_Drill::clean_result( array( 'job_id' => 'x', 'status' => 'pass' ) ) && null === RW_Maint_Restore_Drill::clean_result( array( 'job_id' => 'drill-0123456789abcdef', 'status' => 'great' ) ) );

$rd_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-restore-drill.php' );
rw_test( 'P3-06 the agent never receives a storage key, only expiring links', false === strpos( substr( $rd_src, strpos( $rd_src, 'private static function with_links' ), 1400 ), "'secret_access_key' =>" ) && false !== strpos( $rd_src, 'self::LINK_SECONDS' ) );
rw_test( 'P3-06 replayed or stale drill requests are refused', false !== strpos( $rd_src, 'rw_drill_replay' ) && false !== strpos( $rd_src, 'abs( time() - (int) $ts ) > self::SKEW' ) );
rw_test( 'P3-06 a failed drill raises a Flow incident', false !== strpos( $rd_src, 'RW_Maint_Events::restore_drill_failed(' ) );
$rd_hub = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php' );
rw_test( 'P3-06 the portal files restore_drill_failed as an incident', false !== strpos( $rd_hub, "'restore_drill_failed' => array( 'Restore test failed: %s'" ) );

// Drill agent pure parts.
rw_test( 'P3-06 the agent restores fully when it fits, else database only', 'full' === RW_Drill_Agent::choose_mode( array( array( 'size' => 100 * 1048576 ) ), 5000 * 1048576 ) && 'db_only' === RW_Drill_Agent::choose_mode( array( array( 'size' => 2000 * 1048576 ) ), 5000 * 1048576 ) );
rw_test( 'P3-06 the table prefix is read from the UpdraftPlus dump', 'wp7_' === RW_Drill_Agent::table_prefix( "# WordPress MySQL database backup\n# Table prefix: wp7_\n" ) && 'abc_' === RW_Drill_Agent::table_prefix( 'CREATE TABLE `abc_options` (' ) && 'wp_' === RW_Drill_Agent::table_prefix( '' ) );
rw_test( 'P3-06 the agent only writes backup file names it expects (no paths)', RW_Drill_Agent::safe_name( 'backup_2026-12-12-1725_Site_bbbbbbbbbbbbb-db.gz' ) && ! RW_Drill_Agent::safe_name( '../wp-config.php' ) && ! RW_Drill_Agent::safe_name( 'backup_../../x.zip' ) && ! RW_Drill_Agent::safe_name( 'evil.php' ) );
$rd_env = tempnam( sys_get_temp_dir(), 'rwenv' );
file_put_contents( $rd_env, "# comment\nexport DB_NAME=\"drill_db\"\nDB_USER='u'\nDB_PASSWORD=p=w\n" );
$rd_e = RW_Drill_Agent::read_env( $rd_env );
unlink( $rd_env );
rw_test( 'P3-06 credential files are read without exposing them on command lines', 'drill_db' === $rd_e['DB_NAME'] && 'u' === $rd_e['DB_USER'] && 'p=w' === $rd_e['DB_PASSWORD'] );
$rd_cfg = RW_Drill_Agent::wp_config( array( 'name' => 'd', 'user' => 'u', 'pass' => "p'x", 'host' => 'localhost' ), 'bad prefix;' );
rw_test( 'P3-06 the drill wp-config is silenced and safely quoted', false !== strpos( $rd_cfg, "define( 'DISABLE_WP_CRON', true );" ) && false !== strpos( $rd_cfg, "define( 'WP_HTTP_BLOCK_EXTERNAL', true );" ) && false !== strpos( $rd_cfg, "'p\\'x'" ) && false !== strpos( $rd_cfg, "\$table_prefix = 'wp_';" ) );
$rd_sil = (string) file_get_contents( __DIR__ . '/../reactwoo-drill-agent/rw-drill-silence.php' );
rw_test( 'P3-06 the silence plugin blocks mail, cron and outgoing requests', false !== strpos( $rd_sil, "add_filter( 'pre_wp_mail', '__return_false'" ) && false !== strpos( $rd_sil, "'pre_schedule_event'" ) && false !== strpos( $rd_sil, "'pre_http_request'" ) );
$rd_agent = (string) file_get_contents( __DIR__ . '/../reactwoo-drill-agent/run.php' );
rw_test( 'P3-06 the agent wipes after every drill, pass or fail', false !== strpos( $rd_agent, "\$checks['wiped'] = \$this->wipe();" ) );

// Staging findings (13 Dec): permalinks, cPanel files, and "nothing to restore".
rw_test( 'P3-06 the agent reaches maint with ?rest_route= (works with plain permalinks)', false !== strpos( $rd_agent, "'/?rest_route=' . rawurlencode( \$route )" ) && false === strpos( $rd_agent, "'/wp-json' . \$route" ) );
rw_test( "P3-06 the wipe keeps the account's own files", array( '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'cgi-bin', '.well-known' ) === RW_Drill_Agent::KEEP_IN_DOCROOT );
rw_test( 'P3-06 no offsite backup yet is "skipped" (no incident), not a failed drill', false !== strpos( $rd_src, "'reason' => 'No complete backup with a database in offsite storage yet.'" ) && 1 === substr_count( $rd_src, "'status' => 'fail'" ) );
$rd_now = 1765296000;
rw_test( 'P3-06 sites are due monthly; skipped sites are retried after a day', RW_Maint_Restore_Drill::is_due( null, $rd_now ) && ! RW_Maint_Restore_Drill::is_due( array( 'state' => 'pass', 'recorded_at' => $rd_now - 5 * 86400 ), $rd_now ) && RW_Maint_Restore_Drill::is_due( array( 'state' => 'fail', 'recorded_at' => $rd_now - 31 * 86400 ), $rd_now ) && RW_Maint_Restore_Drill::is_due( array( 'state' => 'skipped', 'recorded_at' => $rd_now - 2 * 86400 ), $rd_now ) && ! RW_Maint_Restore_Drill::is_due( array( 'state' => 'skipped', 'recorded_at' => $rd_now - 3600 ), $rd_now ) );
