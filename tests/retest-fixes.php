<?php
/**
 * P1-13 retest: first enrol blocked by abandoned attempts; plugin folders left
 * after uninstall; connection state after disconnect.
 */

// ---- 1. Abandoned first-enrol attempts do not use the plan's website slot ----
$rt_rows = array(
	(object) array( 'id' => 1, 'user_id' => 12, 'status' => 'pending', 'connected_at' => null, 'site_url' => 'https://connect-e2e-1.example.com' ),   // timed out earlier
	(object) array( 'id' => 2, 'user_id' => 12, 'status' => 'disconnected', 'connected_at' => '2026-12-06 10:00:00', 'site_url' => 'https://old.example.com' ),
	(object) array( 'id' => 3, 'user_id' => 12, 'status' => 'pending', 'connected_at' => null, 'site_url' => 'https://in-progress.example.com' ), // customer is on the authorise screen
);
$rt_split = RW_Connection_Orchestrator::slot_split( $rt_rows, array( 3 ) );
rw_test( 'a never-connected site with no setup in progress does not use the website slot', array( 1 ) === array_map( static function ( $r ) { return (int) $r->id; }, $rt_split['abandoned'] ) );
rw_test( 'a setup in progress does use it, and a disconnected site never does', array( 3 ) === array_map( static function ( $r ) { return (int) $r->id; }, $rt_split['holding'] ) );
$rt_live = RW_Connection_Orchestrator::slot_split( array( (object) array( 'id' => 4, 'status' => 'connected', 'connected_at' => null ), (object) array( 'id' => 5, 'status' => 'suspended', 'connected_at' => '2026-11-01 00:00:00' ), (object) array( 'id' => 6, 'status' => 'pending', 'connected_at' => '2026-11-01 00:00:00' ) ), array() );
rw_test( 'connected, paused and once-connected sites always use the slot', 3 === count( $rt_live['holding'] ) && array() === $rt_live['abandoned'] );
$rt_limit = array( 'is_maintenance' => true, 'site_limit' => 1 );
rw_test( 'so a one-site plan with only a failed earlier attempt can connect a new address', true === RW_Maintenance_Entitlements::allows_another_site( $rt_limit, count( RW_Connection_Orchestrator::slot_split( array( $rt_rows[0], $rt_rows[1] ), array() )['holding'] ) ) );
rw_test( 'but not while another setup is still in progress', is_wp_error( RW_Maintenance_Entitlements::allows_another_site( $rt_limit, count( $rt_split['holding'] ) ) ) );

$rt_src   = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-connection-orchestrator.php' );
$rt_start = substr( $rt_src, strpos( $rt_src, 'public static function start(' ), 5000 );
rw_test( 'starting a first enrol counts slots with the abandoned rows set aside', false !== strpos( $rt_start, 'RW_Sites::slot_split_for_subscription( $subscription_id )' ) && false !== strpos( $rt_start, "count( \$split['holding'] )" ) );
rw_test( 'it reuses an abandoned row for the same address instead of adding a second one', false !== strpos( $rt_start, "RW_Site_Url::same_site( \$row->site_url, \$canonical )" ) && strpos( $rt_start, '$site = $row;' ) < strpos( $rt_start, 'self::create_site_row(' ) );
rw_test( 'it retires other abandoned rows as superseded, and audits a refusal', false !== strpos( $rt_start, "'connection_error_code' => 'superseded'" ) && false !== strpos( $rt_start, "'maintenance_connect_refused'" ) );
$rt_sites = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-sites.php' );
rw_test( 'every caller that counts sites gets the slot count', false !== strpos( $rt_sites, "return count( \$split['holding'] );" ) && false === strpos( $rt_sites, "status != %s\",\n\t\t\t\t\$subscription_id,\n\t\t\t\t'disconnected'" ) );
$rt_acc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
rw_test( 'the account page never shows a superseded attempt as the customer\'s website', false !== strpos( $rt_acc, "'superseded' !== \$site->connection_error_code" ) );

// ---- 2. Uninstall removes the plugin folders even without WP_Filesystem ----
$rt_base = sys_get_temp_dir() . '/rw-uninstall-' . getmypid();
$rt_out  = sys_get_temp_dir() . '/rw-uninstall-outside-' . getmypid();
@mkdir( $rt_base . '/mainwp-child/includes', 0777, true );
@mkdir( $rt_base . '/mainwp-child-reports', 0777, true );
@mkdir( $rt_base . '/akismet', 0777, true );
@mkdir( $rt_out, 0777, true );
file_put_contents( $rt_base . '/mainwp-child/mainwp-child.php', '<?php' );
file_put_contents( $rt_base . '/mainwp-child/includes/a.php', '<?php' );
file_put_contents( $rt_base . '/mainwp-child-reports/mainwp-child-reports.php', '<?php' );
file_put_contents( $rt_base . '/akismet/akismet.php', '<?php' );
file_put_contents( $rt_out . '/keep.txt', 'keep' );
@symlink( $rt_out, $rt_base . '/mainwp-child/includes/link-out' );
if ( ! function_exists( 'rw_connector_uninstall_remove_plugin_dir' ) ) {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'x' );
	}
	$rt_o = $GLOBALS['rw_options'];
	include __DIR__ . '/../reactwoo-support-connector/uninstall.php';
	$GLOBALS['rw_options'] = $rt_o;
}
$rt_a = rw_connector_uninstall_remove_plugin_dir( $rt_base, 'mainwp-child' );
$rt_b = rw_connector_uninstall_remove_plugin_dir( $rt_base, 'mainwp-child-reports' );
rw_test( 'the leftover plugin folders are deleted', $rt_a && $rt_b && ! file_exists( $rt_base . '/mainwp-child' ) && ! file_exists( $rt_base . '/mainwp-child-reports' ) );
rw_test( 'links inside them are removed, not followed', 'keep' === @file_get_contents( $rt_out . '/keep.txt' ) );
rw_test( 'other plugins are never touched', false === rw_connector_uninstall_remove_plugin_dir( $rt_base, 'akismet' ) && file_exists( $rt_base . '/akismet/akismet.php' ) && false === rw_connector_uninstall_remove_plugin_dir( $rt_base, '../akismet' ) );
@symlink( $rt_out, $rt_base . '/mainwp-child' );
rw_test( 'a plugin folder that is itself a link is left alone', false === rw_connector_uninstall_remove_plugin_dir( $rt_base, 'mainwp-child' ) && 'keep' === @file_get_contents( $rt_out . '/keep.txt' ) );
@unlink( $rt_base . '/mainwp-child' );
@unlink( $rt_base . '/akismet/akismet.php' );
@rmdir( $rt_base . '/akismet' );
@rmdir( $rt_base );
@unlink( $rt_out . '/keep.txt' );
@rmdir( $rt_out );
$rt_un = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/uninstall.php' );
rw_test( 'uninstall falls back to removing each recorded folder after delete_plugins()', strpos( $rt_un, 'rw_connector_uninstall_remove_plugin_dir( WP_PLUGIN_DIR, dirname( $rw_file ) )' ) > strpos( $rt_un, 'delete_plugins( $rw_ours );' ) );

// ---- 3. Disconnect sets status and connection state together ----
$rt_dis = substr( $rt_acc, strpos( $rt_acc, 'private static function handle_disconnect_site' ), 900 );
rw_test( 'disconnect sets the connection state as well as the status', false !== strpos( $rt_dis, "'status'           => 'disconnected'" ) && false !== strpos( $rt_dis, "'connection_state' => RW_Connection_State::NOT_STARTED" ) );

// ---- G3-2: reconnecting a site that already holds a slot needs no free slot ----
rw_test( 'G3-2 was_live: connected, paused, error or once-connected sites were live; pending and disconnected were not', RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'connected', 'connected_at' => null ) ) && RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'suspended' ) ) && RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'error' ) ) && RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'pending', 'connected_at' => '2026-11-01 00:00:00' ) ) && ! RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'pending', 'connected_at' => null ) ) && ! RW_Connection_Orchestrator::was_live( (object) array( 'status' => 'disconnected', 'connected_at' => '2026-11-01 00:00:00' ) ) && ! RW_Connection_Orchestrator::was_live( null ) );
rw_test( 'G3-2 slot_split still counts the same rows as holding (was_live + setup in progress)', array( 3 ) === array_map( static function ( $r ) { return (int) $r->id; }, RW_Connection_Orchestrator::slot_split( $rt_rows, array( 3 ) )['holding'] ) && 3 === count( RW_Connection_Orchestrator::slot_split( array( (object) array( 'id' => 4, 'status' => 'connected', 'connected_at' => null ), (object) array( 'id' => 5, 'status' => 'suspended', 'connected_at' => '2026-11-01 00:00:00' ), (object) array( 'id' => 6, 'status' => 'pending', 'connected_at' => '2026-11-01 00:00:00' ) ), array() )['holding'] ) );
$g32_start = substr( $rt_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-connection-orchestrator.php' ), strpos( $rt_src, 'public static function start(' ), 6000 );
$g32_hold  = strpos( $g32_start, "foreach ( \$split['holding'] as \$row )" );
rw_test( 'G3-2 start: the same address as a site already holding a slot is reused before the limit is checked', false !== $g32_hold && $g32_hold < strpos( $g32_start, 'RW_Maintenance_Entitlements::allows_another_site(' ) && $g32_hold < strpos( $g32_start, "foreach ( \$site ? array() : \$split['abandoned'] as \$row )" ) );
rw_test( 'G3-2 start: a reused live site keeps its saved details', false !== strpos( $g32_start, "if ( ! self::was_live( \$site ) ) {\n\t\t\t\tself::apply_site_details( \$site, \$details );" ) );
$g32_fin = substr( $rt_src, strpos( $rt_src, 'private static function finish_authorisation(' ), 3000 );
rw_test( 'G3-2 finish: a site that was already live is not refused for the plan\'s site limit; a new one still is', false !== strpos( $g32_fin, '$allowed = self::was_live( $site ) ? true : RW_Maintenance_Entitlements::allows_another_site(' ) && false !== strpos( $g32_fin, 'RW_Sites::count_other_sites_for_subscription(' ) );
$g32_lim = array( 'is_maintenance' => true, 'site_limit' => 1 );
rw_test( 'G3-2 a new address on a plan already over its limit is still refused', is_wp_error( RW_Maintenance_Entitlements::allows_another_site( $g32_lim, 3 ) ) );
