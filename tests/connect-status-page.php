<?php
/**
 * Connect status page and enrolment disclosure (P1-14, finding F6).
 */

foreach ( array( 'esc_html', 'esc_attr', 'esc_html__', 'esc_attr__' ) as $cs_fn ) {
	if ( ! function_exists( $cs_fn ) ) {
		eval( 'function ' . $cs_fn . '( $t, $d = "" ) { return htmlspecialchars( (string) $t, ENT_QUOTES, "UTF-8" ); }' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $u ) {
		return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $n, $domain = '' ) {
		return 1 === (int) $n ? $single : $plural;
	}
}
if ( ! function_exists( 'add_management_page' ) ) {
	function add_management_page( $title, $menu, $cap, $slug, $cb ) {
		$GLOBALS['rw_management_pages'][ $slug ] = array( 'cap' => $cap, 'cb' => $cb );
		return 'tools_page_' . $slug;
	}
}
if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new RuntimeException( 'wp_die:' . $message );
	}
}

require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-status-page.php';

$cs_opts = $GLOBALS['rw_options'];
$cs_caps = isset( $GLOBALS['rw_user_caps'] ) ? $GLOBALS['rw_user_caps'] : array();
$cs_act  = isset( $GLOBALS['rw_active_plugins'] ) ? $GLOBALS['rw_active_plugins'] : array();
foreach ( array( 'rw_connector_site_id', 'rw_connector_managed', 'rw_connector_portal_url', 'rw_connector_connected_at', 'rw_connector_hide_self', RW_Connector_Signing::SECRET_STATE, RW_Connector_Signing::DISABLED_OPTION, RW_Connector_Origin::OPTION ) as $cs_o ) {
	unset( $GLOBALS['rw_options'][ $cs_o ] );
}

$GLOBALS['rw_management_pages'] = array();
RW_Connector_Status_Page::add_page();
rw_test( 'the status page is under Tools for administrators only', isset( $GLOBALS['rw_management_pages']['reactwoo-connect'] ) && 'manage_options' === $GLOBALS['rw_management_pages']['reactwoo-connect']['cap'] );
$cs_links = RW_Connector_Status_Page::action_link( array( 'deactivate' => 'x' ) );
rw_test( 'the plugin row links to it', false !== strpos( (string) $cs_links[0], 'tools.php?page=reactwoo-connect' ) && 2 === count( $cs_links ) );

$cs_d = RW_Connector_Status_Page::data();
rw_test( 'an unconnected site says so', 'not_connected' === $cs_d['state'] && false === $cs_d['hidden'] );

$GLOBALS['rw_options']['rw_connector_site_id']      = 91;
$GLOBALS['rw_options']['rw_connector_managed']      = '1';
$GLOBALS['rw_options']['rw_connector_portal_url']   = 'https://reactwoo.com';
$GLOBALS['rw_options']['rw_connector_connected_at'] = '2026-11-01 09:00:00';
$GLOBALS['rw_active_plugins'] = array( RW_Whitelabel::CHILD_FILE );
$cs_d = RW_Connector_Status_Page::data();
$cs_by = array();
foreach ( $cs_d['components'] as $cs_c ) {
	$cs_by[ $cs_c['file'] ] = $cs_c;
}
rw_test( 'a managed site is connected and lists all three plugins', 'connected' === $cs_d['state'] && 'reactwoo.com' === $cs_d['portal_host'] && 3 === count( $cs_by ) );
rw_test( 'the MainWP plugins are reported as hidden, the connector as shown', $cs_by[ RW_Whitelabel::CHILD_FILE ]['hidden'] && $cs_by[ RW_Whitelabel::REPORTS_FILE ]['hidden'] && ! $cs_by[ RW_Whitelabel::CONNECTOR_FILE ]['hidden'] );
rw_test( 'each plugin reports whether it is active', 'active' === $cs_by[ RW_Whitelabel::CHILD_FILE ]['status'] && 'active' === $cs_by[ RW_Whitelabel::CONNECTOR_FILE ]['status'] && in_array( $cs_by[ RW_Whitelabel::REPORTS_FILE ]['status'], array( 'inactive', 'missing' ), true ) );

$GLOBALS['rw_options'][ RW_Connector_Signing::DISABLED_OPTION ] = '1';
rw_test( 'remote access off is shown', 'remote_off' === RW_Connector_Status_Page::data()['state'] );
$GLOBALS['rw_options'][ RW_Connector_Signing::SECRET_STATE ] = 'unreadable';
rw_test( 'an unreadable key outranks other states', 'key_unreadable' === RW_Connector_Status_Page::data()['state'] );
unset( $GLOBALS['rw_options'][ RW_Connector_Signing::DISABLED_OPTION ], $GLOBALS['rw_options'][ RW_Connector_Signing::SECRET_STATE ] );

$GLOBALS['rw_user_caps'] = array( 'manage_options' );
ob_start();
RW_Connector_Status_Page::render();
$cs_html = ob_get_clean();
rw_test( 'the page names every hidden plugin even while hiding is on', false !== strpos( $cs_html, 'Maintenance agent</strong>' ) && false !== strpos( $cs_html, 'Activity log</strong>' ) && false !== strpos( $cs_html, 'Hidden' ) );
rw_test( 'it explains why plugins are hidden, what is stored and how to stop', false !== strpos( $cs_html, 'Why some plugins are hidden' ) && false !== strpos( $cs_html, 'reactwoo-private' ) && false !== strpos( $cs_html, 'Stopping ReactWoo maintenance' ) );
rw_test( 'the components table has column and row headers', false !== strpos( $cs_html, '<th scope="col">' ) && false !== strpos( $cs_html, '<th scope="row">' ) );
rw_test( 'the page never shows the connection key or site secret', false === stripos( $cs_html, 'secret' ) );

$GLOBALS['rw_user_caps'] = array();
$cs_denied = false;
ob_start();
try {
	RW_Connector_Status_Page::render();
} catch ( RuntimeException $e ) {
	$cs_denied = 0 === strpos( $e->getMessage(), 'wp_die:' );
}
$cs_leak = ob_get_clean();
rw_test( 'non-administrators are refused and see nothing', $cs_denied && '' === $cs_leak );

if ( class_exists( 'RW_Portal_Account' ) ) {
	ob_start();
	RW_Portal_Account::render_connect_disclosure();
	$cs_disc = ob_get_clean();
	rw_test( 'the portal tells customers what connecting installs and hides', false !== strpos( $cs_disc, '<details' ) && false !== strpos( $cs_disc, 'maintenance agent' ) && false !== strpos( $cs_disc, 'activity log' ) && false !== strpos( $cs_disc, 'hidden from your Plugins list' ) && false !== strpos( $cs_disc, 'Tools &rarr; ReactWoo Connect' ) );
}

$GLOBALS['rw_options']        = $cs_opts;
$GLOBALS['rw_user_caps']      = $cs_caps;
$GLOBALS['rw_active_plugins'] = $cs_act;

// ---- Customers never see the name of the underlying maintenance software ----
$GLOBALS['rw_options']['rw_connector_site_id'] = 91;
$GLOBALS['rw_options']['rw_connector_managed'] = '1';
$GLOBALS['rw_user_caps'] = array( 'manage_options' );
ob_start();
RW_Connector_Status_Page::render();
$cs_page = ob_get_clean();
ob_start();
if ( class_exists( 'RW_Portal_Account' ) ) {
	RW_Portal_Account::render_connect_disclosure();
}
$cs_page .= ob_get_clean();
rw_test( 'the status page and install note never say MainWP', '' !== $cs_page && false === stripos( $cs_page, 'mainwp' ) );
if ( class_exists( 'RW_Maint_Client' ) ) {
	rw_test( 'hub errors naming MainWP are not shown to customers', ! RW_Maint_Client::customer_safe( 'MainWP rejected the request.' ) && RW_Maint_Client::customer_safe( 'Remote actions are paused by ReactWoo.' ) );
}
$cs_connector_readme = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/readme.txt' );
rw_test( 'the connector readme shipped to customer sites never says MainWP', false === stripos( $cs_connector_readme, 'mainwp' ) );
$cs_status_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-maintenance-status.php' );
rw_test( 'the customer health card never says MainWP', false === strpos( $cs_status_src, "'MainWP" ) );
$GLOBALS['rw_options']        = $cs_opts;
$GLOBALS['rw_user_caps']      = $cs_caps;
