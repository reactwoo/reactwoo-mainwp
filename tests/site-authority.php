<?php
/**
 * RW_Site_Authority: per-site authority epoch for the Flow fence (dormant).
 * Uses the entitlement fixtures from tests/entitlement.php.
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-authority.php';

$sa2_file        = sys_get_temp_dir() . '/rw-authority-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$sa2_saved       = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_SQLite_Wpdb( $sa2_file );
$sa2_t           = RW_DB::table( 'site_authority' );
$GLOBALS['wpdb']->pdo->exec( "CREATE TABLE {$sa2_t} (site_id INTEGER PRIMARY KEY, epoch INTEGER NOT NULL DEFAULT 1, fingerprint CHAR(64) NOT NULL, updated_at DATETIME NOT NULL)" );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 0;

// A site profile, as the entitlement fixtures set one (writes need capabilities).
foreach ( array( 81, 82 ) as $sa2_id ) {
	update_option( RW_Site_Profile::option( $sa2_id ), array( 'profile' => array( 'capabilities' => array( array( 'id' => 'snapshot.create', 'version' => 1, 'state' => 'enabled' ) ) ) ) );
}
$sa2_site   = (object) array( 'id' => 81, 'user_id' => 12, 'subscription_id' => 900, 'status' => 'connected', 'site_url' => 'https://shop.example.com' );
$sa2_active = new RW_Test_Entitlement_Subscription( 'active', 'standard' );
$sa2_now    = 1800000000;
$sa2_cur    = static function ( $site = null, $sub = null ) use ( &$sa2_site, &$sa2_active, $sa2_now ) {
	return RW_Site_Authority::current( null === $site ? $sa2_site : $site, null === $sub ? $sa2_active : $sub, $sa2_now );
};

$sa2_a = $sa2_cur();
rw_test( 'AUTH the first read gives epoch 1 with the entitlement decision', is_array( $sa2_a ) && 1 === $sa2_a['authority_epoch'] && 81 === $sa2_a['site_id'] && 12 === $sa2_a['tenant_id'] && true === $sa2_a['writes_allowed'] && array() === $sa2_a['reasons'] );
rw_test( 'AUTH unchanged authority keeps the epoch (reads are stable)', 1 === $sa2_cur()['authority_epoch'] && 1 === $sa2_cur()['authority_epoch'] );
rw_test( 'AUTH the fence passes for the current epoch', true === RW_Site_Authority::is_current( $sa2_site, $sa2_active, 1, $sa2_now ) );

$sa2_changes = array(
	'site suspended'          => array( (object) array_merge( (array) $sa2_site, array( 'status' => 'suspended' ) ), null ),
	'subscription cancelled'  => array( null, new RW_Test_Entitlement_Subscription( 'cancelled', 'standard' ) ),
	'plan changed'            => array( null, new RW_Test_Entitlement_Subscription( 'active', 'premium' ) ),
	'site moved'              => array( (object) array_merge( (array) $sa2_site, array( 'site_url' => 'https://new.example.com' ) ), null ),
	'tenant changed'          => array( (object) array_merge( (array) $sa2_site, array( 'user_id' => 13 ) ), null ),
);
$sa2_epoch = 1;
foreach ( $sa2_changes as $sa2_what => $sa2_args ) {
	$sa2_c = $sa2_cur( $sa2_args[0], $sa2_args[1] );
	rw_test( "AUTH {$sa2_what} raises the epoch once", $sa2_epoch + 1 === $sa2_c['authority_epoch'] && $sa2_epoch + 1 === $sa2_cur( $sa2_args[0], $sa2_args[1] )['authority_epoch'] );
	$sa2_epoch = $sa2_c['authority_epoch'];
}
$sa2_back = $sa2_cur();
rw_test( 'AUTH changing back is still a new epoch (monotonic, never reused)', $sa2_epoch + 1 === $sa2_back['authority_epoch'] && true === $sa2_back['writes_allowed'] );
rw_test( 'AUTH work authorised under an old epoch is fenced out', false === RW_Site_Authority::is_current( $sa2_site, $sa2_active, 1, $sa2_now ) && true === RW_Site_Authority::is_current( $sa2_site, $sa2_active, $sa2_back['authority_epoch'], $sa2_now ) );

$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
$sa2_p = $sa2_cur();
rw_test( 'AUTH the global remote-actions pause raises the epoch and refuses writes', $sa2_back['authority_epoch'] + 1 === $sa2_p['authority_epoch'] && false === $sa2_p['writes_allowed'] && in_array( 'remote_actions_paused', $sa2_p['reasons'], true ) );
rw_test( 'AUTH the fence refuses while writes are not allowed, even for the current epoch', false === RW_Site_Authority::is_current( $sa2_site, $sa2_active, $sa2_p['authority_epoch'], $sa2_now ) );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 0;

rw_test( 'AUTH invalid epochs are refused', false === RW_Site_Authority::is_current( $sa2_site, $sa2_active, '7', $sa2_now ) && false === RW_Site_Authority::is_current( $sa2_site, $sa2_active, 0, $sa2_now ) && false === RW_Site_Authority::is_current( $sa2_site, $sa2_active, null, $sa2_now ) );
rw_test( 'AUTH sites have separate epochs', 1 === $sa2_cur( (object) array_merge( (array) $sa2_site, array( 'id' => 82 ) ), null )['authority_epoch'] );

// A concurrent reader already raised the epoch: the compare-and-swap loser re-reads instead of raising twice.
$sa2_before = (int) $GLOBALS['wpdb']->get_var( "SELECT epoch FROM {$sa2_t} WHERE site_id = 81" );
$GLOBALS['wpdb']->pdo->exec( "UPDATE {$sa2_t} SET fingerprint = 'stale' WHERE site_id = 81" );
$sa2_x = $sa2_cur();
rw_test( 'AUTH a changed fingerprint is raised exactly once', $sa2_before + 1 === $sa2_x['authority_epoch'] && $sa2_before + 1 === $sa2_cur()['authority_epoch'] );

// Race: another request raised the epoch between this request's read and its update.
// This request saw the old row; its compare-and-swap must lose and re-read, not raise again.
$sa2_real  = $GLOBALS['wpdb'];
$sa2_epoch = (int) $sa2_real->get_var( "SELECT epoch FROM {$sa2_t} WHERE site_id = 81" );
$sa2_fp    = (string) $sa2_real->get_var( "SELECT fingerprint FROM {$sa2_t} WHERE site_id = 81" );
$sa2_real->pdo->exec( "UPDATE {$sa2_t} SET fingerprint = 'older' WHERE site_id = 81" );
$sa2_real->pdo->exec( "UPDATE {$sa2_t} SET epoch = epoch + 1, fingerprint = '{$sa2_fp}' WHERE site_id = 81" ); // The winner, already stored.
$GLOBALS['wpdb'] = new class( $sa2_real, $sa2_epoch ) {
	public $prefix;
	private $real;
	private $stale;
	public function __construct( $real, $epoch ) {
		$this->real   = $real;
		$this->prefix = $real->prefix;
		$this->stale  = array( 'epoch' => (string) $epoch, 'fingerprint' => 'older' );
	}
	public function get_row( $sql, $output = 'OBJECT' ) {
		if ( null !== $this->stale ) {
			$row         = $this->stale; // What this request read before the winner wrote.
			$this->stale = null;
			return $row;
		}
		return $this->real->get_row( $sql, $output );
	}
	public function __call( $m, $a ) {
		return $this->real->$m( ...$a );
	}
};
$sa2_r = $sa2_cur();
$GLOBALS['wpdb'] = $sa2_real;
rw_test( 'AUTH a request that lost the race re-reads the winner\'s epoch instead of raising it again', $sa2_epoch + 1 === $sa2_r['authority_epoch'] && $sa2_epoch + 1 === (int) $sa2_real->get_var( "SELECT epoch FROM {$sa2_t} WHERE site_id = 81" ) );

// Storage failure: callers fail closed.
$GLOBALS['wpdb']->pdo->exec( "DROP TABLE {$sa2_t}" );
rw_test( 'AUTH without the table there is no authority and the fence holds', null === ( function () use ( $sa2_cur ) {
	try {
		return $sa2_cur();
	} catch ( Throwable $e ) {
		return null;
	}
} )() );

$GLOBALS['wpdb'] = $sa2_saved;
@unlink( $sa2_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
