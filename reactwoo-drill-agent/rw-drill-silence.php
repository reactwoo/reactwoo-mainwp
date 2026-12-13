<?php
/**
 * Plugin Name: ReactWoo restore drill: silence
 * Description: Installed by the drill before a restored site is loaded. No email, no WP-Cron, no outgoing requests except to this host.
 *
 * @package ReactWoo_Drill_Agent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// No email of any kind.
add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );

// No scheduled tasks.
add_filter( 'pre_schedule_event', '__return_false', PHP_INT_MAX );
add_filter( 'pre_reschedule_event', '__return_false', PHP_INT_MAX );

// No outgoing HTTP from WordPress (payment gateways, webhooks, licence checks, pings).
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$self = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return '' !== $host && strtolower( $host ) === strtolower( $self ) ? $pre : new WP_Error( 'rw_drill_blocked', 'Outgoing requests are blocked during a restore drill.' );
	},
	PHP_INT_MAX,
	3
);

// Never indexed, never cached by a CDN.
add_action(
	'send_headers',
	static function () {
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: no-store', true );
	}
);
