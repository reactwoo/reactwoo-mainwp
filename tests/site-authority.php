<?php
/**
 * RW_Site_Authority (dormant): writer-advanced site epochs, a separate
 * portal pause epoch, epoch-and-fingerprint compare-and-swap, strict
 * binding and fail-closed reads. ChatGPT's QA gate list (MainWP #105).
 * Uses the entitlement fixtures from tests/entitlement.php.
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'RW_SECURITY_INSTALLATION_ID' ) ) {
	define( 'RW_SECURITY_INSTALLATION_ID', '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' );
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-authority.php';
// The harness already has an RW_Sites stub, so load the real writers under a test-only name.
if ( ! class_exists( 'RW_Test_Real_Sites' ) ) {
	eval( '?>' . str_replace( 'class RW_Sites {', 'class RW_Test_Real_Sites {', (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-sites.php' ) ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test only.
}

$sa2_file        = sys_get_temp_dir() . '/rw-authority-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$sa2_saved       = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_SQLite_Wpdb( $sa2_file );
$sa2_db          = $GLOBALS['wpdb'];
$sa2_t           = RW_DB::table( 'site_authority' );
$sa2_st          = RW_DB::table( 'managed_sites' );
$sa2_sec         = RW_DB::table( 'security_sites' );
$sa2_db->pdo->exec( "CREATE TABLE {$sa2_t} (site_id INTEGER PRIMARY KEY, epoch INTEGER NOT NULL DEFAULT 1, fingerprint VARCHAR(64) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL)" );
$sa2_db->pdo->exec( "CREATE TABLE {$sa2_st} (id INTEGER PRIMARY KEY, user_id INTEGER, subscription_id INTEGER, site_url VARCHAR(255), status VARCHAR(20), connection_state VARCHAR(20), connection_method VARCHAR(20), site_name VARCHAR(255), last_seen DATETIME, updated_at DATETIME)" );
$sa2_db->pdo->exec( "CREATE TABLE {$sa2_sec} (managed_site_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown')" );
$sa2_db->pdo->exec( "INSERT INTO {$sa2_st} (id, user_id, subscription_id, site_url, status) VALUES (81, 12, 900, 'https://shop.example.com', 'connected'), (82, 12, 900, 'https://shop.example.com/de', 'connected'), (83, 14, 901, 'https://other.example.com', 'connected')" );
$sa2_db->pdo->exec( "INSERT INTO {$sa2_sec} (managed_site_id, enabled) VALUES (81, 1), (82, 1), (83, 1)" );
foreach ( array( 81, 82, 83 ) as $sa2_id ) {
	update_option( RW_Site_Profile::option( $sa2_id ), array( 'profile' => array( 'capabilities' => array( array( 'id' => 'snapshot.create', 'version' => 1, 'state' => 'enabled' ) ) ) ) );
}
unset( $GLOBALS['rw_options'][ RW_Site_Authority::DEGRADED ] );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 0;
$GLOBALS['rw_options'][ RW_Site_Authority::CREDENTIAL ]   = str_repeat( 'a1', 16 );

$sa2_site   = static function ( $id = 81 ) use ( $sa2_db, $sa2_st ) {
	return (object) $sa2_db->get_row( "SELECT * FROM {$sa2_st} WHERE id = " . (int) $id, ARRAY_A );
};
$sa2_active = new RW_Test_Entitlement_Subscription( 'active', 'standard' );
$sa2_now    = 1800000000;
$sa2_cur    = static function ( $id = 81, $sub = null ) use ( $sa2_site, $sa2_active, $sa2_now ) {
	return RW_Site_Authority::current( $sa2_site( $id ), null === $sub ? $sa2_active : $sub, $sa2_now );
};
$sa2_stamp  = static function ( $snap ) {
	return array_intersect_key( $snap, array_flip( array( 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'credential_generation' ) ) );
};
$sa2_ok     = static function ( $stamp, $id = 81, $sub = null ) use ( $sa2_site, $sa2_active, $sa2_now ) {
	return RW_Site_Authority::is_current( $sa2_site( $id ), null === $sub ? $sa2_active : $sub, $stamp, $sa2_now );
};

// ---- The snapshot ----
$sa2_a = $sa2_cur();
// No contract sample yet: the security-authority/v1 schema is published once ChatGPT reconciles the contract.
rw_test( 'AUTH a site gets a connect.security-authority/v1 snapshot bound to installation, site, tenant, subscription, epochs and credential generation', is_array( $sa2_a ) && 'connect.security-authority/v1' === $sa2_a['schema'] && RW_SECURITY_INSTALLATION_ID === $sa2_a['installation_id'] && 81 === $sa2_a['portal_site_id'] && 12 === $sa2_a['tenant_id'] && 900 === $sa2_a['subscription_id'] && 1 === $sa2_a['site_epoch'] && 1 === $sa2_a['portal_epoch'] && false === $sa2_a['portal_paused'] && str_repeat( 'a1', 16 ) === $sa2_a['credential_generation'] && true === $sa2_a['writes_allowed'] && array() === $sa2_a['reasons'] );
rw_test( 'AUTH the snapshot carries no secret, host, URL or minutes', false === strpos( (string) wp_json_encode( $sa2_a ), 'example.com' ) && ! array_key_exists( 'site_url', $sa2_a ) && ! array_key_exists( 'allowances', $sa2_a ) );
rw_test( 'AUTH repeated reads are stable and the stamp passes', $sa2_a === $sa2_cur() && true === $sa2_ok( $sa2_stamp( $sa2_a ) ) );
rw_test( 'AUTH subdirectory installs on one host have separate authority', 81 !== $sa2_cur( 82 )['portal_site_id'] && 1 === $sa2_cur( 82 )['site_epoch'] );

// ---- Writers advance the epoch, even when the change is reverted with no read in between (A -> B -> A) ----
$sa2_e = $sa2_cur()['site_epoch'];
RW_Test_Real_Sites::update_site( 81, array( 'status' => 'suspended' ) );
RW_Test_Real_Sites::update_site( 81, array( 'status' => 'connected' ) );
$sa2_b = $sa2_cur();
rw_test( 'AUTH suspend then reconnect with no read in between still gives a new epoch', $sa2_b['site_epoch'] > $sa2_e && true === $sa2_b['writes_allowed'] );
rw_test( 'AUTH work stamped before the change is fenced out; the fresh stamp passes', false === $sa2_ok( $sa2_stamp( $sa2_a ) ) && true === $sa2_ok( $sa2_stamp( $sa2_b ) ) );
// A reader during the write: the old stamp is already refused, and what it sees mid-write is refused once the write lands.
$sa2_before      = $sa2_stamp( $sa2_cur() );
$sa2_mid         = array();
$sa2_real        = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class( $sa2_real, $sa2_st, $sa2_mid, $sa2_before, $sa2_ok, $sa2_cur, $sa2_stamp ) {
	public $prefix;
	public $last_error = '';
	private $real;
	private $st;
	private $mid;
	private $args;
	public function __construct( $real, $st, &$mid, $before, $ok, $cur, $stamp ) {
		$this->real   = $real;
		$this->prefix = $real->prefix;
		$this->st     = $st;
		$this->mid    = &$mid;
		$this->args   = array( $before, $ok, $cur, $stamp );
	}
	public function update( $table, $data, $where, $f = null, $wf = null ) {
		if ( $table === $this->st && array() === $this->mid ) {
			list( $before, $ok, $cur, $stamp ) = $this->args;
			$GLOBALS['wpdb'] = $this->real;
			$this->mid       = array( 'old_ok' => $ok( $before ), 'seen' => $stamp( $cur() ) );
			$GLOBALS['wpdb'] = $this;
		}
		return $this->real->update( $table, $data, $where );
	}
	public function __call( $m, $a ) {
		return $this->real->$m( ...$a );
	}
	public function __get( $k ) {
		return $this->real->$k;
	}
};
RW_Test_Real_Sites::update_site( 81, array( 'status' => 'connected', 'site_url' => 'https://shop.example.com/' ) );
$GLOBALS['wpdb'] = $sa2_real;
rw_test( 'AUTH while an authority write is in progress, work stamped before it is refused', isset( $sa2_mid['old_ok'] ) && false === $sa2_mid['old_ok'] );
rw_test( 'AUTH a snapshot read during the write (old facts) is refused once the write lands', isset( $sa2_mid['seen'] ) && false === $sa2_ok( $sa2_mid['seen'] ) && true === $sa2_ok( $sa2_stamp( $sa2_cur() ) ) );
RW_Test_Real_Sites::update_site( 81, array( 'site_url' => 'https://shop.example.com' ) );

$sa2_e = $sa2_cur()['site_epoch'];
$sa2_hb = RW_Test_Real_Sites::update_site( 81, array( 'last_seen' => '2027-01-01 00:00:00' ) );
rw_test( 'AUTH a non-authority column (heartbeat) is written and does not move the epoch', true === $sa2_hb && $sa2_e === $sa2_cur()['site_epoch'] );
foreach ( array( 'user_id' => 13, 'subscription_id' => 902, 'site_url' => 'https://moved.example.com' ) as $sa2_col => $sa2_val ) {
	$sa2_old = $sa2_db->get_var( "SELECT {$sa2_col} FROM {$sa2_st} WHERE id = 81" );
	$sa2_e   = $sa2_cur()['site_epoch'];
	RW_Test_Real_Sites::update_site( 81, array( $sa2_col => $sa2_val ) );
	RW_Test_Real_Sites::update_site( 81, array( $sa2_col => $sa2_old ) );
	rw_test( "AUTH {$sa2_col} changed and restored without a read gives a new epoch", $sa2_cur()['site_epoch'] > $sa2_e );
}
$sa2_e = $sa2_cur()['site_epoch'];
$sa2_e83 = $sa2_cur( 83 )['site_epoch'];
RW_Test_Real_Sites::update_status_by_subscription( 900, 'suspended', array() );
RW_Test_Real_Sites::update_status_by_subscription( 900, 'connected', array() );
rw_test( 'AUTH a subscription-wide status change advances every site of that subscription, and only those', $sa2_cur()['site_epoch'] > $sa2_e && $sa2_cur( 82 )['site_epoch'] > 1 && $sa2_e83 === $sa2_cur( 83 )['site_epoch'] );
$sa2_e = $sa2_cur()['site_epoch'];
RW_Test_Real_Sites::update_user_by_subscription( 900, 12 );
rw_test( 'AUTH a subscription reassignment advances its sites', $sa2_cur()['site_epoch'] > $sa2_e );
$sa2_e = $sa2_cur()['site_epoch'];
RW_Site_Authority::on_subscription( new RW_Test_Entitlement_Subscription( 'on-hold', 'standard' ) ); // get_id() is 900.
rw_test( 'AUTH a subscription status change or save (plan, meta) advances its sites', $sa2_cur()['site_epoch'] > $sa2_e );
$sa2_e = $sa2_cur()['site_epoch'];
RW_Site_Authority::on_option( RW_Site_Profile::option( 81 ) );
RW_Site_Authority::on_option( 'rw_site_profile_81x' );
RW_Site_Authority::on_option( 'blogname' );
rw_test( 'AUTH a capability profile change advances that site (and unrelated options do not)', $sa2_e + 1 === $sa2_cur()['site_epoch'] );
$sa2_s = $sa2_cur();
$sa2_g = RW_Site_Authority::rotate_credential();
$sa2_r = $sa2_cur();
rw_test( 'AUTH rotating the authority credential gives a new generation and fences out old stamps', 1 === preg_match( '/^[0-9a-f]{32}$/', $sa2_g ) && $sa2_g === $sa2_r['credential_generation'] && $sa2_r['portal_epoch'] > $sa2_s['portal_epoch'] && false === $sa2_ok( $sa2_stamp( $sa2_s ) ) && true === $sa2_ok( $sa2_stamp( $sa2_r ) ) );

// ---- Portal pause: its own epoch, raised on pause and on resume, no fan-out, no read needed ----
$sa2_s = $sa2_cur();
$sa2_site_rows = $sa2_db->get_results( "SELECT site_id, epoch FROM {$sa2_t} WHERE site_id > 0", ARRAY_A );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
RW_Site_Authority::on_pause_change();
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 0;
RW_Site_Authority::on_pause_change();
$sa2_r = $sa2_cur();
rw_test( 'AUTH pause then resume with no read in between raises the portal epoch; old work does not revalidate', $sa2_r['portal_epoch'] >= $sa2_s['portal_epoch'] + 2 && false === $sa2_ok( $sa2_stamp( $sa2_s ) ) && true === $sa2_r['writes_allowed'] );
rw_test( 'AUTH the pause is not fanned out to site epochs', $sa2_site_rows === $sa2_db->get_results( "SELECT site_id, epoch FROM {$sa2_t} WHERE site_id > 0", ARRAY_A ) );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
RW_Site_Authority::on_pause_change();
$sa2_p = $sa2_cur();
rw_test( 'AUTH while paused, writes are refused with portal_paused', false === $sa2_p['writes_allowed'] && in_array( 'portal_paused', $sa2_p['reasons'], true ) && false === $sa2_ok( $sa2_stamp( $sa2_p ) ) );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 0; // Resumed by a writer that skipped the hook:
$sa2_q = $sa2_cur();
rw_test( 'AUTH a pause change that bypassed the hook is still reconciled as a new portal epoch', $sa2_q['portal_epoch'] > $sa2_p['portal_epoch'] && true === $sa2_q['writes_allowed'] );
$sa2_hooks = array();
foreach ( $GLOBALS['rw_actions'] ?? array() as $sa2_a2 ) {
	$sa2_hooks[] = $sa2_a2['hook'];
}
$sa2_before = count( $sa2_hooks );
RW_Site_Authority::register();
$sa2_new = array_slice( array_column( $GLOBALS['rw_actions'], 'hook' ), $sa2_before );
rw_test( 'AUTH register() hooks pause add/update/delete, subscription status and save, and option changes', array( 'add_option_rw_portal_remote_actions_paused', 'update_option_rw_portal_remote_actions_paused', 'delete_option_rw_portal_remote_actions_paused', 'woocommerce_subscription_status_updated', 'woocommerce_update_subscription', 'added_option', 'updated_option', 'deleted_option' ) === $sa2_new );

// ---- Reads: drift, stale snapshot / ABA, lost races ----
$sa2_s = $sa2_cur();
$sa2_db->pdo->exec( "UPDATE {$sa2_st} SET status = 'suspended' WHERE id = 81" ); // A writer that bypassed RW_Sites.
$sa2_r = $sa2_cur();
rw_test( 'AUTH drift from a writer that bypassed the hooks is reconciled as a new epoch and refuses writes', $sa2_r['site_epoch'] === $sa2_s['site_epoch'] + 1 && false === $sa2_r['writes_allowed'] && false === $sa2_ok( $sa2_stamp( $sa2_s ) ) );
$sa2_db->pdo->exec( "UPDATE {$sa2_st} SET status = 'connected' WHERE id = 81" );
$sa2_s = $sa2_cur();

// Stale snapshot: facts are read, then a writer advances the epoch before the reader finishes.
$sa2_real        = $GLOBALS['wpdb'];
$sa2_calls       = 0;
$GLOBALS['wpdb'] = new class( $sa2_real, $sa2_t, $sa2_calls ) {
	public $prefix;
	public $last_error = '';
	private $real;
	private $t;
	private $n;
	public function __construct( $real, $t, &$n ) {
		$this->real   = $real;
		$this->prefix = $real->prefix;
		$this->t      = $t;
		$this->n      = &$n;
	}
	public function get_row( $sql, $output = 'OBJECT' ) {
		if ( false !== strpos( $sql, $this->t ) && false !== strpos( $sql, 'site_id = 81' ) && 1 === ++$this->n ) {
			$row = $this->real->get_row( $sql, $output );
			RW_Site_Authority::advance_site( 81 ); // A writer lands after the first read.
			return $row;
		}
		return $this->real->get_row( $sql, $output );
	}
	public function __call( $m, $a ) {
		return $this->real->$m( ...$a );
	}
	public function __get( $k ) {
		return $this->real->$k;
	}
};
$sa2_r           = $sa2_cur();
$GLOBALS['wpdb'] = $sa2_real;
rw_test( 'AUTH a writer landing between the read and the facts check is not missed (retry, new epoch)', $sa2_r['site_epoch'] > $sa2_s['site_epoch'] && false === $sa2_ok( $sa2_stamp( $sa2_s ) ) );

// ABA: the stored fingerprint returns to an earlier value at a later epoch; a stale CAS on the old fingerprint must lose.
$sa2_s  = $sa2_cur();
$sa2_fp = (string) $sa2_db->get_var( "SELECT fingerprint FROM {$sa2_t} WHERE site_id = 81" );
RW_Site_Authority::advance_site( 81 );
$sa2_db->pdo->exec( "UPDATE {$sa2_t} SET fingerprint = '{$sa2_fp}' WHERE site_id = 81" ); // Same fingerprint, higher epoch.
$sa2_m = new ReflectionMethod( 'RW_Site_Authority', 'reconcile' );
$sa2_m->setAccessible( true );
$sa2_m->invoke( null, 81, array( 'epoch' => $sa2_s['site_epoch'], 'fingerprint' => $sa2_fp ), 'f0' );
rw_test( 'AUTH a stale compare-and-swap with a matching fingerprint but an old epoch does nothing (no ABA)', $sa2_fp === (string) $sa2_db->get_var( "SELECT fingerprint FROM {$sa2_t} WHERE site_id = 81" ) && $sa2_s['site_epoch'] + 1 === (int) $sa2_db->get_var( "SELECT epoch FROM {$sa2_t} WHERE site_id = 81" ) );
rw_test( 'AUTH and the read then returns the newer epoch', $sa2_s['site_epoch'] + 1 === $sa2_cur()['site_epoch'] );

// ---- Strict binding ----
$sa2_s = $sa2_stamp( $sa2_cur() );
$sa2_bad = array(
	'another installation'          => array( 'installation_id' => '00000000-0000-4000-8000-000000000000' ),
	'another site'                  => array( 'portal_site_id' => 82 ),
	'another tenant'                => array( 'tenant_id' => 13 ),
	'another subscription'          => array( 'subscription_id' => 901 ),
	'an older credential generation' => array( 'credential_generation' => str_repeat( 'b2', 16 ) ),
	'a future site epoch'           => array( 'site_epoch' => $sa2_s['site_epoch'] + 1 ),
	'a string epoch'                => array( 'site_epoch' => (string) $sa2_s['site_epoch'] ),
	'a missing field'               => array( 'portal_epoch' => null ),
);
foreach ( $sa2_bad as $sa2_what => $sa2_patch ) {
	$sa2_x = array_merge( $sa2_s, $sa2_patch );
	if ( array( 'portal_epoch' => null ) === $sa2_patch ) {
		unset( $sa2_x['portal_epoch'] );
	}
	rw_test( "AUTH a stamp with {$sa2_what} is refused", false === $sa2_ok( $sa2_x ) );
}
rw_test( 'AUTH a stamp for site 81 does not authorise site 82', false === $sa2_ok( $sa2_s, 82 ) );
rw_test( 'AUTH no stamp at all is refused', false === $sa2_ok( null ) && false === $sa2_ok( array() ) );

// ---- Deny reasons ----
$sa2_db->pdo->exec( "UPDATE {$sa2_sec} SET enabled = 0 WHERE managed_site_id = 81" );
$sa2_d = $sa2_cur();
rw_test( 'AUTH a site without native security checks is denied with security_not_enabled (and it is a new epoch)', false === $sa2_d['writes_allowed'] && in_array( 'security_not_enabled', $sa2_d['reasons'], true ) && $sa2_d['site_epoch'] > $sa2_s['site_epoch'] );
$sa2_db->pdo->exec( "UPDATE {$sa2_sec} SET enabled = 1 WHERE managed_site_id = 81" );
unset( $GLOBALS['rw_options'][ RW_Site_Authority::CREDENTIAL ] );
rw_test( 'AUTH no provisioned authority credential => credential_unprovisioned', in_array( 'credential_unprovisioned', $sa2_cur()['reasons'], true ) && false === $sa2_cur()['writes_allowed'] );
$GLOBALS['rw_options'][ RW_Site_Authority::CREDENTIAL ] = 'NOT-HEX';
rw_test( 'AUTH a malformed credential generation counts as unprovisioned', '' === $sa2_cur()['credential_generation'] && false === $sa2_cur()['writes_allowed'] );
$GLOBALS['rw_options'][ RW_Site_Authority::CREDENTIAL ] = str_repeat( 'c3', 16 );
$sa2_m = new ReflectionMethod( 'RW_Site_Authority', 'snapshot' );
$sa2_m->setAccessible( true );
$sa2_u = $sa2_m->invoke( null, RW_Site_Entitlement::build( $sa2_site(), $sa2_active, $sa2_now ), 5, 5, false, true, '' );
rw_test( 'AUTH an unknown installation (no wp-config UUID) refuses writes with installation_unknown', false === $sa2_u['writes_allowed'] && in_array( 'installation_unknown', $sa2_u['reasons'], true ) );
rw_test( 'AUTH a cancelled subscription is denied', false === $sa2_cur( 81, new RW_Test_Entitlement_Subscription( 'cancelled', 'standard' ) )['writes_allowed'] );

// ---- Fail closed ----
rw_test( 'AUTH invalid site ids give no authority', null === RW_Site_Authority::current( (object) array( 'id' => 0 ) ) && null === RW_Site_Authority::current( (object) array( 'id' => '81abc' ) ) && null === RW_Site_Authority::current( (object) array() ) );
$sa2_x = $sa2_cur( 83 ); // Settled first, so only the ceiling can refuse it.
$sa2_db->pdo->exec( "UPDATE {$sa2_t} SET epoch = " . RW_Site_Authority::MAX_EPOCH . " WHERE site_id = 83" );
rw_test( 'AUTH an epoch at the ceiling fails closed and writers cannot wrap it', is_array( $sa2_x ) && null === $sa2_cur( 83 ) && false === RW_Site_Authority::advance_site( 83 ) && '' !== (string) get_option( RW_Site_Authority::DEGRADED, '' ) );
rw_test( 'AUTH once a writer has failed, every read fails closed until the migration clears it', null === $sa2_cur( 81 ) );
unset( $GLOBALS['rw_options'][ RW_Site_Authority::DEGRADED ] );
$sa2_db->pdo->exec( "DELETE FROM {$sa2_t} WHERE site_id = 81" );
$sa2_n = $sa2_cur();
rw_test( 'AUTH a missing site row is recreated on read at epoch 1', is_array( $sa2_n ) && 1 === $sa2_n['site_epoch'] );
$sa2_db->pdo->exec( "DELETE FROM {$sa2_t} WHERE site_id = 81" );
rw_test( 'AUTH a writer finding no row creates it and still raises it, so it never reuses an earlier epoch 1', RW_Site_Authority::advance_site( 81 ) && 2 === (int) $sa2_db->get_var( "SELECT epoch FROM {$sa2_t} WHERE site_id = 81" ) );
$sa2_db->pdo->exec( "DROP TABLE {$sa2_t}" );
rw_test( 'AUTH without the table, writers do not break the site update and reads fail closed', true === RW_Test_Real_Sites::update_site( 81, array( 'status' => 'connected', 'site_name' => 'x' ) ) && '' !== (string) get_option( RW_Site_Authority::DEGRADED, '' ) && null === ( function () use ( $sa2_cur ) {
	try {
		return $sa2_cur();
	} catch ( Throwable $e ) {
		return null;
	}
} )() );

unset( $GLOBALS['rw_options'][ RW_Site_Authority::DEGRADED ], $GLOBALS['rw_options'][ RW_Site_Authority::CREDENTIAL ] );
$GLOBALS['wpdb'] = $sa2_saved;
@unlink( $sa2_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
