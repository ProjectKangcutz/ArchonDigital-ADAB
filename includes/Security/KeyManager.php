<?php
/**
 * Secure, installation-scoped master-key lifecycle.
 *
 * A random 32-byte data-encryption key is generated once and stored only as
 * an authenticated envelope in a non-autoloaded WordPress option. The
 * wrapping key is derived from the site's standard wp-config.php salts;
 * database-only disclosure therefore does not reveal the data key.
 *
 * Existing installations with encrypted records but no wrapped key are
 * never silently re-keyed. They must retain/configure their original
 * ADAB_MASTER_KEY until a separately tested migration is performed.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Security;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\License\LicenseRepository;

defined( 'ABSPATH' ) || exit;

final class KeyManager {

	public const OPTION_KEY = 'adab_wrapped_master_key';
	private const FORMAT_VERSION = 1;
	private const KEY_BYTES = 32;
	private const AAD = 'archondigital-autoblog-master-key-v1';
	private static $last_reason = 'not_initialized';

	/**
	 * Return the existing wrapped key, or a configured legacy key when no
	 * wrapped key exists, or initialize a new installation-scoped key.
	 */
	public static function get_master_key(): ?string {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) ) {
			$configured = self::configured_key();
			if ( $configured !== null ) {
				$reason = '';
				$normalized = self::normalize_key( $configured, $reason );
				self::$last_reason = $normalized === null ? $reason : '';
				return $normalized;
			}
			self::$last_reason = 'wordpress_options_unavailable';
			return null;
		}

		// Once an automatic key exists, it remains authoritative. Adding an
		// unrelated override later must not make existing ciphertext unreadable.
		$stored = get_option( self::OPTION_KEY, null );
		if ( is_array( $stored ) ) {
			$key = self::unwrap( $stored );
			self::$last_reason = $key === null ? 'key_unwrap_failed' : '';
			return $key;
		}

		$configured = self::configured_key();
		if ( $configured !== null ) {
			$reason = '';
			$normalized = self::normalize_key( $configured, $reason );
			self::$last_reason = $normalized === null ? $reason : '';
			return $normalized;
		}

		if ( self::has_existing_encrypted_data() ) {
			self::$last_reason = 'legacy_key_required';
			return null;
		}

		return self::create_once();
	}

	/**
	 * Initialize the key during plugin activation without changing existing keys.
	 */
	public static function initialize(): bool {
		return self::get_master_key() !== null;
	}

	/**
	 * Safe machine-readable status. Never returns key material or fingerprints.
	 */
	public static function status(): string {
		self::get_master_key();
		return self::$last_reason;
	}

	private static function configured_key(): ?string {
		if ( defined( 'ADAB_MASTER_KEY' ) && is_string( ADAB_MASTER_KEY ) && trim( ADAB_MASTER_KEY ) !== '' ) {
			return ADAB_MASTER_KEY;
		}
		$env = getenv( 'ADAB_MASTER_KEY' );
		return is_string( $env ) && trim( $env ) !== '' ? $env : null;
	}

	/**
	 * Accept 64-char hex, raw 32 bytes, or strict base64 decoding to 32 bytes.
	 * Self-contained so standalone KeyManager checks do not require SecretManager.
	 */
	private static function normalize_key( ?string $material, string &$reason ): ?string {
		if ( $material === null || $material === '' ) {
			$reason = 'no_master_key';
			return null;
		}
		if ( strlen( $material ) === 64 && ctype_xdigit( $material ) ) {
			$bin = hex2bin( $material );
			if ( is_string( $bin ) && strlen( $bin ) === self::KEY_BYTES ) {
				return $bin;
			}
		}
		if ( strlen( $material ) === self::KEY_BYTES ) {
			return $material;
		}
		$decoded = base64_decode( $material, true );
		if ( is_string( $decoded ) && strlen( $decoded ) === self::KEY_BYTES ) {
			return $decoded;
		}
		$reason = 'invalid_master_key';
		return null;
	}

	/**
	 * Generate and atomically persist one key. Concurrent requests converge on
	 * the winning option; a failed write never leaves a plaintext key behind.
	 */
	private static function create_once(): ?string {
		$wrapping_key = self::derive_wrapping_key();
		if ( $wrapping_key === null ) {
			self::$last_reason = 'wordpress_salts_unavailable';
			return null;
		}

		try {
			$data_key = random_bytes( self::KEY_BYTES );
			$envelope = self::wrap( $data_key, $wrapping_key );
			if ( ! is_array( $envelope ) ) {
				self::$last_reason = 'key_wrap_unavailable';
				return null;
			}

			if ( add_option( self::OPTION_KEY, $envelope, '', 'no' ) ) {
				self::$last_reason = '';
				return $data_key;
			}

			// Another request may have initialized the key first.
			$stored = get_option( self::OPTION_KEY, null );
			if ( is_array( $stored ) ) {
				$key = self::unwrap( $stored );
				self::$last_reason = $key === null ? 'key_unwrap_failed' : '';
				return $key;
			}

			self::$last_reason = 'key_persistence_failed';
			return null;
		} catch ( \Throwable $e ) {
			self::$last_reason = 'key_initialization_failed';
			return null;
		} finally {
			if ( isset( $wrapping_key ) && function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $wrapping_key );
			}
		}
	}

	/**
	 * Derive a wrapping key only from the standard externally configured
	 * WordPress secret constants. Never use wp_salt() because its fallback
	 * may be database-backed on incomplete installations.
	 */
	private static function derive_wrapping_key(): ?string {
		$names = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );
		$parts = array();
		foreach ( $names as $name ) {
			if ( ! defined( $name ) ) {
				return null;
			}
			$value = constant( $name );
			if ( ! is_string( $value ) || strlen( $value ) < 32 || stripos( $value, 'put your unique phrase here' ) !== false ) {
				return null;
			}
			$parts[] = $name . ':' . $value;
		}
		if ( ! function_exists( 'hash_hkdf' ) ) {
			return null;
		}
		return hash_hkdf( 'sha256', implode( '|', $parts ), self::KEY_BYTES, 'archondigital-autoblog-key-wrap-v1' );
	}

	/**
	 * Refuse to create a replacement key when ciphertext from an older
	 * configuration may already exist.
	 */
	private static function has_existing_encrypted_data(): bool {
		if ( function_exists( 'get_option' ) ) {
			$instance = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
			if ( is_array( $instance ) && ! empty( $instance['ciphertext'] ) ) {
				return true;
			}
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}
		try {
			$table = Database::table_name( 'provider_configs' );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( ! empty( $wpdb->last_error ) ) {
				return true;
			}
			if ( $found !== $table ) {
				return false;
			}
			$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE encrypted_key IS NOT NULL AND encrypted_key <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $wpdb->last_error ) || $count === null ) {
				return true;
			}
			return (int) $count > 0;
		} catch ( \Throwable $e ) {
			// An uncertain database state must not authorize key replacement.
			return true;
		}
	}

	/**
	 * @param string $data_key
	 * @param string $wrapping_key
	 * @return array<string,mixed>|null
	 */
	private static function wrap( string $data_key, string $wrapping_key ): ?array {
		if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $data_key, self::AAD, $nonce, $wrapping_key );
			return array(
				'v' => self::FORMAT_VERSION,
				'alg' => 'sodium-xchacha20poly1305-ietf',
				'nonce' => base64_encode( $nonce ),
				'ciphertext' => base64_encode( $ciphertext ),
				'tag' => null,
			);
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$nonce = random_bytes( 12 );
			$tag = '';
			$ciphertext = openssl_encrypt( $data_key, 'aes-256-gcm', $wrapping_key, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD, 16 );
			if ( $ciphertext === false || strlen( $tag ) !== 16 ) {
				return null;
			}
			return array(
				'v' => self::FORMAT_VERSION,
				'alg' => 'openssl-aes-256-gcm',
				'nonce' => base64_encode( $nonce ),
				'ciphertext' => base64_encode( $ciphertext ),
				'tag' => base64_encode( $tag ),
			);
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $envelope
	 */
	private static function unwrap( array $envelope ): ?string {
		if ( (int) ( $envelope['v'] ?? 0 ) !== self::FORMAT_VERSION
			|| ! is_string( $envelope['alg'] ?? null )
			|| ! is_string( $envelope['nonce'] ?? null )
			|| ! is_string( $envelope['ciphertext'] ?? null ) ) {
			return null;
		}
		$wrapping_key = self::derive_wrapping_key();
		if ( $wrapping_key === null ) {
			return null;
		}
		try {
			$nonce = base64_decode( $envelope['nonce'], true );
			$ciphertext = base64_decode( $envelope['ciphertext'], true );
			if ( ! is_string( $nonce ) || ! is_string( $ciphertext ) ) {
				return null;
			}
			if ( $envelope['alg'] === 'sodium-xchacha20poly1305-ietf'
				&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' )
				&& strlen( $nonce ) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ) {
				$key = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, self::AAD, $nonce, $wrapping_key );
			} elseif ( $envelope['alg'] === 'openssl-aes-256-gcm'
				&& function_exists( 'openssl_decrypt' )
				&& strlen( $nonce ) === 12
				&& is_string( $envelope['tag'] ?? null ) ) {
				$tag = base64_decode( $envelope['tag'], true );
				$key = is_string( $tag ) && strlen( $tag ) === 16
					? openssl_decrypt( $ciphertext, 'aes-256-gcm', $wrapping_key, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD )
					: false;
			} else {
				$key = false;
			}
			return is_string( $key ) && strlen( $key ) === self::KEY_BYTES ? $key : null;
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $wrapping_key );
			}
		}
	}
}
