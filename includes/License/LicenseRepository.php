<?php
/**
 * Local persistence for normalized license state (`wp_options` key
 * `adab_license_state`, `autoload = false`) and encrypted site-bound
 * instance credentials (`adab_license_instance`, `autoload = false`).
 *
 * Security & privacy invariants:
 * - NEVER stores plaintext license keys, API keys, instance tokens, provider
 *   secrets, or key fingerprints in `adab_license_state` or anywhere unencrypted.
 * - Strips secret-bearing and fingerprint keys unconditionally before storage.
 * - Instance tokens are encrypted strictly via SecretManager (Sodium XChaCha20-Poly1305
 *   or OpenSSL AES-256-GCM) using ADAB_MASTER_KEY — NEVER plaintext, NEVER WP salts.
 * - Preserves distinction between absent (`null`), empty (`[]`), and malformed
 *   (`false`) entitlement maps / attestations so invalid data never fails open.
 * - Preserves legacy `woocommerce` (LMFWC) state without auto-migrating or
 *   auto-granting Premium entitlement.
 * - Does not create custom database tables or touch Stage 1–7 migrations.
 *
 * Canonical site_hash algorithm (`adab-site-v1`):
 * - Parses `home_url('/')` (scheme-agnostic across HTTP/HTTPS so SSL transitions
 *   do not invalidate active site bindings).
 * - Lowercases host, strips default ports 80/443 (keeps non-default ports),
 *   strips userinfo/query/fragment, collapses duplicate slashes, and strips
 *   trailing slashes on path (root `/` becomes `""`).
 * - Computes `hash('sha256', $host . $port_suffix . $path)`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class LicenseRepository {

	public const OPTION_KEY          = 'adab_license_state';
	public const INSTANCE_OPTION_KEY = 'adab_license_instance';
	public const SCHEMA_VERSION      = 2;

	private const ALLOWED_CHECKOUT_CHANNELS = array(
		'',
		'woocommerce',
		'fluentcart',
		'freemius',
		'manual',
	);

	/**
	 * Secret-bearing and key-derived fields that must NEVER persist in `adab_license_state`.
	 */
	private const FORBIDDEN_SECRET_PATTERN = '/license[_-]?key|api[_-]?key|consumer[_-]?key|public[_-]?key|private[_-]?key|master[_-]?key|key[_-]?fingerprint|fingerprint|secret|token|password|pass|auth|signature|credential/i';

	/**
	 * @return array<string,mixed>
	 */
	public static function default_state(): array {
		return array(
			'schema_version'      => self::SCHEMA_VERSION,
			'provider'            => LicenseStatus::PROVIDER_NONE,
			'checkout_channel'    => '',
			'status'              => LicenseStatus::FREE,
			'license_type'        => LicenseStatus::TYPE_FREE,
			'plan'                => LicenseStatus::PLAN_FREE,
			'product_id'          => '',
			'activation_id'       => '',
			'entitlements'        => null,
			'server_issued'       => false,
			'trial_started_at'    => null,
			'issued_at'           => null,
			'expires_at'          => null,
			'grace_until'         => null,
			'offline_ttl_seconds' => 0,
			'verified_at'         => null,
			'last_check_at'       => null,
			'last_error_code'     => LicenseStatus::ERROR_NONE,
			'activation_used'     => 0,
			'activation_limit'    => 0,
			'key_hint'            => '',
			'site_hash'           => self::current_site_hash(),
			'attestation'         => null,
			'legacy_woocommerce'  => null,
		);
	}

	/**
	 * Read persisted license state safely (idempotent v1 -> v2 hydration).
	 * Preserves legacy `woocommerce` state without auto-migrating to `archondigital`.
	 *
	 * @return array<string,mixed>
	 */
	public function get(): array {
		$defaults = self::default_state();
		if ( ! function_exists( 'get_option' ) ) {
			return $defaults;
		}

		$stored = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		$preserved_attestation = array_key_exists( 'attestation', $stored ) ? $stored['attestation'] : null;
		$cleaned               = self::strip_forbidden_keys( $stored );
		if ( $preserved_attestation !== null ) {
			$cleaned['attestation'] = self::sanitize_attestation_field( array( 'attestation' => $preserved_attestation ) );
		}

		$merged                   = array_merge( $defaults, $cleaned );
		$merged['schema_version'] = self::SCHEMA_VERSION;

		return $merged;
	}

	/**
	 * Save sanitized non-secret license metadata with autoload disabled.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed> Sanitized persisted state.
	 */
	public function save( array $state ): array {
		$clean = self::sanitize_for_storage( $state );
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_KEY, $clean, false );
		}
		return $clean;
	}

	/**
	 * Reset stored license state back to clean Free default (or delete option).
	 * Also clears encrypted instance token when clearing.
	 */
	public function clear( bool $delete_option = false ): void {
		$this->clear_instance_token();
		if ( $delete_option && function_exists( 'delete_option' ) ) {
			delete_option( self::OPTION_KEY );
			return;
		}
		$this->save( self::default_state() );
	}

	/**
	 * Encrypt and store site-bound instance token via SecretManager (`autoload = false`).
	 * NEVER stores plaintext tokens and NEVER falls back to WordPress salts.
	 */
	public function save_instance_token(
		string $raw_token,
		string $activation_id,
		string $site_hash,
		?SecretManager $secrets = null
	): bool {
		$token = trim( $raw_token );
		if ( $token === '' || ! preg_match( '/^[a-f0-9]{64}$/', $site_hash ) ) {
			return false;
		}

		$secrets = $secrets ?? SecretManager::from_config();
		if ( ! $secrets->is_available() ) {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $token );
			}
			return false;
		}

		$payload_json = wp_json_encode(
			array(
				'token'         => $token,
				'activation_id' => self::sanitize_ascii_id( $activation_id, 64 ),
				'site_hash'     => $site_hash,
			)
		);

		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $token );
		}

		if ( ! is_string( $payload_json ) || $payload_json === '' ) {
			return false;
		}

		try {
			$encrypted = $secrets->encrypt( $payload_json );
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $payload_json );
			}
		}

		$envelope = array(
			'v'             => SecretManager::FORMAT_VERSION,
			'alg'           => $encrypted['alg'],
			'nonce'         => $encrypted['nonce'],
			'ciphertext'    => $encrypted['ciphertext'],
			'tag'           => $encrypted['tag'],
			'activation_id' => self::sanitize_ascii_id( $activation_id, 64 ),
			'site_hash'     => $site_hash,
			'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
		);

		if ( function_exists( 'update_option' ) ) {
			return (bool) update_option( self::INSTANCE_OPTION_KEY, $envelope, false );
		}

		return true;
	}

	/**
	 * Decrypt and return the stored instance token strictly bound to `$expected_site_hash`.
	 * Returns null if absent, master key missing, decryption fails, or site_hash mismatches.
	 */
	public function get_instance_token( ?string $expected_site_hash = null, ?SecretManager $secrets = null ): ?string {
		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}

		$stored = get_option( self::INSTANCE_OPTION_KEY, null );
		if ( ! is_array( $stored ) || empty( $stored['ciphertext'] ) || empty( $stored['alg'] ) || empty( $stored['nonce'] ) ) {
			return null;
		}

		$target_hash = $expected_site_hash ?? self::current_site_hash();
		if ( ! isset( $stored['site_hash'] ) || ! is_string( $stored['site_hash'] ) || ! hash_equals( $target_hash, $stored['site_hash'] ) ) {
			return null;
		}

		$secrets = $secrets ?? SecretManager::from_config();
		if ( ! $secrets->is_available() ) {
			return null;
		}

		try {
			$plain_json = $secrets->decrypt( $stored );
		} catch ( \Throwable $e ) {
			return null;
		}

		$decoded = json_decode( $plain_json, true );
		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $plain_json );
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['token'] ) || ! is_string( $decoded['token'] ) ) {
			return null;
		}
		if ( ! isset( $decoded['site_hash'] ) || ! is_string( $decoded['site_hash'] ) || ! hash_equals( $target_hash, $decoded['site_hash'] ) ) {
			return null;
		}

		$token = trim( $decoded['token'] );
		return $token !== '' ? $token : null;
	}

	/**
	 * Whether a valid encrypted instance envelope exists for the current site.
	 */
	public function has_encrypted_instance_token( ?string $expected_site_hash = null ): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$stored = get_option( self::INSTANCE_OPTION_KEY, null );
		if ( ! is_array( $stored ) || empty( $stored['ciphertext'] ) || empty( $stored['alg'] ) || empty( $stored['nonce'] ) ) {
			return false;
		}
		$target_hash = $expected_site_hash ?? self::current_site_hash();
		return isset( $stored['site_hash'] ) && is_string( $stored['site_hash'] ) && hash_equals( $target_hash, $stored['site_hash'] );
	}

	public function clear_instance_token(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::INSTANCE_OPTION_KEY );
		}
	}

	/**
	 * Build a non-secret legacy snapshot when migrating away from Stage 8B WooCommerce.
	 *
	 * @param array<string,mixed> $legacy_state
	 * @return array<string,mixed>|null
	 */
	public static function build_legacy_woocommerce_summary( array $legacy_state, string $preserved_at_utc ): ?array {
		$provider = isset( $legacy_state['provider'] ) && is_string( $legacy_state['provider'] )
			? strtolower( trim( $legacy_state['provider'] ) )
			: '';
		if ( $provider !== LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			return null;
		}

		return array(
			'provider'     => LicenseStatus::PROVIDER_WOOCOMMERCE,
			'plan'         => isset( $legacy_state['plan'] ) && is_string( $legacy_state['plan'] ) ? self::sanitize_slug( $legacy_state['plan'], 64 ) : LicenseStatus::PLAN_FREE,
			'license_type' => LicenseStatus::normalize_type( isset( $legacy_state['license_type'] ) && is_string( $legacy_state['license_type'] ) ? $legacy_state['license_type'] : LicenseStatus::TYPE_UNKNOWN ),
			'product_id'   => isset( $legacy_state['product_id'] ) && is_string( $legacy_state['product_id'] ) ? self::sanitize_ascii_id( $legacy_state['product_id'], 64 ) : '',
			'key_hint'     => isset( $legacy_state['key_hint'] ) && is_string( $legacy_state['key_hint'] ) ? self::sanitize_key_hint( $legacy_state['key_hint'] ) : '',
			'expires_at'   => self::normalize_utc_string( $legacy_state['expires_at'] ?? null ),
			'preserved_at' => self::normalize_utc_string( $preserved_at_utc ) ?? gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Sanitize state prior to storage. Never persists raw license keys, secrets,
	 * instance tokens, or key fingerprints, and preserves legacy `woocommerce` state
	 * without auto-converting it into `archondigital`.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function sanitize_for_storage( array $raw ): array {
		$defaults              = self::default_state();
		$raw_attestation       = array_key_exists( 'attestation', $raw ) ? $raw['attestation'] : null;
		$raw_legacy_wc         = array_key_exists( 'legacy_woocommerce', $raw ) ? $raw['legacy_woocommerce'] : null;
		$raw                   = self::strip_forbidden_keys( $raw );
		$raw['attestation']    = $raw_attestation;
		$raw['legacy_woocommerce'] = $raw_legacy_wc;

		$raw_provider = isset( $raw['provider'] ) && is_string( $raw['provider'] )
			? self::sanitize_slug( $raw['provider'], 48 )
			: LicenseStatus::PROVIDER_NONE;
		$provider = LicenseStatus::migrate_legacy_provider( $raw_provider );
		if ( $provider === '' ) {
			$provider = LicenseStatus::PROVIDER_NONE;
		}

		$checkout_channel = isset( $raw['checkout_channel'] ) && is_string( $raw['checkout_channel'] )
			? self::sanitize_slug( $raw['checkout_channel'], 32 )
			: '';
		if ( ! in_array( $checkout_channel, self::ALLOWED_CHECKOUT_CHANNELS, true ) ) {
			$checkout_channel = '';
		}

		$status       = LicenseStatus::normalize_status( isset( $raw['status'] ) && is_string( $raw['status'] ) ? $raw['status'] : LicenseStatus::FREE );
		$license_type = LicenseStatus::normalize_type( isset( $raw['license_type'] ) && is_string( $raw['license_type'] ) ? $raw['license_type'] : LicenseStatus::TYPE_FREE );

		$plan = isset( $raw['plan'] ) && is_string( $raw['plan'] )
			? self::sanitize_slug( $raw['plan'], 64 )
			: LicenseStatus::PLAN_FREE;
		if ( $plan === '' ) {
			$plan = LicenseStatus::PLAN_FREE;
		}

		$product_id    = isset( $raw['product_id'] ) && is_string( $raw['product_id'] )
			? self::sanitize_ascii_id( $raw['product_id'], 64 )
			: '';
		$activation_id = isset( $raw['activation_id'] ) && is_string( $raw['activation_id'] )
			? self::sanitize_ascii_id( $raw['activation_id'], 64 )
			: '';

		$entitlements = self::sanitize_entitlements_field( $raw );
		$attestation  = self::sanitize_attestation_field( $raw );

		$key_hint = '';
		if ( isset( $raw['key_hint'] ) && is_string( $raw['key_hint'] ) ) {
			$key_hint = self::sanitize_key_hint( $raw['key_hint'] );
		}

		$site_hash = isset( $raw['site_hash'] ) && is_string( $raw['site_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', $raw['site_hash'] )
			? $raw['site_hash']
			: $defaults['site_hash'];

		$offline_ttl = isset( $raw['offline_ttl_seconds'] ) && is_numeric( $raw['offline_ttl_seconds'] )
			? max( 0, (int) $raw['offline_ttl_seconds'] )
			: 0;

		$activation_used  = isset( $raw['activation_used'] ) && is_numeric( $raw['activation_used'] ) ? max( 0, (int) $raw['activation_used'] ) : 0;
		$activation_limit = isset( $raw['activation_limit'] ) && is_numeric( $raw['activation_limit'] ) ? max( 0, (int) $raw['activation_limit'] ) : 0;

		$legacy_summary = null;
		if ( is_array( $raw_legacy_wc ) && ( $raw_legacy_wc['provider'] ?? '' ) === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			$legacy_summary = self::build_legacy_woocommerce_summary(
				$raw_legacy_wc,
				isset( $raw_legacy_wc['preserved_at'] ) && is_string( $raw_legacy_wc['preserved_at'] )
					? $raw_legacy_wc['preserved_at']
					: gmdate( 'Y-m-d H:i:s' )
			);
		}

		return array(
			'schema_version'      => self::SCHEMA_VERSION,
			'provider'            => $provider,
			'checkout_channel'    => $checkout_channel,
			'status'              => $status,
			'license_type'        => $license_type,
			'plan'                => $plan,
			'product_id'          => $product_id,
			'activation_id'       => $activation_id,
			'entitlements'        => $entitlements,
			'server_issued'       => isset( $raw['server_issued'] ) && $raw['server_issued'] === true,
			'trial_started_at'    => self::normalize_utc_string( $raw['trial_started_at'] ?? null ),
			'issued_at'           => self::normalize_utc_string( $raw['issued_at'] ?? null ),
			'expires_at'          => self::normalize_utc_string( $raw['expires_at'] ?? null ),
			'grace_until'         => self::normalize_utc_string( $raw['grace_until'] ?? null ),
			'offline_ttl_seconds' => $offline_ttl,
			'verified_at'         => self::normalize_utc_string( $raw['verified_at'] ?? null ),
			'last_check_at'       => self::normalize_utc_string( $raw['last_check_at'] ?? null ),
			'last_error_code'     => LicenseStatus::normalize_error_code( isset( $raw['last_error_code'] ) && is_string( $raw['last_error_code'] ) ? $raw['last_error_code'] : '' ),
			'activation_used'     => $activation_used,
			'activation_limit'    => $activation_limit,
			'key_hint'            => $key_hint,
			'site_hash'           => $site_hash,
			'attestation'         => $attestation,
			'legacy_woocommerce'  => $legacy_summary,
		);
	}

	/**
	 * Canonical site URL normalization (`adab-site-v1`).
	 * Scheme-agnostic (`http` and `https` normalize identically so SSL changes
	 * do not break licenses), host lowercased, standard ports 80/443 stripped,
	 * non-default ports preserved, userinfo/query/fragment stripped, trailing
	 * slashes removed.
	 */
	public static function canonical_site_url( ?string $url = null ): string {
		$raw = $url !== null
			? $url
			: ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : 'http://localhost/' );

		$trimmed = trim( $raw );
		if ( $trimmed === '' ) {
			return 'localhost';
		}

		// Ensure parse_url treats bare hosts cleanly.
		if ( strpos( $trimmed, '://' ) === false && strpos( $trimmed, '//' ) !== 0 ) {
			$trimmed = 'https://' . $trimmed;
		}

		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $trimmed ) : parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return 'localhost';
		}

		$host = strtolower( trim( (string) $parts['host'] ) );
		$host = rtrim( $host, '.' );
		if ( $host === '' ) {
			$host = 'localhost';
		}

		$port_suffix = '';
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port > 0 && $port !== 80 && $port !== 443 ) {
				$port_suffix = ':' . $port;
			}
		}

		$path = isset( $parts['path'] ) && is_string( $parts['path'] ) ? $parts['path'] : '';
		$path = (string) preg_replace( '#/+#', '/', $path );
		$path = rtrim( $path, '/' );

		return $host . $port_suffix . $path;
	}

	/**
	 * Compute deterministic SHA-256 site_hash for an arbitrary URL using canonical normalization.
	 */
	public static function site_hash_for_url( string $url ): string {
		return hash( 'sha256', self::canonical_site_url( $url ) );
	}

	/**
	 * Canonical SHA-256 site hash for the active WordPress installation (`home_url('/')`).
	 * Optional URL override is strictly restricted to CLI test context.
	 */
	public static function current_site_hash( ?string $url_override = null ): string {
		if ( $url_override !== null && EntitlementResolver::can_create_test_fixture() ) {
			return self::site_hash_for_url( $url_override );
		}
		return hash( 'sha256', self::canonical_site_url( null ) );
	}

	/**
	 * Preserve absent (`null`), empty (`[]`), valid map, or explicit malformed (`false`).
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,bool>|null|false
	 */
	private static function sanitize_entitlements_field( array $raw ) {
		if ( ! array_key_exists( 'entitlements', $raw ) || $raw['entitlements'] === null ) {
			return null;
		}
		if ( ! is_array( $raw['entitlements'] ) ) {
			return false;
		}
		if ( $raw['entitlements'] === array() ) {
			return array();
		}

		$registry   = FeatureManager::registry();
		$normalized = array();
		foreach ( $raw['entitlements'] as $k => $v ) {
			if ( is_int( $k ) ) {
				if ( ! is_string( $v ) || ! isset( $registry[ $v ] ) ) {
					return false;
				}
				$normalized[ $v ] = true;
			} elseif ( is_string( $k ) ) {
				if ( ! isset( $registry[ $k ] ) || ! is_bool( $v ) ) {
					return false;
				}
				$normalized[ $k ] = $v;
			} else {
				return false;
			}
		}

		return $normalized;
	}

	/**
	 * Sanitize public Ed25519 attestation envelope (never stores private secrets).
	 * Preserves null / false / strictly validated {alg, sig, payload}.
	 *
	 * @param array<string,mixed> $raw
	 * @return array{alg:string,sig:string,payload:array<string,mixed>}|null|false
	 */
	private static function sanitize_attestation_field( array $raw ) {
		if ( ! array_key_exists( 'attestation', $raw ) || $raw['attestation'] === null ) {
			return null;
		}
		$att = $raw['attestation'];
		if ( ! is_array( $att ) ) {
			return false;
		}
		if ( ( $att['alg'] ?? '' ) !== 'ed25519' ) {
			return false;
		}
		if ( ! isset( $att['sig'] ) || ! is_string( $att['sig'] ) ) {
			return false;
		}
		$sig = trim( $att['sig'] );
		if ( $sig === '' || strlen( $sig ) > 128 || ! preg_match( '/^[A-Za-z0-9+\/=]+$/', $sig ) ) {
			return false;
		}
		if ( ! isset( $att['payload'] ) || ! is_array( $att['payload'] ) ) {
			return false;
		}
		$canonical = LicenseSignatureVerifier::extract_canonical_payload( $att['payload'] );
		if ( $canonical === null ) {
			return false;
		}

		return array(
			'alg'     => 'ed25519',
			'sig'     => $sig,
			'payload' => $canonical,
		);
	}

	/**
	 * Parse a strict UTC 'Y-m-d H:i:s' timestamp into Unix seconds, or null if invalid.
	 *
	 * @param mixed $value
	 */
	public static function parse_utc_timestamp( $value ): ?int {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return null;
		}
		$tz = new \DateTimeZone( 'UTC' );
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $tz );
		if ( ! $dt instanceof \DateTimeImmutable ) {
			return null;
		}
		$errors = \DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}
		if ( $dt->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}
		return $dt->getTimestamp();
	}

	/**
	 * @param mixed $value
	 */
	public static function normalize_utc_string( $value ): ?string {
		$ts = self::parse_utc_timestamp( $value );
		return $ts !== null ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
	}

	/**
	 * Mask a license key down to a non-secret display hint (never reversible).
	 */
	public static function mask_key_hint( string $raw_key ): string {
		$clean = preg_replace( '/[^A-Za-z0-9]/', '', $raw_key );
		if ( ! is_string( $clean ) || strlen( $clean ) < 4 ) {
			return '';
		}
		return '****-' . substr( $clean, -4 );
	}

	/**
	 * Remove any forbidden secret-bearing or key-derived fields recursively before storage.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private static function strip_forbidden_keys( array $data ): array {
		$out = array();
		foreach ( $data as $key => $val ) {
			if ( is_string( $key ) && preg_match( self::FORBIDDEN_SECRET_PATTERN, $key ) ) {
				continue;
			}
			$out[ $key ] = is_array( $val ) ? self::strip_forbidden_keys( $val ) : $val;
		}
		return $out;
	}

	/**
	 * Accept only pre-masked hints (containing '*' and <= 24 chars); reject unmasked raw keys.
	 */
	private static function sanitize_key_hint( string $hint ): string {
		$hint = trim( (string) preg_replace( '/[^A-Za-z0-9*\-]/', '', $hint ) );
		if ( $hint === '' || strlen( $hint ) > 24 || strpos( $hint, '*' ) === false ) {
			return '';
		}
		return $hint;
	}

	private static function sanitize_slug( string $val, int $max_len ): string {
		$clean = strtolower( trim( $val ) );
		$clean = preg_replace( '/[^a-z0-9_\-]/', '', $clean );
		return is_string( $clean ) ? substr( $clean, 0, $max_len ) : '';
	}

	private static function sanitize_ascii_id( string $val, int $max_len ): string {
		$clean = trim( $val );
		$clean = preg_replace( '/[^A-Za-z0-9_\-.:]/', '', $clean );
		return is_string( $clean ) ? substr( $clean, 0, $max_len ) : '';
	}
}
