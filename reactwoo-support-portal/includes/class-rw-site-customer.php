<?php
/**
 * Whose site is it?
 *
 * A site record names a customer, and so does its subscription. When the two
 * disagree, or the subscription cannot be read, nobody is assumed: nothing
 * addressed to a customer is sent or written until staff have looked.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Customer {
	/**
	 * The customer named by both the site and its subscription, read afresh.
	 *
	 * @param object|null $site Managed site.
	 * @return int 0 when they disagree or cannot be read.
	 */
	public static function current( $site ) {
		$sub_id = is_object( $site ) && isset( $site->subscription_id ) ? (int) $site->subscription_id : 0;
		$owner  = is_object( $site ) && isset( $site->user_id ) ? (int) $site->user_id : 0;
		if ( $sub_id <= 0 || $owner <= 0 || ! function_exists( 'wcs_get_subscription' ) ) {
			return 0;
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $sub_id );
		}
		$sub = wcs_get_subscription( $sub_id );

		return is_object( $sub ) && method_exists( $sub, 'get_user_id' ) && (int) $sub->get_user_id() === $owner ? $owner : 0;
	}

	/**
	 * Leave a note for staff that a site's customer needs checking, at most
	 * once a day per site. Ids only.
	 *
	 * @param object $site   Managed site.
	 * @param string $action What was held back.
	 * @return void
	 */
	public static function flag( $site, $action ) {
		$key = 'rw_site_customer_flag_' . (int) $site->id;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, '1', 86400 );
		RW_Audit::log(
			'site_customer_mismatch',
			array(
				'managed_site_id' => (int) $site->id,
				'held_back'       => $action,
			)
		);
	}
}
