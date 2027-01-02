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

		return wcs_get_subscription( $sub_id ) && RW_DB::subscription_customer( $sub_id ) === $owner ? $owner : 0;
	}

	/**
	 * Note whose contact details a site record now holds. Called wherever
	 * they are written.
	 *
	 * @param int $site_id Managed site.
	 * @return void
	 */
	public static function record_contact( $site_id ) {
		$site = RW_Sites::get_site( (int) $site_id );
		if ( $site ) {
			update_option( 'rw_site_contact_of_' . (int) $site_id, (int) $site->user_id, false );
		}
	}

	/**
	 * Whether the contact details on a site record are its present customer's
	 * own. Details older than that note count only if the log shows nobody
	 * else has had the site.
	 *
	 * @param object $site Managed site.
	 * @return bool
	 */
	public static function contact_is_theirs( $site ) {
		$of = (int) get_option( 'rw_site_contact_of_' . (int) $site->id, 0 );
		if ( $of > 0 ) {
			return (int) $site->user_id === $of;
		}

		return true === RW_Audit::only_customer_of_site( (int) $site->id, (int) $site->subscription_id, (int) $site->user_id, time() );
	}

	/**
	 * The site with its customer's own contact details: as stored, or from
	 * their account when the stored ones may be somebody else's.
	 *
	 * @param object $site Managed site.
	 * @return object
	 */
	public static function with_own_contact( $site ) {
		if ( self::contact_is_theirs( $site ) ) {
			return $site;
		}
		$own = clone $site;
		foreach ( RW_Identity::from_user( (int) $site->user_id ) as $field => $value ) {
			if ( 'report_enabled' !== $field ) {
				$own->$field = $value;
			}
		}

		return $own;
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
