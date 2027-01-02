<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Sites {
	public static function create_site( array $data ) {
		global $wpdb;

		$now   = current_time( 'mysql', true );
		$table = RW_Maint_DB::table( 'sites' );

		$defaults = array(
			'status'     => 'active',
			'created_at' => $now,
			'updated_at' => $now,
		);

		$payload = array_merge( $defaults, $data );
		$formats = self::build_formats( $payload );

		$inserted = $wpdb->insert( $table, $payload, $formats );
		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	public static function get_by_portal_site_id( $portal_site_id ) {
		global $wpdb;

		$table = RW_Maint_DB::table( 'sites' );

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE portal_site_id = %d", $portal_site_id )
		);
	}

	public static function get_site( $site_id ) {
		global $wpdb;

		$table = RW_Maint_DB::table( 'sites' );

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $site_id )
		);
	}

	public static function update_site( $site_id, array $data ) {
		global $wpdb;

		$table = RW_Maint_DB::table( 'sites' );

		$data['updated_at'] = current_time( 'mysql', true );
		$formats            = self::build_formats( $data );

		return (bool) $wpdb->update(
			$table,
			$data,
			array( 'id' => $site_id ),
			$formats,
			array( '%d' )
		);
	}

	/**
	 * Refresh subscriber fields on this customer's bridge rows only.
	 *
	 * @param int                 $user_id WooCommerce customer id.
	 * @param array<string,mixed> $fields  Name, email, and company.
	 * @return int|false
	 */
	public static function update_identity_for_user( $user_id, array $fields ) {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}

		$data = array();
		if ( array_key_exists( 'client_name', $fields ) ) {
			$data['client_name'] = sanitize_text_field( (string) $fields['client_name'] );
		}
		if ( array_key_exists( 'client_email', $fields ) ) {
			$data['client_email'] = sanitize_email( (string) $fields['client_email'] );
		}
		if ( array_key_exists( 'client_company', $fields ) ) {
			$data['client_company'] = sanitize_text_field( (string) $fields['client_company'] );
		}
		if ( empty( $data ) ) {
			return false;
		}

		$data['updated_at'] = current_time( 'mysql', true );
		$formats            = self::build_formats( $data );

		return $wpdb->update(
			RW_Maint_DB::table( 'sites' ),
			$data,
			array( 'user_id' => $user_id ),
			$formats,
			array( '%d' )
		);
	}

	/**
	 * Whether another site record is working with the same MainWP entry.
	 *
	 * @param int $mainwp_site_id MainWP id.
	 * @param int $row_id         This record.
	 * @return bool|null Null when that cannot be read.
	 */
	public static function entry_in_use_elsewhere( $mainwp_site_id, $row_id ) {
		global $wpdb;

		if ( (int) $mainwp_site_id <= 0 ) {
			return false;
		}
		$table = RW_Maint_DB::table( 'sites' );
		$n     = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE mainwp_site_id = %d AND id <> %d AND status <> 'disconnected'", (int) $mainwp_site_id, (int) $row_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.

		return is_numeric( $n ) ? (int) $n > 0 : null;
	}

	/**
	 * Let one request at a time attach or remove a website's MainWP entry.
	 * The database gives the lock back by itself if the request dies.
	 *
	 * @param string $site_url Website.
	 * @param int    $wait     Seconds to wait for it.
	 * @return bool
	 */
	public static function lock_website( $site_url, $wait = 10 ) {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::website_lock( $site_url ), (int) $wait ) );
	}

	/**
	 * @param string $site_url Website.
	 * @return void
	 */
	public static function unlock_website( $site_url ) {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::website_lock( $site_url ) ) );
	}

	/**
	 * @param string $site_url Website.
	 * @return string
	 */
	private static function website_lock( $site_url ) {
		return 'rw_maint_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . RW_Maint_DB::table( 'sites' ) . '|' . RW_Maint_MainWP::url_key( $site_url ) );
	}

	public static function update_status( $portal_site_id, $status ) {
		$site = self::get_by_portal_site_id( $portal_site_id );
		if ( ! $site ) {
			return false;
		}

		return self::update_site( (int) $site->id, array( 'status' => $status ) );
	}

	private static function column_formats() {
		return array(
			'id'               => '%d',
			'portal_site_id'   => '%d',
			'subscription_id'  => '%d',
			'user_id'          => '%d',
			'site_url'         => '%s',
			'mainwp_site_id'   => '%d',
			'status'           => '%s',
			'client_name'      => '%s',
			'client_email'     => '%s',
			'client_company'   => '%s',
			'client_locale'    => '%s',
			'report_email'     => '%s',
			'report_enabled'   => '%d',
			'last_backup_ref'  => '%s',
			'last_backup_at'   => '%s',
			'created_at'       => '%s',
			'updated_at'       => '%s',
		);
	}

	private static function build_formats( array $data ) {
		$formats = self::column_formats();
		$result  = array();

		foreach ( $data as $key => $value ) {
			if ( isset( $formats[ $key ] ) ) {
				$result[] = $formats[ $key ];
				continue;
			}

			$result[] = is_int( $value ) ? '%d' : '%s';
		}

		return $result;
	}
}
