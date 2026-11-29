<?php
/**
 * Encrypts connection secrets before they are stored in the database.
 *
 * Key, in order of preference:
 * 1. A 32-byte key in the RW_CONNECTOR_ENCRYPTION_KEY constant (raw, hex or base64).
 * 2. A key derived from the AUTH_KEY and SECURE_AUTH_KEY salts in wp-config.php.
 * 3. A random key kept in an option (only when the salts are missing or still
 *    the WordPress placeholder; this protects less than 1 and 2).
 *
 * Values are XChaCha20-Poly1305 sealed with the option name as associated data,
 * so a sealed value cannot be moved to another option. A stored value without
 * the prefix is treated as legacy plain text so existing installs keep working
 * and are re-sealed on next read.
 *
 * Keep this class identical to RW_Portal_Secret_Box and RW_Maint_Secret_Box apart from their names.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Secret_Box {

	const PREFIX          = 'rwsb1:';
	const CONTEXT         = 'reactwoo-support-connector/secret-box/v1';
	const KEY_CONSTANT    = 'RW_CONNECTOR_ENCRYPTION_KEY';
	const FALLBACK_OPTION = 'rw_connector_encryption_key';
	const PLACEHOLDER     = 'put your unique phrase here';

	/**
	 * Seal a secret for storage under $option.
	 *
	 * @param string $plaintext Secret.
	 * @param string $option    Option name the value is stored under.
	 * @return string Sealed value, or '' when encryption is unavailable.
	 */
	public static function seal( $plaintext, $option ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext || ! self::available() ) {
			return '';
		}

		$key   = self::key();
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$box   = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, self::ad( $option ), $nonce, $key );

		return self::PREFIX . base64_encode( self::fingerprint( $key ) . $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Open a stored value.
	 *
	 * @param mixed  $stored Value read from the database.
	 * @param string $option Option name it was read from.
	 * @return array { value: string, state: 'empty'|'sealed'|'legacy'|'unreadable' }
	 */
	public static function open( $stored, $option ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return array( 'value' => '', 'state' => 'empty' );
		}

		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return array( 'value' => $stored, 'state' => 'legacy' );
		}

		if ( ! self::available() ) {
			return array( 'value' => '', 'state' => 'unreadable' );
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$min = 8 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
		if ( ! is_string( $raw ) || strlen( $raw ) < $min ) {
			return array( 'value' => '', 'state' => 'unreadable' );
		}

		$key = self::key();
		if ( ! hash_equals( self::fingerprint( $key ), substr( $raw, 0, 8 ) ) ) {
			return array( 'value' => '', 'state' => 'unreadable' );
		}

		$nonce = substr( $raw, 8, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$box   = substr( $raw, 8 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $box, self::ad( $option ), $nonce, $key );
		if ( ! is_string( $plain ) || '' === $plain ) {
			return array( 'value' => '', 'state' => 'unreadable' );
		}

		return array( 'value' => $plain, 'state' => 'sealed' );
	}

	/**
	 * Store a secret sealed. Falls back to plain text only when sodium is
	 * unavailable, so a site can still connect on a broken PHP build.
	 *
	 * @param string $option Option name.
	 * @param string $secret Secret.
	 * @return void
	 */
	public static function store( $option, $secret ) {
		$sealed = self::seal( $secret, $option );
		update_option( $option, '' !== $sealed ? $sealed : (string) $secret, false );
	}

	/**
	 * Read a secret, re-sealing a legacy plain-text value in place.
	 *
	 * @param string $option Option name.
	 * @return array { value: string, state: string }
	 */
	public static function read( $option ) {
		$opened = self::open( get_option( $option, '' ), $option );
		if ( 'legacy' === $opened['state'] && self::available() ) {
			self::store( $option, $opened['value'] );
		}

		return $opened;
	}

	/**
	 * Settings API sanitize callback for a secret field.
	 *
	 * A blank submission keeps the stored value, an already sealed value passes
	 * through (update_option() runs this callback too), anything else is
	 * normalised and sealed.
	 *
	 * @param mixed         $value     Submitted value.
	 * @param string        $option    Option name.
	 * @param callable|null $normalise Optional normaliser for the plain value.
	 * @return string
	 */
	public static function sanitize_setting( $value, $option, $normalise = null ) {
		if ( is_string( $value ) && 0 === strpos( $value, self::PREFIX ) ) {
			return $value;
		}

		$value = sanitize_text_field( (string) $value );
		if ( '' === $value ) {
			return (string) get_option( $option, '' );
		}

		if ( is_callable( $normalise ) ) {
			$value = (string) call_user_func( $normalise, $value );
		}

		$sealed = self::seal( $value, $option );

		return '' !== $sealed ? $sealed : $value;
	}

	/**
	 * Whether a secret is stored under $option (sealed or legacy).
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function has( $option ) {
		$stored = get_option( $option, '' );

		return is_string( $stored ) && '' !== $stored;
	}

	/**
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'random_bytes' )
			&& defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES' );
	}

	/**
	 * Where the key comes from: constant, wordpress or generated.
	 *
	 * @return string
	 */
	public static function key_source() {
		if ( null !== self::constant_key() ) {
			return 'constant';
		}

		return self::salts_usable() ? 'wordpress' : 'generated';
	}

	/**
	 * @return string 32-byte key.
	 */
	private static function key() {
		$constant = self::constant_key();
		if ( null !== $constant ) {
			return $constant;
		}

		if ( self::salts_usable() ) {
			return hash_hkdf( 'sha256', AUTH_KEY . "\0" . SECURE_AUTH_KEY, 32, self::CONTEXT, 'reactwoo' );
		}

		return self::generated_key();
	}

	/**
	 * @return string|null
	 */
	private static function constant_key() {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return null;
		}

		return self::parse_key( constant( self::KEY_CONSTANT ) );
	}

	/**
	 * @param mixed $value Raw, hex or base64 key.
	 * @return string|null
	 */
	private static function parse_key( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );
		if ( 32 === strlen( $value ) ) {
			return $value;
		}
		if ( preg_match( '/^[a-f0-9]{64}$/i', $value ) ) {
			return hex2bin( $value );
		}
		$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		return ( is_string( $decoded ) && 32 === strlen( $decoded ) ) ? $decoded : null;
	}

	/**
	 * @return bool
	 */
	private static function salts_usable() {
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY' ) as $name ) {
			if ( ! defined( $name ) ) {
				return false;
			}
			$value = constant( $name );
			if ( ! is_string( $value ) || strlen( $value ) < 32 || self::PLACEHOLDER === $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return string
	 */
	private static function generated_key() {
		$stored = self::parse_key( get_option( self::FALLBACK_OPTION, '' ) );
		if ( null !== $stored ) {
			return $stored;
		}

		$raw = random_bytes( 32 );
		add_option( self::FALLBACK_OPTION, base64_encode( $raw ), '', false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$saved = self::parse_key( get_option( self::FALLBACK_OPTION, '' ) );

		return null !== $saved ? $saved : $raw;
	}

	/**
	 * @param string $key Key.
	 * @return string 8 bytes.
	 */
	private static function fingerprint( $key ) {
		return substr( hash( 'sha256', self::CONTEXT . "\0" . $key, true ), 0, 8 );
	}

	/**
	 * @param string $option Option name.
	 * @return string
	 */
	private static function ad( $option ) {
		return self::CONTEXT . "\0" . (string) $option;
	}
}
