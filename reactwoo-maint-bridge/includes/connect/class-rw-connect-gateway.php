<?php
/**
 * ReactWoo Connect gateway: accepts jobs from the Support Portal, checks
 * them against the site's entitlement and profile, and runs them in the
 * background, one at a time per site.
 *
 * A hub pause (rw_maint_remote_actions_paused) refuses and stops every job.
 *
 * Phase 1 ships the job lifecycle with no site-changing executors: a job for
 * a capability without a registered executor fails cleanly
 * (rw_connect_no_executor). Executors are added with register_executor().
 *
 * States: queued -> executing -> completed | failed | unknown_outcome,
 * or queued -> cancelled. A write that dies mid-run becomes unknown_outcome
 * and is never retried automatically.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connect_Gateway {

	const RUN_HOOK      = 'rw_connect_run_job';
	const SWEEP_HOOK    = 'rw_connect_sweep';
	const AS_GROUP      = 'reactwoo-connect';
	const STALL_SECONDS = 900;
	const BUSY_RETRY    = 60;
	const MAX_ARGS      = 16384;
	const MAX_RESULT    = 65536;

	/**
	 * Known capabilities (same ids as connect.site_profile/v1) and whether
	 * they change the site.
	 */
	const CAPABILITIES = array(
		'diagnostics.read'   => false,
		'snapshot.create'    => true,
		'security.scan'      => true,
		'components.install' => true,
		'key.rotate'         => true,
	);

	/** @var RW_Connect_Job_Store|null */
	private static $store = null;

	/** @var array<string,callable> */
	private static $executors = array();

	public static function register() {
		add_action( self::RUN_HOOK, array( __CLASS__, 'run_job' ), 10, 1 );
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'init', array( __CLASS__, 'schedule_sweep' ) );
	}

	/**
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['rw_connect_five_minutes'] = array(
			'interval' => 300,
			'display'  => 'Every five minutes (ReactWoo Connect)',
		);

		return $schedules;
	}

	public static function schedule_sweep() {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + 300, 'rw_connect_five_minutes', self::SWEEP_HOOK );
		}
	}

	/**
	 * @param RW_Connect_Job_Store|null $store Store (tests inject one).
	 * @return void
	 */
	public static function set_store( $store ) {
		self::$store = $store;
	}

	/**
	 * @return RW_Connect_Job_Store
	 */
	public static function store() {
		if ( null === self::$store ) {
			self::$store = new RW_Connect_Job_Store();
		}

		return self::$store;
	}

	/**
	 * Register the code that performs a capability. It receives the job row
	 * and returns an array result, or WP_Error. Set error data
	 * array( 'outcome' => 'unknown' ) when the site may have changed anyway.
	 *
	 * @param string   $capability Capability id.
	 * @param callable $executor Executor.
	 * @return void
	 */
	public static function register_executor( $capability, $executor ) {
		if ( isset( self::CAPABILITIES[ $capability ] ) && is_callable( $executor ) ) {
			self::$executors[ $capability ] = $executor;
		}
	}

	/**
	 * @return void
	 */
	public static function reset_executors() {
		self::$executors = array();
	}

	/**
	 * Create a job. Fails closed when anything cannot be confirmed.
	 *
	 * @param array<string,mixed> $params portal_site_id, tenant_id, capability, idempotency_key, args, actor.
	 * @return array{0:int,1:array<string,mixed>}|WP_Error HTTP status and public job.
	 */
	public static function create( array $params ) {
		$site_id    = isset( $params['portal_site_id'] ) ? absint( $params['portal_site_id'] ) : 0;
		$tenant_id  = isset( $params['tenant_id'] ) ? absint( $params['tenant_id'] ) : 0;
		$capability = isset( $params['capability'] ) ? (string) $params['capability'] : '';
		$key        = isset( $params['idempotency_key'] ) ? (string) $params['idempotency_key'] : '';
		$args       = isset( $params['args'] ) && is_array( $params['args'] ) ? $params['args'] : array();
		$actor      = isset( $params['actor'] ) ? substr( preg_replace( '/[^a-z0-9:_.-]/i', '', (string) $params['actor'] ), 0, 64 ) : '';

		if ( ! $site_id || ! $tenant_id ) {
			return self::error( 'rw_connect_invalid', 'portal_site_id and tenant_id are required.', 400 );
		}
		if ( ! isset( self::CAPABILITIES[ $capability ] ) ) {
			return self::error( 'rw_connect_unknown_capability', 'Unknown capability.', 400 );
		}
		if ( ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/', $key ) ) {
			return self::error( 'rw_connect_invalid', 'idempotency_key must be 8 to 128 letters, digits or . _ : -', 400 );
		}
		$args_json = (string) wp_json_encode( $args );
		if ( strlen( $args_json ) > self::MAX_ARGS ) {
			return self::error( 'rw_connect_invalid', 'Arguments are too large.', 413 );
		}
		$args_hash = hash( 'sha256', $site_id . '|' . $tenant_id . '|' . $capability . '|' . $args_json );

		// Idempotency: the same request returns the same job.
		$existing = self::store()->find_by_idempotency( $key );
		if ( is_array( $existing ) ) {
			if ( hash_equals( (string) $existing['args_hash'], $args_hash ) ) {
				return array( 200, self::public_job( $existing ) );
			}
			return self::error( 'rw_connect_idempotency_conflict', 'This idempotency key was used for a different request.', 409 );
		}

		// A pause stops every job that would reach a customer site, reads included.
		if ( class_exists( 'RW_Maint_Settings' ) && RW_Maint_Settings::remote_actions_paused() ) {
			return self::error( 'rw_remote_actions_paused', 'Remote actions are paused by ReactWoo.', 503 );
		}

		$check = self::authorise( $site_id, $tenant_id, $capability, false );
		if ( is_wp_error( $check ) ) {
			self::audit(
				'connect_job_refused',
				array(
					'portal_site_id' => $site_id,
					'tenant_id'      => $tenant_id,
					'job_id'         => '',
					'capability'     => $capability,
				),
				array( 'error_code' => $check->get_error_code() )
			);
			return $check;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$job = array(
			'job_id'          => self::new_job_id(),
			'idempotency_key' => $key,
			'args_hash'       => $args_hash,
			'portal_site_id'  => $site_id,
			'tenant_id'       => $tenant_id,
			'capability'      => $capability,
			'args'            => $args_json,
			'state'           => 'queued',
			'attempts'        => 0,
			'actor'           => $actor,
			'run_after'       => $now,
			'created_at'      => $now,
			'updated_at'      => $now,
		);
		if ( ! self::store()->insert( $job ) ) {
			// Lost a race with an identical request: return that job.
			$existing = self::store()->find_by_idempotency( $key );
			if ( is_array( $existing ) && hash_equals( (string) $existing['args_hash'], $args_hash ) ) {
				return array( 200, self::public_job( $existing ) );
			}
			return self::error( 'rw_connect_store_failed', 'The job could not be saved.', 500 );
		}

		self::audit( 'connect_job_queued', $job );
		self::enqueue( $job['job_id'] );

		return array( 201, self::public_job( $job ) );
	}

	/**
	 * Run one job (background hook).
	 *
	 * @param string $job_id Job id.
	 * @return string|null Final state, or null when nothing ran.
	 */
	public static function run_job( $job_id ) {
		$store = self::store();
		$job   = $store->find( (string) $job_id );
		if ( ! is_array( $job ) || 'queued' !== $job['state'] ) {
			return null;
		}

		$site_id = (int) $job['portal_site_id'];
		if ( ! $store->lock_site( $site_id ) ) {
			// Another job is running on this site; try again shortly.
			$store->transition( $job['job_id'], array( 'queued' ), 'queued', array( 'run_after' => gmdate( 'Y-m-d H:i:s', time() + self::BUSY_RETRY ) ) );
			self::enqueue( $job['job_id'], self::BUSY_RETRY );
			return null;
		}

		try {
			$claimed = $store->transition(
				$job['job_id'],
				array( 'queued' ),
				'executing',
				array(
					'attempts'   => (int) $job['attempts'] + 1,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( ! $claimed ) {
				return null;
			}

			$writes = ! empty( self::CAPABILITIES[ $job['capability'] ] );
			$check  = self::authorise( $site_id, (int) $job['tenant_id'], (string) $job['capability'], true );
			if ( is_wp_error( $check ) ) {
				return self::finish( $job, 'failed', $check->get_error_code(), null );
			}
			if ( class_exists( 'RW_Maint_Settings' ) && RW_Maint_Settings::remote_actions_paused() ) {
				return self::finish( $job, 'failed', 'rw_remote_actions_paused', null );
			}
			if ( ! isset( self::$executors[ $job['capability'] ] ) ) {
				return self::finish( $job, 'failed', 'rw_connect_no_executor', null );
			}

			try {
				$outcome = call_user_func( self::$executors[ $job['capability'] ], $job );
			} catch ( Throwable $e ) {
				// The executor may have changed the site before failing.
				return self::finish( $job, $writes ? 'unknown_outcome' : 'failed', 'rw_connect_executor_exception', null );
			}

			if ( is_wp_error( $outcome ) ) {
				$data    = $outcome->get_error_data();
				$unknown = $writes && is_array( $data ) && isset( $data['outcome'] ) && 'unknown' === $data['outcome'];
				return self::finish( $job, $unknown ? 'unknown_outcome' : 'failed', $outcome->get_error_code(), null );
			}

			return self::finish( $job, 'completed', '', is_array( $outcome ) ? $outcome : array() );
		} finally {
			$store->unlock_site( $site_id );
		}
	}

	/**
	 * Background safety net: run due jobs that lost their scheduled event, and
	 * mark jobs that died mid-run as unknown_outcome.
	 *
	 * @return array{ran:int,stalled:int}
	 */
	public static function sweep() {
		$store = self::store();
		$ran   = 0;
		foreach ( $store->due( gmdate( 'Y-m-d H:i:s' ), 10 ) as $job ) {
			if ( null !== self::run_job( $job['job_id'] ) ) {
				++$ran;
			}
		}

		$stalled = 0;
		foreach ( $store->stalled( gmdate( 'Y-m-d H:i:s', time() - self::STALL_SECONDS ) ) as $job ) {
			if ( $store->transition( $job['job_id'], array( 'executing' ), 'unknown_outcome', array( 'error_code' => 'rw_connect_stalled', 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) {
				self::audit( 'connect_job_unknown_outcome', $job, array( 'error_code' => 'rw_connect_stalled' ) );
				++$stalled;
			}
		}

		return array( 'ran' => $ran, 'stalled' => $stalled );
	}

	/**
	 * Cancel a job that has not started.
	 *
	 * @param string $job_id Job id.
	 * @param int    $tenant_id Tenant asking.
	 * @return array{0:int,1:array<string,mixed>}|WP_Error
	 */
	public static function cancel( $job_id, $tenant_id ) {
		$job = self::store()->find( (string) $job_id );
		if ( ! is_array( $job ) || (int) $job['tenant_id'] !== (int) $tenant_id ) {
			return self::error( 'rw_connect_job_missing', 'Job not found.', 404 );
		}
		if ( ! self::store()->transition( $job['job_id'], array( 'queued' ), 'cancelled', array( 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) {
			return self::error( 'rw_connect_not_cancellable', 'Only a job that has not started can be cancelled.', 409 );
		}
		self::audit( 'connect_job_cancelled', $job );

		return array( 200, self::public_job( self::store()->find( $job['job_id'] ) ) );
	}

	/**
	 * @param string $job_id Job id.
	 * @param int    $tenant_id Tenant asking.
	 * @return array{0:int,1:array<string,mixed>}|WP_Error
	 */
	public static function get( $job_id, $tenant_id ) {
		$job = self::store()->find( (string) $job_id );
		if ( ! is_array( $job ) || (int) $job['tenant_id'] !== (int) $tenant_id ) {
			return self::error( 'rw_connect_job_missing', 'Job not found.', 404 );
		}

		return array( 200, self::public_job( $job ) );
	}

	/**
	 * Entitlement, tenant and capability checks. Writes also need
	 * writes_allowed. Fails closed when the portal cannot answer.
	 *
	 * @param int    $site_id Portal site.
	 * @param int    $tenant_id Tenant.
	 * @param string $capability Capability.
	 * @param bool   $fresh Bypass the entitlement cache.
	 * @return true|WP_Error
	 */
	public static function authorise( $site_id, $tenant_id, $capability, $fresh ) {
		$entitlement = RW_Maint_Portal_Client::entitlement( $site_id, $fresh );
		if ( is_wp_error( $entitlement ) ) {
			return self::error( 'rw_connect_entitlement_unavailable', 'The site\'s entitlement could not be confirmed.', 503 );
		}
		if ( (int) $entitlement['tenant_id'] !== (int) $tenant_id ) {
			return self::error( 'rw_connect_tenant_mismatch', 'This site does not belong to that customer.', 403 );
		}
		$state = isset( $entitlement['capabilities'][ $capability ] ) ? (string) $entitlement['capabilities'][ $capability ] : 'unknown';
		if ( 'enabled' !== $state ) {
			return self::error( 'rw_connect_capability_unavailable', 'This site cannot perform that action (' . $state . ').', 409 );
		}
		if ( ! empty( self::CAPABILITIES[ $capability ] ) && empty( $entitlement['writes_allowed'] ) ) {
			$reasons = isset( $entitlement['reasons'] ) ? (array) $entitlement['reasons'] : array();
			return self::error( 'rw_connect_not_entitled', 'Remote changes are not allowed for this site: ' . implode( ', ', $reasons ) . '.', 403 );
		}

		return true;
	}

	/**
	 * @param array<string,mixed>|null $job Row.
	 * @return array<string,mixed>
	 */
	public static function public_job( $job ) {
		if ( ! is_array( $job ) ) {
			return array();
		}
		$result = isset( $job['result'] ) && is_string( $job['result'] ) ? json_decode( $job['result'], true ) : null;

		return array(
			'schema'         => 'connect.job/v1',
			'job_id'         => (string) $job['job_id'],
			'state'          => (string) $job['state'],
			'capability'     => (string) $job['capability'],
			'portal_site_id' => (int) $job['portal_site_id'],
			'attempts'       => isset( $job['attempts'] ) ? (int) $job['attempts'] : 0,
			'error_code'     => isset( $job['error_code'] ) && '' !== (string) $job['error_code'] ? (string) $job['error_code'] : null,
			'result'         => is_array( $result ) ? $result : null,
			'created_at'     => self::iso_time( isset( $job['created_at'] ) ? $job['created_at'] : '' ),
			'finished_at'    => self::iso_time( isset( $job['finished_at'] ) ? $job['finished_at'] : '' ),
		);
	}

	/**
	 * Stored UTC 'Y-m-d H:i:s' as RFC 3339, or null when empty.
	 *
	 * @param mixed $value Stored time.
	 * @return string|null
	 */
	public static function iso_time( $value ) {
		$value = (string) $value;
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}
		$time = strtotime( $value . ' UTC' );

		return false === $time ? null : gmdate( 'Y-m-d\\TH:i:s\\Z', $time );
	}

	/**
	 * @return string 26 lowercase hex characters.
	 */
	public static function new_job_id() {
		return bin2hex( random_bytes( 13 ) );
	}

	/**
	 * @param string $job_id Job.
	 * @param int    $delay Seconds.
	 * @return void
	 */
	private static function enqueue( $job_id, $delay = 0 ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + (int) $delay, self::RUN_HOOK, array( 'job_id' => $job_id ), self::AS_GROUP );
			return;
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + (int) $delay, self::RUN_HOOK, array( $job_id ) );
		}
	}

	/**
	 * @param array<string,mixed>      $job Row.
	 * @param string                   $state Final state.
	 * @param string                   $error_code Error code.
	 * @param array<string,mixed>|null $result Result.
	 * @return string
	 */
	private static function finish( array $job, $state, $error_code, $result ) {
		$json = null === $result ? null : (string) wp_json_encode( $result );
		if ( null !== $json && strlen( $json ) > self::MAX_RESULT ) {
			$json = (string) wp_json_encode( array( 'truncated' => true ) );
		}
		$fields = array( 'finished_at' => gmdate( 'Y-m-d H:i:s' ), 'error_code' => (string) $error_code );
		if ( null !== $json ) {
			$fields['result'] = $json;
		}
		self::store()->transition( $job['job_id'], array( 'executing' ), $state, $fields );
		self::audit( 'connect_job_' . $state, $job, '' !== $error_code ? array( 'error_code' => $error_code ) : array() );

		return $state;
	}

	/**
	 * @param string $code Code.
	 * @param string $message Message.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	/**
	 * @param string              $event Event.
	 * @param array<string,mixed> $job Job.
	 * @param array<string,mixed> $extra Extra.
	 * @return void
	 */
	private static function audit( $event, array $job, array $extra = array() ) {
		if ( ! class_exists( 'RW_Maint_Audit' ) ) {
			return;
		}
		RW_Maint_Audit::log(
			$event,
			array_merge(
				array(
					'portal_site_id' => (int) $job['portal_site_id'],
					'user_id'        => (int) $job['tenant_id'],
					'job_id'         => (string) $job['job_id'],
					'capability'     => (string) $job['capability'],
				),
				$extra
			)
		);
	}
}
