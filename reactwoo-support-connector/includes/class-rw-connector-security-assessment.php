<?php
/**
 * Local read-only assessment. Intentionally not registered as a route or job.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rw-connector-security-controls.php';

class RW_Connector_Security_Assessment {
	const REVISION = 'native-policy.v1.1';
	const MAX_ROWS_PER_KIND = 500;

	/**
	 * Explicitly invoked by a trusted local caller only. No HTTP, credentials,
	 * shell, writes to business state or direct file contents in the result.
	 * WordPress metadata APIs may populate their ordinary caches.
	 *
	 * @return array<string,mixed>
	 */
	public static function collect() {
		$started = time();
		if ( is_multisite() ) {
			return self::snapshot( true, array(), null, null, null, null, $started );
		}
		$flags = self::policy_flags();
		$core = get_bloginfo( 'version', 'raw' );
		$plugins = null;
		try {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugins = get_plugins();
		} catch ( Throwable $e ) {
			// No exception details or paths leave the collector.
			unset( $e );
		}
		$themes = null;
		try {
			$installed = wp_get_themes( array( 'errors' => null ) );
			if ( count( $installed ) <= self::MAX_ROWS_PER_KIND ) {
				$themes = array();
				foreach ( $installed as $slug => $theme ) {
					$themes[ $slug ] = $theme->errors() ? null : $theme->get( 'Version' );
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
			$themes = null;
		}
		return self::snapshot( false, $flags, $core, PHP_VERSION, $plugins, $themes, $started );
	}

	/**
	 * Read the three policy flags without enumerating installed software.
	 *
	 * @return array<string,mixed>
	 */
	private static function policy_flags() {
		return array(
			'debug'         => self::flag( 'WP_DEBUG', null ),
			'debug_display' => self::flag( 'WP_DEBUG_DISPLAY', true ),
			'file_edit'     => self::flag( 'DISALLOW_FILE_EDIT', false ),
			'admin_https'   => force_ssl_admin(),
		);
	}

	/**
	 * Minimal response for one authenticated request. The route validates the
	 * correlation ID and binds site ownership; this helper performs no auth.
	 * This response deliberately excludes all installed component metadata.
	 *
	 * @param string $request_id Correlation ID from the validated signed body.
	 * @return array<string,mixed>
	 */
	public static function collect_policy( $request_id ) {
		$started = time();
		$multi = is_multisite();
		$snapshot = self::snapshot( $multi, $multi ? array() : self::policy_flags(), null, null, null, null, $started );
		unset( $snapshot['inventory'] );
		$snapshot['schema'] = 'security.native-policy-result/v1';
		$snapshot['request_id'] = $request_id;
		return $snapshot;
	}

	/**
	 * @param string    $name    Configuration constant.
	 * @param bool|null $default Default if absent.
	 * @return bool|null
	 */
	private static function flag( $name, $default ) {
		if ( ! defined( $name ) ) {
			return $default;
		}
		$value = constant( $name );
		return is_bool( $value ) ? $value : null;
	}

	/**
	 * Produce a bounded, local observation, NOT a complete vulnerability scan.
	 * No site ID is accepted; a future authenticated adapter must bind owner
	 * and installation scope before transport. Never infer component removal.
	 *
	 * @param bool                $multisite Multisite installation.
	 * @param array<string,mixed> $flags     Known configuration flags.
	 * @param mixed               $core      Installed WordPress version.
	 * @param mixed               $php       Running PHP version.
	 * @param mixed               $plugins   get_plugins metadata or null.
	 * @param mixed               $themes    Theme slug => version or null.
	 * @param int                 $started   UTC Unix observation start.
	 * @return array<string,mixed>
	 */
	public static function snapshot( $multisite, array $flags, $core, $php, $plugins, $themes, $started ) {
		$states = RW_Connector_Security_Controls::assess( $flags['debug'] ?? null, $flags['debug_display'] ?? null, $flags['file_edit'] ?? null );
		$https = $flags['admin_https'] ?? null;
		$states['wp.admin_https_policy'] = true === $https ? 'pass' : ( false === $https ? 'fail' : 'unknown' );
		$codes = array(
			'wp.debug_display_policy' => array( 'pass' => 'debug_display_disabled', 'fail' => 'debug_display_enabled' ),
			'wp.file_edit_policy'     => array( 'pass' => 'file_edit_disabled', 'fail' => 'file_edit_not_disabled' ),
			'wp.admin_https_policy'   => array( 'pass' => 'admin_https_forced', 'fail' => 'admin_https_not_forced' ),
		);

		$checks = array();
		foreach ( $states as $id => $state ) {
			$state = $multisite ? 'manual_required' : $state;
			$checks[] = array(
				'control_id'    => $id,
				'state'         => $state,
				'evidence_code' => $multisite ? 'multisite_scope_unverified' : ( $codes[ $id ][ $state ] ?? 'policy_unobserved' ),
				'severity'      => 'fail' === $state ? 'low' : ( 'pass' === $state ? 'informational' : 'unrated' ),
			);
		}
		$inventory = array(
			'core'                => $multisite ? null : self::version( $core ),
			'php'                 => $multisite ? null : self::version( $php ),
			'plugins'             => self::components( $multisite ? null : $plugins, 'plugin' ),
			'themes'              => self::components( $multisite ? null : $themes, 'theme' ),
			'absence_is_evidence' => false,
		);
		return array(
			'schema'          => 'security.local-assessment/v1',
			'source'          => 'wp_native_metadata',
			'source_revision' => self::REVISION,
			'observed_at'     => gmdate( 'Y-m-d\TH:i:s\Z', $started ),
			'scope'           => $multisite ? 'multisite_unverified' : 'single_installation',
			'checks'          => $checks,
			'inventory'       => $inventory,
		);
	}

	/**
	 * Limit candidate metadata and exclude ambiguous component identities.
	 * WordPress caches and unreadable directories may omit entries even if
	 * every returned row validates. Never use absence to resolve a finding.
	 *
	 * @param mixed  $rows Component metadata.
	 * @param string $kind plugin or theme.
	 * @return array<string,mixed>
	 */
	private static function components( $rows, $kind ) {
		if ( ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS_PER_KIND ) {
			return array( 'state' => 'unknown', 'rows' => array() );
		}

		$found = array();
		$seen = array();
		$partial = false;
		foreach ( $rows as $key => $row ) {
			$slug = self::slug( $key, $kind );
			if ( null === $slug ) {
				$partial = true;
				continue;
			}
			if ( isset( $seen[ $slug ] ) ) {
				unset( $found[ $slug ] );
				$partial = true;
				continue;
			}
			$seen[ $slug ] = true;
			$version = self::version( 'plugin' === $kind ? ( is_array( $row ) ? ( $row['Version'] ?? null ) : null ) : $row );
			if ( null === $version ) {
				$partial = true;
				continue;
			}
			$found[ $slug ] = array( 'slug' => $slug, 'version' => $version );
		}
		ksort( $found, SORT_STRING );
		return array( 'state' => $partial ? 'partial' : 'metadata_only', 'rows' => array_values( $found ) );
	}

	/**
	 * Derive advisory identity only for conventional WordPress slugs, not
	 * arbitrary filesystem paths or nested/private component identifiers.
	 *
	 * @param mixed  $key  WordPress metadata key.
	 * @param string $kind plugin or theme.
	 * @return string|null
	 */
	private static function slug( $key, $kind ) {
		if ( ! is_string( $key ) || strlen( $key ) > 255 ) {
			return null;
		}
		if ( 'plugin' === $kind ) {
			if ( ! preg_match( '~^([a-z0-9][a-z0-9._-]*)(?:/[A-Za-z0-9][A-Za-z0-9._-]*)?\.php$~D', $key, $match ) ) {
				return null;
			}
			$key = $match[1];
		}
		return preg_match( '~^[a-z0-9][a-z0-9_-]{0,127}$~D', $key ) ? $key : null;
	}

	/**
	 * @param mixed $value Version header.
	 * @return string|null
	 */
	private static function version( $value ) {
		return is_string( $value ) && preg_match( '~^[0-9][A-Za-z0-9._+\-]{0,63}$~D', $value ) ? $value : null;
	}
}
