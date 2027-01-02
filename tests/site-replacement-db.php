<?php
/**
 * RW_Site_Replacement (dormant) against a real MySQL/MariaDB, with a second
 * connection. Same RW_AUTHORITY_TEST_* variables and skip rules as
 * authority-publisher-db.php.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( '' === (string) getenv( 'RW_AUTHORITY_TEST_DSN' ) ) {
	if ( '1' === getenv( 'RW_AUTHORITY_TEST_REQUIRED' ) ) {
		fwrite( STDERR, "RW_AUTHORITY_TEST_DSN is required\n" );
		exit( 1 );
	}
	echo "Site replacement DB tests skipped (no RW_AUTHORITY_TEST_DSN)\n";
	exit( 0 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/db-wpdb.php';

class WP_Error {
	private $code;
	private $data;
	public function __construct( $code, $message = '', $data = array() ) {
		unset( $message );
		$this->code = $code;
		$this->data = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_data() {
		return $this->data;
	}
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
function wp_parse_url( $u, $c ) {
	return parse_url( $u, $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- test stub.
}
class RW_DB {
	public static function table( $t ) {
		return 'rp_' . $t;
	}
}
class RW_Audit {
	public static $events = array();
	public static function log( $e, $c = array() ) {
		self::$events[] = array( $e, $c );
	}
}
class RW_Connection_State {
	const AWAITING_SITE = 'awaiting_site';
}
class RW_Identity {
	public static function from_user( $id ) {
		return array( 'client_name' => 'Customer ' . $id, 'client_email' => "c{$id}@example.com", 'client_company' => '', 'client_phone' => '', 'client_locale' => 'en_GB', 'report_email' => "c{$id}@example.com", 'report_enabled' => 1 );
	}
}
class RW_Authority_Publisher {
	public static $retired = array( 81 => true );
	public static function site_retired( $id ) {
		return array_key_exists( $id, self::$retired ) ? self::$retired[ $id ] : false;
	}
}
class RW_Subscriptions {
	public static $owner = array();
	public static $hook;
	public static function validate_subscription_for_user( $sub, $user ) {
		if ( self::$hook ) {
			call_user_func( self::$hook );
		}
		return isset( self::$owner[ $sub ] ) && self::$owner[ $sub ] === $user ? (object) array() : new WP_Error( 'rw_subscription_owner' );
	}
}
class RW_Connection_Attempts {
	public static function open_site_ids( $ids ) {
		unset( $ids );
		return array();
	}
}
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-sites.php';
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-connection-orchestrator.php';

$GLOBALS['rp_fail'] = 0;
function rp_test( $name, $ok ) {
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'REPLACE ' . $name . "\n";
	$GLOBALS['rp_fail'] += $ok ? 0 : 1;
}
function rp_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : $r;
}
$wpdb = new HO_Wpdb();
$side = new HO_Wpdb();
$side->query( 'DROP TABLE IF EXISTS rp_managed_sites, rp_site_replacements' );
$src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' );
preg_match( '/CREATE TABLE \{\$managed_sites_table\} \((.*?)\) \{\$charset_collate\};/s', $src, $m );
$side->query( 'CREATE TABLE rp_managed_sites (' . $m[1] . ') ENGINE=InnoDB' );

$reset = static function () use ( $side ) {
	$side->query( 'DELETE FROM rp_managed_sites' );
	$side->query( 'DELETE FROM rp_site_replacements' );
	$side->query( "INSERT INTO rp_managed_sites (id, user_id, subscription_id, site_url, site_name, status, client_name, client_email, report_email, connected_at, created_at, updated_at) VALUES (81, 41, 900, 'https://a.example.com', 'a', 'connected', 'First', 'first@example.com', 'first-reports@example.com', NOW(), NOW(), NOW()), (82, 41, 900, 'https://b.example.com', 'b', 'connected', 'x', 'x@example.com', '', NOW(), NOW(), NOW()), (83, 41, 900, 'https://typo.example.com', 't', 'pending', 'x', 'x@example.com', '', NULL, NOW(), NOW())" );
	RW_Subscriptions::$owner         = array( 900 => 41 );
	RW_Subscriptions::$hook          = null;
	RW_Authority_Publisher::$retired = array( 81 => true );
	RW_Audit::$events                = array();
};
$state = static function () use ( $side ) {
	return array(
		$side->get_results( 'SELECT id, user_id, subscription_id, site_url, status, client_name, report_email, connected_at, connection_error_code FROM rp_managed_sites ORDER BY id' ),
		$side->get_results( 'SELECT old_site_id, new_site_id, user_id, subscription_id, state FROM rp_site_replacements ORDER BY old_site_id' ),
	);
};
$ids = static function ( $split ) {
	return array_map(
		static function ( $rows ) {
			$out = array_map(
				static function ( $r ) {
					return (int) $r->id;
				},
				$rows
			);
			sort( $out );
			return $out;
		},
		$split
	);
};

// Not loaded: as today.
$side->query( "INSERT INTO rp_managed_sites (id, user_id, subscription_id, site_url, site_name, status, connected_at, created_at, updated_at) VALUES (81, 41, 900, 'https://a.example.com', 'a', 'connected', NOW(), NOW(), NOW())" );
rp_test( 'dormant: without the class, places are counted as before', array( 'holding' => array( 81 ), 'abandoned' => array() ) === $ids( RW_Sites::slot_split_for_subscription( 900 ) ) && 1 === RW_Sites::count_other_sites_for_subscription( 900, 5 ) );
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-replacement.php';
rp_test( 'without its table nothing is created', 'rw_reconnect_unavailable' === rp_code( RW_Site_Replacement::prepare( 41, 81 ) ) );
rp_test( 'install() creates the table and can be repeated', RW_Site_Replacement::install() && RW_Site_Replacement::install() );

$reset();
$was = $ids( RW_Sites::slot_split_for_subscription( 900 ) );
$new = RW_Site_Replacement::prepare( 41, 81 );
list( $s, $b ) = $state();
$made = end( $s );
rp_test( 'the customer gets a new pending record for the same address, with their own details only', is_int( $new ) && $new > 83 && $new === (int) $made->id && array( 41, 900, 'https://a.example.com', 'pending', 'Customer 41', 'c41@example.com', null ) === array( (int) $made->user_id, (int) $made->subscription_id, $made->site_url, $made->status, $made->client_name, $made->report_email, $made->connected_at ) );
rp_test( 'the retired record is not changed', 'connected' === $s[0]->status && 'First' === $s[0]->client_name && 1 === count( $b ) && 'pending' === $b[0]->state );
$after = $state();
rp_test( 'asking again, or from a second tab, gives the same record', $new === RW_Site_Replacement::prepare( 41, 81 ) && $after == $state() && 1 === count( RW_Audit::$events ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.
rp_test( 'the two use one place, and the new record is not swept up as abandoned', array( 'holding' => array( 81, 82 ), 'abandoned' => array( 83 ) ) === $was && array( 'holding' => array( 82, $new ), 'abandoned' => array( 83 ) ) === $ids( RW_Sites::slot_split_for_subscription( 900 ) ) );
rp_test( 'finishing counts the other places without the retired one', 2 === RW_Sites::count_other_sites_for_subscription( 900, $new ) && 3 === RW_Sites::count_other_sites_for_subscription( 900, 5 ) );
rp_test( 'neither record can go through the ordinary connection yet; other sites can', 'rw_reconnect_needed' === rp_code( RW_Site_Replacement::may_connect( $s[0] ) ) && 'rw_reconnect_not_ready' === rp_code( RW_Site_Replacement::may_connect( $made ) ) && true === RW_Site_Replacement::may_connect( $s[1] ) );
RW_Authority_Publisher::$retired = array( 82 => null );
rp_test( 'when retirement cannot be read, nothing connects', 'rw_reconnect_unknown' === rp_code( RW_Site_Replacement::may_connect( $s[1] ) ) );

// Refusals change nothing.
$why = array();
foreach ( array(
	array( 'another customer', 55, 81, null ),
	array( 'a site that does not exist', 41, 999, null ),
	array( 'a plan that is not theirs or not active', 41, 81, static function () {
		RW_Subscriptions::$owner = array();
	} ),
	array( 'a site that is not retired', 41, 82, null ),
	array( 'retirement not readable', 41, 81, static function () {
		RW_Authority_Publisher::$retired = array( 81 => null );
	} ),
	array( 'already disconnected', 41, 81, static function () use ( $side ) {
		$side->query( "UPDATE rp_managed_sites SET status = 'disconnected' WHERE id = 81" );
	} ),
	array( 'changes hands while checking', 41, 81, static function () use ( $side ) {
		RW_Subscriptions::$hook = static function () use ( $side ) {
			$side->query( 'UPDATE rp_managed_sites SET user_id = 60 WHERE id = 81' );
		};
	} ),
) as $c ) {
	$reset();
	if ( $c[3] ) {
		call_user_func( $c[3] );
	}
	$r     = RW_Site_Replacement::prepare( $c[1], $c[2] );
	$why[] = rp_code( $r );
	$why[] = 3 === count( $state()[0] ) && array() === $state()[1];
}
rp_test( 'refused, with nothing created: other customer, no site, no plan, not retired, not readable, disconnected, changing hands', array( 'rw_reconnect_not_yours', true, 'rw_reconnect_not_yours', true, 'rw_subscription_owner', true, 'rw_reconnect_not_needed', true, 'rw_reconnect_unavailable', true, 'rw_reconnect_not_connected', true, 'rw_reconnect_not_yours', true ) === $why );

// The site moves on again before or during the reconnection.
$reset();
$first = RW_Site_Replacement::prepare( 41, 81 );
$side->query( 'UPDATE rp_managed_sites SET user_id = 60 WHERE subscription_id = 900' );
RW_Subscriptions::$owner = array( 900 => 60 );
$next = RW_Site_Replacement::prepare( 60, 81 );
list( $s, $b ) = $state();
rp_test( 'a third customer never gets the second one\'s unfinished record', is_int( $next ) && $next !== $first && 1 === count( $b ) && 60 === (int) $b[0]->user_id && array( 'disconnected', 'superseded' ) === array( $s[3]->status, $s[3]->connection_error_code ) );
$side->query( "UPDATE rp_site_replacements SET state = 'switching', user_id = 41" );
$was = $state();
rp_test( 'once the switch has begun for someone else, staff must look; it cannot be cancelled', 'rw_reconnect_in_progress' === rp_code( RW_Site_Replacement::prepare( 60, 81 ) ) && false === RW_Site_Replacement::cancel( 81 ) && $was == $state() ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares rows by value.

$reset();
$new = RW_Site_Replacement::prepare( 41, 81 );
rp_test( 'cancelling an unused replacement gives the place back, and its id is not used again', RW_Site_Replacement::cancel( 81 ) && array( 'holding' => array( 81, 82 ), 'abandoned' => array( 83 ) ) === $ids( RW_Sites::slot_split_for_subscription( 900 ) ) && ! RW_Site_Replacement::cancel( 81 ) && RW_Site_Replacement::prepare( 41, 81 ) > $new );
$side->query( 'UPDATE rp_managed_sites SET connected_at = NOW() WHERE status = \'pending\' AND id > 83' );
rp_test( 'one that has connected is not cancelled', false === RW_Site_Replacement::cancel( 81 ) && 1 === count( $state()[1] ) );

// Stopped at every write, by an error or a lost connection.
$stopped = array();
foreach ( array( 'error', 'reconnect' ) as $how ) {
	foreach ( array( 'INSERT INTO rp_managed_sites', 'SELECT LAST_INSERT_ID', 'INSERT INTO rp_site_replacements', 'COMMIT' ) as $at ) {
		$reset();
		$wpdb->before = static function ( $q, $self ) use ( $at, $how ) {
			if ( 0 === strpos( $q, $at ) ) {
				$self->before = null;
				if ( 'error' === $how ) {
					try {
						$self->pdo->exec( 'KILL CONNECTION_ID()' );
					} catch ( PDOException $e ) {
						unset( $e ); // KILL reports its own connection as lost.
					}
				} else {
					$self->connect();
				}
			}
		};
		$r            = rp_code( RW_Site_Replacement::prepare( 41, 81 ) );
		$wpdb->before = null;
		$wpdb->connect();
		$stopped[] = 'rw_reconnect_unavailable' === $r && 3 === count( $state()[0] ) && array() === $state()[1] && is_int( RW_Site_Replacement::prepare( 41, 81 ) ) && 4 === count( $state()[0] );
	}
}
rp_test( 'stopped at any point, no stray record is left, and a repeat succeeds', array_fill( 0, 8, true ) === $stopped );

$reset();
$side->query( 'START TRANSACTION' );
$side->query( 'SELECT * FROM rp_managed_sites WHERE id = 81 FOR UPDATE' );
$busy = rp_code( RW_Site_Replacement::prepare( 41, 81 ) );
$side->query( 'ROLLBACK' );
rp_test( 'while another request works on the same site it gives up cleanly', 'rw_reconnect_unavailable' === $busy && 3 === count( $state()[0] ) );

$side->query( 'DROP TABLE rp_site_replacements' );
rp_test( 'if the pairs cannot be read, no place is given away and nothing is closed', array( 'holding' => array( 81, 82, 83 ), 'abandoned' => array() ) === $ids( RW_Sites::slot_split_for_subscription( 900 ) ) );
$portal = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal.php' ) . $src;
rp_test( 'dormant: the plugin neither loads nor installs it', false === strpos( $portal, 'site-replacement' ) && false === strpos( $portal, 'RW_Site_Replacement' ) );

$side->query( 'DROP TABLE IF EXISTS rp_managed_sites, rp_site_replacements' );
echo $GLOBALS['rp_fail'] ? "\n{$GLOBALS['rp_fail']} failed\n" : "\nSite replacement DB tests passed\n";
exit( $GLOBALS['rp_fail'] ? 1 : 0 );
