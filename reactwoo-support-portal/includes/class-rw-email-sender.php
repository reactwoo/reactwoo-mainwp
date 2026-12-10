<?php
/**
 * Email fallback, portal side (ReactWoo Connect P2-06).
 *
 * Flow matches a support email's sender to a WordPress user; this adds the
 * customer's connected sites so Flow can file the email against the right
 * site. Flow still holds the item until the sender is verified.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Email_Sender {

	public static function register() {
		add_filter( 'rwf_email_resolve_sender', array( __CLASS__, 'resolve' ), 10, 2 );
	}

	/**
	 * @param array  $found Flow's result: user_id, account_email, sites.
	 * @param string $email Sender address (unverified).
	 * @return array
	 */
	public static function resolve( $found, $email ) {
		unset( $email );
		$found   = is_array( $found ) ? $found : array();
		$user_id = isset( $found['user_id'] ) ? (int) $found['user_id'] : 0;
		if ( $user_id <= 0 || ! class_exists( 'RW_Sites' ) ) {
			return $found;
		}
		$sites = array();
		foreach ( (array) RW_Sites::get_sites_by_user( $user_id ) as $site ) {
			if ( is_object( $site ) && isset( $site->status, $site->id, $site->site_url ) && 'connected' === (string) $site->status ) {
				$sites[] = array( 'id' => (int) $site->id, 'url' => (string) $site->site_url );
			}
		}
		$found['sites'] = $sites;

		return $found;
	}
}
