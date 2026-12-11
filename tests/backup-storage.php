<?php
/**
 * P3-05: client backup storage in Cloudflare R2 (bucket and bucket-only key per client).
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-backup-storage.php';

$bs_acc = str_repeat( 'a1', 16 );
rw_test( 'P3-05 staging and production never share a bucket', 'rw-backup-stg-c42' === RW_Maint_Backup_Storage::bucket_name( 42, 'stg' ) && 'rw-backup-prd-c42' === RW_Maint_Backup_Storage::bucket_name( 42, 'prd' ) && 'stg' === RW_Maint_Backup_Storage::env_code( 'staging' ) && 'prd' === RW_Maint_Backup_Storage::env_code( 'production' ) && 'stg' === RW_Maint_Backup_Storage::env_code( 'local' ) );
rw_test( 'P3-05 bucket names stay valid for R2', 1 === preg_match( '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', RW_Maint_Backup_Storage::bucket_name( 9999999, 'prd' ) ) );

$bs_pol = RW_Maint_Backup_Storage::client_policy( $bs_acc, 'rw-backup-stg-c42', 'perm123' );
rw_test( 'P3-05 a client key is limited to its own bucket', 1 === count( $bs_pol ) && array( 'com.cloudflare.edge.r2.bucket.' . $bs_acc . '_default_rw-backup-stg-c42' => '*' ) === $bs_pol[0]['resources'] && array( array( 'id' => 'perm123' ) ) === $bs_pol[0]['permission_groups'] && 'allow' === $bs_pol[0]['effect'] );
rw_test( 'P3-05 a client key gets object read/write only, never account permissions', 'Workers R2 Storage Bucket Item Write' === RW_Maint_Backup_Storage::PERMISSION_NAME );

$bs_c = RW_Maint_Backup_Storage::s3_credentials( 'tok-id', 'tok-value', $bs_acc );
rw_test( 'P3-05 S3 credentials follow Cloudflare: key = token id, secret = SHA-256 of the token value', 'tok-id' === $bs_c['access_key_id'] && hash( 'sha256', 'tok-value' ) === $bs_c['secret_access_key'] && 'https://' . $bs_acc . '.r2.cloudflarestorage.com' === $bs_c['endpoint'] );

rw_test( 'P3-05 without wp-config constants nothing is configured and the test says what to add', false === RW_Maint_Backup_Storage::configured() && false === RW_Maint_Backup_Storage::test_connection()['config']['ok'] );
$bs_p = RW_Maint_Backup_Storage::provision( 42 );
rw_test( 'P3-05 provisioning refuses without configuration', is_wp_error( $bs_p ) && 'rw_backup_config' === $bs_p->get_error_code() );
rw_test( 'P3-05 provisioning needs a client', is_wp_error( RW_Maint_Backup_Storage::provision( 0 ) ) );

$bs_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-backup-storage.php' );
rw_test( 'P3-05 the client secret is stored sealed, and the account token is read from wp-config only', false !== strpos( $bs_src, "RW_Maint_Secret_Box::store( self::OPTION_PREFIX . \$user_id" ) && false === strpos( $bs_src, "update_option( 'RW_MAINT_CF" ) && false !== strpos( $bs_src, "constant( 'RW_MAINT_CF_API_TOKEN' )" ) );
rw_test( 'P3-05 the audit log records the bucket and key id, never the secret', false !== strpos( $bs_src, "'backup_storage_provisioned', array( 'user_id' => \$user_id, 'bucket' => \$bucket, 'access_key_id' => \$creds['access_key_id'] )" ) && false === strpos( $bs_src, "'secret_access_key' => \$creds" ) );
rw_test( 'P3-05 the connection test and revoke need an admin and a nonce', false !== strpos( $bs_src, "check_admin_referer( 'rw_maint_cf_test' );" ) && false !== strpos( $bs_src, "current_user_can( 'manage_options' )" ) );
rw_test( 'P3-05 revoking keeps the bucket and its backups', false !== strpos( $bs_src, "'/tokens/' . rawurlencode( (string) \$record['token_id'] )" ) && false === strpos( $bs_src, "'DELETE', '/r2/buckets" ) );
