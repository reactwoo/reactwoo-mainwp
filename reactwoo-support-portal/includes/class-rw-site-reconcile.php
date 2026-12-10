<?php
/**
 * Reconciliation: what the site says about itself (Connect profile, C1)
 * against what the maintenance hub's read model says (ReactWoo Connect P2-08).
 *
 * Runs after each profile refresh. A difference must be seen on two checks in
 * a row before it counts, because the two sources are read at different
 * times (an update between them is not a fault). Confirmed differences and
 * their clearing are written to the audit log. Nothing is changed on either
 * side.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Reconcile {

	const OPTION_PREFIX = 'rw_site_reconcile_';

	public static function register() {
		add_action( 'rw_site_profile_refreshed', array( __CLASS__, 'on_refresh' ), 10, 1 );
	}

	/**
	 * Action entry point (actions return nothing).
	 *
	 * @param int $site_id Portal site.
	 * @return void
	 */
	public static function on_refresh( $site_id ) {
		self::run( $site_id );
	}

	/**
	 * @param int $site_id Portal site.
	 * @return string
	 */
	public static function option( $site_id ) {
		return self::OPTION_PREFIX . (int) $site_id;
	}

	/**
	 * Compare the two sources. Pure: no storage, no clock.
	 *
	 * Only compares what both sides can vouch for: the profile must exist and
	 * the read model must be fresh, except for the checks about the hub
	 * having no usable record at all.
	 *
	 * @param array<string,mixed>      $profile    connect.site_profile/v1.
	 * @param array<string,mixed>|null $read_model maint.read-model/v1, or null.
	 * @return array<string,array{profile:mixed,hub:mixed}> Differences keyed by check.
	 */
	public static function compare( array $profile, $read_model ) {
		$diff        = array();
		$maintenance = isset( $profile['maintenance'] ) && is_array( $profile['maintenance'] ) ? $profile['maintenance'] : array();
		$child_on    = ! empty( $maintenance['child_active'] );

		if ( ! is_array( $read_model ) || ! isset( $read_model['freshness'] ) ) {
			if ( $child_on ) {
				$diff['hub_missing'] = array( 'profile' => 'child active', 'hub' => 'no record' );
			}
			return $diff;
		}

		if ( 'unknown' === $read_model['freshness'] ) {
			if ( $child_on ) {
				$diff['hub_not_syncing'] = array( 'profile' => 'child active', 'hub' => 'unknown' );
			}
			return $diff;
		}

		if ( ! $child_on ) {
			$diff['child_inactive'] = array( 'profile' => 'child inactive', 'hub' => (string) $read_model['freshness'] );
		}

		if ( 'fresh' !== $read_model['freshness'] ) {
			return $diff;
		}

		$versions = isset( $read_model['versions'] ) && is_array( $read_model['versions'] ) ? $read_model['versions'] : array();
		$pairs    = array(
			'wordpress_version' => array( isset( $profile['wp_version'] ) ? $profile['wp_version'] : null, isset( $versions['wordpress'] ) ? $versions['wordpress'] : null, 3 ),
			'php_version'       => array( isset( $profile['php_version'] ) ? $profile['php_version'] : null, isset( $versions['php'] ) ? $versions['php'] : null, 2 ),
			'child_version'     => array( isset( $maintenance['child_version'] ) ? $maintenance['child_version'] : null, isset( $versions['child'] ) ? $versions['child'] : null, 3 ),
		);
		foreach ( $pairs as $key => $pair ) {
			$a = self::version_prefix( $pair[0], $pair[2] );
			$b = self::version_prefix( $pair[1], $pair[2] );
			if ( null !== $a && null !== $b && $a !== $b ) {
				$diff[ $key ] = array( 'profile' => (string) $pair[0], 'hub' => (string) $pair[1] );
			}
		}

		return $diff;
	}

	/**
	 * After a profile refresh: compare, confirm on the second sighting, audit.
	 *
	 * @param int                      $site_id    Portal site.
	 * @param array<string,mixed>|null $read_model Read model, or null to fetch it.
	 * @param int|null                 $now        Time.
	 * @return array{confirmed:array<int,string>,pending:array<int,string>}|null
	 */
	public static function run( $site_id, $read_model = null, $now = null ) {
		$site_id = (int) $site_id;
		$now     = null === $now ? time() : (int) $now;
		$record  = class_exists( 'RW_Site_Profile' ) ? RW_Site_Profile::get( $site_id ) : array();
		$profile = isset( $record['profile'] ) && is_array( $record['profile'] ) ? $record['profile'] : null;
		$site    = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( $site_id ) : null;
		if ( null === $profile || ! $site || ( isset( $site->status ) && in_array( (string) $site->status, array( 'disconnected', 'suspended' ), true ) ) ) {
			return null;
		}

		if ( null === $read_model ) {
			$status     = class_exists( 'RW_Portal_Maintenance_Status' ) ? RW_Portal_Maintenance_Status::for_site( $site ) : array();
			if ( array() === $status ) {
				return null; // Hub unreachable: nothing to compare, nothing to conclude.
			}
			$read_model = isset( $status['read_model'] ) && is_array( $status['read_model'] ) ? $status['read_model'] : null;
		}

		$diff     = self::compare( $profile, $read_model );
		$state    = get_option( self::option( $site_id ) );
		$state    = is_array( $state ) ? $state : array();
		$was_seen = isset( $state['seen'] ) && is_array( $state['seen'] ) ? $state['seen'] : array();
		$was_conf = isset( $state['confirmed'] ) && is_array( $state['confirmed'] ) ? $state['confirmed'] : array();

		$confirmed = array();
		foreach ( $diff as $key => $values ) {
			if ( isset( $was_seen[ $key ] ) || in_array( $key, $was_conf, true ) ) {
				$confirmed[] = $key;
				if ( ! in_array( $key, $was_conf, true ) ) {
					self::audit( 'reconcile_mismatch', $site, array( 'check' => $key, 'profile' => $values['profile'], 'hub' => $values['hub'] ) );
				}
			}
		}
		foreach ( $was_conf as $key ) {
			if ( ! isset( $diff[ $key ] ) ) {
				self::audit( 'reconcile_cleared', $site, array( 'check' => $key ) );
			}
		}

		$seen = array();
		foreach ( array_keys( $diff ) as $key ) {
			$seen[ $key ] = isset( $was_seen[ $key ] ) ? $was_seen[ $key ] : $now;
		}
		update_option(
			self::option( $site_id ),
			array(
				'seen'       => $seen,
				'confirmed'  => $confirmed,
				'checked_at' => $now,
			),
			false
		);

		return array(
			'confirmed' => $confirmed,
			'pending'   => array_values( array_diff( array_keys( $diff ), $confirmed ) ),
		);
	}

	/**
	 * @param mixed $version Version.
	 * @param int   $parts   How many parts to compare.
	 * @return string|null
	 */
	private static function version_prefix( $version, $parts ) {
		if ( ! is_string( $version ) || 1 !== preg_match( '/^\d+(\.\d+)*/', trim( $version ), $m ) ) {
			return null;
		}
		$bits = explode( '.', $m[0] );
		while ( count( $bits ) < $parts ) {
			$bits[] = '0';
		}

		return implode( '.', array_slice( $bits, 0, $parts ) );
	}

	/**
	 * @param string              $event Event.
	 * @param mixed               $site  Site.
	 * @param array<string,mixed> $extra Extra.
	 * @return void
	 */
	private static function audit( $event, $site, array $extra ) {
		if ( ! class_exists( 'RW_Audit' ) ) {
			return;
		}
		RW_Audit::log(
			$event,
			array_merge(
				array(
					'managed_site_id' => isset( $site->id ) ? (int) $site->id : 0,
					'user_id'         => isset( $site->user_id ) ? (int) $site->user_id : 0,
				),
				$extra
			)
		);
	}
}
