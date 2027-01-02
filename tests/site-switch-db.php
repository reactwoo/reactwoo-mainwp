<?php
/**
 * RW_Site_Switch (dormant) against a real MySQL/MariaDB and the hub's own
 * RW_Maint_Handover, so the two sides' request and answer are checked
 * together. Same RW_AUTHORITY_TEST_* variables and skip rules as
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
	echo "Site switch DB tests skipped (no RW_AUTHORITY_TEST_DSN)\n";
	exit( 0 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/db-wpdb.php';

class WP_Error {
	private $code;
	private $data;
	public $message;
	public function __construct( $code, $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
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
function current_time( $type, $gmt ) {
	unset( $type, $gmt );
	return gmdate( 'Y-m-d H:i:s' );
}
function do_action( $hook, $arg ) {
	$GLOBALS['sw_alerts'][] = array( $hook, $arg );
}
class RW_DB {
	public static function table( $t ) {
		return 'sw_' . $t;
	}
}
class RW_Maint_DB {
	public static function table( $t ) {
		return 'sw_hub_' . $t;
	}
}
class RW_Audit {
	public static $events = array();
	public static function log( $e, $c = array() ) {
		self::$events[] = $e;
	}
}
class RW_Maint_Audit extends RW_Audit {}
class RW_Maint_MainWP {
	public static function urls_match( $a, $b ) {
		return rtrim( $a, '/' ) === rtrim( $b, '/' );
	}
	public static function current_mainwp_target( $site ) {
		return 32 === (int) $site->mainwp_site_id;
	}
}
class RW_Site_Url {
	public static function same_site( $a, $b ) {
		return rtrim( $a, '/' ) === rtrim( $b, '/' );
	}
}
class RW_Connection_State {
	const AWAITING_SITE = 'awaiting_site';
	const CONNECTED     = 'connected';
	const NOT_STARTED   = 'not_started';
}
class RW_Identity {
	public static function from_user( $id ) {
		return array( 'client_name' => 'Customer ' . $id, 'client_email' => "c{$id}@example.com", 'client_company' => '', 'client_phone' => '', 'client_locale' => 'en_GB', 'report_email' => "c{$id}@example.com", 'report_enabled' => 1 );
	}
}
class RW_Authority_Publisher {
	public static $retired = true;
	public static function site_retired( $id ) {
		return 81 === (int) $id ? self::$retired : false;
	}
}
class RW_Subscriptions {
	public static $answer = true;
	public static function validate_subscription_for_user( $sub, $user ) {
		unset( $sub, $user );
		return true === self::$answer ? (object) array() : new WP_Error( self::$answer );
	}
}
class RW_Tokens {
	public static $keys = array();
	public static function get_site_secret( $id ) {
		return isset( self::$keys[ $id ] ) ? self::$keys[ $id ] : false;
	}
	public static function delete_site_secret( $id ) {
		unset( self::$keys[ $id ] );
	}
}
/** The portal's hub client, answering with the hub's own code. */
class RW_Maint_Client {
	public static $calls   = array();
	public static $before  = null; // fn( $call ): mixed, non-null replaces the answer.
	public static $after   = null; // fn( $call ), once the hub has done its work.
	public static $checked = true;
	public static function hand_over_site( array $payload ) {
		self::$calls[] = 'handover';
		$r             = self::$before ? call_user_func( self::$before, 'handover' ) : null;
		if ( null !== $r ) {
			return $r;
		}
		$body = RW_Maint_Handover::parse( json_decode( json_encode( $payload ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- as it travels.
		$code = null === $body ? 'malformed' : RW_Maint_Handover::run( $body );
		if ( self::$after ) {
			$r = call_user_func( self::$after, 'handover' );
			if ( null !== $r ) {
				return $r;
			}
		}
		if ( in_array( $code, array( 'handed_over', 'already' ), true ) ) {
			return array( 'result' => $code, 'old_portal_site_id' => $body['old_portal_site_id'], 'new_portal_site_id' => $body['new_portal_site_id'] );
		}
		return new WP_Error( 'rw_maint_bad_response', '', array( 'status' => 'malformed' === $code ? 400 : ( in_array( $code, array( 'unavailable', 'error' ), true ) ? 503 : 409 ), 'body' => array( 'code' => 'rw_maint_handover_' . $code ) ) );
	}
	public static function enroll_site( $site, array $extra = array(), $key = '' ) {
		unset( $extra, $key );
		self::$calls[] = 'enrol ' . (int) $site->id;
		$r             = self::$before ? call_user_func( self::$before, 'enrol' ) : null;
		return null !== $r ? $r : array( 'maint_site_id' => 7, 'management_connected' => self::$checked, 'initial_check' => self::$checked, 'initial_sync' => self::$checked );
	}
}
$root = __DIR__ . '/../';
require $root . 'reactwoo-support-portal/includes/class-rw-sites.php';
require $root . 'reactwoo-support-portal/includes/class-rw-site-replacement.php';
require $root . 'reactwoo-support-portal/includes/class-rw-site-switch.php';
require $root . 'reactwoo-maint-bridge/includes/class-rw-maint-handover.php';

$GLOBALS['sw_fail'] = 0;
function sw_test( $name, $ok ) {
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'SWITCH ' . $name . "\n";
	$GLOBALS['sw_fail'] += $ok ? 0 : 1;
}
function sw_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'done';
}
$wpdb = new HO_Wpdb();
$side = new HO_Wpdb();
$side->query( 'DROP TABLE IF EXISTS sw_managed_sites, sw_site_replacements, sw_hub_sites, sw_hub_site_handovers' );
preg_match( '/CREATE TABLE \{\$managed_sites_table\} \((.*?)\) \{\$charset_collate\};/s', (string) file_get_contents( $root . 'reactwoo-support-portal/includes/class-rw-db.php' ), $m );
$side->query( 'CREATE TABLE sw_managed_sites (' . $m[1] . ') ENGINE=InnoDB' );
preg_match( '/CREATE TABLE \{\$sites_table\} \((.*?)\) \{\$charset_collate\};/s', (string) file_get_contents( $root . 'reactwoo-maint-bridge/includes/class-rw-maint-db.php' ), $m );
$side->query( 'CREATE TABLE sw_hub_sites (' . $m[1] . ') ENGINE=InnoDB' );
RW_Site_Replacement::install();
RW_Maint_Handover::install();

// A website that moved from customer 12 to 41, with a paired new record.
$start = static function () use ( $side ) {
	foreach ( array( 'managed_sites', 'site_replacements', 'hub_sites', 'hub_site_handovers' ) as $t ) {
		$side->query( "DELETE FROM sw_{$t}" );
	}
	$side->query( "INSERT INTO sw_managed_sites (id, user_id, subscription_id, site_url, site_name, status, connection_state, connected_at, created_at, updated_at) VALUES (81, 41, 900, 'https://a.example.com', 'a', 'connected', 'connected', NOW(), NOW(), NOW())" );
	$side->query( "INSERT INTO sw_hub_sites (portal_site_id, subscription_id, user_id, site_url, mainwp_site_id, status, client_name, created_at, updated_at) VALUES (81, 900, 12, 'https://a.example.com', 32, 'active', 'First', NOW(), NOW())" );
	RW_Authority_Publisher::$retired = true;
	RW_Subscriptions::$answer        = true;
	RW_Maint_Client::$calls          = array();
	RW_Maint_Client::$before         = null;
	RW_Maint_Client::$after          = null;
	RW_Maint_Client::$checked        = true;
	RW_Audit::$events                = array();
	$GLOBALS['sw_alerts']            = array();
	$new                             = RW_Site_Replacement::prepare( 41, 81 );
	RW_Tokens::$keys                 = array( 81 => 'old', $new => 'new' );
	return $new;
};
$look = static function ( $new ) use ( $side ) {
	$p = $side->get_row( 'SELECT * FROM sw_site_replacements WHERE old_site_id = 81' );
	return array(
		'old'  => (string) $side->get_var( 'SELECT status FROM sw_managed_sites WHERE id = 81' ),
		'new'  => (string) $side->get_var( "SELECT status FROM sw_managed_sites WHERE id = {$new}" ),
		'pair' => $p->state,
		'why'  => $p->last_code,
		'hub'  => (string) $side->get_var( "SELECT GROUP_CONCAT(portal_site_id) FROM sw_hub_sites WHERE mainwp_site_id = 32 AND status = 'active'" ),
		'keys' => array_keys( RW_Tokens::$keys ),
	);
};
$finished = static function ( $new ) {
	return array( 'old' => 'disconnected', 'new' => 'connected', 'pair' => 'complete', 'why' => '', 'hub' => (string) $new, 'keys' => array( $new ) );
};
$clock = static function ( $ago ) use ( $side ) { // Make the switch this old, and due.
	$side->query( 'UPDATE sw_site_replacements SET switching_at = ' . $side->pdo->quote( gmdate( 'Y-m-d H:i:s', time() - $ago ) ) . ', next_at = ' . $side->pdo->quote( gmdate( 'Y-m-d H:i:s', time() - 1 ) ) . ', lease_until = NULL' );
};

$new = $start();
$r   = RW_Site_Switch::begin( $new, 'try-1' );
sw_test( 'after pairing, hub and portal both move to the new record, and the old key is gone', 'done' === sw_code( $r ) && $finished( $new ) === $look( $new ) && array( 'handover', "enrol {$new}" ) === RW_Maint_Client::$calls );
sw_test( 'the hub has the new customer and nothing of the first', array( '41', 'Customer 41' ) === array( (string) $side->get_var( "SELECT user_id FROM sw_hub_sites WHERE portal_site_id = {$new}" ), (string) $side->get_var( "SELECT client_name FROM sw_hub_sites WHERE portal_site_id = {$new}" ) ) );
RW_Maint_Client::$calls = array();
sw_test( 'once complete nothing more is sent, and the site reconnects like any other', ! RW_Site_Switch::waiting_for( $new ) && 'rw_reconnect_working' === sw_code( RW_Site_Switch::begin( $new, 'try-2' ) ) && array() === RW_Maint_Client::$calls && true === RW_Site_Replacement::may_connect( RW_Sites::get_site( $new ) ) && 0 === RW_Site_Switch::run_due( time() + 99999 ) );

// Interrupted at each step, then finished by the retry.
$down  = new WP_Error( 'rw_maint_request_failed' );
$cases = array(
	'hub down'                            => static function () use ( $down ) {
		RW_Maint_Client::$before = static function ( $c ) use ( $down ) {
			return 'handover' === $c ? $down : null;
		};
	},
	'hub answer lost after it moved'      => static function () use ( $down ) {
		RW_Maint_Client::$after = static function () use ( $down ) {
			return $down;
		};
	},
	'hub answer about another site'       => static function () {
		RW_Maint_Client::$before = static function ( $c ) {
			return 'handover' === $c ? array( 'result' => 'handed_over', 'old_portal_site_id' => 81, 'new_portal_site_id' => 5 ) : null;
		};
	},
	'enrolment fails'                     => static function () use ( $down ) {
		RW_Maint_Client::$before = static function ( $c ) use ( $down ) {
			return 'enrol' === $c ? $down : null;
		};
	},
	'first check fails'                   => static function () {
		RW_Maint_Client::$checked = false;
	},
	'plan on hold'                        => static function () {
		RW_Subscriptions::$answer = 'rw_subscription_inactive';
	},
	'retirement cannot be read'           => static function () {
		RW_Authority_Publisher::$retired = null;
	},
);
$bad = array();
foreach ( $cases as $name => $break ) {
	$new = $start();
	$break();
	$r = sw_code( RW_Site_Switch::begin( $new, 'try-1' ) );
	$s = $look( $new );
	$q = RW_Site_Switch::run_due( time() ); // Not due yet.
	RW_Maint_Client::$before         = null;
	RW_Maint_Client::$after          = null;
	RW_Maint_Client::$checked        = true;
	RW_Subscriptions::$answer        = true;
	RW_Authority_Publisher::$retired = true;
	if ( 'rw_reconnect_working' !== $r || 'switching' !== $s['pair'] || 'connected' === $s['new'] || 'connected' !== $s['old'] || ! in_array( 81, $s['keys'], true ) || 0 !== $q || array() !== $GLOBALS['sw_alerts'] ) {
		$bad[] = $name . ' (stopped)';
	}
	if ( 1 !== RW_Site_Switch::run_due( time() + 120 ) || $finished( $new ) !== $look( $new ) ) {
		$bad[] = $name . ' (retried)';
	}
}
sw_test( 'interrupted at any step it is never shown as connected, and the retry finishes it: ' . ( $bad ? implode( ', ', $bad ) : count( $cases ) . ' cases' ), array() === $bad );

// Unsafe: stop at once, tell staff once, do not try again.
$unsafe = array(
	'customer_changed'  => static function () use ( $side ) {
		$side->query( 'UPDATE sw_managed_sites SET user_id = 60' );
	},
	'not_retired'       => static function () {
		RW_Authority_Publisher::$retired = false;
	},
	'no_key'            => static function () {
		RW_Tokens::$keys = array( 81 => 'old' );
	},
	'address_changed'   => static function () use ( $side ) {
		$side->query( "UPDATE sw_managed_sites SET site_url = 'https://other.example.com' WHERE id = 81" );
	},
	'new_record_closed' => static function () use ( $side ) {
		$side->query( "UPDATE sw_managed_sites SET status = 'disconnected' WHERE id > 81" );
	},
	'hub_shared'        => static function () use ( $side ) {
		$side->query( "INSERT INTO sw_hub_sites (portal_site_id, subscription_id, user_id, site_url, mainwp_site_id, status, created_at, updated_at) VALUES (90, 1, 1, 'https://a.example.com', 32, 'active', NOW(), NOW())" );
	},
);
$bad = array();
foreach ( $unsafe as $why => $break ) {
	$new = $start();
	$break();
	$r = sw_code( RW_Site_Switch::begin( $new, 'try-1' ) );
	$s = $look( $new );
	if ( 'rw_reconnect_held' !== $r || 'held' !== $s['pair'] || $why !== $s['why'] || 'connected' !== $s['old'] || 1 !== count( $GLOBALS['sw_alerts'] ) || 'held' !== $GLOBALS['sw_alerts'][0][1]['level'] || 0 !== RW_Site_Switch::run_due( time() + 99999 ) || 'rw_reconnect_held' !== sw_code( RW_Site_Switch::begin( $new, 'try-2' ) ) ) {
		$bad[] = $why;
	}
}
sw_test( 'anything unsafe stops at once, alerts once and waits for staff: ' . ( $bad ? implode( ', ', $bad ) : count( $unsafe ) . ' cases' ), array() === $bad );

// The customer changes again between the two hub requests.
$new                    = $start();
RW_Maint_Client::$after = static function () use ( $side ) {
	$side->query( 'UPDATE sw_managed_sites SET user_id = 60' );
};
$r = sw_code( RW_Site_Switch::begin( $new, 'try-1' ) );
sw_test( 'a change of customer after the hub moved stops before enrolment', 'rw_reconnect_held' === $r && array( 'handover' ) === RW_Maint_Client::$calls && 'customer_changed' === $look( $new )['why'] );
RW_Maint_Client::$after = null;
$side->query( 'UPDATE sw_managed_sites SET user_id = 41' );
sw_test( 'staff can release a held switch, and it finishes', RW_Site_Switch::release( 81, time() ) && ! RW_Site_Switch::release( 81, time() ) && 1 === RW_Site_Switch::run_due( time() + 1 ) && $finished( $new ) === $look( $new ) );

// Alerts by age, each once; then give up.
$new                     = $start();
RW_Maint_Client::$before = static function () use ( $down ) {
	return $down;
};
RW_Site_Switch::begin( $new, 'try-1' );
$levels = array();
foreach ( array( 60, 540, 660, 700, 3500, 3700, 9000, 86300, 86500 ) as $age ) {
	$clock( $age );
	RW_Site_Switch::run_due( time() );
	$levels[ $age ] = count( $GLOBALS['sw_alerts'] );
}
sw_test( 'staff are told after 10 minutes, after an hour and when it gives up after a day, once each', array( 60 => 0, 540 => 0, 660 => 1, 700 => 1, 3500 => 1, 3700 => 2, 9000 => 2, 86300 => 2, 86500 => 3 ) === $levels && array( 'warning', 'escalated', 'held' ) === array_column( array_column( $GLOBALS['sw_alerts'], 1 ), 'level' ) && 'held' === $look( $new )['pair'] );

// Waits grow and are spread out, up to a limit.
$new = $start();
RW_Maint_Client::$before = static function () use ( $down ) {
	return $down;
};
RW_Site_Switch::begin( $new, 'try-1' );
$ok = true;
foreach ( array( 1 => 60, 2 => 120, 3 => 240, 4 => 480, 5 => 900, 6 => 900 ) as $try => $least ) {
	if ( $try > 1 ) {
		$clock( 60 );
		RW_Site_Switch::run_due( time() );
	}
	$row  = $side->get_row( 'SELECT tries, next_at, updated_at FROM sw_site_replacements' );
	$wait = strtotime( $row->next_at ) - strtotime( $row->updated_at );
	$ok   = $ok && $try === (int) $row->tries && $wait >= $least && $wait <= $least * 1.25;
}
sw_test( 'retries wait 1, 2, 4, 8, then 15 minutes, spread by up to a quarter', $ok );

// Two at once.
$new                     = $start();
$inner                   = null;
RW_Maint_Client::$before = static function ( $c ) use ( &$inner, $new ) {
	if ( 'handover' === $c && null === $inner ) {
		$inner = sw_code( RW_Site_Switch::begin( $new, 'try-2' ) );
	}
	return null;
};
$r = sw_code( RW_Site_Switch::begin( $new, 'try-1' ) );
sw_test( 'a second go while one is running does nothing', 'rw_reconnect_working' === $inner && 'done' === $r && array( 'handover', "enrol {$new}" ) === RW_Maint_Client::$calls && $finished( $new ) === $look( $new ) );

$portal = (string) file_get_contents( $root . 'reactwoo-support-portal/includes/class-rw-portal.php' ) . (string) file_get_contents( $root . 'reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php' );
sw_test( 'dormant: nothing loads or schedules it, and the hub has no such route', false === strpos( $portal, 'site-switch' ) && false === strpos( $portal, 'RW_Site_Switch' ) && false === strpos( $portal, 'site-handover' ) );

$side->query( 'DROP TABLE IF EXISTS sw_managed_sites, sw_site_replacements, sw_hub_sites, sw_hub_site_handovers' );
echo $GLOBALS['sw_fail'] ? "\n{$GLOBALS['sw_fail']} failed\n" : "\nSite switch DB tests passed\n";
exit( $GLOBALS['sw_fail'] ? 1 : 0 );
