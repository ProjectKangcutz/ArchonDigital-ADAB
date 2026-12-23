<?php
/**
 * Ed25519 Signed Entitlement Verifier (Stage 8 Tahap 1).
 *
 * Security invariants:
 * - Uses Sodium Ed25519 (`sodium_crypto_sign_verify_detached`) exclusively.
 *   Never falls back to hashes or HMAC. If Sodium Ed25519 is unavailable,
 *   all verification fails closed.
 * - Official public key is read from `ADAB_LICENSE_PUBLIC_KEY` (or embedded
 *   provisioning constant when released). Private signing keys NEVER exist
 *   inside the plugin.
 * - Test public key overrides are strictly restricted to CLI test context
 *   (`PHP_SAPI === 'cli' && ADAB_RUNNING_TESTS === true`).
 * - Canonical message format (`ADAB-LICENSE-V1`) uses an explicit fixed
 *   alphabetical field order serialized as JSON without unstable key ordering:
 *     "ADAB-LICENSE-V1\n" . json_encode([
 *       'activation_id'       => string,
 *       'expires_at'          => string|null, // UTC 'Y-m-d H:i:s'
 *       'grace_until'         => string|null, // UTC 'Y-m-d H:i:s'
 *       'issued_at'           => string,      // UTC 'Y-m-d H:i:s'
 *       'license_type'        => string,
 *       'offline_ttl_seconds' => int,
 *       'plan'                => string,
 *       'provider'            => string,
 *       'site_hash'           => string,      // 64 lowercase hex sha256
 *       'status'              => string,
 *     ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

defined( 'ABSPATH' ) || exit;

final class LicenseSignatureVerifier {

	public const FORMAT_PREFIX                = "ADAB-LICENSE-V1\n";
	public const MIN_SANE_ISSUED_UTC          = '2024-01-01 00:00:00';
	public const MAX_FUTURE_SKEW_SECONDS      = 300;  // 5 minutes clock skew allowance.
	public const MAX_ONLINE_REPLAY_SECONDS    = 900;  // 15 minutes online response freshness window.
	public const OFFICIAL_PUBLIC_KEY          = '';   // Provisioned at build/release time or via ADAB_LICENSE_PUBLIC_KEY.

	/** @var string|null Raw 32-byte Ed25519 public key (never private key). */
	private $public_key_bin;

	/** @var bool */
	private $is_test_override;

	/** @var string */
	private $unavailable_reason = '';

	private function __construct( ?string $public_key_raw, bool $is_test_override ) {
		$this->is_test_override = $is_test_override;
		$this->public_key_bin   = self::decode_public_key( $public_key_raw, $this->unavailable_reason );
	}

	/**
	 * Production verifier bound exclusively to official configured public key.
	 */
	public static function from_config(): self {
		return new self( self::official_public_key_from_config(), false );
	}

	/**
	 * Test-only verifier accepting a real Ed25519 public key generated in tests.
	 *
	 * @throws \LogicException Outside CLI test context.
	 */
	public static function for_testing( string $public_key ): self {
		if ( ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'Test signature verifier overrides are disabled outside CLI test execution.' );
		}
		return new self( $public_key, true );
	}

	public function is_test_override(): bool {
		return $this->is_test_override;
	}

	public static function sodium_ed25519_available(): bool {
		return function_exists( 'sodium_crypto_sign_verify_detached' )
			&& defined( 'SODIUM_CRYPTO_SIGN_BYTES' )
			&& defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' );
	}

	public function is_ready(): bool {
		return self::sodium_ed25519_available() && $this->public_key_bin !== null;
	}

	public function unavailable_reason(): string {
		if ( ! self::sodium_ed25519_available() ) {
			return 'sodium_ed25519_unavailable';
		}
		if ( $this->public_key_bin === null ) {
			return $this->unavailable_reason !== '' ? $this->unavailable_reason : 'public_key_unavailable';
		}
		return '';
	}

	public static function official_public_key_from_config(): ?string {
		if ( defined( 'ADAB_LICENSE_PUBLIC_KEY' ) && is_string( ADAB_LICENSE_PUBLIC_KEY ) && trim( ADAB_LICENSE_PUBLIC_KEY ) !== '' ) {
			return trim( ADAB_LICENSE_PUBLIC_KEY );
		}
		$env = getenv( 'ADAB_LICENSE_PUBLIC_KEY' );
		if ( is_string( $env ) && trim( $env ) !== '' ) {
			return trim( $env );
		}
		if ( self::OFFICIAL_PUBLIC_KEY !== '' ) {
			return self::OFFICIAL_PUBLIC_KEY;
		}
		return null;
	}

	/**
	 * Build deterministic canonical byte string to be signed/verified with Ed25519.
	 * Enforces exact alphabetical key order and validated scalar types.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function build_canonical_message( array $payload ): ?string {
		$canonical = self::extract_canonical_payload( $payload );
		if ( $canonical === null ) {
			return null;
		}
		$json = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || $json === '' ) {
			return null;
		}
		return self::FORMAT_PREFIX . $json;
	}

	/**
	 * Extract and strictly validate the 10 mandatory entitlement payload fields
	 * in canonical alphabetical order. Returns null if any field is missing or invalid.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{
	 *   activation_id:string,
	 *   expires_at:?string,
	 *   grace_until:?string,
	 *   issued_at:string,
	 *   license_type:string,
	 *   offline_ttl_seconds:int,
	 *   plan:string,
	 *   provider:string,
	 *   site_hash:string,
	 *   status:string
	 * }|null
	 */
	public static function extract_canonical_payload( array $payload ): ?array {
		$required = array(
			'activation_id',
			'expires_at',
			'grace_until',
			'issued_at',
			'license_type',
			'offline_ttl_seconds',
			'plan',
			'provider',
			'site_hash',
			'status',
		);

		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $payload ) ) {
				return null;
			}
		}

		if ( ! is_string( $payload['provider'] ) || ! is_string( $payload['plan'] ) || ! is_string( $payload['license_type'] ) || ! is_string( $payload['status'] ) ) {
			return null;
		}
		$provider     = strtolower( trim( $payload['provider'] ) );
		$plan         = strtolower( trim( $payload['plan'] ) );
		$license_type = strtolower( trim( $payload['license_type'] ) );
		$status       = strtolower( trim( $payload['status'] ) );

		if ( $provider === '' || $plan === '' ) {
			return null;
		}
		if ( ! in_array( $license_type, LicenseStatus::ALL_TYPES, true ) ) {
			return null;
		}
		if ( ! in_array( $status, LicenseStatus::ALL_STATUSES, true ) ) {
			return null;
		}

		if ( ! is_string( $payload['site_hash'] ) || ! preg_match( '/^[a-f0-9]{64}$/', $payload['site_hash'] ) ) {
			return null;
		}
		$site_hash = $payload['site_hash'];

		if ( ! is_string( $payload['issued_at'] ) ) {
			return null;
		}
		$issued_ts = LicenseRepository::parse_utc_timestamp( $payload['issued_at'] );
		if ( $issued_ts === null ) {
			return null;
		}
		$issued_at = gmdate( 'Y-m-d H:i:s', $issued_ts );

		$expires_at = null;
		if ( $payload['expires_at'] !== null ) {
			if ( ! is_string( $payload['expires_at'] ) ) {
				return null;
			}
			$exp_ts = LicenseRepository::parse_utc_timestamp( $payload['expires_at'] );
			if ( $exp_ts === null ) {
				return null;
			}
			$expires_at = gmdate( 'Y-m-d H:i:s', $exp_ts );
		}

		$grace_until = null;
		if ( $payload['grace_until'] !== null ) {
			if ( ! is_string( $payload['grace_until'] ) ) {
				return null;
			}
			$grace_ts = LicenseRepository::parse_utc_timestamp( $payload['grace_until'] );
			if ( $grace_ts === null ) {
				return null;
			}
			$grace_until = gmdate( 'Y-m-d H:i:s', $grace_ts );
		}

		if ( ! is_int( $payload['offline_ttl_seconds'] ) || $payload['offline_ttl_seconds'] < 0 ) {
			return null;
		}
		$offline_ttl = $payload['offline_ttl_seconds'];

		if ( ! is_string( $payload['activation_id'] ) ) {
			return null;
		}
		$activation_id = trim( $payload['activation_id'] );
		if ( strlen( $activation_id ) > 64 || ( $activation_id !== '' && ! preg_match( '/^[A-Za-z0-9_\-.:]+$/', $activation_id ) ) ) {
			return null;
		}
		if ( LicenseStatus::is_entitling_status( $status ) && $activation_id === '' ) {
			return null;
		}

		return array(
			'activation_id'       => $activation_id,
			'expires_at'          => $expires_at,
			'grace_until'         => $grace_until,
			'issued_at'           => $issued_at,
			'license_type'        => $license_type,
			'offline_ttl_seconds' => $offline_ttl,
			'plan'                => $plan,
			'provider'            => $provider,
			'site_hash'           => $site_hash,
			'status'              => $status,
		);
	}

	/**
	 * Verify Ed25519 detached signature AND semantic payload consistency.
	 *
	 * @param array<string,mixed> $payload
	 * @param string              $signature_b64     Base64-encoded 64-byte Ed25519 signature.
	 * @param string              $expected_provider Expected provider ID (e.g. 'archondigital').
	 * @param string              $expected_site_hash Expected 64-hex canonical site hash.
	 * @param int                 $now_utc           Current UTC timestamp.
	 * @param string              $mode              'online' (enforces replay window) or 'offline_cache'.
	 * @return array{ok:bool,error_code:string,reason:string,canonical:array<string,mixed>|null}
	 */
	public function verify_entitlement_payload(
		array $payload,
		string $signature_b64,
		string $expected_provider,
		string $expected_site_hash,
		int $now_utc,
		string $mode = 'online'
	): array {
		if ( $this->is_test_override && ! EntitlementResolver::can_create_test_fixture() ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'test_verifier_disallowed' );
		}

		if ( ! self::sodium_ed25519_available() ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'sodium_ed25519_unavailable' );
		}

		if ( $this->public_key_bin === null ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'public_key_unavailable' );
		}

		$sig_trim = trim( $signature_b64 );
		if ( $sig_trim === '' ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'missing_signature' );
		}

		$sig_bin = base64_decode( $sig_trim, true );
		if ( ! is_string( $sig_bin ) || strlen( $sig_bin ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'malformed_signature' );
		}

		$canonical = self::extract_canonical_payload( $payload );
		if ( $canonical === null ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'malformed_signed_payload' );
		}

		// Verify provider matches active provider expectation.
		if ( $canonical['provider'] !== strtolower( trim( $expected_provider ) ) ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'provider_mismatch' );
		}

		// Verify site_hash matches this WordPress installation.
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_site_hash ) || ! hash_equals( $expected_site_hash, $canonical['site_hash'] ) ) {
			return $this->fail( LicenseStatus::ERROR_DOMAIN_MISMATCH, 'site_hash_mismatch' );
		}

		// Build canonical message and verify Ed25519 signature BEFORE trusting timestamps or claims.
		$message = self::build_canonical_message( $canonical );
		if ( $message === null ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'canonical_encoding_failed' );
		}

		try {
			$verified = sodium_crypto_sign_verify_detached( $sig_bin, $message, $this->public_key_bin );
		} catch ( \Throwable $e ) {
			$verified = false;
		}

		if ( $verified !== true ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_SIGNATURE, 'invalid_signature' );
		}

		// Validate issued_at sanity & replay bounds.
		$min_sane_ts = (int) LicenseRepository::parse_utc_timestamp( self::MIN_SANE_ISSUED_UTC );
		$issued_ts   = (int) LicenseRepository::parse_utc_timestamp( $canonical['issued_at'] );

		if ( $issued_ts < $min_sane_ts || $issued_ts > ( $now_utc + self::MAX_FUTURE_SKEW_SECONDS ) ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'unreasonable_issued_timestamp' );
		}

		if ( $mode === 'online' && $issued_ts < ( $now_utc - self::MAX_ONLINE_REPLAY_SECONDS ) ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'stale_signed_response_replay' );
		}

		// Consistency checks across status, license_type, expires_at, grace_until.
		$status       = $canonical['status'];
		$license_type = $canonical['license_type'];
		$exp_ts       = $canonical['expires_at'] !== null ? LicenseRepository::parse_utc_timestamp( $canonical['expires_at'] ) : null;
		$grace_ts     = $canonical['grace_until'] !== null ? LicenseRepository::parse_utc_timestamp( $canonical['grace_until'] ) : null;

		if ( $grace_ts !== null && $exp_ts !== null && $grace_ts < $exp_ts ) {
			return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'grace_before_expiry' );
		}

		if ( $status === LicenseStatus::TRIAL_ACTIVE ) {
			if ( $license_type !== LicenseStatus::TYPE_TRIAL || $exp_ts === null || $exp_ts <= $issued_ts || $exp_ts <= $now_utc ) {
				return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_trial_expired_or_inconsistent' );
			}
		} elseif ( $status === LicenseStatus::ACTIVE ) {
			if ( $license_type === LicenseStatus::TYPE_ANNUAL ) {
				if ( $exp_ts === null ) {
					return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'annual_missing_expiry' );
				}
				if ( $exp_ts <= $now_utc ) {
					if ( $mode === 'online' ) {
						// Online responses claiming `active` with past expiry are inconsistent/expired.
						return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_payload_expired' );
					}
					// In offline cache mode, check whether bounded grace applies.
					if ( $grace_ts === null ) {
						return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_payload_expired' );
					}
					$capped_grace = min( $grace_ts, $exp_ts + EntitlementResolver::MAX_GRACE_PERIOD_SECONDS );
					if ( $now_utc >= $capped_grace ) {
						return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_grace_expired' );
					}
				}
			} elseif ( $license_type === LicenseStatus::TYPE_LIFETIME ) {
				if ( $exp_ts !== null && $exp_ts <= $now_utc ) {
					return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_payload_expired' );
				}
			} else {
				return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'active_type_mismatch' );
			}
		} elseif ( $status === LicenseStatus::GRACE ) {
			if ( $license_type !== LicenseStatus::TYPE_ANNUAL || $exp_ts === null || $grace_ts === null ) {
				return $this->fail( LicenseStatus::ERROR_INVALID_RESPONSE, 'grace_missing_bounds' );
			}
			$capped_grace = min( $grace_ts, $exp_ts + EntitlementResolver::MAX_GRACE_PERIOD_SECONDS );
			if ( $now_utc >= $capped_grace ) {
				return $this->fail( LicenseStatus::ERROR_EXPIRED_LICENSE, 'signed_grace_expired' );
			}
		}

		return array(
			'ok'         => true,
			'error_code' => LicenseStatus::ERROR_NONE,
			'reason'     => 'ok',
			'canonical'  => $canonical,
		);
	}

	/**
	 * @return array{ok:bool,error_code:string,reason:string,canonical:null}
	 */
	private function fail( string $error_code, string $reason ): array {
		return array(
			'ok'         => false,
			'error_code' => $error_code,
			'reason'     => $reason,
			'canonical'  => null,
		);
	}

	private static function decode_public_key( ?string $material, string &$reason ): ?string {
		if ( ! self::sodium_ed25519_available() ) {
			$reason = 'sodium_ed25519_unavailable';
			return null;
		}
		if ( $material === null || trim( $material ) === '' ) {
			$reason = 'no_public_key';
			return null;
		}
		$material  = trim( $material );
		$key_bytes = defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) ? (int) SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES : 32;

		if ( strlen( $material ) === $key_bytes * 2 && ctype_xdigit( $material ) ) {
			$bin = hex2bin( $material );
			if ( is_string( $bin ) && strlen( $bin ) === $key_bytes ) {
				return $bin;
			}
		}

		if ( strlen( $material ) === $key_bytes ) {
			return $material;
		}

		$decoded = base64_decode( $material, true );
		if ( is_string( $decoded ) && strlen( $decoded ) === $key_bytes ) {
			return $decoded;
		}

		$reason = 'invalid_public_key';
		return null;
	}
}
