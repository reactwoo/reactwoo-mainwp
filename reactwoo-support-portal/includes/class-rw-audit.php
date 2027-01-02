<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Audit {
	public static function log( $event_type, array $context = array() ) {
		global $wpdb;

		$table = RW_DB::table( 'audit_log' );
		if ( ! RW_DB::table_exists( $table ) ) {
			return;
		}

		$user_id         = isset( $context['user_id'] ) ? (int) $context['user_id'] : null;
		$subscription_id = isset( $context['subscription_id'] ) ? (int) $context['subscription_id'] : null;
		$managed_site_id = isset( $context['managed_site_id'] ) ? (int) $context['managed_site_id'] : null;

		unset( $context['user_id'], $context['subscription_id'], $context['managed_site_id'] );

		$message = ! empty( $context ) ? wp_json_encode( $context ) : null;

		$wpdb->insert(
			$table,
			array(
				'event_type'      => sanitize_text_field( $event_type ),
				'user_id'         => $user_id,
				'subscription_id' => $subscription_id,
				'managed_site_id' => $managed_site_id,
				'message'         => $message,
				'created_at'      => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Whether a subscription was recorded as moving to another customer at or
	 * after a time.
	 *
	 * @param int $subscription_id Subscription.
	 * @param int $since           Unix time.
	 * @return bool|null Null when the log cannot be read.
	 */
	public static function subscription_changed_customer_since( $subscription_id, $since ) {
		global $wpdb;

		$table = RW_DB::table( 'audit_log' );
		if ( (int) $since <= 0 || ! RW_DB::table_exists( $table ) ) {
			return null;
		}
		$n = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_type = 'subscription_owner_changed' AND subscription_id = %d AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
				(int) $subscription_id,
				gmdate( 'Y-m-d H:i:s', (int) $since )
			)
		);

		return is_numeric( $n ) ? (int) $n > 0 : null;
	}

	/**
	 * Whether the log shows this customer on a site by a given time, and
	 * nobody else on the site or its subscription at any time. An empty log is
	 * not evidence. Entries that name the staff member are left aside.
	 *
	 * @param int $site_id         Managed site.
	 * @param int $subscription_id Subscription.
	 * @param int $user_id         Customer.
	 * @param int $by              Unix time.
	 * @return bool|null Null when the log cannot be read.
	 */
	public static function only_customer_of_site( $site_id, $subscription_id, $user_id, $by ) {
		global $wpdb;

		$table = RW_DB::table( 'audit_log' );
		if ( (int) $by <= 0 || (int) $site_id <= 0 || (int) $subscription_id <= 0 || (int) $user_id <= 0 || ! RW_DB::table_exists( $table ) ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(user_id = %d AND managed_site_id = %d AND created_at <= %s), 0) AS seen, COALESCE(SUM(user_id > 0 AND user_id <> %d AND event_type NOT IN ('url_override_toggled_admin', 'site_secret_rotated', 'site_secret_rotation_refused', 'site_secret_rotation_unconfirmed')), 0) AS others FROM {$table} WHERE managed_site_id = %d OR subscription_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
				(int) $user_id,
				(int) $site_id,
				gmdate( 'Y-m-d H:i:s', (int) $by ),
				(int) $user_id,
				(int) $site_id,
				(int) $subscription_id
			)
		);

		return is_object( $row ) && is_numeric( $row->seen ) && is_numeric( $row->others ) ? (int) $row->seen > 0 && 0 === (int) $row->others : null;
	}

	public static function get_recent( $limit = 10 ) {
		global $wpdb;

		$table = RW_DB::table( 'audit_log' );
		if ( ! RW_DB::table_exists( $table ) ) {
			return array();
		}

		$limit = max( 1, absint( $limit ) );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d",
				$limit
			)
		);
	}
}
