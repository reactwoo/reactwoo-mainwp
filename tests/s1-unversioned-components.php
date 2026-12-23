<?php
/**
 * S1/S1b (staging and production investigation of #76–#82): MainWP Child
 * lists must-use plugins in the plugin list, marked "mu". One with no
 * version (S1), or with a filename that is not a plugin slug (S1b, e.g.
 * SecuPress "(secupress_cookiehash_...).php"), cannot be matched. It is
 * counted as not assessed, holds only its own findings, and makes neither
 * the site incomplete nor the whole plugin list unreadable. Ordinary
 * plugins and themes without a version still make the site incomplete.
 */

$s1_src = static function ( array $plugins ) {
	return array(
		'website' => array( 'plugins' => json_encode( $plugins ), 'themes' => serialize( array( 'astra' => array( 'Version' => '4.1' ) ) ) ),
		'sync'    => array( 'wpversion' => '6.7.1', 'dtsSync' => time() - 600 ),
		'options' => array(),
	);
};
$s1_child   = array( 'slug' => 'mainwp-child/mainwp-child.php', 'version' => '5.4' );
$s1_cf7     = array( 'slug' => 'contact-form-7/wp-contact-form-7.php', 'version' => '5.3.1' );
$s1_mu      = array( 'slug' => 'rw-e2e-no-mail.php', 'version' => '', 'mu' => 1 );
$s1_mu2     = array( 'slug' => 'rw-staging-connect-child-allowance.php', 'mu' => 1 );
$s1_mu_odd  = array( 'slug' => '(secupress_cookiehash_0123abcd).php', 'version' => '2.2.5', 'mu' => 1 );
$s1_mu_ver  = array( 'slug' => 'wpe-cache.php', 'version' => '1.2', 'mu' => 1 );

$s1_r = RW_Maint_Vulnerabilities::site_report( 4, $s1_src( array( $s1_cf7, $s1_child, $s1_mu, $s1_mu2, $s1_mu_odd, $s1_mu_ver ) ) );
rw_test( 'S1 version-less and oddly named must-use plugins leave a fresh, fully read site complete', 'complete' === $s1_r['state'] && true === $s1_r['collected']['plugin'] && 3 === $s1_r['unassessed'] && array() === $s1_r['unknown']['plugin'] && isset( $s1_r['installs']['plugin:contact-form-7'] ) );
rw_test( 'S1 a versioned must-use plugin with a normal filename is still assessed', isset( $s1_r['installs']['plugin:wpe-cache'] ) && '1.2' === $s1_r['installs']['plugin:wpe-cache'][0]['version'] );
rw_test( 'S1b a must-use filename that is not a slug no longer makes the plugin list unreadable', 0 === RW_Maint_Vulnerabilities::components_report( json_encode( array( $s1_cf7, $s1_mu_odd ) ), 'plugin' )['opaque'] );
rw_test( 'S1 a finding on an unassessed must-use plugin is held; other findings still resolve', 'version_unknown' === RW_Maint_Vulnerabilities::keep_reason( array( 'site' => 4, 'type' => 'plugin', 'slug' => 'rw-e2e-no-mail' ), array( 4 => $s1_r ), true ) && '' === RW_Maint_Vulnerabilities::keep_reason( array( 'site' => 4, 'type' => 'plugin', 'slug' => 'akismet' ), array( 4 => $s1_r ), true ) );
$s1_plain = RW_Maint_Vulnerabilities::site_report( 4, $s1_src( array( $s1_cf7, $s1_child, array( 'slug' => 'odd-plugin/odd.php' ) ) ) );
rw_test( 'S1 an ordinary plugin without a version still makes the site incomplete', 'incomplete' === $s1_plain['state'] && array( 'odd-plugin' ) === $s1_plain['unknown']['plugin'] && 0 === $s1_plain['unassessed'] );
$s1_bad = RW_Maint_Vulnerabilities::site_report( 4, $s1_src( array( $s1_cf7, $s1_child, array( 'slug' => '(not-mu).php', 'version' => '1.0' ) ) ) );
rw_test( 'S1b an ordinary row with an unreadable slug still makes the plugin list incomplete', 'incomplete' === $s1_bad['state'] && false === $s1_bad['collected']['plugin'] );

// Health and the customer view.
$s1_check = array( 'checked_at' => time(), 'current' => true );
$s1_clear = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $s1_check, 'vuln_inventory' => 'complete', 'vuln_unassessed' => 3 ), time() );
$s1_none  = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $s1_check, 'vuln_inventory' => 'complete', 'vuln_unassessed' => 0 ), time() );
$s1_old   = RW_Maint_Health::build( array( 'vuln_findings' => array(), 'vuln_check' => $s1_check, 'vuln_inventory' => 'complete' ), time() );
rw_contract_sample( 'health.v1', 's1-unassessed', $s1_clear );
rw_test( 'S1 health is clear and says how many must-use plugins were not checked', 'clear' === $s1_clear['vulnerabilities']['state'] && false === $s1_clear['vulnerabilities']['stale'] && 3 === $s1_clear['vulnerabilities']['unassessed'] && 0 === $s1_none['vulnerabilities']['unassessed'] && ! array_key_exists( 'unassessed', $s1_old['vulnerabilities'] ) );

$s1_saved = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
update_option( RW_Maint_Vulnerabilities::UNASSESSED, array( 4 => 3, 7 => 0 ) );
rw_test( 'S1 the hub stores each site\'s count', 3 === RW_Maint_Vulnerabilities::site_unassessed( 4 ) && 0 === RW_Maint_Vulnerabilities::site_unassessed( 7 ) && null === RW_Maint_Vulnerabilities::site_unassessed( 99 ) );
$GLOBALS['rw_options'] = $s1_saved;

$s1_portal = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-maintenance-status.php' );
rw_test( 'S1 the customer view says unassessed must-use plugins were not checked', false !== strpos( $s1_portal, "' must-use ' . ( 1 === \$skipped ? 'plugin does' : 'plugins do' ) . ' not report a version, so '" ) && false !== strpos( $s1_portal, "at the last check, ' . \$checked . '.' . \$skip;" ) );
