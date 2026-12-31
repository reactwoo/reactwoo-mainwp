<?php
/**
 * RW_Site_Authority (dormant): connect.security-authority/v1 with
 * writer-owned transitions, a never-reused epoch counter, a portal pause
 * epoch, fresh facts, explicit provisioning and fail-closed reads.
 * ChatGPT's QA gate (MainWP #105 issuecomment-8228069097) and Grok's
 * defects 1-6 (issuecomment-8228461446).
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'RW_SECURITY_INSTALLATION_ID' ) ) {
	define( 'RW_SECURITY_INSTALLATION_ID', '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' );
}
if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $data ) {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- test stub.
	}
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-authority.php';
// The harness already has an RW_Sites stub, so load the real writers under a test-only name.
if ( ! class_exists( 'RW_Test_Real_Sites' ) ) {
	eval( '?>' . str_replace( 'class RW_Sites {', 'class RW_Test_Real_Sites {', (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-sites.php' ) ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test only.
}

class RW_Test_Auth_Sub {
	public $id;
	public $status;
	public $plan;
	public $customer;
	public $type = 'shop_subscription';
	public function __construct( $id, $status, $plan, $customer ) {
		$this->id       = $id;
		$this->status   = $status;
		$this->plan     = $plan;
		$this->customer = $customer;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_status() {
		return $this->status;
	}
	public function get_customer_id() {
		return $this->customer;
	}
	public function get_type() {
		return $this->type;
	}
	public function get_meta( $key, $single = true ) {
		unset( $single );
		return '_rw_maintenance_entitlements' === $key && $this->plan ? array( 'plan_key' => $this->plan, 'is_maintenance' => true ) : '';
	}
}

/** Delegates to a real wpdb, calling $hook( $method, $args ) first. */
class RW_Test_Auth_Proxy {
	public $prefix;
	public $last_error = '';
	private $real;
	private $hook;
	public function __construct( $real, $hook ) {
		$this->real   = $real;
		$this->prefix = $real->prefix;
		$this->hook   = $hook;
	}
	public function __call( $m, $a ) {
		$GLOBALS['wpdb'] = $this->real;
		call_user_func( $this->hook, $m, $a );
		$GLOBALS['wpdb'] = $this;
		$r                = $this->real->$m( ...$a );
		$this->last_error = $this->real->last_error;
		return $r;
	}
	public function __get( $k ) {
		return $this->real->$k;
	}
}

$au_file         = sys_get_temp_dir() . '/rw-authority-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$au_saved        = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_SQLite_Wpdb( $au_file );
$au_db           = $GLOBALS['wpdb'];
$au_db->soft_errors = true; // Read failures behave as in wpdb: null plus last_error.
$au_t            = RW_DB::table( 'site_authority' );
$au_tr           = RW_DB::table( 'site_authority_transitions' );
$au_st           = RW_DB::table( 'managed_sites' );
$au_sec          = RW_DB::table( 'security_sites' );
$au_mk           = static function () use ( $au_db, $au_t, $au_tr ) {
	$au_db->pdo->exec( "CREATE TABLE IF NOT EXISTS {$au_t} (site_id INTEGER PRIMARY KEY, epoch INTEGER NOT NULL DEFAULT 1, fingerprint VARCHAR(64) NOT NULL DEFAULT '', credential_generation CHAR(32) NOT NULL DEFAULT '', issued INTEGER NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL)" );
	$au_db->pdo->exec( "CREATE TABLE IF NOT EXISTS {$au_tr} (token CHAR(32) PRIMARY KEY, site_id INTEGER NOT NULL, started_at DATETIME NOT NULL)" );
};
$au_mk();
$au_db->pdo->exec( "CREATE TABLE {$au_st} (id INTEGER PRIMARY KEY, user_id INTEGER, subscription_id INTEGER, site_url VARCHAR(255), status VARCHAR(20), connection_state VARCHAR(20), connection_method VARCHAR(20), site_name VARCHAR(255), last_seen DATETIME, updated_at DATETIME)" );
$au_db->pdo->exec( "CREATE TABLE {$au_sec} (managed_site_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, consent_user_id INTEGER, consent_at DATETIME, cadence VARCHAR(16) NOT NULL DEFAULT 'off', next_due_at DATETIME, connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown', last_run_id INTEGER, last_success_at DATETIME, consecutive_failures INTEGER NOT NULL DEFAULT 0, paused_reason VARCHAR(32) NOT NULL DEFAULT '', created_at DATETIME, updated_at DATETIME)" );
$au_db->pdo->exec( "INSERT INTO {$au_st} (id, user_id, subscription_id, site_url, status, connection_state) VALUES (81, 12, 900, 'https://shop.example.com', 'connected', 'connected'), (82, 12, 900, 'https://shop.example.com/de', 'connected', 'connected'), (83, 14, 901, 'https://other.example.com', 'connected', 'connected')" );
$au_db->pdo->exec( "INSERT INTO {$au_sec} (managed_site_id, enabled, cadence, connector_state) VALUES (81, 1, 'weekly', 'available'), (82, 1, 'weekly', 'available'), (83, 1, 'weekly', 'available')" );

$au_caps = static function ( $native = 'enabled' ) {
	return array( 'profile' => array( 'capabilities' => array( array( 'id' => 'diagnostics.read', 'version' => 1, 'state' => 'enabled' ), array( 'id' => 'security.native_policy', 'version' => 1, 'state' => $native ) ) ) );
};
foreach ( array( 81, 82, 83 ) as $au_id ) {
	$GLOBALS['rw_options'][ 'rw_site_profile_' . $au_id ] = $au_caps();
}
unset( $GLOBALS['rw_options'][ RW_Site_Authority::DEGRADED ] );
$GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ] = 0;
$GLOBALS['au_subs']                                = array(
	900 => new RW_Test_Auth_Sub( 900, 'active', 'standard', 12 ),
	901 => new RW_Test_Auth_Sub( 901, 'active', 'standard', 14 ),
);
RW_Site_Authority::$option_reader       = static function ( $name, $default ) {
	return array_key_exists( $name, $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'][ $name ] : $default;
};
$GLOBALS['au_key']                      = str_repeat( 'k', 40 );
RW_Site_Authority::$key_reader          = static function () {
	return $GLOBALS['au_key'];
};
$au_rotate                              = static function () {
	$GLOBALS['au_key'] = bin2hex( random_bytes( 20 ) ); // The operator rotates RW_SECURITY_CORE_KEY.
};
RW_Site_Authority::$subscription_loader = static function ( $id ) {
	return $GLOBALS['au_subs'][ $id ] ?? null;
};

$au_now     = 1800000000;
$au_cur     = static function ( $id = 81 ) use ( $au_now ) {
	return RW_Site_Authority::current( $id, $au_now );
};
$au_stamp   = static function ( $snap ) {
	return is_array( $snap ) ? array_intersect_key( $snap, array_flip( RW_Site_Authority::BINDING ) ) : null;
};
$au_ok      = static function ( $stamp, $id = 81 ) use ( $au_now ) {
	return RW_Site_Authority::is_current( $id, $stamp, $au_now );
};
$au_epoch   = static function ( $id = 81 ) use ( $au_db, $au_t ) {
	return (int) $au_db->get_var( "SELECT epoch FROM {$au_t} WHERE site_id = " . (int) $id );
};
$au_open    = static function () use ( $au_db, $au_tr ) {
	return (int) $au_db->get_var( "SELECT COUNT(*) FROM {$au_tr}" );
};
$au_proxy   = static function ( $hook ) use ( $au_db ) {
	$GLOBALS['wpdb'] = new RW_Test_Auth_Proxy( $au_db, $hook );
};
$au_unproxy = static function () use ( $au_db ) {
	$GLOBALS['wpdb'] = $au_db;
};

// ---- Provisioning ----
rw_test( 'AUTH nothing is provisioned by default: every read holds', null === $au_cur() && null === $au_db->get_row( "SELECT * FROM {$au_t} WHERE site_id = 0" ) );
$au_e0 = $au_db->get_var( "SELECT COUNT(*) FROM {$au_t}" );
RW_Test_Real_Sites::update_site( 82, array( 'status' => 'connected', 'site_name' => 'before provisioning' ) );
RW_Site_Authority::before_update_option( 1, RW_Site_Authority::PAUSE, 0 );
RW_Site_Authority::after_option( RW_Site_Authority::PAUSE );
rw_test( 'AUTH before provisioning, writers record nothing and degrade nothing (reads already hold) (QA note)', $au_e0 === $au_db->get_var( "SELECT COUNT(*) FROM {$au_t}" ) && 0 === $au_open() && '' === (string) get_option( RW_Site_Authority::DEGRADED, '' ) && null === $au_cur( 82 ) && array() === RW_Site_Authority::abandoned_transitions( 900, time() + 99999 ) );
$au_gen = RW_Site_Authority::provision();
rw_test( 'AUTH provision() stores the generation of the actual portal-API key (HMAC over the installation id)', is_string( $au_gen ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $au_gen ) && substr( hash_hmac( 'sha256', 'connect.security-authority/v1 credential generation|' . RW_SECURITY_INSTALLATION_ID, $GLOBALS['au_key'] ), 0, 32 ) === $au_gen && $au_gen === $au_db->get_var( "SELECT credential_generation FROM {$au_t} WHERE site_id = 0" ) );
rw_test( 'AUTH re-provisioning with the same key is refused (rotate the key first)', false === RW_Site_Authority::provision() );

// ---- The snapshot ----
$au_a = $au_cur();
rw_contract_sample( 'security-authority.v1', 'writes-allowed', $au_a );
rw_test( 'AUTH a provisioned, entitled, opted-in site gets a bound snapshot that allows writes', is_array( $au_a ) && 'connect.security-authority/v1' === $au_a['schema'] && RW_SECURITY_INSTALLATION_ID === $au_a['installation_id'] && 81 === $au_a['portal_site_id'] && 12 === $au_a['tenant_id'] && 900 === $au_a['subscription_id'] && is_int( $au_a['site_epoch'] ) && $au_a['site_epoch'] >= 1 && is_int( $au_a['portal_epoch'] ) && false === $au_a['portal_paused'] && $au_gen === $au_a['credential_generation'] && true === $au_a['security_enabled'] && true === $au_a['writes_allowed'] && array() === $au_a['reasons'] );
rw_test( 'AUTH the snapshot has exactly the contract fields and no URL, host, secret or minutes', array( 'schema', 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'portal_paused', 'credential_generation', 'security_enabled', 'writes_allowed', 'reasons' ) === array_keys( $au_a ) && false === strpos( (string) wp_json_encode( $au_a ), 'example.com' ) );
rw_test( 'AUTH repeated reads are stable and the stamp passes', $au_a === $au_cur() && true === $au_ok( $au_stamp( $au_a ) ) );
rw_test( 'AUTH subdirectory installs on one host have separate authority', 82 === $au_cur( 82 )['portal_site_id'] && $au_cur( 82 )['site_epoch'] !== $au_a['site_epoch'] );

// ---- P0-1 / defect 1: no allow during a mutation ----
$au_before = $au_stamp( $au_cur() );
$au_mid    = null;
$au_proxy(
	static function ( $m, $a ) use ( &$au_mid, $au_st, $au_cur, $au_ok, $au_before ) {
		if ( 'update' === $m && $a[0] === $au_st && null === $au_mid ) {
			$au_mid = array( 'snap' => $au_cur(), 'old_ok' => $au_ok( $au_before ) ); // Barrier: after the pre-fence, before the source change.
		}
	}
);
RW_Test_Real_Sites::update_site( 81, array( 'status' => 'suspended' ) );
$au_unproxy();
rw_test( 'AUTH a snapshot begun after the pre-fence but before the change is a denial (authority_transition)', is_array( $au_mid['snap'] ) && false === $au_mid['snap']['writes_allowed'] && in_array( 'authority_transition', $au_mid['snap']['reasons'], true ) );
rw_test( 'AUTH and work stamped before the change is already refused at that point', false === $au_mid['old_ok'] );
rw_test( 'AUTH after the change the site is denied on the new facts and no transition is left open', false === $au_cur()['writes_allowed'] && in_array( 'site_not_connected', $au_cur()['reasons'], true ) && 0 === $au_open() );
$au_e = $au_epoch();
RW_Test_Real_Sites::update_site( 81, array( 'status' => 'connected' ) );
rw_test( 'AUTH reconnecting allows again at a higher epoch; the pre-suspension stamp stays dead', true === $au_cur()['writes_allowed'] && $au_epoch() > $au_e && false === $au_ok( $au_before ) );

foreach ( array( 'user_id' => 13, 'subscription_id' => 902, 'site_url' => 'https://moved.example.com', 'connection_state' => 'disconnected' ) as $au_col => $au_val ) {
	$au_s   = $au_stamp( $au_cur() );
	$au_old = $au_db->get_var( "SELECT {$au_col} FROM {$au_st} WHERE id = 81" );
	RW_Test_Real_Sites::update_site( 81, array( $au_col => $au_val ) );
	RW_Test_Real_Sites::update_site( 81, array( $au_col => $au_old ) );
	rw_test( "AUTH {$au_col} changed and restored without a read: the old stamp is refused", true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
}
$au_e  = $au_epoch();
$au_hb = RW_Test_Real_Sites::update_site( 81, array( 'last_seen' => '2027-01-01 00:00:00' ) );
rw_test( 'AUTH heartbeat columns are written outside any transition and do not move the epoch', true === $au_hb && $au_e === $au_epoch() );

// Overlapping writers and a crash.
$au_s  = $au_stamp( $au_cur() );
$au_ta = RW_Site_Authority::begin( 81 );
$au_tb = RW_Site_Authority::begin( 81 );
RW_Site_Authority::end( 81, $au_ta );
rw_test( 'AUTH two overlapping writers: the first finishing does not clear the second one\'s denial', in_array( 'authority_transition', $au_cur()['reasons'], true ) && 1 === (int) $au_db->get_var( "SELECT COUNT(*) FROM {$au_tr} WHERE token = '{$au_tb}'" ) );
RW_Site_Authority::end( 81, $au_tb );
rw_test( 'AUTH when both finish the site is allowed again, at a new epoch', true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
$au_s = $au_stamp( $au_cur() );
RW_Site_Authority::begin( 81 ); // A writer that never returns.
rw_test( 'AUTH a crashed writer leaves the site denied', false === $au_cur()['writes_allowed'] && in_array( 'authority_transition', $au_cur()['reasons'], true ) );
rw_test( 'AUTH a young transition is not reported as abandoned', array() === RW_Site_Authority::abandoned_transitions( 900, time() ) );
$au_ab = RW_Site_Authority::abandoned_transitions( 900, time() + 1000 );
rw_test( 'AUTH an old one is reported (detection only): nothing is deleted and the site stays denied (ChatGPT: age is not proof)', is_array( $au_ab ) && 1 === count( $au_ab ) && 81 === $au_ab[0]['site_id'] && $au_ab[0]['age'] >= 900 && 1 === $au_open() && false === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
rw_test( 'AUTH nothing in the class can clear it: no recovery method or schedule exists', ! method_exists( 'RW_Site_Authority', 'recover_transitions' ) && ! method_exists( 'RW_Site_Authority', 'run_recovery' ) );
$au_db->pdo->exec( "DELETE FROM {$au_tr}" ); // Fixture reset only (stands in for a future fenced, owned recovery).

// QA M1: a writer that drew a later counter value lands first; this raise must still succeed.
$au_s      = $au_stamp( $au_cur() );
$au_raced  = false;
$au_proxy(
	static function ( $m, $a ) use ( &$au_raced, $au_t, $au_db ) {
		if ( 'query' === $m && ! $au_raced && false !== strpos( (string) $a[0], "UPDATE {$au_t} SET epoch = " ) && false !== strpos( (string) $a[0], 'site_id = 81 ' ) ) {
			$au_raced = true; // Another process draws the next value and lands before us.
			$au_db->pdo->exec( "UPDATE {$au_t} SET issued = issued + 1 WHERE site_id = 0" );
			$au_db->pdo->exec( "UPDATE {$au_t} SET epoch = (SELECT issued FROM {$au_t} WHERE site_id = 0), fingerprint = '' WHERE site_id = 81" );
		}
	}
);
$au_tok = RW_Site_Authority::begin( 81 );
$au_unproxy();
RW_Site_Authority::end( 81, $au_tok );
rw_test( 'AUTH an out-of-order epoch landing from a concurrent writer is a successful raise, not a degradation (QA M1)', $au_raced && is_string( $au_tok ) && '' !== $au_tok && '' === (string) get_option( RW_Site_Authority::DEGRADED, '' ) && 0 === $au_open() && true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );

// QA residual M1: many writers increment the counter at once; none gives up.
$au_s     = $au_stamp( $au_cur() );
$au_burst = 0;
$au_proxy(
	static function ( $m, $a ) use ( &$au_burst, $au_t, $au_db ) {
		if ( 'query' === $m && false !== strpos( (string) $a[0], 'SET issued' ) && $au_burst < 8 ) {
			++$au_burst; // Another writer increments the counter just before each of our first eight counter updates.
			$au_db->pdo->exec( "UPDATE {$au_t} SET issued = issued + 1 WHERE site_id = 0" );
		}
	}
);
$au_toks = array();
for ( $au_i = 0; $au_i < 8; $au_i++ ) {
	$au_toks[] = RW_Site_Authority::begin( 81 );
}
$au_unproxy();
foreach ( $au_toks as $au_tok ) {
	RW_Site_Authority::end( 81, $au_tok );
}
rw_test( 'AUTH 8 overlapping writers under counter contention all succeed: no degradation, all closed, old stamp dead (QA residual M1)', 8 === $au_burst && 8 === count( array_filter( $au_toks, 'is_string' ) ) && '' === (string) get_option( RW_Site_Authority::DEGRADED, '' ) && 0 === $au_open() && true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );

// QA M2: update_option() returned early (row already current), so updated_option never fired.
$au_s = $au_stamp( $au_cur() );
RW_Site_Authority::before_update_option( $au_caps( 'enabled' ) + array( 'x' => 1 ), 'rw_site_profile_81', $au_caps() );
rw_test( 'AUTH (an option write whose after-hook never fires leaves its transition open)', 1 === $au_open() );
RW_Site_Authority::before_subscription_save( $GLOBALS['au_subs'][900] ); // A Woo save that threw before its after-hook.
RW_Site_Authority::close_finished_options(); // shutdown
rw_test( 'AUTH the request\'s shutdown closes the option write (finished: update_option() returned), raising the epoch first (QA M2)', false === $au_ok( $au_s ) && 1 === (int) $au_db->get_var( "SELECT COUNT(*) FROM {$au_tr} WHERE site_id = 81" ) );
rw_test( 'AUTH but an unfinished subscription save keeps its denial for both sites (source uncertain)', 2 === $au_open() && in_array( 'authority_transition', $au_cur()['reasons'], true ) && in_array( 'authority_transition', $au_cur( 82 )['reasons'], true ) );
RW_Site_Authority::after_subscription_save( $GLOBALS['au_subs'][900] );
rw_test( 'AUTH once everything has closed the site is allowed again', 0 === $au_open() && true === $au_cur()['writes_allowed'] );

// QA L1: a token only closes the transition of its own site.
$au_t81 = RW_Site_Authority::begin( 81 );
RW_Site_Authority::end( 83, $au_t81 );
rw_test( 'AUTH a token presented for another site does not close this site\'s transition (QA L1)', 1 === (int) $au_db->get_var( "SELECT COUNT(*) FROM {$au_tr} WHERE token = '{$au_t81}' AND site_id = 81" ) && in_array( 'authority_transition', $au_cur()['reasons'], true ) );
RW_Site_Authority::end( 81, $au_t81 );

// A failed pre-fence never lets a source change through with old authority standing.
$au_s = $au_stamp( $au_cur() );
$au_db->pdo->exec( "DROP TABLE {$au_tr}" );
$au_r = RW_Test_Real_Sites::update_site( 81, array( 'status' => 'connected', 'site_name' => 'x' ) );
rw_test( 'AUTH if the transition cannot be written, the source change is refused, not merely degraded (ChatGPT)', false === $au_r && 'x' !== $au_db->get_var( "SELECT site_name FROM {$au_st} WHERE id = 81" ) && null === $au_cur() && false === $au_ok( $au_s ) );
$au_keep = RW_Site_Authority::before_update_option( $au_caps( 'disabled_by_owner' ), 'rw_site_profile_81', $au_caps() );
rw_test( 'AUTH and an unfenced option update is aborted (the filter returns the old value, so update_option() writes nothing)', $au_caps() === $au_keep );
$au_m = new ReflectionMethod( 'RW_Security_Assessments', 'upsert_settings' );
$au_m->setAccessible( true );
$au_m->invoke( null, array( 'managed_site_id' => 81, 'enabled' => 0, 'updated_at' => '2027-01-01 00:00:00' ), $au_now );
rw_test( 'AUTH and an unfenced security opt-out is not written', '1' === (string) $au_db->get_var( "SELECT enabled FROM {$au_sec} WHERE managed_site_id = 81" ) );
$au_reader                        = RW_Site_Authority::$option_reader;
RW_Site_Authority::$option_reader = static function ( $name, $default ) {
	unset( $name );
	return $default; // The degraded flag cannot be committed either.
};
$au_r                             = RW_Test_Real_Sites::update_site( 81, array( 'status' => 'suspended' ) );
RW_Site_Authority::$option_reader = $au_reader;
rw_test( 'AUTH and if even degrading cannot be committed, the source change is refused', false === $au_r && 'connected' === $au_db->get_var( "SELECT status FROM {$au_st} WHERE id = 81" ) );
$au_mk();
rw_test( 'AUTH degradation survives until an explicit provision()', null === $au_cur() && false === RW_Site_Authority::provision() );
$au_rotate();
$au_g2 = RW_Site_Authority::provision();
rw_test( 'AUTH after rotating the key, provision() clears it with the new key\'s generation, so every earlier stamp is dead', is_string( $au_g2 ) && $au_g2 !== $au_gen && true === $au_cur()['writes_allowed'] && $au_g2 === $au_cur()['credential_generation'] && false === $au_ok( $au_s ) );
$au_s = $au_stamp( $au_cur() );
$au_k = $GLOBALS['au_key'];
$au_rotate();
rw_test( 'AUTH a key rotated but not yet provisioned denies (credential_unprovisioned) and kills earlier stamps', in_array( 'credential_unprovisioned', $au_cur()['reasons'], true ) && false === $au_ok( $au_s ) );
$GLOBALS['au_key'] = '';
rw_test( 'AUTH a missing key denies and cannot be provisioned', in_array( 'credential_unprovisioned', $au_cur()['reasons'], true ) && false === RW_Site_Authority::provision() );
$GLOBALS['au_key'] = $au_k;

// ---- P0-2 / defect 2: facts are loaded fresh and must match ----
rw_test( 'AUTH callers pass an id; a caller-supplied site object is not accepted', null === RW_Site_Authority::current( (object) array( 'id' => 81, 'status' => 'connected' ), $au_now ) );
$au_s = $au_stamp( $au_cur() );
$au_db->pdo->exec( "UPDATE {$au_st} SET status = 'suspended' WHERE id = 81" ); // Revoked by a writer that bypassed the hooks.
rw_test( 'AUTH a revocation the hooks missed is seen on the next read (fresh row, new epoch)', false === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
$au_db->pdo->exec( "UPDATE {$au_st} SET status = 'connected' WHERE id = 81" );
rw_test( 'AUTH and when the hooks-missed writer restores it, the stamp from before stays dead (drift raises the epoch each time)', true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
$au_s                            = $au_stamp( $au_cur() );
$GLOBALS['au_subs'][900]->status = 'cancelled';
rw_test( 'AUTH a cancelled subscription is read fresh and denied', in_array( 'subscription_not_active', $au_cur()['reasons'], true ) && false === $au_ok( $au_s ) );
$GLOBALS['au_subs'][900]->status   = 'active';
$GLOBALS['au_subs'][900]->customer = 99;
rw_test( 'AUTH a subscription that belongs to another customer is denied (authority_unavailable)', in_array( 'authority_unavailable', $au_cur()['reasons'], true ) && false === $au_cur()['writes_allowed'] );
$GLOBALS['au_subs'][900] = new RW_Test_Auth_Sub( 901, 'active', 'standard', 12 );
rw_test( 'AUTH a loader answer for a different subscription id is denied', in_array( 'authority_unavailable', $au_cur()['reasons'], true ) );
unset( $GLOBALS['au_subs'][900] );
rw_test( 'AUTH a missing subscription is denied', false === $au_cur()['writes_allowed'] && in_array( 'authority_unavailable', $au_cur()['reasons'], true ) );
$GLOBALS['au_subs'][900] = new RW_Test_Auth_Sub( 900, 'active', 'standard', 12 );
$au_db->pdo->exec( "UPDATE {$au_st} SET user_id = 0 WHERE id = 83" );
rw_test( 'AUTH a site with no valid customer id gets no snapshot (unbound)', null === $au_cur( 83 ) );
$au_db->pdo->exec( "UPDATE {$au_st} SET user_id = 14 WHERE id = 83" );
rw_test( 'AUTH an unknown site gets no snapshot', null === $au_cur( 84 ) );

// Credential rotation while a snapshot is being built.
$au_rot = null;
$au_proxy(
	static function ( $m, $a ) use ( &$au_rot, $au_st ) {
		if ( 'get_row' === $m && false !== strpos( (string) $a[0], $au_st ) && null === $au_rot ) {
			$GLOBALS['au_key'] = bin2hex( random_bytes( 20 ) );
			$au_rot            = RW_Site_Authority::provision();
		}
	}
);
$au_r = $au_cur();
$au_unproxy();
rw_test( 'AUTH a credential rotation during a snapshot is not missed: the result carries the new generation', is_string( $au_rot ) && $au_rot === $au_r['credential_generation'] );

// A writer landing between the first read and the facts.
$au_s    = $au_cur();
$au_once = false;
$au_proxy(
	static function ( $m, $a ) use ( &$au_once, $au_st ) {
		if ( 'get_row' === $m && false !== strpos( (string) $a[0], $au_st ) && ! $au_once ) {
			$au_once = true;
			RW_Site_Authority::end( 81, RW_Site_Authority::begin( 81 ) );
		}
	}
);
$au_r = $au_cur();
$au_unproxy();
rw_test( 'AUTH a writer landing while facts are read forces a retry onto the newer epoch', $au_r['site_epoch'] > $au_s['site_epoch'] && false === $au_ok( $au_stamp( $au_s ) ) && true === $au_ok( $au_stamp( $au_r ) ) );

// ---- P0-3 / defect 3: the security opt-in writer and capability binding ----
RW_Sites::$sites = array( (object) array( 'id' => 81, 'user_id' => 12, 'subscription_id' => 900, 'status' => 'connected', 'site_url' => 'https://shop.example.com' ) );
$GLOBALS['rw_filters']['rw_security_assessment_entitlement'] = static function () {
	return array( 'maintenance_plan' => 'standard' );
};
$au_s   = $au_stamp( $au_cur() );
$au_off = RW_Security_Assessments::configure( 81, false, 'off', array( 'user_id' => 12 ), $au_now );
RW_Security_Assessments::configure( 81, true, 'weekly', array( 'user_id' => 12 ), $au_now );
rw_test( 'AUTH security off then on (configure) with no read in between: the earlier stamp stays dead (defect 3)', is_array( $au_off ) && true === $au_cur()['writes_allowed'] && false === $au_ok( $au_s ) );
RW_Security_Assessments::configure( 81, false, 'off', array( 'user_id' => 12 ), $au_now );
rw_test( 'AUTH turning security checks off denies with security_not_enabled', false === $au_cur()['security_enabled'] && in_array( 'security_not_enabled', $au_cur()['reasons'], true ) );
RW_Security_Assessments::configure( 81, true, 'weekly', array( 'user_id' => 12 ), $au_now );
unset( $GLOBALS['rw_filters']['rw_security_assessment_entitlement'] );
$au_m = new ReflectionMethod( 'RW_Security_Assessments', 'upsert_settings' );
$au_m->setAccessible( true );
$au_e = $au_epoch();
$au_m->invoke( null, array( 'managed_site_id' => 81, 'last_run_id' => 7, 'updated_at' => '2027-01-01 00:00:00' ), $au_now );
rw_test( 'AUTH run telemetry in security settings is not an authority transition', $au_e === $au_epoch() && '7' === (string) $au_db->get_var( "SELECT last_run_id FROM {$au_sec} WHERE managed_site_id = 81" ) );
$au_s = $au_stamp( $au_cur() );
$au_m->invoke( null, array( 'managed_site_id' => 81, 'connector_state' => 'blocked', 'updated_at' => '2027-01-01 00:00:00' ), $au_now );
rw_test( 'AUTH a connector blocked by scope denies, and is a transition', false === $au_cur()['security_enabled'] && false === $au_ok( $au_s ) );
$au_m->invoke( null, array( 'managed_site_id' => 81, 'connector_state' => 'available', 'updated_at' => '2027-01-01 00:00:00' ), $au_now );

$au_opt = 'rw_site_profile_81';
$au_set = static function ( $value ) use ( $au_opt ) {
	$old = $GLOBALS['rw_options'][ $au_opt ] ?? false;
	RW_Site_Authority::before_update_option( $value, $au_opt, $old );
	$GLOBALS['rw_options'][ $au_opt ] = $value;
	RW_Site_Authority::after_option( $au_opt );
};
$au_s = $au_stamp( $au_cur() );
$au_set( $au_caps( 'disabled_by_owner' ) );
rw_test( 'AUTH the native-policy capability turned off by the owner denies and moves the epoch', false === $au_cur()['security_enabled'] && false === $au_ok( $au_s ) );
$au_set( array( 'profile' => array( 'capabilities' => array( array( 'id' => 'diagnostics.read', 'version' => 1, 'state' => 'enabled' ) ) ) ) );
rw_test( 'AUTH a non-empty profile without the capability grants nothing', false === $au_cur()['security_enabled'] && false === $au_cur()['writes_allowed'] );
$au_set( $au_caps() );
$au_e = $au_epoch();
RW_Site_Authority::before_update_option( $au_caps(), $au_opt, $au_caps() );
rw_test( 'AUTH an unchanged option write opens no transition (update_option() would not write)', 0 === $au_open() && $au_e === $au_epoch() );
RW_Site_Authority::before_update_option( $au_caps(), $au_opt, false );
rw_test( 'AUTH an update that becomes an add is left to the add_option hooks', 0 === $au_open() );
RW_Site_Authority::before_update_option( 'x', 'blogname', 'y' );
rw_test( 'AUTH unrelated options are ignored', 0 === $au_open() );
$au_s = $au_stamp( $au_cur() );
RW_Site_Authority::before_delete_option( $au_opt );
$au_mid = $au_cur();
unset( $GLOBALS['rw_options'][ $au_opt ] );
RW_Site_Authority::after_option( $au_opt );
rw_test( 'AUTH deleting the profile is a transition and then denies with no_site_profile', in_array( 'authority_transition', $au_mid['reasons'], true ) && in_array( 'no_site_profile', $au_cur()['reasons'], true ) && false === $au_ok( $au_s ) );
RW_Site_Authority::before_add_option( $au_opt );
$GLOBALS['rw_options'][ $au_opt ] = $au_caps();
RW_Site_Authority::after_option( $au_opt );
rw_test( 'AUTH adding it back is a transition too, and allows again', true === $au_cur()['writes_allowed'] && 0 === $au_open() );

// Woo subscription saves (status, plan, owner) fence every site of the subscription.
$au_s81 = $au_stamp( $au_cur() );
$au_s82 = $au_stamp( $au_cur( 82 ) );
$au_e83 = $au_epoch( 83 );
RW_Site_Authority::before_subscription_save( $GLOBALS['au_subs'][900] );
$au_mid                        = array( $au_cur(), $au_cur( 82 ) );
$GLOBALS['au_subs'][900]->plan = 'business';
RW_Site_Authority::after_subscription_save( $GLOBALS['au_subs'][900] );
rw_test( 'AUTH while a subscription saves, all its sites are denied', in_array( 'authority_transition', $au_mid[0]['reasons'], true ) && in_array( 'authority_transition', $au_mid[1]['reasons'], true ) );
rw_test( 'AUTH after the save both sites have new epochs and other subscriptions are untouched', false === $au_ok( $au_s81 ) && false === $au_ok( $au_s82, 82 ) && true === $au_cur()['writes_allowed'] && $au_e83 === $au_epoch( 83 ) );
$au_order       = new RW_Test_Auth_Sub( 900, 'processing', '', 12 );
$au_order->type = 'shop_order';
RW_Site_Authority::before_subscription_save( $au_order );
rw_test( 'AUTH an ordinary order save is not a subscription transition', 0 === $au_open() );
$au_e = $au_epoch();
RW_Test_Real_Sites::update_status_by_subscription( 900, 'connected', array() );
RW_Test_Real_Sites::update_user_by_subscription( 900, 12 );
rw_test( 'AUTH subscription-wide status and reassignment writers run in transitions for each site', $au_epoch() > $au_e && 0 === $au_open() );

// ---- Portal pause ----
$au_s     = $au_stamp( $au_cur() );
$au_sites = $au_db->get_results( "SELECT site_id, epoch FROM {$au_t} WHERE site_id > 0", ARRAY_A );
$au_pause = static function ( $v ) {
	$old = $GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ] ?? false;
	RW_Site_Authority::before_update_option( $v, RW_Site_Authority::PAUSE, $old );
	$GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ] = $v;
	RW_Site_Authority::after_option( RW_Site_Authority::PAUSE );
};
$au_pe = $au_cur()['portal_epoch'];
$au_pause( 1 );
$au_pause( 0 );
rw_test( 'AUTH pause then resume with no read: the portal epoch moved and old work does not revalidate', $au_cur()['portal_epoch'] >= $au_pe + 4 && false === $au_ok( $au_s ) && true === $au_cur()['writes_allowed'] );
rw_test( 'AUTH the pause is not fanned out to site epochs', $au_sites === $au_db->get_results( "SELECT site_id, epoch FROM {$au_t} WHERE site_id > 0", ARRAY_A ) );
$au_pause( 1 );
$au_p = $au_cur();
rw_test( 'AUTH while paused, writes are refused with portal_paused', false === $au_p['writes_allowed'] && true === $au_p['portal_paused'] && in_array( 'portal_paused', $au_p['reasons'], true ) );
$GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ] = 0; // Resumed by a writer that skipped the hooks.
rw_test( 'AUTH a resume that bypassed the hooks is reconciled as a new portal epoch', $au_cur()['portal_epoch'] > $au_p['portal_epoch'] && true === $au_cur()['writes_allowed'] );
RW_Site_Authority::before_update_option( 1, RW_Site_Authority::PAUSE, 0 );
rw_test( 'AUTH a portal transition (pause write in progress) denies every site', in_array( 'authority_transition', $au_cur( 83 )['reasons'], true ) );
$GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ] = 1;
RW_Site_Authority::after_option( RW_Site_Authority::PAUSE );
$au_pause( 0 );

// ---- P0-4 / defects 4-6: row loss, restore, corruption ----
$au_s = $au_stamp( $au_cur() );
$au_db->pdo->exec( "DELETE FROM {$au_t} WHERE site_id = 81" );
$au_n = $au_cur();
rw_test( 'AUTH a deleted site row comes back above every epoch ever issued; the old stamp is refused (defect 4)', is_array( $au_n ) && $au_n['site_epoch'] > $au_s['site_epoch'] && false === $au_ok( $au_s ) && true === $au_ok( $au_stamp( $au_n ) ) );
$au_s = $au_stamp( $au_cur() );
$au_db->pdo->exec( "DELETE FROM {$au_t} WHERE site_id = 0" );
rw_test( 'AUTH a lost portal row holds every site until provision()', null === $au_cur() && null === $au_cur( 83 ) && false === $au_ok( $au_s ) );
rw_test( 'AUTH with site rows still present, provision() needs the operator to confirm a rotated key', false === RW_Site_Authority::provision() );
$au_rotate();
$au_g3 = RW_Site_Authority::provision( true );
rw_test( 'AUTH re-provisioning gives a new generation; old stamps stay dead', is_string( $au_g3 ) && $au_g3 === $au_cur()['credential_generation'] && false === $au_ok( $au_s ) && true === $au_cur()['writes_allowed'] );
$au_s    = $au_stamp( $au_cur() );
$au_snap = $au_db->get_results( "SELECT * FROM {$au_t}", ARRAY_A );
$au_rotate();
RW_Site_Authority::provision(); // A later state...
$au_db->pdo->exec( "DELETE FROM {$au_t}" );
foreach ( $au_snap as $au_row ) { // ...then the table is restored from the earlier backup...
	$au_db->insert( $au_t, $au_row );
}
$au_old_key = $GLOBALS['au_key'];
rw_test( 'AUTH (the restored table does not accept the old stamp while the current key differs from the restored generation)', false === $au_ok( $au_s ) );
$au_rotate();
RW_Site_Authority::provision(); // ...and the required post-restore step runs.
rw_test( 'AUTH after a restore, provision() kills stamps the restored rows would otherwise accept', false === $au_ok( $au_s ) && true === $au_cur()['writes_allowed'] );
$au_db->pdo->exec( "UPDATE {$au_t} SET epoch = 0 WHERE site_id = 83" );
rw_test( 'AUTH a corrupt epoch 0 fails closed (defect 6)', null === $au_cur( 83 ) );
$au_db->pdo->exec( "UPDATE {$au_t} SET epoch = -4 WHERE site_id = 83" );
rw_test( 'AUTH a negative epoch fails closed', null === $au_cur( 83 ) );
$au_db->pdo->exec( "UPDATE {$au_t} SET epoch = 3 WHERE site_id = 83" );
$au_db->pdo->exec( "UPDATE {$au_t} SET issued = " . RW_Site_Authority::MAX_EPOCH . ' WHERE site_id = 0' );
$au_x = RW_Site_Authority::begin( 82 );
rw_test( 'AUTH an exhausted epoch counter cannot raise: the writer is fenced and every read fails closed', is_string( $au_x ) && null === $au_cur( 82 ) && '' !== (string) get_option( RW_Site_Authority::DEGRADED, '' ) );
$au_db->pdo->exec( "DELETE FROM {$au_tr}" );
$au_db->pdo->exec( "UPDATE {$au_t} SET issued = 100000 WHERE site_id = 0" );
$au_rotate();
RW_Site_Authority::provision();
$au_db->pdo->exec( "UPDATE {$au_t} SET credential_generation = '' WHERE site_id = 0" );
rw_test( 'AUTH a portal row without a credential generation denies with credential_unprovisioned', in_array( 'credential_unprovisioned', $au_cur()['reasons'], true ) && RW_Site_Authority::NIL_GEN === $au_cur()['credential_generation'] && false === $au_cur()['writes_allowed'] );
RW_Site_Authority::provision(); // The stored generation ('') differs from the key's, so this re-publishes it.

// ---- ABA: compare-and-swap on epoch AND fingerprint ----
$au_s  = $au_cur();
$au_fp = (string) $au_db->get_var( "SELECT fingerprint FROM {$au_t} WHERE site_id = 81" );
RW_Site_Authority::end( 81, RW_Site_Authority::begin( 81 ) );
$au_e = $au_epoch();
$au_db->pdo->exec( "UPDATE {$au_t} SET fingerprint = '{$au_fp}' WHERE site_id = 81" ); // Same fingerprint, higher epoch.
$au_m = new ReflectionMethod( 'RW_Site_Authority', 'reconcile' );
$au_m->setAccessible( true );
$au_m->invoke( null, 81, array( 'epoch' => $au_s['site_epoch'], 'fingerprint' => $au_fp, 'credential_generation' => '' ), 'f0' );
rw_test( 'AUTH a stale compare-and-swap with the right fingerprint but an old epoch changes nothing', $au_fp === (string) $au_db->get_var( "SELECT fingerprint FROM {$au_t} WHERE site_id = 81" ) && $au_e === $au_epoch() && false === $au_ok( $au_stamp( $au_s ) ) );

// ---- Strict stamps ----
$au_s   = $au_stamp( $au_cur() );
$au_bad = array(
	'another installation'           => array( 'installation_id' => '00000000-0000-4000-8000-000000000000' ),
	'the nil installation'           => array( 'installation_id' => RW_Site_Authority::NIL_UUID ),
	'an uppercase installation'      => array( 'installation_id' => strtoupper( RW_SECURITY_INSTALLATION_ID ) ),
	'another site'                   => array( 'portal_site_id' => 82 ),
	'another tenant'                 => array( 'tenant_id' => 13 ),
	'another subscription'           => array( 'subscription_id' => 901 ),
	'an older credential generation' => array( 'credential_generation' => $au_gen ),
	'the nil generation'             => array( 'credential_generation' => RW_Site_Authority::NIL_GEN ),
	'a future site epoch'            => array( 'site_epoch' => $au_s['site_epoch'] + 1 ),
	'a string epoch'                 => array( 'site_epoch' => (string) $au_s['site_epoch'] ),
	'a float epoch'                  => array( 'site_epoch' => (float) $au_s['site_epoch'] ),
	'epoch 0'                        => array( 'portal_epoch' => 0 ),
	'an epoch above 2^53-1'          => array( 'portal_epoch' => PHP_INT_MAX ),
);
foreach ( $au_bad as $au_what => $au_patch ) {
	rw_test( "AUTH a stamp with {$au_what} is refused", false === $au_ok( array_merge( $au_s, $au_patch ) ) );
}
foreach ( RW_Site_Authority::BINDING as $au_k ) {
	$au_x = $au_s;
	unset( $au_x[ $au_k ] );
	$au_y          = $au_s;
	$au_y[ $au_k ] = null;
	rw_test( "AUTH a stamp missing or nulling {$au_k} is refused", false === $au_ok( $au_x ) && false === $au_ok( $au_y ) );
}
rw_test( 'AUTH a stamp for site 81 does not authorise site 82, and no stamp is refused', false === $au_ok( $au_s, 82 ) && false === $au_ok( null ) && false === $au_ok( array() ) && true === $au_ok( $au_s ) );
rw_test( 'AUTH invalid site ids give no authority', null === $au_cur( 0 ) && null === $au_cur( -81 ) && null === $au_cur( '081' ) && null === $au_cur( '81 ' ) && null === $au_cur( 81.0 ) && null === $au_cur( array( 81 ) ) && null === $au_cur( null ) );
$au_u = new ReflectionMethod( 'RW_Site_Authority', 'snapshot' );
$au_u->setAccessible( true );
$au_v = $au_u->invoke( null, array( 'site_id' => 81, 'tenant_id' => 12, 'subscription_id' => 900, 'reasons' => array(), 'security_enabled' => true, 'paused' => false, 'installation_id' => '' ), 5, array( 'epoch' => 5, 'credential_generation' => RW_Site_Authority::key_generation() ), false );
rw_contract_sample( 'security-authority.v1', 'installation-unknown', $au_v );
rw_test( 'AUTH an unknown installation gives the nil UUID and installation_unknown, never an allow', RW_Site_Authority::NIL_UUID === $au_v['installation_id'] && array( 'installation_unknown' ) === $au_v['reasons'] && false === $au_v['writes_allowed'] );
$GLOBALS['rw_options']['rw_site_profile_81'] = $au_caps( 'available_not_enabled' );
rw_contract_sample( 'security-authority.v1', 'security-not-enabled', $au_cur() );
$GLOBALS['rw_options']['rw_site_profile_81'] = $au_caps();

// ---- Topology evidence (P0-5) ----
$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_';
	public function prepare( $q, ...$a ) {
		return vsprintf( str_replace( '%s', "'%s'", $q ), $a );
	}
	public function get_var( $q ) {
		if ( false !== strpos( $q, 'SHA2' ) ) {
			return str_repeat( 'ab', 32 );
		}
		return false !== strpos( $q, 'site_authority' ) ? 'InnoDB' : 'MyISAM';
	}
};
$au_rep = RW_Site_Authority::storage_report();
$au_unproxy();
rw_test( 'AUTH storage_report() gives a hashed storage id and the engines, and flags non-InnoDB tables', is_array( $au_rep ) && str_repeat( 'ab', 32 ) === $au_rep['storage_id'] && 'InnoDB' === $au_rep['engines']['site_authority'] && false === $au_rep['all_innodb'] && false === strpos( (string) wp_json_encode( $au_rep ), 'example' ) );

// ---- QA M3: HPOS order caches are dropped before a subscription load ----
eval( 'namespace Automattic\\WooCommerce\\Caches; class OrderCache { public $removed = array(); public function remove( $id ) { $this->removed[] = $id; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test only.
eval( 'namespace Automattic\\WooCommerce\\Internal\\DataStores\\Orders; class OrdersTableDataStore { public $cleared = array(); public function clear_cached_data( $ids ) { $this->cleared[] = $ids; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test only.
$GLOBALS['au_container'] = array(
	'Automattic\\WooCommerce\\Caches\\OrderCache' => new \Automattic\WooCommerce\Caches\OrderCache(),
	'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore' => new \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore(),
);
if ( ! function_exists( 'wc_get_container' ) ) {
	function wc_get_container() {
		return new class() {
			public function get( $id ) {
				return $GLOBALS['au_container'][ $id ];
			}
		};
	}
}
RW_Site_Authority::forget_cached_order( 900 );
rw_test( 'AUTH on HPOS the order cache and the orders-table data store cache are both cleared for the subscription (QA M3)', array( 900 ) === $GLOBALS['au_container']['Automattic\\WooCommerce\\Caches\\OrderCache']->removed && array( array( 900 ) ) === $GLOBALS['au_container']['Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore']->cleared );
$au_m = new ReflectionMethod( 'RW_Site_Authority', 'load_subscription' );
$au_m->setAccessible( true );
$au_l                                   = RW_Site_Authority::$subscription_loader;
RW_Site_Authority::$subscription_loader = null;
$au_m->invoke( null, 901 );
RW_Site_Authority::$subscription_loader = $au_l;
rw_test( 'AUTH the default subscription loader clears those caches before loading', in_array( 901, $GLOBALS['au_container']['Automattic\\WooCommerce\\Caches\\OrderCache']->removed, true ) );

// ---- Registration ----
$GLOBALS['rw_scheduled']['rw_site_authority_recover'] = time() + 60; // Left behind by the caab3cf draft.
$au_before = count( $GLOBALS['rw_actions'] ?? array() );
RW_Site_Authority::register();
$au_hooks = array_slice( array_column( $GLOBALS['rw_actions'], 'hook' ), $au_before );
rw_test( 'AUTH register() hooks option add/update/delete, Woo subscription saves and shutdown, and schedules nothing', array( 'add_option', 'added_option', 'updated_option', 'delete_option', 'deleted_option', 'woocommerce_before_subscription_object_save', 'woocommerce_after_subscription_object_save', 'woocommerce_before_order_object_save', 'woocommerce_after_order_object_save', 'shutdown' ) === $au_hooks && false === wp_next_scheduled( 'rw_site_authority_recover' ) );

RW_Site_Authority::$option_reader       = null;
RW_Site_Authority::$subscription_loader = null;
RW_Site_Authority::$key_reader          = null;
RW_Sites::$sites                        = array();
unset( $GLOBALS['rw_options'][ RW_Site_Authority::DEGRADED ], $GLOBALS['rw_options'][ RW_Site_Authority::PAUSE ], $GLOBALS['au_subs'] );
$GLOBALS['wpdb'] = $au_saved;
@unlink( $au_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
