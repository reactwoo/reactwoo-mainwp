<?php
/**
 * Dormant shared-grant publisher for the Flow #15 admission fence
 * (ChatGPT decision on MainWP #105, issuecomment-8249732318; proposal in
 * react-cloud docs/architecture/SECURITY-AUTHORITY-PROVIDER-PUBLISHER.md).
 *
 * NOT LOADED by the portal and not wired to any writer, hook, route,
 * schedule or migration. Nothing here creates or provisions tables; the
 * DDL in schema() is for explicit, isolated fixtures only.
 *
 * The Flow #15 rows are the single shared epoch and grant store:
 *   {prefix}rwf_sec_authority_portal        id=1, portal_epoch, paused, ready, issued, fingerprint
 *   {prefix}rwf_sec_authority_installation  installation_id, credential_generation, enabled
 *   {prefix}rwf_sec_authority_site          grant + fingerprint, open_transitions
 * plus portal-owned:
 *   {prefix}rw_authority_transitions        owned tokens (scope portal|installation|site)
 *   {prefix}rw_authority_generations        every credential generation ever adopted
 *
 * Every authority writer runs mutate() on ONE dedicated, non-persistent,
 * non-reconnecting PDO connection:
 *   T1  lock portal -> installation -> site; commit the shared deny
 *       (site writes_allowed=0 / portal ready=0 / installation enabled=0)
 *       and an owned token. If T1 fails the source is not touched.
 *   T2  lock the writer's own token FOR UPDATE, run the source write on the
 *       same connection, confirm by releasing a savepoint that no implicit
 *       commit happened, commit. A missing token means the writer was
 *       released: roll back, no source change.
 *   T3  lock portal -> installation -> site; delete the own token (only if
 *       it still exists); when no portal, installation or site token is
 *       open for the row, publish a grant from freshly loaded committed
 *       facts, bound to the current portal epoch and key generation.
 * Flow's consumer locks the same rows in the same order, so no admission
 * can see a grant between a writer's T1 and the last close.
 *
 * Recovery is owned and fenced: release() takes the locks in the same
 * order and then the token's lock, so it waits for any writer inside T2;
 * a writer that resumes after release finds its token gone in T2 and
 * aborts. Age never deletes anything (abandoned() only reports).
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Authority_Publisher {

	const MAX        = 9007199254740991;
	const UUID       = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
	const GENERATION = '/^[0-9a-f]{32}$/';
	const SCOPES     = array( 'portal', 'installation', 'site' );

	/** Columns the publisher needs on each shared table (Flow #15 + the four approved additions). */
	const COLUMNS = array(
		'portal'       => array( 'id', 'portal_epoch', 'paused', 'ready', 'issued', 'fingerprint' ),
		'installation' => array( 'installation_id', 'credential_generation', 'enabled' ),
		'site'         => array( 'site_id', 'installation_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'credential_generation', 'security_enabled', 'writes_allowed', 'fingerprint', 'open_transitions' ),
		'transitions'  => array( 'token', 'scope', 'site_id', 'owner', 'phase', 'started_at' ),
		'generations'  => array( 'generation', 'first_used' ),
		'events'       => array( 'id', 'subscription_id', 'site_id', 'code', 'created_at' ),
		'site_tenants' => array( 'site_id', 'tenant_id', 'granted_at', 'retired_at' ),
	);

	/** Writable columns per typed writer (D1: fixed, typed T2 implementations). */
	const SITE_COLUMNS     = array( 'user_id', 'subscription_id', 'site_url', 'site_name', 'status', 'fingerprint', 'maint_site_id', 'connector_version', 'wp_version', 'php_version', 'timezone_string', 'last_seen', 'last_check_at', 'last_sync_at', 'last_reconnect_at', 'enroll_url_override', 'client_name', 'client_email', 'client_company', 'client_phone', 'client_locale', 'report_email', 'report_enabled', 'connection_state', 'connection_method', 'connected_at', 'last_connection_attempt_at', 'connection_error_code', 'connection_error_message', 'connector_protocol', 'mainwp_child_version', 'last_bootstrap_at', 'updated_at' );
	const SECURITY_COLUMNS = array( 'enabled', 'consent_user_id', 'consent_at', 'cadence', 'next_due_at', 'connector_state', 'last_run_id', 'last_success_at', 'consecutive_failures', 'paused_reason', 'created_at', 'updated_at' );

	/** @var callable|null fn(): PDO. Tests only; default connection() builds one from wp-config. */
	public static $pdo_factory = null;

	/** @var callable|null fn( int $site_id ): array|null. Tests only; default RW_Site_Authority::publisher_facts(). */
	public static $facts_loader = null;

	/** @var callable|null fn(): string. Tests only; default RW_Site_Authority::key_generation(). */
	public static $key_generation = null;

	/** @var callable|null fn(): string. Tests only; default RW_Security_Submissions::installation_id(). */
	public static $installation = null;

	/** @var callable|null fn(): bool. Tests only; default RW_Site_Authority's fresh pause read. */
	public static $paused = null;

	/** @var string|null Table prefix. Tests only; default $wpdb->prefix. */
	public static $prefix = null;

	/** @var bool|null Tests only; default: RW_AUTHORITY_MARKER_OUTBOX constant (off). */
	public static $marker_outbox = null;

	/** Canonical stamp schema shared with Flow #15 and API #62. */
	const STAMP_SCHEMA = 'connect.security-authority/v1';

	/** Marker outbox row schema (decision RW-AUTH-2027-01-01-02, piece 1). */
	const MARKER_SCHEMA = 'security.authority-marker/v1';

	/**
	 * Irreversible site retirement (ChatGPT decision on API #74). A schema of
	 * its own: an API that does not know it refuses the batch, and never
	 * mistakes a retirement for an ordinary revoke.
	 */
	const RETIREMENT_SCHEMA = 'security.authority-site-retirement/v1';

	/** Bounded error codes for $last_error (never raw driver messages). */
	const ERRORS = array( 'connection', 'unprovisioned', 'lock_timeout', 'deadlock', 'implicit_commit', 'source_failed', 'released', 'already_closed', 'exhausted', 'historical_key', 'key_mismatch', 'storage', 'unfenced_writer', 'not_maintenance' );

	/** Bounded codes recorded in rw_authority_events for Woo saves. */
	const EVENTS = array( 't1_failed', 'lease_failed', 'token_cancelled', 'lease_lost', 'close_failed', 'save_unfinished', 'action_deferred', 'defer_failed', 'defer_exhausted', 'site_retired' );

	/** Owner prefix of tokens held by a WooCommerce save (an unfenced writer). */
	const WOO_OWNER = 'woo-save:';

	/** Owner prefix of a maintenance window (migrations, direct SQL: unfenced). */
	const MAINTENANCE_OWNER = 'maintenance:';

	/** @var string Last error code from ERRORS ('' after success). */
	public static $last_error = '';

	/** @var callable|null fn( string $step ): void. Tests only: deterministic barriers. */
	public static $barrier = null;

	// ------------------------------------------------------------------
	// Fixture DDL (never run by the plugin)
	// ------------------------------------------------------------------

	/**
	 * @param string $prefix Table prefix.
	 * @return string[] CREATE TABLE statements, InnoDB.
	 */
	public static function schema( $prefix ) {
		if ( ! is_string( $prefix ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,32}$/', $prefix ) ) {
			return array();
		}
		$a = 'CHARACTER SET ascii COLLATE ascii_bin';
		return array(
			"CREATE TABLE {$prefix}rwf_sec_authority_portal (id tinyint unsigned NOT NULL, portal_epoch bigint unsigned NOT NULL, paused tinyint unsigned NOT NULL, ready tinyint unsigned NOT NULL, issued bigint unsigned NOT NULL, fingerprint char(64) {$a} NOT NULL DEFAULT '', PRIMARY KEY (id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rwf_sec_authority_installation (installation_id varchar(36) {$a} NOT NULL, credential_generation varchar(32) {$a} NOT NULL, enabled tinyint unsigned NOT NULL, PRIMARY KEY (installation_id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rwf_sec_authority_site (site_id bigint unsigned NOT NULL, installation_id varchar(36) {$a} NOT NULL, tenant_id bigint unsigned NOT NULL, subscription_id bigint unsigned NOT NULL, site_epoch bigint unsigned NOT NULL, portal_epoch bigint unsigned NOT NULL, credential_generation varchar(32) {$a} NOT NULL, security_enabled tinyint unsigned NOT NULL, writes_allowed tinyint unsigned NOT NULL, fingerprint char(64) {$a} NOT NULL DEFAULT '', open_transitions int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (site_id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rw_authority_transitions (token char(32) {$a} NOT NULL, scope varchar(12) {$a} NOT NULL, site_id bigint unsigned NOT NULL DEFAULT 0, owner varchar(64) {$a} NOT NULL DEFAULT '', phase varchar(10) {$a} NOT NULL DEFAULT 'active', started_at datetime NOT NULL, PRIMARY KEY (token), KEY scope_site (scope, site_id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rw_authority_generations (generation char(32) {$a} NOT NULL, first_used datetime NOT NULL, PRIMARY KEY (generation)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rw_authority_events (id bigint unsigned NOT NULL AUTO_INCREMENT, subscription_id bigint unsigned NOT NULL, site_id bigint unsigned NOT NULL DEFAULT 0, code varchar(32) {$a} NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id), KEY subscription_id (subscription_id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rw_authority_marker_outbox (id bigint unsigned NOT NULL AUTO_INCREMENT, scope varchar(12) {$a} NOT NULL, site_id bigint unsigned NOT NULL DEFAULT 0, state varchar(6) {$a} NOT NULL, payload text {$a} NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB",
			"CREATE TABLE {$prefix}rw_authority_site_tenants (site_id bigint unsigned NOT NULL, tenant_id bigint unsigned NOT NULL, granted_at datetime NOT NULL, retired_at datetime NULL, PRIMARY KEY (site_id)) ENGINE=InnoDB",
		);
	}

	// ------------------------------------------------------------------
	// Writers
	// ------------------------------------------------------------------

	/**
	 * Run one authority-changing source write under the deny-first protocol.
	 *
	 * @param array<string,mixed> $scope  ['type' => 'site', 'site_id' => N] | ['type' => 'portal'] | ['type' => 'installation'].
	 * @param callable            $source fn( PDO $db ): void. Must write ONLY through $db, without DDL or commits.
	 * @param string              $owner  Request id for diagnostics (no authority).
	 * @return bool True only when the source change committed.
	 *
	 * Private (D1): callers use the fixed, typed writers below, never an
	 * arbitrary callback.
	 */
	private static function mutate( array $scope, callable $source, $owner = '' ) {
		$r = self::run( $scope, $source, (string) $owner );
		return true === $r['source'];
	}

	/**
	 * The protocol, reporting each step.
	 *
	 * @param array<string,mixed> $scope  Scope.
	 * @param callable            $source Source write.
	 * @param string              $owner  Owner.
	 * @return array{source:bool,closed:bool}
	 */
	private static function run( array $scope, callable $source, $owner ) {
		self::$last_error = '';
		$out              = array( 'source' => false, 'closed' => false );
		$scope            = self::scope( $scope );
		if ( null === $scope ) {
			self::fail( 'storage' );
			return $out;
		}
		$db = self::connection();
		if ( null === $db ) {
			self::fail( 'connection' );
			return $out;
		}
		$token = self::t1( $db, $scope, $owner );
		if ( false === $token ) {
			return $out; // No shared deny: the source is not touched.
		}
		self::pause( 'after_t1' );
		$done = self::t2( $db, $token, $source );
		if ( 'released' === $done ) {
			self::fail( 'released' );
			return $out; // Recovery took over this writer's transition and closed it.
		}
		$error = self::error_code(); // Set by t2() on failure.
		self::pause( 'before_t3' );
		$out['source'] = true === $done;
		$out['closed'] = self::t3( $db, $scope, $token );
		if ( '' !== $error && $out['closed'] ) {
			self::$last_error = $error; // Keep the T2 failure code.
		}
		return $out;
	}

	/**
	 * Fenced managed-site update (the RW_Sites::update_site path).
	 *
	 * @param int                 $site_id Site.
	 * @param array<string,mixed> $data    Columns.
	 * @return bool
	 */
	public static function update_site( $site_id, array $data ) {
		$site_id = (int) $site_id;
		if ( array() !== array_diff( array_keys( $data ), self::SITE_COLUMNS ) ) {
			self::fail( 'storage' );
			return false; // Only known managed-site columns.
		}
		$table = self::wp_table( 'managed_sites' );
		return self::fenced_update( array( 'type' => 'site', 'site_id' => $site_id ), $table, $data, 'id', $site_id, false, isset( $data['user_id'] ) ? (int) $data['user_id'] : 0 );
	}

	/**
	 * Fenced update of several sites (the RW_Sites subscription-wide
	 * writers): one complete deny-first run per site, in id order.
	 *
	 * @param int[]               $site_ids Sites.
	 * @param array<string,mixed> $data     Columns.
	 * @return int Sites whose change committed.
	 */
	public static function update_sites( array $site_ids, array $data ) {
		$ids = array_values( array_unique( array_map( 'intval', $site_ids ) ) );
		sort( $ids );
		$n = 0;
		foreach ( $ids as $id ) {
			$n += self::update_site( $id, $data ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Fenced security settings write (opt-in, connector state).
	 *
	 * @param int                 $site_id Site.
	 * @param array<string,mixed> $data    Columns.
	 * @return bool
	 */
	public static function set_security( $site_id, array $data ) {
		$site_id = (int) $site_id;
		if ( array() !== array_diff( array_keys( $data ), self::SECURITY_COLUMNS ) ) {
			self::fail( 'storage' );
			return false; // Only known security settings columns.
		}
		$table   = self::wp_table( 'security_sites' );
		return self::fenced_update( array( 'type' => 'site', 'site_id' => $site_id ), $table, $data, 'managed_site_id', $site_id, true );
	}

	/**
	 * Fenced write of an authority option: the remote-actions pause
	 * (portal scope) or a site's capability profile (site scope).
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public static function set_option( $name, $value ) {
		$row = class_exists( 'RW_Site_Authority' ) ? RW_Site_Authority::option_row( $name ) : null;
		if ( null === $row ) {
			return false; // Not an authority option.
		}
		$scope = 0 === $row ? array( 'type' => 'portal' ) : array( 'type' => 'site', 'site_id' => $row );
		$table = self::options_table();
		$ok    = self::mutate(
			$scope,
			static function ( PDO $db ) use ( $table, $name, $value ) {
				$v = function_exists( 'maybe_serialize' ) ? maybe_serialize( $value ) : serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- WordPress's own option format.
				$u = $db->prepare( "UPDATE {$table} SET option_value = ? WHERE option_name = ?" );
				$u->execute( array( (string) $v, $name ) );
				if ( 0 === $u->rowCount() && false === self::stmt( $db, "SELECT option_id FROM {$table} WHERE option_name = ?", array( $name ) )->fetchColumn() ) {
					self::stmt( $db, "INSERT INTO {$table} (option_name, option_value, autoload) VALUES (?, ?, 'no')", array( $name, (string) $v ) );
				}
			}
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $ok;
	}

	/**
	 * Adopt the generation of a rotated RW_SECURITY_CORE_KEY (installation
	 * scope). The key itself is changed by the operator in wp-config first.
	 * A generation ever adopted before is refused, so an old key never
	 * returns; the installation then stays disabled.
	 *
	 * @return bool Whether the new generation was adopted.
	 */
	public static function adopt_rotated_key() {
		$gen = self::key_generation();
		if ( '' === $gen ) {
			self::fail( 'key_mismatch' );
			return false;
		}
		// QA L1: success needs the fenced protocol to have completed (T1, T2
		// and T3), not merely a matching state left by an earlier adoption.
		$r = self::run( array( 'type' => 'installation' ), static function () {}, 'adopt_rotated_key' );
		if ( true !== $r['source'] || true !== $r['closed'] ) {
			return false;
		}
		$code = self::error_code();
		$db   = self::connection();
		if ( null === $db ) {
			self::fail( 'connection' );
			return false;
		}
		try {
			$row = self::stmt( $db, 'SELECT credential_generation, enabled FROM ' . self::table( 'installation' ) . ' WHERE installation_id = ?', array( self::installation() ) )->fetch( PDO::FETCH_ASSOC );
		} catch ( Throwable $e ) {
			self::fail( $e );
			return false;
		}
		if ( ! is_array( $row ) || '1' !== (string) $row['enabled'] || ! hash_equals( (string) $row['credential_generation'], $gen ) ) {
			self::fail( '' !== $code ? $code : 'historical_key' );
			return false;
		}
		self::$last_error = '';
		return true;
	}

	// ------------------------------------------------------------------
	// Recovery (owned, fenced) and diagnostics
	// ------------------------------------------------------------------

	/**
	 * Release a writer's token in two phases (decision RW-AUTH-2026-12-31-01
	 * D2), never holding a global lock while waiting:
	 *  1. On its own transaction, lock ONLY the token (this waits for a writer
	 *     inside T2, which holds it), and mark it cancelled. A cancelled token
	 *     can never enter T2 again, and the writer's own T3 cannot close it.
	 *  2. Take portal -> installation -> site -> token in the canonical order
	 *     and close the cancelled token, publishing from fresh facts.
	 * A crash or timeout between the phases leaves the token (denied); run
	 * release() again to finish. Nothing is deleted by age.
	 *
	 * @param string $token Token.
	 * @return bool Whether this call closed the token.
	 */
	public static function release( $token ) {
		return self::release_token( $token, false );
	}

	/**
	 * Open a maintenance window: a portal transition (ready = 0) that denies
	 * every site before a migration, a direct-SQL fix or any other change
	 * that bypasses the fenced writers. Tokens are unfenced (release()
	 * refuses them); close with maintenance_end() once the work is done.
	 *
	 * @param string $reason Short label (stored as the owner, bounded).
	 * @return string|false Token, or false when the deny could not be committed.
	 */
	public static function maintenance_begin( $reason = 'manual' ) {
		self::$last_error = '';
		$db = self::connection();
		if ( null === $db ) {
			self::fail( 'connection' );
			return false;
		}
		$label = substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $reason ) ), 0, 40 );
		return self::t1( $db, array( 'type' => 'portal' ), self::MAINTENANCE_OWNER . ( '' === $label ? 'manual' : $label ) );
	}

	/**
	 * Close a maintenance window: when it is the last open portal
	 * transition, the portal is ready again and every site is republished
	 * from fresh facts (so anything the work changed is picked up).
	 *
	 * @param string $token From maintenance_begin().
	 * @return bool Whether this call closed it.
	 */
	public static function maintenance_end( $token ) {
		self::$last_error = '';
		$db = self::connection();
		if ( null === $db || ! is_string( $token ) || 1 !== preg_match( self::GENERATION, $token ) ) {
			self::fail( null === $db ? 'connection' : 'storage' );
			return false;
		}
		// Only a maintenance window's own token (QA #110 M110-2): another
		// portal writer's in-flight transition is not ours to close.
		try {
			$owner = self::stmt( $db, 'SELECT owner FROM ' . self::table( 'transitions' ) . " WHERE token = ? AND scope = 'portal'", array( $token ) )->fetchColumn();
		} catch ( Throwable $e ) {
			self::fail( $e );
			return false;
		}
		if ( false === $owner ) {
			self::fail( 'already_closed' );
			return false;
		}
		if ( 0 !== strpos( (string) $owner, self::MAINTENANCE_OWNER ) ) {
			self::fail( 'not_maintenance' );
			return false;
		}
		return self::t3( $db, array( 'type' => 'portal' ), $token );
	}

	/**
	 * Run unfenced work (a migration) inside a maintenance window. The work
	 * does not run if the window cannot be opened. If the window cannot be
	 * closed afterwards the portal stays denied (fail closed).
	 *
	 * @param string   $reason Label.
	 * @param callable $work   fn(): mixed.
	 * @return bool Whether the work ran.
	 */
	public static function maintenance( $reason, callable $work ) {
		$token = self::maintenance_begin( $reason );
		if ( false === $token ) {
			return false;
		}
		try {
			call_user_func( $work );
		} finally {
			self::maintenance_end( $token );
		}
		return true;
	}

	/** @var array<int,array{depth:int,lease:PDO|null,tokens:array<int,array{0:int,1:string}>}> Live Woo saves, by subscription. */
	private static $woo = array();

	/**
	 * Before a WooCommerce subscription save (decision RW-AUTH-2026-12-31-02,
	 * option A). For the outermost save of a subscription in this request:
	 * T1 for each of its sites (shared deny + owned token), then a lease: a
	 * transaction on a NEW connection (never the cached one, never used by
	 * the save) holding each token row FOR UPDATE after re-checking it is
	 * still active. A nested save of the same subscription only counts depth.
	 *
	 * Throws when the deny or the lease cannot be established, so
	 * WC_Abstract_Order::save() skips the datastore write. WooCommerce
	 * swallows that exception and callers may still report success, so every
	 * abort is first recorded in rw_authority_events (bounded code, site and
	 * subscription) and announced with the rw_authority_woo_save_aborted
	 * action for operators or retries. Tokens already committed stay denied.
	 *
	 * @param int         $subscription_id Subscription.
	 * @param object|null $subscription    The object being saved, so an abort can discard its pending changes.
	 * @return void
	 * @throws Exception When the save must not run.
	 */
	public static function woo_before_save( $subscription_id, $subscription = null ) {
		$sub = (int) $subscription_id;
		if ( $sub <= 0 ) {
			return;
		}
		if ( isset( self::$woo[ $sub ] ) ) {
			++self::$woo[ $sub ]['depth']; // Nested: the outermost save holds the lease.
			return;
		}
		$db = self::connection();
		if ( null === $db ) {
			self::woo_abort( $sub, 0, 't1_failed', $subscription, array() );
		}
		$sites  = self::stmt( $db, 'SELECT id FROM ' . self::wp_table( 'managed_sites' ) . ' WHERE subscription_id = ? ORDER BY id', array( $sub ) )->fetchAll( PDO::FETCH_COLUMN );
		$tokens = array();
		foreach ( $sites as $site ) {
			$scope = self::scope( array( 'type' => 'site', 'site_id' => (int) $site ) );
			$token = null === $scope ? false : self::t1( $db, $scope, self::WOO_OWNER . $sub );
			if ( false === $token ) {
				self::woo_abort( $sub, (int) $site, 't1_failed', $subscription, $tokens ); // Closes the tokens this save already took.
			}
			$tokens[] = array( (int) $site, $token );
		}
		self::pause( 'woo_after_t1' );
		$lease = self::build();
		if ( null === $lease ) {
			self::woo_abort( $sub, 0, 'lease_failed', $subscription, $tokens );
		}
		try {
			$lease->beginTransaction();
			foreach ( $tokens as $t ) {
				$phase = self::stmt( $lease, 'SELECT phase FROM ' . self::table( 'transitions' ) . ' WHERE token = ? FOR UPDATE', array( $t[1] ) )->fetchColumn();
				if ( 'active' !== $phase ) {
					throw new RuntimeException( 'token_cancelled' ); // Cancelled between T1 and the lease.
				}
			}
		} catch ( Throwable $e ) {
			self::rollback( $lease );
			self::woo_abort( $sub, 0, 'token_cancelled' === $e->getMessage() ? 'token_cancelled' : 'lease_failed', $subscription, $tokens );
		}
		self::$woo[ $sub ] = array( 'depth' => 1, 'lease' => $lease, 'tokens' => $tokens );
	}

	/**
	 * After a WooCommerce subscription save: for the outermost save, end the
	 * lease, then close each token (T3) from fresh committed facts. The save
	 * returned, so this request's writes are finished; that, not the lease,
	 * is what allows the close. A lease that was lost meanwhile is recorded
	 * (lease_lost); tokens that cannot be closed stay denied (close_failed).
	 *
	 * @param int $subscription_id Subscription.
	 * @return void
	 */
	public static function woo_after_save( $subscription_id ) {
		$sub = (int) $subscription_id;
		if ( ! isset( self::$woo[ $sub ] ) ) {
			return;
		}
		if ( --self::$woo[ $sub ]['depth'] > 0 ) {
			return; // An inner save: the outer one is still writing.
		}
		$live = self::$woo[ $sub ];
		unset( self::$woo[ $sub ] );
		try {
			$live['lease']->commit();
		} catch ( Throwable $e ) {
			self::event( $sub, 0, 'lease_lost' );
		}
		$db = self::connection();
		foreach ( $live['tokens'] as $t ) {
			if ( null === $db || ! self::t3( $db, array( 'type' => 'site', 'site_id' => $t[0] ), $t[1] ) ) {
				self::event( $sub, $t[0], 'close_failed' );
			}
		}
	}

	/**
	 * At shutdown: a save that never reached its after-hook (an exception or
	 * fatal in WooCommerce) keeps its tokens denied; record it. The lease
	 * connection closes with the request.
	 *
	 * @return void
	 */
	public static function woo_shutdown() {
		foreach ( array_keys( self::$woo ) as $sub ) {
			foreach ( self::$woo[ $sub ]['tokens'] as $t ) {
				self::event( (int) $sub, $t[0], 'save_unfinished' );
			}
			unset( self::$woo[ $sub ] );
		}
	}

	/**
	 * A fenced scheduled action whose after-hook will never run (a callback
	 * threw and Action Scheduler caught it): end the lease connection but
	 * keep the tokens denied (fence gate: only an owned release closes them),
	 * and record them as unfinished.
	 *
	 * @param int $subscription_id Subscription.
	 * @return void
	 */
	public static function woo_abandon( $subscription_id ) {
		$sub = (int) $subscription_id;
		if ( ! isset( self::$woo[ $sub ] ) ) {
			return;
		}
		$live = self::$woo[ $sub ];
		unset( self::$woo[ $sub ] );
		self::rollback( $live['lease'] );
		foreach ( $live['tokens'] as $t ) {
			self::event( $sub, $t[0], 'save_unfinished' );
		}
	}

	/**
	 * Record a bounded event for a scheduled action (RW_Authority_Scheduled).
	 *
	 * @param int    $sub  Subscription.
	 * @param int    $site Site.
	 * @param string $code Code from EVENTS.
	 * @return void
	 */
	public static function record( $sub, $site, $code ) {
		self::event( (int) $sub, (int) $site, (string) $code );
	}

	/**
	 * Record an aborted save and stop it, before any source write:
	 *  1. Close the tokens this save already committed (T3 from the
	 *     unchanged facts). This writer has not written and will not, so its
	 *     own close is safe; cancelled tokens are left to an owned release.
	 *  2. Discard the object's pending changes and status transition (QA
	 *     #109 D1): WC_Abstract_Order::save() swallows the exception and
	 *     returns, and WC_Order::save() then calls status_transition(), which
	 *     would otherwise fire woocommerce_subscription_status_* hooks and
	 *     notes for a change that was never stored.
	 *  3. Record and announce the abort, then throw.
	 *
	 * @param int                                   $sub    Subscription.
	 * @param int                                   $site   Site (0 for all).
	 * @param string                                $code   Code from EVENTS.
	 * @param object|null                           $obj    The object being saved.
	 * @param array<int,array{0:int,1:string|false}> $tokens Tokens this save committed.
	 * @return never
	 * @throws Exception Always.
	 */
	private static function woo_abort( $sub, $site, $code, $obj, array $tokens ) {
		$db = self::connection();
		foreach ( $tokens as $t ) {
			if ( null !== $db && is_string( $t[1] ) && '' !== $t[1] && ! self::t3( $db, array( 'type' => 'site', 'site_id' => $t[0] ), $t[1] ) ) {
				self::event( $sub, $t[0], 'close_failed' ); // Stays denied (e.g. cancelled): owned release.
			}
		}
		self::woo_discard( $obj );
		self::event( $sub, $site, $code );
		if ( function_exists( 'do_action' ) ) {
			do_action( 'rw_authority_woo_save_aborted', $sub, $site, $code );
		}
		throw new Exception( 'rw_authority_' . $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- bounded internal code from EVENTS, never output; WC_Abstract_Order::save() catches it and skips the datastore write.
	}

	/**
	 * Drop an aborted object's pending changes and status transition, so
	 * nothing after the swallowed exception acts on a change that was not
	 * stored. Best effort through reflection (protected WooCommerce state).
	 *
	 * @param object|null $obj Object.
	 * @return void
	 */
	private static function woo_discard( $obj ) {
		if ( ! is_object( $obj ) ) {
			return;
		}
		foreach ( array( 'status_transition' => false, 'changes' => array() ) as $prop => $value ) {
			try {
				$r = new ReflectionProperty( $obj, $prop );
				$r->setAccessible( true );
				$r->setValue( $obj, $value );
			} catch ( Throwable $e ) {
				unset( $e ); // Not a WooCommerce order object: nothing to discard.
			}
		}
	}

	/**
	 * Durable, bounded event (no driver text). Best effort.
	 *
	 * @param int    $sub  Subscription.
	 * @param int    $site Site.
	 * @param string $code Code.
	 * @return void
	 */
	private static function event( $sub, $site, $code ) {
		$db = self::connection();
		if ( null === $db || ! in_array( $code, self::EVENTS, true ) ) {
			return;
		}
		try {
			self::stmt( $db, 'INSERT INTO ' . self::table( 'events' ) . ' (subscription_id, site_id, code, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', array( (int) $sub, (int) $site, $code ) );
		} catch ( Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Recent Woo save events (aborts, lost leases, unfinished saves) for
	 * operators: a dropped downgrade is visible here even when WooCommerce
	 * reported success.
	 *
	 * @param int $subscription_id Subscription (0 for all).
	 * @return array<int,array<string,mixed>>
	 */
	public static function woo_events( $subscription_id = 0 ) {
		$db = self::connection();
		if ( null === $db ) {
			return array();
		}
		$sql = 'SELECT subscription_id, site_id, code, created_at FROM ' . self::table( 'events' ) . ( $subscription_id > 0 ? ' WHERE subscription_id = ?' : '' ) . ' ORDER BY id DESC LIMIT 100';
		return self::stmt( $db, $sql, $subscription_id > 0 ? array( (int) $subscription_id ) : array() )->fetchAll( PDO::FETCH_ASSOC );
	}

	/**
	 * Operator recovery for a token held by an unfenced writer (a WooCommerce
	 * save). Call only after independently confirming that the request which
	 * took it has ended (for example PHP-FPM was restarted after the token's
	 * started_at). Same two phases and lock order as release().
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public static function operator_release( $token ) {
		return self::release_token( $token, true );
	}

	/**
	 * @param string $token    Token.
	 * @param bool   $operator Operator confirmed the writer ended.
	 * @return bool
	 */
	private static function release_token( $token, $operator ) {
		self::$last_error = '';
		if ( ! is_string( $token ) || 1 !== preg_match( self::GENERATION, $token ) ) {
			self::fail( 'storage' );
			return false;
		}
		$db = self::connection();
		if ( null === $db ) {
			self::fail( 'connection' );
			return false;
		}
		$t = self::table( 'transitions' );
		try {
			$db->beginTransaction();
			$row = self::stmt( $db, "SELECT scope, site_id, phase, owner FROM {$t} WHERE token = ? FOR UPDATE", array( $token ) )->fetch( PDO::FETCH_ASSOC );
			if ( is_array( $row ) && ( 0 === strpos( (string) $row['owner'], self::WOO_OWNER ) || 0 === strpos( (string) $row['owner'], self::MAINTENANCE_OWNER ) ) && ! $operator ) {
				// A WooCommerce save writes through $wpdb, outside our source
				// fence. A lost or released lease does not prove that writer
				// has stopped (decision RW-AUTH-2026-12-31-02 gate), so no
				// automatic release: the denial stays until operator_release().
				$db->rollBack();
				self::fail( 'unfenced_writer' );
				return false;
			}
			if ( ! is_array( $row ) || ! in_array( $row['phase'], array( 'active', 'cancelled' ), true ) || ! in_array( $row['scope'], self::SCOPES, true ) ) {
				$db->rollBack();
				self::fail( 'already_closed' );
				return false;
			}
			if ( 'active' === $row['phase'] ) {
				self::stmt( $db, "UPDATE {$t} SET phase = 'cancelled' WHERE token = ? AND phase = 'active'", array( $token ) );
			}
			$db->commit();
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false; // Still active: the writer may finish normally.
		}
		self::pause( 'release_cancelled' );
		$scope = 'site' === $row['scope'] ? array( 'type' => 'site', 'site_id' => (int) $row['site_id'] ) : array( 'type' => (string) $row['scope'] );
		return self::t3( $db, $scope, $token, 'cancelled' );
	}

	/**
	 * Detection only: open transitions older than $older_than seconds.
	 *
	 * @param int $older_than Seconds.
	 * @return array<int,array<string,mixed>>|null
	 */
	public static function abandoned( $older_than = 900 ) {
		$db = self::connection();
		if ( null === $db ) {
			return null;
		}
		$t = self::table( 'transitions' );
		return self::stmt( $db, "SELECT scope, site_id, owner, started_at FROM {$t} WHERE started_at < (UTC_TIMESTAMP() - INTERVAL ? SECOND) ORDER BY started_at", array( max( 60, (int) $older_than ) ) )->fetchAll( PDO::FETCH_ASSOC );
	}

	/**
	 * Explicit fixture/operator provisioning of the portal and installation
	 * rows. Refuses a generation used before. Never called by the plugin.
	 *
	 * @return bool
	 */
	public static function provision() {
		$db  = self::connection();
		$gen = self::key_generation();
		$ins = self::installation();
		if ( null === $db || '' === $gen || '' === $ins ) {
			return false;
		}
		try {
			$db->beginTransaction();
			$p = self::table( 'portal' );
			if ( false !== self::stmt( $db, "SELECT id FROM {$p} WHERE id = 1 FOR UPDATE", array() )->fetchColumn() ) {
				$db->rollBack();
				return false; // Already provisioned: rotations go through adopt_rotated_key().
			}
			if ( self::used( $db, $gen ) ) {
				$db->rollBack();
				return false;
			}
			$s   = self::table( 'site' );
			$max = (int) self::stmt( $db, "SELECT COALESCE(MAX(site_epoch), 0) FROM {$s}", array() )->fetchColumn();
			self::stmt( $db, "INSERT INTO {$p} (id, portal_epoch, paused, ready, issued, fingerprint) VALUES (1, ?, ?, 1, ?, '')", array( $max + 1, self::paused() ? 1 : 0, $max + 1 ) );
			self::stmt( $db, 'INSERT INTO ' . self::table( 'installation' ) . ' (installation_id, credential_generation, enabled) VALUES (?, ?, 1)', array( $ins, $gen ) );
			self::stmt( $db, 'INSERT INTO ' . self::table( 'generations' ) . ' (generation, first_used) VALUES (?, UTC_TIMESTAMP())', array( $gen ) );
			self::outbox( $db, 'installation', 0 ); // Initial state (QA #113 N4); sites follow via republish_all().
			self::outbox( $db, 'portal', 0 );
			$db->commit();
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false;
		}
		self::republish_all( $db );
		return true;
	}

	/**
	 * Operator resync (dormant; nothing calls it): record a complete marker
	 * snapshot of the current authority state, for when the API lost its
	 * markers or to bootstrap after enabling the outbox on a provisioned
	 * portal. One transaction, Flow's lock order (portal, installation,
	 * then every site by id); changes nothing but the outbox. The API
	 * applies it like any other rows (monotonic; equal epochs with
	 * identical content are idempotent).
	 *
	 * @return bool
	 */
	public static function marker_resync() {
		$db = self::connection();
		if ( null === $db || ! self::marker_outbox_enabled() ) {
			return false;
		}
		try {
			$db->beginTransaction();
			if ( null === self::lock( $db, array( 'type' => 'installation' ) ) ) {
				throw new RuntimeException( 'unprovisioned' );
			}
			self::outbox( $db, 'installation', 0 );
			self::outbox( $db, 'portal', 0 );
			$ids = self::stmt( $db, 'SELECT site_id FROM ' . self::table( 'site' ) . ' ORDER BY site_id FOR UPDATE', array() )->fetchAll( PDO::FETCH_COLUMN );
			foreach ( $ids as $id ) {
				self::outbox( $db, 'site', (int) $id );
			}
			$db->commit();
			return true;
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false;
		}
	}

	// ------------------------------------------------------------------
	// Protocol
	// ------------------------------------------------------------------

	/**
	 * T1: commit the shared deny and an owned token.
	 *
	 * @param PDO                 $db    Connection.
	 * @param array<string,mixed> $scope Scope.
	 * @param string              $owner Owner.
	 * @return string|false Token.
	 */
	private static function t1( PDO $db, array $scope, $owner ) {
		$token = bin2hex( random_bytes( 16 ) );
		try {
			$db->beginTransaction();
			$locked = self::lock( $db, $scope );
			if ( null === $locked ) {
				throw new RuntimeException( 'unprovisioned' );
			}
			if ( 'site' === $scope['type'] ) {
				$next = self::next_epoch( $db );
				$s    = self::table( 'site' );
				if ( null === $locked['site'] ) {
					self::stmt( $db, "INSERT INTO {$s} (site_id, installation_id, tenant_id, subscription_id, site_epoch, portal_epoch, credential_generation, security_enabled, writes_allowed, fingerprint, open_transitions) VALUES (?, ?, 0, 0, ?, ?, ?, 0, 0, '', 1)", array( $scope['site_id'], self::installation(), $next, (int) $locked['portal']['portal_epoch'], (string) $locked['installation']['credential_generation'] ) );
				} else {
					self::stmt( $db, "UPDATE {$s} SET writes_allowed = 0, open_transitions = open_transitions + 1, site_epoch = ? WHERE site_id = ?", array( $next, $scope['site_id'] ) );
				}
			} elseif ( 'portal' === $scope['type'] ) {
				self::stmt( $db, 'UPDATE ' . self::table( 'portal' ) . ' SET ready = 0, portal_epoch = portal_epoch + 1 WHERE id = 1 AND portal_epoch < ?', array( self::MAX ) );
			} else {
				self::stmt( $db, 'UPDATE ' . self::table( 'installation' ) . ' SET enabled = 0 WHERE installation_id = ?', array( self::installation() ) );
			}
			self::outbox( $db, $scope['type'], 'site' === $scope['type'] ? (int) $scope['site_id'] : 0 ); // The deny, in the same transaction.
			self::stmt( $db, 'INSERT INTO ' . self::table( 'transitions' ) . ' (token, scope, site_id, owner, phase, started_at) VALUES (?, ?, ?, ?, \'active\', UTC_TIMESTAMP())', array( $token, $scope['type'], 'site' === $scope['type'] ? $scope['site_id'] : 0, substr( preg_replace( '/[^A-Za-z0-9._:-]/', '', $owner ), 0, 64 ) ) );
			$db->commit();
			return $token;
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false;
		}
	}

	/**
	 * T2: the source write, fenced by the writer's own token lock.
	 *
	 * @param PDO      $db     Connection.
	 * @param string   $token  Token.
	 * @param callable $source Source write.
	 * @return true|false|string True committed; false aborted; 'released'.
	 */
	private static function t2( PDO $db, $token, callable $source ) {
		try {
			$db->beginTransaction();
			$held = self::stmt( $db, 'SELECT phase FROM ' . self::table( 'transitions' ) . ' WHERE token = ? FOR UPDATE', array( $token ) )->fetchColumn();
			if ( 'active' !== $held ) { // Gone, or cancelled by release(): never write.
				$db->rollBack();
				return 'released';
			}
			// No implicit commit: an implicit commit (DDL, LOCK TABLES, a
			// COMMIT in the source) destroys every savepoint, so releasing
			// this one afterwards fails and the write is reported as failed.
			$savepoint = 'rw_t2_' . bin2hex( random_bytes( 8 ) );
			$db->exec( "SAVEPOINT {$savepoint}" );
			self::pause( 't2_locked' );
			call_user_func( $source, $db );
			$db->exec( "RELEASE SAVEPOINT {$savepoint}" );
			if ( ! $db->inTransaction() ) {
				throw new RuntimeException( 'implicit_commit' );
			}
			$db->commit();
			return true;
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false;
		}
	}

	/**
	 * T3 (and release): delete the own token if it still exists, then
	 * publish when nothing else is open for the row.
	 *
	 * @param PDO                 $db    Connection.
	 * @param array<string,mixed> $scope Scope.
	 * @param string              $token Token.
	 * @return bool Whether this call closed the token.
	 */
	private static function t3( PDO $db, array $scope, $token, $phase = 'active' ) {
		$republish = false;
		try {
			$db->beginTransaction();
			$locked = self::lock( $db, $scope );
			if ( null === $locked ) {
				throw new RuntimeException( 'unprovisioned' );
			}
			$t   = self::table( 'transitions' );
			// The writer closes only an active token; release() only a token
			// it cancelled. Whoever closes first wins; the other finds nothing.
			$del = self::stmt( $db, "DELETE FROM {$t} WHERE token = ? AND scope = ? AND site_id = ? AND phase = ?", array( $token, $scope['type'], 'site' === $scope['type'] ? $scope['site_id'] : 0, $phase ) );
			if ( 1 !== $del->rowCount() ) {
				$db->rollBack();
				self::fail( 'already_closed' );
				return false; // Already closed (by release, or the writer's own T3).
			}
			if ( 'site' === $scope['type'] ) {
				self::stmt( $db, 'UPDATE ' . self::table( 'site' ) . ' SET open_transitions = open_transitions - 1, site_epoch = ? WHERE site_id = ? AND open_transitions > 0', array( self::next_epoch( $db ), $scope['site_id'] ) );
				self::publish_site( $db, $scope['site_id'] );
			} elseif ( 'portal' === $scope['type'] ) {
				if ( 0 === self::open_count( $db, 'portal', 0 ) ) {
					$paused = self::paused();
					self::stmt( $db, 'UPDATE ' . self::table( 'portal' ) . ' SET ready = 1, paused = ?, portal_epoch = portal_epoch + 1, fingerprint = ? WHERE id = 1 AND portal_epoch < ?', array( $paused ? 1 : 0, $paused ? 'paused' : 'running', self::MAX ) );
					self::outbox( $db, 'portal', 0 );
					$republish = true;
				}
			} elseif ( 0 === self::open_count( $db, 'installation', 0 ) ) {
				$gen     = self::key_generation();
				$current = (string) $locked['installation']['credential_generation'];
				$fresh   = '' !== $gen && ( hash_equals( $current, $gen ) || ! self::used( $db, $gen ) );
				if ( $fresh ) {
					self::stmt( $db, 'UPDATE ' . self::table( 'installation' ) . ' SET credential_generation = ?, enabled = 1 WHERE installation_id = ?', array( $gen, self::installation() ) );
					if ( ! hash_equals( $current, $gen ) ) {
						self::stmt( $db, 'INSERT INTO ' . self::table( 'generations' ) . ' (generation, first_used) VALUES (?, UTC_TIMESTAMP())', array( $gen ) );
						self::stmt( $db, 'UPDATE ' . self::table( 'portal' ) . ' SET portal_epoch = portal_epoch + 1 WHERE id = 1 AND portal_epoch < ?', array( self::MAX ) );
					}
					self::outbox( $db, 'installation', 0 );
					self::outbox( $db, 'portal', 0 ); // Its epoch may have moved with the key.
					$republish = true;
				} else {
					self::fail( '' === $gen ? 'key_mismatch' : 'historical_key' ); // The installation stays disabled.
				}
			}
			$db->commit();
		} catch ( Throwable $e ) {
			self::fail( $e );
			self::rollback( $db );
			return false; // The token stays: denied until an owned release.
		}
		if ( $republish ) {
			self::republish_all( $db );
		}
		return true;
	}

	/**
	 * Publish one site's grant. Caller holds portal, installation and site
	 * locks in an open transaction.
	 *
	 * @param PDO $db      Connection.
	 * @param int $site_id Site.
	 * @return void
	 */
	private static function publish_site( PDO $db, $site_id ) {
		if ( 0 !== self::open_count( $db, 'site', $site_id ) || 0 !== self::open_count( $db, 'portal', 0 ) || 0 !== self::open_count( $db, 'installation', 0 ) ) {
			return; // Another writer is mid-change: the last one to close publishes.
		}
		$portal = self::stmt( $db, 'SELECT portal_epoch, paused, ready FROM ' . self::table( 'portal' ) . ' WHERE id = 1', array() )->fetch( PDO::FETCH_ASSOC );
		$inst   = self::stmt( $db, 'SELECT credential_generation, enabled FROM ' . self::table( 'installation' ) . ' WHERE installation_id = ?', array( self::installation() ) )->fetch( PDO::FETCH_ASSOC );
		$facts  = self::facts( $site_id );
		$s      = self::table( 'site' );
		$epoch  = self::next_epoch( $db );
		if ( ! is_array( $facts ) || ! is_array( $portal ) || ! is_array( $inst ) ) {
			self::stmt( $db, "UPDATE {$s} SET writes_allowed = 0, site_epoch = ? WHERE site_id = ?", array( $epoch, $site_id ) );
			self::outbox( $db, 'site', $site_id );
			return;
		}
		$bound = self::bind_tenant( $db, $site_id, (int) $facts['tenant_id'], (int) $facts['subscription_id'] );
		$allow = 'retired' !== $bound && $facts['writes_allowed'] && $facts['security_enabled'] && ! $facts['paused']
			&& '1' === (string) $portal['ready'] && '0' === (string) $portal['paused'] && '1' === (string) $inst['enabled']
			&& self::installation() === $facts['installation_id'] && hash_equals( (string) $inst['credential_generation'], self::key_generation() );
		if ( 'retired' === $bound ) {
			// Deny only. The new customer's identifiers never reach the old
			// site id's authority row.
			self::stmt( $db, "UPDATE {$s} SET site_epoch = ?, portal_epoch = ?, writes_allowed = 0 WHERE site_id = ?", array( $epoch, (int) $portal['portal_epoch'], $site_id ) );
			self::outbox( $db, 'site', $site_id );
			return;
		}
		if ( $allow && 'unbound' === $bound ) {
			if ( (int) $facts['tenant_id'] <= 0 ) {
				throw new RuntimeException( 'storage' ); // Never grant without a customer.
			}
			self::stmt( $db, 'INSERT INTO ' . self::table( 'site_tenants' ) . ' (site_id, tenant_id, granted_at, retired_at) VALUES (?, ?, UTC_TIMESTAMP(), NULL)', array( $site_id, (int) $facts['tenant_id'] ) );
		}
		self::stmt(
			$db,
			"UPDATE {$s} SET installation_id = ?, tenant_id = ?, subscription_id = ?, site_epoch = ?, portal_epoch = ?, credential_generation = ?, security_enabled = ?, writes_allowed = ?, fingerprint = ? WHERE site_id = ?",
			array( self::installation(), (int) $facts['tenant_id'], (int) $facts['subscription_id'], $epoch, (int) $portal['portal_epoch'], (string) $inst['credential_generation'], $facts['security_enabled'] ? 1 : 0, $allow ? 1 : 0, (string) $facts['fingerprint'], $site_id )
		);
		self::outbox( $db, 'site', $site_id );
	}

	/**
	 * Site ownership policy (vote RW-AUTH-2027-01-02-01, A and S1). The
	 * first grant binds a managed-site id to its customer. Any other customer
	 * retires the id for good, even if the first one returns: receipts,
	 * checkpoints and findings are keyed by site id, so the new customer
	 * needs a new managed-site record. Subscription changes for the same
	 * customer are ordinary. An id that was never granted is not bound.
	 *
	 * @param PDO $db      Connection, in the caller's transaction.
	 * @param int $site_id Site.
	 * @param int $tenant  Current customer (0: none; never granted, not a change).
	 * @param int $sub     Current subscription, for the event.
	 * @return string unbound|bound|retired
	 */
	private static function bind_tenant( PDO $db, $site_id, $tenant, $sub ) {
		$t   = self::table( 'site_tenants' );
		$row = self::stmt( $db, "SELECT tenant_id, retired_at FROM {$t} WHERE site_id = ? FOR UPDATE", array( $site_id ) )->fetch( PDO::FETCH_ASSOC );
		if ( ! is_array( $row ) ) {
			return 'unbound';
		}
		if ( null !== $row['retired_at'] ) {
			return 'retired';
		}
		if ( $tenant <= 0 || (int) $row['tenant_id'] === $tenant ) {
			return 'bound';
		}
		self::stmt( $db, "UPDATE {$t} SET retired_at = UTC_TIMESTAMP() WHERE site_id = ? AND retired_at IS NULL", array( $site_id ) );
		self::stmt( $db, 'INSERT INTO ' . self::table( 'events' ) . ' (subscription_id, site_id, code, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', array( max( 0, $sub ), $site_id, 'site_retired' ) );
		return 'retired';
	}

	/**
	 * Whether a managed-site id is retired (its customer changed after a
	 * grant). Read only, for operators.
	 *
	 * @param int $site_id Site.
	 * @return bool|null Null when unavailable.
	 */
	public static function site_retired( $site_id ) {
		$db = self::connection();
		if ( null === $db ) {
			return null;
		}
		try {
			$v = self::stmt( $db, 'SELECT retired_at IS NOT NULL FROM ' . self::table( 'site_tenants' ) . ' WHERE site_id = ?', array( (int) $site_id ) )->fetchColumn();
			return false !== $v && 1 === (int) $v;
		} catch ( Throwable $e ) {
			self::fail( $e );
			return null;
		}
	}

	// ------------------------------------------------------------------
	// Marker outbox (dormant; decision RW-AUTH-2027-01-01-02, piece 1)
	// ------------------------------------------------------------------

	/** @return bool Whether authority changes also record API markers. Off by default. */
	public static function marker_outbox_enabled() {
		if ( null !== self::$marker_outbox ) {
			return (bool) self::$marker_outbox;
		}
		return defined( 'RW_AUTHORITY_MARKER_OUTBOX' ) && true === constant( 'RW_AUTHORITY_MARKER_OUTBOX' );
	}

	/**
	 * Record the committed-to-be state of one scope, on the caller's PDO
	 * inside the caller's open transaction, so the marker commits with the
	 * authority change or not at all. Enabled but failing (table missing):
	 * the exception rolls the authority change back, so a deny never takes
	 * effect without its marker and a grant is never published unannounced
	 * (fail closed). The row is a snapshot of the locked row(s) after the
	 * update: a site grant carries the exact canonical stamp; anything not
	 * affirmative is a revoke. Epochs come from the portal's never-reused
	 * counter, so the API can apply rows monotonically.
	 *
	 * @param PDO    $db      Connection, in a transaction holding the scope's locks.
	 * @param string $scope   portal | installation | site.
	 * @param int    $site_id Site (0 otherwise).
	 * @return void
	 */
	private static function outbox( PDO $db, $scope, $site_id ) {
		if ( ! self::marker_outbox_enabled() ) {
			return;
		}
		$portal = self::stmt( $db, 'SELECT portal_epoch, paused, ready FROM ' . self::table( 'portal' ) . ' WHERE id = 1', array() )->fetch( PDO::FETCH_ASSOC );
		$inst   = self::stmt( $db, 'SELECT credential_generation, enabled FROM ' . self::table( 'installation' ) . ' WHERE installation_id = ?', array( self::installation() ) )->fetch( PDO::FETCH_ASSOC );
		if ( ! is_array( $portal ) || ! is_array( $inst ) ) {
			throw new RuntimeException( 'unprovisioned' );
		}
		$portal_ok = '1' === (string) $portal['ready'] && '0' === (string) $portal['paused'];
		// One strictly increasing, never-reused sequence across ALL marker
		// rows (the portal's issued counter, under the portal row lock every
		// caller holds). The API applies a scope only for a higher seq than
		// it has applied, so equal epochs with opposite states (installation
		// disable/re-enable at the same generation) are ordered (ChatGPT
		// review of #113).
		$seq = self::next_epoch( $db );
		if ( 'portal' === $scope ) {
			$state   = $portal_ok ? 'grant' : 'revoke';
			$payload = array( 'schema' => self::MARKER_SCHEMA, 'seq' => $seq, 'scope' => 'portal', 'state' => $state, 'installation_id' => self::installation(), 'portal_epoch' => (int) $portal['portal_epoch'] );
		} elseif ( 'installation' === $scope ) {
			$state   = '1' === (string) $inst['enabled'] ? 'grant' : 'revoke';
			$payload = array( 'schema' => self::MARKER_SCHEMA, 'seq' => $seq, 'scope' => 'installation', 'state' => $state, 'installation_id' => self::installation(), 'portal_epoch' => (int) $portal['portal_epoch'], 'credential_generation' => (string) $inst['credential_generation'] );
		} else {
			$row = self::stmt( $db, 'SELECT site_id, installation_id, tenant_id, subscription_id, site_epoch, portal_epoch, credential_generation, security_enabled, writes_allowed FROM ' . self::table( 'site' ) . ' WHERE site_id = ?', array( (int) $site_id ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! is_array( $row ) ) {
				throw new RuntimeException( 'storage' );
			}
			$grant = '1' === (string) $row['writes_allowed'] && '1' === (string) $row['security_enabled'] && $portal_ok && '1' === (string) $inst['enabled']
				&& (int) $row['tenant_id'] > 0 && (int) $row['subscription_id'] > 0 && self::installation() === $row['installation_id']
				&& hash_equals( (string) $inst['credential_generation'], (string) $row['credential_generation'] ) && (string) $row['portal_epoch'] === (string) $portal['portal_epoch'];
			$state   = $grant ? 'grant' : 'revoke';
			$retired = self::stmt( $db, 'SELECT retired_at IS NOT NULL FROM ' . self::table( 'site_tenants' ) . ' WHERE site_id = ?', array( (int) $site_id ) )->fetchColumn();
			if ( false !== $retired && 1 === (int) $retired ) {
				$grant = false; // Never both, whatever the row says.
				$state = 'retire';
			}
			// A grant is exact (its portal_epoch equals the current one). A
			// revoke carries the CURRENT portal epoch, not the row's possibly
			// stale one (a site not yet re-published after a portal change),
			// so a strict API never refuses a revoke as stale.
			$payload = array( 'schema' => 'retire' === $state ? self::RETIREMENT_SCHEMA : self::MARKER_SCHEMA, 'seq' => $seq, 'scope' => 'site', 'state' => $state, 'installation_id' => self::installation(), 'portal_site_id' => (int) $row['site_id'], 'site_epoch' => (int) $row['site_epoch'], 'portal_epoch' => $grant ? (int) $row['portal_epoch'] : (int) $portal['portal_epoch'], 'stamp' => $grant ? self::canonical_stamp( $row ) : null );
		}
		$json = json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || strlen( $json ) > 2048 ) {
			throw new RuntimeException( 'storage' );
		}
		self::stmt( $db, 'INSERT INTO ' . self::table( 'marker_outbox' ) . ' (scope, site_id, state, payload, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', array( $scope, 'site' === $scope ? (int) $site_id : 0, $state, $json ) );
	}

	/**
	 * The exact canonical affirmative stamp (field order of Flow #15's
	 * RWF_Security_Authority_Fence::FIELDS and API #62's stamp).
	 *
	 * @param array<string,mixed> $row Locked site row.
	 * @return array<string,mixed>
	 */
	public static function canonical_stamp( array $row ) {
		return array(
			'schema'                => self::STAMP_SCHEMA,
			'installation_id'       => (string) $row['installation_id'],
			'portal_site_id'        => (int) $row['site_id'],
			'tenant_id'             => (int) $row['tenant_id'],
			'subscription_id'       => (int) $row['subscription_id'],
			'site_epoch'            => (int) $row['site_epoch'],
			'portal_epoch'          => (int) $row['portal_epoch'],
			'portal_paused'         => false,
			'credential_generation' => (string) $row['credential_generation'],
			'security_enabled'      => true,
			'writes_allowed'        => true,
			'reasons'               => array(),
		);
	}

	/**
	 * Oldest unsent outbox rows, in commit order. For the sender only.
	 *
	 * @param int $limit Max rows (1-50).
	 * @return array<int,array{id:int,payload:string}>|null Null when unavailable.
	 */
	public static function marker_rows( $limit ) {
		$db = self::connection();
		if ( null === $db ) {
			return null;
		}
		try {
			$rows = self::stmt( $db, 'SELECT id, payload FROM ' . self::table( 'marker_outbox' ) . ' ORDER BY id LIMIT ' . max( 1, min( 50, (int) $limit ) ), array() )->fetchAll( PDO::FETCH_ASSOC );
		} catch ( Throwable $e ) {
			self::fail( $e );
			return null;
		}
		return array_map( static function ( $r ) {
			return array( 'id' => (int) $r['id'], 'payload' => (string) $r['payload'] );
		}, $rows );
	}

	/**
	 * Remove exactly the rows a verified ACK covered.
	 *
	 * @param int[] $ids Row ids.
	 * @return bool
	 */
	public static function marker_delete( array $ids ) {
		$db  = self::connection();
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( null === $db || array() === $ids || count( $ids ) > 50 ) {
			return false;
		}
		try {
			$d = self::stmt( $db, 'DELETE FROM ' . self::table( 'marker_outbox' ) . ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '?' ) ) . ')', $ids );
			return $d->rowCount() === count( $ids );
		} catch ( Throwable $e ) {
			self::fail( $e );
			return false;
		}
	}

	/**
	 * Re-publish every site (after a portal or key change moved the portal
	 * epoch, all grants are stale and Flow already refuses them).
	 *
	 * @param PDO $db Connection.
	 * @return void
	 */
	private static function republish_all( PDO $db ) {
		$ids = self::stmt( $db, 'SELECT site_id FROM ' . self::table( 'site' ) . ' ORDER BY site_id', array() )->fetchAll( PDO::FETCH_COLUMN );
		foreach ( $ids as $id ) {
			try {
				$db->beginTransaction();
				if ( null !== self::lock( $db, array( 'type' => 'site', 'site_id' => (int) $id ) ) ) {
					self::publish_site( $db, (int) $id );
				}
				$db->commit();
			} catch ( Throwable $e ) {
				self::rollback( $db ); // Stays stale: Flow refuses it.
			}
		}
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Lock portal -> installation -> (site) in Flow's order.
	 *
	 * @param PDO                 $db    Connection.
	 * @param array<string,mixed> $scope Scope.
	 * @return array{portal:array<string,mixed>,installation:array<string,mixed>,site:array<string,mixed>|null}|null Null when unprovisioned.
	 */
	private static function lock( PDO $db, array $scope ) {
		$portal = self::stmt( $db, 'SELECT portal_epoch, paused, ready, issued FROM ' . self::table( 'portal' ) . ' WHERE id = 1 FOR UPDATE', array() )->fetch( PDO::FETCH_ASSOC );
		$inst   = self::stmt( $db, 'SELECT credential_generation, enabled FROM ' . self::table( 'installation' ) . ' WHERE installation_id = ? FOR UPDATE', array( self::installation() ) )->fetch( PDO::FETCH_ASSOC );
		if ( ! is_array( $portal ) || ! is_array( $inst ) ) {
			return null;
		}
		$site = null;
		if ( 'site' === $scope['type'] ) {
			$site = self::stmt( $db, 'SELECT site_id, open_transitions FROM ' . self::table( 'site' ) . ' WHERE site_id = ? FOR UPDATE', array( $scope['site_id'] ) )->fetch( PDO::FETCH_ASSOC );
			$site = is_array( $site ) ? $site : null;
		}
		return array( 'portal' => $portal, 'installation' => $inst, 'site' => $site );
	}

	/**
	 * Next epoch from the portal counter (the caller holds the portal row lock).
	 *
	 * @param PDO $db Connection.
	 * @return int
	 */
	private static function next_epoch( PDO $db ) {
		$p = self::table( 'portal' );
		$u = self::stmt( $db, "UPDATE {$p} SET issued = issued + 1 WHERE id = 1 AND issued < ?", array( self::MAX ) );
		if ( 1 !== $u->rowCount() ) {
			throw new RuntimeException( 'exhausted' );
		}
		return (int) self::stmt( $db, "SELECT issued FROM {$p} WHERE id = 1", array() )->fetchColumn();
	}

	/**
	 * @param PDO    $db      Connection.
	 * @param string $scope   Scope.
	 * @param int    $site_id Site (0 for portal/installation).
	 * @return int
	 */
	private static function open_count( PDO $db, $scope, $site_id ) {
		return (int) self::stmt( $db, 'SELECT COUNT(*) FROM ' . self::table( 'transitions' ) . ' WHERE scope = ? AND site_id = ?', array( $scope, (int) $site_id ) )->fetchColumn();
	}

	/**
	 * @param PDO    $db  Connection.
	 * @param string $gen Generation.
	 * @return bool Whether the generation was ever adopted.
	 */
	private static function used( PDO $db, $gen ) {
		return false !== self::stmt( $db, 'SELECT generation FROM ' . self::table( 'generations' ) . ' WHERE generation = ?', array( $gen ) )->fetchColumn();
	}

	/**
	 * @param array<string,mixed> $scope   Scope.
	 * @param string              $table   Table.
	 * @param array<string,mixed> $data    Columns.
	 * @param string              $key     Key column.
	 * @param int                 $id      Key.
	 * @param bool                $upsert  Insert when missing.
	 * @param int                 $tenant  New customer of the site (0: not a customer write).
	 * @return bool
	 */
	private static function fenced_update( array $scope, $table, array $data, $key, $id, $upsert, $tenant = 0 ) {
		if ( array() === $data || $id <= 0 ) {
			return false;
		}
		foreach ( array_keys( $data ) as $col ) {
			if ( ! is_string( $col ) || 1 !== preg_match( '/^[a-z_]{1,64}$/', $col ) ) {
				return false;
			}
		}
		return self::mutate(
			$scope,
			static function ( PDO $db ) use ( $table, $data, $key, $id, $upsert, $tenant ) {
				if ( $tenant > 0 ) {
					// Retire with the change itself: overlapping A -> B -> A
					// writes publish once, from A's facts, and would miss B.
					self::bind_tenant( $db, $id, $tenant, 0 );
				}
				$set = implode( ', ', array_map( static function ( $c ) {
					return "{$c} = ?";
				}, array_keys( $data ) ) );
				$u   = self::stmt( $db, "UPDATE {$table} SET {$set} WHERE {$key} = ?", array_merge( array_values( $data ), array( $id ) ) );
				if ( $upsert && 0 === $u->rowCount() && false === self::stmt( $db, "SELECT {$key} FROM {$table} WHERE {$key} = ?", array( $id ) )->fetchColumn() ) {
					$cols = array_merge( array( $key ), array_keys( $data ) );
					self::stmt( $db, "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $cols ), '?' ) ) . ')', array_merge( array( $id ), array_values( $data ) ) );
				}
			}
		);
	}

	/**
	 * The dedicated connection: MySQL/MariaDB, non-persistent, exceptions,
	 * native prepares, autocommit, the same database as $wpdb, and the
	 * shared schema present and InnoDB. Null otherwise (fail closed).
	 *
	 * @return PDO|null
	 */
	public static function connection() {
		static $db = null;
		if ( null !== $db && null === self::$pdo_factory ) {
			return $db;
		}
		$pdo = self::build();
		if ( null !== $pdo ) {
			$db = $pdo;
		}
		return $pdo;
	}

	/**
	 * A new, uncached, validated connection (the Woo save lease uses its own,
	 * never the cached connection()).
	 *
	 * @return PDO|null
	 */
	private static function build() {
		try {
			if ( is_callable( self::$pdo_factory ) ) {
				$pdo = call_user_func( self::$pdo_factory );
			} elseif ( defined( 'DB_HOST' ) && defined( 'DB_NAME' ) && defined( 'DB_USER' ) && defined( 'DB_PASSWORD' ) ) {
				$host = (string) DB_HOST;
				$port = '';
				if ( 1 === preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
					$host = $m[1];
					$port = ';port=' . $m[2];
				}
				$pdo = new PDO( 'mysql:host=' . $host . $port . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASSWORD, array( PDO::ATTR_PERSISTENT => false ) );
			} else {
				return null;
			}
			if ( ! $pdo instanceof PDO ) {
				return null;
			}
			$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$pdo->setAttribute( PDO::ATTR_EMULATE_PREPARES, false );
			$pdo->setAttribute( PDO::ATTR_AUTOCOMMIT, true );
			if ( 'mysql' !== $pdo->getAttribute( PDO::ATTR_DRIVER_NAME ) || $pdo->getAttribute( PDO::ATTR_PERSISTENT ) || ! self::same_database( $pdo ) || ! self::verify( $pdo ) ) {
				return null;
			}
		} catch ( Throwable $e ) {
			return null;
		}
		return $pdo;
	}

	/**
	 * The dedicated connection reaches the database $wpdb uses (never the
	 * separate MainWP dashboard database).
	 *
	 * @param PDO $pdo Connection.
	 * @return bool
	 */
	private static function same_database( PDO $pdo ) {
		global $wpdb;
		$q    = "SELECT SHA2(CONCAT(@@hostname, ':', @@port, '/', DATABASE()), 256)";
		$mine = (string) $pdo->query( $q )->fetchColumn();
		$wp   = isset( $wpdb ) ? (string) $wpdb->get_var( $q ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- constant diagnostic query.
		return 1 === preg_match( '/^[0-9a-f]{64}$/', $mine ) && hash_equals( $wp, $mine );
	}

	/**
	 * Every shared and portal-owned table exists, is InnoDB and has the
	 * columns the publisher writes.
	 *
	 * @param PDO $pdo Connection.
	 * @return bool
	 */
	private static function verify( PDO $pdo ) {
		foreach ( self::COLUMNS as $kind => $cols ) {
			$table  = self::table( $kind );
			$engine = self::stmt( $pdo, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', array( $table ) )->fetchColumn();
			if ( ! is_string( $engine ) || 0 !== strcasecmp( 'InnoDB', $engine ) ) {
				return false;
			}
			$have = self::stmt( $pdo, 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', array( $table ) )->fetchAll( PDO::FETCH_COLUMN );
			if ( array() !== array_diff( $cols, $have ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $scope Scope.
	 * @return array<string,mixed>|null
	 */
	private static function scope( array $scope ) {
		$type = isset( $scope['type'] ) ? $scope['type'] : null;
		if ( ! in_array( $type, self::SCOPES, true ) ) {
			return null;
		}
		if ( 'site' === $type ) {
			$id = isset( $scope['site_id'] ) ? $scope['site_id'] : null;
			if ( ! is_int( $id ) || $id < 1 || $id > self::MAX ) {
				return null;
			}
			return array( 'type' => 'site', 'site_id' => $id );
		}
		return array( 'type' => $type );
	}

	/**
	 * @param PDO                $db     Connection.
	 * @param string             $sql    SQL.
	 * @param array<int,mixed>   $values Values.
	 * @return PDOStatement
	 */
	private static function stmt( PDO $db, $sql, array $values ) {
		$st = $db->prepare( $sql );
		$st->execute( $values );
		return $st;
	}

	/**
	 * The current error code (re-read: callees set it).
	 *
	 * @phpstan-impure
	 * @return string
	 */
	private static function error_code() {
		return self::$last_error;
	}

	/**
	 * Record a bounded error code for an exception.
	 *
	 * @param Throwable|string $e Exception, or a code from ERRORS.
	 * @return void
	 */
	private static function fail( $e ) {
		if ( is_string( $e ) ) {
			self::$last_error = in_array( $e, self::ERRORS, true ) ? $e : 'storage';
			return;
		}
		$code = 'storage';
		if ( $e instanceof PDOException ) {
			$driver = isset( $e->errorInfo[1] ) ? (int) $e->errorInfo[1] : 0;
			if ( 1205 === $driver ) {
				$code = 'lock_timeout';
			} elseif ( 1213 === $driver ) {
				$code = 'deadlock';
			} elseif ( 1305 === $driver ) {
				$code = 'implicit_commit'; // The T2 savepoint no longer exists.
			}
		} elseif ( $e instanceof RuntimeException && in_array( $e->getMessage(), self::ERRORS, true ) ) {
			$code = $e->getMessage();
		} elseif ( ! $e instanceof RuntimeException ) {
			$code = 'source_failed';
		}
		self::$last_error = $code;
	}

	/**
	 * @param PDO $db Connection.
	 * @return void
	 */
	private static function rollback( PDO $db ) {
		try {
			if ( $db->inTransaction() ) {
				$db->rollBack();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * @param string $kind portal|installation|site|transitions|generations.
	 * @return string
	 */
	private static function table( $kind ) {
		$prefix = self::prefix();
		return in_array( $kind, array( 'transitions', 'generations', 'events', 'marker_outbox', 'site_tenants' ), true ) ? $prefix . 'rw_authority_' . $kind : $prefix . 'rwf_sec_authority_' . $kind;
	}

	/**
	 * @param string $name Portal table.
	 * @return string
	 */
	private static function wp_table( $name ) {
		return self::prefix() . 'rw_' . $name;
	}

	/** @return string */
	private static function options_table() {
		return self::prefix() . 'options';
	}

	/** @return string */
	private static function prefix() {
		global $wpdb;
		$p = null !== self::$prefix ? self::$prefix : ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' );
		return 1 === preg_match( '/^[A-Za-z0-9_]{1,32}$/', $p ) ? $p : 'invalid_prefix_';
	}

	/**
	 * @param int $site_id Site.
	 * @return array<string,mixed>|null
	 */
	private static function facts( $site_id ) {
		if ( is_callable( self::$facts_loader ) ) {
			$f = call_user_func( self::$facts_loader, $site_id );
		} else {
			$f = class_exists( 'RW_Site_Authority' ) ? RW_Site_Authority::publisher_facts( $site_id ) : null;
		}
		return is_array( $f ) ? $f : null;
	}

	/** @return string */
	private static function key_generation() {
		$g = is_callable( self::$key_generation ) ? (string) call_user_func( self::$key_generation ) : ( class_exists( 'RW_Site_Authority' ) ? RW_Site_Authority::key_generation() : '' );
		return 1 === preg_match( self::GENERATION, $g ) && str_repeat( '0', 32 ) !== $g ? $g : '';
	}

	/** @return string */
	private static function installation() {
		$i = is_callable( self::$installation ) ? (string) call_user_func( self::$installation ) : ( class_exists( 'RW_Security_Submissions' ) ? RW_Security_Submissions::installation_id() : '' );
		return 1 === preg_match( self::UUID, $i ) && '00000000-0000-0000-0000-000000000000' !== $i ? $i : '';
	}

	/** @return bool */
	private static function paused() {
		if ( is_callable( self::$paused ) ) {
			return (bool) call_user_func( self::$paused );
		}
		if ( defined( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED' ) && RW_PORTAL_REMOTE_ACTIONS_PAUSED ) {
			return true;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'rw_portal_remote_actions_paused' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- authority reads bypass the options cache.
	}

	/**
	 * @param string $step Step.
	 * @return void
	 */
	private static function pause( $step ) {
		if ( is_callable( self::$barrier ) ) {
			call_user_func( self::$barrier, $step );
		}
	}
}
