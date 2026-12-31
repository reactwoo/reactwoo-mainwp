<?php
/**
 * Sequential portal schema upgrade (MainWP #90 QA): a site already on the
 * #89 schema (DB 1.10) must get the Security Core outbox and
 * rw_security_runs.submission_result without a manual version reset.
 *
 * Runs in its own process (it defines dbDelta). Usage: php tests/portal-db-upgrade.php
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "CLI only\n" );
	exit( 1 );
}

$root = sys_get_temp_dir() . '/rw-portal-db-upgrade';
if ( ! is_dir( $root . '/wp-admin/includes' ) ) {
	mkdir( $root . '/wp-admin/includes', 0777, true );
}
file_put_contents(
	$root . '/wp-admin/includes/upgrade.php',
	"<?php\nif ( ! function_exists( 'dbDelta' ) ) {\n\tfunction dbDelta( \$sql ) {\n\t\t\$GLOBALS['rw_delta_sql'][] = \$sql;\n\t}\n}\n"
);
define( 'ABSPATH', $root . '/' );

$GLOBALS['rw_options']   = array();
$GLOBALS['rw_delta_sql'] = array();
function get_option( $k, $d = false ) {
	return array_key_exists( $k, $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'][ $k ] : $d;
}
function update_option( $k, $v ) {
	$GLOBALS['rw_options'][ $k ] = $v;
	return true;
}
$GLOBALS['rw_did']   = array( 'wp_loaded' => 1 );
$GLOBALS['rw_hooks'] = array();
function did_action( $h ) {
	return isset( $GLOBALS['rw_did'][ $h ] ) ? $GLOBALS['rw_did'][ $h ] : 0;
}
function has_action( $h, $cb ) {
	return in_array( $cb, isset( $GLOBALS['rw_hooks'][ $h ] ) ? $GLOBALS['rw_hooks'][ $h ] : array(), true ) ? 0 : false;
}
function add_action( $h, $cb ) {
	$GLOBALS['rw_hooks'][ $h ][] = $cb;
	return true;
}
function delete_option( $k ) {
	unset( $GLOBALS['rw_options'][ $k ] );
	return true;
}

final class RW_Upgrade_Wpdb {
	public $prefix  = 'wp_';
	public $queries = array();
	public function get_charset_collate() {
		return 'DEFAULT CHARSET=utf8mb4';
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		return 0;
	}
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}
	public $tables = array();
	public function get_var( $sql ) {
		foreach ( $this->tables as $t ) {
			if ( "SHOW TABLES LIKE '{$t}'" === $sql ) {
				return $t;
			}
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new RW_Upgrade_Wpdb();

require dirname( __DIR__ ) . '/reactwoo-support-portal/includes/class-rw-db.php';

$failures = 0;
function rw_upgrade_test( $name, $ok ) {
	global $failures;
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'DBU ' . $name . "\n";
	if ( ! $ok ) {
		++$failures;
	}
}
$delta = static function () {
	return implode( "\n", $GLOBALS['rw_delta_sql'] );
};

// A site on the #89 schema.
$GLOBALS['rw_options']['rw_portal_db_version'] = '1.10';
RW_DB::maybe_upgrade();
$sql = $delta();
rw_upgrade_test( 'the portal schema version is past 1.10', version_compare( RW_DB::DB_VERSION, '1.10', '>' ) );
rw_upgrade_test( 'upgrading from 1.10 creates the Security Core outbox', false !== strpos( $sql, 'CREATE TABLE wp_rw_security_outbox' ) && false !== strpos( $sql, 'UNIQUE KEY run_id (run_id)' ) );
rw_upgrade_test( 'upgrading from 1.10 adds submission_result and received_at to the runs table', 1 === preg_match( '/CREATE TABLE wp_rw_security_runs \([^;]*submission_result TEXT DEFAULT NULL/s', $sql ) && 1 === preg_match( '/CREATE TABLE wp_rw_security_runs \([^;]*received_at DATETIME DEFAULT NULL/s', $sql ) );
rw_upgrade_test( 'the new version is recorded', RW_DB::DB_VERSION === get_option( 'rw_portal_db_version' ) );

// A site on 1.11 (#90) still gets the later tables when the version moves on.
if ( version_compare( RW_DB::DB_VERSION, '1.11', '>' ) ) {
	$GLOBALS['rw_delta_sql']                       = array();
	$GLOBALS['rw_options']['rw_portal_db_version'] = '1.11';
	RW_DB::maybe_upgrade();
	rw_upgrade_test( 'upgrading from 1.11 creates the support reservations table and ledger column', false !== strpos( $delta(), 'CREATE TABLE wp_rw_support_reservations' ) && 1 === preg_match( '/CREATE TABLE wp_rw_support_ledger \([^;]*reservation_id/s', $delta() ) && RW_DB::DB_VERSION === get_option( 'rw_portal_db_version' ) );
}

if ( version_compare( RW_DB::DB_VERSION, '1.13', '>' ) ) {
	$GLOBALS['rw_delta_sql']                       = array();
	$GLOBALS['rw_options']['rw_portal_db_version'] = '1.13';
	$GLOBALS['rw_options']['rw_site_authority_degraded'] = '2026-12-30T00:00:00+00:00';
	RW_DB::maybe_upgrade();
	rw_upgrade_test( 'upgrading from 1.13 creates the site authority table', 1 === preg_match( '/CREATE TABLE wp_rw_site_authority \([^;]*epoch BIGINT\(20\) UNSIGNED NOT NULL DEFAULT 1[^;]*PRIMARY KEY  \(site_id\)/s', $delta() ) && RW_DB::DB_VERSION === get_option( 'rw_portal_db_version' ) );
	rw_upgrade_test( 'it also creates the writer-owned transitions table, both InnoDB', 1 === preg_match( '/CREATE TABLE wp_rw_site_authority_transitions \([^;]*token CHAR\(32\) NOT NULL[^;]*PRIMARY KEY  \(token\)[^;]*\) ENGINE=InnoDB/s', $delta() ) && 1 === preg_match( '/CREATE TABLE wp_rw_site_authority \([^;]*credential_generation CHAR\(32\)[^;]*issued BIGINT[^;]*\) ENGINE=InnoDB/s', $delta() ) );
	rw_upgrade_test( 'the migration never clears a degraded flag and provisions nothing (only provision() does)', '2026-12-30T00:00:00+00:00' === get_option( 'rw_site_authority_degraded' ) && false === strpos( $delta(), 'INSERT' ) );
}

// QA #110 M110-1: with fenced writers on and the shared authority store
// present, an upgrade never runs without a usable publisher.
if ( ! class_exists( 'RW_Site_Authority' ) ) {
	final class RW_Site_Authority {
		public static $on = false;
		public static function fenced_writers() {
			return self::$on;
		}
	}
}
RW_Site_Authority::$on                         = true;
$GLOBALS['wpdb']->tables                       = array( 'wp_rwf_sec_authority_portal' );
$GLOBALS['rw_delta_sql']                       = array();
$GLOBALS['rw_options']['rw_portal_db_version'] = '1.13';
RW_DB::maybe_upgrade();
rw_upgrade_test( 'M110-1 switch on, store present, publisher class not loaded: the upgrade waits (no DDL, version unchanged, marker set)', array() === $GLOBALS['rw_delta_sql'] && '1.13' === get_option( 'rw_portal_db_version' ) && RW_DB::DB_VERSION === get_option( 'rw_portal_db_upgrade_deferred' ) );
final class RW_Authority_Publisher {
	public static $conn = null;
	public static $ran  = 0;
	public static function connection() {
		return self::$conn;
	}
	public static function maintenance( $reason, callable $work ) {
		++self::$ran;
		$work();
		return true;
	}
}
RW_DB::maybe_upgrade();
rw_upgrade_test( 'M110-1 publisher loaded but without a verified connection: still waits', array() === $GLOBALS['rw_delta_sql'] && '1.13' === get_option( 'rw_portal_db_version' ) );
RW_Authority_Publisher::$conn = new stdClass();
$GLOBALS['rw_did']            = array(); // Boot: plugins_loaded, before wp_loaded.
RW_DB::maybe_upgrade();
RW_DB::maybe_upgrade(); // A second boot-time call registers nothing twice.
rw_upgrade_test( 'M110-3 at plugins_loaded the windowed upgrade waits for wp_loaded (WooCommerce Subscriptions not initialised yet)', 0 === RW_Authority_Publisher::$ran && array() === $GLOBALS['rw_delta_sql'] && '1.13' === get_option( 'rw_portal_db_version' ) && array( array( 'RW_DB', 'maybe_upgrade' ) ) === $GLOBALS['rw_hooks']['wp_loaded'] );
$GLOBALS['rw_did'] = array( 'wp_loaded' => 1 );
call_user_func( $GLOBALS['rw_hooks']['wp_loaded'][0] );
rw_upgrade_test( 'M110-1 with a usable publisher the upgrade runs inside a maintenance window and clears the marker', 1 === RW_Authority_Publisher::$ran && array() !== $GLOBALS['rw_delta_sql'] && RW_DB::DB_VERSION === get_option( 'rw_portal_db_version' ) && false === get_option( 'rw_portal_db_upgrade_deferred' ) );
RW_Authority_Publisher::$conn                  = null;
$GLOBALS['wpdb']->tables                       = array();
$GLOBALS['rw_delta_sql']                       = array();
$GLOBALS['rw_options']['rw_portal_db_version'] = '1.13';
RW_DB::maybe_upgrade();
rw_upgrade_test( 'M110-1 switch on but no authority store: nothing to fence, the upgrade runs normally', array() !== $GLOBALS['rw_delta_sql'] && RW_DB::DB_VERSION === get_option( 'rw_portal_db_version' ) );
RW_Site_Authority::$on = false;

// Once upgraded, nothing runs again.
$GLOBALS['rw_delta_sql'] = array();
RW_DB::maybe_upgrade();
rw_upgrade_test( 'an upgraded site does not run dbDelta again', array() === $GLOBALS['rw_delta_sql'] );

if ( $failures > 0 ) {
	echo $failures . " failed\n";
	exit( 1 );
}
echo "Portal DB upgrade tests passed\n";
