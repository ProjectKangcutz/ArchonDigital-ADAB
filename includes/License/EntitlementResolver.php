<?php
/**
 * Single source of truth for runtime entitlement resolution (Stage 8A).
 *
 * Enforces fail-closed validation:
 * - Free edition entitles ONLY Free-tier features.
 * - Trial entitles implemented Premium features ONLY when status is
 *   `trial_active`, `license_type` is `trial`, `server_issued` is true, and
 *   server-issued UTC `expires_at` is strictly in the future.
 * - Paid Annual entitles implemented Premium features ONLY when status is
 *   `active`, `license_type` is `annual`, and UTC `expires_at` is in the future.
 * - Paid Lifetime entitles implemented Premium features when status is `active`
 *   and `license_type` is `lifetime`.
 * - `free`, `trial_pending`, `trial_expired`, `expired`, `suspended`,
 *   `revoked`, `pending`, and `unknown` NEVER grant Premium features.
 * - Unrecognized or cross-mismatched provider/plan mappings or malformed
 *   `entitlements` maps are rejected (fail closed to Free).
 * - Global (Freemius) and local (ArchonDigital) plan/product maps are kept
 *   explicitly separate and never assumed identical without explicit mapping.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Features\FeatureManager;

defined( 'ABSPATH' ) || exit;

final class EntitlementResolver {

	/**
	 * Explicit per-provider plan/product mapping to license_type + tier.
	 * Separate definitions prevent cross-provider slug assumptions between
	 * global (Freemius) and local (ArchonDigital) licensing systems.
	 *
	 * @var array<string,array<string,array{tier:string,types:string[]}>>
	 */
	private const PROVIDER_PLAN_MAP = array(
		LicenseStatus::PROVIDER_FREEMIUS      => array(
			'free'         => array(
				'tier'  => FeatureManager::EDITION_FREE,
				'types' => array( LicenseStatus::TYPE_FREE ),
			),
			'trial_30d'    => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_TRIAL ),
			),
			'pro_annual'   => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_ANNUAL ),
			),
			'pro_lifetime' => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_LIFETIME ),
			),
		),
		LicenseStatus::PROVIDER_ARCHONDIGITAL => array(
			'free'         => array(
				'tier'  => FeatureManager::EDITION_FREE,
				'types' => array( LicenseStatus::TYPE_FREE ),
			),
			'trial'        => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_TRIAL ),
			),
			'trial_30d'    => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_TRIAL ),
			),
			'annual'       => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_ANNUAL ),
			),
			'pro_annual'   => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_ANNUAL ),
			),
			'lifetime'     => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_LIFETIME ),
			),
			'pro_lifetime' => array(
				'tier'  => FeatureManager::EDITION_PREMIUM,
				'types' => array( LicenseStatus::TYPE_LIFETIME ),
			),
		),
	);

	/** @var LicenseRepository */
	private $repository;

	/** @var callable */
	private $clock;

	/** @var array<string,mixed>|null */
	private $in_memory_state;

	/**
	 * @param callable|null            $clock           Returns current UTC Unix timestamp (int).
	 * @param array<string,mixed>|null $in_memory_state Optional in-memory state fixture (still strictly validated).
	 */
	public function __construct(
		?LicenseRepository $repository = null,
		?callable $clock = null,
		?array $in_memory_state = null
	) {
		$this->repository      = $repository ?? new LicenseRepository();
		$this->clock           = $clock ?? static function (): int {
			return time();
		};
		$this->in_memory_state = $in_memory_state;
	}

	public static function from_repository( ?LicenseRepository $repository = null, ?callable $clock = null ): self {
		return new self( $repository, $clock, null );
	}

	/**
	 * Explicit DI constructor for unit tests using an in-memory state array.
	 * The state STILL passes through full fail-closed entitlement validation.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function from_state( array $state, ?int $now_utc = null ): self {
		$clock = $now_utc !== null
			? static function () use ( $now_utc ): int {
				return $now_utc;
			}
			: null;
		return new self( null, $clock, $state );
	}

	/**
	 * Resolve full normalized entitlement decision.
	 *
	 * @return array{
	 *   edition:string,
	 *   is_premium:bool,
	 *   status:string,
	 *   license_type:string,
	 *   provider:string,
	 *   plan:string,
	 *   expires_at:?string,
	 *   verified_at:?string,
	 *   entitled_features:array<string,bool>,
	 *   reason:string
	 * }
	 */
	public function resolve( ?int $now_utc_override = null ): array {
		$raw_state = $this->in_memory_state !== null
			? $this->in_memory_state
			: $this->repository->get();

		$now_utc = $now_utc_override !== null
			? $now_utc_override
			: (int) call_user_func( $this->clock );

		return $this->evaluate_state( $raw_state, $now_utc );
	}

	/**
	 * Validate raw or persisted license state fail-closed.
	 *
	 * @param array<string,mixed> $state
	 * @return array{
	 *   edition:string,
	 *   is_premium:bool,
	 *   status:string,
	 *   license_type:string,
	 *   provider:string,
	 *   plan:string,
	 *   expires_at:?string,
	 *   verified_at:?string,
	 *   entitled_features:array<string,bool>,
	 *   reason:string
	 * }
	 */
	public function evaluate_state( array $state, int $now_utc ): array {
		$registry = FeatureManager::registry();

		$provider     = isset( $state['provider'] ) && is_string( $state['provider'] )
			? strtolower( trim( $state['provider'] ) )
			: LicenseStatus::PROVIDER_NONE;
		$status       = LicenseStatus::normalize_status( isset( $state['status'] ) && is_string( $state['status'] ) ? $state['status'] : LicenseStatus::FREE );
		$license_type = LicenseStatus::normalize_type( isset( $state['license_type'] ) && is_string( $state['license_type'] ) ? $state['license_type'] : LicenseStatus::TYPE_FREE );
		$plan         = isset( $state['plan'] ) && is_string( $state['plan'] )
			? strtolower( trim( $state['plan'] ) )
			: 'free';
		$expires_raw  = $state['expires_at'] ?? null;
		$expires_str  = LicenseRepository::normalize_utc_string( $expires_raw );
		$expires_ts   = LicenseRepository::parse_utc_timestamp( $expires_raw );
		$verified_str = LicenseRepository::normalize_utc_string( $state['verified_at'] ?? null );

		// Helper closure returning a fail-closed Free resolution with explicit audit reason.
		$deny = static function ( string $resolved_status, string $reason ) use ( $registry, $license_type, $provider, $plan, $expires_str, $verified_str ): array {
			$entitled = array();
			foreach ( $registry as $feature_key => $meta ) {
				$entitled[ $feature_key ] = ( $meta['min'] === FeatureManager::EDITION_FREE );
			}
			return array(
				'edition'           => FeatureManager::EDITION_FREE,
				'is_premium'        => false,
				'status'            => $resolved_status,
				'license_type'      => $license_type,
				'provider'          => $provider,
				'plan'              => $plan,
				'expires_at'        => $expires_str,
				'verified_at'       => $verified_str,
				'entitled_features' => $entitled,
				'reason'            => $reason,
			);
		};

		// 1. Non-entitling statuses always resolve strictly to Free.
		if ( ! LicenseStatus::is_entitling_status( $status ) ) {
			return $deny( $status, 'status_' . $status );
		}

		// 2. Provider must be explicitly mapped (no 'none', no unknown providers).
		if ( ! isset( self::PROVIDER_PLAN_MAP[ $provider ] ) ) {
			return $deny( $status, 'invalid_provider_mapping' );
		}

		// 3. Plan slug must exist explicitly in that provider's plan map and match license_type.
		if ( ! isset( self::PROVIDER_PLAN_MAP[ $provider ][ $plan ] ) ) {
			return $deny( $status, 'invalid_plan_mapping' );
		}
		$plan_rule = self::PROVIDER_PLAN_MAP[ $provider ][ $plan ];
		if ( ! in_array( $license_type, $plan_rule['types'], true ) ) {
			return $deny( $status, 'license_type_plan_mismatch' );
		}
		if ( $plan_rule['tier'] !== FeatureManager::EDITION_PREMIUM ) {
			return $deny( LicenseStatus::FREE, 'free_plan' );
		}

		// 4. Status <-> license_type & temporal rules.
		if ( $status === LicenseStatus::TRIAL_ACTIVE ) {
			if ( $license_type !== LicenseStatus::TYPE_TRIAL ) {
				return $deny( $status, 'trial_type_mismatch' );
			}
			if ( empty( $state['server_issued'] ) ) {
				return $deny( $status, 'trial_not_server_issued' );
			}
			if ( $expires_ts === null ) {
				return $deny( LicenseStatus::UNKNOWN, 'trial_missing_expiry' );
			}
			if ( $expires_ts <= $now_utc ) {
				return $deny( LicenseStatus::TRIAL_EXPIRED, 'trial_expired' );
			}
			if ( isset( $state['trial_started_at'] ) && $state['trial_started_at'] !== null ) {
				$started_ts = LicenseRepository::parse_utc_timestamp( $state['trial_started_at'] );
				if ( $started_ts === null || $started_ts >= $expires_ts ) {
					return $deny( LicenseStatus::UNKNOWN, 'trial_invalid_window' );
				}
			}
		} else {
			// Status === ACTIVE.
			if ( $license_type === LicenseStatus::TYPE_ANNUAL ) {
				if ( $expires_ts === null ) {
					return $deny( LicenseStatus::UNKNOWN, 'annual_missing_expiry' );
				}
				if ( $expires_ts <= $now_utc ) {
					return $deny( LicenseStatus::EXPIRED, 'paid_expired' );
				}
			} elseif ( $license_type === LicenseStatus::TYPE_LIFETIME ) {
				if ( $expires_raw !== null && $expires_raw !== '' ) {
					if ( $expires_ts === null ) {
						return $deny( LicenseStatus::UNKNOWN, 'lifetime_invalid_expiry' );
					}
					if ( $expires_ts <= $now_utc ) {
						return $deny( LicenseStatus::EXPIRED, 'paid_expired' );
					}
				}
			} else {
				return $deny( $status, 'active_invalid_license_type' );
			}
		}

		// 5. Validate optional explicit entitlement map (reject malformed or unknown feature mappings).
		$explicit_map = null;
		if ( array_key_exists( 'entitlements', $state ) && $state['entitlements'] !== null ) {
			if ( ! is_array( $state['entitlements'] ) ) {
				return $deny( $status, 'invalid_entitlement_mapping' );
			}
			if ( $state['entitlements'] !== array() ) {
				$explicit_map = self::validate_entitlements_map( $state['entitlements'], $registry );
				if ( $explicit_map === null ) {
					return $deny( $status, 'invalid_entitlement_mapping' );
				}
			}
		}

		// 6. Compute final feature entitlement map (FeatureManager will additionally gate is_implemented()).
		$entitled_features = array();
		$has_any_premium   = false;
		foreach ( $registry as $feature_key => $meta ) {
			if ( $meta['min'] === FeatureManager::EDITION_FREE ) {
				$entitled_features[ $feature_key ] = true;
				continue;
			}

			$granted = $explicit_map !== null
				? ! empty( $explicit_map[ $feature_key ] )
				: true;

			$entitled_features[ $feature_key ] = $granted;
			if ( $granted ) {
				$has_any_premium = true;
			}
		}

		return array(
			'edition'           => $has_any_premium ? FeatureManager::EDITION_PREMIUM : FeatureManager::EDITION_FREE,
			'is_premium'        => $has_any_premium,
			'status'            => $status,
			'license_type'      => $license_type,
			'provider'          => $provider,
			'plan'              => $plan,
			'expires_at'        => $expires_str,
			'verified_at'       => $verified_str,
			'entitled_features' => $entitled_features,
			'reason'            => 'ok',
		);
	}

	/**
	 * Check whether a specific provider/plan/license_type tuple is recognized in mapping.
	 */
	public static function is_valid_provider_plan( string $provider, string $plan, string $license_type ): bool {
		$provider     = strtolower( trim( $provider ) );
		$plan         = strtolower( trim( $plan ) );
		$license_type = LicenseStatus::normalize_type( $license_type );

		if ( ! isset( self::PROVIDER_PLAN_MAP[ $provider ][ $plan ] ) ) {
			return false;
		}
		return in_array( $license_type, self::PROVIDER_PLAN_MAP[ $provider ][ $plan ]['types'], true );
	}

	/**
	 * @return array<string,array<string,array{tier:string,types:string[]}>>
	 */
	public static function provider_plan_map(): array {
		return self::PROVIDER_PLAN_MAP;
	}

	/**
	 * Validate an explicit entitlements payload strictly against the central feature registry.
	 * Returns normalized associative map `feature_key => bool` or `null` if invalid.
	 *
	 * @param array<mixed>                $raw_map
	 * @param array<string,array<mixed>>  $registry
	 * @return array<string,bool>|null
	 */
	private static function validate_entitlements_map( array $raw_map, array $registry ): ?array {
		$normalized = array();
		foreach ( $raw_map as $key => $value ) {
			if ( is_int( $key ) ) {
				if ( ! is_string( $value ) || ! isset( $registry[ $value ] ) ) {
					return null;
				}
				$normalized[ $value ] = true;
			} elseif ( is_string( $key ) ) {
				if ( ! isset( $registry[ $key ] ) || ! is_bool( $value ) ) {
					return null;
				}
				$normalized[ $key ] = $value;
			} else {
				return null;
			}
		}
		return $normalized;
	}
}
