<?php
/**
 * Spots heartbeats from a website whose address no longer matches the
 * managed site: a clone or staging copy carrying the original's connection,
 * or a move that has not been reconnected. When the connector itself reports
 * the change the heartbeat is refused, so a copy cannot pass as the real
 * site. Every mismatch is flagged for an admin for seven days.
 *
 * Keep normalise() identical to RW_Connector_Origin::normalise().
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Origin {

	/**
	 * host[:port][/path], lower case, without scheme or a leading "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalise( $url ) {
		$parts = wp_parse_url( trim( (string) $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( rtrim( $parts['host'], '.' ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$port = isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ? ':' . (int) $parts['port'] : '';
		$path = isset( $parts['path'] ) ? rtrim( strtolower( $parts['path'] ), '/' ) : '';

		return $host . $port . $path;
	}

	/**
	 * @param int $site_id Site.
	 * @return string
	 */
	public static function option( $site_id ) {
		return 'rw_site_origin_mismatch_' . (int) $site_id;
	}

	/**
	 * Check the address a heartbeat reports against the managed site.
	 *
	 * - The connector says its address changed (clone or move): refuse.
	 * - Only the portal record differs: accept but flag, because a record saved
	 *   at onboarding may legitimately differ. Filter
	 *   rw_portal_refuse_origin_mismatch to true to refuse these as well.
	 *
	 * @param object|null         $site   Managed site.
	 * @param array<string,mixed> $params Heartbeat body.
	 * @return true|WP_Error
	 */
	public static function check_heartbeat( $site, array $params ) {
		if ( ! $site || ! isset( $params['site_url'] ) ) {
			// Connectors before 0.5.19 do not report their address.
			return true;
		}

		$reported = self::normalise( (string) $params['site_url'] );
		$expected = self::normalise( isset( $site->site_url ) ? (string) $site->site_url : '' );
		$changed  = ! empty( $params['origin_changed'] );
		$differs  = '' !== $expected && '' !== $reported && $reported !== $expected;

		if ( ! $changed && ! $differs ) {
			return true;
		}

		self::flag( (int) $site->id, $reported, $expected, $changed );

		$strict = (bool) apply_filters( 'rw_portal_refuse_origin_mismatch', false, $site, $reported, $expected );
		if ( $changed || $strict ) {
			return new WP_Error(
				'rw_site_origin_mismatch',
				'This website address does not match the connected site. Reconnect it from the ReactWoo account, or disconnect the copy.',
				array( 'status' => 409 )
			);
		}

		return true;
	}

	/**
	 * Record a mismatch; audit at most once a day per site.
	 *
	 * @param int    $site_id Site.
	 * @param string $reported Reported address.
	 * @param string $expected Expected address.
	 * @param bool   $changed Connector flag.
	 * @return void
	 */
	private static function flag( $site_id, $reported, $expected, $changed ) {
		$previous = get_option( self::option( $site_id ) );
		$now      = time();
		update_option(
			self::option( $site_id ),
			array(
				'reported' => $reported,
				'expected' => $expected,
				'changed'  => $changed ? 1 : 0,
				'at'       => $now,
			),
			false
		);

		$recent = is_array( $previous ) && isset( $previous['at'] ) && ( $now - (int) $previous['at'] ) < DAY_IN_SECONDS
			&& isset( $previous['reported'] ) && $previous['reported'] === $reported;
		if ( $recent || ! class_exists( 'RW_Audit' ) ) {
			return;
		}

		RW_Audit::log(
			'site_origin_mismatch',
			array(
				'managed_site_id' => $site_id,
				'reported'        => $reported,
				'expected'        => $expected,
				'connector_flag'  => $changed ? 1 : 0,
			)
		);
	}

	/**
	 * Admin label for a flagged site, or '' when none.
	 *
	 * @param int $site_id Site.
	 * @return string
	 */
	public static function admin_label( $site_id ) {
		$record = get_option( self::option( (int) $site_id ) );
		if ( ! is_array( $record ) || empty( $record['reported'] ) || ( time() - (int) $record['at'] ) > 7 * DAY_IN_SECONDS ) {
			return '';
		}

		return sprintf(
			'Address mismatch: heartbeat from %s (expected %s). Possible clone or move.',
			(string) $record['reported'],
			'' !== (string) $record['expected'] ? (string) $record['expected'] : 'unknown'
		);
	}
}
