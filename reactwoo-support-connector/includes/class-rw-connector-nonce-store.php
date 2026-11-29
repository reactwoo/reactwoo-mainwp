<?php
/**
 * One-time request nonces for signed REST calls.
 *
 * A nonce is claimed with a single INSERT IGNORE into the options table, so
 * exactly one request can win even when several arrive at once, and the
 * record survives object-cache flushes and evictions (transients and
 * wp_cache_add() do not). Rows are named _rw_nonce_<hash>, hold their expiry
 * time, are never autoloaded, and are pruned in small batches.
 *
 * Keep this class identical to RW_Portal_Nonce_Store and RW_Maint_Nonce_Store
 * apart from their names.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Nonce_Store {

	const PREFIX      = '_rw_nonce_';
	const TTL         = 300;
	const PRUNE_BATCH = 200;
	const PRUNE_ODDS  = 50;

	/**
	 * Claim a nonce. Returns false when it was already used and has not expired,
	 * or when the database is unavailable (fail closed).
	 *
	 * @param string $key Scoped nonce key, e.g. "site:12|<nonce>".
	 * @param int    $ttl Seconds the nonce stays claimed.
	 * @return bool
	 */
	public static function claim( $key, $ttl = self::TTL ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		$name    = self::option_name( $key );
		$now     = time();
		$expires = (string) ( $now + max( 1, (int) $ttl ) );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$name,
				$expires
			)
		);

		if ( 1 === (int) $inserted ) {
			if ( 1 === wp_rand( 1, self::PRUNE_ODDS ) ) {
				self::prune();
			}
			return true;
		}

		// The row exists. Take it over only if it has expired; the WHERE makes this atomic.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$expires,
				$name,
				$now
			)
		);

		return 1 === (int) $taken;
	}

	/**
	 * Delete a batch of expired nonce rows.
	 *
	 * @return int Rows deleted.
	 */
	public static function prune() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return 0;
		}

		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->esc_like( self::PREFIX ) . '%',
				time(),
				self::PRUNE_BATCH
			)
		);
	}

	/**
	 * @param string $key Scoped nonce key.
	 * @return string Option name, well under the 191-character limit.
	 */
	public static function option_name( $key ) {
		return self::PREFIX . hash( 'sha256', (string) $key );
	}
}
