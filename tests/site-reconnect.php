<?php
/**
 * Dormant customer reconnection: what each state shows and allows. Runs in
 * its own process, because run.php tests the portal without these classes.
 * Set RW_RECONNECT_PREVIEW=FILE to also write the screens as one HTML page.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {
	private $code;
	private $message;
	public function __construct( $code, $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
function esc_html( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function esc_attr( $s ) {
	return esc_html( $s );
}
function esc_url( $s ) {
	return esc_html( $s );
}
function wp_unslash( $s ) {
	return $s;
}
function absint( $s ) {
	return abs( (int) $s );
}
function wp_parse_url( $u, $c ) {
	return parse_url( $u, $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- test stub.
}
function add_query_arg( $k, $v, $u ) {
	return $u . '?' . $k . '=' . $v;
}
function apply_filters( $hook, $value ) {
	return isset( $GLOBALS['rc_active'] ) && 'rw_portal_security_monitoring_active' === $hook ? $GLOBALS['rc_active'] : $value;
}
class RW_Portal_Account {
	public static function maintenance_url( $sub ) {
		return 'https://reactwoo.example/my-account/maintenance/' . $sub . '/';
	}
	public static function action_fields() {
		echo '<input type="hidden" name="rw_portal_nonce" value="n" />';
	}
}
class RW_Site_Replacement {
	public static $pair    = null;
	public static $prepare = 90;
	public static $asked   = array();
	public static function find( $id ) {
		unset( $id );
		return self::$pair;
	}
	public static function prepare( $user, $old ) {
		self::$asked[] = array( $user, $old );
		return self::$prepare;
	}
}
class RW_Authority_Publisher {
	public static $retired = true;
	public static function site_retired( $id ) {
		unset( $id );
		return self::$retired;
	}
}
class RW_Site_Switch {
	public static $calls = array();
	public static function begin( $new, $attempt ) {
		unset( $attempt );
		self::$calls[] = $new;
		return new WP_Error( 'rw_reconnect_working', 'Still working.' );
	}
}
class RW_Connection_Orchestrator {
	public static $calls = array();
	public static function start( $user, $sub, $url, $site ) {
		self::$calls[] = array( $user, $sub, $url, $site );
		return new WP_Error( 'x', 'Could not reach WordPress.' );
	}
}
require __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-reconnect.php';

$GLOBALS['rc_fail'] = 0;
function rc_test( $name, $ok ) {
	echo ( $ok ? 'ok  ' : 'FAIL ' ) . 'RECONNECT ' . $name . "\n";
	$GLOBALS['rc_fail'] += $ok ? 0 : 1;
}
$user = (object) array( 'user_email' => 'new.owner@example.com' );
// The record still holds what the earlier customer left on it.
$site = (object) array( 'id' => 81, 'user_id' => 41, 'subscription_id' => 900, 'site_url' => 'https://shop.example.com', 'status' => 'connected', 'client_name' => 'First Customer', 'client_email' => 'first@old.example', 'report_email' => 'reports@old.example', 'connection_error_message' => 'Secret old problem' );
$new  = (object) array_merge( (array) $site, array( 'id' => 90, 'status' => 'pending', 'client_name' => 'New Owner', 'client_email' => 'new.owner@example.com', 'report_email' => '', 'connection_error_message' => 'We could not install the maintenance components on your website. Try Connect WordPress again.' ) );
$pair = static function ( $state ) {
	return array( 'old' => 81, 'new' => 90, 'state' => $state );
};
$show = static function ( $pair, $retired, $sites, $can = true, $confirm = 0 ) use ( $user ) {
	RW_Site_Replacement::$pair       = $pair;
	RW_Authority_Publisher::$retired = $retired;
	unset( $_GET['rw_reconnect'] );
	if ( $confirm ) {
		$_GET['rw_reconnect'] = (string) $confirm;
	}
	$rw_reconnect = RW_Site_Reconnect::view( $sites, $user, $can, 'This plan is not active, so website connection is paused.' );
	if ( null === $rw_reconnect ) {
		return array( null, '' );
	}
	$rw_view = array( 'support_mailto' => 'mailto:help@reactwoo.example' );
	ob_start();
	include __DIR__ . '/../reactwoo-support-portal/templates/partials/reconnect-card.php';
	return array( $rw_reconnect, (string) ob_get_clean() );
};
$closed = (object) array_merge( (array) $site, array( 'status' => 'disconnected' ) );
$live   = (object) array_merge( (array) $new, array( 'status' => 'connected' ) );
$screen = array(
	'needed'    => $show( null, true, array( $site ) ),
	'confirm'   => $show( null, true, array( $site ), true, 81 ),
	'pending'   => $show( $pair( 'pending' ), true, array( $new, $site ) ),
	'switching' => $show( $pair( 'switching' ), true, array( $site, $new ) ),
	'held'      => $show( $pair( 'held' ), true, array( $site, $new ) ),
	'unknown'   => $show( false, true, array( $site ) ),
	'done'      => $show( $pair( 'complete' ), false, array( $closed, $live ) ),
	'no plan'   => $show( null, true, array( $site ), false ),
);
$all = implode( '', array_column( $screen, 1 ) );

$states = array();
foreach ( $screen as $k => $s ) {
	$states[ $k ] = $s[0]['state'];
}
rc_test( 'each situation shows its own screen', array( 'needed' => 'needed', 'confirm' => 'confirm', 'pending' => 'pending', 'switching' => 'switching', 'held' => 'held', 'unknown' => 'unknown', 'done' => 'done', 'no plan' => 'needed' ) === $states );
rc_test( 'nothing of the earlier customer appears on any screen', false === strpos( $all, 'First Customer' ) && false === strpos( $all, 'old.example' ) && false === strpos( $all, 'Secret old problem' ) );
rc_test( 'the first screen has one primary action, which changes nothing by itself', 1 === substr_count( $screen['needed'][1], 'class="rw-maint-button"' ) && false !== strpos( $screen['needed'][1], 'Security monitoring paused' ) && false !== strpos( $screen['needed'][1], '?rw_reconnect=81' ) && false === strpos( $screen['needed'][1], '<form' ) );
rc_test( 'only the confirmation posts, with the nonce and the retired site', false !== strpos( $screen['confirm'][1], 'name="rw_portal_nonce"' ) && false !== strpos( $screen['confirm'][1], 'value="start_reconnect"' ) && false !== strpos( $screen['confirm'][1], 'name="site_id" value="81"' ) && 1 === substr_count( $screen['confirm'][1], '<button' ) && false !== strpos( $screen['confirm'][1], 'Not now' ) );
rc_test( 'another site in the address does not open the confirmation', 'needed' === $show( null, true, array( $site ), true, 82 )[0]['state'] );
rc_test( 'an unfinished connection says why and can be continued; the new record leads to the same place', false !== strpos( $screen['pending'][1], 'We could not install' ) && false !== strpos( $screen['pending'][1], 'Continue to WordPress' ) && 81 === $screen['pending'][0]['old_site_id'] );
rc_test( 'while moving over it is never called connected, and can be tried again', false === strpos( $screen['switching'][1], 'Site connected' ) && false !== strpos( $screen['switching'][1], 'Try again now' ) );
rc_test( 'when held, the only action is support', false === strpos( $screen['held'][1], '<form' ) && false !== strpos( $screen['held'][1], 'class="rw-maint-button" href="mailto:' ) );
rc_test( 'when connected, it says security monitoring is not active, above the normal dashboard', false !== strpos( $screen['done'][1], 'Security monitoring is not active yet' ) && false === $screen['done'][0]['whole_page'] && 90 === $screen['done'][0]['site_id'] );
$GLOBALS['rc_active'] = true;
rc_test( 'once monitoring is active that message goes', null === $show( $pair( 'complete' ), false, array( $closed, $live ) )[0] );
unset( $GLOBALS['rc_active'] );
rc_test( 'without an active plan there is no action, only the reason', false === strpos( $screen['no plan'][1], 'Reconnect site' ) && false !== strpos( $screen['no plan'][1], 'This plan is not active' ) );
rc_test( 'every screen has a heading it is labelled by, and announces its status', 8 === substr_count( $all, 'aria-labelledby="rw-maint-reconnect-title"' ) && 8 === substr_count( $all, 'id="rw-maint-reconnect-title"' ) && 8 === substr_count( $all, 'role="status"' ) );
rc_test( 'an ordinary site, or one already replaced, is left alone', null === $show( null, false, array( $site ) )[0] && null === $show( $pair( 'complete' ), true, array( $closed ) )[0] );

// What may be done meanwhile.
$may = array();
foreach ( array( 'needed' => null, 'pending' => 'pending', 'switching' => 'switching', 'held' => 'held', 'unknown' => false ) as $k => $p ) {
	RW_Site_Replacement::$pair       = is_string( $p ) ? $pair( $p ) : $p;
	RW_Authority_Publisher::$retired = true;
	foreach ( array( 'request_backup', 'run_updates', 'disconnect_site', 'connect_existing', 'update_reporting', 'download_report' ) as $a ) {
		$may[] = RW_Site_Reconnect::blocks( $site, $a );
	}
	$may[] = ! RW_Site_Reconnect::blocks( $site, 'request_support' ) && ! RW_Site_Reconnect::blocks( $site, 'start_reconnect' );
}
rc_test( 'until it is finished, every other action on the site waits; support does not', array( true ) === array_unique( $may ) );
RW_Site_Replacement::$pair       = null;
RW_Authority_Publisher::$retired = false;
rc_test( 'an ordinary site keeps all its actions', ! RW_Site_Reconnect::blocks( $site, 'request_backup' ) && ! RW_Site_Reconnect::blocks( null, 'create_site' ) );

// Pressing the button.
$press = static function ( $p, $s, $retired = true ) {
	RW_Site_Replacement::$pair         = $p;
	RW_Authority_Publisher::$retired   = $retired;
	RW_Site_Replacement::$asked        = array();
	RW_Connection_Orchestrator::$calls = array();
	RW_Site_Switch::$calls             = array();
	return array( RW_Site_Reconnect::handle( 41, $s ), RW_Site_Replacement::$asked, RW_Connection_Orchestrator::$calls, RW_Site_Switch::$calls );
};
$go = array( array( array( 41, 81 ) ), array( array( 41, 900, 'https://shop.example.com', 90 ) ), array() );
rc_test( 'it prepares the new record and connects that one, not the retired one', $go === array_slice( $press( null, $site ), 1 ) && $go === array_slice( $press( $pair( 'pending' ), $site ), 1 ) && $go === array_slice( $press( $pair( 'pending' ), $new ), 1 ) );
rc_test( 'while moving over it only tries the move again', array( array(), array(), array( 90 ) ) === array_slice( $press( $pair( 'switching' ), $site ), 1 ) );
$none = array( array(), array(), array() );
rc_test( 'held, unreadable, finished or never needed: nothing is started', $none === array_slice( $press( $pair( 'held' ), $site ), 1 ) && $none === array_slice( $press( false, $site ), 1 ) && $none === array_slice( $press( null, $site, null ), 1 ) && $none === array_slice( $press( $pair( 'complete' ), $live, false ), 1 ) && $none === array_slice( $press( null, $site, false ), 1 ) && $none === array_slice( $press( null, null ), 1 ) );
RW_Site_Replacement::$prepare = new WP_Error( 'rw_subscription_inactive', 'Subscription is not active.' );
rc_test( 'if it cannot be prepared the reason is shown and nothing is connected', array( 'Subscription is not active.', array() ) === array( $press( null, $site )[0], RW_Connection_Orchestrator::$calls ) );

$portal = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal.php' );
rc_test( 'dormant: the plugin does not load it', false === strpos( $portal, 'site-reconnect' ) );

$file = (string) getenv( 'RW_RECONNECT_PREVIEW' );
if ( '' !== $file ) {
	file_put_contents( $file, implode( "\n", array_map( static function ( $s ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI only.
		return '<article class="rw-maint-plan-block">' . $s . '</article>';
	}, array_column( $screen, 1 ) ) ) );
}
echo $GLOBALS['rc_fail'] ? "\n{$GLOBALS['rc_fail']} failed\n" : "\nReconnect screen tests passed\n";
exit( $GLOBALS['rc_fail'] ? 1 : 0 );
