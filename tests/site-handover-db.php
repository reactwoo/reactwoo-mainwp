<?php
/**
 * RW_Maint_Handover (dormant) against a real MySQL/MariaDB, with a second
 * connection. Runs in its own process, as authority-publisher-db.php does:
 * same RW_AUTHORITY_TEST_* variables, same skip and REQUIRED rules.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( '' === (string) getenv( 'RW_AUTHORITY_TEST_DSN' ) ) {
	if ( '1' === getenv( 'RW_AUTHORITY_TEST_REQUIRED' ) ) {
		fwrite( STDERR, "RW_AUTHORITY_TEST_DSN is required\n" );
		exit( 1 );
	}
	echo "Site hand-over DB tests skipped (no RW_AUTHORITY_TEST_DSN)\n";
	exit( 0 );
}
define( 'ABSPATH', __DIR__ . '/' );

/** The parts of $wpdb the class uses, including silent reconnection. */
final class HO_Wpdb {
	public $prefix     = 'ho_';
	public $last_error = '';
	public $pdo;
	public $before; // Callable run before each query: fn( $sql, $self ).
	public function __construct() {
		$this->connect();
	}
	public function connect() {
		$this->pdo = new PDO( (string) getenv( 'RW_AUTHORITY_TEST_DSN' ), (string) getenv( 'RW_AUTHORITY_TEST_USER' ), (string) getenv( 'RW_AUTHORITY_TEST_PASS' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'SET SESSION innodb_lock_wait_timeout = 1' );
	}
	public function prepare( $q, ...$a ) {
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( &$i, $a ) {
				$v = $a[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
			},
			$q
		);
	}
	private function go( $q ) {
		$this->last_error = '';
		if ( $this->before ) {
			call_user_func( $this->before, $q, $this );
		}
		try {
			return $this->pdo->query( $q );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
	public function query( $q ) {
		$s = $this->go( $q );
		return false === $s ? false : ( preg_match( '/^(UPDATE|INSERT)/', $q ) ? $s->rowCount() : true );
	}
	public function get_var( $q ) {
		$s = $this->go( $q );
		$v = $s ? $s->fetchColumn() : false;
		return false === $v ? null : $v;
	}
	public function get_row( $q ) {
		$s = $this->go( $q );
		$v = $s ? $s->fetch( PDO::FETCH_OBJ ) : false;
		return $v ? $v : null;
	}
	public function get_results( $q ) {
		$s = $this->go( $q );
		return $s ? $s->fetchAll( PDO::FETCH_OBJ ) : null;
	}
}
class RW_Maint_DB {
	public static function table( $t ) {
		return 'ho_rw_maint_' . $t;
	}
}
class RW_Maint_Audit {
	public static $events = array();
	public static function log( $e, $c = array() ) {
		self::$events[] = array( $e, $c );
	}
}
class RW_Maint_MainWP {
	public static $matches = true;
	public static function urls_match( $a, $b ) {
		return rtrim( $a, '/' ) === rtrim( $b, '/' );
	}
	public static function current_mainwp_target( $site ) {
		unset( $site );
		return self::$matches;
	}
}
require __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-sites.php';
require __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-handover.php';

$GLOBALS['ho_fail'] = 0;
function ho_test( $name, $ok ) {
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'HANDOVER ' . $name . "\n";
	$GLOBALS['ho_fail'] += $ok ? 0 : 1;
}
$wpdb = new HO_Wpdb();
$side = new HO_Wpdb();
$side->query( 'DROP TABLE IF EXISTS ho_rw_maint_sites, ho_rw_maint_site_handovers' );
ho_test( 'without its table nothing runs', false === RW_Maint_Handover::ready() && 'unavailable' === RW_Maint_Handover::run( array() ) );

// The sites table exactly as the plugin defines it.
$src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
preg_match( '/CREATE TABLE \{\$sites_table\} \((.*?)\) \{\$charset_collate\};/s', $src, $m );
$side->query( 'CREATE TABLE ho_rw_maint_sites (' . $m[1] . ') ENGINE=InnoDB' );
ho_test( 'install() creates the table and can be repeated', RW_Maint_Handover::install() && RW_Maint_Handover::install() );

$reset = static function () use ( $side ) {
	$side->query( 'DELETE FROM ho_rw_maint_sites' );
	$side->query( 'DELETE FROM ho_rw_maint_site_handovers' );
	$side->query( "INSERT INTO ho_rw_maint_sites (portal_site_id, subscription_id, user_id, site_url, mainwp_site_id, status, client_name, client_email, report_email, last_backup_ref, created_at, updated_at) VALUES (81, 900, 12, 'https://a.example.com', 32, 'active', 'First', 'first@example.com', 'first-reports@example.com', 'snap-1', NOW(), NOW()), (90, 901, 14, 'https://b.example.com', 40, 'active', 'Other', 'other@example.com', '', NULL, NOW(), NOW())" );
	RW_Maint_Audit::$events = array();
};
$state = static function () use ( $side ) {
	return array(
		$side->get_results( 'SELECT portal_site_id, subscription_id, user_id, mainwp_site_id, status, client_name, client_email, client_company, report_email, report_enabled, last_backup_ref FROM ho_rw_maint_sites ORDER BY portal_site_id' ),
		$side->get_results( 'SELECT old_site_id, new_site_id, user_id, subscription_id, mainwp_site_id, attempt FROM ho_rw_maint_site_handovers ORDER BY old_site_id' ),
	);
};
$req = static function ( $old, $new, $user = 41, array $change = array() ) {
	return array_merge(
		array(
			'schema'             => 'maint.site-handover/v1',
			'attempt'            => 'try-1',
			'old_portal_site_id' => $old,
			'new_portal_site_id' => $new,
			'user_id'            => $user,
			'subscription_id'    => 900,
			'site_url'           => 'https://a.example.com',
			'client'             => array( 'client_name' => 'Second', 'client_email' => 'second@example.com', 'client_company' => '', 'client_locale' => 'en_GB', 'report_email' => '' ),
		),
		$change
	);
};

// Request shape.
$good = $req( 81, 200 );
$bad  = array( null, 'x', array(), $good + array( 'extra' => 1 ), array_diff_key( $good, array( 'attempt' => 1 ) ), $req( 81, 81 ), $req( 0, 200 ), $req( '81', 200 ), $req( 81, 200, 41, array( 'site_url' => 'http://a.example.com' ) ), $req( 81, 200, 41, array( 'attempt' => "a\n" ) ), $req( 81, 200, 41, array( 'client' => array( 'client_name' => 'x' ) ) ), $req( 81, 200, 41, array( 'client' => $good['client'] + array( 'phone' => '1' ) ) ), $req( 81, 200, 41, array( 'schema' => 'maint.site-handover/v2' ) ) );
ho_test( 'only the exact request shape is read', $good === RW_Maint_Handover::parse( $good ) && array() === array_filter( array_map( array( 'RW_Maint_Handover', 'parse' ), $bad ) ) );

// The hand-over.
$reset();
$r              = RW_Maint_Handover::run( $good );
list( $s, $b ) = $state();
ho_test( 'the old id lets go and the new id works with the same entry', 'handed_over' === $r && 3 === count( $s ) && array( 'disconnected', 0 ) === array( $s[0]->status, (int) $s[0]->mainwp_site_id ) && array( 200, 'active', 32, 41 ) === array( (int) $s[2]->portal_site_id, $s[2]->status, (int) $s[2]->mainwp_site_id, (int) $s[2]->user_id ) );
ho_test( "none of the first customer's details are carried over, and the old record keeps its own", 'Second' === $s[2]->client_name && '' === $s[2]->report_email && 0 === (int) $s[2]->report_enabled && null === $s[2]->last_backup_ref && 'First' === $s[0]->client_name && 12 === (int) $s[0]->user_id );
ho_test( 'the pair is written down and audited once; other sites are untouched', 1 === count( $b ) && array( 81, 200, 41, 32 ) === array( (int) $b[0]->old_site_id, (int) $b[0]->new_site_id, (int) $b[0]->user_id, (int) $b[0]->mainwp_site_id ) && 1 === count( RW_Maint_Audit::$events ) && 40 === (int) $s[1]->mainwp_site_id );
$after = $state();
ho_test( 'repeating it, even from a later attempt, changes nothing', 'already' === RW_Maint_Handover::run( $good ) && 'already' === RW_Maint_Handover::run( $req( 81, 200, 41, array( 'attempt' => 'try-2' ) ) ) && $after == $state() && 1 === count( RW_Maint_Audit::$events ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.
ho_test( 'offboarding the old id would leave the entry to the new one, and the last id may remove it', true === RW_Maint_Sites::entry_in_use_elsewhere( 32, (int) $side->get_var( 'SELECT id FROM ho_rw_maint_sites WHERE portal_site_id = 81' ) ) && false === RW_Maint_Sites::entry_in_use_elsewhere( 32, (int) $side->get_var( 'SELECT id FROM ho_rw_maint_sites WHERE portal_site_id = 200' ) ) );
$no = array();
foreach ( array( $req( 81, 201 ), $req( 81, 200, 55 ), $req( 200, 81, 12 ), $req( 200, 90 ), $req( 300, 301 ) ) as $q ) {
	$no[] = RW_Maint_Handover::run( $q );
}
ho_test( 'a second replacement, another customer, a returning old id, an id in use and an unknown site are refused', array( 'replaced', 'replaced', 'retired_id', 'id_in_use', 'unknown_site' ) === $no && $after == $state() ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.
ho_test( 'first, second, first again: a third id, one of them working', 'handed_over' === RW_Maint_Handover::run( $req( 200, 210, 12 ) ) && '1' === (string) $side->get_var( "SELECT COUNT(*) FROM ho_rw_maint_sites WHERE mainwp_site_id = 32 AND status = 'active' AND portal_site_id = 210" ) && 2 === count( $state()[1] ) );

// Refusals that depend on the site itself.
$why = array();
foreach ( array( "UPDATE ho_rw_maint_sites SET status = 'disconnected' WHERE portal_site_id = 81", 'UPDATE ho_rw_maint_sites SET mainwp_site_id = 0 WHERE portal_site_id = 81', "UPDATE ho_rw_maint_sites SET site_url = 'https://moved.example.com' WHERE portal_site_id = 81", 'UPDATE ho_rw_maint_sites SET mainwp_site_id = 32 WHERE portal_site_id = 90' ) as $sql ) {
	$reset();
	$side->query( $sql );
	$was   = $state();
	$why[] = RW_Maint_Handover::run( $good );
	$why[] = $was == $state(); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.
}
$reset();
RW_Maint_MainWP::$matches = false;
$why[]                    = RW_Maint_Handover::run( $good );
RW_Maint_MainWP::$matches = true;
ho_test( 'a site not working, a different website or an entry shared with another id is refused unchanged', array( 'not_working', true, 'not_working', true, 'wrong_site', true, 'shared', true, 'wrong_site' ) === $why );

// Stopped at every statement, by an error or by a lost connection.
$stopped = array();
foreach ( array( 'error', 'reconnect' ) as $how ) {
	foreach ( array( 'UPDATE ho_rw_maint_sites', 'INSERT INTO ho_rw_maint_sites', 'INSERT INTO ho_rw_maint_site_handovers', 'COMMIT' ) as $at ) {
		$reset();
		$was          = $state();
		$wpdb->before = static function ( $q, $self ) use ( $at, $how ) {
			if ( 0 === strpos( $q, $at ) ) {
				$self->before = null;
				if ( 'error' === $how ) {
					$self->pdo->exec( 'KILL CONNECTION_ID()' );
				} else {
					$self->connect(); // As WordPress does, without saying so.
				}
			}
		};
		try {
			$r = RW_Maint_Handover::run( $good );
		} catch ( PDOException $e ) {
			$r = 'error'; // KILL itself reports the lost connection.
		}
		$wpdb->before = null;
		$wpdb->connect();
		$same      = $was == $state(); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.
		$stopped[] = array( $how, $at, $r, $same, RW_Maint_Handover::run( $good ) );
	}
}
$clean = array_filter(
	$stopped,
	static function ( $x ) {
		return ! $x[3] || 'handed_over' !== $x[4];
	}
);
ho_test( 'stopped at any point, nothing is half done and a repeat completes it', array() === $clean );
ho_test( 'a hand-over that was not saved is never reported as done', array() === array_filter( $stopped, static function ( $x ) {
	return 'error' !== $x[2];
} ) );

// Two at once.
$reset();
$side->query( 'START TRANSACTION' );
$side->query( 'SELECT * FROM ho_rw_maint_sites WHERE portal_site_id = 81 FOR UPDATE' );
$busy = RW_Maint_Handover::run( $good );
$side->query( 'ROLLBACK' );
ho_test( 'while another is working on the same site it gives up cleanly, then succeeds', 'error' === $busy && 'handed_over' === RW_Maint_Handover::run( $good ) );

$bridge = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-bridge.php' ) . (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php' ) . $src;
ho_test( 'dormant: the plugin neither loads, mounts nor installs it', false === stripos( $bridge, 'handover' ) );

$side->query( 'DROP TABLE IF EXISTS ho_rw_maint_sites, ho_rw_maint_site_handovers' );
echo $GLOBALS['ho_fail'] ? "\n{$GLOBALS['ho_fail']} failed\n" : "\nSite hand-over DB tests passed\n";
exit( $GLOBALS['ho_fail'] ? 1 : 0 );
