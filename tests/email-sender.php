<?php
/**
 * P2-06: the portal adds a customer's connected sites to Flow's sender lookup.
 */
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-email-sender.php';

$es_sites        = RW_Sites::$sites;
RW_Sites::$sites = array(
	(object) array( 'id' => 801, 'user_id' => 61, 'status' => 'connected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 802, 'user_id' => 61, 'status' => 'disconnected', 'site_url' => 'https://example.org' ),
	(object) array( 'id' => 803, 'user_id' => 62, 'status' => 'connected', 'site_url' => 'https://example.net' ),
);
$es = RW_Email_Sender::resolve( array( 'user_id' => 61, 'account_email' => 'a@example.com', 'sites' => array() ), 'a@example.com' );
rw_test( 'P2-06 a known sender gets only their own connected sites', array( array( 'id' => 801, 'url' => 'https://example.com' ) ) === $es['sites'] && 61 === $es['user_id'] );
$es = RW_Email_Sender::resolve( array( 'user_id' => 0, 'account_email' => '', 'sites' => array() ), 'x@example.com' );
rw_test( 'P2-06 an unknown sender gets no sites', array() === $es['sites'] );
$es_portal = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal.php' );
rw_test( 'P2-06 the portal registers the Flow sender filter', false !== strpos( $es_portal, 'RW_Email_Sender::register();' ) );
RW_Sites::$sites = $es_sites;
