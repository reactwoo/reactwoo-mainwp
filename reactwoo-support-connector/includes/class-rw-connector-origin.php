<?php
/**
 * Detects a connected site whose address has changed: a clone, a staging
 * copy or a migration that carried the connection with it.
 *
 * The address is recorded at enrolment (or, for sites connected before this
 * check existed, on first use). While the current address differs, signed
 * requests that would change the site are refused; status reads still work
 * and heartbeats report the change so the portal can flag it.
 *
 * Keep normalise() identical to RW_Site_Origin::normalise() in the portal.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Origin {

	const OPTION     = 'rw_connector_enrolled_origin';
	const READ_ROUTES = array( '/reactwoo-connector/v2/status', '/reactwoo-connector/v2/snapshot-status', '/reactwoo-connector/v1/status', '/reactwoo-connector/v2/profile', '/reactwoo-connector/v2/diagnostics' );

	/**
	 * host[:port][/path], lower case, without scheme or a leading "www.".
	 * http/https and www differences are not treated as a move.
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
	 * @return string
	 */
	public static function current() {
		return self::normalise( function_exists( 'home_url' ) ? home_url() : '' );
	}

	/**
	 * The address recorded when the site was connected. Sites connected
	 * before this check existed record their address the first time.
	 *
	 * @return string
	 */
	public static function enrolled() {
		$enrolled = (string) get_option( self::OPTION, '' );
		if ( '' === $enrolled && (int) get_option( 'rw_connector_site_id' ) > 0 ) {
			$enrolled = self::current();
			if ( '' !== $enrolled ) {
				update_option( self::OPTION, $enrolled, false );
			}
		}

		return $enrolled;
	}

	/**
	 * @return void
	 */
	public static function record() {
		$current = self::current();
		if ( '' !== $current ) {
			update_option( self::OPTION, $current, false );
		}
	}

	/**
	 * @return bool
	 */
	public static function changed() {
		$enrolled = self::enrolled();
		$current  = self::current();

		return '' !== $enrolled && '' !== $current && $enrolled !== $current;
	}

	/**
	 * Refuse requests that would change a site whose address has changed.
	 *
	 * @param string $route REST route.
	 * @return true|WP_Error
	 */
	public static function guard( $route ) {
		if ( ! self::changed() || in_array( '/' . ltrim( (string) $route, '/' ), self::READ_ROUTES, true ) ) {
			return true;
		}

		return new WP_Error(
			'rw_connector_origin_changed',
			'This website address has changed since it was connected to ReactWoo, so remote actions are refused. Reconnect it from the ReactWoo account; if this is a copy, disconnect it here.',
			array( 'status' => 409 )
		);
	}
}
