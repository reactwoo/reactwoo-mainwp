<?php
/**
 * Connection-secret lifecycle for a managed site: current, pending and
 * previous keys, and rotation through the connector.
 *
 * Rotation is safe against lost responses. The new key is kept as "pending"
 * until the connector confirms it. If the confirmation is lost, the pending
 * key is still accepted, and the first request signed with it promotes it.
 * After a rotation the old key stays valid for GRACE seconds.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Secrets {

	const GRACE = 900;

	/**
	 * @param int    $site_id Site.
	 * @param string $slot current|pending|previous|previous_until.
	 * @return string Option name.
	 */
	public static function option( $site_id, $slot ) {
		$base = 'rw_site_secret_' . (int) $site_id;

		return 'current' === $slot ? $base : $base . '_' . $slot;
	}

	/**
	 * Secrets that may sign a request from the site, keyed by slot.
	 *
	 * @param int $site_id Site.
	 * @return array<string,string>
	 */
	public static function candidates( $site_id ) {
		$out     = array();
		$current = self::current( $site_id );
		if ( '' !== $current ) {
			$out['current'] = $current;
		}

		$pending = self::read( $site_id, 'pending' );
		if ( '' !== $pending && ! in_array( $pending, $out, true ) ) {
			$out['pending'] = $pending;
		}

		if ( (int) get_option( self::option( $site_id, 'previous_until' ), 0 ) > time() ) {
			$previous = self::read( $site_id, 'previous' );
			if ( '' !== $previous && ! in_array( $previous, $out, true ) ) {
				$out['previous'] = $previous;
			}
		}

		return $out;
	}

	/**
	 * Make the pending secret current; keep the old one for GRACE seconds.
	 *
	 * @param int $site_id Site.
	 * @return bool
	 */
	public static function promote_pending( $site_id ) {
		$pending = self::read( $site_id, 'pending' );
		if ( '' === $pending ) {
			return false;
		}

		$current = self::current( $site_id );
		if ( '' !== $current && $current !== $pending ) {
			RW_Portal_Secret_Box::store( self::option( $site_id, 'previous' ), $current );
			update_option( self::option( $site_id, 'previous_until' ), time() + self::GRACE, false );
		}
		RW_Portal_Secret_Box::store( self::option( $site_id, 'current' ), $pending );
		delete_option( self::option( $site_id, 'pending' ) );

		return true;
	}

	/**
	 * Remove every key for a site. It has to reconnect afterwards.
	 *
	 * @param int $site_id Site.
	 * @return void
	 */
	public static function revoke_all( $site_id ) {
		foreach ( array( 'current', 'pending', 'previous', 'previous_until' ) as $slot ) {
			delete_option( self::option( $site_id, $slot ) );
		}
	}

	/**
	 * Rotate a site's connection secret.
	 *
	 * @param object $site Managed site (id, site_url).
	 * @return true|WP_Error
	 */
	public static function rotate( $site ) {
		if ( ! $site || empty( $site->id ) ) {
			return new WP_Error( 'rw_rotation_site', 'Site not found.', array( 'status' => 404 ) );
		}
		$site_id = (int) $site->id;
		$current = self::current( $site_id );
		if ( '' === $current ) {
			return new WP_Error( 'rw_connector_secret_missing', 'This website has no readable connection key. It has to reconnect.', array( 'status' => 409 ) );
		}

		// Reuse an unconfirmed pending key so a retry repeats the same rotation.
		$new = self::read( $site_id, 'pending' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $new ) ) {
			$new = bin2hex( random_bytes( 32 ) );
			RW_Portal_Secret_Box::store( self::option( $site_id, 'pending' ), $new );
		}

		$result = RW_WordPress_Client::connector_command(
			(string) $site->site_url,
			'/reactwoo-connector/v2/rotate-secret',
			(string) wp_json_encode( array( 'new_secret' => $new ) ),
			$site_id,
			$current,
			30
		);

		if ( is_array( $result ) && ! empty( $result['rotated'] ) && isset( $result['fingerprint'] ) && hash_equals( self::fingerprint( $new ), (string) $result['fingerprint'] ) ) {
			self::promote_pending( $site_id );
			self::audit( 'site_secret_rotated', $site_id );
			return true;
		}

		$status  = is_wp_error( $result ) ? (int) self::error_status( $result ) : 0;
		$refused = is_wp_error( $result ) && ( ( $status >= 400 && $status < 500 ) || 'rw_remote_actions_paused' === $result->get_error_code() );
		if ( $refused ) {
			// A clear refusal (old connector, bad key, owner switched access off,
			// actions paused): the site never took the key, so drop it.
			delete_option( self::option( $site_id, 'pending' ) );
			self::audit( 'site_secret_rotation_refused', $site_id, $result->get_error_code() );
			return $result;
		}

		self::audit( 'site_secret_rotation_unconfirmed', $site_id, is_wp_error( $result ) ? $result->get_error_code() : 'bad_response' );

		return new WP_Error(
			'rw_rotation_unconfirmed',
			'The website did not confirm the new key. Both keys stay valid; the new one takes over as soon as the website uses it, or retry the rotation.',
			array( 'status' => 502 )
		);
	}

	/**
	 * Same fingerprint as RW_Connector_Rotation::fingerprint().
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function fingerprint( $secret ) {
		return substr( hash( 'sha256', 'rw-rotation|' . (string) $secret ), 0, 16 );
	}

	/**
	 * The current key: the same option RW_Tokens::get_site_secret() reads.
	 *
	 * @param int $site_id Site.
	 * @return string
	 */
	private static function current( $site_id ) {
		$value = self::read( $site_id, 'current' );
		if ( '' === $value ) {
			$fallback = RW_Tokens::get_site_secret( (int) $site_id );
			$value    = is_string( $fallback ) ? $fallback : '';
		}

		return $value;
	}

	/**
	 * @param int    $site_id Site.
	 * @param string $slot Slot.
	 * @return string
	 */
	private static function read( $site_id, $slot ) {
		$opened = RW_Portal_Secret_Box::read( self::option( $site_id, $slot ) );

		return 'unreadable' === $opened['state'] ? '' : (string) $opened['value'];
	}

	/**
	 * @param WP_Error $error Error.
	 * @return int
	 */
	private static function error_status( $error ) {
		$data = $error->get_error_data();

		return ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;
	}

	/**
	 * @param string $event Event.
	 * @param int    $site_id Site.
	 * @param string $reason Optional reason code.
	 * @return void
	 */
	private static function audit( $event, $site_id, $reason = '' ) {
		if ( ! class_exists( 'RW_Audit' ) ) {
			return;
		}
		$context = array(
			'managed_site_id' => (int) $site_id,
			'user_id'         => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		);
		if ( '' !== $reason ) {
			$context['reason'] = sanitize_key( (string) $reason );
		}
		RW_Audit::log( $event, $context );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	/**
	 * Rotate a managed site's connection key.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Managed site ID (Tools > Managed Sites).
	 *
	 * ## EXAMPLES
	 *
	 *     wp rw-portal rotate-key 12
	 */
	WP_CLI::add_command(
		'rw-portal rotate-key',
		static function ( $args ) {
			$site   = RW_Sites::get_site( absint( $args[0] ) );
			$result = RW_Site_Secrets::rotate( $site );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
			}
			WP_CLI::success( 'Connection key rotated for site ' . absint( $args[0] ) . '.' );
		}
	);
}
