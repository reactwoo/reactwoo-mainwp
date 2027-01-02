<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connection_Orchestrator {
	const CONNECTOR_PLUGIN = 'reactwoo-support-connector/reactwoo-support-connector.php';
	const EXPIRE_HOOK      = 'rw_portal_expire_credential';
	const COMPONENT_POLL_SECONDS = 30;

	public static function register() {
		// WooCommerce Subscriptions registers shop_subscription on init.
		// Priority 1 runs before that, and wcs_get_subscription() then returns false.
		add_action( 'wp_loaded', array( __CLASS__, 'handle_return' ) );
		add_action( self::EXPIRE_HOOK, array( __CLASS__, 'expire_credential' ) );
	}

	public static function start( $user_id, $subscription_id, $site_url, $existing_site_id = 0, array $details = array() ) {
		$subscription = RW_Subscriptions::validate_subscription_for_user( $subscription_id, $user_id );
		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$entitlement = RW_Maintenance_Entitlements::resolve( $subscription );
		if ( is_wp_error( $entitlement ) || empty( $entitlement['is_maintenance'] ) ) {
			return new WP_Error( 'rw_entitlement_not_maintenance', 'This subscription is not a Maintenance plan.' );
		}

		$canonical = RW_Site_Url::assert_public_https( $site_url );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}

		if ( $existing_site_id ) {
			$site = RW_Sites::get_site( $existing_site_id );
			if ( ! $site || (int) $site->user_id !== (int) $user_id || (int) $site->subscription_id !== (int) $subscription_id ) {
				return new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
			}
			if ( ! RW_Site_Url::same_site( $site->site_url, $canonical ) ) {
				return new WP_Error( 'rw_site_url_mismatch', 'Use the website address already saved for this connection.', array( 'status' => 409 ) );
			}
			$may = class_exists( 'RW_Site_Replacement', false ) ? RW_Site_Replacement::may_connect( $site ) : true; // Dormant: not loaded.
			if ( is_wp_error( $may ) ) {
				return $may;
			}
		} else {
			$split = RW_Sites::slot_split_for_subscription( $subscription_id );
			$site  = null;
			// G3-2: the same address as a site that already holds a slot (live,
			// or a setup in progress) is a reconnect of that site, not a new
			// one, so it needs no free slot even if the plan is over its limit.
			foreach ( $split['holding'] as $row ) {
				if ( (int) $row->user_id === (int) $user_id && RW_Site_Url::same_site( $row->site_url, $canonical ) ) {
					$site = $row;
					break;
				}
			}
			// The same address as an earlier attempt that never connected: set
			// that row up again instead of adding a second one.
			foreach ( $site ? array() : $split['abandoned'] as $row ) {
				if ( (int) $row->user_id === (int) $user_id && RW_Site_Url::same_site( $row->site_url, $canonical ) ) {
					$site = $row;
					break;
				}
			}

			$may = $site && class_exists( 'RW_Site_Replacement', false ) ? RW_Site_Replacement::may_connect( $site ) : true; // Dormant: not loaded.
			if ( is_wp_error( $may ) ) {
				return $may;
			}

			if ( ! $site ) {
				$allowed = RW_Maintenance_Entitlements::allows_another_site( $entitlement, count( $split['holding'] ) );
				if ( is_wp_error( $allowed ) ) {
					RW_Audit::log(
						'maintenance_connect_refused',
						array(
							'user_id'         => (int) $user_id,
							'subscription_id' => (int) $subscription_id,
							'error_code'      => $allowed->get_error_code(),
						)
					);
					return $allowed;
				}

				$site_id = self::create_site_row( $user_id, $subscription_id, $canonical );
				if ( is_wp_error( $site_id ) ) {
					return $site_id;
				}
				$site = RW_Sites::get_site( $site_id );
			}
			// A live site keeps its saved details on reconnect, as with an
			// existing site id; only new or never-connected rows take them.
			if ( ! self::was_live( $site ) ) {
				self::apply_site_details( $site, $details );
			}
			$site = RW_Sites::get_site( (int) $site->id );

			// Earlier attempts that never connected no longer show on the account.
			foreach ( $split['abandoned'] as $row ) {
				if ( (int) $row->id !== (int) $site->id ) {
					RW_Sites::update_site(
						(int) $row->id,
						array(
							'status'                => 'disconnected',
							'connection_error_code' => 'superseded',
						)
					);
				}
			}
		}

		$existing_snapshot = $subscription->get_meta( RW_Maintenance_Entitlements::SNAPSHOT_META, true );
		if ( empty( $existing_snapshot ) ) {
			RW_Maintenance_Entitlements::snapshot( $subscription );
		}

		$discovery = RW_WordPress_Client::discover( $canonical );
		if ( is_wp_error( $discovery ) ) {
			self::mark_site( $site, RW_Connection_State::FAILED, 'wp_discovery_failed', $discovery->get_error_message() );
			return $discovery;
		}

		$attempt = RW_Connection_Attempts::create( $site );
		if ( is_wp_error( $attempt ) ) {
			return $attempt;
		}

		if ( self::is_explicit_takeover( isset( $details['takeover'] ) ? $details['takeover'] : false ) ) {
			update_option( self::takeover_option_key( (int) $attempt['id'] ), '1', false );
		}

		$app_id = wp_generate_uuid4();
		RW_Connection_Attempts::update_attempt(
			(int) $attempt['id'],
			array(
				'app_id'    => $app_id,
				'rest_root' => $discovery['rest_root'],
			)
		);

		self::mark_site( $site, RW_Connection_State::AWAITING_AUTHORISATION, '', '', 'v2' );

		$auth = self::authorization_redirect_url(
			$discovery['authorization_url'],
			self::account_url(),
			$attempt['state'],
			$app_id
		);

		RW_Audit::log(
			'maintenance_authorisation_started',
			array(
				'user_id'         => (int) $user_id,
				'subscription_id' => (int) $subscription_id,
				'managed_site_id' => (int) $site->id,
			)
		);

		wp_redirect( $auth );
		exit;
	}

	/**
	 * Authorize-application.php reads success_url from the query string.
	 * add_query_arg() does not encode new values, so a raw callback URL would
	 * let &state= become a separate parameter and never return.
	 *
	 * @param string $authorization_url Customer authorize-application.php URL.
	 * @param string $account_url Portal maintenance account URL.
	 * @param string $state Plaintext connection state.
	 * @param string $app_id Application Password app id.
	 * @return string
	 */
	public static function authorization_redirect_url( $authorization_url, $account_url, $state, $app_id ) {
		$success = add_query_arg(
			array(
				'rw_connect' => 'callback',
				'state'      => $state,
			),
			$account_url
		);
		$reject  = add_query_arg(
			array(
				'rw_connect' => 'rejected',
				'state'      => $state,
			),
			$account_url
		);

		return add_query_arg(
			array(
				'app_name'    => rawurlencode( 'ReactWoo-Maintenance-setup' ),
				'app_id'      => rawurlencode( (string) $app_id ),
				'success_url' => rawurlencode( $success ),
				'reject_url'  => rawurlencode( $reject ),
			),
			$authorization_url
		);
	}

	/**
	 * State from the WordPress return. PHP decodes the query once; decode
	 * again when the value is still percent-encoded.
	 *
	 * @param string $state Raw state query value.
	 * @return string
	 */
	/**
	 * True only for an explicit confirmation. Other values, including "yes", stay off.
	 *
	 * @param mixed $value Form or stored flag.
	 * @return bool
	 */
	public static function is_explicit_takeover( $value ) {
		if ( true === $value || 1 === $value ) {
			return true;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}

		return '1' === $value || 'true' === $value;
	}

	public static function takeover_option_key( $attempt_id ) {
		return 'rw_connection_takeover_' . (int) $attempt_id;
	}

	/**
	 * The portal authorises takeover only when this attempt was marked and the connector asked.
	 *
	 * @param int   $attempt_id Connection attempt id.
	 * @param mixed $requested Flag sent with the challenge confirmation.
	 * @return bool
	 */
	public static function consume_takeover( $attempt_id, $requested ) {
		$key     = self::takeover_option_key( $attempt_id );
		$stored  = get_option( $key );
		delete_option( $key );

		return self::is_explicit_takeover( $requested ) && self::is_explicit_takeover( $stored );
	}

	public static function state_from_callback_query( $state ) {
		$state = (string) $state;
		if ( function_exists( 'wp_unslash' ) ) {
			$state = wp_unslash( $state );
		}
		$state = rawurldecode( $state );

		return sanitize_text_field( $state );
	}

	public static function handle_return() {
		if ( empty( $_GET['rw_connect'] ) ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );

		$mode = sanitize_key( wp_unslash( $_GET['rw_connect'] ) );
		if ( 'rejected' === $mode ) {
			self::handle_rejected();
			return;
		}
		if ( 'resume' === $mode ) {
			self::handle_resume();
			return;
		}
		if ( 'callback' === $mode ) {
			self::handle_callback();
		}
	}

	public static function expire_credential( $public_id ) {
		$attempt = RW_Connection_Attempts::get_by_public_id( $public_id );
		$secret  = RW_Credential_Vault::pull( $public_id );
		if ( ! $attempt || is_wp_error( $secret ) || empty( $secret['password'] ) || empty( $secret['user_login'] ) ) {
			return;
		}

		if ( ! empty( $attempt->rest_root ) && ! empty( $attempt->app_id ) ) {
			$uuid = RW_WordPress_Client::find_application_password_uuid( $attempt->rest_root, $secret['user_login'], $secret['password'], $attempt->app_id );
			if ( ! is_wp_error( $uuid ) ) {
				RW_WordPress_Client::revoke_application_password( $attempt->rest_root, $secret['user_login'], $secret['password'], $uuid );
			}
		}
	}

	private static function handle_callback() {
		$state    = self::state_from_callback_query( isset( $_GET['state'] ) ? $_GET['state'] : '' );
		$success  = isset( $_GET['success'] ) ? sanitize_text_field( wp_unslash( $_GET['success'] ) ) : '';
		$login    = isset( $_GET['user_login'] ) ? sanitize_user( wp_unslash( $_GET['user_login'] ) ) : '';
		$site_url = isset( $_GET['site_url'] ) ? esc_url_raw( wp_unslash( $_GET['site_url'] ) ) : '';
		$password = isset( $_GET['password'] ) ? (string) wp_unslash( $_GET['password'] ) : '';
		$password = preg_replace( '/\s+/', '', $password );

		if ( 'false' === $success ) {
			self::handle_rejected();
			return;
		}

		$attempt = RW_Connection_Attempts::consume( $state );
		if ( is_wp_error( $attempt ) ) {
			self::finish_redirect( $attempt->get_error_message(), 'error' );
		}

		if ( ! is_user_logged_in() || (int) get_current_user_id() !== (int) $attempt->user_id ) {
			$stored = RW_Credential_Vault::store(
				$attempt->public_id,
				array(
					'password'   => $password,
					'user_login' => $login,
					'site_url'   => $site_url,
				)
			);
			$password = '';
			if ( is_wp_error( $stored ) ) {
				self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, 'session_required', 'Sign in to ReactWoo and connect the website again.' );
				self::finish_redirect( 'Sign in to ReactWoo and connect the website again.', 'error' );
			}

			wp_schedule_single_event( time() + RW_Credential_Vault::TTL, self::EXPIRE_HOOK, array( $attempt->public_id ) );
			$resume = add_query_arg(
				array(
					'rw_connect' => 'resume',
					'attempt'    => $attempt->public_id,
				),
				self::account_url()
			);
			wp_safe_redirect( wp_login_url( $resume ) );
			exit;
		}

		self::finish_authorisation( $attempt, $login, $password, $site_url );
	}

	private static function handle_resume() {
		$public_id = isset( $_GET['attempt'] ) ? sanitize_text_field( wp_unslash( $_GET['attempt'] ) ) : '';
		$attempt   = RW_Connection_Attempts::get_by_public_id( $public_id );
		if ( ! $attempt || ! is_user_logged_in() || (int) get_current_user_id() !== (int) $attempt->user_id ) {
			self::finish_redirect( 'Sign in to the account that started this connection.', 'error' );
		}

		$secret = RW_Credential_Vault::pull( $public_id );
		if ( is_wp_error( $secret ) ) {
			self::finish_redirect( $secret->get_error_message(), 'error' );
		}

		self::finish_authorisation(
			$attempt,
			isset( $secret['user_login'] ) ? (string) $secret['user_login'] : '',
			isset( $secret['password'] ) ? (string) $secret['password'] : '',
			isset( $secret['site_url'] ) ? (string) $secret['site_url'] : ''
		);
	}

	private static function handle_rejected() {
		$state   = self::state_from_callback_query( isset( $_GET['state'] ) ? $_GET['state'] : '' );
		$attempt = RW_Connection_Attempts::get_by_state( $state );
		if ( $attempt && RW_Connection_State::AWAITING_AUTHORISATION === $attempt->status ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::ACTION_REQUIRED, 'authorisation_rejected', 'WordPress authorisation was declined.' );
		}

		RW_Audit::log( 'maintenance_authorisation_rejected', array() );
		self::finish_redirect( 'WordPress authorisation was declined.', 'error' );
	}

	private static function finish_authorisation( $attempt, $user_login, $password, $reported_site_url ) {
		$site = RW_Sites::get_site( (int) $attempt->managed_site_id );
		if ( ! $site ) {
			self::finish_redirect( 'Managed site not found.', 'error' );
		}
		$may = class_exists( 'RW_Site_Replacement', false ) ? RW_Site_Replacement::may_connect( $site ) : true; // Dormant: not loaded.
		if ( is_wp_error( $may ) ) { // Retired while the customer was approving.
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, $may->get_error_code(), $may->get_error_message() );
			self::finish_redirect( $may->get_error_message(), 'error' );
		}

		$subscription = RW_Subscriptions::validate_subscription_for_user( (int) $attempt->subscription_id, (int) $attempt->user_id );
		if ( is_wp_error( $subscription ) ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, $subscription->get_error_code(), $subscription->get_error_message() );
			self::finish_redirect( $subscription->get_error_message(), 'error' );
		}

		$entitlement = RW_Maintenance_Entitlements::resolve( $subscription );
		if ( is_wp_error( $entitlement ) || empty( $entitlement['is_maintenance'] ) ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, 'rw_entitlement_not_maintenance', 'This subscription is not a Maintenance plan.' );
			self::finish_redirect( 'This subscription is not a Maintenance plan.', 'error' );
		}

		// G3-2: a site that was already live keeps its slot when it reconnects.
		$allowed = self::was_live( $site ) ? true : RW_Maintenance_Entitlements::allows_another_site(
			$entitlement,
			RW_Sites::count_other_sites_for_subscription( (int) $attempt->subscription_id, (int) $site->id )
		);
		if ( is_wp_error( $allowed ) ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, $allowed->get_error_code(), $allowed->get_error_message() );
			self::finish_redirect( $allowed->get_error_message(), 'error' );
		}

		$reported = RW_Site_Url::assert_public_https( $reported_site_url );
		if ( is_wp_error( $reported ) || ! RW_Site_Url::same_site( $attempt->expected_site_url, $reported ) ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, 'wrong_site', 'The authorised website does not match the one you entered.' );
			self::revoke_quietly( $attempt, $user_login, $password );
			self::finish_redirect( 'The authorised website does not match the one you entered.', 'error' );
		}

		if ( '' === $user_login || '' === $password || empty( $attempt->rest_root ) || empty( $attempt->app_id ) ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::FAILED, 'authorisation_incomplete', 'WordPress did not return a setup credential.' );
			self::finish_redirect( 'WordPress did not finish authorisation. Try Connect WordPress again.', 'error' );
		}

		$me = RW_WordPress_Client::get_current_user( $attempt->rest_root, $user_login, $password );
		if ( is_wp_error( $me ) ) {
			self::fail_and_revoke( $attempt, $user_login, $password, RW_Connection_State::FAILED, 'admin_check_failed', 'WordPress could not confirm the administrator account.' );
		}

		$caps = ( isset( $me['capabilities'] ) && is_array( $me['capabilities'] ) ) ? $me['capabilities'] : array();
		if ( empty( $caps['manage_options'] ) ) {
			self::fail_and_revoke( $attempt, $user_login, $password, RW_Connection_State::FAILED, 'insufficient_capability', 'The WordPress user needs administrator access.' );
		}

		self::mark_site( $site, RW_Connection_State::BOOTSTRAPPING, '', '', 'v2' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( RW_Maint_Client::ENROLL_TIMEOUT );
		}

		$ready = self::ensure_active_plugin( $attempt, $user_login, $password, self::CONNECTOR_PLUGIN, 'connector_not_installed', 'Download the site plugin from this page, install and activate it on your website, then connect again.' );
		if ( is_wp_error( $ready ) ) {
			self::fail_and_revoke( $attempt, $user_login, $password, RW_Connection_State::ACTION_REQUIRED, $ready->get_error_code(), $ready->get_error_message() );
		}

		$challenge = wp_generate_password( 32, false, false );
		RW_Connection_Attempts::update_attempt(
			(int) $attempt->id,
			array( 'challenge_hash' => hash( 'sha256', $challenge ) )
		);

		$takeover  = self::is_explicit_takeover( get_option( self::takeover_option_key( (int) $attempt->id ) ) );
		$bootstrap = RW_WordPress_Client::bootstrap_connector( $attempt->rest_root, $user_login, $password, home_url(), $challenge, $takeover );
		delete_option( self::takeover_option_key( (int) $attempt->id ) );
		$challenge = '';
		if ( is_wp_error( $bootstrap ) ) {
			$code  = 'rw_existing_maintenance_connection' === $bootstrap->get_error_code() ? 'existing_connection' : 'bootstrap_failed';
			$state = 'existing_connection' === $code ? RW_Connection_State::ACTION_REQUIRED : RW_Connection_State::FAILED;
			self::fail_and_revoke( $attempt, $user_login, $password, $state, $code, $bootstrap->get_error_message() );
		}

		self::mark_site( $site, RW_Connection_State::INSTALLING, '', '', 'v2' );
		$components = self::provision_components( $attempt, $site );
		if ( is_wp_error( $components ) ) {
			$code = $components->get_error_code();
			if ( 'rw_existing_maintenance_connection' === $code ) {
				$code = 'existing_connection';
			}
			$retryable = in_array( $code, array( 'existing_connection', 'components_install_failed', 'components_timeout' ), true );
			$state     = $retryable ? RW_Connection_State::ACTION_REQUIRED : RW_Connection_State::FAILED;
			self::fail_and_revoke( $attempt, $user_login, $password, $state, $code, $components->get_error_message() );
		}

		$admin    = isset( $components['admin'] ) ? sanitize_user( (string) $components['admin'] ) : $user_login;
		$uniqueid = isset( $components['uniqueid'] ) ? (string) $components['uniqueid'] : '';
		if ( '' === $admin || '' === $uniqueid ) {
			self::fail_and_revoke( $attempt, $user_login, $password, RW_Connection_State::FAILED, 'unique_id_missing', 'Passwordless maintenance identity was not created.' );
		}

		self::mark_site( $site, RW_Connection_State::CONNECTING_MAINTENANCE, '', '', 'v2' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( RW_Maint_Client::ENROLL_TIMEOUT );
		}
		if ( ! empty( $components['child_version'] ) ) {
			RW_Sites::update_site( (int) $site->id, array( 'mainwp_child_version' => sanitize_text_field( (string) $components['child_version'] ) ) );
		}

		$site   = RW_Sites::get_site( (int) $site->id );
		$extra  = array(
			'connection' => array(
				'admin'     => $admin,
				'uniqueid'  => $uniqueid,
				'auth_mode' => 'unique_id',
			),
			'maintenance_entitlements' => self::public_entitlements( $entitlement ),
		);
		// Dormant: the class is not loaded until customer reconnection is activated.
		$enroll = class_exists( 'RW_Site_Switch', false ) && RW_Site_Switch::waiting_for( (int) $site->id )
			? RW_Site_Switch::begin( (int) $site->id, (string) $attempt->public_id, $extra )
			: RW_Maint_Client::enroll_site( $site, $extra, 'conn-' . $attempt->public_id );
		$uniqueid = '';

		$operational = ! is_wp_error( $enroll )
			&& ! empty( $enroll['management_connected'] )
			&& ! empty( $enroll['initial_check'] )
			&& ! empty( $enroll['initial_sync'] );

		$revoked = self::revoke_credential( $attempt, $user_login, $password );
		$password = '';

		if ( ! $revoked ) {
			self::mark_attempt_site( $attempt, RW_Connection_State::ACTION_REQUIRED, 'bootstrap_credential_revoke_failed', 'Setup finished, but the temporary WordPress credential could not be removed.' );
			RW_Audit::log(
				'maintenance_bootstrap_credential_revoke_failed',
				array(
					'user_id'         => (int) $attempt->user_id,
					'subscription_id' => (int) $attempt->subscription_id,
					'managed_site_id' => (int) $attempt->managed_site_id,
				)
			);
			self::finish_redirect( 'We connected the site, but need to remove a temporary credential. Contact ReactWoo before using the site as protected.', 'error' );
		}

		if ( ! $operational ) {
			$message = is_wp_error( $enroll ) ? $enroll->get_error_message() : 'Maintenance setup did not finish the first connection check.';
			self::audit_failure( $attempt, RW_Connection_State::ACTION_REQUIRED, 'management_not_connected' );
			self::mark_attempt_site( $attempt, RW_Connection_State::ACTION_REQUIRED, 'management_not_connected', $message );
			self::finish_redirect( $message, 'error' );
		}

		RW_Sites::update_site(
			(int) $site->id,
			array(
				'connection_state'   => RW_Connection_State::CONNECTED,
				'connection_method'  => 'unique_id',
				'connection_error_code' => '',
				'connection_error_message' => '',
				'status'             => 'connected',
				'connector_protocol' => 'v2',
				'connected_at'       => current_time( 'mysql', true ),
				'last_bootstrap_at'  => current_time( 'mysql', true ),
				'last_check_at'      => current_time( 'mysql', true ),
				'last_sync_at'       => current_time( 'mysql', true ),
				'maint_site_id'      => isset( $enroll['maint_site_id'] ) ? (int) $enroll['maint_site_id'] : 0,
			)
		);
		RW_Connection_Attempts::update_attempt(
			(int) $attempt->id,
			array(
				'status'       => RW_Connection_State::CONNECTED,
				'completed_at' => current_time( 'mysql', true ),
			)
		);

		RW_Maintenance_Emails::send_connected( RW_Sites::get_site( (int) $site->id ) );
		RW_Audit::log(
			'maintenance_setup_completed',
			array(
				'user_id'         => (int) $attempt->user_id,
				'subscription_id' => (int) $attempt->subscription_id,
				'managed_site_id' => (int) $site->id,
				'maint_site_id'   => isset( $enroll['maint_site_id'] ) ? (int) $enroll['maint_site_id'] : 0,
			)
		);

		self::finish_redirect( 'Your website is protected.', 'success' );
	}

	/**
	 * A signature or permission failure will not succeed on the next poll.
	 *
	 * @param WP_Error $error Status request error.
	 * @return bool
	 */
	public static function status_failure_is_terminal( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();
		$http = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;
		if ( 401 === $http || 403 === $http ) {
			return true;
		}

		return in_array(
			$error->get_error_code(),
			array(
				'rw_connector_signature_invalid',
				'rw_connector_signature_missing',
				'rw_connector_replay',
				'rw_connector_skew',
				'rw_connector_secret_missing',
				'rw_connector_site_mismatch',
			),
			true
		);
	}

	private static function provision_components( $attempt, $site ) {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( RW_Maint_Client::ENROLL_TIMEOUT );
		}

		$secret = RW_Tokens::get_site_secret( (int) $site->id );
		if ( ! is_string( $secret ) || '' === $secret ) {
			return new WP_Error( 'bootstrap_failed', 'ReactWoo could not finish the secure connection. Try Connect WordPress again.' );
		}

		$installed = RW_WordPress_Client::install_components(
			$attempt->rest_root,
			(int) $site->id,
			$secret,
			array( 'mainwp-child', 'mainwp-child-reports' )
		);
		if ( is_wp_error( $installed ) ) {
			if ( 'rw_existing_maintenance_connection' === $installed->get_error_code() ) {
				return $installed;
			}
			return new WP_Error( 'components_install_failed', 'We could not install the maintenance components on your website. Try Connect WordPress again.' );
		}

		$status = self::wait_for_child( $attempt, (int) $site->id, $secret );
		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$identity = RW_WordPress_Client::connector_identity( $attempt->rest_root, (int) $site->id, $secret );
		if ( is_wp_error( $identity ) ) {
			if ( 'rw_existing_maintenance_connection' === $identity->get_error_code() ) {
				return $identity;
			}
			return new WP_Error( 'unique_id_missing', 'Passwordless maintenance identity was not created.' );
		}

		$admin    = isset( $identity['admin'] ) ? sanitize_user( (string) $identity['admin'] ) : '';
		$uniqueid = isset( $identity['uniqueid'] ) ? (string) $identity['uniqueid'] : '';
		if ( '' === $admin ) {
			$admin = isset( $status['admin'] ) ? sanitize_user( (string) $status['admin'] ) : '';
		}
		if ( '' === $uniqueid && ! empty( $status['uniqueid'] ) ) {
			$uniqueid = (string) $status['uniqueid'];
		}
		if ( '' === $admin || '' === $uniqueid ) {
			return new WP_Error( 'unique_id_missing', 'Passwordless maintenance identity was not created.' );
		}

		$version = '';
		if ( ! empty( $identity['child_version'] ) ) {
			$version = (string) $identity['child_version'];
		} elseif ( ! empty( $status['child_version'] ) ) {
			$version = (string) $status['child_version'];
		}

		return array(
			'admin'         => $admin,
			'uniqueid'      => $uniqueid,
			'child_version' => $version,
		);
	}

	private static function wait_for_child( $attempt, $site_id, $secret ) {
		$deadline = time() + self::COMPONENT_POLL_SECONDS;
		do {
			$status = RW_WordPress_Client::connector_status( $attempt->rest_root, $site_id, $secret );
			if ( is_wp_error( $status ) ) {
				if ( self::status_failure_is_terminal( $status ) ) {
					return new WP_Error( 'components_install_failed', 'We could not confirm maintenance setup on your website. Try Connect WordPress again.' );
				}
			} elseif ( ! empty( $status['child_active'] ) ) {
				// The signed status response no longer carries the maintenance
				// connection ID (connector 0.5.12+, finding F1); provision_components()
				// reads it from POST /identity next.
				return $status;
			}
			if ( time() >= $deadline ) {
				break;
			}
			sleep( 2 );
		} while ( true );

		return new WP_Error( 'components_timeout', 'Setup timed out while preparing maintenance. Try again in a few minutes.' );
	}

	private static function ensure_active_plugin( $attempt, $user_login, $password, $plugin_file, $missing_code, $missing_message ) {
		$plugin = RW_WordPress_Client::get_plugin( $attempt->rest_root, $user_login, $password, $plugin_file );
		if ( is_wp_error( $plugin ) ) {
			return new WP_Error( $missing_code, $missing_message, array( 'status' => 409 ) );
		}

		if ( isset( $plugin['status'] ) && 'active' === $plugin['status'] ) {
			return true;
		}

		$activated = RW_WordPress_Client::activate_plugin( $attempt->rest_root, $user_login, $password, $plugin_file );
		if ( is_wp_error( $activated ) ) {
			return new WP_Error( $missing_code, $missing_message, array( 'status' => 409 ) );
		}

		return true;
	}

	private static function fail_and_revoke( $attempt, $user_login, $password, $state, $code, $message ) {
		self::revoke_quietly( $attempt, $user_login, $password );
		self::audit_failure( $attempt, $state, $code );
		$site = RW_Sites::get_site( (int) $attempt->managed_site_id );
		$keep = self::record_is_connected( $site ) && RW_Connection_State::CONNECTED !== (string) $state;
		self::mark_attempt_site( $attempt, $state, $code, $message );
		if ( RW_Connection_State::ACTION_REQUIRED === $state && ! $keep ) {
			if ( $site ) {
				RW_Maintenance_Emails::send_action_required( $site, $message );
			}
		}
		self::finish_redirect( $message, 'error' );
	}

	/**
	 * Record why an enrolment stopped (components_timeout, bootstrap_failed, ...).
	 *
	 * @param object $attempt Connection attempt.
	 * @param string $state Resulting connection state.
	 * @param string $code Error code.
	 * @return void
	 */
	public static function audit_failure( $attempt, $state, $code ) {
		RW_Audit::log(
			'maintenance_connection_failed',
			array(
				'user_id'         => isset( $attempt->user_id ) ? (int) $attempt->user_id : 0,
				'subscription_id' => isset( $attempt->subscription_id ) ? (int) $attempt->subscription_id : 0,
				'managed_site_id' => isset( $attempt->managed_site_id ) ? (int) $attempt->managed_site_id : 0,
				'error_code'      => sanitize_key( (string) $code ),
				'state'           => sanitize_key( (string) $state ),
				'attempt_id'      => isset( $attempt->id ) ? (int) $attempt->id : 0,
			)
		);
	}

	private static function revoke_quietly( $attempt, $user_login, $password ) {
		self::revoke_credential( $attempt, $user_login, $password );
	}

	private static function revoke_credential( $attempt, $user_login, $password ) {
		if ( '' === $user_login || '' === $password || empty( $attempt->rest_root ) || empty( $attempt->app_id ) ) {
			return false;
		}

		$uuid = RW_WordPress_Client::find_application_password_uuid( $attempt->rest_root, $user_login, $password, $attempt->app_id );
		if ( is_wp_error( $uuid ) ) {
			return false;
		}

		$revoked = RW_WordPress_Client::revoke_application_password( $attempt->rest_root, $user_login, $password, $uuid );
		if ( is_wp_error( $revoked ) ) {
			$revoked = RW_WordPress_Client::revoke_application_password( $attempt->rest_root, $user_login, $password, $uuid );
		}

		return ! is_wp_error( $revoked );
	}

	private static function public_entitlements( array $entitlement ) {
		$keys = array(
			'backup_frequency',
			'reports',
			'uptime_monitoring',
			'ssl_monitoring',
			'domain_monitoring',
			'vulnerability_monitoring',
			'performance_monitoring',
		);
		$out = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $entitlement ) ) {
				$out[ $key ] = $entitlement[ $key ];
			}
		}

		return $out;
	}

	private static function apply_site_details( $site, array $details ) {
		if ( ! $site || empty( $details ) ) {
			return;
		}

		$update = array();
		if ( ! empty( $details['site_name'] ) ) {
			$update['site_name'] = sanitize_text_field( (string) $details['site_name'] );
		}
		if ( ! empty( $details['report_email'] ) && is_email( $details['report_email'] ) ) {
			$update['report_email'] = sanitize_email( $details['report_email'] );
		}
		if ( array_key_exists( 'report_enabled', $details ) ) {
			$update['report_enabled'] = (int) (bool) $details['report_enabled'];
		}

		if ( ! empty( $update ) ) {
			RW_Sites::update_site( (int) $site->id, $update );
		}
	}

	private static function create_site_row( $user_id, $subscription_id, $site_url ) {
		$host      = wp_parse_url( $site_url, PHP_URL_HOST );
		$identity  = RW_Identity::from_user( $user_id );
		$site_id   = RW_Sites::create_pending_site(
			array(
				'user_id'           => $user_id,
				'subscription_id'   => $subscription_id,
				'site_url'          => $site_url,
				'site_name'         => $host ? $host : $site_url,
				'client_name'       => $identity['client_name'],
				'client_email'      => $identity['client_email'],
				'client_company'    => $identity['client_company'],
				'client_phone'      => $identity['client_phone'],
				'client_locale'     => $identity['client_locale'],
				'report_email'      => $identity['report_email'],
				'report_enabled'    => $identity['report_enabled'],
				'connection_state'  => RW_Connection_State::AWAITING_SITE,
				'connection_method' => 'v2',
			)
		);

		if ( ! $site_id ) {
			return new WP_Error( 'rw_site_create_failed', 'Unable to create site.', array( 'status' => 500 ) );
		}

		return (int) $site_id;
	}

	/**
	 * A site already connected stays connected. The attempt carries the error.
	 *
	 * @param object $site Managed site row.
	 * @return bool
	 */
	/**
	 * Which of a subscription's sites use a website slot.
	 *
	 * Holding: live (connected, paused or in error after connecting), or a
	 * setup in progress. Abandoned: never connected and no setup in progress.
	 * Disconnected sites are in neither.
	 *
	 * @param object[] $rows Managed site rows.
	 * @param int[]    $open_site_ids Sites with an open connection attempt.
	 * @return array{holding:object[],abandoned:object[]}
	 */
	public static function slot_split( array $rows, array $open_site_ids ) {
		$open  = array_map( 'intval', $open_site_ids );
		$split = array(
			'holding'   => array(),
			'abandoned' => array(),
		);
		foreach ( $rows as $row ) {
			$status = isset( $row->status ) ? (string) $row->status : '';
			if ( 'disconnected' === $status ) {
				continue;
			}
			if ( self::was_live( $row ) || in_array( (int) $row->id, $open, true ) ) {
				$split['holding'][] = $row;
			} else {
				$split['abandoned'][] = $row;
			}
		}

		return $split;
	}

	/**
	 * A site that has been live (connected, paused or in error after
	 * connecting) and so already holds one of the plan's website slots.
	 * Disconnected sites do not.
	 *
	 * @param object $row Managed site row.
	 * @return bool
	 */
	public static function was_live( $row ) {
		if ( ! is_object( $row ) ) {
			return false;
		}
		$status = isset( $row->status ) ? (string) $row->status : '';
		if ( 'disconnected' === $status ) {
			return false;
		}

		return in_array( $status, array( 'connected', 'suspended', 'error' ), true ) || ! empty( $row->connected_at );
	}

	public static function record_is_connected( $site ) {
		if ( ! is_object( $site ) ) {
			return false;
		}

		$state  = isset( $site->connection_state ) ? (string) $site->connection_state : '';
		$status = isset( $site->status ) ? (string) $site->status : '';

		// A site the customer disconnected or paused is not live, whatever its
		// last connection state says; a new attempt must not mark it connected.
		if ( in_array( $status, array( 'disconnected', 'suspended' ), true ) ) {
			return false;
		}

		return RW_Connection_State::CONNECTED === $state || 'connected' === $status;
	}

	/**
	 * Site fields for an attempt outcome. Connected records are not downgraded.
	 *
	 * @param object $site Managed site row.
	 * @param string $state Attempt state.
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @return array<string,mixed>
	 */
	public static function outcome_for_attempt( $site, $state, $code, $message ) {
		$code    = sanitize_key( (string) $code );
		$message = substr( sanitize_text_field( (string) $message ), 0, 255 );
		$state   = (string) $state;

		if ( self::record_is_connected( $site ) && RW_Connection_State::CONNECTED !== $state ) {
			return array(
				'downgraded'                => false,
				'connection_state'          => RW_Connection_State::CONNECTED,
				'status'                    => 'connected',
				'connection_error_code'     => isset( $site->connection_error_code ) ? (string) $site->connection_error_code : '',
				'connection_error_message'  => isset( $site->connection_error_message ) ? (string) $site->connection_error_message : '',
				'attempt_status'            => $state,
				'attempt_error_code'        => $code,
				'attempt_error_message'     => $message,
			);
		}

		return array(
			'downgraded'               => true,
			'connection_state'         => $state,
			'status'                   => ( $site && isset( $site->status ) ) ? (string) $site->status : '',
			'connection_error_code'    => $code,
			'connection_error_message' => $message,
			'attempt_status'           => $state,
			'attempt_error_code'       => $code,
			'attempt_error_message'    => $message,
		);
	}

	private static function mark_attempt_site( $attempt, $state, $code, $message ) {
		$site    = RW_Sites::get_site( (int) $attempt->managed_site_id );
		$outcome = self::outcome_for_attempt( $site ? $site : (object) array(), $state, $code, $message );
		RW_Connection_Attempts::update_attempt(
			(int) $attempt->id,
			array(
				'status'       => $outcome['attempt_status'],
				'completed_at' => current_time( 'mysql', true ),
			)
		);
		if ( $site ) {
			self::apply_attempt_outcome( $site, $outcome, isset( $site->connection_method ) ? $site->connection_method : 'v2' );
		}
	}

	private static function mark_site( $site, $state, $code, $message, $method = '' ) {
		$outcome = self::outcome_for_attempt( $site, $state, $code, $message );
		self::apply_attempt_outcome( $site, $outcome, $method );
	}

	/**
	 * @param object               $site Managed site row.
	 * @param array<string,mixed>  $outcome Result from outcome_for_attempt().
	 * @param string               $method Connection method to keep on a first attempt.
	 */
	private static function apply_attempt_outcome( $site, array $outcome, $method = '' ) {
		if ( empty( $outcome['downgraded'] ) ) {
			RW_Sites::update_site(
				(int) $site->id,
				array(
					'status'                     => 'connected',
					'connection_state'           => RW_Connection_State::CONNECTED,
					'last_connection_attempt_at' => current_time( 'mysql', true ),
				)
			);
			return;
		}

		$data = array(
			'connection_state'           => $outcome['connection_state'],
			'connection_error_code'      => $outcome['connection_error_code'],
			'connection_error_message'   => $outcome['connection_error_message'],
			'last_connection_attempt_at' => current_time( 'mysql', true ),
		);
		if ( '' !== $method ) {
			$data['connection_method'] = $method;
		}

		RW_Sites::update_site( (int) $site->id, $data );
	}

	private static function account_url() {
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return wc_get_account_endpoint_url( RW_Portal_Account::ENDPOINT );
		}

		return home_url( '/' );
	}

	private static function finish_redirect( $message, $type ) {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}

		wp_safe_redirect( self::account_url() );
		exit;
	}
}
