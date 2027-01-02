<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Portal_Identity_Sync {
	public static function register() {
		add_action( 'profile_update', array( __CLASS__, 'handle_profile_update' ), 10, 2 );
		add_action( 'woocommerce_customer_save_address', array( __CLASS__, 'handle_address_update' ), 10, 2 );
		add_action( 'woocommerce_update_customer', array( __CLASS__, 'handle_customer_save' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_user_meta', array( __CLASS__, 'handle_checkout_update' ), 10, 2 );
		add_action( 'woocommerce_subscription_owner_changed', array( __CLASS__, 'handle_subscription_owner_change' ), 10, 3 );
		add_action( 'woocommerce_subscription_ownership_changed', array( __CLASS__, 'handle_subscription_owner_change' ), 10, 3 );
	}

	public static function handle_profile_update( $user_id ) {
		self::sync_user_sites( $user_id, 'profile_update' );
	}

	/**
	 * WooCommerce customer save. The first argument is the user id.
	 *
	 * @param int|object $user_id Customer id, or a customer object.
	 */
	public static function handle_customer_save( $user_id ) {
		if ( is_object( $user_id ) && method_exists( $user_id, 'get_id' ) ) {
			$user_id = $user_id->get_id();
		}

		self::sync_user_sites( $user_id, 'woocommerce_update_customer' );
	}

	public static function handle_address_update( $user_id, $load_address ) {
		if ( 'billing' !== $load_address ) {
			return;
		}

		self::sync_user_sites( $user_id, 'billing_update' );
	}

	public static function handle_checkout_update( $user_id ) {
		self::sync_user_sites( $user_id, 'checkout_update' );
	}

	public static function handle_subscription_owner_change( $subscription, $new_user_id = 0, $old_user_id = 0 ) {
		$subscription_id = 0;
		if ( is_object( $subscription ) && method_exists( $subscription, 'get_id' ) ) {
			$subscription_id = (int) $subscription->get_id();
		} else {
			$subscription_id = absint( $subscription );
		}

		if ( ! $subscription_id ) {
			return;
		}

		$new_user_id = absint( $new_user_id );
		if ( ! $new_user_id && is_object( $subscription ) && method_exists( $subscription, 'get_user_id' ) ) {
			$new_user_id = (int) $subscription->get_user_id();
		}

		if ( ! $new_user_id ) {
			return;
		}

		if ( class_exists( 'RW_Portal_Reports' ) ) {
			foreach ( (array) RW_Sites::get_sites_by_subscription( $subscription_id ) as $site ) {
				if ( (int) $site->user_id !== $new_user_id ) {
					RW_Portal_Reports::record_owners( $site );
				}
			}
		}

		RW_Sites::update_user_by_subscription( $subscription_id, $new_user_id );

		$sites = RW_Sites::get_sites_by_subscription( $subscription_id );
		self::sync_sites( $sites, $new_user_id, 'subscription_owner_change', $subscription_id );

		RW_Audit::log(
			'subscription_owner_changed',
			array(
				'subscription_id' => $subscription_id,
				'user_id'         => $new_user_id,
				'previous_user_id' => absint( $old_user_id ),
			)
		);
	}

	private static function sync_user_sites( $user_id, $trigger ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return;
		}

		// A site whose subscription names another customer is not this user's
		// to update. The hub updates all of a customer's sites at once, so it
		// is not told while any of them is in doubt.
		$sites = array();
		$held  = false;
		foreach ( (array) RW_Sites::get_sites_by_user( $user_id ) as $site ) {
			if ( RW_Site_Customer::current( $site ) === $user_id ) {
				$sites[] = $site;
			} elseif ( ! isset( $site->status ) || 'disconnected' !== $site->status ) {
				RW_Site_Customer::flag( $site, 'profile_sync' );
				$held = true;
			}
		}
		self::sync_sites( $sites, $user_id, $trigger, 0, ! $held );
	}

	private static function sync_sites( $sites, $user_id, $trigger, $subscription_id = 0, $tell_hub = true ) {
		if ( empty( $sites ) ) {
			return;
		}

		$identity     = RW_Identity::from_user( $user_id );
		$updated      = 0;
		$maint_failed = 0;
		$relink       = ( 'subscription_owner_change' === $trigger );

		foreach ( $sites as $site ) {
			// A new customer never keeps the previous one's report address.
			$report_email = $relink ? $identity['report_email'] : self::resolve_report_email( $site, $identity );

			RW_Sites::update_identity(
				(int) $site->id,
				array(
					'client_name'    => $identity['client_name'],
					'client_email'   => $identity['client_email'],
					'client_company' => $identity['client_company'],
					'client_phone'   => $identity['client_phone'],
					'client_locale'  => $identity['client_locale'],
					'report_email'   => $report_email,
					'report_enabled' => (int) $site->report_enabled,
				)
			);

			$updated++;

			if ( ! $relink ) {
				continue;
			}

			$refreshed = RW_Sites::get_site( (int) $site->id );
			if ( $refreshed ) {
				$maint_result = RW_Maint_Client::enroll_site( $refreshed );
				if ( is_wp_error( $maint_result ) ) {
					$maint_failed++;
					RW_Audit::log(
						'maint_sync_failed',
						array(
							'user_id'         => $user_id,
							'subscription_id' => (int) $site->subscription_id,
							'managed_site_id' => (int) $site->id,
							'error'           => $maint_result->get_error_message(),
						)
					);
				}
			}
		}

		if ( ! $relink && $tell_hub ) {
			$maint_result = RW_Maint_Client::update_client( $user_id, $identity );
			if ( is_wp_error( $maint_result ) ) {
				$maint_failed++;
				RW_Audit::log(
					'maint_sync_failed',
					array(
						'user_id'         => $user_id,
						'subscription_id' => $subscription_id ? (int) $subscription_id : null,
						'error'           => $maint_result->get_error_message(),
					)
				);
			}
		}

		RW_Audit::log(
			'client_sync_auto',
			array(
				'user_id'         => $user_id,
				'subscription_id' => $subscription_id ? (int) $subscription_id : null,
				'trigger'         => sanitize_text_field( $trigger ),
				'updated_sites'   => $updated,
				'maint_failed'    => $maint_failed,
			)
		);
	}

	private static function resolve_report_email( $site, array $identity ) {
		if ( ! empty( $site->report_email ) && $site->report_email !== $site->client_email && RW_Site_Customer::contact_is_theirs( $site ) ) {
			return $site->report_email;
		}

		return $identity['report_email'];
	}
}
