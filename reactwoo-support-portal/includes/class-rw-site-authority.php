<?php
/**
 * Per-site authority epoch for the Flow authority fence (proposal:
 * react-cloud docs/architecture/SECURITY-AUTHORITY-FENCE-PORTAL-PROVIDER.md).
 *
 * DORMANT: nothing calls this yet, and no existing output changes. The
 * transport that will carry the epoch (and its authentication) is decided
 * with the API/Flow fence; this is the portal-side source of truth.
 *
 * The authoritative facts are connect.entitlement/v1 (RW_Site_Entitlement).
 * Their fingerprint is compared with the stored one on every read; any
 * difference raises the site's epoch by one with a compare-and-swap, so
 * every change is seen without hooking each writer. A holder of epoch N
 * may commit only while current() still returns N with writes_allowed.
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Site_Authority {

	const CAS_TRIES = 3;

	/**
	 * Fingerprint of everything that decides a site's authority.
	 *
	 * @param array<string,mixed> $e connect.entitlement/v1 from build().
	 * @return string
	 */
	public static function fingerprint( array $e ) {
		$reasons = array_map( 'strval', (array) ( $e['reasons'] ?? array() ) );
		sort( $reasons );
		$host = class_exists( 'RW_Support_Sites' ) ? RW_Support_Sites::host_key( (string) ( $e['site_url'] ?? '' ) ) : strtolower( (string) ( $e['site_url'] ?? '' ) );
		$f    = array(
			'tenant'       => (int) ( $e['tenant_id'] ?? 0 ),
			'site'         => (int) ( $e['site_id'] ?? 0 ),
			'subscription' => (int) ( $e['subscription_id'] ?? 0 ),
			'host'         => $host,
			'site_state'   => (string) ( $e['site_state'] ?? '' ),
			'sub_status'   => (string) ( $e['subscription_status'] ?? '' ),
			'plan'         => (string) ( $e['maintenance_plan'] ?? '' ),
			'paused'       => ! empty( $e['remote_actions_paused'] ),
			'writes'       => ! empty( $e['writes_allowed'] ),
			'reasons'      => $reasons,
		);

		return hash( 'sha256', (string) wp_json_encode( $f ) );
	}

	/**
	 * The site's current authority, raising the epoch if anything changed
	 * since the last read.
	 *
	 * @param object      $site         Managed site row.
	 * @param object|null $subscription Subscription (or null).
	 * @param int|null    $now          Unix time.
	 * @return array{site_id:int,tenant_id:int,authority_epoch:int,writes_allowed:bool,reasons:array<int,string>}|null Null when the epoch can't be stored (callers fail closed).
	 */
	public static function current( $site, $subscription = null, $now = null ) {
		$e     = RW_Site_Entitlement::build( $site, $subscription, $now );
		$epoch = self::epoch_for( (int) $e['site_id'], self::fingerprint( $e ), null === $now ? time() : (int) $now );
		if ( null === $epoch ) {
			return null;
		}

		return array(
			'site_id'         => (int) $e['site_id'],
			'tenant_id'       => (int) $e['tenant_id'],
			'authority_epoch' => $epoch,
			'writes_allowed'  => (bool) $e['writes_allowed'],
			'reasons'         => array_values( array_map( 'strval', (array) $e['reasons'] ) ),
		);
	}

	/**
	 * The fence check: true only when the epoch is still current and the
	 * site may still be written. Anything else (changed, unknown, storage
	 * failure) is false, so callers hold.
	 *
	 * @param object      $site         Managed site row.
	 * @param object|null $subscription Subscription.
	 * @param mixed       $epoch        Epoch the work was authorised under.
	 * @param int|null    $now          Unix time.
	 * @return bool
	 */
	public static function is_current( $site, $subscription, $epoch, $now = null ) {
		if ( ! is_int( $epoch ) || $epoch < 1 ) {
			return false;
		}
		$cur = self::current( $site, $subscription, $now );

		return null !== $cur && $cur['writes_allowed'] && $epoch === $cur['authority_epoch'];
	}

	/**
	 * Stored epoch for a site, raised once per fingerprint change.
	 *
	 * @param int    $site_id Site.
	 * @param string $fp      Current fingerprint.
	 * @param int    $now     Unix time.
	 * @return int|null
	 */
	private static function epoch_for( $site_id, $fp, $now ) {
		global $wpdb;
		if ( $site_id < 1 ) {
			return null;
		}
		$t  = RW_DB::table( 'site_authority' );
		$at = gmdate( 'Y-m-d H:i:s', $now );
		for ( $i = 0; $i < self::CAS_TRIES; $i++ ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT epoch, fingerprint FROM {$t} WHERE site_id = %d", $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( ! is_array( $row ) ) {
				// First read: epoch 1. A concurrent first insert loses on the key and re-reads.
				if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (site_id, epoch, fingerprint, updated_at) VALUES (%d, 1, %s, %s)", $site_id, $fp, $at ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
					return 1;
				}
				continue;
			}
			if ( hash_equals( (string) $row['fingerprint'], $fp ) ) {
				return (int) $row['epoch'];
			}
			// Changed: raise once. Only the writer whose old fingerprint still matches wins.
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = epoch + 1, fingerprint = %s, updated_at = %s WHERE site_id = %d AND fingerprint = %s", $fp, $at, $site_id, (string) $row['fingerprint'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
				return (int) $row['epoch'] + 1;
			}
		}

		return null;
	}
}
