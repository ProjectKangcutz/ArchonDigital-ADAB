<?php
/**
 * Secret Manager — Stage 1 encryption primitive.
 *
 * The master key comes from an explicit ADAB_MASTER_KEY server setting when
 * present, otherwise from Security\\KeyManager. KeyManager generates a
 * random installation key once and stores it only as an authenticated
 * envelope wrapped by standard wp-config.php salts. There is no plaintext
 * fallback: unavailable or invalid key material fails closed.
 *
 * Algorithms (runtime detection, in priority order):
 *  1. Sodium XChaCha20-Poly1305-IETF (24-byte random nonce, AEAD tag
 *     embedded in the ciphertext).
 *  2. OpenSSL AES-256-GCM (12-byte random IV, 16-byte tag stored apart).
 *
 * Payloads carry their algorithm + format version so decryption can
 * handle values written before a key/algorithm rotation. Rotation
 * procedure: see docs/SECURITY.md.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Security;

defined( 'ABSPATH' ) || exit;

final class SecretManager {

	public const ALG_SODIUM = 'sodium-xchacha20poly1305-ietf';
	public const ALG_OPENSSL = 'openssl-aes-256-gcm';
	public const FORMAT_VERSION = 1;
	private const KEY_BYTES = 32;

	/** @var string|null Raw 32-byte master key (never persisted). */
	private $key;

	/** @var string|null Forced algorithm identifier (tests / pinning). */
	private $preferred_alg;

	/** @var string Machine-readable unavailability reason, never key material. */
	private $unavailable_reason = '';

	/**
	 * @param string|null $master_key      Raw key material (any supported
	 *                                     encoding) or null to read config.
	 * @param string|null $preferred_alg   Force self::ALG_* (optional).
	 */
	public function __construct( ?string $master_key = null, ?string $preferred_alg = null ) {
		$this->preferred_alg = $preferred_alg;
		if ( $master_key === null ) {
			$master_key = self::key_from_config();
		}
		$this->key = self::normalize_key( $master_key, $this->unavailable_reason );
	}

	/**
	 * Default instance backed by external configuration.
	 */
	public static function from_config(): self {
		return new self( self::key_from_config() );
	}

	/**
	 * Read master key material from wp-config constant or environment.
	 * Returns null when neither is configured (NOT a fallback to salts).
	 */
	public static function key_from_config(): ?string {
		if ( defined( 'ADAB_MASTER_KEY' ) && is_string( ADAB_MASTER_KEY ) && trim( ADAB_MASTER_KEY ) !== '' ) {
			return ADAB_MASTER_KEY;
		}
		$env = getenv( 'ADAB_MASTER_KEY' );
		if ( is_string( $env ) && trim( $env ) !== '' ) {
			return $env;
		}
		if ( \\ArchonDigital\\AutoBlog\\License\\EntitlementResolver::can_create_test_fixture() ) {
			return null;
		}
		return KeyManager::get_master_key();
	}

	/**
	 * Accept: 64-char hex, base64 (decodes to 32 bytes), or raw 32 bytes.
	 * Anything else is rejected and the manager reports unavailable.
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

	public static function sodium_available(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES' );
	}

	public static function openssl_available(): bool {
		return function_exists( 'openssl_encrypt' )
			&& in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	/**
	 * @return string[] Algorithm identifiers usable right now, best first.
	 */
	public static function available_algorithms(): array {
		$algos = array();
		if ( self::sodium_available() ) {
			$algos[] = self::ALG_SODIUM;
		}
		if ( self::openssl_available() ) {
			$algos[] = self::ALG_OPENSSL;
		}
		return $algos;
	}

	public function is_available(): bool {
		return $this->key !== null && $this->resolve_alg() !== null;
	}

	/**
	 * Machine-readable reason when unavailable; empty string when fine.
	 * Never contains key material.
	 */
	public function unavailable_reason(): string {
		if ( $this->key === null ) {
			return $this->unavailable_reason !== '' ? $this->unavailable_reason : 'no_master_key';
		}
		if ( $this->resolve_alg() === null ) {
			return 'no_supported_algorithm';
		}
		return '';
	}

	private function resolve_alg(): ?string {
		if ( $this->preferred_alg !== null ) {
			return in_array( $this->preferred_alg, self::available_algorithms(), true )
				? $this->preferred_alg
				: null;
		}
		$available = self::available_algorithms();
		return $available ? $available[0] : null;
	}

	/**
	 * Encrypt a secret. Returns storage-ready metadata (base64 fields);
	 * the plaintext is never returned or retained.
	 *
	 * @return array{v:int,alg:string,nonce:string,ciphertext:string,tag:?string}
	 * @throws SecretUnavailableException
	 */
	public function encrypt( string $plaintext ): array {
		$alg = $this->resolve_alg();
		if ( $this->key === null || $alg === null ) {
			throw new SecretUnavailableException( 'Secret encryption is unavailable.' );
		}

		$key = $this->key;
		try {
			if ( $alg === self::ALG_SODIUM ) {
				$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
				$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, '', $nonce, $key );
				if ( $ciphertext === false ) {
					throw new SecretUnavailableException( 'Secret encryption failed.' );
				}
				return array(
					'v'          => self::FORMAT_VERSION,
					'alg'        => self::ALG_SODIUM,
					'nonce'      => base64_encode( $nonce ),
					'ciphertext' => base64_encode( $ciphertext ),
					'tag'        => null, // AEAD tag is embedded in the ciphertext.
				);
			}

			$iv         = random_bytes( 12 );
			$tag        = '';
			$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( $ciphertext === false || ! is_string( $tag ) || strlen( $tag ) !== 16 ) {
				throw new SecretUnavailableException( 'Secret encryption failed.' );
			}
			return array(
				'v'          => self::FORMAT_VERSION,
				'alg'        => self::ALG_OPENSSL,
				'nonce'      => base64_encode( $iv ),
				'ciphertext' => base64_encode( $ciphertext ),
				'tag'        => base64_encode( $tag ),
			);
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
		}
	}

	/**
	 * Decrypt a payload previously produced by encrypt(). Any tampering,
	 * truncation, wrong key, or unknown algorithm fails closed.
	 *
	 * @param array{v?:int,alg?:string,nonce?:string,ciphertext?:string,tag?:?string} $payload
	 * @throws SecretDecryptionException
	 * @throws SecretUnavailableException When no key is configured at all.
	 */
	public function decrypt( array $payload ): string {
		if ( $this->key === null ) {
			throw new SecretUnavailableException( 'Secret decryption is unavailable.' );
		}

		$v          = isset( $payload['v'] ) ? (int) $payload['v'] : 0;
		$alg        = isset( $payload['alg'] ) && is_string( $payload['alg'] ) ? $payload['alg'] : '';
		$nonce      = isset( $payload['nonce'] ) && is_string( $payload['nonce'] )
			? base64_decode( $payload['nonce'], true )
			: false;
		$ciphertext = isset( $payload['ciphertext'] ) && is_string( $payload['ciphertext'] )
			? base64_decode( $payload['ciphertext'], true )
			: false;
		$tag        = null;
		if ( isset( $payload['tag'] ) && is_string( $payload['tag'] ) && $payload['tag'] !== '' ) {
			$tag = base64_decode( $payload['tag'], true );
		}

		if ( $v !== self::FORMAT_VERSION || $nonce === false || $ciphertext === false ) {
			throw new SecretDecryptionException( 'Secret decryption failed.' );
		}

		$key = $this->key;
		try {
			if ( $alg === self::ALG_SODIUM ) {
				if ( ! self::sodium_available()
					|| strlen( $nonce ) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ) {
					throw new SecretDecryptionException( 'Secret decryption failed.' );
				}
				$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, '', $nonce, $key );
				if ( $plain === false ) {
					throw new SecretDecryptionException( 'Secret decryption failed.' );
				}
				return $plain;
			}

			if ( $alg === self::ALG_OPENSSL ) {
				if ( ! self::openssl_available()
					|| ! is_string( $tag )
					|| strlen( $tag ) !== 16
					|| strlen( $nonce ) !== 12 ) {
					throw new SecretDecryptionException( 'Secret decryption failed.' );
				}
				$plain = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );
				if ( $plain === false ) {
					throw new SecretDecryptionException( 'Secret decryption failed.' );
				}
				return $plain;
			}

			throw new SecretDecryptionException( 'Secret decryption failed.' );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
		}
	}
}
