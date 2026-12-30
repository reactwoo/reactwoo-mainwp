<?php
/**
 * Authority epochs for the Flow security authority fence (ChatGPT interface
 * decision, 30 Dec 2026: react-cloud docs/architecture/
 * SECURITY-AUTHORITY-FENCE-PORTAL-PROVIDER.md and MainWP #105).
 *
 * DORMANT: no route, no event, no fence uses it. It only records epochs.
 *
 * - Every authority-changing writer advances the affected site epoch BEFORE
 *   and AFTER its change (RW_Sites, subscription status and saves, site
 *   profile capabilities, the authority credential). Raising it before
 *   denies work in flight; raising it after invalidates any snapshot read
 *   during the change. So a change and revert with no read in between
 *   (A -> B -> A) still yields a new epoch.
 * - The portal-wide remote-actions pause has its own durable epoch (row
 *   site_id = 0), raised on both pause and resume, never fanned out to
 *   sites. It is always read first (portal -> site).
 * - Reads build connect.entitlement/v1 facts, then re-read both epochs and
 *   retry if either moved, and only compare-and-swap on epoch AND
 *   fingerprint (no ABA). Fingerprint drift is reconciled as a further
 *   epoch (writers that bypass the hooks).
 * - Fail closed: missing table or row, storage failure, invalid IDs, epoch
 *   overflow, unknown installation, unprovisioned credential, a degraded
 *   writer => no snapshot or writes_allowed false.
 *
 * A remote read of this is only a preflight; the commit fence itself must
 * lock these rows in Flow's transaction (ChatGPT owns that topology).
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

final class RW_Site_Authority {

	const SCHEMA      = 'connect.security-authority/v1';
	const PORTAL_ROW  = 0;
	const TRIES       = 5;
	const MAX_EPOCH   = 9007199254740991; // 2^53 - 1: safe in JSON and in PHP ints.
	const DEGRADED    = 'rw_site_authority_degraded';
	const CREDENTIAL  = 'rw_security_authority_credential_generation';
	const PAUSE_ALIAS = 'rw_portal_remote_actions_paused';

	/** Managed-site columns whose change alters a site's authority. */
	const AUTHORITY_COLUMNS = array( 'status', 'connection_state', 'user_id', 'subscription_id', 'site_url', 'fingerprint', 'maint_site_id', 'enroll_url_override' );

	/**
	 * Hooks for writers outside RW_Sites (which calls advance_* itself).
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'add_option_' . self::PAUSE_ALIAS, array( __CLASS__, 'on_pause_change' ), 1, 0 );
		add_action( 'update_option_' . self::PAUSE_ALIAS, array( __CLASS__, 'on_pause_change' ), 1, 0 );
		add_action( 'delete_option_' . self::PAUSE_ALIAS, array( __CLASS__, 'on_pause_change' ), 1, 0 );
		add_action( 'woocommerce_subscription_status_updated', array( __CLASS__, 'on_subscription' ), 1, 1 );
		add_action( 'woocommerce_update_subscription', array( __CLASS__, 'on_subscription' ), 1, 1 );
		add_action( 'added_option', array( __CLASS__, 'on_option' ), 1, 1 );
		add_action( 'updated_option', array( __CLASS__, 'on_option' ), 1, 1 );
		add_action( 'deleted_option', array( __CLASS__, 'on_option' ), 1, 1 );
	}

	/** @return void */
	public static function on_pause_change() {
		self::advance_portal();
	}

	/**
	 * @param mixed $subscription Subscription object or ID.
	 * @return void
	 */
	public static function on_subscription( $subscription ) {
		$id = is_object( $subscription ) && method_exists( $subscription, 'get_id' ) ? (int) $subscription->get_id() : (int) $subscription;
		self::advance_subscription( $id );
	}

	/**
	 * Site profile (capabilities) changes.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function on_option( $option ) {
		if ( is_string( $option ) && 1 === preg_match( '/^rw_site_profile_([1-9][0-9]{0,18})$/', $option, $m ) ) {
			self::advance_site( (int) $m[1] );
		}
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
	 * @param int $site_id Site.
	 * @return bool
	 */
	public static function advance_site( $site_id ) {
		$site_id = (int) $site_id;
		return $site_id > 0 && self::bump( $site_id );
	}

	/**
	 * Advance every site bound to a subscription.
	 *
	 * @param int $subscription_id Subscription.
	 * @return int Sites advanced.
	 */
	public static function advance_subscription( $subscription_id ) {
		global $wpdb;
		$subscription_id = (int) $subscription_id;
		if ( $subscription_id <= 0 ) {
			return 0;
		}
		$t   = RW_DB::table( 'managed_sites' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE subscription_id = %d", $subscription_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( ! is_array( $ids ) ) {
			self::degrade();
			return 0;
		}
		$n = 0;
		foreach ( $ids as $id ) {
			$n += self::advance_site( (int) $id ) ? 1 : 0;
		}
		return $n;
	}

	/** @return bool */
	public static function advance_portal() {
		return self::bump( self::PORTAL_ROW );
	}

	/**
	 * Provision a new authority-check credential generation (the service
	 * credential itself is out of scope here). Old generations never come back.
	 *
	 * @return string The new generation (32 lowercase hex).
	 */
	public static function rotate_credential() {
		$gen = bin2hex( random_bytes( 16 ) );
		self::advance_portal();
		update_option( self::CREDENTIAL, $gen, false );
		self::advance_portal();
		return $gen;
	}

	/**
	 * Authority snapshot for a site, or null when it can't be established.
	 *
	 * @param object      $site         Managed site row.
	 * @param object|null $subscription Subscription.
	 * @param int|null    $now          Unix time.
	 * @return array<string,mixed>|null
	 */
	public static function current( $site, $subscription = null, $now = null ) {
		$site_id = isset( $site->id ) ? (int) $site->id : 0;
		if ( $site_id <= 0 || ! self::valid_id( $site->id ) || '' !== (string) get_option( self::DEGRADED, '' ) ) {
			return null;
		}
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$p = self::row( self::PORTAL_ROW );
			$r = self::row( $site_id );
			if ( false === $p || false === $r ) {
				return null; // Storage failure.
			}
			if ( null === $p || null === $r ) {
				if ( ! self::create( null === $p ? self::PORTAL_ROW : $site_id ) ) {
					return null;
				}
				continue;
			}
			$paused = self::paused();
			$e      = RW_Site_Entitlement::build( $site, $subscription, $now );
			$sec    = self::security_enabled( $site_id );
			$fp     = self::fingerprint( $e, $sec );
			$pfp    = $paused ? 'paused' : 'running';
			// Facts were read between these two reads: retry if any epoch moved.
			if ( self::row( self::PORTAL_ROW ) !== $p || self::row( $site_id ) !== $r ) {
				continue;
			}
			if ( $p['fingerprint'] !== $pfp ) {
				self::reconcile( self::PORTAL_ROW, $p, $pfp );
				continue;
			}
			if ( $r['fingerprint'] !== $fp ) {
				self::reconcile( $site_id, $r, $fp );
				continue;
			}
			if ( $p['epoch'] >= self::MAX_EPOCH || $r['epoch'] >= self::MAX_EPOCH ) {
				return null;
			}

			return self::snapshot( $e, $r['epoch'], $p['epoch'], $paused, $sec, class_exists( 'RW_Security_Submissions' ) ? RW_Security_Submissions::installation_id() : '' );
		}

		return null;
	}

	/**
	 * Preflight: the stamp work was authorised under is still the current
	 * authority and allows writes. Not a commit fence by itself.
	 *
	 * @param object               $site         Managed site row.
	 * @param object|null          $subscription Subscription.
	 * @param array<string,mixed>  $stamp        Stamp from an earlier snapshot.
	 * @param int|null             $now          Unix time.
	 * @return bool
	 */
	public static function is_current( $site, $subscription, $stamp, $now = null ) {
		if ( ! is_array( $stamp ) ) {
			return false;
		}
		$cur = self::current( $site, $subscription, $now );
		if ( null === $cur || true !== $cur['writes_allowed'] ) {
			return false;
		}
		foreach ( array( 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'credential_generation' ) as $k ) {
			if ( ! array_key_exists( $k, $stamp ) || $stamp[ $k ] !== $cur[ $k ] ) {
				return false; // Strict: same type and value; a missing field holds.
			}
		}
		return true;
	}

	/**
	 * Fingerprint of the facts that decide a site's authority.
	 *
	 * @param array<string,mixed> $e   connect.entitlement/v1.
	 * @param bool                $sec Security checks enabled for the site.
	 * @return string
	 */
	public static function fingerprint( array $e, $sec ) {
		$reasons = array_map( 'strval', (array) ( $e['reasons'] ?? array() ) );
		sort( $reasons );
		$f = array(
			'tenant'       => (int) ( $e['tenant_id'] ?? 0 ),
			'site'         => (int) ( $e['site_id'] ?? 0 ),
			'subscription' => (int) ( $e['subscription_id'] ?? 0 ),
			'url'          => strtolower( rtrim( (string) ( $e['site_url'] ?? '' ), '/' ) ), // Full URL: subdirectory installs share a host.
			'site_state'   => (string) ( $e['site_state'] ?? '' ),
			'sub_status'   => (string) ( $e['subscription_status'] ?? '' ),
			'plan'         => (string) ( $e['maintenance_plan'] ?? '' ),
			'writes'       => ! empty( $e['writes_allowed'] ),
			'reasons'      => $reasons,
			'security'     => (bool) $sec,
			'credential'   => self::credential(),
		);

		return hash( 'sha256', (string) wp_json_encode( $f ) );
	}

	/**
	 * @param array<string,mixed> $e            Entitlement.
	 * @param int                 $site_epoch   Site epoch.
	 * @param int                 $portal_epoch Portal epoch.
	 * @param bool                $paused       Portal paused.
	 * @param bool                $sec          Security enabled.
	 * @param string              $installation Enrolled installation UUID ('' when unknown).
	 * @return array<string,mixed>
	 */
	private static function snapshot( array $e, $site_epoch, $portal_epoch, $paused, $sec, $installation ) {
		$credential   = self::credential();
		$reasons      = array_values( array_map( 'strval', (array) ( $e['reasons'] ?? array() ) ) );
		foreach ( array(
			'installation_unknown'     => '' === $installation,
			'credential_unprovisioned' => '' === $credential,
			'security_not_enabled'     => ! $sec,
			'portal_paused'            => $paused,
		) as $code => $deny ) {
			if ( $deny && ! in_array( $code, $reasons, true ) ) {
				$reasons[] = $code;
			}
		}
		sort( $reasons );

		return array(
			'schema'                => self::SCHEMA,
			'installation_id'       => $installation,
			'portal_site_id'        => (int) $e['site_id'],
			'tenant_id'             => (int) $e['tenant_id'],
			'subscription_id'       => (int) $e['subscription_id'],
			'site_epoch'            => (int) $site_epoch,
			'portal_epoch'          => (int) $portal_epoch,
			'portal_paused'         => (bool) $paused,
			'credential_generation' => $credential,
			'security_enabled'      => (bool) $sec,
			'writes_allowed'        => array() === $reasons && true === $e['writes_allowed'],
			'reasons'               => $reasons,
		);
	}

	/** @return bool */
	private static function paused() {
		return 1 === (int) get_option( self::PAUSE_ALIAS, 0 );
	}

	/** @return string 32 lowercase hex or ''. */
	private static function credential() {
		$g = (string) get_option( self::CREDENTIAL, '' );
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $g ) ? $g : '';
	}

	/**
	 * @param int $site_id Site.
	 * @return bool
	 */
	private static function security_enabled( $site_id ) {
		if ( ! class_exists( 'RW_Security_Assessments' ) ) {
			return false;
		}
		$s = RW_Security_Assessments::settings( $site_id );
		return is_array( $s ) && 1 === (int) ( $s['enabled'] ?? 0 );
	}

	/**
	 * @param mixed $id ID.
	 * @return bool
	 */
	private static function valid_id( $id ) {
		return ( is_int( $id ) && $id > 0 ) || ( is_string( $id ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $id ) && (int) $id > 0 );
	}

	/**
	 * @param int $row_id Row (0 = portal).
	 * @return array{epoch:int,fingerprint:string}|null|false Null when missing, false on failure.
	 */
	private static function row( $row_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'site_authority' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT epoch, fingerprint FROM {$t} WHERE site_id = %d", $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( null === $row ) {
			return '' !== (string) $wpdb->last_error ? false : null;
		}
		if ( ! is_array( $row ) || ! is_numeric( $row['epoch'] ) || (float) $row['epoch'] > self::MAX_EPOCH ) {
			return false;
		}
		return array( 'epoch' => (int) $row['epoch'], 'fingerprint' => (string) $row['fingerprint'] );
	}

	/**
	 * Create a row at epoch 1 with no fingerprint (reconciled on read).
	 *
	 * @param int $row_id Row.
	 * @return bool True when the row exists afterwards.
	 */
	private static function create( $row_id ) {
		global $wpdb;
		$t = RW_DB::table( 'site_authority' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (site_id, epoch, fingerprint, updated_at) VALUES (%d, 1, '', %s)", $row_id, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table; a lost race leaves the winner's row.
		$wpdb->last_error = '';
		return is_array( self::row( $row_id ) );
	}

	/**
	 * Record a fingerprint at its epoch: the first one keeps the epoch, a
	 * different one (a writer that bypassed the hooks) raises it. Compare-and-
	 * swap on epoch AND fingerprint, so a writer's bump in between wins.
	 *
	 * @param int                                   $row_id Row.
	 * @param array{epoch:int,fingerprint:string}   $seen   Row as read.
	 * @param string                                $fp     New fingerprint.
	 * @return void
	 */
	private static function reconcile( $row_id, array $seen, $fp ) {
		global $wpdb;
		if ( $seen['epoch'] >= self::MAX_EPOCH ) {
			return;
		}
		$t    = RW_DB::table( 'site_authority' );
		$step = '' === $seen['fingerprint'] ? 0 : 1;
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = epoch + %d, fingerprint = %s, updated_at = %s WHERE site_id = %d AND epoch = %d AND fingerprint = %s", $step, $fp, gmdate( 'Y-m-d H:i:s' ), $row_id, $seen['epoch'], $seen['fingerprint'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * Writer bump: epoch + 1 and forget the fingerprint. Never blocks the
	 * caller; a failure marks the provider degraded so reads fail closed.
	 *
	 * @param int $row_id Row (0 = portal).
	 * @return bool
	 */
	private static function bump( $row_id ) {
		global $wpdb;
		$t = RW_DB::table( 'site_authority' );
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET epoch = epoch + 1, fingerprint = '', updated_at = %s WHERE site_id = %d AND epoch < %d", gmdate( 'Y-m-d H:i:s' ), $row_id, self::MAX_EPOCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( 1 === (int) $n ) {
				return true;
			}
			if ( false === $n ) {
				break;
			}
			$row = self::row( $row_id );
			if ( is_array( $row ) ) {
				break; // Exists but at the ceiling.
			}
			if ( false === $row || ! self::create( $row_id ) ) {
				break;
			}
			// Created at epoch 1: loop and raise it, so it differs from any earlier epoch 1.
		}
		self::degrade();
		return false;
	}

	/** @return void */
	private static function degrade() {
		update_option( self::DEGRADED, gmdate( 'c' ), false );
	}
}
