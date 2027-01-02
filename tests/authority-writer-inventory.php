<?php
/**
 * Authority writer inventory (decision RW-AUTH-2026-12-31-01 D1): every
 * portal function that writes managed_sites, security_sites, the
 * remote-actions pause or a capability profile is listed and classified in
 * docs/security/AUTHORITY-WRITER-INVENTORY.md. A new writer fails this test
 * until it is classified (fenced, abortable, migration-only or denied).
 *
 * Heuristic: a function body that references an authority table/option and
 * calls a write ($wpdb insert/update/delete/replace/query, update_option,
 * add_option, delete_option, register_setting).
 */

function rw_inventory_scan( $dir ) {
	$found = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir ) ) as $f ) {
		if ( ! preg_match( '/\.php$/', (string) $f ) ) {
			continue;
		}
		$tokens        = token_get_all( (string) file_get_contents( (string) $f ) );
		$class         = '';
		$fn            = null;
		$depth         = 0;
		$fn_depth      = -1;
		$body          = '';
		$pending_class = false;
		$pending_fn    = false;
		foreach ( $tokens as $t ) {
			$text = is_array( $t ) ? $t[1] : $t;
			if ( is_array( $t ) && T_CLASS === $t[0] ) {
				$pending_class = true;
			} elseif ( is_array( $t ) && T_FUNCTION === $t[0] ) {
				$pending_fn = true;
			} elseif ( is_array( $t ) && T_STRING === $t[0] && $pending_class ) {
				$class         = $t[1];
				$pending_class = false;
			} elseif ( is_array( $t ) && T_STRING === $t[0] && $pending_fn && null === $fn ) {
				$fn         = $t[1];
				$pending_fn = false;
				$fn_depth   = $depth;
				$body       = '';
			}
			if ( '(' === $text && $pending_fn ) {
				$pending_fn = false; // A closure.
			}
			if ( '{' === $text || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			}
			if ( '}' === $text ) {
				--$depth;
				if ( null !== $fn && $depth === $fn_depth ) {
					$writes = preg_match( '/\$wpdb->(insert|update|delete|replace|query)\s*\(|\b(update_option|add_option|delete_option|register_setting)\s*\(/', $body );
					$auth   = preg_match( "/'managed_sites'|'security_sites'|OPTION_REMOTE_PAUSED|rw_portal_remote_actions_paused|rw_site_profile_/", $body ) || ( 'RW_Site_Profile' === $class && preg_match( '/self::option\(/', $body ) );
					if ( $writes && $auth ) {
						$found[] = basename( (string) $f ) . ' ' . $class . '::' . $fn;
					}
					$fn = null;
				}
			}
			if ( null !== $fn ) {
				$body .= $text;
			}
		}
	}
	sort( $found );
	return array_values( array_unique( $found ) );
}

$iv_expected = array(
	'class-rw-db.php RW_DB::backfill_connection_state',
	'class-rw-db.php RW_DB::create_tables',
	'class-rw-portal-settings.php RW_Portal_Settings::register_settings',
	'class-rw-security-assessments.php RW_Security_Assessments::write_settings',
	'class-rw-site-profile.php RW_Site_Profile::store',
	'class-rw-site-replacement.php RW_Site_Replacement::drop',
	'class-rw-site-replacement.php RW_Site_Replacement::prepare',
	'class-rw-sites.php RW_Sites::create_pending_site',
	'class-rw-sites.php RW_Sites::update_site',
	'class-rw-sites.php RW_Sites::update_status_by_subscription',
	'class-rw-sites.php RW_Sites::update_user_by_subscription',
);
$iv_found = rw_inventory_scan( __DIR__ . '/../reactwoo-support-portal' );
$iv_doc   = (string) file_get_contents( __DIR__ . '/../docs/security/AUTHORITY-WRITER-INVENTORY.md' );
rw_test( 'INV every authority writer in the portal is in the classified inventory (no new unlisted writer)', array() === array_diff( $iv_found, $iv_expected ) );
rw_test( 'INV no listed writer has disappeared without updating the inventory', array() === array_diff( $iv_expected, $iv_found ) );
$iv_missing = array();
foreach ( $iv_expected as $iv_w ) {
	if ( false === strpos( $iv_doc, '`' . explode( ' ', $iv_w )[1] . '`' ) ) {
		$iv_missing[] = $iv_w;
	}
}
rw_test( 'INV every listed writer is classified in docs/security/AUTHORITY-WRITER-INVENTORY.md', array() === $iv_missing );
