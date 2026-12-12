<?php
/**
 * Client backup storage in Cloudflare R2 (ReactWoo Connect P3-05, ADR-010).
 *
 * One ReactWoo R2 account; one bucket and one bucket-only key per client.
 * The account token lives only in maint's wp-config.php:
 *
 *   RW_MAINT_CF_ACCOUNT_ID  Cloudflare account ID.
 *   RW_MAINT_CF_API_TOKEN   Account token with Workers R2 Storage: Edit and
 *                           Account API Tokens: Edit, IP-restricted to maint.
 *
 * A client key can read and write objects in its own bucket and nothing
 * else ("Workers R2 Storage Bucket Item Write" on one bucket). Its S3
 * secret is the SHA-256 of the token value (Cloudflare R2 docs) and is
 * stored sealed; the account token is never stored or shown.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Backup_Storage {

	const API             = 'https://api.cloudflare.com/client/v4';
	const OPTION_PREFIX   = 'rw_maint_backup_store_';
	const PERMISSION_NAME = 'Workers R2 Storage Bucket Item Write';
	const NOTICE          = 'rw_maint_backup_storage_notice';

	public static function register() {
		add_action( 'admin_post_rw_maint_cf_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint backup-storage', array( __CLASS__, 'cli' ) );
		}
	}

	/* --------------------------------------------------------------------
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/**
	 * @return bool
	 */
	public static function configured() {
		return defined( 'RW_MAINT_CF_ACCOUNT_ID' ) && defined( 'RW_MAINT_CF_API_TOKEN' )
			&& 1 === preg_match( '/^[a-f0-9]{32}$/', (string) constant( 'RW_MAINT_CF_ACCOUNT_ID' ) )
			&& '' !== trim( (string) constant( 'RW_MAINT_CF_API_TOKEN' ) );
	}

	/**
	 * Environment code used in bucket names, so staging never writes into
	 * a production bucket.
	 *
	 * @param string $type wp_get_environment_type().
	 * @return string prd or stg.
	 */
	public static function env_code( $type ) {
		return 'production' === $type ? 'prd' : 'stg';
	}

	/**
	 * Bucket for a client: lowercase letters, digits and hyphens, 3–63 chars.
	 *
	 * @param int    $user_id Portal customer.
	 * @param string $env     prd or stg.
	 * @return string
	 */
	public static function bucket_name( $user_id, $env ) {
		$prefix = defined( 'RW_MAINT_CF_BUCKET_PREFIX' ) ? (string) constant( 'RW_MAINT_CF_BUCKET_PREFIX' ) : 'rw-backup';
		$prefix = trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $prefix ) ), '-' );
		$prefix = '' === $prefix ? 'rw-backup' : substr( $prefix, 0, 30 );

		return $prefix . '-' . ( 'prd' === $env ? 'prd' : 'stg' ) . '-c' . absint( $user_id );
	}

	/**
	 * Access policy for a client key: objects in one bucket only.
	 *
	 * @param string $account_id    Account.
	 * @param string $bucket        Bucket.
	 * @param string $permission_id Permission group id of PERMISSION_NAME.
	 * @return array<int,array<string,mixed>>
	 */
	public static function client_policy( $account_id, $bucket, $permission_id ) {
		return array(
			array(
				'effect'            => 'allow',
				'resources'         => array( 'com.cloudflare.edge.r2.bucket.' . $account_id . '_default_' . $bucket => '*' ),
				'permission_groups' => array( array( 'id' => (string) $permission_id ) ),
			),
		);
	}

	/**
	 * S3 credentials from a created token.
	 *
	 * @param string $token_id    Token id.
	 * @param string $token_value Token value (shown once).
	 * @param string $account_id  Account.
	 * @return array{access_key_id:string,secret_access_key:string,endpoint:string}
	 */
	public static function s3_credentials( $token_id, $token_value, $account_id ) {
		return array(
			'access_key_id'     => (string) $token_id,
			'secret_access_key' => hash( 'sha256', (string) $token_value ),
			'endpoint'          => 'https://' . $account_id . '.r2.cloudflarestorage.com',
		);
	}

	/* --------------------------------------------------------------------
	 * Cloudflare API
	 * ------------------------------------------------------------------ */

	/**
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path after /accounts/{id}.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array{ok:bool,status:int,result:mixed,error:string}
	 */
	public static function api( $method, $path, $body = null ) {
		$account = (string) constant( 'RW_MAINT_CF_ACCOUNT_ID' );
		$args    = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . (string) constant( 'RW_MAINT_CF_API_TOKEN' ),
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$url      = self::API . '/accounts/' . rawurlencode( $account ) . $path;
		$response = apply_filters( 'rw_maint_cf_request', null, $method, $url, $args );
		if ( null === $response ) {
			$response = wp_remote_request( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'status' => 0, 'result' => null, 'error' => 'Cloudflare could not be reached.' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$ok     = $status >= 200 && $status < 300 && is_array( $json ) && ! empty( $json['success'] );
		$error  = '';
		if ( ! $ok ) {
			$first = is_array( $json ) && ! empty( $json['errors'][0]['message'] ) ? (string) $json['errors'][0]['message'] : 'HTTP ' . $status;
			$error = substr( sanitize_text_field( $first ), 0, 200 );
		}

		return array( 'ok' => $ok, 'status' => $status, 'result' => is_array( $json ) && isset( $json['result'] ) ? $json['result'] : null, 'error' => $error );
	}

	/**
	 * Check the account token can do what provisioning needs. Creates nothing.
	 *
	 * @return array<string,array{ok:bool,message:string}>
	 */
	public static function test_connection() {
		if ( ! self::configured() ) {
			return array( 'config' => array( 'ok' => false, 'message' => 'RW_MAINT_CF_ACCOUNT_ID (32 hex characters) and RW_MAINT_CF_API_TOKEN must be set in wp-config.php.' ) );
		}
		$checks = array( 'config' => array( 'ok' => true, 'message' => 'Account ID and token are set in wp-config.php.' ) );

		$r2               = self::api( 'GET', '/r2/buckets?per_page=1' );
		$checks['r2']     = $r2['ok']
			? array( 'ok' => true, 'message' => 'R2 storage: the token can list buckets.' )
			: array( 'ok' => false, 'message' => 'R2 storage: ' . $r2['error'] . ' The token needs Account → Workers R2 Storage → Edit.' );
		$perm             = self::permission_id();
		$checks['tokens'] = '' !== $perm
			? array( 'ok' => true, 'message' => 'Client keys: the token can look up the bucket-only permission.' )
			: array( 'ok' => false, 'message' => 'Client keys: the token cannot read API token permissions. It needs Account → Account API Tokens → Edit (or create client keys by hand).' );

		return $checks;
	}

	/**
	 * @return string Permission group id for PERMISSION_NAME, or ''.
	 */
	public static function permission_id() {
		$res = self::api( 'GET', '/tokens/permission_groups?name=' . rawurlencode( self::PERMISSION_NAME ) );
		if ( ! $res['ok'] || ! is_array( $res['result'] ) ) {
			return '';
		}
		foreach ( $res['result'] as $group ) {
			if ( is_array( $group ) && isset( $group['id'], $group['name'] ) && self::PERMISSION_NAME === $group['name'] ) {
				return (string) $group['id'];
			}
		}

		return '';
	}

	/**
	 * Create (or reuse) a client's bucket and bucket-only key.
	 *
	 * @param int $user_id Portal customer.
	 * @return array{bucket:string,endpoint:string,access_key_id:string,created:bool}|WP_Error Public details only.
	 */
	public static function provision( $user_id ) {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return new WP_Error( 'rw_backup_client', 'A client (portal user ID) is required.' );
		}
		$existing = self::stored( $user_id );
		if ( null !== $existing ) {
			return array( 'bucket' => $existing['bucket'], 'endpoint' => $existing['endpoint'], 'access_key_id' => $existing['access_key_id'], 'created' => false );
		}
		if ( ! self::configured() ) {
			return new WP_Error( 'rw_backup_config', 'Cloudflare is not configured on this hub.' );
		}
		$account = (string) constant( 'RW_MAINT_CF_ACCOUNT_ID' );
		$bucket  = self::bucket_name( $user_id, self::env_code( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production' ) );

		$made = self::api( 'POST', '/r2/buckets', array( 'name' => $bucket ) );
		if ( ! $made['ok'] && 409 !== $made['status'] ) {
			return new WP_Error( 'rw_backup_bucket', 'The bucket could not be created: ' . $made['error'] );
		}
		$perm = self::permission_id();
		if ( '' === $perm ) {
			return new WP_Error( 'rw_backup_permission', 'The bucket exists, but the hub token cannot create bucket-only keys. Create one by hand for ' . $bucket . '.' );
		}
		$token = self::api(
			'POST',
			'/tokens',
			array(
				'name'     => 'ReactWoo backups ' . $bucket,
				'policies' => self::client_policy( $account, $bucket, $perm ),
			)
		);
		$res = is_array( $token['result'] ) ? $token['result'] : array();
		if ( ! $token['ok'] || empty( $res['id'] ) || empty( $res['value'] ) ) {
			return new WP_Error( 'rw_backup_key', 'The client key could not be created: ' . $token['error'] );
		}
		$creds  = self::s3_credentials( (string) $res['id'], (string) $res['value'], $account );
		$record = array_merge( $creds, array( 'bucket' => $bucket, 'token_id' => (string) $res['id'], 'created_at' => gmdate( 'c' ) ) );
		RW_Maint_Secret_Box::store( self::OPTION_PREFIX . $user_id, (string) wp_json_encode( $record ) );
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'backup_storage_provisioned', array( 'user_id' => $user_id, 'bucket' => $bucket, 'access_key_id' => $creds['access_key_id'] ) );
		}

		return array( 'bucket' => $bucket, 'endpoint' => $creds['endpoint'], 'access_key_id' => $creds['access_key_id'], 'created' => true );
	}

	/**
	 * Full stored record, secret included. For pushing to the client's
	 * sites only; never print it.
	 *
	 * @param int $user_id Portal customer.
	 * @return array<string,string>|null
	 */
	public static function stored( $user_id ) {
		$opened = RW_Maint_Secret_Box::read( self::OPTION_PREFIX . absint( $user_id ) );
		if ( '' === $opened['value'] ) {
			return null;
		}
		$record = json_decode( $opened['value'], true );

		return is_array( $record ) && ! empty( $record['bucket'] ) && ! empty( $record['access_key_id'] ) && ! empty( $record['secret_access_key'] ) ? $record : null;
	}

	/**
	 * Revoke a client's key (offboarding). The bucket and its backups stay
	 * until the agreed retention ends.
	 *
	 * @param int $user_id Portal customer.
	 * @return true|WP_Error
	 */
	public static function revoke( $user_id ) {
		$record = self::stored( $user_id );
		if ( null === $record ) {
			return new WP_Error( 'rw_backup_none', 'This client has no backup key.' );
		}
		if ( ! self::configured() ) {
			return new WP_Error( 'rw_backup_config', 'Cloudflare is not configured on this hub.' );
		}
		$res = self::api( 'DELETE', '/tokens/' . rawurlencode( (string) $record['token_id'] ) );
		if ( ! $res['ok'] && 404 !== $res['status'] ) {
			return new WP_Error( 'rw_backup_revoke', 'The key could not be revoked: ' . $res['error'] );
		}
		delete_option( self::OPTION_PREFIX . absint( $user_id ) );
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'backup_storage_revoked', array( 'user_id' => absint( $user_id ), 'bucket' => (string) $record['bucket'] ) );
		}

		return true;
	}

	/**
	 * Destination body for one site: the client's bucket, a folder per site.
	 * The folder is the host plus the site ID, so two sites on one host
	 * never share a folder.
	 *
	 * @param array<string,string> $record   Stored record.
	 * @param string               $site_url Site URL.
	 * @param int                  $site_id  Portal site ID.
	 * @return array<string,string>
	 */
	public static function destination_for( array $record, $site_url, $site_id ) {
		$host   = strtolower( (string) wp_parse_url( (string) $site_url, PHP_URL_HOST ) );
		$folder = trim( (string) preg_replace( '/[^a-z0-9.-]+/', '-', (string) preg_replace( '/^www\./', '', $host ) ), '-.' );

		return array(
			'type'              => 'r2',
			'endpoint'          => (string) preg_replace( '#^https://#', '', (string) $record['endpoint'] ),
			'bucket'            => (string) $record['bucket'],
			'folder'            => ( '' === $folder ? 'site' : substr( $folder, 0, 100 ) ) . '-s' . absint( $site_id ),
			'access_key_id'     => (string) $record['access_key_id'],
			'secret_access_key' => (string) $record['secret_access_key'],
		);
	}

	/**
	 * Send (or clear) the client's destination to each of their sites,
	 * through the portal, which holds the site keys.
	 *
	 * @param int  $user_id Portal customer.
	 * @param bool $clear   Remove the destination instead.
	 * @return array<int,array{site:int,ok:bool,message:string}>|WP_Error
	 */
	public static function push( $user_id, $clear = false ) {
		global $wpdb;
		$record = self::stored( $user_id );
		if ( null === $record && ! $clear ) {
			return new WP_Error( 'rw_backup_none', 'This client has no backup storage yet. Run provision first.' );
		}
		$table = RW_Maint_DB::table( 'sites' );
		$sites = $wpdb->get_results( $wpdb->prepare( "SELECT portal_site_id, site_url FROM {$table} WHERE user_id = %d AND status = 'active'", absint( $user_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		$out   = array();
		foreach ( (array) $sites as $site ) {
			$body   = array(
				'schema'      => 'connect.backup-destination/v1',
				'destination' => $clear || null === $record ? null : self::destination_for( $record, (string) $site['site_url'], (int) $site['portal_site_id'] ),
			);
			$result = RW_Maint_Portal_Client::signed_post( '/reactwoo/v1/hub/sites/' . (int) $site['portal_site_id'] . '/backup-destination', $body );
			$ok     = ! is_wp_error( $result ) && is_array( $result ) && isset( $result['applied'] );
			$note   = $ok ? ( 'none' === $result['applied'] ? 'cleared' : 'set to ' . $result['bucket'] . '/' . $result['folder'] ) . ( empty( $result['updraftplus'] ) ? ' (UpdraftPlus is not active on this site)' : '' ) : ( is_wp_error( $result ) ? $result->get_error_message() : 'unexpected answer' );
			$out[]  = array( 'site' => (int) $site['portal_site_id'], 'ok' => $ok, 'message' => $note );
		}
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( $clear ? 'backup_destination_cleared' : 'backup_destination_pushed', array( 'user_id' => absint( $user_id ), 'sites' => count( $out ), 'failed' => count( array_filter( $out, static function ( $r ) { return ! $r['ok']; } ) ) ) );
		}

		return $out;
	}

	/* --------------------------------------------------------------------
	 * Admin and WP-CLI
	 * ------------------------------------------------------------------ */

	/**
	 * Settings screen: a "Test Cloudflare connection" button.
	 *
	 * @return void
	 */
	public static function render_settings_box() {
		echo '<h2>Client backup storage (Cloudflare R2)</h2>';
		echo '<p>' . ( self::configured() ? 'Cloudflare is configured in wp-config.php. The token is never shown here.' : 'Not configured: add RW_MAINT_CF_ACCOUNT_ID and RW_MAINT_CF_API_TOKEN to wp-config.php.' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'rw_maint_cf_test' );
		echo '<input type="hidden" name="action" value="rw_maint_cf_test" />';
		echo '<button type="submit" class="button">Test Cloudflare connection</button> <span class="description">Checks permissions only. Creates nothing.</span></form>';
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rw_maint_cf_test' );
		set_transient( self::NOTICE . '_' . get_current_user_id(), self::test_connection(), 120 );
		wp_safe_redirect( admin_url( 'options-general.php?page=rw-maint-settings' ) );
		exit;
	}

	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key    = self::NOTICE . '_' . get_current_user_id();
		$checks = get_transient( $key );
		if ( ! is_array( $checks ) ) {
			return;
		}
		delete_transient( $key );
		$all_ok = ! in_array( false, array_map( static function ( $c ) { return ! empty( $c['ok'] ); }, $checks ), true );
		echo '<div class="notice ' . ( $all_ok ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p><strong>Cloudflare connection test</strong></p><ul>';
		foreach ( $checks as $check ) {
			echo '<li>' . ( ! empty( $check['ok'] ) ? '✔ ' : '✖ ' ) . esc_html( (string) $check['message'] ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * wp rw-maint backup-storage test
	 * wp rw-maint backup-storage provision <user_id>
	 * wp rw-maint backup-storage status <user_id>
	 * wp rw-maint backup-storage push <user_id>
	 * wp rw-maint backup-storage clear <user_id>
	 * wp rw-maint backup-storage revoke <user_id>
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd  = isset( $args[0] ) ? $args[0] : 'test';
		$user = isset( $args[1] ) ? absint( $args[1] ) : 0;
		if ( 'test' === $cmd ) {
			foreach ( self::test_connection() as $check ) {
				WP_CLI::log( ( $check['ok'] ? 'OK    ' : 'FAIL  ' ) . $check['message'] );
			}
			return;
		}
		if ( 'provision' === $cmd ) {
			$res = self::provision( $user );
			if ( is_wp_error( $res ) ) {
				WP_CLI::error( $res->get_error_message() );
			}
			WP_CLI::success( ( $res['created'] ? 'Created' : 'Already set up' ) . ": bucket {$res['bucket']}, key {$res['access_key_id']}, endpoint {$res['endpoint']}." );
			return;
		}
		if ( 'status' === $cmd ) {
			$rec = self::stored( $user );
			WP_CLI::log( null === $rec ? 'No backup storage for this client.' : "Bucket {$rec['bucket']}, key {$rec['access_key_id']}, created {$rec['created_at']}." );
			return;
		}
		if ( 'push' === $cmd || 'clear' === $cmd ) {
			$res = self::push( $user, 'clear' === $cmd );
			if ( is_wp_error( $res ) ) {
				WP_CLI::error( $res->get_error_message() );
			}
			if ( array() === $res ) {
				WP_CLI::log( 'This client has no active sites.' );
			}
			foreach ( $res as $row ) {
				WP_CLI::log( ( $row['ok'] ? 'OK    ' : 'FAIL  ' ) . 'site ' . $row['site'] . ': ' . $row['message'] );
			}
			return;
		}
		if ( 'revoke' === $cmd ) {
			$res = self::revoke( $user );
			if ( is_wp_error( $res ) ) {
				WP_CLI::error( $res->get_error_message() );
			}
			WP_CLI::success( 'Key revoked. The bucket and its backups were kept.' );
			return;
		}
		WP_CLI::error( 'Use: test | provision <user_id> | status <user_id> | push <user_id> | clear <user_id> | revoke <user_id>' );
	}
}
