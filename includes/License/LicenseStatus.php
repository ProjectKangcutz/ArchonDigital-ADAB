<?php
/**
 * Canonical license statuses, plan types, provider identifiers, and
 * normalized error categories for Stage 8A License Core.
 *
 * Fail-closed rule: only `active` and `trial_active` can ever qualify
 * for Premium entitlement evaluation in EntitlementResolver; `unknown`
 * and all non-active statuses resolve strictly to Free.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

defined( 'ABSPATH' ) || exit;

final class LicenseStatus {

	public const FREE                 = 'free';
	public const TRIAL_PENDING        = 'trial_pending';
	public const TRIAL_ACTIVE         = 'trial_active';
	public const TRIAL_EXPIRED        = 'trial_expired';
	public const ACTIVE               = 'active';
	public const GRACE                = 'grace';
	public const EXPIRED              = 'expired';
	public const SUSPENDED            = 'suspended';
	public const REVOKED              = 'revoked';
	public const PENDING              = 'pending';
	public const DEACTIVATED          = 'deactivated';
	public const DEACTIVATION_PENDING = 'deactivation_pending';
	public const UNKNOWN              = 'unknown';

	public const ALL_STATUSES = array(
		self::FREE,
		self::TRIAL_PENDING,
		self::TRIAL_ACTIVE,
		self::TRIAL_EXPIRED,
		self::ACTIVE,
		self::GRACE,
		self::EXPIRED,
		self::SUSPENDED,
		self::REVOKED,
		self::PENDING,
		self::DEACTIVATED,
		self::DEACTIVATION_PENDING,
		self::UNKNOWN,
	);

	public const TYPE_FREE     = 'free';
	public const TYPE_TRIAL    = 'trial';
	public const TYPE_ANNUAL   = 'annual';
	public const TYPE_LIFETIME = 'lifetime';
	public const TYPE_UNKNOWN  = 'unknown';

	public const ALL_TYPES = array(
		self::TYPE_FREE,
		self::TYPE_TRIAL,
		self::TYPE_ANNUAL,
		self::TYPE_LIFETIME,
		self::TYPE_UNKNOWN,
	);

	public const PROVIDER_NONE          = 'none';
	public const PROVIDER_FREEMIUS      = 'freemius';
	public const PROVIDER_ARCHONDIGITAL = 'archondigital';
	/** @deprecated Stage 8B legacy provider (LMFWC); preserved read-only, never auto-migrated. */
	public const PROVIDER_WOOCOMMERCE   = 'woocommerce';

	public const ACTIVE_PROVIDERS = array(
		self::PROVIDER_FREEMIUS,
		self::PROVIDER_ARCHONDIGITAL,
	);

	public const KNOWN_PROVIDERS = array(
		self::PROVIDER_NONE,
		self::PROVIDER_FREEMIUS,
		self::PROVIDER_ARCHONDIGITAL,
		self::PROVIDER_WOOCOMMERCE,
	);

	public const PLAN_FREE         = 'free';
	public const PLAN_TRIAL_30D    = 'trial_30d';
	public const PLAN_PRO_ANNUAL   = 'pro_annual';
	public const PLAN_PRO_LIFETIME = 'pro_lifetime';

	public const CANONICAL_PLANS = array(
		self::PLAN_FREE,
		self::PLAN_TRIAL_30D,
		self::PLAN_PRO_ANNUAL,
		self::PLAN_PRO_LIFETIME,
	);

	public const ERROR_NONE                     = '';
	public const ERROR_NETWORK                  = 'network_error';
	public const ERROR_INVALID_LICENSE          = 'invalid_license';
	public const ERROR_EXPIRED_LICENSE          = 'expired_license';
	public const ERROR_REVOKED_LICENSE          = 'revoked_license';
	public const ERROR_SUSPENDED_LICENSE        = 'suspended_license';
	public const ERROR_INVALID_RESPONSE         = 'invalid_response';
	public const ERROR_INVALID_SIGNATURE        = 'invalid_signature';
	public const ERROR_PROVIDER_UNAVAILABLE     = 'provider_unavailable';
	public const ERROR_TRIAL_NOT_ELIGIBLE       = 'trial_not_eligible';
	public const ERROR_UNVERIFIED_ENTITLEMENT   = 'unverified_entitlement';
	public const ERROR_ACTIVATION_LIMIT_REACHED = 'activation_limit_reached';
	public const ERROR_DOMAIN_MISMATCH          = 'domain_mismatch';
	public const ERROR_OFFLINE_EXPIRED          = 'offline_expired';
	public const ERROR_MASTER_KEY_UNAVAILABLE   = 'master_key_unavailable';

	public const ALL_ERRORS = array(
		self::ERROR_NONE,
		self::ERROR_NETWORK,
		self::ERROR_INVALID_LICENSE,
		self::ERROR_EXPIRED_LICENSE,
		self::ERROR_REVOKED_LICENSE,
		self::ERROR_SUSPENDED_LICENSE,
		self::ERROR_INVALID_RESPONSE,
		self::ERROR_INVALID_SIGNATURE,
		self::ERROR_PROVIDER_UNAVAILABLE,
		self::ERROR_TRIAL_NOT_ELIGIBLE,
		self::ERROR_UNVERIFIED_ENTITLEMENT,
		self::ERROR_ACTIVATION_LIMIT_REACHED,
		self::ERROR_DOMAIN_MISMATCH,
		self::ERROR_OFFLINE_EXPIRED,
		self::ERROR_MASTER_KEY_UNAVAILABLE,
	);

	/**
	 * Normalize provider ID without auto-mapping legacy `woocommerce` to
	 * `archondigital` or vice versa (Section 10 transition isolation).
	 */
	public static function migrate_legacy_provider( ?string $provider ): string {
		if ( $provider === null ) {
			return self::PROVIDER_NONE;
		}
		$clean = strtolower( trim( $provider ) );
		if ( $clean === '' ) {
			return self::PROVIDER_NONE;
		}
		return $clean;
	}

	/**
	 * Normalize a license status string; unrecognized values fail closed to `unknown`.
	 */
	public static function normalize_status( ?string $status ): string {
		if ( $status === null ) {
			return self::UNKNOWN;
		}
		$clean = strtolower( trim( $status ) );
		return in_array( $clean, self::ALL_STATUSES, true ) ? $clean : self::UNKNOWN;
	}

	/**
	 * Normalize a license type string; unrecognized values fail closed to `unknown`.
	 */
	public static function normalize_type( ?string $type ): string {
		if ( $type === null ) {
			return self::TYPE_UNKNOWN;
		}
		$clean = strtolower( trim( $type ) );
		return in_array( $clean, self::ALL_TYPES, true ) ? $clean : self::TYPE_UNKNOWN;
	}

	/**
	 * Normalize a provider error code into a canonical category.
	 */
	public static function normalize_error_code( ?string $code ): string {
		if ( $code === null || trim( $code ) === '' ) {
			return self::ERROR_NONE;
		}
		$clean = strtolower( trim( $code ) );
		return in_array( $clean, self::ALL_ERRORS, true ) ? $clean : self::ERROR_INVALID_RESPONSE;
	}

	/**
	 * Whether a status is eligible for Premium entitlement evaluation
	 * (still requires plan, type, timestamp, signature, site_hash, and mapping checks).
	 */
	public static function is_entitling_status( string $status ): bool {
		return $status === self::ACTIVE || $status === self::TRIAL_ACTIVE || $status === self::GRACE;
	}

	public static function is_trial_status( string $status ): bool {
		return in_array(
			$status,
			array( self::TRIAL_PENDING, self::TRIAL_ACTIVE, self::TRIAL_EXPIRED ),
			true
		);
	}
}
