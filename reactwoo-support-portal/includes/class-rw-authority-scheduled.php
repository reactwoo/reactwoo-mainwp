<?php
/**
 * Fenced scheduled WooCommerce Subscriptions actions (decision
 * RW-AUTH-2026-12-31-03, option A, with Grok's binding conditions 1-7).
 *
 * Dormant: registered only when RW_AUTHORITY_FENCED_WRITERS is on.
 *
 * WooCommerce Subscriptions creates renewal orders, charges and emails in
 * scheduled-action callbacks before (and regardless of) the subscription
 * save, so fencing the save alone cannot stop them (QA #109 D1-R). This class
 * fences the whole action instead:
 *
 *  - At PHP_INT_MIN (before WCS's priority 0 repair path) it takes the deny
 *    and the live-request lease for every subscription the action touches,
 *    reusing RW_Authority_Publisher::woo_before_save(). Inner subscription
 *    saves nest under that lease; renewal-order writes run while the sites
 *    are denied.
 *  - At PHP_INT_MAX it ends the lease and closes the tokens (T3 from fresh
 *    facts) through woo_after_save(). If a callback throws or PHP dies, the
 *    after-hook never runs and the tokens stay denied until an owned
 *    release, under the RW-AUTH-2026-12-31-02 fence gate.
 *  - If the deny or the lease fails, nothing of the action runs: every other
 *    callback of the hook is detached for this run only (restored at the end
 *    of the hook, and again before the next fenced action), nothing is thrown
 *    to Action Scheduler (so the action is not marked failed), and exactly
 *    one deferred copy is scheduled with the same hook, arguments and group,
 *    with bounded backoff. After MAX_ATTEMPTS deferrals it stops, records
 *    defer_exhausted and alerts operators. It never runs unfenced.
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Authority_Scheduled {

	/** Hooks fenced, with the name of their single Action Scheduler argument. */
	const HOOKS = array(
		'woocommerce_scheduled_subscription_payment'           => 'subscription_id',
		'woocommerce_scheduled_subscription_expiration'        => 'subscription_id',
		'woocommerce_scheduled_subscription_end_of_prepaid_term' => 'subscription_id',
		'woocommerce_scheduled_subscription_trial_end'         => 'subscription_id',
		'woocommerce_scheduled_subscription_payment_retry'     => 'order_id',
	);

	/** Default group of WCS scheduled events. */
	const GROUP = 'wc_subscription_scheduled_event';

	/** Deferrals before giving up and alerting. */
	const MAX_ATTEMPTS = 6;

	/** Backoff: BASE * 2^(n-1) seconds, at most CAP. */
	const BACKOFF_BASE = 300;
	const BACKOFF_CAP  = 3600;

	/** Prefix of the per-action deferral counter options (one option per action signature). */
	const ATTEMPTS_OPTION = 'rw_authority_defer_attempts_';

	/** Seconds to wait for the per-action deferral lock. */
	const LOCK_TIMEOUT = 5;

	/** @var array<string,array<int,array{0:callable,1:int,2:int}>> Callbacks detached for a deferred run, by hook. */
	private static $detached = array();

	/** @var array<int,array{hook:string,subs:array<int,int>}> Fenced actions in progress (a stack: actions can nest). */
	private static $open = array();

	/** @var array{group:string,args:array<string,mixed>}|null The Action Scheduler action now running, if any. */
	private static $current = null;

	/** @var callable|null fn( array $subs ): bool. Tests only; default fence_begin(). */
	public static $begin = null;

	/** @var callable|null fn( array $subs ): void. Tests only; default fence_end(). */
	public static $end = null;

	/** @var callable|null fn( string $name, callable $work ): bool. Tests only; default MySQL GET_LOCK. */
	public static $locker = null;

	/** @return void */
	public static function register() {
		foreach ( array_keys( self::HOOKS ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'before' ), PHP_INT_MIN, 1 );
			add_action( $hook, array( __CLASS__, 'after' ), PHP_INT_MAX, 1 );
		}
		add_action( 'action_scheduler_begin_execute', array( __CLASS__, 'begin_execute' ), 10, 1 );
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'end_execute' ), 10, 0 );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'failed_execution' ), 10, 0 );
	}

	/**
	 * Remember the running action's group and arguments, so a deferred copy
	 * is scheduled exactly like it.
	 *
	 * @param int $action_id Action.
	 * @return void
	 */
	public static function begin_execute( $action_id ) {
		self::$current = null;
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		try {
			$action = ActionScheduler::store()->fetch_action( (int) $action_id );
			self::$current = array(
				'group' => (string) $action->get_group(),
				'args'  => (array) $action->get_args(),
			);
		} catch ( Throwable $e ) {
			self::$current = null;
		}
	}

	/** @return void */
	public static function end_execute() {
		self::$current = null;
	}

	/**
	 * A callback threw out of a fenced action: Action Scheduler caught it, so
	 * our after-hook never ran. Keep the tokens denied (owned release only)
	 * and stop treating the action as open; restore detached callbacks.
	 *
	 * @return void
	 */
	public static function failed_execution() {
		self::abandon_open();
		self::restore();
		self::$current = null;
	}

	/**
	 * Earliest callback of a fenced hook.
	 *
	 * @param mixed $id Subscription id, or renewal order id for a payment retry.
	 * @return void
	 */
	public static function before( $id ) {
		$hook = (string) current_action();
		if ( ! isset( self::HOOKS[ $hook ] ) ) {
			return;
		}
		self::restore(); // A previous deferred run whose end we never saw.
		$subs = self::subscriptions( $hook, $id );
		// No subscriptions found (a payment retry whose renewal order cannot
		// be mapped, or mapping unavailable): nothing can be fenced, so the
		// action must not run. Fail closed and defer (ChatGPT review of #111).
		$ok = array() !== $subs && class_exists( 'RW_Authority_Publisher' ) && self::call_begin( $subs );
		if ( $ok ) {
			self::$open[] = array(
				'hook' => $hook,
				'subs' => $subs,
			);
			return;
		}
		self::detach( $hook );
		self::defer( $hook, $id, $subs );
	}

	/**
	 * Last callback of a fenced hook.
	 *
	 * @param mixed $id Argument.
	 * @return void
	 */
	public static function after( $id ) {
		$hook = (string) current_action();
		if ( isset( self::$detached[ $hook ] ) ) {
			self::restore( $hook ); // Deferred run: nothing was fenced.
			return;
		}
		$last = end( self::$open );
		if ( false === $last || $last['hook'] !== $hook ) {
			return;
		}
		array_pop( self::$open );
		self::call_end( $last['subs'] );
		self::forget_attempts( $hook, self::$current ? self::$current['args'] : array( self::HOOKS[ $hook ] => (int) $id ) );
	}

	/**
	 * Subscriptions an action touches.
	 *
	 * @param string $hook Hook.
	 * @param mixed  $id   Argument.
	 * @return array<int,int>
	 */
	public static function subscriptions( $hook, $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return array();
		}
		if ( 'order_id' !== self::HOOKS[ $hook ] ) {
			return array( $id );
		}
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return array();
		}
		$ids = array();
		foreach ( (array) wcs_get_subscriptions_for_renewal_order( $id ) as $key => $sub ) {
			$sid = is_object( $sub ) && method_exists( $sub, 'get_id' ) ? (int) $sub->get_id() : (int) $key;
			if ( $sid > 0 ) {
				$ids[] = $sid;
			}
		}
		sort( $ids );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Deny and lease every subscription, all or nothing. A failure closes
	 * what this action already took: nothing has written yet.
	 *
	 * @param array<int,int> $subs Subscriptions.
	 * @return bool
	 */
	public static function fence_begin( array $subs ) {
		$taken = array();
		foreach ( $subs as $sub ) {
			try {
				RW_Authority_Publisher::woo_before_save( $sub );
			} catch ( Exception $e ) {
				self::fence_end( array_reverse( $taken ) );
				return false;
			}
			$taken[] = $sub;
		}
		return true;
	}

	/**
	 * End the leases and close the tokens from fresh facts.
	 *
	 * @param array<int,int> $subs Subscriptions.
	 * @return void
	 */
	public static function fence_end( array $subs ) {
		foreach ( $subs as $sub ) {
			RW_Authority_Publisher::woo_after_save( $sub );
		}
	}

	/**
	 * @param array<int,int> $subs Subscriptions.
	 * @return bool
	 */
	private static function call_begin( array $subs ) {
		try {
			return (bool) call_user_func( is_callable( self::$begin ) ? self::$begin : array( __CLASS__, 'fence_begin' ), $subs );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * @param array<int,int> $subs Subscriptions.
	 * @return void
	 */
	private static function call_end( array $subs ) {
		call_user_func( is_callable( self::$end ) ? self::$end : array( __CLASS__, 'fence_end' ), $subs );
	}

	/**
	 * Fenced actions whose after-hook will never run: drop them from the
	 * open stack without closing their tokens (fence gate: no automatic
	 * republish). The publisher records them as unfinished.
	 *
	 * @return void
	 */
	private static function abandon_open() {
		while ( array() !== self::$open ) {
			$open = array_pop( self::$open );
			if ( class_exists( 'RW_Authority_Publisher' ) ) {
				foreach ( $open['subs'] as $sub ) {
					RW_Authority_Publisher::woo_abandon( $sub );
				}
			}
		}
	}

	/**
	 * Detach every other callback of the hook for this run only.
	 *
	 * @param string $hook Hook.
	 * @return void
	 */
	private static function detach( $hook ) {
		global $wp_filter;
		if ( ! isset( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
			return;
		}
		$saved = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $cb ) {
				if ( is_array( $cb['function'] ) && __CLASS__ === $cb['function'][0] ) {
					continue;
				}
				$saved[] = array( $cb['function'], (int) $priority, (int) $cb['accepted_args'] );
			}
		}
		foreach ( $saved as $s ) {
			remove_action( $hook, $s[0], $s[1] );
		}
		self::$detached[ $hook ] = $saved;
	}

	/**
	 * Re-attach detached callbacks (one hook, or all).
	 *
	 * @param string|null $hook Hook.
	 * @return void
	 */
	private static function restore( $hook = null ) {
		foreach ( array_keys( self::$detached ) as $h ) {
			if ( null !== $hook && $h !== $hook ) {
				continue;
			}
			foreach ( self::$detached[ $h ] as $s ) {
				add_action( $h, $s[0], $s[1], $s[2] );
			}
			unset( self::$detached[ $h ] );
		}
	}

	/**
	 * Schedule exactly one deferred copy, with bounded backoff. The pending
	 * check, the insert and the counter update run under a per-action
	 * database lock, so overlapping deferrals (an Action Scheduler worker and
	 * an admin "Process renewal", or two workers) cannot both insert or lose
	 * a count (ChatGPT review of #111: check-then-insert race).
	 *
	 * @param string         $hook Hook.
	 * @param mixed          $id   Argument.
	 * @param array<int,int> $subs Subscriptions.
	 * @return void
	 */
	private static function defer( $hook, $id, array $subs ) {
		$args    = self::$current ? self::$current['args'] : array( self::HOOKS[ $hook ] => (int) $id );
		$group   = self::$current && '' !== self::$current['group'] ? self::$current['group'] : self::GROUP;
		$sub     = isset( $subs[0] ) ? $subs[0] : 0;
		$key     = self::signature( $hook, $args );
		$outcome = '';
		$locked  = self::locked(
			$key,
			static function () use ( $hook, $args, $group, $key, &$outcome ) {
				$n = (int) get_option( self::ATTEMPTS_OPTION . $key, 0 );
				if ( $n >= self::MAX_ATTEMPTS ) {
					$outcome = 'defer_exhausted';
					return;
				}
				if ( self::pending( $hook, $args, $group ) ) {
					$outcome = 'action_deferred'; // A pending copy will run it: never two.
					return;
				}
				$delay = (int) min( self::BACKOFF_CAP, self::BACKOFF_BASE * ( 2 ** $n ) );
				$ok    = false;
				if ( function_exists( 'as_schedule_single_action' ) ) {
					try {
						$ok = 0 < (int) as_schedule_single_action( time() + $delay, $hook, $args, $group );
					} catch ( Throwable $e ) {
						$ok = false;
					}
				}
				if ( ! $ok ) {
					$outcome = 'defer_failed';
					return;
				}
				update_option( self::ATTEMPTS_OPTION . $key, $n + 1, false );
				$outcome = 'action_deferred';
			}
		);
		if ( ! $locked ) {
			$outcome = 'defer_failed'; // Could not serialise the deferral: do not insert blind.
		}
		self::record( $sub, $outcome );
		if ( 'action_deferred' !== $outcome ) {
			self::alert( $hook, $args, $outcome );
		}
	}

	/**
	 * Run $work under a per-action MySQL named lock.
	 *
	 * @param string   $key  Action signature.
	 * @param callable $work Critical section.
	 * @return bool Whether the lock was held and the work ran.
	 */
	private static function locked( $key, callable $work ) {
		if ( is_callable( self::$locker ) ) {
			return (bool) call_user_func( self::$locker, 'rw_auth_defer_' . $key, $work );
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		$name = 'rw_auth_defer_' . $key; // 14 + 32 chars, under MySQL's 64.
		$got  = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT ) );
		if ( ! $got ) {
			return false;
		}
		try {
			call_user_func( $work );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		return true;
	}

	/**
	 * Whether a pending (not running) copy exists.
	 *
	 * @param string              $hook  Hook.
	 * @param array<string,mixed> $args  Args.
	 * @param string              $group Group.
	 * @return bool
	 */
	private static function pending( $hook, array $args, $group ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$found = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => $group,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $found );
	}

	/**
	 * @param string              $hook Hook.
	 * @param array<string,mixed> $args Args.
	 * @return void
	 */
	private static function forget_attempts( $hook, array $args ) {
		$option = self::ATTEMPTS_OPTION . self::signature( $hook, $args );
		if ( false !== get_option( $option, false ) ) {
			delete_option( $option );
		}
	}

	/**
	 * @param string              $hook Hook.
	 * @param array<string,mixed> $args Args.
	 * @return string
	 */
	private static function signature( $hook, array $args ) {
		ksort( $args );
		return md5( $hook . '|' . wp_json_encode( $args ) );
	}

	/**
	 * @param int    $sub  Subscription.
	 * @param string $code Event code.
	 * @return void
	 */
	private static function record( $sub, $code ) {
		if ( class_exists( 'RW_Authority_Publisher' ) ) {
			RW_Authority_Publisher::record( (int) $sub, 0, $code );
		}
	}

	/**
	 * Operator alert.
	 *
	 * @param string              $hook Hook.
	 * @param array<string,mixed> $args Args.
	 * @param string              $code Code.
	 * @return void
	 */
	private static function alert( $hook, array $args, $code ) {
		do_action( 'rw_authority_scheduled_action_alert', $hook, $args, $code );
	}
}
