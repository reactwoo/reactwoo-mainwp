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
	public function prepare( $q, ...$a ) {
		foreach ( $a as $v ) {
			$q = preg_replace( '/%[sd]/', is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ), $q, 1 );
		}
		return $q;
	}
}

$admin = pd_connect();
foreach ( array( 'wp_rwf_sec_authority_portal', 'wp_rwf_sec_authority_installation', 'wp_rwf_sec_authority_site', 'wp_rw_authority_transitions', 'wp_rw_authority_generations', 'wp_rw_managed_sites', 'wp_rw_security_sites', 'wp_options', 'pd_scratch', 'pd_tr_hidden' ) as $t ) {
	$admin->exec( "DROP TABLE IF EXISTS {$t}" );
}
foreach ( RW_Authority_Publisher::schema( 'wp_' ) as $ddl ) {
	$admin->exec( $ddl );
}
$admin->exec( 'CREATE TABLE wp_rw_managed_sites (id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, subscription_id bigint unsigned NOT NULL, status varchar(20) NOT NULL, site_name varchar(100) NOT NULL DEFAULT \'\', PRIMARY KEY (id)) ENGINE=InnoDB' );
$admin->exec( 'CREATE TABLE wp_rw_security_sites (managed_site_id bigint unsigned NOT NULL, enabled tinyint NOT NULL DEFAULT 0, connector_state varchar(16) NOT NULL DEFAULT \'unknown\', PRIMARY KEY (managed_site_id)) ENGINE=InnoDB' );
$admin->exec( 'CREATE TABLE wp_options (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT \'yes\', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)) ENGINE=InnoDB' );
$admin->exec( "INSERT INTO wp_rw_managed_sites (id, user_id, subscription_id, status) VALUES (81, 12, 900, 'connected'), (82, 12, 900, 'connected'), (83, 14, 901, 'connected')" );
$admin->exec( "INSERT INTO wp_rw_security_sites (managed_site_id, enabled, connector_state) VALUES (81, 1, 'available'), (82, 1, 'available'), (83, 1, 'available')" );
$admin->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('rw_portal_remote_actions_paused', '0')" );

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
		'writes_allowed'   => 'connected' === $s['status'] && $sec,
		'paused'           => false,
		'fingerprint'      => hash( 'sha256', serialize( array( $s, $c ) ) ),
	);
};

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
pd_test( 'provision() creates the portal and installation rows and records the generation', true === RW_Authority_Publisher::provision() && '1' === (string) pd_val( 'SELECT ready FROM wp_rwf_sec_authority_portal' ) && $GLOBALS['pd_gen'] === pd_val( 'SELECT credential_generation FROM wp_rwf_sec_authority_installation' ) && '1' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_generations' ) );
pd_test( 'provision() refuses a second run', false === RW_Authority_Publisher::provision() );
foreach ( array( 81, 82, 83 ) as $pd_id ) {
	RW_Authority_Publisher::mutate( array( 'type' => 'site', 'site_id' => $pd_id ), pd_noop() );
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
$pd_r = RW_Authority_Publisher::mutate(
	array( 'type' => 'site', 'site_id' => 82 ),
	static function ( PDO $db ) {
		$db->exec( "UPDATE wp_rw_managed_sites SET status = 'suspended' WHERE id = 82" );
		throw new RuntimeException( 'source failed' );
	}
);
pd_test( 'a source write that throws is rolled back, the transition closes and the grant is republished', false === $pd_r && 'connected' === pd_val( 'SELECT status FROM wp_rw_managed_sites WHERE id = 82' ) && '0' === (string) pd_val( 'SELECT COUNT(*) FROM wp_rw_authority_transitions' ) && true === pd_admit( pd_stamp( 82 ) ) && false === pd_admit( $pd_s ) );
$pd_r = RW_Authority_Publisher::mutate(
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
pd_test( 'unknown options and bad column names are refused before any fence', false === RW_Authority_Publisher::set_option( 'blogname', 'x' ) && false === RW_Authority_Publisher::update_site( 81, array( 'status; DROP' => 'x' ) ) && false === RW_Authority_Publisher::mutate( array( 'type' => 'site', 'site_id' => '81' ), pd_noop() ) );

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

// ---- Epochs never reused ----
$pd_s = pd_stamp( 81 );
$admin->exec( 'DELETE FROM wp_rwf_sec_authority_site WHERE site_id = 81' );
RW_Authority_Publisher::mutate( array( 'type' => 'site', 'site_id' => 81 ), pd_noop() );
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

foreach ( array( 'wp_rwf_sec_authority_portal', 'wp_rwf_sec_authority_installation', 'wp_rwf_sec_authority_site', 'wp_rw_authority_transitions', 'wp_rw_authority_generations', 'wp_rw_managed_sites', 'wp_rw_security_sites', 'wp_options', 'pd_scratch', 'pd_tr_hidden' ) as $t ) {
	$admin->exec( "DROP TABLE IF EXISTS {$t}" );
}
if ( $GLOBALS['pd_fail'] > 0 ) {
	fwrite( STDERR, "\n{$GLOBALS['pd_fail']} failed\n" );
	exit( 1 );
}
echo "Authority publisher DB tests passed\n";
