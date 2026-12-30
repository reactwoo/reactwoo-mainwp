<?php
/**
 * What a managed site's plan allows right now (Connect contract C2,
 * connect.entitlement/v1), for the maintenance hub's gateway.
 *
 * Served on GET /reactwoo/v1/hub/sites/{id}/entitlement, signed by the hub
 * with the shared hub secret. Read-only and short-lived: the gateway caches
 * it until valid_until at most and refuses remote writes without it.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Entitlement {

	const SCHEMA = 'connect.entitlement/v1';
	const TTL    = 3600;

	/**
	 * @param WP_REST_Request $request Hub-signed request.
	 * @return array|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$site = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( absint( $request->get_param( 'id' ) ) ) : null;
		if ( ! $site ) {
			return new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
		}

		return self::wire( self::build( $site, self::subscription( (int) $site->subscription_id ) ) );
	}

	/**
	 * JSON-ready form: maps stay JSON objects even when empty (PHP would send
	 * an empty array as []), as connect.entitlement/v1 requires.
	 *
	 * @param array<string,mixed> $entitlement From build().
	 * @return array<string,mixed>
	 */
	public static function wire( array $entitlement ) {
		foreach ( array( 'capabilities', 'allowances' ) as $key ) {
			if ( isset( $entitlement[ $key ] ) && is_array( $entitlement[ $key ] ) && array() === $entitlement[ $key ] ) {
				$entitlement[ $key ] = new stdClass();
			}
		}

		return $entitlement;
	}

	/**
	 * @param object      $site Managed site.
	 * @param object|null $subscription Woo subscription, when available.
	 * @param int|null    $now Unix time.
	 * @return array<string,mixed>
	 */
	public static function build( $site, $subscription, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$site_id = (int) $site->id;

		$plan = array( 'plan_key' => 'none', 'is_maintenance' => false );
		if ( $subscription && class_exists( 'RW_Maintenance_Entitlements' ) ) {
			$resolved = RW_Maintenance_Entitlements::resolve( $subscription );
			if ( is_array( $resolved ) ) {
				$plan = $resolved;
			}
		}
		$status = $subscription && method_exists( $subscription, 'get_status' ) ? (string) $subscription->get_status() : '';

		$paused       = class_exists( 'RW_Portal_Settings' ) && RW_Portal_Settings::remote_actions_paused();
		$capabilities = array();
		$profile      = class_exists( 'RW_Site_Profile' ) ? RW_Site_Profile::get( $site_id ) : array();
		if ( ! empty( $profile['profile']['capabilities'] ) ) {
			foreach ( $profile['profile']['capabilities'] as $cap ) {
				$capabilities[ (string) $cap['id'] ] = (string) $cap['state'];
			}
		}

		$reasons = array();
		if ( empty( $plan['is_maintenance'] ) ) {
			$reasons[] = 'no_maintenance_plan';
		}
		if ( ! in_array( $status, array( 'active', 'pending-cancel' ), true ) ) {
			$reasons[] = 'subscription_not_active';
		}
		if ( ! isset( $site->status ) || 'connected' !== (string) $site->status ) {
			$reasons[] = 'site_not_connected';
		}
		if ( $paused ) {
			$reasons[] = 'remote_actions_paused';
		}
		if ( array() === $capabilities ) {
			$reasons[] = 'no_site_profile';
		}

		return array(
			'schema'              => self::SCHEMA,
			'tenant_id'           => (int) $site->user_id,
			'site_id'             => $site_id,
			'subscription_id'     => (int) $site->subscription_id,
			'maintenance_plan'    => (string) $plan['plan_key'],
			'subscription_status' => $status,
			'site_state'          => isset( $site->status ) ? (string) $site->status : '',
			'site_url'            => isset( $site->site_url ) ? (string) $site->site_url : '',
			'remote_actions_paused' => $paused,
			'allowances'          => array( 'support_minutes' => self::support_minutes( $site, $now ) ),
			'capabilities'        => $capabilities,
			'plugin_entitlements' => array(),
			'writes_allowed'      => array() === $reasons,
			'reasons'             => $reasons,
			'valid_until'         => gmdate( 'c', $now + self::TTL ),
		);
	}

	/**
	 * Minutes usable on this site, without the admin screen's side effects.
	 *
	 * @param object $site Managed site.
	 * @param int    $now Unix time.
	 * @return array<string,int>
	 */
	public static function support_minutes( $site, $now ) {
		$out = array( 'included' => 0, 'purchased' => 0 );
		if ( ! class_exists( 'RW_Support_Ledger' ) || ! class_exists( 'RW_Support_Balance' ) || (int) $site->subscription_id <= 0 ) {
			return $out;
		}

		$mysql    = gmdate( 'Y-m-d H:i:s', (int) $now );
		$balances = RW_Support_Ledger::balances( (int) $site->subscription_id, $mysql );
		$rows     = $balances['rows'];
		$user_rows = (int) $site->user_id > 0 ? RW_Support_Ledger::rows_for_user( (int) $site->user_id ) : array();
		if ( ! empty( $user_rows ) ) {
			$rows = $user_rows;
		}

		$host           = class_exists( 'RW_Support_Sites' ) ? RW_Support_Sites::host_key( isset( $site->site_url ) ? (string) $site->site_url : '' ) : '';
		$plan_host      = '';
		$hold_plan_host = '';
		$subscription = self::subscription( (int) $site->subscription_id );
		if ( $subscription && class_exists( 'RW_Support_Sites' ) ) {
			$plan           = RW_Support_Sites::plan_site( $subscription );
			$hold_plan_host = (string) $plan['host'];
			$plan_host      = '' !== $host ? $hold_plan_host : '';
		}
		$included_here = '' === $plan_host || ( '' !== $host && RW_Support_Sites::hosts_match( $host, $plan_host ) );

		$out['included']  = $included_here ? max( 0, (int) $balances['included'] ) : 0;
		$out['purchased'] = '' !== $host ? max( 0, (int) RW_Support_Balance::purchased_remainder_for_host( $rows, $mysql, $host ) ) : max( 0, (int) $balances['purchased'] );
		// N5-2: minutes held by reservations and pending settlements are not available.
		if ( class_exists( 'RW_Support_Reservations' ) ) {
			$held             = RW_Support_Reservations::view_holds( (int) $site->user_id, (int) $site->subscription_id, $host, $hold_plan_host, $mysql );
			$out['included']  = max( 0, $out['included'] - ( $included_here ? $held['included'] : 0 ) );
			$out['purchased'] = max( 0, $out['purchased'] - $held['purchased'] );
		}

		return $out;
	}

	/**
	 * @param int $subscription_id Subscription.
	 * @return object|null
	 */
	private static function subscription( $subscription_id ) {
		if ( $subscription_id <= 0 || ! function_exists( 'wcs_get_subscription' ) ) {
			return null;
		}
		$subscription = wcs_get_subscription( $subscription_id );

		return is_object( $subscription ) ? $subscription : null;
	}
}
