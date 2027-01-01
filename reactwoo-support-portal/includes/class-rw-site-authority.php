<?php
/**
 * Portal side of the security-finding authority fence
 * (connect.security-authority/v1; ChatGPT decisions on MainWP #105,
 * issuecomments 8220652377 and 8228069097).
 *
 * DORMANT: no route, no event, no fence calls current() or is_current().
 * Writers only record transitions and epochs. Nothing is provisioned until
 * provision() is called, so every read holds until then.
 *
 * Model
 * - Transitions: every authority-changing writer opens a durable,
 *   writer-owned transition row (random token) and raises the site epoch
 *   BEFORE changing the source, then after the change raises it again and
 *   deletes ONLY its own token. While any transition row exists for the site
 *   (or for the portal, row 0) reads deny with authority_transition. A crash
 *   leaves the row, so the site stays denied. Age is detection only
 *   (abandoned_transitions()); nothing deletes a transition automatically,
 *   because a stalled writer could still resume (ChatGPT, #105
 *   issuecomment-8247322746). Owned/fenced recovery is a proposal.
 * - A writer that cannot commit its transition does not change the source:
 *   RW_Sites and security settings refuse, option updates are aborted. Only
 *   writers that cannot be stopped (option add/delete, Woo saves) fall back
 *   to degrading every read.
 * - Epochs are never reused: every site raise takes the next value of one
 *   portal-wide counter (row 0 "issued"), so a deleted site row comes back
 *   above every epoch ever issued.
 * - Portal row 0 holds the portal epoch, the pause-state fingerprint, the
 *   counter and the credential generation, read together. The generation is
 *   derived from the installation's actual portal-API key
 *   (RW_SECURITY_CORE_KEY), so rotating the key is what makes a new
 *   generation. A missing, corrupt or degraded portal state, or a key that
 *   no longer matches the provisioned generation, holds everything until an
 *   explicit provision(); after loss, restore or degradation that requires
 *   a rotated key first.
 * - Reads load the site row and its subscription themselves, verify the
 *   subscription is the site's and belongs to the site's customer, read
 *   pause / profile / security settings fresh from the database, then
 *   re-read both rows and the transitions and retry if anything moved.
 *   Drift from writers that bypassed the hooks is reconciled by
 *   compare-and-swap on epoch AND fingerprint (no ABA).
 *
 * A remote read of this is a preflight only. The commit fence must lock
 * row 0, then the site row, in Flow's own transaction (ChatGPT owns that).
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Site_Authority {

	const SCHEMA       = 'connect.security-authority/v1';
	const PORTAL_ROW   = 0;
	const TRIES        = 5;
	const MAX_EPOCH    = 9007199254740991; // 2^53 - 1: exact in JSON and PHP.
	const STALE        = 900;
	const DEGRADED     = 'rw_site_authority_degraded';
	const PAUSE        = 'rw_portal_remote_actions_paused';
	const PROFILE      = '/^rw_site_profile_([1-9][0-9]{0,15})$/';
	const CAPABILITY   = 'security.native_policy';
	const UUID         = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
	const NIL_UUID     = '00000000-0000-0000-0000-000000000000';
	const GENERATION   = '/^[0-9a-f]{32}$/';
	const NIL_GEN      = '00000000000000000000000000000000';

	/** Bounded reason codes, in this order. */
	const REASONS = array( 'authority_transition', 'authority_unavailable', 'credential_unprovisioned', 'installation_unknown', 'no_maintenance_plan', 'no_site_profile', 'portal_paused', 'security_not_enabled', 'site_not_connected', 'subscription_not_active' );

	/** Managed-site columns whose change alters a site's authority. */
	const AUTHORITY_COLUMNS = array( 'status', 'connection_state', 'user_id', 'subscription_id', 'site_url', 'fingerprint', 'maint_site_id', 'enroll_url_override' );

	/** Security settings columns whose change alters a site's authority. */
	const SECURITY_COLUMNS = array( 'enabled', 'connector_state' );

	/** Stamp fields compared by is_current(). */
	const BINDING = array( 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'credential_generation' );

	/** @var callable|null fn( string $name, mixed $default ): mixed. Tests only; default reads wp_options directly. */
	public static $option_reader = null;

	/** @var callable|null fn(): string. Tests only; default reads RW_SECURITY_CORE_KEY. */
	public static $key_reader = null;

	/** @var callable|null fn( int $id ): object|null. Tests only; default wcs_get_subscription(). */
	public static $subscription_loader = null;

	/** @var array<string,array<int,array{0:int,1:string|false}>> Hook-opened transitions, by key. */
	private static $open = array();

	// ------------------------------------------------------------------
	// Hooks (writers outside RW_Sites and RW_Security_Assessments)
	// ------------------------------------------------------------------

	/** @return void */
	public static function register() {
		add_action( 'add_option', array( __CLASS__, 'before_add_option' ), PHP_INT_MAX, 1 );
		add_action( 'added_option', array( __CLASS__, 'after_option' ), 0, 1 );
		add_filter( 'pre_update_option', array( __CLASS__, 'before_update_option' ), PHP_INT_MAX, 3 );
		add_action( 'updated_option', array( __CLASS__, 'after_option' ), 0, 1 );
		add_action( 'delete_option', array( __CLASS__, 'before_delete_option' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_option', array( __CLASS__, 'after_option' ), 0, 1 );
		foreach ( array( 'subscription', 'order' ) as $type ) {
			add_action( "woocommerce_before_{$type}_object_save", array( __CLASS__, 'before_subscription_save' ), PHP_INT_MAX, 1 );
			add_action( "woocommerce_after_{$type}_object_save", array( __CLASS__, 'after_subscription_save' ), 0, 1 );
		}
		// QA M2: an option write whose after-hook never fires (update_option()
		// returns early when the stored row is already current) is closed at
		// the end of the request. Nothing is scheduled: no cron, no automatic
		// recovery.
		add_action( 'shutdown', array( __CLASS__, 'close_finished_options' ), 0, 0 );
		if ( self::fenced_writers() && class_exists( 'RW_Authority_Publisher' ) ) {
			add_action( 'shutdown', array( 'RW_Authority_Publisher', 'woo_shutdown' ), 0, 0 );
		}
		// Decision RW-AUTH-2026-12-31-03 A: fence whole scheduled WCS actions
		// (renewals, retries, expiry, trial end). With the publisher missing
		// they are deferred, never run unfenced.
		if ( self::fenced_writers() && class_exists( 'RW_Authority_Scheduled' ) ) {
			RW_Authority_Scheduled::register();
		}
		// An earlier draft (caab3cf) scheduled automatic recovery; drop any
		// leftover event so nothing ever fires it (QA Round 4 note).
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_clear_scheduled_hook' ) && false !== wp_next_scheduled( 'rw_site_authority_recover' ) ) {
			wp_clear_scheduled_hook( 'rw_site_authority_recover' );
		}
	}

	/**
	 * At shutdown, close transitions opened for option writes. An option write
	 * is one autocommit statement made inside the update_option() call, which
	 * has returned by the time the request shuts down, so its source write is
	 * conclusively finished or abandoned. Subscription saves are not closed
	 * here: a save that never reached its after-hook (an exception, an open
	 * datastore transaction) has an uncertain source, so it keeps its denial.
	 *
	 * @return void
	 */
	public static function close_finished_options() {
		foreach ( array_keys( self::$open ) as $key ) {
			if ( 0 === strpos( (string) $key, 'option:' ) ) {
				self::close( (string) $key );
			}
		}
	}

	/**
	 * Which authority row an option belongs to, or null.
	 *
	 * @param mixed $option Option name.
	 * @return int|null
	 */
	public static function option_row( $option ) {
		if ( self::PAUSE === $option ) {
			return self::PORTAL_ROW;
		}
		if ( is_string( $option ) && 1 === preg_match( self::PROFILE, $option, $m ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/**
	 * @param string $option Option.
	 * @return void
	 */
	public static function before_add_option( $option ) {
		$row = self::option_row( $option );
		if ( null !== $row && false === self::open( 'option:' . $option, $row ) ) {
			self::degrade(); // An add cannot be stopped from here.
		}
	}

	/**
	 * Runs last on pre_update_option and mirrors update_option()'s own early
	 * returns, so a transition opens only when a write will happen.
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option.
	 * @param mixed  $old_value Old value.
	 * @return mixed Unchanged.
	 */
	public static function before_update_option( $value, $option, $old_value ) {
		$row = self::option_row( $option );
		if ( null === $row || false === $old_value || $value === $old_value || maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
			return $value; // Not ours, an add (the add_option hooks open it), or unchanged (no write).
		}
		if ( false === self::open( 'option:' . $option, $row ) ) {
			return $old_value; // Could not fence: update_option() then writes nothing.
		}
		return $value;
	}

	/**
	 * @param string $option Option.
	 * @return void
	 */
	public static function before_delete_option( $option ) {
		$row = self::option_row( $option );
		if ( null !== $row && false === self::open( 'option:' . $option, $row ) ) {
			self::degrade(); // A delete cannot be stopped from here.
		}
	}

	/**
	 * @param string $option Option.
	 * @return void
	 */
	public static function after_option( $option ) {
		self::close( 'option:' . (string) $option );
	}

	/**
	 * @param mixed $subscription Order or subscription being saved.
	 * @return void
	 */
	public static function before_subscription_save( $subscription ) {
		$id = self::subscription_id_of( $subscription );
		if ( $id > 0 && self::fenced_writers() ) {
			// Decision RW-AUTH-2026-12-31-02 (dormant switch): shared deny and a
			// live-request lease, or the save is aborted (throws).
			if ( ! class_exists( 'RW_Authority_Publisher' ) ) {
				throw new Exception( 'rw_authority_unavailable' );
			}
			RW_Authority_Publisher::woo_before_save( $id, $subscription );
			return;
		}
		if ( $id > 0 ) {
			foreach ( self::sites_of_subscription( $id ) as $site_id ) {
				if ( false === self::open( 'subscription:' . $id, $site_id ) ) {
					self::degrade(); // A Woo save cannot be stopped from here.
				}
			}
		}
	}

	/**
	 * @param mixed $subscription Order or subscription saved.
	 * @return void
	 */
	public static function after_subscription_save( $subscription ) {
		$id = self::subscription_id_of( $subscription );
		if ( $id > 0 && self::fenced_writers() ) {
			if ( class_exists( 'RW_Authority_Publisher' ) ) {
				RW_Authority_Publisher::woo_after_save( $id );
			}
			return;
		}
		if ( $id > 0 ) {
			self::close( 'subscription:' . $id );
		}
	}

	// ------------------------------------------------------------------
	// Transitions
	// ------------------------------------------------------------------

	/**
	 * Fenced writers switch (decision RW-AUTH-2026-12-31-01 D1, dormant).
	 * Off unless RW_AUTHORITY_FENCED_WRITERS is defined true in wp-config.
	 * When on, RW_Sites and security settings authority writes go through
	 * RW_Authority_Publisher (deny-first on the shared rows) and are refused
	 * if it is not loaded.
	 *
	 * @return bool
	 */
	public static function fenced_writers() {
		return defined( 'RW_AUTHORITY_FENCED_WRITERS' ) && true === constant( 'RW_AUTHORITY_FENCED_WRITERS' );
	}

	/**
	 * Whether an RW_Sites update changes authority.
	 *
	 * @param array<string,mixed> $data Columns being written.
	 * @return bool
	 */
	public static function touches_authority( array $data ) {
		return array() !== array_intersect( array_keys( $data ), self::AUTHORITY_COLUMNS );
	}

	/**
	 * Open a transition: commit the denial (token row), then raise the
	 * epoch, before the caller changes the source.
	 *
	 * @param int $row_id Site, or 0 for the portal.
	 * @return string|false Token; '' when unprovisioned (nothing to fence);
	 *                      false when the transition could not be committed
	 *                      (the caller must not change the source).
	 */
	public static function begin( $row_id ) {
		global $wpdb;
		$row_id = (int) $row_id;
		if ( $row_id < 0 ) {
			return false;
		}
		$portal = self::row( self::PORTAL_ROW );
		if ( null === $portal ) {
			// Unprovisioned (or portal row lost): every read already holds and
			// no stamp can outlive the next provision(), so there is nothing
			// to fence and nothing is recorded.
			return '';
		}
		$token = bin2hex( random_bytes( 16 ) );
		$t     = RW_DB::table( 'site_authority_transitions' );
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (token, site_id, started_at) VALUES (%s, %d, %s)", $token, $row_id, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( 1 !== (int) $ok ) {
			self::degrade();
			return false; // Never let the source change on a degraded flag alone (ChatGPT, 8247288220).
		}
		if ( ! self::raise( $row_id ) ) {
			self::degrade(); // The token row alone already denies this site.
		}
		return $token;
	}

	/**
	 * Close a transition once the source change is committed: raise the
	 * epoch, then delete only this writer's token.
	 *
	 * @param int          $row_id Site, or 0 for the portal.
	 * @param string|false $token  From begin().
	 * @return void
	 */
	public static function end( $row_id, $token ) {
		global $wpdb;
		if ( '' === $token && null === self::row( self::PORTAL_ROW ) ) {
			return; // Unprovisioned: begin() recorded nothing.
		}
		if ( ! self::raise( (int) $row_id ) ) {
			self::degrade();
			return; // Keep the token: the site stays denied until recovery.
		}
		if ( is_string( $token ) && 1 === preg_match( self::GENERATION, $token ) ) {
			$t = RW_DB::table( 'site_authority_transitions' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE token = %s AND site_id = %d", $token, (int) $row_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		}
	}

	/**
	 * Open transitions for every site of a subscription (bulk writers).
	 *
	 * @param int $subscription_id Subscription.
	 * @return array<int,array{0:int,1:string|false}>|false Opened transitions, or false when one could not be fenced at all (nothing stays open; do not write).
	 */
	public static function begin_subscription( $subscription_id ) {
		$opened = array();
		foreach ( self::sites_of_subscription( (int) $subscription_id ) as $site_id ) {
			$token = self::begin( $site_id );
			if ( false === $token ) {
				self::end_all( $opened );
				return false;
			}
			$opened[] = array( $site_id, $token );
		}
		return $opened;
	}

	/**
	 * @param array<int,array{0:int,1:string|false}> $opened From begin_subscription().
	 * @return void
	 */
	public static function end_all( array $opened ) {
		foreach ( $opened as $t ) {
			self::end( $t[0], $t[1] );
		}
	}

	/**
	 * Detection only: transitions older than $older_than seconds. Nothing
	 * is deleted or granted; age is not proof that the writer cannot still
	 * commit. Owned/fenced recovery is proposed separately.
	 *
	 * @param int      $older_than Seconds (at least 60).
	 * @param int|null $now        Unix time.
	 * @return array<int,array{site_id:int,age:int}>|null Null on storage failure.
	 */
	public static function abandoned_transitions( $older_than = self::STALE, $now = null ) {
		global $wpdb;
		$now  = null === $now ? time() : (int) $now;
		$t    = RW_DB::table( 'site_authority_transitions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT site_id, started_at FROM {$t} WHERE started_at < %s ORDER BY started_at", gmdate( 'Y-m-d H:i:s', $now - max( 60, (int) $older_than ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( 'site_id' => (int) $r['site_id'], 'age' => $now - (int) strtotime( (string) $r['started_at'] . ' UTC' ) );
		}
		return $out;
	}

	/**
	 * The credential generation of the installation's actual portal-API key:
	 * HMAC-SHA256 over the installation id, first 32 hex. Security Core,
	 * which holds the same key, can compute the same value; rotating the key
	 * is what makes a new generation. '' when the key or installation id is
	 * missing.
	 *
	 * @return string
	 */
	public static function key_generation() {
		$key          = is_callable( self::$key_reader ) ? (string) call_user_func( self::$key_reader ) : ( defined( 'RW_SECURITY_CORE_KEY' ) && is_string( constant( 'RW_SECURITY_CORE_KEY' ) ) ? (string) constant( 'RW_SECURITY_CORE_KEY' ) : '' );
		$installation = class_exists( 'RW_Security_Submissions' ) ? RW_Security_Submissions::installation_id() : '';
		if ( strlen( $key ) < 32 || 1 !== preg_match( self::UUID, $installation ) ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', 'connect.security-authority/v1 credential generation|' . $installation, $key ), 0, 32 );
	}

	/**
	 * Provision the portal row with the current key's generation, then clear
	 * the degraded flag. Explicit operator action only; nothing calls it.
	 *
	 * - First provisioning (empty table): allowed.
	 * - Otherwise the stored generation must differ from the current key's:
	 *   after loss, restore or degradation, rotate RW_SECURITY_CORE_KEY first,
	 *   so every earlier stamp is dead. A lost portal row with site rows still
	 *   present also needs $key_rotated, the operator's statement that the key
	 *   was rotated since those rows were written.
	 *
	 * @param bool $key_rotated Operator: the key was rotated after the loss.
	 * @return string|false The provisioned generation, or false.
	 */
	public static function provision( $key_rotated = false ) {
		global $wpdb;
		$t   = RW_DB::table( 'site_authority' );
		$gen = self::key_generation();
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( '' === $gen ) {
			return false; // No usable portal-API key or installation id.
		}
		$p = self::row( self::PORTAL_ROW );
		if ( false === $p ) {
			return false; // Unreadable or corrupt portal row: repair first.
		}
		if ( null === $p ) {
			$max = $wpdb->get_var( "SELECT MAX(epoch) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( null !== $max && ! $key_rotated ) {
				return false; // Rows survive a lost portal row: rotate the key, then confirm.
			}
			$max = is_numeric( $max ) ? (int) $max : 0;
			$ok  = $wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (site_id, epoch, fingerprint, credential_generation, issued, updated_at) VALUES (0, %d, '', %s, %d, %s)", $max + 1, $gen, $max + 1, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( 1 !== (int) $ok ) {
				return false;
			}
		} else {
			if ( hash_equals( $p['credential_generation'], $gen ) ) {
				return false; // Same key: rotate RW_SECURITY_CORE_KEY before re-provisioning.
			}
			$token = self::begin( self::PORTAL_ROW );
			if ( false === $token ) {
				return false;
			}
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET credential_generation = %s, updated_at = %s WHERE site_id = 0", $gen, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			self::end( self::PORTAL_ROW, $token );
			if ( 1 !== (int) $ok ) {
				return false;
			}
		}
		delete_option( self::DEGRADED );
		return $gen;
	}

	// ------------------------------------------------------------------
	// Reads
	// ------------------------------------------------------------------

	/**
	 * Authority snapshot for a site, from facts this method loads itself.
	 * Null when no bound snapshot can be given: invalid or unknown site,
	 * missing customer or subscription id, unprovisioned or degraded portal,
	 * storage failure, corrupt rows.
	 *
	 * @param mixed    $site_id Portal site id (positive integer or its decimal string).
	 * @param int|null $now     Unix time.
	 * @return array<string,mixed>|null
	 */
	public static function current( $site_id, $now = null ) {
		$site_id = self::id( $site_id );
		if ( null === $site_id || '' !== (string) self::fresh_option( self::DEGRADED, '' ) ) {
			return null;
		}
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$state = self::state( $site_id );
			if ( null === $state ) {
				return null;
			}
			if ( null === $state['site'] ) {
				if ( ! self::raise( $site_id ) ) {
					return null; // raise() creates it above every issued epoch.
				}
				continue;
			}
			$facts = self::facts( $site_id, $now );
			if ( null === $facts ) {
				return null;
			}
			if ( self::state( $site_id ) !== $state ) {
				continue; // A writer moved between the two reads.
			}
			$p = $state['portal'];
			$s = $state['site'];
			if ( ! $state['transition'] ) {
				if ( $p['fingerprint'] !== $facts['portal_fingerprint'] ) {
					self::reconcile( self::PORTAL_ROW, $p, $facts['portal_fingerprint'] );
					continue;
				}
				if ( $s['fingerprint'] !== $facts['fingerprint'] ) {
					self::reconcile( $site_id, $s, $facts['fingerprint'] );
					continue;
				}
			}

			return self::snapshot( $facts, $s['epoch'], $p, $state['transition'] );
		}

		return null;
	}

	/**
	 * Preflight: the stamp is bound to the current authority and allows
	 * writes. Not a commit fence by itself.
	 *
	 * @param mixed               $site_id Portal site id.
	 * @param array<string,mixed> $stamp   Fields from an earlier snapshot.
	 * @param int|null            $now     Unix time.
	 * @return bool
	 */
	public static function is_current( $site_id, $stamp, $now = null ) {
		if ( ! self::valid_stamp( $stamp ) ) {
			return false;
		}
		$cur = self::current( $site_id, $now );
		if ( null === $cur || true !== $cur['writes_allowed'] ) {
			return false;
		}
		foreach ( self::BINDING as $k ) {
			if ( $stamp[ $k ] !== $cur[ $k ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Fresh facts for the shared grant publisher (RW_Authority_Publisher):
	 * the same rules as current(), without epochs, transitions or the
	 * credential generation, which live on the shared rows. Null when the
	 * site cannot be bound (unknown site, invalid customer or subscription
	 * id) or storage failed.
	 *
	 * @param mixed $site_id Site id.
	 * @return array{tenant_id:int,subscription_id:int,installation_id:string,security_enabled:bool,writes_allowed:bool,paused:bool,fingerprint:string}|null
	 */
	public static function publisher_facts( $site_id ) {
		$site_id = self::id( $site_id );
		if ( null === $site_id ) {
			return null;
		}
		$f = self::facts( $site_id, null );
		if ( null === $f || null === $f['tenant_id'] || null === $f['subscription_id'] ) {
			return null;
		}
		$known = 1 === preg_match( self::UUID, (string) $f['installation_id'] ) && self::NIL_UUID !== $f['installation_id'];
		return array(
			'tenant_id'        => (int) $f['tenant_id'],
			'subscription_id'  => (int) $f['subscription_id'],
			'installation_id'  => $known ? (string) $f['installation_id'] : '',
			'security_enabled' => (bool) $f['security_enabled'],
			'writes_allowed'   => $known && array() === $f['reasons'] && $f['security_enabled'],
			'paused'           => (bool) $f['paused'],
			'fingerprint'      => (string) $f['fingerprint'],
		);
	}

	/**
	 * Strict shape of a stamp (types and ranges), checked before any lookup.
	 *
	 * @param mixed $stamp Stamp.
	 * @return bool
	 */
	public static function valid_stamp( $stamp ) {
		if ( ! is_array( $stamp ) ) {
			return false;
		}
		foreach ( self::BINDING as $k ) {
			if ( ! array_key_exists( $k, $stamp ) ) {
				return false;
			}
		}
		foreach ( array( 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch' ) as $k ) {
			if ( ! is_int( $stamp[ $k ] ) || $stamp[ $k ] < 1 || $stamp[ $k ] > self::MAX_EPOCH ) {
				return false;
			}
		}
		return is_string( $stamp['installation_id'] ) && 1 === preg_match( self::UUID, $stamp['installation_id'] ) && self::NIL_UUID !== $stamp['installation_id']
			&& is_string( $stamp['credential_generation'] ) && 1 === preg_match( self::GENERATION, $stamp['credential_generation'] ) && self::NIL_GEN !== $stamp['credential_generation'];
	}

	/**
	 * Which database server/schema and engines hold the authority rows,
	 * without disclosing names: lets operators compare with the database
	 * Flow's own PDO uses before any fence is wired (ChatGPT P0-5).
	 * Read-only.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function storage_report() {
		global $wpdb;
		$id = $wpdb->get_var( "SELECT SHA2(CONCAT(@@hostname, ':', @@port, '/', DATABASE()), 256)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only diagnostics.
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $id ) ) {
			return null;
		}
		$engines = array();
		foreach ( array( 'site_authority', 'site_authority_transitions', 'managed_sites', 'security_sites' ) as $name ) {
			$engines[ $name ] = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', RW_DB::table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only diagnostics.
		}
		return array(
			'storage_id' => $id,
			'engines'    => $engines,
			'all_innodb' => array() === array_diff( array_values( $engines ), array( 'InnoDB' ) ),
		);
	}

	// ------------------------------------------------------------------
	// Internals
	// ------------------------------------------------------------------

	/**
	 * Portal row, site row and whether any transition is open, in lock order.
	 *
	 * @param int $site_id Site.
	 * @return array{portal:array<string,mixed>,site:array<string,mixed>|null,transition:bool}|null
	 */
	private static function state( $site_id ) {
		global $wpdb;
		$p = self::row( self::PORTAL_ROW );
		if ( ! is_array( $p ) ) {
			return null; // Unprovisioned, corrupt or unreadable portal state holds everything.
		}
		$s = self::row( $site_id );
		if ( false === $s ) {
			return null;
		}
		$t = RW_DB::table( 'site_authority_transitions' );
		$n = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE site_id IN (0, %d)", $site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( null === $n || ! is_numeric( $n ) ) {
			return null;
		}
		return array( 'portal' => $p, 'site' => $s, 'transition' => (int) $n > 0 );
	}

	/**
	 * Facts that decide authority, loaded fresh (never from the caller).
	 *
	 * @param int      $site_id Site.
	 * @param int|null $now     Unix time.
	 * @return array<string,mixed>|null Null when the site is unknown or storage failed.
	 */
	private static function facts( $site_id, $now ) {
		global $wpdb;
		$st   = RW_DB::table( 'managed_sites' );
		$site = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$st} WHERE id = %d", $site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- authority reads bypass caches.
		if ( ! is_object( $site ) || (int) $site->id !== $site_id ) {
			return null;
		}
		$tenant = self::id( (string) $site->user_id );
		$sub_id = self::id( (string) $site->subscription_id );
		unset( $now ); // Authority has no time-based facts; kept for the reader's signature.
		$sub    = null !== $sub_id ? self::load_subscription( $sub_id ) : null;
		$owned  = null !== $tenant && is_object( $sub )
			&& method_exists( $sub, 'get_id' ) && (int) $sub->get_id() === $sub_id
			&& method_exists( $sub, 'get_customer_id' ) && (int) $sub->get_customer_id() === $tenant;

		// The same rules as connect.entitlement/v1 for plan, subscription and
		// site state, without its support-minute reads.
		$plan = array( 'plan_key' => 'none', 'is_maintenance' => false );
		if ( $owned && class_exists( 'RW_Maintenance_Entitlements' ) ) {
			$resolved = RW_Maintenance_Entitlements::resolve( $sub );
			if ( is_array( $resolved ) ) {
				$plan = $resolved;
			}
		}
		$status     = $owned && method_exists( $sub, 'get_status' ) ? (string) $sub->get_status() : '';
		$site_state = isset( $site->status ) ? (string) $site->status : '';
		$reasons    = array();
		if ( empty( $plan['is_maintenance'] ) ) {
			$reasons[] = 'no_maintenance_plan';
		}
		if ( ! in_array( $status, array( 'active', 'pending-cancel' ), true ) ) {
			$reasons[] = 'subscription_not_active';
		}
		if ( 'connected' !== $site_state ) {
			$reasons[] = 'site_not_connected';
		}
		$profile  = self::fresh_option( 'rw_site_profile_' . $site_id, array() );
		$cap      = '';
		$has_caps = false;
		if ( is_array( $profile ) && isset( $profile['profile']['capabilities'] ) && is_array( $profile['profile']['capabilities'] ) ) {
			foreach ( $profile['profile']['capabilities'] as $c ) {
				if ( is_array( $c ) && isset( $c['id'], $c['state'] ) ) {
					$has_caps = true;
					if ( self::CAPABILITY === $c['id'] ) {
						$cap = (string) $c['state'];
					}
				}
			}
		}
		$sec = self::security_settings( $site_id );
		if ( null === $sec ) {
			return null;
		}
		$paused = ( defined( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED' ) && RW_PORTAL_REMOTE_ACTIONS_PAUSED ) || 1 === (int) self::fresh_option( self::PAUSE, 0 );

		if ( ! $has_caps ) {
			$reasons[] = 'no_site_profile';
		}
		if ( ! $owned ) {
			$reasons[] = 'authority_unavailable'; // No subscription, or not this site's customer's.
		}
		// Security opt-in is its own decision, not the generic entitlement:
		// the owner turned checks on, the connector is not blocked, and the
		// site advertises native policy assessment as enabled. A non-empty
		// profile grants nothing by itself.
		$security = 1 === (int) $sec['enabled'] && ! in_array( (string) $sec['connector_state'], array( 'blocked', 'not_enabled' ), true ) && 'enabled' === $cap;

		$f = array(
			'tenant'       => (int) $tenant,
			'site'         => $site_id,
			'subscription' => (int) $sub_id,
			'owned'        => $owned,
			'url'          => strtolower( rtrim( (string) $site->site_url, '/' ) ), // Full URL: subdirectory installs share a host.
			'site_state'   => $site_state,
			'connection'   => isset( $site->connection_state ) ? (string) $site->connection_state : '',
			'sub_status'   => $status,
			'plan'         => isset( $plan['plan_key'] ) ? (string) $plan['plan_key'] : 'none',
			'reasons'      => self::sorted( $reasons ),
			'security'     => array( (int) $sec['enabled'], (string) $sec['connector_state'], $cap ),
		);

		return array(
			'site_id'            => $site_id,
			'tenant_id'          => $tenant,
			'subscription_id'    => $sub_id,
			'reasons'            => $reasons,
			'security_enabled'   => $security,
			'paused'             => $paused,
			'installation_id'    => class_exists( 'RW_Security_Submissions' ) ? RW_Security_Submissions::installation_id() : '',
			'fingerprint'        => hash( 'sha256', (string) wp_json_encode( $f ) ),
			'portal_fingerprint' => $paused ? 'paused' : 'running',
		);
	}

	/**
	 * @param array<string,mixed> $facts      Facts.
	 * @param int                 $site_epoch Site epoch.
	 * @param array<string,mixed> $portal     Portal row.
	 * @param bool                $transition A transition is open.
	 * @return array<string,mixed>|null
	 */
	private static function snapshot( array $facts, $site_epoch, array $portal, $transition ) {
		if ( null === $facts['tenant_id'] || null === $facts['subscription_id'] ) {
			return null; // Unbound: no typed snapshot without valid identifiers.
		}
		$installation = (string) $facts['installation_id'];
		$known        = 1 === preg_match( self::UUID, $installation ) && self::NIL_UUID !== $installation;
		$generation   = (string) $portal['credential_generation'];
		$current_key  = self::key_generation();
		// The provisioned generation must still be the actual key's: a rotated
		// (or removed) key denies until provision() publishes the new one.
		$provisioned  = 1 === preg_match( self::GENERATION, $generation ) && self::NIL_GEN !== $generation && '' !== $current_key && hash_equals( $current_key, $generation );
		$reasons      = $facts['reasons'];
		foreach ( array(
			'authority_transition'     => $transition,
			'installation_unknown'     => ! $known,
			'credential_unprovisioned' => ! $provisioned,
			'security_not_enabled'     => ! $facts['security_enabled'],
			'portal_paused'            => $facts['paused'],
		) as $code => $deny ) {
			if ( $deny ) {
				$reasons[] = $code;
			}
		}
		$reasons = self::sorted( $reasons );

		return array(
			'schema'                => self::SCHEMA,
			'installation_id'       => $known ? $installation : self::NIL_UUID,
			'portal_site_id'        => (int) $facts['site_id'],
			'tenant_id'             => (int) $facts['tenant_id'],
			'subscription_id'       => (int) $facts['subscription_id'],
			'site_epoch'            => (int) $site_epoch,
			'portal_epoch'          => (int) $portal['epoch'],
			'portal_paused'         => (bool) $facts['paused'],
			'credential_generation' => $provisioned ? $generation : self::NIL_GEN,
			'security_enabled'      => (bool) $facts['security_enabled'],
			'writes_allowed'        => array() === $reasons,
			'reasons'               => $reasons,
		);
	}

	/**
	 * Raise a row's epoch. Site rows take the next value of the portal-wide
	 * counter (a missing site row is created at it); the portal row raises
	 * its own epoch by one. Never reuses an issued epoch.
	 *
	 * @param int $row_id Row.
	 * @return bool
	 */
	private static function raise( $row_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'site_authority' );
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( self::PORTAL_ROW === $row_id ) {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = epoch + 1, fingerprint = '', updated_at = %s WHERE site_id = 0 AND epoch < %d", $now, self::MAX_EPOCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			return 1 === (int) $n;
		}
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$next = self::next_epoch();
			if ( false === $next ) {
				return false;
			}
			$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = %d, fingerprint = '', updated_at = %s WHERE site_id = %d AND epoch < %d", $next, $now, $row_id, $next ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( 1 === (int) $n ) {
				return true;
			}
			if ( false === $n ) {
				return false;
			}
			$row = self::row( $row_id );
			if ( false === $row ) {
				return false;
			}
			if ( is_array( $row ) ) {
				// QA M1: a writer that drew a later counter value landed first.
				// Its value was drawn after ours, so after this writer's change:
				// the row is already past it, which is all a raise needs.
				if ( $row['epoch'] >= $next ) {
					return true;
				}
				continue;
			}
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (site_id, epoch, fingerprint, credential_generation, issued, updated_at) VALUES (%d, %d, '', '', 0, %s)", $row_id, $next, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table; a lost race retries.
			$wpdb->last_error = '';
			$row              = self::row( $row_id );
			if ( is_array( $row ) && $row['epoch'] >= $next ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Next value of the portal-wide counter: one atomic increment (the
	 * row lock serialises concurrent writers, so none gives up; QA residual
	 * M1), then the value read back. A concurrent writer may increment again
	 * before the read, so two writers can read the same value; that value is
	 * still above every epoch issued before this writer's increment, which is
	 * all raise() needs (it treats a row already at or above it as raised).
	 *
	 * @return int|false
	 */
	private static function next_epoch() {
		global $wpdb;
		$t = RW_DB::table( 'site_authority' );
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET issued = issued + 1 WHERE site_id = 0 AND issued < %d", self::MAX_EPOCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( 1 !== (int) $n ) {
			return false; // Unprovisioned, unreadable or exhausted.
		}
		$issued = $wpdb->get_var( "SELECT issued FROM {$t} WHERE site_id = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( null === $issued || 1 !== preg_match( '/^[1-9][0-9]{0,15}$/', (string) $issued ) || (int) $issued > self::MAX_EPOCH ) {
			return false;
		}
		return (int) $issued;
	}

	/**
	 * Record a fingerprint: the first one at an epoch keeps it; a different
	 * one (drift from a writer that bypassed the hooks) takes a new epoch.
	 * Compare-and-swap on epoch AND fingerprint, so any writer in between wins.
	 *
	 * @param int                 $row_id Row.
	 * @param array<string,mixed> $seen   Row as read.
	 * @param string              $fp     New fingerprint.
	 * @return void
	 */
	private static function reconcile( $row_id, array $seen, $fp ) {
		global $wpdb;
		$t = RW_DB::table( 'site_authority' );
		if ( '' === $seen['fingerprint'] ) {
			$epoch = $seen['epoch'];
		} elseif ( self::PORTAL_ROW === $row_id ) {
			$epoch = $seen['epoch'] + 1;
		} else {
			$epoch = self::next_epoch();
		}
		if ( false === $epoch || $epoch > self::MAX_EPOCH ) {
			self::degrade();
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = %d, fingerprint = %s, updated_at = %s WHERE site_id = %d AND epoch = %d AND fingerprint = %s", $epoch, $fp, gmdate( 'Y-m-d H:i:s' ), $row_id, $seen['epoch'], $seen['fingerprint'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param int $row_id Row (0 = portal).
	 * @return array{epoch:int,fingerprint:string,credential_generation:string}|null|false Null when missing, false on failure or corruption.
	 */
	private static function row( $row_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'site_authority' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT epoch, fingerprint, credential_generation FROM {$t} WHERE site_id = %d", $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( null === $row ) {
			return '' !== (string) $wpdb->last_error ? false : null;
		}
		if ( ! is_array( $row ) || ! isset( $row['epoch'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,15}$/', (string) $row['epoch'] ) || (int) $row['epoch'] > self::MAX_EPOCH ) {
			return false; // Corrupt: epoch 0, negative, fractional or out of range.
		}
		return array(
			'epoch'                 => (int) $row['epoch'],
			'fingerprint'           => (string) $row['fingerprint'],
			'credential_generation' => (string) $row['credential_generation'],
		);
	}

	/**
	 * @param int $site_id Site.
	 * @return array<string,mixed>|null Settings, or null on storage failure.
	 */
	private static function security_settings( $site_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'security_sites' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT enabled, connector_state FROM {$t} WHERE managed_site_id = %d", $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( null === $row ) {
			return '' !== (string) $wpdb->last_error ? null : array( 'enabled' => 0, 'connector_state' => 'unknown' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * An option read from the database, bypassing every cache.
	 *
	 * @phpstan-impure
	 *
	 * @param string $name    Option.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private static function fresh_option( $name, $default ) {
		if ( is_callable( self::$option_reader ) ) {
			return call_user_func( self::$option_reader, $name, $default );
		}
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- authority reads bypass the options cache.
		return null === $v ? $default : maybe_unserialize( $v );
	}

	/**
	 * @param int $id Subscription.
	 * @return object|null
	 */
	private static function load_subscription( $id ) {
		if ( is_callable( self::$subscription_loader ) ) {
			$s = call_user_func( self::$subscription_loader, $id );
		} else {
			self::forget_cached_order( $id );
			$s = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $id ) : null;
		}
		return is_object( $s ) ? $s : null;
	}

	/**
	 * Drop every cached copy of an order/subscription so the next load reads
	 * storage: post caches (CPT) and, on HPOS, WooCommerce's order cache and
	 * the orders-table data store cache (QA M3). Best effort; a failure only
	 * leaves drift detection to the next request.
	 *
	 * @param int $id Order or subscription id.
	 * @return void
	 */
	public static function forget_cached_order( $id ) {
		$id = (int) $id;
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $id );
		}
		if ( ! function_exists( 'wc_get_container' ) ) {
			return;
		}
		try {
			$container = wc_get_container();
			foreach ( array(
				'Automattic\\WooCommerce\\Caches\\OrderCache' => 'remove',
				'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore' => 'clear_cached_data',
			) as $class => $method ) {
				if ( class_exists( $class ) && is_object( $container ) && method_exists( $container, 'get' ) ) {
					$service = $container->get( $class );
					if ( is_object( $service ) && method_exists( $service, $method ) ) {
						$service->$method( 'remove' === $method ? $id : array( $id ) );
					}
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * @param mixed $o Order or subscription.
	 * @return int Subscription id, or 0 when it isn't one.
	 */
	private static function subscription_id_of( $o ) {
		if ( ! is_object( $o ) || ! method_exists( $o, 'get_id' ) ) {
			return 0;
		}
		$is_sub = ( class_exists( 'WC_Subscription' ) && $o instanceof WC_Subscription ) || ( method_exists( $o, 'get_type' ) && 'shop_subscription' === $o->get_type() );
		return $is_sub ? max( 0, (int) $o->get_id() ) : 0;
	}

	/**
	 * @param int $subscription_id Subscription.
	 * @return int[]
	 */
	private static function sites_of_subscription( $subscription_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'managed_sites' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE subscription_id = %d", $subscription_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( ! is_array( $ids ) ) {
			self::degrade();
			return array();
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Open a hook transition under a key (closed by close()).
	 *
	 * @param string $key    Key.
	 * @param int    $row_id Row.
	 * @return string|false From begin().
	 */
	private static function open( $key, $row_id ) {
		$token                = self::begin( $row_id );
		self::$open[ $key ][] = array( $row_id, $token );
		return $token;
	}

	/**
	 * @param string $key Key.
	 * @return void
	 */
	private static function close( $key ) {
		foreach ( self::$open[ $key ] ?? array() as $t ) {
			self::end( $t[0], $t[1] );
		}
		unset( self::$open[ $key ] );
	}

	/**
	 * Every read fails closed until provision(). Never cleared by migration.
	 *
	 * @return bool Whether the flag is committed.
	 */
	private static function degrade() {
		$before = self::fresh_option( self::DEGRADED, '' );
		if ( '' !== (string) $before ) {
			return true;
		}
		update_option( self::DEGRADED, gmdate( 'c' ), false );
		$after = self::fresh_option( self::DEGRADED, null ); // Read back: committed or not.

		return is_scalar( $after ) && '' !== (string) $after;
	}

	/**
	 * Positive safe integer id, or null.
	 *
	 * @param mixed $v Value.
	 * @return int|null
	 */
	private static function id( $v ) {
		if ( is_int( $v ) ) {
			return $v > 0 && $v <= self::MAX_EPOCH ? $v : null;
		}
		if ( is_string( $v ) && 1 === preg_match( '/^[1-9][0-9]{0,15}$/', $v ) && (int) $v <= self::MAX_EPOCH ) {
			return (int) $v;
		}
		return null;
	}

	/**
	 * Unique reasons from the bounded set, in a fixed order; anything else
	 * becomes authority_unavailable.
	 *
	 * @param string[] $reasons Reasons.
	 * @return string[]
	 */
	private static function sorted( array $reasons ) {
		$out = array();
		foreach ( $reasons as $r ) {
			$out[] = in_array( $r, self::REASONS, true ) ? $r : 'authority_unavailable';
		}
		return array_values( array_intersect( self::REASONS, array_unique( $out ) ) );
	}
}
