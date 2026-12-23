<?php
/**
 * H1 (security review P0): inventory completeness. A finding is resolved only
 * on fresh, complete and authoritative evidence. Failed collection, a missing
 * component, a stale sync or a stale feed keep the finding as it was.
 *
 * Uses the fixtures from tests/vulnerabilities.php ($vu_cf7_scan, $vu_prod).
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-health.php';

$h1_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$h1_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$h1_dir           = sys_get_temp_dir() . '/rw-h1-' . bin2hex( random_bytes( 4 ) );
mkdir( $h1_dir, 0700, true );
$h1_posted = array();
$GLOBALS['rw_filters']['rw_maint_vuln_dir']    = static function () use ( $h1_dir ) {
	return $h1_dir;
};
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$h1_posted ) {
	return static function ( $route, $body ) use ( &$h1_posted ) {
		unset( $route );
		$h1_posted[] = $body;
		return array( 'received' => true );
	};
};
unset( $GLOBALS['rw_filters']['rw_maint_vuln_inventory'] );
file_put_contents( $h1_dir . '/wfi-scanner-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_cf7_scan ) ) );
file_put_contents( $h1_dir . '/wfi-production-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_prod ) ) );
$h1_fresh_feed = static function () {
	$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 60, 'production_fetched' => time() - 60 );
};

// A MainWP collect() result for one site.
$h1_src = static function ( array $plugins, array $themes = array( 'astra' => array( 'Version' => '4.1' ) ), $wp = '6.7.1', $synced = null ) {
	return array(
		'website' => array( 'plugins' => json_encode( $plugins ), 'themes' => serialize( $themes ) ),
		'sync'    => array( 'wpversion' => $wp, 'dtsSync' => null === $synced ? time() - 600 : $synced ),
		'options' => array(),
	);
};
$h1_cf7     = array( 'slug' => 'contact-form-7/wp-contact-form-7.php', 'version' => '5.3.1' );
$h1_child   = array( 'slug' => 'mainwp-child/mainwp-child.php', 'version' => '5.4' );
$h1_akismet = array( 'slug' => 'akismet/akismet.php', 'version' => '5.3' );

// Site reports.
$h1_ok = RW_Maint_Vulnerabilities::site_report( 4, $h1_src( array( $h1_cf7, $h1_child ) ) );
rw_test( 'H1 a fresh sync with plugins, themes and WordPress is complete', 'complete' === $h1_ok['state'] && $h1_ok['collected'] === array( 'plugin' => true, 'theme' => true, 'core' => true ) && isset( $h1_ok['installs']['plugin:contact-form-7'], $h1_ok['installs']['core:wordpress'] ) );
$h1_missing = RW_Maint_Vulnerabilities::site_report( 4, array( 'website' => array(), 'sync' => array(), 'options' => array() ) );
rw_test( 'H1 a site MainWP returned nothing for is missing', 'missing' === $h1_missing['state'] && array() === $h1_missing['installs'] );
$h1_stale = RW_Maint_Vulnerabilities::site_report( 4, $h1_src( array( $h1_cf7, $h1_child ), array( 'astra' => array( 'Version' => '4.1' ) ), '6.7.1', time() - 3 * 86400 ) );
rw_test( 'H1 a sync older than 48 hours is stale', 'stale' === $h1_stale['state'] );
$h1_nosync = $h1_src( array( $h1_cf7, $h1_child ) );
unset( $h1_nosync['sync']['dtsSync'] );
rw_test( 'H1 a sync with no time is stale, not complete', 'stale' === RW_Maint_Vulnerabilities::site_report( 4, $h1_nosync )['state'] );
$h1_nothemes = RW_Maint_Vulnerabilities::site_report( 4, $h1_src( array( $h1_cf7, $h1_child ), array() ) );
rw_test( 'H1 an empty theme list is incomplete, and plugins can still be read', 'incomplete' === $h1_nothemes['state'] && false === $h1_nothemes['collected']['theme'] && true === $h1_nothemes['collected']['plugin'] );
$h1_noplug = RW_Maint_Vulnerabilities::site_report( 4, array( 'website' => array( 'plugins' => '[]', 'themes' => serialize( array( 'astra' => array( 'Version' => '4.1' ) ) ) ), 'sync' => array( 'wpversion' => '6.7.1', 'dtsSync' => time() ) ) );
rw_test( 'H1 an empty plugin list is not read as "no plugins"', 'incomplete' === $h1_noplug['state'] && false === $h1_noplug['collected']['plugin'] );
$h1_badjson = RW_Maint_Vulnerabilities::site_report( 4, array( 'website' => array( 'plugins' => '[{"slug":"contact-form-7/x.php"', 'themes' => serialize( array( 'astra' => array( 'Version' => '4.1' ) ) ) ), 'sync' => array( 'wpversion' => '6.7.1', 'dtsSync' => time() ) ) );
rw_test( 'H1 a plugin list that does not decode is not collected', 'incomplete' === $h1_badjson['state'] && false === $h1_badjson['collected']['plugin'] );
$h1_nover = RW_Maint_Vulnerabilities::site_report( 4, $h1_src( array( array( 'slug' => 'contact-form-7/x.php' ), $h1_child ) ) );
rw_test( 'H1 a plugin listed without a version is unknown, not absent', 'incomplete' === $h1_nover['state'] && array( 'contact-form-7' ) === $h1_nover['unknown']['plugin'] && true === $h1_nover['collected']['plugin'] );
$h1_opaque = RW_Maint_Vulnerabilities::components_report( '[{"version":"1.0"},{"slug":"akismet/akismet.php","version":"5.3"}]', 'plugin' );
rw_test( 'H1 a row with no slug makes the whole list unreliable', 1 === $h1_opaque['opaque'] && 1 === count( $h1_opaque['items'] ) );
$h1_nocore = RW_Maint_Vulnerabilities::site_report( 4, $h1_src( array( $h1_cf7, $h1_child ), array( 'astra' => array( 'Version' => '4.1' ) ), '' ) );
rw_test( 'H1 no WordPress version means core is not collected', 'incomplete' === $h1_nocore['state'] && false === $h1_nocore['collected']['core'] );
rw_test( 'H1 components() and site_installs() keep their old results', array( array( 'slug' => 'contact-form-7', 'version' => '5.3.1' ) ) === RW_Maint_Vulnerabilities::components( json_encode( array( $h1_cf7 ) ), 'plugin' ) && $h1_ok['installs'] === RW_Maint_Vulnerabilities::site_installs( 4, $h1_src( array( $h1_cf7, $h1_child ) ) ) );

// Whole runs. $h1_sites holds each site's collect() result, or null when the
// site is not in the active list.
$h1_sites = array();
$GLOBALS['rw_filters']['rw_maint_vuln_inventory_report'] = static function () use ( &$h1_sites ) {
	$out = array( 'installs' => array(), 'sites' => array() );
	foreach ( $h1_sites as $id => $src ) {
		$r = RW_Maint_Vulnerabilities::site_report( $id, $src );
		foreach ( $r['installs'] as $k => $rows ) {
			foreach ( $rows as $row ) {
				$out['installs'][ $k ][] = $row;
			}
		}
		unset( $r['installs'] );
		$out['sites'][ $id ] = $r;
	}
	return $out;
};
// Resolved findings are counted from each run's status (the observations
// table is not available in this harness).
$h1_res_total = 0;
$h1_run       = static function ( $fresh = true ) use ( $h1_fresh_feed, &$h1_res_total ) {
	if ( $fresh ) {
		$h1_fresh_feed();
	}
	$r             = RW_Maint_Vulnerabilities::run();
	$h1_res_total += (int) $r['resolved'];
	return $r;
};
$h1_key      = '4|cf7-2020-35489|plugin:contact-form-7';
$h1_resolved = static function () use ( &$h1_res_total ) {
	return $h1_res_total;
};
$h1_reset = static function () use ( &$h1_posted, &$h1_res_total ) {
	unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::INVENTORY_STATE ], $GLOBALS['rw_options'][ RW_Maint_Events::OUTBOX ] );
	$h1_posted    = array();
	$h1_res_total = 0;
};
$h1_findings = static function () {
	$all = get_option( RW_Maint_Vulnerabilities::FINDINGS, array() );
	return is_array( $all ) ? $all : array();
};

// Baseline: two complete sites, CF7 5.3.1 vulnerable on site 4.
$h1_reset();
$h1_sites = array( 4 => $h1_src( array( $h1_cf7, $h1_child ) ), 7 => $h1_src( array( $h1_akismet, $h1_child ) ) );
$h1_base  = $h1_run();
$h1_f     = $h1_findings();
rw_test( 'H1 baseline: the finding is found and alerted once', isset( $h1_f[ $h1_key ] ) && ! empty( $h1_f[ $h1_key ]['alerted'] ) && 1 === count( $h1_posted ) && array( 'complete' => 2, 'incomplete' => 0, 'stale' => 0, 'missing' => 0 ) === $h1_base['inventory'] && 0 === $h1_base['preserved'] );

// Failed collection: MainWP returns nothing for site 4.
$h1_sites[4] = array( 'website' => array(), 'sync' => array(), 'options' => array() );
$h1_r        = $h1_run();
$h1_f        = $h1_findings();
rw_test( 'H1 failed collection keeps the finding and does not resolve it', isset( $h1_f[ $h1_key ] ) && 'inventory_missing' === $h1_f[ $h1_key ]['preserve_reason'] && 0 === $h1_resolved() && 0 === (int) $h1_r['resolved'] && 1 === (int) $h1_r['preserved'] && 1 === (int) $h1_r['inventory']['missing'] );
rw_test( 'H1 a kept finding keeps its score and alerted flag, and alerts nobody again', ! empty( $h1_f[ $h1_key ]['alerted'] ) && 8.1 === $h1_f[ $h1_key ]['score'] && 1 === count( $h1_posted ) && 'missing' === RW_Maint_Vulnerabilities::site_inventory( 4 ) );
$h1_since = (int) $h1_f[ $h1_key ]['preserved_since'];

// Site dropped out of the active list entirely.
unset( $h1_sites[4] );
$h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 a site absent from the inventory keeps its findings', isset( $h1_f[ $h1_key ] ) && 0 === $h1_resolved() && $h1_since === (int) $h1_f[ $h1_key ]['preserved_since'] );

// Incomplete: the plugin list is empty.
$h1_sites[4] = array( 'website' => array( 'plugins' => '[]', 'themes' => serialize( array( 'astra' => array( 'Version' => '4.1' ) ) ) ), 'sync' => array( 'wpversion' => '6.7.1', 'dtsSync' => time() ) );
$h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 an incomplete plugin list keeps plugin findings', isset( $h1_f[ $h1_key ] ) && 'inventory_incomplete' === $h1_f[ $h1_key ]['preserve_reason'] && 0 === $h1_resolved() );

// Missing component: CF7 listed without a version.
$h1_sites[4] = $h1_src( array( array( 'slug' => 'contact-form-7/x.php' ), $h1_child ) );
$h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 a component listed without a version keeps its finding', isset( $h1_f[ $h1_key ] ) && 'version_unknown' === $h1_f[ $h1_key ]['preserve_reason'] && 0 === $h1_resolved() );

// Stale sync: CF7 is gone, but the sync is three days old.
$h1_sites[4] = $h1_src( array( $h1_child ), array( 'astra' => array( 'Version' => '4.1' ) ), '6.7.1', time() - 3 * 86400 );
$h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 a stale sync cannot resolve a finding', isset( $h1_f[ $h1_key ] ) && 'inventory_stale' === $h1_f[ $h1_key ]['preserve_reason'] && 0 === $h1_resolved() );

// Stale feed: complete inventory without CF7, but the scanner copy is 2 days old.
$h1_sites[4] = $h1_src( array( $h1_child ) );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 2 * 86400, 'production_fetched' => time() - 2 * 86400 );
$h1_run( false );
$h1_f = $h1_findings();
rw_test( 'H1 a feed that is not current cannot resolve a finding', isset( $h1_f[ $h1_key ] ) && 'feed_not_current' === $h1_f[ $h1_key ]['preserve_reason'] && 0 === $h1_resolved() );

// Site isolation: site 7 incomplete must not hold back site 4.
$h1_sites[7] = array( 'website' => array(), 'sync' => array(), 'options' => array() );

// Legitimate removal: fresh, complete inventory without CF7.
$h1_r = $h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 legitimate removal on fresh, complete evidence resolves the finding', ! isset( $h1_f[ $h1_key ] ) && 1 === $h1_resolved() && 1 === (int) $h1_r['resolved'] && 'complete' === RW_Maint_Vulnerabilities::site_inventory( 4 ) && 'missing' === RW_Maint_Vulnerabilities::site_inventory( 7 ) );

// Legitimate update: CF7 updated to the fixed version.
$h1_reset();
$h1_sites = array( 4 => $h1_src( array( $h1_cf7, $h1_child ) ) );
$h1_run();
$h1_sites[4] = $h1_src( array( array( 'slug' => 'contact-form-7/wp-contact-form-7.php', 'version' => '5.3.2' ), $h1_child ) );
$h1_r = $h1_run();
rw_test( 'H1 an update to the fixed version resolves the finding', array() === $h1_findings() && 1 === $h1_resolved() && 1 === (int) $h1_r['resolved'] );

// A kept finding that is seen again is no longer marked as kept.
$h1_reset();
$h1_sites = array( 4 => $h1_src( array( $h1_cf7, $h1_child ) ) );
$h1_run();
$h1_sites[4] = array( 'website' => array(), 'sync' => array(), 'options' => array() );
$h1_run();
$h1_sites[4] = $h1_src( array( $h1_cf7, $h1_child ) );
$h1_r = $h1_run();
$h1_f = $h1_findings();
rw_test( 'H1 a finding confirmed again drops its "kept" marker and is not new', isset( $h1_f[ $h1_key ] ) && ! isset( $h1_f[ $h1_key ]['preserved_since'] ) && 0 === (int) $h1_r['new'] && 1 === count( $h1_posted ) );

// Health: an incomplete inventory is never a clear bill of health.
$h1_check  = array( 'checked_at' => time(), 'current' => true );
$h1_clear  = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $h1_check, 'vuln_inventory' => 'complete' ), time() );
$h1_unsure = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $h1_check, 'vuln_inventory' => 'stale' ), time() );
$h1_legacy = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $h1_check ), time() );
rw_test( 'H1 health is "clear" only with a complete inventory', 'clear' === $h1_clear['vulnerabilities']['state'] && 'unknown' === $h1_unsure['vulnerabilities']['state'] && true === $h1_unsure['vulnerabilities']['stale'] && 'clear' === $h1_legacy['vulnerabilities']['state'] );

foreach ( glob( $h1_dir . '/*' ) ?: array() as $h1_file ) {
	unlink( $h1_file );
}
@rmdir( $h1_dir );
$GLOBALS['rw_filters'] = $h1_saved_filters;
$GLOBALS['rw_options'] = $h1_saved_options;
