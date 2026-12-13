<?php
/**
 * Single source of truth for runtime entitlement resolution (Stage 8A).
 *
 * Security & fail-closed invariants:
 * - Normal runtime uses `from_repository()` exclusively (reading trusted
 *   persisted state from LicenseRepository with real UTC time()).
 * - Test fixture factories (`for_testing()` and `for_testing_with_repository()`)
 *   are enforced to CLI test execution (`PHP_SAPI === 'cli'` AND
 *   `ADAB_RUNNING_TESTS === true`) and throw LogicException outside that context.
 * - Entitlement maps distinguish absent (`null` -> explicit validated plan
 *   grant policy), empty (`[]` -> zero Premium features), valid map, and
 *   malformed/partial-invalid maps (rejected fail-closed to Free).
 * - Trial validation enforces strict boolean `server_issued === true`, valid
 *   required `trial_started_at` and `expires_at` UTC timestamps,
 *   `trial_started_at < expires_at`, exact duration === 30 days (2592000s),
 *   and future expiry.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Features\FeatureManager;

defined( 'ABSPATH' ) || exit;

final class EntitlementResolver {

	/**
	 * Exact duration for the 30-day Full Access Trial policy (in seconds).
	 */
	public const EXACT_TRIAL_DURATION_SECONDS = 2592000; // 30 * 86400

	/**
	 * Backwards-compatible alias for the 30-day trial policy duration (in seconds).
	 */
	public const MAX_TRIAL_DURATION_SECONDS = self::EXACT_TRIAL_DURATION_SECONDS;

	/**
	 * Explicit per-provider plan/product policy mapping to tier, allowed
	 * license types, and default feature grant policy when an explicit
	 * entitlement map is absent (`null`).
	 *
	 * @var array<string,array<string,array{tier:string,types:string[],grant_all_premium:bool}>>
	 */
	private const PROVIDER_PLAN_MAP = array(
		LicenseStatus::PROVIDER_FREEMIUS    => array(
			LicenseStatus::PLAN_FREE         => array(
				'tier'              => FeatureManager::EDITION_FREE,
				'types'             => array( LicenseStatus::TYPE_FREE ),
				'grant_all_premium' => false,
			),
			LicenseStatus::PLAN_TRIAL_30D    => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_TRIAL ),
				'grant_all_premium' => true,
			),
			LicenseStatus::PLAN_PRO_ANNUAL   => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_ANNUAL ),
				'grant_all_premium' => true,
			),
			LicenseStatus::PLAN_PRO_LIFETIME => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_LIFETIME ),
				'grant_all_premium' => true,
			),
		),
		LicenseStatus::PROVIDER_WOOCOMMERCE => array(
			LicenseStatus::PLAN_FREE         => array(
				'tier'              => FeatureManager::EDITION_FREE,
				'types'             => array( LicenseStatus::TYPE_FREE ),
				'grant_all_premium' => false,
			),
			LicenseStatus::PLAN_TRIAL_30D    => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_TRIAL ),
				'grant_all_premium' => true,
			),
			LicenseStatus::PLAN_PRO_ANNUAL   => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_ANNUAL ),
				'grant_all_premium' => true,
			),
			LicenseStatus::PLAN_PRO_LIFETIME => array(
				'tier'              => FeatureManager::EDITION_PREMIUM,
				'types'             => array( LicenseStatus::TYPE_LIFETIME ),
				'grant_all_premium' => true,
			),
		),
	);

	/** @var LicenseRepository */
	private $repository;

	/** @var callable */
	private $clock;

	/** @var array<string,mixed>|null */
	private $in_memory_state;

	/** @var bool */
	private $is_fixture;

	/**
	 * Private constructor: prevents runtime callers from injecting arbitrary
	 * in-memory state or clocks directly without passing runtime context gates.
	 *
	 * @param array<string,mixed>|null $in_memory_state
	 */
	private function __construct(
		?LicenseRepository $repository,
		?callable $clock,
		?array $in_memory_state,
		bool $is_fixture
	) {
		$this->repository      = $repository ?? new LicenseRepository();
		$this->clock           = $clock ?? static function (): int {
			return time();
		};
		$this->in_memory_state = $in_memory_state;
		$this->is_fixture      = $is_fixture;
	}

	/**
	 * Production resolver backed strictly by LicenseRepository and system UTC clock.
	 */
	public static function from_repository( ?LicenseRepository $repository = null ): self {
		return new self( $repository, null, null, false );
	}

	/**
	 * Test-only factory with an in-memory state fixture and optional deterministic clock.
	 * Disabled outside CLI test runner (`PHP_SAPI === 'cli'` && `ADAB_RUNNING_TESTS === true`).
	 *
	 * @param array<string,mixed> $state
	 * @throws \LogicException Outside test context.
	 */
	public static function for_testing( array $state, ?int $now_utc = null ): self {
		self::assert_test_context();

		$clock = $now_utc !== null
			? static function () use ( $now_utc ): int {
				return $now_utc;
			}
			: null;

		return new self( null, $clock, $state, true );
	}

	/**
	 * Test-only factory backed by a repository and deterministic test clock.
	 * Disabled outside CLI test runner (`PHP_SAPI === 'cli'` && `ADAB_RUNNING_TESTS === true`).
	 *
	 * @throws \LogicException Outside test context.
	 */
	public static function for_testing_with_repository( LicenseRepository $repository, ?callable $clock = null ): self {
		self::assert_test_context();

		return new self( $repository, $clock, null, true );
	}

	/**
	 * Whether test fixture creation is permitted in the given SAPI & test flag state.
	 */
	public static function can_create_test_fixture( string $sapi = PHP_SAPI, ?bool $tests_flag = null ): bool {
		$flag = $tests_flag ?? ( defined( 'ADAB_RUNNING_TESTS' ) && ADAB_RUNNING_TESTS === true );
		return $sapi === 'cli' && $flag === true;
	}

	public function is_test_fixture(): bool {
		return $this->is_fixture;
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
	public function resolve(): array {
		if ( $this->is_fixture && ! self::can_create_test_fixture() ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'test_fixture_disallowed' );
		}

		$raw_state = $this->in_memory_state !== null
			? $this->in_memory_state
			: $this->repository->get();

		$now_utc = (int) call_user_func( $this->clock );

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

		$raw_provider = isset( $state['provider'] ) && is_string( $state['provider'] )
			? strtolower( trim( $state['provider'] ) )
			: LicenseStatus::PROVIDER_NONE;
		$is_legacy    = ( $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL );
		$provider     = LicenseStatus::migrate_legacy_provider( $raw_provider );
		$status       = LicenseStatus::normalize_status( isset( $state['status'] ) && is_string( $state['status'] ) ? $state['status'] : LicenseStatus::FREE );
		$license_type = LicenseStatus::normalize_type( isset( $state['license_type'] ) && is_string( $state['license_type'] ) ? $state['license_type'] : LicenseStatus::TYPE_FREE );
		$plan         = isset( $state['plan'] ) && is_string( $state['plan'] )
			? strtolower( trim( $state['plan'] ) )
			: LicenseStatus::PLAN_FREE;
		if ( $is_legacy ) {
			$plan = self::migrate_legacy_plan( $plan );
		}
		$expires_raw  = $state['expires_at'] ?? null;
		$expires_str  = LicenseRepository::normalize_utc_string( $expires_raw );
		$expires_ts   = LicenseRepository::parse_utc_timestamp( $expires_raw );
		$verified_str = LicenseRepository::normalize_utc_string( $state['verified_at'] ?? null );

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

		// 4. Status <-> license_type & strict temporal/trial validation.
		if ( $status === LicenseStatus::TRIAL_ACTIVE ) {
			if ( $license_type !== LicenseStatus::TYPE_TRIAL ) {
				return $deny( LicenseStatus::FREE, 'trial_type_mismatch' );
			}
			// Strict boolean true check: 'false', 'yes', 1, '1', etc. MUST fail closed.
			if ( ! isset( $state['server_issued'] ) || $state['server_issued'] !== true ) {
				return $deny( LicenseStatus::FREE, 'trial_not_server_issued' );
			}
			// Both trial_started_at and expires_at are mandatory and must be valid UTC timestamps.
			$started_ts = LicenseRepository::parse_utc_timestamp( $state['trial_started_at'] ?? null );
			if ( $started_ts === null ) {
				return $deny( LicenseStatus::FREE, 'trial_missing_or_invalid_start' );
			}
			if ( $expires_ts === null ) {
				return $deny( LicenseStatus::FREE, 'trial_missing_or_invalid_expiry' );
			}
			if ( $started_ts >= $expires_ts ) {
				return $deny( LicenseStatus::FREE, 'trial_start_after_expiry' );
			}
			if ( ( $expires_ts - $started_ts ) !== self::EXACT_TRIAL_DURATION_SECONDS ) {
				return $deny( LicenseStatus::FREE, 'trial_duration_invalid' );
			}
			if ( $expires_ts <= $now_utc ) {
				return $deny( LicenseStatus::TRIAL_EXPIRED, 'trial_expired' );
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

		// 5. Strict entitlement map resolution:
		//    - Absent or null => governed ONLY by explicit validated plan policy (`grant_all_premium`).
		//    - Empty array [] => explicit empty entitlement set -> grants ZERO Premium features (fail closed).
		//    - Non-array (e.g. string/int/false sentinel) => malformed -> reject fail closed.
		//    - Non-empty array => ALL entries must validate strictly; ANY invalid entry rejects the entire map.
		$explicit_map = null;
		if ( array_key_exists( 'entitlements', $state ) && $state['entitlements'] !== null ) {
			if ( ! is_array( $state['entitlements'] ) ) {
				return $deny( $status, 'invalid_entitlement_mapping' );
			}
			if ( $state['entitlements'] === array() ) {
				return $deny( $status, 'empty_entitlement_mapping' );
			}
			$explicit_map = self::validate_entitlements_map( $state['entitlements'], $registry );
			if ( $explicit_map === null ) {
				return $deny( $status, 'invalid_entitlement_mapping' );
			}
		} elseif ( empty( $plan_rule['grant_all_premium'] ) ) {
			return $deny( $status, 'plan_grants_no_premium' );
		}

		// 6. Compute final feature entitlement map (FeatureManager additionally enforces is_implemented()).
		$entitled_features = array();
		$has_any_premium   = false;
		foreach ( $registry as $feature_key => $meta ) {
			if ( $meta['min'] === FeatureManager::EDITION_FREE ) {
				$entitled_features[ $feature_key ] = true;
				continue;
			}

			$granted = $explicit_map !== null
				? ! empty( $explicit_map[ $feature_key ] )
				: ! empty( $plan_rule['grant_all_premium'] );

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
		$raw_provider = strtolower( trim( $provider ) );
		$is_legacy    = ( $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL );
		$provider     = LicenseStatus::migrate_legacy_provider( $raw_provider );
		$plan         = strtolower( trim( $plan ) );
		if ( $is_legacy ) {
			$plan = self::migrate_legacy_plan( $plan );
		}
		$license_type = LicenseStatus::normalize_type( $license_type );

		if ( ! isset( self::PROVIDER_PLAN_MAP[ $provider ][ $plan ] ) ) {
			return false;
		}
		return in_array( $license_type, self::PROVIDER_PLAN_MAP[ $provider ][ $plan ]['types'], true );
	}

	/**
	 * @return array<string,array<string,array{tier:string,types:string[],grant_all_premium:bool}>>
	 */
	public static function provider_plan_map(): array {
		return self::PROVIDER_PLAN_MAP;
	}

	/**
	 * Validate an explicit entitlements payload strictly against the central feature registry.
	 * Every single entry must be valid; any single invalid entry returns null (rejects entire map).
	 *
	 * @param array<mixed>               $raw_map
	 * @param array<string,array<mixed>> $registry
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

	/**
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
	private function fail_closed_free( string $status, string $reason ): array {
		$entitled = array();
		foreach ( FeatureManager::registry() as $feature_key => $meta ) {
			$entitled[ $feature_key ] = ( $meta['min'] === FeatureManager::EDITION_FREE );
		}
		return array(
			'edition'           => FeatureManager::EDITION_FREE,
			'is_premium'        => false,
			'status'            => $status,
			'license_type'      => LicenseStatus::TYPE_FREE,
			'provider'          => LicenseStatus::PROVIDER_NONE,
			'plan'              => 'free',
			'expires_at'        => null,
			'verified_at'       => null,
			'entitled_features' => $entitled,
			'reason'            => $reason,
		);
	}

	private static function migrate_legacy_plan( string $plan ): string {
		switch ( $plan ) {
			case 'trial':
				return LicenseStatus::PLAN_TRIAL_30D;
			case 'annual':
				return LicenseStatus::PLAN_PRO_ANNUAL;
			case 'lifetime':
				return LicenseStatus::PLAN_PRO_LIFETIME;
			default:
				return $plan;
		}
	}

	/**
	 * @throws \LogicException Outside CLI test execution.
	 */
	private static function assert_test_context(): void {
		if ( ! self::can_create_test_fixture() ) {
			throw new \LogicException( 'Test entitlement fixtures are disabled outside CLI test execution.' );
		}
	}
}
