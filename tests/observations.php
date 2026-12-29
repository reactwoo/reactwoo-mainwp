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

// G3-3: live backup status must not fall back to "unknown" when the hourly
// refresh records MainWP's unknown after UpdraftPlus reported the same backup ok.
$ob_ok   = array( 'state' => 'ok', 'source' => 'updraftplus', 'observed_at' => '2026-12-27 07:46:58', 'recorded_at' => '2026-12-27 07:50:00' );
$ob_unk  = array( 'state' => 'unknown', 'source' => 'mainwp_backup', 'observed_at' => '2026-12-27 07:46:58', 'recorded_at' => '2026-12-27 08:00:12' );
rw_test( 'G3-3 an unknown row for the same backup gives way to the ok result', $ob_ok === RW_Maint_Observations::pick_backup_row( array( $ob_unk, $ob_ok ) ) );
$ob_fail = array( 'state' => 'failed', 'source' => 'mainwp_native_backup', 'observed_at' => '2026-12-27 07:46:58', 'recorded_at' => '2026-12-27 07:55:00' );
rw_test( 'G3-3 a failed result for the same backup is shown too, not hidden by unknown', $ob_fail === RW_Maint_Observations::pick_backup_row( array( $ob_unk, $ob_fail, $ob_ok ) ) );
$ob_newer_unk = array_merge( $ob_unk, array( 'observed_at' => '2026-12-28 07:00:00' ) );
rw_test( 'G3-3 an ok result for an older backup does not hide unknown about a newer backup', $ob_newer_unk === RW_Maint_Observations::pick_backup_row( array( $ob_newer_unk, $ob_ok ) ) );
$ob_newer_ok = array_merge( $ob_ok, array( 'observed_at' => '2026-12-28 07:00:00', 'recorded_at' => '2026-12-28 07:05:00' ) );
rw_test( 'G3-3 the newest definite row is used when it is not unknown', $ob_newer_ok === RW_Maint_Observations::pick_backup_row( array( $ob_newer_ok, $ob_unk, $ob_ok ) ) );
rw_test( 'G3-3 a newest failed row is never overridden', $ob_fail === RW_Maint_Observations::pick_backup_row( array( $ob_fail, $ob_ok ) ) );
rw_test( 'G3-3 with no definite row, unknown stays unknown; with no rows, nothing', $ob_unk === RW_Maint_Observations::pick_backup_row( array( $ob_unk ) ) && null === RW_Maint_Observations::pick_backup_row( array() ) );
rw_test( 'G3-3 a definite row without a backup time does not override unknown', $ob_unk === RW_Maint_Observations::pick_backup_row( array( $ob_unk, array_merge( $ob_ok, array( 'observed_at' => null ) ) ) ) );
$ob_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-observations.php' );
rw_test( 'G3-3 live backup status reads recent rows and picks with pick_backup_row; other kinds still read the newest row', false !== strpos( $ob_src, "if ( 'backup' === \$kind ) {" ) && false !== strpos( $ob_src, 'self::pick_backup_row(' ) && false !== strpos( $ob_src, 'ORDER BY id DESC LIMIT %d", (int) $site_id, (string) $kind, self::BACKUP_LOOKBACK_ROWS' ) );
rw_test( 'G3-3 the refresh still records MainWP\'s backup view (history unchanged)', false !== strpos( $ob_src, "'mainwp_backup', (int) \$last_at, \$now );" ) );

// 5bn: Maintenance product detection asks for products carrying a plan key,
// not the 20 newest products (production's Maintenance products are older).
$ent_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-maintenance-entitlements.php' );
rw_test( '5bn maintenance_product_exists queries products by plan key (meta_query IN essential/standard/business) instead of scanning the newest 20', false !== strpos( $ent_src, "'key'     => RW_Maintenance_Plans::META_KEY," ) && false !== strpos( $ent_src, "'value'   => array( 'essential', 'standard', 'business' )," ) && false !== strpos( $ent_src, "'compare' => 'IN'," ) && false === strpos( $ent_src, "'limit'  => 20," ) );
if ( ! function_exists( 'get_posts' ) && ! function_exists( 'wc_get_products' ) ) {
	function wc_get_products( $args ) {
		return array();
	}
	function get_posts( $args ) {
		$GLOBALS['rw_test_get_posts_args'] = $args;
		return isset( $GLOBALS['rw_test_get_posts_ids'] ) ? $GLOBALS['rw_test_get_posts_ids'] : array();
	}
	require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-maintenance-plans.php';
	require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-maintenance-entitlements.php';
	$GLOBALS['rw_post_meta'][3654][ RW_Maintenance_Plans::META_KEY ] = 'essential';
	$GLOBALS['rw_test_get_posts_ids'] = array( 3654 );
	$ent_found = RW_Maintenance_Entitlements::maintenance_product_exists();
	$ent_args  = $GLOBALS['rw_test_get_posts_args'];
	$GLOBALS['rw_test_get_posts_ids'] = array();
	$ent_none = RW_Maintenance_Entitlements::maintenance_product_exists();
	rw_test( '5bn a Maintenance product anywhere in the catalog is found; none means false', true === $ent_found && false === $ent_none && 'product' === $ent_args['post_type'] && 'ids' === $ent_args['fields'] );
}
