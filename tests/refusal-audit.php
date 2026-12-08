<?php
/**
 * P1 gate: a refused account action is recorded in the portal audit log,
 * not only shown to the customer as a notice.
 */

$ra_sites_before = RW_Sites::$sites;
$ra_user_before  = isset( $GLOBALS['rw_current_user_id'] ) ? $GLOBALS['rw_current_user_id'] : null;
RW_Sites::$sites = array(
	(object) array( 'id' => 501, 'user_id' => 41, 'subscription_id' => 7001, 'status' => 'connected', 'site_url' => 'https://a.example.com' ), // CUST-A's site.
);
$ra_handle = new ReflectionMethod( 'RW_Portal_Account', 'handle_actions' );
$ra_handle->setAccessible( true );

// CUST-B (42) posts a form with SITE-A's id and no valid nonce.
$GLOBALS['rw_current_user_id'] = 42;
RW_Audit::$events = array();
$_POST = array( 'rw_portal_action' => 'check_site', 'site_id' => '501', 'rw_portal_nonce' => 'forged' );
$ra_handle->invoke( null );
$ra_ev = isset( RW_Audit::$events[0] ) ? RW_Audit::$events[0] : array();
rw_test( 'a refused account action is written to the audit log', isset( $ra_ev['event'] ) && 'portal_action_refused' === $ra_ev['event'] );
rw_test( 'the entry names who asked, why it was refused and what they asked for', isset( $ra_ev['context'] ) && 42 === $ra_ev['context']['user_id'] && 'csrf' === $ra_ev['context']['reason'] && 'check_site' === $ra_ev['context']['action'] && 501 === $ra_ev['context']['requested_site'] );
rw_test( 'the refusal is not filed against the other customer\'s site', ! isset( $ra_ev['context']['managed_site_id'] ) );
rw_test( 'exactly one entry per refused post', 1 === count( RW_Audit::$events ) );

// Logged-out posts are not recorded (anonymous traffic must not fill the table).
$GLOBALS['rw_current_user_id'] = 0;
RW_Audit::$events = array();
$ra_handle->invoke( null );
rw_test( 'a logged-out post is refused without an audit entry', array() === RW_Audit::$events );

// The ownership check inside the action handlers is audited too.
$GLOBALS['rw_current_user_id'] = 42;
RW_Audit::$events = array();
$_POST = array( 'rw_portal_action' => 'disconnect_site', 'site_id' => '501' );
$ra_load = new ReflectionMethod( 'RW_Portal_Account', 'load_site_for_user' );
$ra_load->setAccessible( true );
rw_test( 'another customer\'s site is not loaded', null === $ra_load->invoke( null, 42 ) );
$ra_ev = isset( RW_Audit::$events[0] ) ? RW_Audit::$events[0] : array();
rw_test( 'and that refusal is audited as site_not_owned', isset( $ra_ev['event'] ) && 'portal_action_refused' === $ra_ev['event'] && 'site_not_owned' === $ra_ev['context']['reason'] && 'disconnect_site' === $ra_ev['context']['action'] );
RW_Audit::$events = array();
$_POST['site_id'] = '999999';
$ra_load->invoke( null, 42 );
rw_test( 'a site id that does not exist is audited the same way', isset( RW_Audit::$events[0] ) && 'site_not_owned' === RW_Audit::$events[0]['context']['reason'] && 999999 === RW_Audit::$events[0]['context']['requested_site'] );

$ra_ca = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-customer-actions.php' );
rw_test( 'customer actions and report downloads audit ownership refusals', 2 === substr_count( $ra_ca, "RW_Portal_Account::audit_refusal( (int) \$user_id, 'site_not_owned'" ) );

$_POST           = array();
RW_Sites::$sites = $ra_sites_before;
if ( null === $ra_user_before ) {
	unset( $GLOBALS['rw_current_user_id'] );
} else {
	$GLOBALS['rw_current_user_id'] = $ra_user_before;
}
RW_Audit::$events = array();
