<?php
/**
 * Local persistence for normalized license state (`wp_options` key
 * `adab_license_state`, `autoload = false`).
 *
 * Security & privacy invariants:
 * - NEVER stores plaintext license keys, API keys, tokens, provider secrets,
 *   or key fingerprints.
 * - Strips secret-bearing and fingerprint keys unconditionally before storage.
 * - Preserves distinction between absent (`null`), empty (`[]`), and malformed
 *   (`false`) entitlement maps so invalid mappings never fail open.
 * - Strictly requires boolean `true` for `server_issued` (truthy strings/ints become false).
 * - Does not create custom database tables or touch Stage 1–7 migrations.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Features\FeatureManager;

defined( 'ABSPATH' ) || exit;

final class LicenseRepository {

	public const OPTION_KEY     = 'adab_license_state';
	public const SCHEMA_VERSION = 1;

	/**
	 * Secret-bearing and key-derived fields that must NEVER persist locally.
	 */
	private const FORBIDDEN_SECRET_PATTERN = '/license[_-]?key|api[_-]?key|consumer[_-]?key|public[_-]?key|private[_-]?key|master[_-]?key|key[_-]?fingerprint|fingerprint|secret|token|password|pass|auth|signature|credential/i';

	/**
	 * @return array<string,mixed>
	 */
	public static function default_state(): array {
		return array(
			'schema_version'   => self::SCHEMA_VERSION,
			'provider'         => LicenseStatus::PROVIDER_NONE,
			'status'           => LicenseStatus::FREE,
			'license_type'     => LicenseStatus::TYPE_FREE,
			'plan'             => 'free',
			'product_id'       => '',
			'entitlements'     => null,
			'server_issued'    => false,
			'trial_started_at' => null,
			'expires_at'       => null,
			'verified_at'      => null,
			'last_check_at'    => null,
			'last_error_code'  => LicenseStatus::ERROR_NONE,
			'key_hint'         => '',
			'site_hash'        => self::current_site_hash(),
		);
	}

	/**
	 * Read persisted license state safely. Returns default Free state when absent
	 * or non-array, while preserving raw stored fields (minus forbidden secrets)
	 * so EntitlementResolver can validate and fail closed on any tampering.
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

		$merged = array_merge( $defaults, self::strip_forbidden_keys( $stored ) );
		if ( isset( $merged['provider'] ) && is_string( $merged['provider'] ) && strtolower( trim( $merged['provider'] ) ) === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			$merged['provider'] = LicenseStatus::PROVIDER_WOOCOMMERCE;
			if ( isset( $merged['plan'] ) && is_string( $merged['plan'] ) ) {
				$merged['plan'] = self::migrate_legacy_plan( $merged['plan'] );
			}
		}

		return $merged;
	}

	/**
	 * Save sanitized non-secret license metadata.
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
	 */
	public function clear( bool $delete_option = false ): void {
		if ( $delete_option && function_exists( 'delete_option' ) ) {
			delete_option( self::OPTION_KEY );
			return;
		}
		$this->save( self::default_state() );
	}

	/**
	 * Sanitize state prior to storage. Never persists raw license keys, secrets,
	 * or key fingerprints, and never converts malformed entitlement maps into
	 * empty/absent maps.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function sanitize_for_storage( array $raw ): array {
		$defaults = self::default_state();
		$raw      = self::strip_forbidden_keys( $raw );

		$raw_provider = isset( $raw['provider'] ) && is_string( $raw['provider'] )
			? self::sanitize_slug( $raw['provider'], 48 )
			: LicenseStatus::PROVIDER_NONE;
		$is_legacy_archondigital = ( $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL );
		$provider                = LicenseStatus::migrate_legacy_provider( $raw_provider );
		if ( $provider === '' ) {
			$provider = LicenseStatus::PROVIDER_NONE;
		}

		$status       = LicenseStatus::normalize_status( isset( $raw['status'] ) && is_string( $raw['status'] ) ? $raw['status'] : LicenseStatus::FREE );
		$license_type = LicenseStatus::normalize_type( isset( $raw['license_type'] ) && is_string( $raw['license_type'] ) ? $raw['license_type'] : LicenseStatus::TYPE_FREE );

		$plan = isset( $raw['plan'] ) && is_string( $raw['plan'] )
			? self::sanitize_slug( $raw['plan'], 64 )
			: LicenseStatus::PLAN_FREE;
		if ( $is_legacy_archondigital ) {
			$plan = self::migrate_legacy_plan( $plan );
		}
		if ( $plan === '' ) {
			$plan = LicenseStatus::PLAN_FREE;
		}

		$product_id = isset( $raw['product_id'] ) && is_string( $raw['product_id'] )
			? self::sanitize_ascii_id( $raw['product_id'], 64 )
			: '';

		$entitlements = self::sanitize_entitlements_field( $raw );

		$key_hint = '';
		if ( isset( $raw['key_hint'] ) && is_string( $raw['key_hint'] ) ) {
			$key_hint = self::sanitize_key_hint( $raw['key_hint'] );
		}

		$site_hash = isset( $raw['site_hash'] ) && is_string( $raw['site_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', $raw['site_hash'] )
			? $raw['site_hash']
			: $defaults['site_hash'];

		return array(
			'schema_version'   => self::SCHEMA_VERSION,
			'provider'         => $provider,
			'status'           => $status,
			'license_type'     => $license_type,
			'plan'             => $plan,
			'product_id'       => $product_id,
			'entitlements'     => $entitlements,
			'server_issued'    => isset( $raw['server_issued'] ) && $raw['server_issued'] === true,
			'trial_started_at' => self::normalize_utc_string( $raw['trial_started_at'] ?? null ),
			'expires_at'       => self::normalize_utc_string( $raw['expires_at'] ?? null ),
			'verified_at'      => self::normalize_utc_string( $raw['verified_at'] ?? null ),
			'last_check_at'    => self::normalize_utc_string( $raw['last_check_at'] ?? null ),
			'last_error_code'  => LicenseStatus::normalize_error_code( isset( $raw['last_error_code'] ) && is_string( $raw['last_error_code'] ) ? $raw['last_error_code'] : '' ),
			'key_hint'         => $key_hint,
			'site_hash'        => $site_hash,
		);
	}

	/**
	 * Preserve absent (`null`), empty (`[]`), valid map, or explicit malformed (`false`).
	 * Any single invalid entry rejects the entire map (`false`) rather than dropping
	 * invalid entries or returning `[]`.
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
	 * Parse a strict UTC 'Y-m-d H:i:s' timestamp into Unix seconds, or null if invalid.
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

	public static function current_site_hash(): string {
		$url = function_exists( 'home_url' ) ? (string) home_url( '/' ) : 'http://localhost/';
		return hash( 'sha256', strtolower( trim( $url ) ) );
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
		$hint = trim( preg_replace( '/[^A-Za-z0-9*\-]/', '', $hint ) );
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

	private static function migrate_legacy_plan( string $plan ): string {
		$clean = self::sanitize_slug( $plan, 64 );
		switch ( $clean ) {
			case 'trial':
				return LicenseStatus::PLAN_TRIAL_30D;
			case 'annual':
				return LicenseStatus::PLAN_PRO_ANNUAL;
			case 'lifetime':
				return LicenseStatus::PLAN_PRO_LIFETIME;
			default:
				return $clean !== '' ? $clean : LicenseStatus::PLAN_FREE;
		}
	}

	private static function sanitize_ascii_id( string $val, int $max_len ): string {
		$clean = trim( $val );
		$clean = preg_replace( '/[^A-Za-z0-9_\-.:]/', '', $clean );
		return is_string( $clean ) ? substr( $clean, 0, $max_len ) : '';
	}
}
