<?php
/**
 * Minimal AWS Signature Version 4 for Cloudflare R2 (ReactWoo Connect P3-06).
 *
 * Two operations only: list objects under a prefix, and make a presigned
 * GET link that expires. Region "auto", service "s3", path-style URLs
 * (https://<account>.r2.cloudflarestorage.com/<bucket>/<key>).
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_S3 {

	const REGION  = 'auto';
	const SERVICE = 's3';

	/**
	 * RFC 3986 encoding as SigV4 wants it.
	 *
	 * @param string $value Value.
	 * @param bool   $slash Keep "/" (paths) or encode it (query values).
	 * @return string
	 */
	public static function encode( $value, $slash = false ) {
		$out = rawurlencode( (string) $value );

		return $slash ? str_replace( '%2F', '/', $out ) : $out;
	}

	/**
	 * @param array<string,string> $query Query parameters.
	 * @return string Canonical query string.
	 */
	public static function canonical_query( array $query ) {
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[ self::encode( $k ) ] = self::encode( $v );
		}
		ksort( $pairs, SORT_STRING );
		$parts = array();
		foreach ( $pairs as $k => $v ) {
			$parts[] = $k . '=' . $v;
		}

		return implode( '&', $parts );
	}

	/**
	 * @param string $secret Secret access key.
	 * @param string $date   Ymd.
	 * @param string $region Region.
	 * @return string Binary signing key.
	 */
	public static function signing_key( $secret, $date, $region = self::REGION ) {
		$k = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k = hash_hmac( 'sha256', $region, $k, true );
		$k = hash_hmac( 'sha256', self::SERVICE, $k, true );

		return hash_hmac( 'sha256', 'aws4_request', $k, true );
	}

	/**
	 * Presigned GET URL for a host and canonical path.
	 *
	 * @param string $host    Host.
	 * @param string $path    Canonical (encoded) path.
	 * @param string $key_id  Access key ID.
	 * @param string $secret  Secret access key.
	 * @param int    $expires Seconds (max 604800).
	 * @param int    $now     Time.
	 * @param string $region  Region.
	 * @return string
	 */
	public static function presign_url( $host, $path, $key_id, $secret, $expires, $now, $region = self::REGION ) {
		$amz_date = gmdate( 'Ymd\THis\Z', (int) $now );
		$date     = gmdate( 'Ymd', (int) $now );
		$scope    = $date . '/' . $region . '/' . self::SERVICE . '/aws4_request';
		$query    = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $key_id . '/' . $scope,
			'X-Amz-Date'          => $amz_date,
			'X-Amz-Expires'       => (string) max( 1, min( 604800, (int) $expires ) ),
			'X-Amz-SignedHeaders' => 'host',
		);
		$canonical = "GET\n" . $path . "\n" . self::canonical_query( $query ) . "\nhost:" . $host . "\n\nhost\nUNSIGNED-PAYLOAD";
		$to_sign   = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical );
		$query['X-Amz-Signature'] = hash_hmac( 'sha256', $to_sign, self::signing_key( $secret, $date, $region ) );

		return 'https://' . $host . $path . '?' . self::canonical_query( $query );
	}

	/**
	 * Presigned GET URL for one R2 object (path style).
	 *
	 * @param string $endpoint Host (<account>.r2.cloudflarestorage.com).
	 * @param string $bucket   Bucket.
	 * @param string $key      Object key.
	 * @param string $key_id   Access key ID.
	 * @param string $secret   Secret access key.
	 * @param int    $expires  Seconds.
	 * @param int    $now      Time.
	 * @return string
	 */
	public static function presign_get( $endpoint, $bucket, $key, $key_id, $secret, $expires, $now ) {
		return self::presign_url( $endpoint, '/' . self::encode( $bucket, true ) . '/' . self::encode( $key, true ), $key_id, $secret, $expires, $now );
	}

	/**
	 * Signed headers for a GET request (used for listing).
	 *
	 * @param string               $endpoint Host.
	 * @param string               $path     Canonical path.
	 * @param array<string,string> $query    Query.
	 * @param string               $key_id   Key ID.
	 * @param string               $secret   Secret.
	 * @param int                  $now      Time.
	 * @return array<string,string>
	 */
	public static function signed_get_headers( $endpoint, $path, array $query, $key_id, $secret, $now ) {
		$amz_date = gmdate( 'Ymd\THis\Z', (int) $now );
		$date     = gmdate( 'Ymd', (int) $now );
		$scope    = $date . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';
		$payload  = hash( 'sha256', '' );
		$headers  = "host:" . $endpoint . "\nx-amz-content-sha256:" . $payload . "\nx-amz-date:" . $amz_date . "\n";
		$signed   = 'host;x-amz-content-sha256;x-amz-date';
		$canon    = "GET\n" . $path . "\n" . self::canonical_query( $query ) . "\n" . $headers . "\n" . $signed . "\n" . $payload;
		$to_sign  = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canon );
		$sig      = hash_hmac( 'sha256', $to_sign, self::signing_key( $secret, $date ) );

		return array(
			'x-amz-content-sha256' => $payload,
			'x-amz-date'           => $amz_date,
			'Authorization'        => 'AWS4-HMAC-SHA256 Credential=' . $key_id . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $sig,
		);
	}

	/**
	 * List objects under a prefix (ListObjectsV2, follows continuation).
	 *
	 * @param string $endpoint Host.
	 * @param string $bucket   Bucket.
	 * @param string $prefix   Prefix.
	 * @param string $key_id   Key ID.
	 * @param string $secret   Secret.
	 * @return array<int,array{key:string,size:int,modified:int}>|WP_Error
	 */
	public static function list_objects( $endpoint, $bucket, $prefix, $key_id, $secret ) {
		$out   = array();
		$token = '';
		for ( $page = 0; $page < 20; $page++ ) {
			$query = array( 'list-type' => '2', 'prefix' => (string) $prefix );
			if ( '' !== $token ) {
				$query['continuation-token'] = $token;
			}
			$path     = '/' . self::encode( $bucket, true );
			$headers  = self::signed_get_headers( $endpoint, $path, $query, $key_id, $secret, time() );
			$url      = 'https://' . $endpoint . $path . '?' . self::canonical_query( $query );
			$response = apply_filters( 'rw_maint_s3_request', null, $url, $headers );
			if ( null === $response ) {
				$response = wp_remote_get( $url, array( 'timeout' => 20, 'headers' => $headers ) );
			}
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return new WP_Error( 'rw_s3_list', 'The backup storage could not be listed.' );
			}
			$parsed = self::parse_list( (string) wp_remote_retrieve_body( $response ) );
			if ( null === $parsed ) {
				return new WP_Error( 'rw_s3_list', 'The backup storage answered in an unexpected format.' );
			}
			$out = array_merge( $out, $parsed['objects'] );
			if ( '' === $parsed['next'] ) {
				break;
			}
			$token = $parsed['next'];
		}

		return $out;
	}

	/**
	 * @param string $xml ListObjectsV2 answer.
	 * @return array{objects:array<int,array{key:string,size:int,modified:int}>,next:string}|null
	 */
	public static function parse_list( $xml ) {
		if ( '' === trim( (string) $xml ) || ! function_exists( 'simplexml_load_string' ) ) {
			return null;
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = simplexml_load_string( (string) $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( false === $doc ) {
			return null;
		}
		$objects = array();
		foreach ( $doc->Contents as $item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML.
			$objects[] = array(
				'key'      => (string) $item->Key, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'size'     => (int) $item->Size, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'modified' => (int) strtotime( (string) $item->LastModified ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			);
		}
		$truncated = 'true' === strtolower( (string) $doc->IsTruncated ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return array( 'objects' => $objects, 'next' => $truncated ? (string) $doc->NextContinuationToken : '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
