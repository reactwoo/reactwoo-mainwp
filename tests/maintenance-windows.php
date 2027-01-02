<?php
/**
 * P3-04: maintenance windows hold downtime alerts while we work on a site.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-windows.php';

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand() {
		return mt_rand();
	}
}

$mw_saved = isset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] ) ? $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] : null;
unset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] );
$mw_audit = RW_Maint_Audit::$events;
$mw_now   = time();

// Opening, finding and ending windows.
$mw_w = RW_Maint_Windows::open( 11, 1800, 'Theme switch <b>now</b>', 'manual', $mw_now );
rw_test( 'P3-04 a window opens for a site with a cleaned reason', is_array( $mw_w ) && 11 === $mw_w['site'] && $mw_now + 1800 === $mw_w['end'] && 'Theme switch now' === $mw_w['reason'] && 'manual' === $mw_w['source'] );
rw_test( 'P3-04 the window covers that site only, and only while open', null !== RW_Maint_Windows::active( 11, $mw_now + 60 ) && null === RW_Maint_Windows::active( 12, $mw_now + 60 ) && null === RW_Maint_Windows::active( 11, $mw_now + 1800 ) && null === RW_Maint_Windows::active( 11, $mw_now - 1 ) );
rw_test( 'P3-04 bad sites and lengths are refused (at most a day)', null === RW_Maint_Windows::open( 0, 600, 'x' ) && null === RW_Maint_Windows::open( 11, 0, 'x' ) && null === RW_Maint_Windows::open( 11, 86401, 'x' ) );
rw_test( 'P3-04 opening and closing are audited', 'maintenance_window_opened' === end( RW_Maint_Audit::$events )['event'] );
rw_test( 'P3-04 closing ends the window now; ended windows are pruned', 1 === RW_Maint_Windows::close( 11 ) && null === RW_Maint_Windows::active( 11 ) && array() === RW_Maint_Windows::all() && 'maintenance_window_closed' === end( RW_Maint_Audit::$events )['event'] );

// Bridge-run updates get a window automatically: up to an hour while running, then 10 minutes' grace.
RW_Maint_Windows::open( 11, 7200, 'Planned work', 'manual' );
RW_Maint_Windows::before_update( 11 );
$mw_upd = null;
foreach ( RW_Maint_Windows::all()[11] as $mw_x ) {
	if ( 'update' === $mw_x['source'] ) {
		$mw_upd = $mw_x;
	}
}
rw_test( 'P3-04 an update opens a window before it starts, for at most an hour', is_array( $mw_upd ) && abs( $mw_upd['end'] - time() - RW_Maint_Windows::UPDATE_MAX ) <= 2 && 'Updates in progress' === $mw_upd['reason'] );
RW_Maint_Windows::after_update( 11 );
$mw_ends = array();
foreach ( RW_Maint_Windows::all()[11] as $mw_x ) {
	$mw_ends[ $mw_x['source'] ] = $mw_x['end'] - time();
}
rw_test( 'P3-04 when the update returns its window is cut to 10 minutes; a manual window is left alone', abs( $mw_ends['update'] - RW_Maint_Windows::UPDATE_GRACE ) <= 2 && $mw_ends['manual'] > 7000 );
RW_Maint_Windows::close( 11 );
$mw_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-windows.php' );
rw_test( 'P3-04 the update window wraps the bridge update hook (before priority 10, after it)', false !== strpos( $mw_src, "add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'before_update' ), 5, 2 )" ) && false !== strpos( $mw_src, "add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'after_update' ), 20, 2 )" ) );

// Holding the confirmed-down alert (pure).
$mw_t  = 1765296000;
$mw_s1 = RW_Maint_Uptime_Checks::hold( array(), RW_Maint_Uptime_Checks::step( array(), 'down', $mw_t ), true );
$mw_s2 = RW_Maint_Uptime_Checks::hold( $mw_s1['state'], RW_Maint_Uptime_Checks::step( $mw_s1['state'], 'down', $mw_t + 300 ), true );
rw_test( 'P3-04 confirmed down inside a window is held: no incident', 'down_held' === $mw_s2['event'] && 1 === $mw_s2['state']['held'] && 'down' === $mw_s2['state']['status'] );
$mw_s3 = RW_Maint_Uptime_Checks::hold( $mw_s2['state'], RW_Maint_Uptime_Checks::step( $mw_s2['state'], 'down', $mw_t + 600 ), true );
rw_test( 'P3-04 still down, still inside the window: still held, nothing raised', '' === $mw_s3['event'] && 1 === $mw_s3['state']['held'] );
$mw_s4 = RW_Maint_Uptime_Checks::hold( $mw_s3['state'], RW_Maint_Uptime_Checks::step( $mw_s3['state'], 'down', $mw_t + 900 ), false );
rw_test( 'P3-04 still down when the window ends: the held incident is raised once, from the first failure', 'down_released' === $mw_s4['event'] && ! isset( $mw_s4['state']['held'] ) && $mw_t === $mw_s4['state']['down_since'] );
$mw_s5 = RW_Maint_Uptime_Checks::hold( $mw_s4['state'], RW_Maint_Uptime_Checks::step( $mw_s4['state'], 'down', $mw_t + 1200 ), false );
rw_test( 'P3-04 after release the outage continues quietly, like any other', '' === $mw_s5['event'] );
$mw_r = RW_Maint_Uptime_Checks::hold( $mw_s3['state'], RW_Maint_Uptime_Checks::step( $mw_s3['state'], 'up', $mw_t + 900 ), true );
rw_test( 'P3-04 back up inside the window: recovery recorded, the hold dropped, no incident', 'recovered' === $mw_r['event'] && ! isset( $mw_r['state']['held'] ) );
$mw_n = RW_Maint_Uptime_Checks::hold( array(), RW_Maint_Uptime_Checks::step( array( 'status' => 'suspect', 'fails' => 1, 'down_since' => $mw_t ), 'down', $mw_t + 300 ), false );
rw_test( 'P3-04 without a window, confirmed down raises the incident as before', 'down' === $mw_n['event'] && ! isset( $mw_n['state']['held'] ) );

$mw_up = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-uptime-checks.php' );
$mw_ev = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-events.php' );
rw_test( 'P3-04 a held outage is still recorded, and the release raises the usual incident', false !== strpos( $mw_up, "case 'down_held':" ) && false !== strpos( $mw_up, 'Confirmed down during a maintenance window' ) && 2 === substr_count( $mw_up, 'RW_Maint_Events::confirmed_down( $site, $since );' ) );
rw_test( 'P3-04 MainWP monitor readings are held by a window too', false !== strpos( $mw_ev, "RW_Maint_Windows::active( (int) \$event['portal_site_id'] )" ) );

RW_Maint_Audit::$events = $mw_audit;
if ( null === $mw_saved ) {
	unset( $GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] );
} else {
	$GLOBALS['rw_options'][ RW_Maint_Windows::OPTION ] = $mw_saved;
}

// "Still down" after 15 minutes: one event per outage, none while held.
$mw_a = RW_Maint_Uptime_Checks::hold( array(), RW_Maint_Uptime_Checks::step( array( 'status' => 'suspect', 'fails' => 1, 'down_since' => $mw_t ), 'down', $mw_t + 300 ), false );
$mw_b = RW_Maint_Uptime_Checks::hold( $mw_a['state'], RW_Maint_Uptime_Checks::step( $mw_a['state'], 'down', $mw_t + 600 ), false );
$mw_c = RW_Maint_Uptime_Checks::hold( $mw_b['state'], RW_Maint_Uptime_Checks::step( $mw_b['state'], 'down', $mw_t + 900 ), false );
$mw_d = RW_Maint_Uptime_Checks::hold( $mw_c['state'], RW_Maint_Uptime_Checks::step( $mw_c['state'], 'down', $mw_t + 1200 ), false );
rw_test( 'P3-04 "still down" fires once, at 15 minutes from the first failure', empty( $mw_a['notice'] ) && empty( $mw_b['notice'] ) && ! empty( $mw_c['notice'] ) && empty( $mw_d['notice'] ) && 1 === $mw_d['state']['noticed'] );
$mw_e = RW_Maint_Uptime_Checks::hold( $mw_d['state'], RW_Maint_Uptime_Checks::step( $mw_d['state'], 'up', $mw_t + 1500 ), false );
rw_test( 'P3-04 recovery resets it for the next outage', ! isset( $mw_e['state']['noticed'] ) );
$mw_h = RW_Maint_Uptime_Checks::hold( $mw_s2['state'], RW_Maint_Uptime_Checks::step( $mw_s2['state'], 'down', $mw_t + 1800 ), true );
rw_test( 'P3-04 no "still down" while a maintenance window holds the outage', empty( $mw_h['notice'] ) && 1 === $mw_h['state']['held'] );
rw_test( 'P3-04 when the window ends on a long outage, the incident and the notice go together', ! empty( $mw_s4['notice'] ) && 'down_released' === $mw_s4['event'] );

$mw_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$mw_posted  = array();
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$mw_posted ) {
	return static function ( $route, $body ) use ( &$mw_posted ) {
		unset( $route );
		$mw_posted[] = $body;
		return array( 'received' => true );
	};
};
RW_Maint_Events::still_down( 4, 1765876500, 1765877400 );
$mw_ev1 = isset( $mw_posted[0] ) ? $mw_posted[0] : array();
rw_contract_sample( 'event.v1', 'monitor-still-down', $mw_ev1 );
RW_Maint_Events::still_down( 4, 1765876500, 1765878000 );
rw_test( 'P3-04 the still-down event carries the outage start and minutes, keyed per outage', 'monitor_still_down' === $mw_ev1['type'] && 15 === $mw_ev1['details']['down_minutes'] && $mw_ev1['dedupe_key'] === $mw_posted[1]['dedupe_key'] );

// Portal: no incident; a customer notice only when turned on, once per outage, signed by the agency.
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-maintenance-emails.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-agency-branding.php';
$mw_sites       = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://client.example.com', 'report_email' => 'owner@client.example.com' ) );
$mw_flow = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$mw_flow ) {
	return static function ( $args ) use ( &$mw_flow ) {
		$mw_flow[] = $args;
		return array( 'item_id' => 1, 'created' => true );
	};
};
$GLOBALS['rw_mail'] = array();
$mw_mail_fail       = isset( $GLOBALS['rw_mail_fail'] ) ? $GLOBALS['rw_mail_fail'] : null;
$GLOBALS['rw_mail_fail'] = false;
delete_option( RW_Hub_Events::NOTICE_SENT );
delete_option( RW_Hub_Events::NOTICE_OPTION );
$mw_off = RW_Hub_Events::file( $mw_ev1 );
rw_test( 'P3-04 the portal files no incident for "still down", and sends nothing by default', array( 'received' => true, 'filed' => false, 'notified' => false ) === $mw_off && array() === $mw_flow && array() === $GLOBALS['rw_mail'] );
update_option( RW_Hub_Events::NOTICE_OPTION, '1' );
update_option( 'rw_site_contact_of_4', 61 ); // The address is this customer's own.
$mw_on   = RW_Hub_Events::file( $mw_ev1 );
$mw_mail = isset( $GLOBALS['rw_mail'][0] ) ? $GLOBALS['rw_mail'][0] : array();
rw_test( 'P3-04 turned on, the customer gets a "we\'re on it" email', true === $mw_on['notified'] && 'owner@client.example.com' === $mw_mail['to'] && false !== strpos( $mw_mail['subject'], 'client.example.com is down: we are on it' ) && false !== strpos( $mw_mail['message'], "You don't need to do anything" ) && false !== strpos( $mw_mail['message'], 'ReactWoo Support' ) && false === stripos( $mw_mail['message'], 'mainwp' ) );
RW_Hub_Events::file( $mw_ev1 );
rw_test( 'P3-04 one notice per outage, even if the hub resends', 1 === count( $GLOBALS['rw_mail'] ) );
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '1' );
update_user_meta( 61, RW_Agency_Branding::PROFILE_META, array( 'name' => 'Acme Web', 'support_name' => 'Acme Support' ) );
$mw_ev2               = $mw_ev1;
$mw_ev2['dedupe_key'] = 'hub:monitor_still_down:4:00000000000000aa';
RW_Hub_Events::file( $mw_ev2 );
rw_test( "P3-04 an agency's customers see the agency's support name", isset( $GLOBALS['rw_mail'][1] ) && false !== strpos( $GLOBALS['rw_mail'][1]['message'], 'Acme Support' ) && false === strpos( $GLOBALS['rw_mail'][1]['message'], 'ReactWoo' ) );
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '' );
delete_option( RW_Hub_Events::NOTICE_OPTION );
delete_option( RW_Hub_Events::NOTICE_SENT );
RW_Sites::$sites       = $mw_sites;
$GLOBALS['rw_filters'] = $mw_filters;
$GLOBALS['rw_mail']    = array();
$GLOBALS['rw_mail_fail'] = $mw_mail_fail;
