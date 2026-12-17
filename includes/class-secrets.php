<?php
/**
 * Lightweight at-rest encryption for the stored API token.
 *
 * @package CPCF
 */

namespace CPCF;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts the Cloudflare API token before it is written to the options table.
 *
 * The key is derived from the site's AUTH salt, so a database dump alone does not expose the token.
 * If the salts change the token must simply be re-entered.
 *
 * Values are encrypted with libsodium's secretbox (XSalsa20-Poly1305), which also authenticates them, so a
 * value that was tampered with in the database is rejected instead of being decrypted into garbage. WordPress
 * bundles sodium_compat, so this works even when the PHP sodium extension is missing. Values written by
 * version 2.0.x (AES-256-CBC, prefix "cpcf1:") can still be read and are re-encrypted on the next admin visit.
 */
class Secrets {

	/**
	 * Marker prefix of the current (authenticated) format.
	 */
	const PREFIX = 'cpcf2:';

	/**
	 * Marker prefix of the legacy AES-256-CBC format.
	 */
	const LEGACY_PREFIX = 'cpcf1:';

	/**
	 * Cipher used by the legacy format.
	 */
	const LEGACY_CIPHER = 'aes-256-cbc';

	/**
	 * Encrypt a plain text value.
	 *
	 * @param string $plain Plain text.
	 * @return string Encrypted value (or plain text when no cipher is available).
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;

		if ( '' === $plain ) {
			return $plain;
		}

		if ( self::sodium_available() ) {
			try {
				$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );

				return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage, not obfuscation.
			} catch ( \Throwable $e ) {
				// Fall through to the legacy cipher.
				unset( $e );
			}
		}

		if ( ! self::openssl_available() ) {
			return $plain;
		}

		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, self::LEGACY_CIPHER, self::key(), OPENSSL_RAW_DATA, $iv );

		if ( false === $cipher ) {
			return $plain;
		}

		return self::LEGACY_PREFIX . base64_encode( $iv . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage, not obfuscation.
	}

	/**
	 * Decrypt a stored value.
	 *
	 * @param string $stored Stored value.
	 * @return string Plain text, or an empty string when the value cannot be decrypted.
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;

		if ( 0 === strpos( $stored, self::PREFIX ) ) {
			return self::decrypt_sodium( substr( $stored, strlen( self::PREFIX ) ) );
		}

		if ( 0 === strpos( $stored, self::LEGACY_PREFIX ) ) {
			return self::decrypt_legacy( substr( $stored, strlen( self::LEGACY_PREFIX ) ) );
		}

		return $stored;
	}

	/**
	 * Whether a value is in one of the encrypted formats.
	 *
	 * @param string $stored Stored value.
	 * @return bool
	 */
	public static function is_encrypted( $stored ) {
		$stored = (string) $stored;

		return 0 === strpos( $stored, self::PREFIX ) || 0 === strpos( $stored, self::LEGACY_PREFIX );
	}

	/**
	 * Whether a stored value should be re-encrypted with the current format.
	 *
	 * @param string $stored Stored value.
	 * @return bool
	 */
	public static function needs_upgrade( $stored ) {
		$stored = (string) $stored;

		if ( '' === $stored || ! self::sodium_available() ) {
			return false;
		}

		return 0 !== strpos( $stored, self::PREFIX );
	}

	/**
	 * Whether a stored value is encrypted but can no longer be decrypted (e.g. the salts changed).
	 *
	 * @param string $stored Stored value.
	 * @return bool
	 */
	public static function is_unreadable( $stored ) {
		return self::is_encrypted( $stored ) && '' === self::decrypt( $stored );
	}

	/**
	 * Decrypt the payload of a current format value.
	 *
	 * @param string $payload Base64 payload.
	 * @return string
	 */
	private static function decrypt_sodium( $payload ) {
		if ( ! self::sodium_available() ) {
			return '';
		}

		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe storage, not obfuscation.

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}

		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key()
			);
		} catch ( \Throwable $e ) {
			return '';
		}

		return false === $plain ? '' : $plain;
	}

	/**
	 * Decrypt the payload of a legacy (2.0.x) value.
	 *
	 * @param string $payload Base64 payload.
	 * @return string
	 */
	private static function decrypt_legacy( $payload ) {
		if ( ! self::openssl_available() ) {
			return '';
		}

		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe storage, not obfuscation.

		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}

		$plain = openssl_decrypt( substr( $raw, 16 ), self::LEGACY_CIPHER, self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );

		return false === $plain ? '' : $plain;
	}

	/**
	 * Whether libsodium (native or WordPress' sodium_compat) is available.
	 *
	 * @return bool
	 */
	private static function sodium_available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' );
	}

	/**
	 * Whether OpenSSL is available for the legacy format.
	 *
	 * @return bool
	 */
	private static function openssl_available() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) && in_array( self::LEGACY_CIPHER, openssl_get_cipher_methods(), true );
	}

	/**
	 * Derive the encryption key from the site salts.
	 *
	 * @return string 32 byte key.
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|cpcf-token', true );
	}
}
