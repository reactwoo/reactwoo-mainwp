<?php
/**
 * P2-08: reconcile the site's own profile (C1) against the hub's read model.
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-reconcile.php';
if ( ! class_exists( 'RW_Site_Profile' ) ) {
	require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-profile.php';
}

$rc_profile = array(
	'wp_version'  => '6.9',
	'php_version' => '8.2.12',
	'maintenance' => array( 'child_active' => true, 'child_version' => '6.4', 'reports_active' => true ),
);
$rc_model = static function ( array $over = array() ) {
	return array_replace_recursive(
		array(
			'schema'    => 'maint.read-model/v1',
			'freshness' => 'fresh',
			'versions'  => array( 'wordpress' => '6.9', 'php' => '8.2.20', 'child' => '6.4' ),
		),
		$over
	);
};

rw_test( 'P2-08 matching sources have no differences (PHP patch level ignored)', array() === RW_Site_Reconcile::compare( $rc_profile, $rc_model() ) );
rw_test( 'P2-08 a WordPress version difference is found', array( 'wordpress_version' ) === array_keys( RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'versions' => array( 'wordpress' => '6.8.3' ) ) ) ) ) );
rw_test( 'P2-08 a PHP minor version difference is found', array( 'php_version' ) === array_keys( RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'versions' => array( 'php' => '8.1.30' ) ) ) ) ) );
rw_test( 'P2-08 a child version difference is found', array( 'child_version' ) === array_keys( RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'versions' => array( 'child' => '6.3' ) ) ) ) ) );
rw_test( 'P2-08 versions are not compared when the hub data is stale', array() === RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'freshness' => 'stale', 'versions' => array( 'wordpress' => '5.0' ) ) ) ) );
rw_test( 'P2-08 an unknown version on either side is not a difference', array() === RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'versions' => array( 'child' => null ) ) ) ) );
rw_test( 'P2-08 an active child with no hub record is found', array( 'hub_missing' ) === array_keys( RW_Site_Reconcile::compare( $rc_profile, null ) ) );
rw_test( 'P2-08 an active child the hub has not synced is found', array( 'hub_not_syncing' ) === array_keys( RW_Site_Reconcile::compare( $rc_profile, $rc_model( array( 'freshness' => 'unknown' ) ) ) ) );
$rc_off = $rc_profile;
$rc_off['maintenance']['child_active'] = false;
rw_test( 'P2-08 a hub record for a site whose child is inactive is found', array( 'child_inactive' ) === array_keys( RW_Site_Reconcile::compare( $rc_off, $rc_model() ) ) );
rw_test( 'P2-08 no child and no hub record is not a difference', array() === RW_Site_Reconcile::compare( $rc_off, null ) );

// Two sightings before it counts; audit on confirm and on clear.
$rc_sites_saved = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 701, 'user_id' => 51, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
update_option( RW_Site_Profile::option( 701 ), array( 'profile' => $rc_profile, 'fetched_at' => 1000 ), false );
delete_option( RW_Site_Reconcile::option( 701 ) );
RW_Audit::$events = array();
$rc_bad = $rc_model( array( 'versions' => array( 'wordpress' => '6.8.3' ) ) );
$rc_1 = RW_Site_Reconcile::run( 701, $rc_bad, 1000 );
rw_test( 'P2-08 a first sighting is only pending, with no audit', array() === $rc_1['confirmed'] && array( 'wordpress_version' ) === $rc_1['pending'] && array() === RW_Audit::$events );
$rc_2 = RW_Site_Reconcile::run( 701, $rc_bad, 44200 );
$rc_ev = isset( RW_Audit::$events[0] ) ? RW_Audit::$events[0] : array();
rw_test( 'P2-08 a second sighting is confirmed and audited with both values', array( 'wordpress_version' ) === $rc_2['confirmed'] && isset( $rc_ev['event'] ) && 'reconcile_mismatch' === $rc_ev['event'] && 701 === $rc_ev['context']['managed_site_id'] && '6.9' === $rc_ev['context']['profile'] && '6.8.3' === $rc_ev['context']['hub'] );
RW_Site_Reconcile::run( 701, $rc_bad, 87400 );
rw_test( 'P2-08 a confirmed difference is audited once, not on every check', 1 === count( RW_Audit::$events ) );
RW_Site_Reconcile::run( 701, $rc_model(), 130600 );
rw_test( 'P2-08 a cleared difference is audited', 2 === count( RW_Audit::$events ) && 'reconcile_cleared' === RW_Audit::$events[1]['event'] && 'wordpress_version' === RW_Audit::$events[1]['context']['check'] );
RW_Audit::$events = array();
RW_Site_Reconcile::run( 701, $rc_bad, 200000 );
RW_Site_Reconcile::run( 701, $rc_model(), 240000 );
rw_test( 'P2-08 a difference seen once and then gone is never audited', array() === RW_Audit::$events );

RW_Sites::$sites[0]->status = 'disconnected';
rw_test( 'P2-08 disconnected sites are not reconciled', null === RW_Site_Reconcile::run( 701, $rc_bad, 300000 ) );
RW_Sites::$sites[0]->status = 'connected';
delete_option( RW_Site_Profile::option( 701 ) );
rw_test( 'P2-08 a site with no profile is not reconciled', null === RW_Site_Reconcile::run( 701, $rc_bad, 300000 ) );

$rc_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-profile.php' );
rw_test( 'P2-08 reconciliation runs after each fresh profile', false !== strpos( $rc_src, "do_action( 'rw_site_profile_refreshed', (int) \$site_id );" ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal.php' ), 'RW_Site_Reconcile::register();' ) );
$rc_code = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-reconcile.php' );
rw_test( 'P2-08 an unreachable hub concludes nothing', false !== strpos( $rc_code, "if ( array() === \$status ) {\n\t\t\t\treturn null;" ) );

RW_Sites::$sites = $rc_sites_saved;
delete_option( RW_Site_Reconcile::option( 701 ) );
RW_Audit::$events = array();
