<?php
/**
 * Pure HTTP security-header assessment of one trusted, bounded capture.
 * No transport, redirects, persistence, registration or scanning schedule.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RW_Maint_Security_HTTP_Assessment {
	const REVISION         = 'http-headers.v1';
	const MAX_CAPTURE_AGE  = 900;
	const MAX_HEADER_LINES = 64;
	const MAX_HEADER_BYTES = 32768;
	const MAX_FIELD_BYTES  = 4096;
	const HSTS_TARGET      = 31536000;
	const HEADERS          = array( 'content-type', 'strict-transport-security', 'x-content-type-options', 'referrer-policy', 'content-security-policy', 'content-security-policy-report-only' );
	const CONTROLS         = array( 'http.hsts_policy', 'http.nosniff_policy', 'http.referrer_policy', 'http.csp_header_policy' );

	/**
	 * The authenticated hub adapter must construct the capture from transport
	 * metadata; these flags are NOT proof of authorization or TLS on their own.
	 * Capture exactly one approved public page, no redirect followed, valid
	 * hostname/chain, complete header lines (including duplicate fields).
	 * Never pass untrusted request JSON, cookies or other sensitive fields.
	 *
	 * @param array<string,mixed> $capture Trusted internal response metadata.
	 * @param int                 $now Current UTC Unix time.
	 * @return array<string,mixed> Local observations only; no raw values.
	 */
	public static function assess( array $capture, $now ) {
		$at = $capture['captured_at'] ?? null;
		$fresh = is_int( $at ) && $at > 0 && $at <= $now && $now - $at <= self::MAX_CAPTURE_AGE;
		$out = array(
			'schema'          => 'security.http-assessment/v1',
			'source'          => 'hub_http_headers',
			'source_revision' => self::REVISION,
			'observed_at'     => $fresh ? gmdate( 'Y-m-d\TH:i:s\Z', $at ) : null,
			'scope'           => 'one_https_html_response',
			'checks'          => self::unknown_checks( 'capture_unverified' ),
		);
		if ( ! $fresh ) {
			$out['checks'] = self::unknown_checks( 'capture_time_unverified' );
			return $out;
		}
		if ( true !== ( $capture['scope_verified'] ?? null ) ||
			true !== ( $capture['tls_verified'] ?? null ) ||
			true !== ( $capture['headers_complete'] ?? null ) ||
			false !== ( $capture['redirect_followed'] ?? null ) ||
			'https' !== ( $capture['scheme'] ?? null ) ||
			200 !== ( $capture['status'] ?? null ) ) {
			return $out;
		}
		$headers = self::headers( $capture['headers'] ?? null );
		if ( null === $headers ) {
			$out['checks'] = self::unknown_checks( 'header_capture_invalid' );
			return $out;
		}
		$type = $headers['content-type'] ?? array();
		if ( 1 !== count( $type ) || 'text/html' !== strtolower( trim( explode( ';', $type[0], 2 )[0] ) ) || false !== strpos( $type[0], ',' ) ) {
			$out['checks'] = self::unknown_checks( 'html_response_unverified' );
			return $out;
		}
		$out['checks'] = array(
			self::hsts( $headers['strict-transport-security'] ?? array() ),
			self::nosniff( $headers['x-content-type-options'] ?? array() ),
			self::referrer( $headers['referrer-policy'] ?? array() ),
			self::csp( $headers['content-security-policy'] ?? array(), $headers['content-security-policy-report-only'] ?? array() ),
		);
		return $out;
	}

	/**
	 * Preserve duplicate lines; never normalize away conflicting values.
	 * Only the allowlisted fields are accepted from the future adapter.
	 *
	 * @param mixed $rows List of name/value header lines.
	 * @return array<string,array<int,string>>|null
	 */
	private static function headers( $rows ) {
		if ( ! is_array( $rows ) || count( $rows ) > self::MAX_HEADER_LINES ) {
			return null;
		}
		$headers = array();
		$bytes = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || 2 !== count( $row ) || ! is_string( $row['name'] ?? null ) || ! is_string( $row['value'] ?? null ) ||
				strlen( $row['name'] ) > 64 || strlen( $row['value'] ) > self::MAX_FIELD_BYTES ||
				preg_match( '/[\x00-\x08\x0a-\x1f\x7f]/', $row['value'] ) ) {
				return null;
			}
			$bytes += strlen( $row['name'] ) + strlen( $row['value'] );
			$name = strtolower( $row['name'] );
			if ( $bytes > self::MAX_HEADER_BYTES || ! in_array( $name, self::HEADERS, true ) ) {
				return null;
			}
			$headers[ $name ][] = trim( $row['value'], " \t" );
		}
		return $headers;
	}

	/**
	 * @param string $reason Fixed reason code.
	 * @return array<int,array<string,string>>
	 */
	private static function unknown_checks( $reason ) {
		$result = array();
		foreach ( self::CONTROLS as $id ) {
			$result[] = self::check( $id, 'unknown', $reason );
		}
		return $result;
	}

	/**
	 * @param string $id Control ID.
	 * @param string $state Observation state.
	 * @param string $code Fixed reason code, never remote header text.
	 * @return array<string,string>
	 */
	private static function check( $id, $state, $code ) {
		return array(
			'control_id'    => $id,
			'state'         => $state,
			'evidence_code' => $code,
			'severity'      => 'fail' === $state ? 'low' : ( 'pass' === $state ? 'informational' : 'unrated' ),
		);
	}

	/**
	 * Narrow product policy: a single valid HSTS header with at least one
	 * year of max-age. No claim about preload, subdomains or TLS protocol.
	 *
	 * @param array<int,string> $values All HSTS field lines.
	 * @return array<string,string>
	 */
	private static function hsts( array $values ) {
		$id = 'http.hsts_policy';
		if ( array() === $values ) {
			return self::check( $id, 'fail', 'hsts_header_absent' );
		}
		if ( 1 !== count( $values ) || '' === $values[0] ) {
			return self::check( $id, 'unknown', 'hsts_header_ambiguous' );
		}
		$age = null;
		$seen = array();
		foreach ( explode( ';', $values[0] ) as $raw ) {
			$part = trim( $raw, " \t" );
			if ( '' === $part ) {
				continue;
			}
			$pair = explode( '=', $part, 2 );
			$name = strtolower( trim( $pair[0], " \t" ) );
			if ( isset( $seen[ $name ] ) ) {
				return self::check( $id, 'unknown', 'hsts_header_ambiguous' );
			}
			$seen[ $name ] = true;
			if ( 'max-age' === $name && 2 === count( $pair ) && preg_match( '/\A(?:[0-9]{1,10}|"[0-9]{1,10}")\z/', trim( $pair[1], " \t" ) ) ) {
				// Float is exact for <=10 decimal digits even on 32-bit PHP.
				$age = (float) trim( trim( $pair[1], " \t" ), '"' );
			} elseif ( ! in_array( $name, array( 'includesubdomains', 'preload' ), true ) || 1 !== count( $pair ) ) {
				return self::check( $id, 'unknown', 'hsts_header_unrecognized' );
			}
		}
		if ( null === $age ) {
			return self::check( $id, 'unknown', 'hsts_max_age_unverified' );
		}
		if ( $age < self::HSTS_TARGET ) {
			return self::check( $id, 'fail', 0.0 === $age ? 'hsts_disabled' : 'hsts_max_age_below_policy' );
		}
		return self::check( $id, 'pass', 'hsts_max_age_meets_policy' );
	}

	/**
	 * @param array<int,string> $values All X-Content-Type-Options lines.
	 * @return array<string,string>
	 */
	private static function nosniff( array $values ) {
		$id = 'http.nosniff_policy';
		if ( array() === $values ) {
			return self::check( $id, 'fail', 'nosniff_header_absent' );
		}
		return 1 === count( $values ) && 'nosniff' === strtolower( $values[0] )
			? self::check( $id, 'pass', 'nosniff_header_present' )
			: self::check( $id, 'unknown', 'nosniff_header_unverified' );
	}

	/**
	 * @param array<int,string> $values All Referrer-Policy lines.
	 * @return array<string,string>
	 */
	private static function referrer( array $values ) {
		$id = 'http.referrer_policy';
		if ( array() === $values ) {
			// Modern browsers have a safer default; absence isn't an exploit.
			return self::check( $id, 'manual_required', 'referrer_browser_default_unverified' );
		}
		if ( 1 !== count( $values ) ) {
			return self::check( $id, 'manual_required', 'referrer_policy_ambiguous' );
		}
		$value = strtolower( $values[0] );
		if ( in_array( $value, array( 'no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin' ), true ) ) {
			return self::check( $id, 'pass', 'referrer_explicit_restrictive_policy' );
		}
		if ( 'unsafe-url' === $value ) {
			return self::check( $id, 'fail', 'referrer_unsafe_url_policy' );
		}
		return self::check( $id, 'manual_required', 'referrer_policy_review_required' );
	}

	/**
	 * Presence of CSP is not proof of effective XSS protection. Never export
	 * directives/nonces or classify a policy as effective without review.
	 * @param array<int,string> $enforced Enforced CSP lines.
	 * @param array<int,string> $report   Report-only CSP lines.
	 * @return array<string,string>
	 */
	private static function csp( array $enforced, array $report ) {
		$id = 'http.csp_header_policy';
		if ( array() === $enforced ) {
			return self::check( $id, 'fail', array() === $report ? 'csp_header_absent' : 'csp_report_only' );
		}
		return self::check( $id, 'manual_required', 'csp_directives_review_required' );
	}
}
