<?php
/**
 * RW_Authority_Publisher against a real MySQL/MariaDB (InnoDB) with
 * several connections. Runs in its own process:
 *   RW_AUTHORITY_TEST_DSN='mysql:host=127.0.0.1;port=3308;dbname=rw_authority_test;charset=utf8mb4' \
 *   RW_AUTHORITY_TEST_USER=root RW_AUTHORITY_TEST_PASS=... php tests/authority-publisher-db.php
 * Without a DSN it skips, unless RW_AUTHORITY_TEST_REQUIRED=1 (CI), which fails.
 *
 * Flow's consumer is emulated with the same locking reads and checks as
 * RWF_Security_Authority_Fence::lock_and_match (Flow #15, 3e94204d); the
 * real class is paired by Grok.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$dsn = (string) getenv( 'RW_AUTHORITY_TEST_DSN' );
if ( '' === $dsn ) {
	if ( '1' === getenv( 'RW_AUTHORITY_TEST_REQUIRED' ) ) {
		fwrite( STDERR, "RW_AUTHORITY_TEST_DSN is required\n" );
		exit( 1 );
	}
	echo "Authority publisher DB tests skipped (no RW_AUTHORITY_TEST_DSN)\n";
	exit( 0 );
}
define( 'ABSPATH', __DIR__ . '/' );
function maybe_serialize( $d ) {
	return is_array( $d ) || is_object( $d ) ? serialize( $d ) : $d; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- test stub.
}
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-authority.php';
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-authority-publisher.php';
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-authority-scheduled.php';

$GLOBALS['pd_fail'] = 0;
function pd_test( $name, $ok ) {
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'PUB ' . $name . "\n";
	if ( ! $ok ) {
		echo '     last publisher error: ' . RW_Authority_Publisher::$last_error . "\n";
		++$GLOBALS['pd_fail'];
	}
}
function pd_connect() {
	$pdo = new PDO( (string) getenv( 'RW_AUTHORITY_TEST_DSN' ), (string) getenv( 'RW_AUTHORITY_TEST_USER' ), (string) getenv( 'RW_AUTHORITY_TEST_PASS' ), array( PDO::ATTR_PERSISTENT => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
	$pdo->exec( 'SET SESSION innodb_lock_wait_timeout = 2' );
	return $pdo;
}

/** A $wpdb stand-in on its own connection (as WordPress has its own). */
final class PD_Wpdb {
	public $prefix  = 'wp_';
	public $options = 'wp_options';
	public $pdo;
	public $fake_storage = null;
	public function __construct() {
		$this->pdo = pd_connect();
	}
	public function get_var( $q ) {
		if ( null !== $this->fake_storage && false !== strpos( $q, 'SHA2' ) ) {
			return $this->fake_storage;
		}
		$v = $this->pdo->query( $q )->fetchColumn();
		return false === $v ? null : $v;
	}
	public function get_col( $q ) {
		return $this->pdo->query( $q )->fetchAll( PDO::FETCH_COLUMN );
	}
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) {
			$a = $a[0];
		}
		foreach ( $a as $v ) {
			$q = preg_replace( '/%[sd]/', is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ), $q, 1 );
		}
		return $q;
	}
}

$admin = pd_connect();
if ( isset( $argv[1] ) && in_array( $argv[1], array( '--release', '--operator-release', '--woo-crash', '--woo-save' ), true ) ) {
	// Child process: only the release, on its own connections (D2 starvation test).
	$GLOBALS['pd_child'] = true;
}
if ( empty( $GLOBALS['pd_child'] ) ) {
	foreach ( array( 'wp_rwf_sec_authority_portal', 'wp_rwf_sec_authority_installation', 'wp_rwf_sec_authority_site', 'wp_rw_authority_transitions', 'wp_rw_authority_generations', 'wp_rw_managed_sites', 'wp_rw_security_sites', 'wp_options', 'pd_scratch', 'pd_tr_hidden', 'pd_subs', 'wp_rw_authority_events', 'wp_rw_authority_marker_outbox', 'wp_rw_authority_site_tenants' ) as $t ) {
		$admin->exec( "DROP TABLE IF EXISTS {$t}" );
	}
	foreach ( RW_Authority_Publisher::schema( 'wp_' ) as $ddl ) {
		$admin->exec( $ddl );
	}
	$admin->exec( 'CREATE TABLE wp_rw_managed_sites (id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, subscription_id bigint unsigned NOT NULL, status varchar(20) NOT NULL, site_name varchar(100) NOT NULL DEFAULT \'\', updated_at datetime NULL, PRIMARY KEY (id)) ENGINE=InnoDB' );
	$admin->exec( 'CREATE TABLE wp_rw_security_sites (managed_site_id bigint unsigned NOT NULL, enabled tinyint NOT NULL DEFAULT 0, connector_state varchar(16) NOT NULL DEFAULT \'unknown\', PRIMARY KEY (managed_site_id)) ENGINE=InnoDB' );
	$admin->exec( 'CREATE TABLE wp_options (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT \'yes\', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)) ENGINE=InnoDB' );
	$admin->exec( "INSERT INTO wp_rw_managed_sites (id, user_id, subscription_id, status) VALUES (81, 12, 900, 'connected'), (82, 12, 900, 'connected'), (83, 14, 901, 'connected')" );
	$admin->exec( "INSERT INTO wp_rw_security_sites (managed_site_id, enabled, connector_state) VALUES (81, 1, 'available'), (82, 1, 'available'), (83, 1, 'available')" );
	$admin->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('rw_portal_remote_actions_paused', '0')" );
	$admin->exec( 'DROP TABLE IF EXISTS pd_subs' );
	$admin->exec( 'CREATE TABLE pd_subs (id bigint unsigned NOT NULL, status varchar(20) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB' );
	$admin->exec( "INSERT INTO pd_subs (id, status) VALUES (900, 'active'), (901, 'active'), (905, 'active')" );
	$admin->exec( "INSERT INTO wp_rw_managed_sites (id, user_id, subscription_id, status) VALUES (91, 20, 905, 'connected'), (92, 20, 905, 'connected'), (93, 20, 905, 'connected')" );
	$admin->exec( "INSERT INTO wp_rw_security_sites (managed_site_id, enabled, connector_state) VALUES (91, 1, 'available'), (92, 1, 'available'), (93, 1, 'available')" );
}

$GLOBALS['wpdb'] = new PD_Wpdb();
const PD_INSTALL = '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
$GLOBALS['pd_gen'] = str_repeat( 'a1', 16 );
RW_Authority_Publisher::$prefix         = 'wp_';
RW_Authority_Publisher::$pdo_factory    = 'pd_connect';
RW_Authority_Publisher::$installation   = static function () {
	return PD_INSTALL;
};
RW_Authority_Publisher::$key_generation = static function () {
	return $GLOBALS['pd_gen'];
};
RW_Authority_Publisher::$paused         = static function () {
	return '1' === (string) $GLOBALS['wpdb']->get_var( "SELECT option_value FROM wp_options WHERE option_name = 'rw_portal_remote_actions_paused'" );
};
// Fresh committed facts, read on the WordPress connection (not the publisher's).
RW_Authority_Publisher::$facts_loader = static function ( $id ) {
	$w = $GLOBALS['wpdb']->pdo;
	$s = $w->query( 'SELECT * FROM wp_rw_managed_sites WHERE id = ' . (int) $id )->fetch( PDO::FETCH_ASSOC );
	$c = $w->query( 'SELECT * FROM wp_rw_security_sites WHERE managed_site_id = ' . (int) $id )->fetch( PDO::FETCH_ASSOC );
	if ( ! $s ) {
		return null;
	}
	$sec = $c && '1' === (string) $c['enabled'] && 'blocked' !== $c['connector_state'];
	return array(
		'tenant_id'        => (int) $s['user_id'],
		'subscription_id'  => (int) $s['subscription_id'],
		'installation_id'  => PD_INSTALL,
		'security_enabled' => $sec,
		'writes_allowed'   => 'connected' === $s['status'] && $sec && 'active' === $w->query( 'SELECT status FROM pd_subs WHERE id = ' . (int) $s['subscription_id'] )->fetchColumn(),
		'paused'           => false,
		'fingerprint'      => hash( 'sha256', serialize( array( $s, $c ) ) ),
	);
};

if ( ! empty( $GLOBALS['pd_child'] ) ) {
	$GLOBALS['pd_gen'] = (string) $argv[3];
	RW_Authority_Publisher::$pdo_factory = static function () {
		$c = pd_connect();
		$c->exec( 'SET SESSION innodb_lock_wait_timeout = 10' ); // Waits for the writer's T2 to finish.
		return $c;
	};
	if ( '--woo-crash' === $argv[1] ) {
		RW_Authority_Publisher::woo_before_save( (int) $argv[2] ); // T1 + lease, then the PHP process dies mid-save.
		echo "leased\n";
		exit( 1 );
	}
	if ( '--woo-save' === $argv[1] ) {
		$GLOBALS['wpdb'] = new PD_Wpdb();
		echo pd_woo_save( (int) $argv[2], static function () {} ) ? "saved\n" : "aborted\n";
		exit( 0 );
	}
	$ok = '--operator-release' === $argv[1] ? RW_Authority_Publisher::operator_release( (string) $argv[2] ) : RW_Authority_Publisher::release( (string) $argv[2] );
	echo ( $ok ? 'released' : 'refused:' . RW_Authority_Publisher::$last_error ) . "\n";
	exit( 0 );
}

/**
 * WC_Abstract_Order::save() as WooCommerce 11.3 runs it: the before-save
 * action inside try; an Exception is caught and logged, the datastore write
 * and the after-save action are skipped, and the id is still returned.
 */
function pd_woo_save( $sub, callable $datastore_write ) {
	try {
		RW_Authority_Publisher::woo_before_save( $sub );
		$datastore_write();
		RW_Authority_Publisher::woo_after_save( $sub );
	} catch ( Exception $e ) {
		$GLOBALS['pd_woo_logged'][] = $e->getMessage();
		return false;
	}
	return true;
}
/**
 * Modelled on WooCommerce 11.3: WC_Order::save() calls parent::save()
 * (WC_Abstract_Order: before-save action in try, exception swallowed,
 * datastore write skipped) and then status_transition() unconditionally.
 */
class PD_Fake_Subscription {
	protected $status_transition = false;
	protected $changes           = array();
	protected $id;
	protected $status;
	public function __construct( $id, $status ) {
		$this->id     = $id;
		$this->status = $status;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_status() {
		return isset( $this->changes['status'] ) ? $this->changes['status'] : $this->status;
	}
	public function update_status( $to ) {
		$this->changes['status']  = $to;
		$this->status_transition = array( 'from' => $this->status, 'to' => $to );
		$this->save();
	}
	public function save() {
		try {
			RW_Authority_Publisher::woo_before_save( $this->id, $this );
			if ( isset( $this->changes['status'] ) ) {
				pd_set_sub( $this->id, $this->changes['status'] );
				$this->status = $this->changes['status'];
			}
			$this->changes = array();
			RW_Authority_Publisher::woo_after_save( $this->id );
		} catch ( Exception $e ) {
			$GLOBALS['pd_woo_logged'][] = $e->getMessage(); // Swallowed, as WooCommerce does.
		}
		$this->status_transition();
		return $this->id;
	}
	protected function status_transition() {
		$t                       = $this->status_transition;
		$this->status_transition = false;
		if ( $t ) {
			$GLOBALS['pd_transitions'][] = $t['from'] . '>' . $t['to']; // woocommerce_subscription_status_* hooks.
		}
	}
}
function do_action( $hook, ...$args ) {
	$GLOBALS['pd_actions'][] = array( $hook, $args );
}
function pd_set_sub( $id, $status ) {
	$GLOBALS['wpdb']->pdo->exec( "UPDATE pd_subs SET status = '" . $status . "' WHERE id = " . (int) $id ); // Woo's datastore write, on WordPress's connection.
}
function pd_events( $code ) {
	return (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_events WHERE code = '" . $code . "'" );
}
function pd_reset_tokens() {
	foreach ( $GLOBALS['admin']->query( 'SELECT token FROM wp_rw_authority_transitions' )->fetchAll( PDO::FETCH_COLUMN ) as $tok ) {
		RW_Authority_Publisher::operator_release( (string) $tok );
	}
}
function pd_child( $mode, $arg ) {
	$p = proc_open( array( PHP_BINARY, __FILE__, $mode, (string) $arg, $GLOBALS['pd_gen'] ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	return array( $p, $pipes );
}
function pd_child_end( $c ) {
	$out = trim( (string) stream_get_contents( $c[1][1] ) );
	stream_get_contents( $c[1][2] );
	proc_close( $c[0] );
	return $out;
}

/** Flow #15's lock_and_match checks, on a separate connection. */
function pd_admit( $stamp ) {
	$c = pd_connect();
	$c->beginTransaction();
	$p = $c->query( 'SELECT portal_epoch, paused, ready FROM wp_rwf_sec_authority_portal WHERE id = 1 FOR UPDATE' )->fetch( PDO::FETCH_ASSOC );
	$i = $c->prepare( 'SELECT credential_generation, enabled FROM wp_rwf_sec_authority_installation WHERE installation_id = ? FOR UPDATE' );
	$i->execute( array( $stamp['installation_id'] ) );
	$i = $i->fetch( PDO::FETCH_ASSOC );
	$s = $c->prepare( 'SELECT * FROM wp_rwf_sec_authority_site WHERE site_id = ? FOR UPDATE' );
	$s->execute( array( $stamp['portal_site_id'] ) );
	$s  = $s->fetch( PDO::FETCH_ASSOC );
	$ok = $p && $i && $s && (string) $stamp['portal_epoch'] === (string) $p['portal_epoch'] && '0' === (string) $p['paused'] && '1' === (string) $p['ready']
		&& $stamp['credential_generation'] === $i['credential_generation'] && '1' === (string) $i['enabled']
		&& $stamp['credential_generation'] === $s['credential_generation'] && $stamp['installation_id'] === $s['installation_id']
		&& '1' === (string) $s['security_enabled'] && '1' === (string) $s['writes_allowed']
		&& (string) $stamp['site_epoch'] === (string) $s['site_epoch'] && (string) $stamp['portal_epoch'] === (string) $s['portal_epoch']
		&& (string) $stamp['tenant_id'] === (string) $s['tenant_id'] && (string) $stamp['subscription_id'] === (string) $s['subscription_id'];
	$c->rollBack();
	return $ok;
}
/** The stamp a snapshot would carry for the site's current grant. */
function pd_stamp( $site_id ) {
	global $admin;
	$s = $admin->query( 'SELECT * FROM wp_rwf_sec_authority_site WHERE site_id = ' . (int) $site_id )->fetch( PDO::FETCH_ASSOC );
	return $s ? array( 'installation_id' => $s['installation_id'], 'portal_site_id' => (int) $s['site_id'], 'tenant_id' => (int) $s['tenant_id'], 'subscription_id' => (int) $s['subscription_id'], 'site_epoch' => (int) $s['site_epoch'], 'portal_epoch' => (int) $s['portal_epoch'], 'credential_generation' => $s['credential_generation'] ) : null;
}
function pd_val( $sql ) {
	global $admin;
	return $admin->query( $sql )->fetchColumn();
}
/** mutate() is private (typed writers only); tests reach it directly. */
function pd_mutate( $scope, $source ) {
	$m = new ReflectionMethod( 'RW_Authority_Publisher', 'mutate' );
	$m->setAccessible( true );
	return $m->invoke( null, $scope, $source, 'test' );
}
function pd_noop() {
	return static function () {};
}

// ---- Unprovisioned: every writer's T1 fails and the source is untouched ----
pd_test( 'before provisioning, update_site is refused and the source is untouched', false === RW_Authority_Publisher::update_site( 81, array( 'status' => 'suspended' ) ) && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 81' ) );
pd_test( 'before provisioning, set_security is refused', false === RW_Authority_Publisher::set_security( 81, array( 'enabled' => 0 ) ) && '1' === (string) pd_val( 'SELECT enabled FROM wp_rw_security_sites WHERE managed_site_id = 81' ) );
pd_test( 'before provisioning, the pause option is refused', false === RW_Authority_Publisher::set_option( 'rw_portal_remote_actions_paused', 1 ) && '0' === pd_val( "SELECT option_value FROM wp_options WHERE option_name = 'rw_portal_remote_actions_paused'" ) );
pd_test( 'before provisioning, a profile option is refused', false === RW_Authority_Publisher::set_option( 'rw_site_profile_81', array( 'x' => 1 ) ) && false === pd_val( "SELECT option_id FROM wp_options WHERE option_name = 'rw_site_profile_81'" ) );
pd_test( 'before provisioning, key adoption is refused and nothing is recorded', false === RW_Authority_Publisher::adopt_rotated_key() && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );

// ---- Provision and first grants ----
RW_Authority_Publisher::$marker_outbox = true; // MK N4: provisioning publishes the initial marker state.
$pd_prov = RW_Authority_Publisher::provision();
RW_Authority_Publisher::$marker_outbox = null;
$pd_mk0 = $admin->query( 'SELECT scope, state FROM wp_rw_authority_marker_outbox ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC );
pd_test( 'MK N4 provision() records the initial installation and portal grants, then every site it publishes', count( $pd_mk0 ) >= 2 && array( 'installation', 'grant' ) === array_values( $pd_mk0[0] ) && array( 'portal', 'grant' ) === array_values( $pd_mk0[1] ) && count( $pd_mk0 ) - 2 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rwf_sec_authority_site' ) );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
pd_test( 'provision() creates the portal and installation rows and records the generation', true === $pd_prov && '1' === (string) pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' ) && $GLOBALS['pd_gen'] === pd_val( 'SELECT credential_generation FROM wp_rwf_sec_authority_installation' ) && '1' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_generations' ) );
pd_test( 'provision() refuses a second run', false === RW_Authority_Publisher::provision() );
foreach ( array( 81, 82, 83 ) as $pd_id ) {
	pd_mutate( array( 'type' => 'site', 'site_id' => $pd_id ), pd_noop() );
}
$pd_s = pd_stamp( 81 );
pd_test( 'a site with current facts gets a grant Flow admits', true === pd_admit( $pd_s ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && '0' === (string) pd_val( 'SELECT open_transitions FROM wp_rwf_sec_authority_site WHERE site_id = 81' ) );

// ---- Deny first: during T2 the shared row already denies ----
$pd_mid = array();
RW_Authority_Publisher::$barrier = static function ( $step ) use ( &$pd_mid, $pd_s ) {
	if ( 't2_locked' === $step ) {
		$pd_mid['old'] = pd_admit( $pd_s );
		$pd_mid['row'] = pd_val( 'SELECT writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = 81' );
	}
};
$pd_r                            = RW_Authority_Publisher::update_site( 81, array( 'status' => 'suspended' ) );
RW_Authority_Publisher::$barrier = null;
pd_test( 'while the source write is in progress, Flow refuses the old stamp and the shared row denies', true === $pd_r && false === $pd_mid['old'] && '0' === (string) $pd_mid['row'] );
pd_test( 'after the suspend commits, the republished grant denies on the fresh facts', 'suspended' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 81' ) && '0' === (string) pd_val( 'SELECT writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = 81' ) && false === pd_admit( pd_stamp( 81 ) ) );
RW_Authority_Publisher::update_site( 81, array( 'status' => 'connected' ) );
pd_test( 'reconnecting grants again at a new epoch; the pre-suspension stamp stays refused', true === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( $pd_s ) );

// ---- Overlapping portal and site transitions ----
$pd_s   = pd_stamp( 81 );
$pd_mid = null;
RW_Authority_Publisher::$barrier = static function ( $step ) use ( &$pd_mid ) {
	if ( 'after_t1' === $step && null === $pd_mid ) {
		$pd_mid                          = 'inner';
		$outer                           = RW_Authority_Publisher::$barrier;
		RW_Authority_Publisher::$barrier = null;
		RW_Authority_Publisher::update_site( 82, array( 'site_name' => 'during pause' ) ); // A whole site writer runs inside the portal transition.
		$pd_mid                          = pd_val( 'SELECT writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = 82' );
		RW_Authority_Publisher::$barrier = $outer;
	}
};
RW_Authority_Publisher::set_option( 'rw_portal_remote_actions_paused', 1 );
RW_Authority_Publisher::$barrier = null;
pd_test( 'a site writer finishing inside an open portal transition does not publish an allow', '0' === (string) $pd_mid );
pd_test( 'the pause is committed, every site is refused, and no transition is left open', '1' === (string) pd_val( 'SELECT paused FROM wp_rwf_sec_authority_portal' ) && false === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( $pd_s ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
RW_Authority_Publisher::set_option( 'rw_portal_remote_actions_paused', 0 );
pd_test( 'resuming republishes every site at the new portal epoch; stamps from before the pause stay refused', true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 83 ) ) && false === pd_admit( $pd_s ) );

// ---- Owned recovery: a stalled writer released before T2 cannot commit ----
$pd_s = pd_stamp( 81 );
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 'after_t1' === $step ) {
		$token                  = pd_val( 'SELECT token FROM wp_rw_authority_transitions LIMIT 1' );
		$GLOBALS['pd_released'] = RW_Authority_Publisher::release( (string) $token ); // From another connection while the writer is stalled.
	}
};
$pd_r                            = RW_Authority_Publisher::update_site( 81, array( 'status' => 'suspended' ) );
RW_Authority_Publisher::$barrier = null;
pd_test( 'releasing a stalled writer before its T2 closes the transition and republishes', true === $GLOBALS['pd_released'] );
pd_test( 'the resumed writer finds its token gone and does not change the source', false === $pd_r && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 81' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( $pd_s ) );

// A writer inside T2 holds its token lock: release must wait and gives up.
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 't2_locked' === $step ) {
		$token                  = pd_val( 'SELECT token FROM wp_rw_authority_transitions LIMIT 1' );
		$t0                     = microtime( true );
		$GLOBALS['pd_released'] = RW_Authority_Publisher::release( (string) $token );
		$GLOBALS['pd_waited']   = microtime( true ) - $t0;
	}
};
$pd_r                            = RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'in t2' ) );
RW_Authority_Publisher::$barrier = null;
pd_test( 'release cannot take a token from a writer inside T2 (it waits on the token lock, then gives up)', false === $GLOBALS['pd_released'] && $GLOBALS['pd_waited'] >= 1.5 );
pd_test( 'that writer then commits normally and closes its own transition', true === $pd_r && 'in t2' === pd_val( 'SELECT site_name FROM wp_rw_managed_sites WHERE id = 81' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );

// A crashed writer (T1 only) stays denied; age never clears it.
$pd_c = pd_connect();
$pd_m = new ReflectionMethod( 'RW_Authority_Publisher', 't1' );
$pd_m->setAccessible( true );
$pd_tok = $pd_m->invoke( null, $pd_c, array( 'type' => 'site', 'site_id' => 83 ), 'crashed' );
$admin->exec( 'UPDATE wp_rw_authority_transitions SET started_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR' );
$pd_ab = RW_Authority_Publisher::abandoned( 900 );
pd_test( 'a crashed writer leaves site 83 denied; abandoned() reports it and deletes nothing', false === pd_admit( pd_stamp( 83 ) ) && 1 === count( $pd_ab ) && '83' === (string) $pd_ab[0]['site_id'] && '1' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
RW_Authority_Publisher::update_site( 83, array( 'site_name' => 'other writer' ) );
pd_test( 'another writer on that site closes only its own transition; the crashed one still denies', false === pd_admit( pd_stamp( 83 ) ) && '1' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
pd_test( 'an owned release of the crashed token restores the grant', true === RW_Authority_Publisher::release( (string) $pd_tok ) && true === pd_admit( pd_stamp( 83 ) ) );
pd_test( 'releasing it twice does nothing (no double count)', false === RW_Authority_Publisher::release( (string) $pd_tok ) && '0' === (string) pd_val( 'SELECT open_transitions FROM wp_rwf_sec_authority_site WHERE site_id = 83' ) );

// ---- T2 failures ----
$pd_s = pd_stamp( 82 );
$pd_r = pd_mutate(
	array( 'type' => 'site', 'site_id' => 82 ),
	static function ( PDO $db ) {
		$db->exec( "UPDATE wp_rw_managed_sites SET status = 'suspended' WHERE id = 82" );
		throw new RuntimeException( 'source failed' );
	}
);
pd_test( 'a source write that throws is rolled back, the transition closes and the grant is republished', false === $pd_r && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 82' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 82 ) ) && false === pd_admit( $pd_s ) );
$pd_r = pd_mutate(
	array( 'type' => 'site', 'site_id' => 82 ),
	static function ( PDO $db ) {
		$db->exec( "UPDATE wp_rw_managed_sites SET status = 'suspended' WHERE id = 82" );
		$db->exec( 'CREATE TABLE pd_scratch (id int) ENGINE=InnoDB' ); // Implicit commit.
	}
);
pd_test( 'an implicit commit inside the source write is detected and reported as a failure', false === $pd_r );
pd_test( 'and the republished grant still follows the fresh committed facts', 'suspended' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 82' ) && '0' === (string) pd_val( 'SELECT writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = 82' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
RW_Authority_Publisher::update_site( 82, array( 'status' => 'connected' ) );

// ---- Security opt-in and profile writers ----
$pd_s = pd_stamp( 81 );
RW_Authority_Publisher::set_security( 81, array( 'enabled' => 0 ) );
RW_Authority_Publisher::set_security( 81, array( 'enabled' => 1 ) );
pd_test( 'security off then on with no read in between: the earlier stamp is refused, the new grant admitted', false === pd_admit( $pd_s ) && true === pd_admit( pd_stamp( 81 ) ) );
RW_Authority_Publisher::set_security( 81, array( 'connector_state' => 'blocked' ) );
pd_test( 'a blocked connector denies', false === pd_admit( pd_stamp( 81 ) ) && '0' === (string) pd_val( 'SELECT security_enabled FROM wp_rwf_sec_authority_site WHERE site_id = 81' ) );
RW_Authority_Publisher::set_security( 81, array( 'connector_state' => 'available' ) );
RW_Authority_Publisher::set_security( 84, array( 'enabled' => 1 ) );
pd_test( 'a security row for a site without one is inserted under the fence', '1' === (string) pd_val( 'SELECT enabled FROM wp_rw_security_sites WHERE managed_site_id = 84' ) );
$pd_s = pd_stamp( 81 );
pd_test( 'a profile option write is a site transition: stored, and the old stamp refused', true === RW_Authority_Publisher::set_option( 'rw_site_profile_81', array( 'profile' => 1 ) ) && false !== pd_val( "SELECT option_id FROM wp_options WHERE option_name = 'rw_site_profile_81'" ) && false === pd_admit( $pd_s ) && true === pd_admit( pd_stamp( 81 ) ) );
pd_test( 'unknown options and bad column names are refused before any fence', false === RW_Authority_Publisher::set_option( 'blogname', 'x' ) && false === RW_Authority_Publisher::update_site( 81, array( 'status; DROP' => 'x' ) ) && false === pd_mutate( array( 'type' => 'site', 'site_id' => '81' ), pd_noop() ) );

// ---- Key rotation: no historical reuse ----
$pd_s  = pd_stamp( 81 );
$pd_g1 = $GLOBALS['pd_gen'];
$GLOBALS['pd_gen'] = str_repeat( 'b2', 16 );
pd_test( 'a rotated key is adopted; stamps on the old generation are refused, new grants admitted', true === RW_Authority_Publisher::adopt_rotated_key() && false === pd_admit( $pd_s ) && true === pd_admit( pd_stamp( 81 ) ) && $GLOBALS['pd_gen'] === pd_stamp( 81 )['credential_generation'] );
$GLOBALS['pd_gen'] = str_repeat( 'c3', 16 );
RW_Authority_Publisher::adopt_rotated_key();
$GLOBALS['pd_gen'] = $pd_g1;
pd_test( 'rotating back to a key used before is refused and the installation stays disabled', false === RW_Authority_Publisher::adopt_rotated_key() && '0' === (string) pd_val( 'SELECT enabled FROM wp_rwf_sec_authority_installation' ) && false === pd_admit( pd_stamp( 81 ) ) );
$GLOBALS['pd_gen'] = str_repeat( 'd4', 16 );
pd_test( 'a fresh key restores it', true === RW_Authority_Publisher::adopt_rotated_key() && true === pd_admit( pd_stamp( 81 ) ) );

// ---- QA L1: key adoption reports success only for a completed fenced run ----
pd_test( 'L1 adopting the already-adopted key again succeeds only through a full fenced run (idempotent)', true === RW_Authority_Publisher::adopt_rotated_key() && '' === RW_Authority_Publisher::$last_error && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );
$pd_root = $admin->query( 'SELECT * FROM wp_rwf_sec_authority_portal' )->fetch( PDO::FETCH_ASSOC );
$admin->exec( 'DELETE FROM wp_rwf_sec_authority_portal' );
pd_test( 'L1 with the matching key already stored but the root row missing, adoption fails (T1) with a bounded code', false === RW_Authority_Publisher::adopt_rotated_key() && 'unprovisioned' === RW_Authority_Publisher::$last_error );
$pd_ins = $admin->prepare( 'INSERT INTO wp_rwf_sec_authority_portal (id, portal_epoch, paused, ready, issued, fingerprint) VALUES (?, ?, ?, ?, ?, ?)' );
$pd_ins->execute( array_values( $pd_root ) );
$admin->exec( 'RENAME TABLE wp_rw_authority_transitions TO pd_tr_hidden' );
pd_test( 'L1 with the transitions table missing, adoption fails (no connection) and nothing changes', false === RW_Authority_Publisher::adopt_rotated_key() && 'connection' === RW_Authority_Publisher::$last_error && '1' === (string) pd_val( 'SELECT enabled FROM wp_rwf_sec_authority_installation' ) );
$admin->exec( 'RENAME TABLE pd_tr_hidden TO wp_rw_authority_transitions' );
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 't2_locked' === $step ) {
		throw new RuntimeException( 'storage' ); // T2 fails after T1.
	}
};
$pd_r                            = RW_Authority_Publisher::adopt_rotated_key();
RW_Authority_Publisher::$barrier = null;
pd_test( 'L1 a failed T2 makes adoption fail, even with the same key already adopted', false === $pd_r && 'storage' === RW_Authority_Publisher::$last_error && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
$pd_gen_before    = pd_val( 'SELECT credential_generation FROM wp_rwf_sec_authority_installation' );
$pd_s             = pd_stamp( 81 );
$GLOBALS['pd_gen'] = str_repeat( 'e5', 16 );
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 'before_t3' === $step ) {
		$GLOBALS['pd_holder'] = pd_connect(); // Another session holds the root row past the lock wait timeout.
		$GLOBALS['pd_holder']->beginTransaction();
		$GLOBALS['pd_holder']->query( 'SELECT id FROM wp_rwf_sec_authority_portal WHERE id = 1 FOR UPDATE' )->fetchAll();
	}
};
$pd_r                            = RW_Authority_Publisher::adopt_rotated_key();
RW_Authority_Publisher::$barrier = null;
$GLOBALS['pd_holder']->rollBack();
pd_test( 'L1 a T3 lock timeout on a new key makes adoption fail with lock_timeout', false === $pd_r && 'lock_timeout' === RW_Authority_Publisher::$last_error );
pd_test( 'L1 and the stored generation is unchanged, the installation stays denied and the old grant is refused', $pd_gen_before === pd_val( 'SELECT credential_generation FROM wp_rwf_sec_authority_installation' ) && '0' === (string) pd_val( 'SELECT enabled FROM wp_rwf_sec_authority_installation' ) && '1' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( $pd_s ) );
pd_test( 'L1 an owned release then adopts the new key', true === RW_Authority_Publisher::release( (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions' ) ) && $GLOBALS['pd_gen'] === pd_val( 'SELECT credential_generation FROM wp_rwf_sec_authority_installation' ) && true === pd_admit( pd_stamp( 81 ) ) );
$GLOBALS['pd_gen'] = str_repeat( 'b2', 16 );
pd_test( 'L1 an old generation is refused with historical_key', false === RW_Authority_Publisher::adopt_rotated_key() && 'historical_key' === RW_Authority_Publisher::$last_error && false === pd_admit( pd_stamp( 81 ) ) );
$GLOBALS['pd_gen'] = str_repeat( 'f6', 16 );
pd_test( 'L1 a new key is adopted', true === RW_Authority_Publisher::adopt_rotated_key() && true === pd_admit( pd_stamp( 81 ) ) );
pd_test( 'L1 error codes are bounded (no driver text)', in_array( RW_Authority_Publisher::$last_error, array_merge( array( '' ), RW_Authority_Publisher::ERRORS ), true ) );

// ---- D2: two-phase release (decision RW-AUTH-2026-12-31-01) ----
// A release waiting for a writer inside T2 holds only that token: another site's writer is not blocked.
$pd_s = pd_stamp( 81 );
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 't2_locked' !== $step || isset( $GLOBALS['pd_child_proc'] ) ) {
		return;
	}
	$token                    = (string) pd_val( "SELECT token FROM wp_rw_authority_transitions WHERE site_id = 81 AND phase = 'active'" );
	$GLOBALS['pd_child_proc'] = proc_open( array( PHP_BINARY, __FILE__, '--release', $token, $GLOBALS['pd_gen'] ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $GLOBALS['pd_child_pipes'] );
	usleep( 700000 ); // The child is now waiting on the token lock.
	$outer                           = RW_Authority_Publisher::$barrier;
	RW_Authority_Publisher::$barrier = null;
	$t0                              = microtime( true );
	$GLOBALS['pd_b_ok']              = RW_Authority_Publisher::update_site( 82, array( 'site_name' => 'not starved' ) );
	$GLOBALS['pd_b_time']            = microtime( true ) - $t0;
	RW_Authority_Publisher::$barrier = $outer;
};
$pd_r                            = RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'writer A' ) );
RW_Authority_Publisher::$barrier = null;
$pd_out                          = trim( (string) stream_get_contents( $GLOBALS['pd_child_pipes'][1] ) );
$pd_err                          = trim( (string) stream_get_contents( $GLOBALS['pd_child_pipes'][2] ) );
proc_close( $GLOBALS['pd_child_proc'] );
unset( $GLOBALS['pd_child_proc'] );
pd_test( 'D2 while a release waits on site 81\'s writer, a site 82 writer completes without waiting', true === $GLOBALS['pd_b_ok'] && $GLOBALS['pd_b_time'] < 1.5 && 'not starved' === pd_val( 'SELECT site_name FROM wp_rw_managed_sites WHERE id = 82' ) );
pd_test( 'D2 the waiting release proceeds once the writer\'s T2 commits; exactly one of them closes the transition', in_array( $pd_out, array( 'released', 'refused:already_closed' ), true ) && '' === $pd_err && true === $pd_r && 'writer A' === pd_val( 'SELECT site_name FROM wp_rw_managed_sites WHERE id = 81' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && '0' === (string) pd_val( 'SELECT open_transitions FROM wp_rwf_sec_authority_site WHERE site_id = 81' ) && true === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( $pd_s ) );

// A cancelled token never enters T2; a crash between the phases stays denied until release() is run again.
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 'after_t1' === $step ) {
		$GLOBALS['admin']->exec( "UPDATE wp_rw_authority_transitions SET phase = 'cancelled' WHERE site_id = 81" ); // Phase 1 done, then the releaser crashed.
	}
};
$pd_r                            = RW_Authority_Publisher::update_site( 81, array( 'status' => 'suspended' ) );
RW_Authority_Publisher::$barrier = null;
pd_test( 'D2 a writer whose token was cancelled does not write the source', false === $pd_r && 'released' === RW_Authority_Publisher::$last_error && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 81' ) );
pd_test( 'D2 a crash between the release phases leaves the site denied (no age cleanup)', '1' === (string) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_transitions WHERE phase = 'cancelled'" ) && false === pd_admit( pd_stamp( 81 ) ) );
$pd_tok = (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions' );
pd_test( 'D2 running release() again finishes phase 2 and republishes', true === RW_Authority_Publisher::release( $pd_tok ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );
pd_test( 'D2 a second release of the same token does nothing', false === RW_Authority_Publisher::release( $pd_tok ) && 'already_closed' === RW_Authority_Publisher::$last_error && '0' === (string) pd_val( 'SELECT open_transitions FROM wp_rwf_sec_authority_site WHERE site_id = 81' ) );
pd_test( 'D2 a malformed token is refused before any lock', false === RW_Authority_Publisher::release( 'x' ) );

// ---- D1: typed writers and the RW_Sites switch ----
pd_test( 'D1 mutate() is not public: only the typed writers are', ! ( new ReflectionMethod( 'RW_Authority_Publisher', 'mutate' ) )->isPublic() );
pd_test( 'D1 typed writers refuse columns outside their fixed lists', false === RW_Authority_Publisher::update_site( 81, array( 'id' => 9 ) ) && false === RW_Authority_Publisher::set_security( 81, array( 'managed_site_id' => 9 ) ) && false === RW_Authority_Publisher::update_site( 81, array( 'option_value' => 'x' ) ) );
define( 'RW_AUTHORITY_FENCED_WRITERS', true );
function current_time( $type, $gmt = false ) {
	unset( $type, $gmt );
	return gmdate( 'Y-m-d H:i:s' );
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-sites.php';
$pd_s = pd_stamp( 83 );
pd_test( 'D1 with the switch on, RW_Sites::update_site() on an authority column runs fenced through the publisher', true === RW_Site_Authority::fenced_writers() && true === RW_Sites::update_site( 83, array( 'status' => 'suspended' ) ) && 'suspended' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 83' ) && false === pd_admit( pd_stamp( 83 ) ) && false === pd_admit( $pd_s ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
pd_test( 'D1 RW_Sites::update_user_by_subscription() runs one fenced write per site', 1 === RW_Sites::update_user_by_subscription( 901, 14 ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
pd_test( 'D1 RW_Sites::update_status_by_subscription() runs fenced too', 1 === RW_Sites::update_status_by_subscription( 901, 'suspended', array( 'disconnected' ) ) );
RW_Sites::update_site( 83, array( 'status' => 'connected' ) );
pd_test( 'D1 and reconnecting through RW_Sites republishes an allowing grant', true === pd_admit( pd_stamp( 83 ) ) );
// ---- D1 step 2: pause form and capability profile writers ----
$GLOBALS['pd_raw_writes'] = array();
function get_option( $name, $default = false ) {
	$v = $GLOBALS['wpdb']->pdo->prepare( 'SELECT option_value FROM wp_options WHERE option_name = ?' );
	$v->execute( array( $name ) );
	$v = $v->fetchColumn();
	return false === $v ? $default : ( is_string( $v ) && preg_match( '/^[aOs]:\d/', $v ) ? unserialize( $v ) : $v ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- test stub.
}
function update_option( $name, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['pd_raw_writes'][] = $name; // A raw (unfenced) write.
	return true;
}
function add_settings_error( $setting, $code, $message ) {
	$GLOBALS['pd_settings_error'] = $code;
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-settings.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-profile.php';
$pd_s = pd_stamp( 81 );
pd_test( 'D1 the pause form writes a change through the fence (portal transition), so update_option() has nothing left to write', 1 === RW_Portal_Settings::sanitize_remote_paused( '1' ) && '1' === pd_val( "SELECT option_value FROM wp_options WHERE option_name = 'rw_portal_remote_actions_paused'" ) && '1' === (string) pd_val( 'SELECT paused FROM wp_rwf_sec_authority_portal' ) && false === pd_admit( $pd_s ) );
pd_test( 'D1 an unchanged pause value opens no transition', 1 === RW_Portal_Settings::sanitize_remote_paused( 1 ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
RW_Portal_Settings::sanitize_remote_paused( 0 );
pd_test( 'D1 resuming through the form republishes grants', true === pd_admit( pd_stamp( 81 ) ) );
$pd_m = new ReflectionMethod( 'RW_Site_Profile', 'store' );
$pd_m->setAccessible( true );
$pd_caps = array( 'profile' => array( 'capabilities' => array( array( 'id' => 'security.native_policy', 'version' => 1, 'state' => 'enabled' ) ) ), 'fetched_at' => 1 );
$pd_s    = pd_stamp( 81 );
pd_test( 'D1 a capability change in a profile is stored through the fence (site transition), not by a raw write', true === $pd_m->invoke( null, 81, $pd_caps ) && array() === $GLOBALS['pd_raw_writes'] && false !== pd_val( "SELECT option_id FROM wp_options WHERE option_name = 'rw_site_profile_81'" ) && false === pd_admit( $pd_s ) && true === pd_admit( pd_stamp( 81 ) ) );
$pd_caps['fetched_at'] = 2;
pd_test( 'D1 bookkeeping that leaves the capabilities unchanged is a normal write (no transition, grant unchanged)', true === $pd_m->invoke( null, 81, $pd_caps ) && array( 'rw_site_profile_81' ) === $GLOBALS['pd_raw_writes'] && true === pd_admit( pd_stamp( 81 ) ) );
// ---- RW-AUTH-2026-12-31-02: WooCommerce subscription saves (lease, abort, fence gate) ----
foreach ( array( 81, 82, 83, 91, 92, 93 ) as $pd_id ) {
	pd_mutate( array( 'type' => 'site', 'site_id' => $pd_id ), pd_noop() );
}
$pd_s   = pd_stamp( 81 );
$pd_mid = array();
$pd_r   = pd_woo_save(
	900,
	static function () use ( &$pd_mid, $pd_s ) {
		$pd_mid = array( pd_admit( $pd_s ), pd_val( 'SELECT writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = 82' ), (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
		pd_set_sub( 900, 'on-hold' );
	}
);
pd_test( 'W during a leased Woo save, Flow refuses the old stamp and every site of the subscription denies', true === $pd_r && false === $pd_mid[0] && '0' === (string) $pd_mid[1] && 2 === $pd_mid[2] );
pd_test( 'W after the save the tokens close and the grants follow the fresh facts (on-hold denies)', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 81 ) ) );
pd_woo_save(
	900,
	static function () {
		pd_set_sub( 900, 'active' );
	}
);
pd_test( 'W reactivating grants again at a new epoch; the old stamp stays refused', true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 82 ) ) && false === pd_admit( $pd_s ) );

// Nesting: an inner save of the same subscription neither takes a second lease nor closes.
$pd_mid = null;
pd_woo_save(
	900,
	static function () use ( &$pd_mid ) {
		pd_woo_save( 900, static function () {} );
		$pd_mid = array( (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ), pd_admit( pd_stamp( 81 ) ) );
	}
);
pd_test( 'W a nested save of the same subscription takes no second lease; tokens stay open until the outermost save ends', array( 2, false ) === $pd_mid && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );

// Abort when T1 fails, on the first, a middle and the last site; silent to Woo, recorded for operators.
foreach ( array( 91 => 'first', 92 => 'middle', 93 => 'last' ) as $pd_block => $pd_where ) {
	$GLOBALS['pd_actions']    = array();
	$GLOBALS['pd_woo_logged'] = array();
	$pd_hold                  = pd_connect();
	$pd_hold->beginTransaction();
	$pd_hold->query( 'SELECT site_id FROM wp_rwf_sec_authority_site WHERE site_id = ' . $pd_block . ' FOR UPDATE' )->fetchAll();
	$pd_before = (int) pd_events( 't1_failed' );
	$pd_wrote  = false;
	$pd_r      = pd_woo_save(
		905,
		static function () use ( &$pd_wrote ) {
			$pd_wrote = true;
			pd_set_sub( 905, 'cancelled' );
		}
	);
	$pd_hold->rollBack();
	$pd_open  = array_map( 'intval', $admin->query( 'SELECT site_id FROM wp_rw_authority_transitions ORDER BY site_id' )->fetchAll( PDO::FETCH_COLUMN ) );
	$pd_ok    = $pd_block > 91 ? range( 91, $pd_block - 1 ) : array(); // Sites before the blocked one.
	pd_test( "W a T1 failure on the {$pd_where} site aborts the save: no datastore write, the subscription is unchanged", false === $pd_r && false === $pd_wrote && 'active' === pd_val( 'SELECT status FROM pd_subs WHERE id = 905' ) && array( 'rw_authority_t1_failed' ) === $GLOBALS['pd_woo_logged'] );
	pd_test( "W and the abort is recorded (site-scoped, bounded) and announced, so a dropped downgrade is visible", $pd_before + 1 === pd_events( 't1_failed' ) && (string) $pd_block === (string) pd_val( "SELECT site_id FROM wp_rw_authority_events WHERE code = 't1_failed' ORDER BY id DESC LIMIT 1" ) && array( 'rw_authority_woo_save_aborted', array( 905, $pd_block, 't1_failed' ) ) === end( $GLOBALS['pd_actions'] ) );
	pd_test( "W tokens this save committed before the {$pd_where}-site failure are closed by the save itself (no orphans; QA D2)", array() === $pd_open && true === pd_admit( pd_stamp( 91 ) ) );
	pd_reset_tokens();
}
pd_test( 'W after the three aborts nothing is left open and every site of the subscription is allowed on its unchanged facts', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 91 ) ) && true === pd_admit( pd_stamp( 92 ) ) && true === pd_admit( pd_stamp( 93 ) ) );

// QA #109 D1: WooCommerce runs status_transition() after the swallowed abort; it must find nothing pending.
$GLOBALS['pd_transitions'] = array();
$pd_hold                   = pd_connect();
$pd_hold->beginTransaction();
$pd_hold->query( 'SELECT site_id FROM wp_rwf_sec_authority_site WHERE site_id = 92 FOR UPDATE' )->fetchAll();
$pd_sub = new PD_Fake_Subscription( 905, 'active' );
$pd_sub->update_status( 'on-hold' );
$pd_hold->rollBack();
pd_test( 'W D1 an aborted status change fires no status-transition hooks and leaves the object without the unsaved change', array() === $GLOBALS['pd_transitions'] && 'active' === $pd_sub->get_status() && 'active' === pd_val( 'SELECT status FROM pd_subs WHERE id = 905' ) );
$pd_sub->update_status( 'on-hold' );
pd_test( 'W D1 the same change saved normally does fire them once, and is stored and denied', array( 'active>on-hold' ) === $GLOBALS['pd_transitions'] && 'on-hold' === pd_val( 'SELECT status FROM pd_subs WHERE id = 905' ) && false === pd_admit( pd_stamp( 91 ) ) );
pd_woo_save(
	905,
	static function () {
		pd_set_sub( 905, 'active' );
	}
);

// A token cancelled between T1 and the lease: re-checked under the lease lock, the save aborts.
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 'woo_after_t1' === $step ) {
		$GLOBALS['admin']->exec( "UPDATE wp_rw_authority_transitions SET phase = 'cancelled' WHERE site_id = 82" );
	}
};
$pd_wrote                        = false;
$pd_r                            = pd_woo_save(
	900,
	static function () use ( &$pd_wrote ) {
		$pd_wrote = true;
	}
);
RW_Authority_Publisher::$barrier = null;
pd_test( 'W a token cancelled between T1 and the lease is caught under the lock: save aborted (token_cancelled); the cancelled token stays denied, the save\'s other token is closed', false === $pd_r && false === $pd_wrote && 1 === pd_events( 'token_cancelled' ) && 1 === (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_transitions WHERE phase = 'cancelled' AND site_id = 82" ) && 1 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 82 ) ) && true === pd_admit( pd_stamp( 81 ) ) );
pd_reset_tokens();

// Fence gate: losing the lease while PHP is alive never lets release() republish.
$pd_mid = array();
pd_woo_save(
	900,
	static function () use ( &$pd_mid ) {
		usleep( 200000 ); // INNODB_TRX is refreshed at most every 0.1 s.
		$tid = $GLOBALS['admin']->query( 'SELECT trx_mysql_thread_id FROM information_schema.INNODB_TRX WHERE trx_rows_locked > 0 AND trx_mysql_thread_id <> CONNECTION_ID() ORDER BY trx_started DESC LIMIT 1' )->fetchColumn();
		$GLOBALS['admin']->exec( 'KILL CONNECTION ' . (int) $tid ); // Lease lost (partition, KILL, restart).
		usleep( 200000 );
		$tok      = (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions WHERE site_id = 81' );
		$pd_mid[] = RW_Authority_Publisher::release( $tok );
		$pd_mid[] = RW_Authority_Publisher::$last_error;
		$pd_mid[] = pd_admit( pd_stamp( 81 ) );
		$pd_mid[] = (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' );
		pd_set_sub( 900, 'active' );
	}
);
pd_test( 'W gate: with the lease connection killed but the PHP writer alive, release() refuses (unfenced_writer) and the site stays denied', array( false, 'unfenced_writer', false, 2 ) === $pd_mid );
pd_test( 'W the writer\'s own after-save closes it (its save returned) and records lease_lost', 1 === pd_events( 'lease_lost' ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );

// PHP killed mid-save: the lease drops with the connection, the tokens stay denied, no automatic release.
$pd_c   = pd_child( '--woo-crash', 900 );
$pd_out = pd_child_end( $pd_c );
$pd_tok = (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions WHERE site_id = 81' );
pd_test( 'W a PHP process killed mid-save leaves its tokens active and every site denied', 'leased' === $pd_out && 2 === (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_transitions WHERE phase = 'active'" ) && false === pd_admit( pd_stamp( 81 ) ) );
pd_test( 'W release() still refuses (no termination proof from a dropped lock); nothing is deleted by age', false === RW_Authority_Publisher::release( $pd_tok ) && 'unfenced_writer' === RW_Authority_Publisher::$last_error && array() === RW_Authority_Publisher::abandoned( 900 ) && 2 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
pd_reset_tokens();
pd_test( 'W operator recovery closes them and republishes from fresh facts', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );

// No starvation, and concurrent saves of the same subscription.
$pd_mid = array();
pd_woo_save(
	900,
	static function () use ( &$pd_mid ) {
		$tok      = (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions WHERE site_id = 81' );
		$rel      = pd_child( '--operator-release', $tok ); // Waits on the live lease.
		usleep( 700000 );
		$t0       = microtime( true );
		$pd_mid[] = RW_Authority_Publisher::update_site( 83, array( 'site_name' => 'unrelated site' ) );
		$pd_mid[] = microtime( true ) - $t0;
		$other    = pd_child( '--woo-save', 900 ); // A concurrent save of the same subscription.
		$pd_mid[] = pd_child_end( $other );
		$pd_mid[] = pd_admit( pd_stamp( 82 ) );
		$GLOBALS['pd_rel'] = $rel;
	}
);
$pd_rel_out = pd_child_end( $GLOBALS['pd_rel'] );
pd_test( 'W while an operator release waits on site 81\'s live lease, an unrelated site\'s writer completes promptly', true === $pd_mid[0] && $pd_mid[1] < 1.5 );
pd_test( 'W a concurrent save of the same subscription uses its own tokens and does not publish while this save is open', 'saved' === $pd_mid[2] && false === $pd_mid[3] );
pd_test( 'W after both, exactly one closer per token: nothing left open, the grants republished', in_array( $pd_rel_out, array( 'released', 'refused:already_closed' ), true ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 82 ) ) );
pd_test( 'W operators can list the recorded events', count( RW_Authority_Publisher::woo_events( 905 ) ) >= 3 && array( 'subscription_id', 'site_id', 'code', 'created_at' ) === array_keys( RW_Authority_Publisher::woo_events()[0] ) );

// ---- Scheduled WCS actions (RW-AUTH-2026-12-31-03 A): the whole action is fenced ----
pd_reset_tokens();
pd_test( 'S fence_begin() denies every site of every subscription of the action and holds the lease', true === RW_Authority_Scheduled::fence_begin( array( 900, 905 ) ) && 5 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( pd_stamp( 93 ) ) );
RW_Authority_Publisher::woo_before_save( 905 ); // An inner subscription save nests under the action lease.
RW_Authority_Publisher::woo_after_save( 905 );
pd_test( 'S an inner subscription save nests: no new tokens, nothing closed or republished early', 5 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 91 ) ) );
RW_Authority_Scheduled::fence_end( array( 900, 905 ) );
pd_test( 'S fence_end() after the last callback closes every token and republishes from fresh facts', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 93 ) ) );
$pd_hold = pd_connect();
$pd_hold->beginTransaction();
$pd_hold->query( 'SELECT site_id FROM wp_rwf_sec_authority_site WHERE site_id = 92 FOR UPDATE' )->fetchAll();
$pd_fb = RW_Authority_Scheduled::fence_begin( array( 900, 905 ) );
$pd_hold->rollBack();
pd_test( 'S all or nothing: a T1 failure on a later subscription fails the fence and closes what the action already took (no orphans)', false === $pd_fb && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 91 ) ) );
$pd_f                                = RW_Authority_Publisher::$pdo_factory;
$GLOBALS['pd_fail_next']             = 0;
RW_Authority_Publisher::$pdo_factory = static function () {
	if ( $GLOBALS['pd_fail_next'] > 0 ) {
		--$GLOBALS['pd_fail_next'];
		return null; // The lease connection cannot be opened.
	}
	return pd_connect();
};
RW_Authority_Publisher::$barrier     = static function ( $step ) {
	if ( 'woo_after_t1' === $step ) {
		$GLOBALS['pd_fail_next'] = 1; // Only the next connection: the lease (T1 is done).
	}
};
$pd_lf0                              = pd_events( 'lease_failed' );
$pd_fb                               = RW_Authority_Scheduled::fence_begin( array( 900, 905 ) );
RW_Authority_Publisher::$pdo_factory = $pd_f;
RW_Authority_Publisher::$barrier     = null;
pd_test( 'S a lease-acquisition failure fails the fence (lease_failed recorded), closes every token the action took and leaves all sites as they were', false === $pd_fb && $pd_lf0 + 1 === pd_events( 'lease_failed' ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 91 ) ) );
$GLOBALS['pd_t1_seen']               = 0;
RW_Authority_Publisher::$pdo_factory = static function () {
	if ( $GLOBALS['pd_fail_next'] > 0 ) {
		--$GLOBALS['pd_fail_next'];
		return null;
	}
	return pd_connect();
};
RW_Authority_Publisher::$barrier     = static function ( $step ) {
	if ( 'woo_after_t1' === $step && 2 === ++$GLOBALS['pd_t1_seen'] ) {
		$GLOBALS['pd_fail_next'] = 1; // Fail only the second subscription's lease.
	}
};
$pd_lf0                              = pd_events( 'lease_failed' );
$pd_fb                               = RW_Authority_Scheduled::fence_begin( array( 900, 905 ) );
RW_Authority_Publisher::$pdo_factory = $pd_f;
RW_Authority_Publisher::$barrier     = null;
pd_test( 'S a lease failure on a later subscription also closes the earlier subscription\'s tokens and ends its lease (all or nothing)', false === $pd_fb && $pd_lf0 + 1 === pd_events( 'lease_failed' ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) && true === pd_admit( pd_stamp( 93 ) ) );
pd_test( 'S and a later action can fence normally (no stale nesting state)', true === RW_Authority_Scheduled::fence_begin( array( 900 ) ) && 2 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
RW_Authority_Publisher::woo_abandon( 900 );
pd_test( 'S an abandoned action (a callback threw) keeps its tokens denied and records them unfinished; release() still refuses them', 2 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 81 ) ) && false === RW_Authority_Publisher::release( (string) pd_val( 'SELECT token FROM wp_rw_authority_transitions ORDER BY site_id LIMIT 1' ) ) && 'unfenced_writer' === RW_Authority_Publisher::$last_error );
pd_reset_tokens();
pd_test( 'S operator release recovers them', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );

// ---- Marker outbox (RW-AUTH-2027-01-01-02 piece 1; dormant, off by default) ----
pd_reset_tokens();
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'mk0' ) );
pd_test( 'MK off by default: an authority change writes no marker rows', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_marker_outbox' ) && false === RW_Authority_Publisher::marker_outbox_enabled() );
RW_Authority_Publisher::$marker_outbox = true;
$pd_mk = static function () {
	return $GLOBALS['admin']->query( 'SELECT id, scope, site_id, state, payload FROM wp_rw_authority_marker_outbox ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC );
};
RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'mk1' ) );
$pd_rows = $pd_mk();
$pd_rev  = json_decode( $pd_rows[0]['payload'] ?? 'null', true );
$pd_gr   = json_decode( $pd_rows[1]['payload'] ?? 'null', true );
$pd_site = $admin->query( 'SELECT * FROM wp_rwf_sec_authority_site WHERE site_id = 81' )->fetch( PDO::FETCH_ASSOC );
pd_test( 'MK a fenced site write records its T1 revoke, then its T3 grant, in commit order', 2 === count( $pd_rows ) && 'site' === $pd_rows[0]['scope'] && 'revoke' === $pd_rows[0]['state'] && 'grant' === $pd_rows[1]['state'] && (int) $pd_rows[0]['id'] < (int) $pd_rows[1]['id'] && 81 === $pd_gr['portal_site_id'] && null === $pd_rev['stamp'] );
pd_test( 'MK the grant carries the exact canonical stamp of the committed site row (Flow #15 field order)', RW_Authority_Publisher::canonical_stamp( $pd_site ) === $pd_gr['stamp'] && array( 'schema', 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'portal_paused', 'credential_generation', 'security_enabled', 'writes_allowed', 'reasons' ) === array_keys( $pd_gr['stamp'] ) && (int) $pd_site['site_epoch'] === $pd_gr['site_epoch'] && $pd_gr['site_epoch'] > $pd_rev['site_epoch'] );
pd_test( 'MK payloads are canonical JSON of security.authority-marker/v1', json_encode( $pd_gr, JSON_UNESCAPED_SLASHES ) === $pd_rows[1]['payload'] && 'security.authority-marker/v1' === $pd_gr['schema'] );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
RW_Authority_Publisher::update_site( 83, array( 'status' => 'suspended' ) );
$pd_rows = $pd_mk();
pd_test( 'MK a change that removes the grant records revoke, revoke (never a grant)', 2 === count( $pd_rows ) && 'revoke' === $pd_rows[0]['state'] && 'revoke' === $pd_rows[1]['state'] );
RW_Authority_Publisher::update_site( 83, array( 'status' => 'connected' ) );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
$pd_mt = RW_Authority_Publisher::maintenance_begin( 'mk' );
$pd_rows = $pd_mk();
pd_test( 'MK a maintenance window records a portal revoke in the deny transaction', 1 === count( $pd_rows ) && 'portal' === $pd_rows[0]['scope'] && 'revoke' === $pd_rows[0]['state'] );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
RW_Authority_Publisher::update_site( 82, array( 'site_name' => 'mk-stale' ) ); // A site change while the portal is denied.
$pd_sr = array_values( array_filter( $pd_mk(), static function ( $r ) {
	return 'site' === $r['scope'];
} ) );
$pd_cur = (int) pd_val( 'SELECT portal_epoch FROM wp_rwf_sec_authority_portal' );
pd_test( 'MK a site revoke carries the CURRENT portal epoch, even when the site row is stale after a portal change', count( $pd_sr ) >= 1 && array() === array_filter( $pd_sr, static function ( $r ) { return 'revoke' !== $r['state']; } ) && $pd_cur === json_decode( $pd_sr[0]['payload'], true )['portal_epoch'] && $pd_cur > (int) pd_val( 'SELECT portal_epoch FROM wp_rwf_sec_authority_site WHERE site_id = 82' ) );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
RW_Authority_Publisher::maintenance_end( $pd_mt );
$pd_rows  = $pd_mk();
$pd_kinds = array_map( static function ( $r ) {
	return $r['scope'] . ':' . $r['state'];
}, $pd_rows );
$pd_pe    = json_decode( $pd_rows[0]['payload'], true )['portal_epoch'] ?? 0;
pd_test( 'MK closing it records the portal grant, then every site re-published at the new portal epoch', 'portal:grant' === ( $pd_kinds[0] ?? '' ) && count( $pd_rows ) >= 1 + 5 && (int) pd_val( 'SELECT portal_epoch FROM wp_rwf_sec_authority_portal' ) === $pd_pe );
$pd_ok = true;
foreach ( array_slice( $pd_rows, 1 ) as $r ) {
	$m     = json_decode( $r['payload'], true );
	$pd_ok = $pd_ok && 'site' === $r['scope'] && ( 'revoke' === $r['state'] || $pd_pe === $m['stamp']['portal_epoch'] );
}
pd_test( 'MK re-published site grants all carry the new portal epoch', $pd_ok );
$pd_seq = array_map( static function ( $r ) {
	return json_decode( $r['payload'], true )['seq'];
}, $pd_rows );
$pd_mono = true;
for ( $i = 1; $i < count( $pd_seq ); $i++ ) {
	$pd_mono = $pd_mono && is_int( $pd_seq[ $i ] ) && $pd_seq[ $i ] > $pd_seq[ $i - 1 ];
}
pd_test( 'MK every marker row carries a strictly increasing seq across scopes (orders equal-epoch opposite states)', $pd_mono && count( $pd_seq ) > 2 );
$pd_ids = RW_Authority_Publisher::marker_rows( 3 );
pd_test( 'MK marker_rows() returns the oldest rows in commit order, bounded', 3 === count( $pd_ids ) && $pd_ids[0]['id'] < $pd_ids[1]['id'] && $pd_ids[1]['id'] < $pd_ids[2]['id'] && $pd_rows[0]['payload'] === $pd_ids[0]['payload'] );
$pd_n = count( $pd_rows );
pd_test( 'MK marker_delete() removes exactly the acknowledged rows', true === RW_Authority_Publisher::marker_delete( array_column( $pd_ids, 'id' ) ) && $pd_n - 3 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_marker_outbox' ) && false === RW_Authority_Publisher::marker_delete( array_column( $pd_ids, 'id' ) ) );
$admin->exec( 'RENAME TABLE wp_rw_authority_marker_outbox TO pd_mk_hidden' );
$pd_before = pd_stamp( 81 );
$pd_r      = RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'mk-fail' ) );
$admin->exec( 'RENAME TABLE pd_mk_hidden TO wp_rw_authority_marker_outbox' );
pd_test( 'MK enabled but the outbox unavailable: the authority change fails closed (no deny, no write, no grant)', false === $pd_r && 'mk-fail' !== pd_val( 'SELECT site_name FROM wp_rw_managed_sites WHERE id = 81' ) && $pd_before === pd_stamp( 81 ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
$pd_before = $admin->query( 'SELECT * FROM wp_rwf_sec_authority_site ORDER BY site_id' )->fetchAll( PDO::FETCH_ASSOC );
$pd_rs     = RW_Authority_Publisher::marker_resync();
$pd_rows   = $pd_mk();
$pd_sites  = array_slice( $pd_rows, 2 );
$pd_match  = count( $pd_sites ) === count( $pd_before );
foreach ( $pd_before as $i => $site ) {
	$m        = json_decode( $pd_sites[ $i ]['payload'] ?? 'null', true );
	$pd_match = $pd_match && (int) $site['site_id'] === (int) $pd_sites[ $i ]['site_id'] && ( '1' === (string) $site['writes_allowed'] ? RW_Authority_Publisher::canonical_stamp( $site ) === $m['stamp'] : 'revoke' === $pd_sites[ $i ]['state'] );
}
pd_test( 'MK marker_resync() records installation, portal and every site exactly as committed, changing nothing else', true === $pd_rs && 'installation' === $pd_rows[0]['scope'] && 'portal' === $pd_rows[1]['scope'] && $pd_match && $pd_before === $admin->query( 'SELECT * FROM wp_rwf_sec_authority_site ORDER BY site_id' )->fetchAll( PDO::FETCH_ASSOC ) );
RW_Authority_Publisher::$marker_outbox = null;
pd_test( 'MK marker_resync() does nothing while the outbox is off', false === RW_Authority_Publisher::marker_resync() );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );

// ---- Site ownership (RW-AUTH-2027-01-02-01: A and S1) ----
$pd_raw   = static function ( $id ) {
	return pd_connect()->query( 'SELECT tenant_id, subscription_id, writes_allowed FROM wp_rwf_sec_authority_site WHERE site_id = ' . (int) $id )->fetch( PDO::FETCH_ASSOC );
};
$pd_ten   = static function ( $id ) {
	return pd_connect()->query( 'SELECT tenant_id, retired_at FROM wp_rw_authority_site_tenants WHERE site_id = ' . (int) $id )->fetch( PDO::FETCH_ASSOC );
};
$pd_allow = static function ( $id ) {
	return true === pd_admit( pd_stamp( $id ) );
};
$admin->exec( "INSERT INTO pd_subs (id, status) VALUES (950, 'active'), (951, 'active'), (952, 'active')" );
$admin->exec( "INSERT INTO wp_rw_managed_sites (id, user_id, subscription_id, status) VALUES (71, 40, 950, 'connected'), (72, 40, 950, 'connected'), (73, 40, 950, 'connected'), (74, 40, 950, 'connected')" );
$admin->exec( "INSERT INTO wp_rw_security_sites (managed_site_id, enabled, connector_state) VALUES (71, 1, 'available'), (72, 1, 'available'), (73, 0, 'available'), (74, 1, 'available')" );
RW_Authority_Publisher::$marker_outbox = true;
foreach ( array( 71, 72, 73, 74 ) as $pd_id ) {
	RW_Authority_Publisher::update_site( $pd_id, array( 'site_name' => 'own' ) );
}
pd_test( 'OWN the first grant binds the site id to its customer; a site never granted stays unbound', $pd_allow( 71 ) && 40 === (int) $pd_ten( 71 )['tenant_id'] && null === $pd_ten( 71 )['retired_at'] && false === $pd_allow( 73 ) && false === $pd_ten( 73 ) );
pd_test( 'OWN S1 the same customer may change subscription and keeps its grant', true === RW_Authority_Publisher::update_site( 71, array( 'subscription_id' => 951 ) ) && $pd_allow( 71 ) && 951 === (int) $pd_raw( 71 )['subscription_id'] && false === RW_Authority_Publisher::site_retired( 71 ) );
$pd_old = pd_stamp( 71 );
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );
pd_test( 'OWN A a customer change (the update_user_by_subscription path) commits, retires the site id and denies it', 1 === RW_Authority_Publisher::update_sites( array( 71 ), array( 'user_id' => 41 ) ) && 41 === (int) pd_val( 'SELECT user_id FROM wp_rw_managed_sites WHERE id = 71' ) && true === RW_Authority_Publisher::site_retired( 71 ) && false === $pd_allow( 71 ) && false === pd_admit( $pd_old ) );
pd_test( 'OWN the old site id never carries the new customer: authority row unchanged, one revoke, then the retirement', 40 === (int) $pd_raw( 71 )['tenant_id'] && 951 === (int) $pd_raw( 71 )['subscription_id'] && 0 === (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_marker_outbox WHERE state = 'grant'" ) && array( 'revoke', 'retire' ) === pd_connect()->query( 'SELECT state FROM wp_rw_authority_marker_outbox WHERE site_id = 71 ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN ) );
$pd_ret = json_decode( (string) pd_val( "SELECT payload FROM wp_rw_authority_marker_outbox WHERE state = 'retire' AND site_id = 71" ), true );
pd_test( 'OWN the retirement marker has its own schema, a null stamp and no customer identifiers', is_array( $pd_ret ) && array( 'schema', 'seq', 'scope', 'state', 'installation_id', 'portal_site_id', 'site_epoch', 'portal_epoch', 'stamp' ) === array_keys( $pd_ret ) && 'security.authority-site-retirement/v1' === $pd_ret['schema'] && 'site' === $pd_ret['scope'] && null === $pd_ret['stamp'] && 71 === $pd_ret['portal_site_id'] );
pd_test( 'OWN A to B to A stays retired, through later writes, a portal window and a resync', 1 === RW_Authority_Publisher::update_sites( array( 71 ), array( 'user_id' => 40 ) ) && true === RW_Authority_Publisher::update_site( 71, array( 'subscription_id' => 950 ) ) && true === RW_Authority_Publisher::maintenance_end( RW_Authority_Publisher::maintenance_begin( 'own' ) ) && true === RW_Authority_Publisher::marker_resync() && false === $pd_allow( 71 ) && 0 === (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_marker_outbox WHERE state <> 'retire' AND site_id = 71 AND id > " . (int) pd_val( "SELECT MIN(id) FROM wp_rw_authority_marker_outbox WHERE state = 'retire' AND site_id = 71" ) ) );
pd_test( 'OWN other sites of the first customer are unaffected, and the event is recorded once', $pd_allow( 72 ) && 1 === (int) pd_val( "SELECT COUNT(*) FROM wp_rw_authority_events WHERE code = 'site_retired' AND site_id = 71" ) );
pd_test( 'OWN a site that was never granted may change customer, then binds to the new one', true === RW_Authority_Publisher::update_site( 73, array( 'user_id' => 41 ) ) && true === RW_Authority_Publisher::set_security( 73, array( 'enabled' => 1 ) ) && $pd_allow( 73 ) && 41 === (int) $pd_ten( 73 )['tenant_id'] );
// Overlap: A -> B commits, and B -> A commits before either run publishes.
$pd_open = new ReflectionMethod( 'RW_Authority_Publisher', 't1' );
$pd_open->setAccessible( true );
$pd_tok = $pd_open->invoke( null, RW_Authority_Publisher::connection(), array( 'type' => 'site', 'site_id' => 72 ), 'own-overlap' );
RW_Authority_Publisher::update_site( 72, array( 'user_id' => 41 ) );
RW_Authority_Publisher::update_site( 72, array( 'user_id' => 40 ) );
RW_Authority_Publisher::release( $pd_tok );
pd_test( 'OWN overlapping A to B to A writes that publish once, from A, are still retired', 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && 40 === (int) pd_val( 'SELECT user_id FROM wp_rw_managed_sites WHERE id = 72' ) && true === RW_Authority_Publisher::site_retired( 72 ) && false === $pd_allow( 72 ) );
// Direct SQL inside a window never passes a typed writer: publication catches it.
$pd_w = RW_Authority_Publisher::maintenance_begin( 'own-sql' );
$admin->exec( 'UPDATE wp_rw_managed_sites SET user_id = 41 WHERE id = 74' );
RW_Authority_Publisher::maintenance_end( $pd_w );
pd_test( 'OWN a customer change by direct SQL in a maintenance window is retired at publication', true === RW_Authority_Publisher::site_retired( 74 ) && false === $pd_allow( 74 ) );
// A customer change that does not commit retires nothing.
$pd_before = $pd_ten( 73 );
RW_Authority_Publisher::$barrier = static function ( $step ) {
	if ( 't2_locked' === $step ) {
		RW_Authority_Publisher::$barrier = null;
		throw new RuntimeException( 'source_failed' );
	}
};
pd_test( 'OWN a failed customer write retires nothing and keeps the grant', false === RW_Authority_Publisher::update_site( 73, array( 'user_id' => 42 ) ) && $pd_before === $pd_ten( 73 ) && $pd_allow( 73 ) );
RW_Authority_Publisher::$barrier = null;
$admin->exec( 'RENAME TABLE wp_rw_authority_site_tenants TO pd_scratch_tenants' );
pd_test( 'OWN without the ownership table every writer is refused and nothing changes (fail closed)', null === RW_Authority_Publisher::connection() && false === RW_Authority_Publisher::update_site( 73, array( 'user_id' => 42 ) ) && 41 === (int) pd_val( 'SELECT user_id FROM wp_rw_managed_sites WHERE id = 73' ) && null === RW_Authority_Publisher::site_retired( 73 ) );
$admin->exec( 'RENAME TABLE pd_scratch_tenants TO wp_rw_authority_site_tenants' );
RW_Authority_Publisher::$marker_outbox = null;
$admin->exec( 'DELETE FROM wp_rw_authority_marker_outbox' );

// ---- Maintenance windows (migrations, direct SQL) ----
$pd_s81 = pd_stamp( 81 );
$pd_s83 = pd_stamp( 83 );
$pd_mt  = RW_Authority_Publisher::maintenance_begin( 'direct-sql' );
pd_test( 'M a maintenance window denies every site (portal ready = 0)', is_string( $pd_mt ) && '0' === (string) pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' ) && false === pd_admit( $pd_s81 ) && false === pd_admit( $pd_s83 ) );
pd_test( 'M release() refuses a maintenance token (unfenced work)', false === RW_Authority_Publisher::release( $pd_mt ) && 'unfenced_writer' === RW_Authority_Publisher::$last_error );
$admin->exec( "UPDATE wp_rw_managed_sites SET status = 'suspended' WHERE id = 83" ); // The direct-SQL fix.
$pd_mt2 = RW_Authority_Publisher::maintenance_begin( 'second' );
RW_Authority_Publisher::maintenance_end( $pd_mt );
pd_test( 'M overlapping windows: closing one leaves the portal denied while another is open', '0' === (string) pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' ) );
pd_test( 'M closing the last window re-opens the portal and republishes every site from fresh facts', true === RW_Authority_Publisher::maintenance_end( $pd_mt2 ) && '1' === (string) pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' ) && true === pd_admit( pd_stamp( 81 ) ) && false === pd_admit( pd_stamp( 83 ) ) && false === pd_admit( $pd_s81 ) );
pd_test( 'M closing a window twice does nothing', false === RW_Authority_Publisher::maintenance_end( $pd_mt2 ) );
$pd_t1  = new ReflectionMethod( 'RW_Authority_Publisher', 't1' );
$pd_t1->setAccessible( true );
$pd_pt = $pd_t1->invoke( null, RW_Authority_Publisher::connection(), array( 'type' => 'portal' ), 'pause-form' );
pd_test( 'M M110-2 maintenance_end() refuses another portal writer\'s in-flight token (not_maintenance); it stays open and denied', is_string( $pd_pt ) && false === RW_Authority_Publisher::maintenance_end( $pd_pt ) && 'not_maintenance' === RW_Authority_Publisher::$last_error && 1 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && false === pd_admit( pd_stamp( 81 ) ) );
pd_test( 'M M110-2 that token is still closed normally by its owner path (operator release here)', true === RW_Authority_Publisher::operator_release( $pd_pt ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 81 ) ) );
$admin->exec( "UPDATE wp_rw_managed_sites SET status = 'connected' WHERE id = 83" );
$pd_ran = false;
pd_test( 'M maintenance() runs the work inside a window and republishes afterwards', true === RW_Authority_Publisher::maintenance( 'db-upgrade', static function () use ( &$pd_ran ) {
	$pd_ran = pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' );
} ) && '0' === (string) $pd_ran && true === pd_admit( pd_stamp( 83 ) ) && 0 === (int) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) );
$pd_f                                = RW_Authority_Publisher::$pdo_factory;
RW_Authority_Publisher::$pdo_factory = static function () {
	return null;
};
$pd_ran                              = false;
pd_test( 'M if the window cannot be opened, maintenance() does not run the work', false === RW_Authority_Publisher::maintenance( 'db-upgrade', static function () use ( &$pd_ran ) {
	$pd_ran = true;
} ) && false === $pd_ran );
RW_Authority_Publisher::$pdo_factory = $pd_f;

RW_Authority_Publisher::$pdo_factory = static function () {
	return null; // The publisher cannot connect.
};
$GLOBALS['pd_raw_writes'] = array();
$GLOBALS['pd_settings_error'] = '';
pd_test( 'D1 with no publisher connection the pause form keeps the old value and shows an error', 0 === RW_Portal_Settings::sanitize_remote_paused( 1 ) && 'rw_pause_not_saved' === $GLOBALS['pd_settings_error'] && '0' === pd_val( "SELECT option_value FROM wp_options WHERE option_name = 'rw_portal_remote_actions_paused'" ) );
$pd_caps['profile']['capabilities'][0]['state'] = 'disabled_by_owner';
pd_test( 'D1 with no publisher connection a capability change is not stored at all', false === $pd_m->invoke( null, 81, $pd_caps ) && array() === $GLOBALS['pd_raw_writes'] );
pd_test( 'D1 with the switch on and no publisher connection, RW_Sites refuses the authority change', false === RW_Sites::update_site( 83, array( 'status' => 'suspended' ) ) && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 83' ) );
RW_Authority_Publisher::$pdo_factory = 'pd_connect';

// ---- Epochs never reused ----
$pd_s = pd_stamp( 81 );
$admin->exec( 'DELETE FROM wp_rwf_sec_authority_site WHERE site_id = 81' );
pd_mutate( array( 'type' => 'site', 'site_id' => 81 ), pd_noop() );
pd_test( 'a deleted site row comes back above every epoch issued; the old stamp is refused', (int) pd_stamp( 81 )['site_epoch'] > $pd_s['site_epoch'] && false === pd_admit( $pd_s ) && true === pd_admit( pd_stamp( 81 ) ) );

// ---- Connection and schema checks (fail closed) ----
$GLOBALS['wpdb']->fake_storage = str_repeat( 'f', 64 );
pd_test( 'a connection to a different database than WordPress\'s is refused (no writer runs)', null === RW_Authority_Publisher::connection() && false === RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'other db' ) ) );
$GLOBALS['wpdb']->fake_storage = null;
$admin->exec( 'ALTER TABLE wp_rw_authority_generations ENGINE=MyISAM' );
pd_test( 'a non-InnoDB shared table is refused', null === RW_Authority_Publisher::connection() );
$admin->exec( 'ALTER TABLE wp_rw_authority_generations ENGINE=InnoDB' );
$admin->exec( 'ALTER TABLE wp_rwf_sec_authority_site DROP COLUMN open_transitions' );
pd_test( 'a shared table missing an approved column is refused', null === RW_Authority_Publisher::connection() );
$admin->exec( 'ALTER TABLE wp_rwf_sec_authority_site ADD COLUMN open_transitions int unsigned NOT NULL DEFAULT 0' );
pd_test( 'with the schema restored, writers work again', null !== RW_Authority_Publisher::connection() && true === RW_Authority_Publisher::update_site( 81, array( 'site_name' => 'restored' ) ) );

foreach ( array( 'wp_rwf_sec_authority_portal', 'wp_rwf_sec_authority_installation', 'wp_rwf_sec_authority_site', 'wp_rw_authority_transitions', 'wp_rw_authority_generations', 'wp_rw_managed_sites', 'wp_rw_security_sites', 'wp_options', 'pd_scratch', 'pd_tr_hidden', 'pd_subs', 'wp_rw_authority_events', 'wp_rw_authority_marker_outbox', 'wp_rw_authority_site_tenants' ) as $t ) {
	$admin->exec( "DROP TABLE IF EXISTS {$t}" );
}
if ( $GLOBALS['pd_fail'] > 0 ) {
	fwrite( STDERR, "\n{$GLOBALS['pd_fail']} failed\n" );
	exit( 1 );
}
echo "Authority publisher DB tests passed\n";
