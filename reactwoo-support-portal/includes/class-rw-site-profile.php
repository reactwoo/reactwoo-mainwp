<?php
/**
 * Stores each managed site's profile (Connect contract C1,
 * connect.site_profile/v1): versions, environment and capability states.
 *
 * The profile is fetched in the background after a heartbeat when the stored
 * copy is older than STALE seconds, never during the heartbeat request. Only
 * whitelisted fields are kept.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Profile {

	const HOOK     = 'rw_portal_refresh_profile';
	const STALE    = 43200;
	const RETRY    = 3600;
	const SCHEMA   = 'connect.site_profile/v1';
	const STATES   = array( 'enabled', 'unsupported', 'disabled_by_owner', 'disabled_origin_changed', 'available_not_enabled', 'not_entitled' );
	const ENVIRONS = array( 'production', 'staging', 'development', 'local', 'clone' );

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'refresh' ), 10, 1 );
	}

	/**
	 * @param int $site_id Site.
	 * @return string
	 */
	public static function option( $site_id ) {
		return 'rw_site_profile_' . (int) $site_id;
	}

	/**
	 * Stored record: profile (or unsupported), fetched_at, requested_at.
	 *
	 * @param int $site_id Site.
	 * @return array<string,mixed>
	 */
	public static function get( $site_id ) {
		$record = get_option( self::option( $site_id ) );

		return is_array( $record ) ? $record : array();
	}

	/**
	 * Store a profile record. With fenced writers on (dormant switch,
	 * decision RW-AUTH-2026-12-31-01 D1), a change to the advertised
	 * capabilities is an authority change: it goes through the shared
	 * deny-first protocol, or is not stored. Bookkeeping that leaves the
	 * capabilities unchanged (fetched_at, requested_at) is written normally.
	 *
	 * @param int                 $site_id Site.
	 * @param array<string,mixed> $record  Record.
	 * @return bool Whether it was stored.
	 */
	private static function store( $site_id, array $record ) {
		$name = self::option( $site_id );
		if ( class_exists( 'RW_Site_Authority' ) && RW_Site_Authority::fenced_writers() ) {
			$old = self::get( $site_id );
			$was = isset( $old['profile']['capabilities'] ) ? $old['profile']['capabilities'] : null;
			$now = isset( $record['profile']['capabilities'] ) ? $record['profile']['capabilities'] : null;
			if ( $was !== $now ) {
				return class_exists( 'RW_Authority_Publisher' ) && RW_Authority_Publisher::set_option( $name, $record );
			}
		}
		return (bool) update_option( $name, $record, false );
	}

	/**
	 * After a heartbeat: queue a background refresh if the profile is stale.
	 *
	 * @param int      $site_id Site.
	 * @param int|null $now Unix time.
	 * @return bool Whether a refresh was queued.
	 */
	public static function maybe_schedule( $site_id, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$record = self::get( $site_id );
		$fresh  = isset( $record['fetched_at'] ) && ( $now - (int) $record['fetched_at'] ) < self::STALE;
		$asked  = isset( $record['requested_at'] ) && ( $now - (int) $record['requested_at'] ) < self::RETRY;
		if ( $fresh || $asked || ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}

		$record['requested_at'] = $now;
		self::store( $site_id, $record );
		wp_schedule_single_event( $now + 30, self::HOOK, array( (int) $site_id ) );

		return true;
	}

	/**
	 * Fetch and store the profile (cron).
	 *
	 * @param int      $site_id Site.
	 * @param int|null $now Unix time.
	 * @return array<string,mixed>|WP_Error Stored record.
	 */
	public static function refresh( $site_id, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$site   = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( (int) $site_id ) : null;
		$secret = class_exists( 'RW_Tokens' ) ? RW_Tokens::get_site_secret( (int) $site_id ) : '';
		if ( ! $site || empty( $site->site_url ) || empty( $secret ) ) {
			return new WP_Error( 'rw_profile_unavailable', 'Site or connection key missing.' );
		}

		$result = new WP_Error( 'rw_connector_unreachable', 'The website could not be reached.' );
		foreach ( RW_WordPress_Client::connector_rest_roots( (string) $site->site_url ) as $root ) {
			$result = RW_WordPress_Client::signed_connector_request( $root, '/reactwoo-connector/v2/profile', 'GET', '', (int) $site_id, (string) $secret, 20 );
			if ( ! is_wp_error( $result ) ) {
				break;
			}
			$data = $result->get_error_data();
			if ( ! ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) && 'rw_wp_request_failed' !== $result->get_error_code() ) {
				break;
			}
		}

		$record = self::get( $site_id );
		unset( $record['requested_at'] );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
				// Connector older than 0.5.20: no profile route. Ask again later.
				$record = array( 'unsupported' => true, 'fetched_at' => $now );
				self::store( $site_id, $record );
			} else {
				self::store( $site_id, $record );
			}
			return $result;
		}

		$profile = self::sanitize( is_array( $result ) ? $result : array() );
		if ( null === $profile ) {
			self::store( $site_id, $record );
			return new WP_Error( 'rw_profile_invalid', 'The website answered with an unexpected profile.' );
		}

		$record = array(
			'profile'    => $profile,
			'fetched_at' => $now,
		);
		self::store( $site_id, $record );

		/**
		 * Fires after a fresh profile is stored (P2-08 reconciles it).
		 *
		 * @param int $site_id Portal site.
		 */
		do_action( 'rw_site_profile_refreshed', (int) $site_id );

		return $record;
	}

	/**
	 * Keep only the contract fields, typed and bounded. Returns null when the
	 * answer is not a connect.site_profile/v1 document.
	 *
	 * @param array<string,mixed> $raw Connector answer.
	 * @return array<string,mixed>|null
	 */
	public static function sanitize( array $raw ) {
		if ( ! isset( $raw['schema'] ) || self::SCHEMA !== $raw['schema'] ) {
			return null;
		}

		$str  = static function ( $value, $max = 64 ) {
			return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, $max ) : '';
		};
		$flag = static function ( $value ) {
			return true === $value || 1 === $value || '1' === $value;
		};
		$sub  = static function ( $value ) {
			return is_array( $value ) ? $value : array();
		};

		$builder     = $sub( isset( $raw['builder'] ) ? $raw['builder'] : null );
		$woo         = $sub( isset( $raw['woocommerce'] ) ? $raw['woocommerce'] : null );
		$maintenance = $sub( isset( $raw['maintenance'] ) ? $raw['maintenance'] : null );
		$environment = isset( $raw['environment'] ) ? $str( $raw['environment'], 16 ) : '';

		$capabilities = array();
		foreach ( $sub( isset( $raw['capabilities'] ) ? $raw['capabilities'] : null ) as $cap ) {
			if ( ! is_array( $cap ) || ! isset( $cap['id'], $cap['state'] ) || ! preg_match( '/^[a-z][a-z0-9_.]{1,47}$/', (string) $cap['id'] ) ) {
				continue;
			}
			$state = (string) $cap['state'];
			$capabilities[] = array(
				'id'      => (string) $cap['id'],
				'version' => isset( $cap['version'] ) ? max( 0, (int) $cap['version'] ) : 0,
				'state'   => in_array( $state, self::STATES, true ) ? $state : 'unsupported',
			);
			if ( count( $capabilities ) >= 64 ) {
				break;
			}
		}

		return array(
			'schema'            => self::SCHEMA,
			'connector_version' => isset( $raw['connector_version'] ) ? $str( $raw['connector_version'], 16 ) : '',
			'origin'            => isset( $raw['origin'] ) ? esc_url_raw( (string) $raw['origin'] ) : '',
			'environment'       => in_array( $environment, self::ENVIRONS, true ) ? $environment : 'production',
			'wp_version'        => isset( $raw['wp_version'] ) ? $str( $raw['wp_version'], 16 ) : '',
			'php_version'       => isset( $raw['php_version'] ) ? $str( $raw['php_version'], 16 ) : '',
			'multisite'         => isset( $raw['multisite'] ) && $flag( $raw['multisite'] ),
			'builder'           => array(
				'elementor'     => isset( $builder['elementor'] ) ? $str( $builder['elementor'], 16 ) : '',
				'elementor_pro' => isset( $builder['elementor_pro'] ) ? $str( $builder['elementor_pro'], 16 ) : '',
				'atomic'        => isset( $builder['atomic'] ) ? $str( $builder['atomic'], 16 ) : '',
				'atomic_pro'    => isset( $builder['atomic_pro'] ) ? $str( $builder['atomic_pro'], 16 ) : '',
			),
			'woocommerce'       => array(
				'version' => isset( $woo['version'] ) ? $str( $woo['version'], 16 ) : '',
				'hpos'    => isset( $woo['hpos'] ) && $flag( $woo['hpos'] ),
			),
			'maintenance'       => array(
				'child_active'   => isset( $maintenance['child_active'] ) && $flag( $maintenance['child_active'] ),
				'child_version'  => isset( $maintenance['child_version'] ) ? $str( $maintenance['child_version'], 16 ) : '',
				'reports_active' => isset( $maintenance['reports_active'] ) && $flag( $maintenance['reports_active'] ),
			),
			'capabilities'      => $capabilities,
			'generated_at'      => isset( $raw['generated_at'] ) ? $str( $raw['generated_at'], 32 ) : '',
		);
	}

	/**
	 * State of one capability, or '' if unknown.
	 *
	 * @param int    $site_id Site.
	 * @param string $id Capability id.
	 * @return string
	 */
	public static function capability_state( $site_id, $id ) {
		$record = self::get( $site_id );
		if ( empty( $record['profile']['capabilities'] ) ) {
			return '';
		}
		foreach ( $record['profile']['capabilities'] as $cap ) {
			if ( $id === $cap['id'] ) {
				return (string) $cap['state'];
			}
		}

		return '';
	}

	/**
	 * One line for the admin table.
	 *
	 * @param int $site_id Site.
	 * @return string
	 */
	public static function summary( $site_id ) {
		$record = self::get( $site_id );
		if ( ! empty( $record['unsupported'] ) ) {
			return 'Profile: connector too old to report one.';
		}
		if ( empty( $record['profile'] ) ) {
			return '';
		}
		$p     = $record['profile'];
		$parts = array();
		if ( '' !== $p['wp_version'] ) {
			$parts[] = 'WP ' . $p['wp_version'];
		}
		if ( '' !== $p['php_version'] ) {
			$parts[] = 'PHP ' . $p['php_version'];
		}
		if ( '' !== $p['woocommerce']['version'] ) {
			$parts[] = 'WooCommerce ' . $p['woocommerce']['version'] . ( $p['woocommerce']['hpos'] ? ' (HPOS)' : '' );
		}
		if ( '' !== $p['builder']['elementor'] ) {
			$parts[] = 'Elementor ' . $p['builder']['elementor'];
		}
		if ( '' !== $p['builder']['atomic'] ) {
			$parts[] = 'Atomic ' . $p['builder']['atomic'];
		}
		if ( 'production' !== $p['environment'] ) {
			$parts[] = $p['environment'];
		}
		$enabled = 0;
		foreach ( $p['capabilities'] as $cap ) {
			$enabled += 'enabled' === $cap['state'] ? 1 : 0;
		}
		$parts[] = $enabled . '/' . count( $p['capabilities'] ) . ' actions available';

		return implode( ' · ', $parts );
	}
}
