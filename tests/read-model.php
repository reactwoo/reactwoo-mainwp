<?php
/**
 * P2-07: read model summary (freshness, never a false "healthy").
 */

foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $rm_c => $rm_v ) {
	if ( ! defined( $rm_c ) ) {
		define( $rm_c, $rm_v );
	}
}
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-read-model.php';

$rm_now  = 1765300000; // 2025-12-09 17:06 UTC.
$rm_iso  = static function ( $t ) { return gmdate( 'Y-m-d\TH:i:s\Z', $t ); };
$rm_snap = static function ( array $over = array() ) use ( $rm_now, $rm_iso ) {
	return array_replace_recursive(
		array(
			'portal_site_id' => 601,
			'core'           => array( 'wordpress_version' => '6.9', 'update_available' => true, 'new_version' => '6.9.1' ),
			'plugins'        => array( 'pending_count' => 3, 'pending' => array() ),
			'themes'         => array( 'pending_count' => 0, 'pending' => array() ),
			'php_version'    => '8.2.12',
			'security'       => array( 'issues_count' => 1 ),
			'last_sync_at'   => $rm_iso( $rm_now - 1800 ),
			'uptime'         => array( 'monitored' => true, 'status' => 'up', 'checked_at' => $rm_iso( $rm_now - 300 ) ),
			'backups'        => array( 'last' => array( 'time' => $rm_iso( $rm_now - 2 * 86400 ), 'status' => 'success' ) ),
		),
		$over
	);
};
$rm_src = array( 'website' => array( 'plugin_upgrades' => '[]' ), 'sync' => array( 'version' => '6.4' ) );

$rm = RW_Maint_Read_Model::summarise( $rm_snap(), $rm_src, $rm_now );
rw_contract_sample( 'read-model.v1', 'fresh', $rm );
rw_test( 'P2-07 a recent sync is fresh, with its source time', 'fresh' === $rm['freshness'] && $rm_iso( $rm_now - 1800 ) === $rm['source_synced_at'] && $rm_iso( $rm_now ) === $rm['fetched_at'] && 'maint.read-model/v1' === $rm['schema'] );
rw_test( 'P2-07 fresh data reports updates, versions, uptime, backups and security', true === $rm['updates']['core'] && 3 === $rm['updates']['plugins'] && 0 === $rm['updates']['themes'] && '6.9' === $rm['versions']['wordpress'] && '8.2.12' === $rm['versions']['php'] && '6.4' === $rm['versions']['child'] && 'up' === $rm['uptime']['status'] && false === $rm['backups']['overdue'] && 'success' === $rm['backups']['last_status'] && 1 === $rm['security']['issues'] );

$rm_stale = RW_Maint_Read_Model::summarise( $rm_snap( array( 'last_sync_at' => $rm_iso( $rm_now - 7 * 3600 ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 a sync over 6 hours old is stale and its update and security counts are unknown', 'stale' === $rm_stale['freshness'] && null === $rm_stale['updates']['core'] && null === $rm_stale['updates']['plugins'] && null === $rm_stale['security']['issues'] );

$rm_old = RW_Maint_Read_Model::summarise( $rm_snap( array( 'last_sync_at' => $rm_iso( $rm_now - 3 * 86400 ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 a sync over 2 days old is unknown', 'unknown' === $rm_old['freshness'] );

$rm_none = RW_Maint_Read_Model::summarise( $rm_snap( array( 'last_sync_at' => null ) ), array( 'website' => array(), 'sync' => array() ), $rm_now );
rw_test( 'P2-07 a site MainWP has no record of is unknown, never healthy', 'unknown' === $rm_none['freshness'] && null === $rm_none['source_synced_at'] && null === $rm_none['updates']['plugins'] && null === $rm_none['versions']['child'] );

$rm_up_old = RW_Maint_Read_Model::summarise( $rm_snap( array( 'uptime' => array( 'checked_at' => $rm_iso( $rm_now - 8 * 3600 ) ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 an old "up" check is not reported as up', null === $rm_up_old['uptime']['status'] && true === $rm_up_old['uptime']['monitored'] );
$rm_down = RW_Maint_Read_Model::summarise( $rm_snap( array( 'uptime' => array( 'status' => 'down', 'checked_at' => $rm_iso( $rm_now - 8 * 3600 ) ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 a "down" check is kept even when old', 'down' === $rm_down['uptime']['status'] );

$rm_bk_old = RW_Maint_Read_Model::summarise( $rm_snap( array( 'backups' => array( 'last' => array( 'time' => $rm_iso( $rm_now - 9 * 86400 ) ) ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 a backup over 8 days old is overdue', true === $rm_bk_old['backups']['overdue'] );
$rm_bk_none = RW_Maint_Read_Model::summarise( $rm_snap( array( 'backups' => array( 'last' => array( 'time' => null, 'status' => null ) ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 no backup record is unknown, not fine', null === $rm_bk_none['backups']['overdue'] && null === $rm_bk_none['backups']['last_at'] );

$rm_later = RW_Maint_Read_Model::summarise( $rm_snap(), $rm_src, $rm_now + 600 );
rw_test( 'P2-07 the change hash ignores the fetch time', $rm['hash'] === $rm_later['hash'] && $rm['fetched_at'] !== $rm_later['fetched_at'] );
$rm_changed = RW_Maint_Read_Model::summarise( $rm_snap( array( 'plugins' => array( 'pending_count' => 4 ) ) ), $rm_src, $rm_now );
rw_test( 'P2-07 a real change changes the hash', $rm['hash'] !== $rm_changed['hash'] );

$rm_code = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-read-model.php' );
preg_match_all( '/\$wpdb->(replace|delete|insert|update|query)\(/', $rm_code, $rm_m );
rw_test( 'P2-07 the adapter never writes to MainWP (only its own table)', false === strpos( $rm_code, 'fetch_url_authed' ) && array( 'delete', 'replace' ) === array_values( array_unique( $rm_m[1] ) ) );
$rm_db = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
rw_test( 'P2-07 the read model has its own table (DB 1.4+)', 1 === preg_match( "/const DB_VERSION = '1\\.[4-9]';/", $rm_db ) && false !== strpos( $rm_db, 'dbDelta( $model_sql );' ) && false !== strpos( $rm_db, 'PRIMARY KEY  (portal_site_id)' ) );
$rm_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php' );
rw_test( 'P2-07 the signed status answer includes the read model', false !== strpos( $rm_rest, "\$snapshot['read_model'] = class_exists( 'RW_Maint_Read_Model' ) ? RW_Maint_Read_Model::get( (int) \$portal_site_id ) : null;" ) );
$rm_br = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-bridge.php' );
rw_test( 'P2-07 the poll is registered, and a purged site is forgotten', false !== strpos( $rm_br, 'RW_Maint_Read_Model::register();' ) && false !== strpos( $rm_code, "add_action( 'rw_maint_before_purge', array( __CLASS__, 'forget' ), 20, 1 );" ) );
