<?php
/**
 * Single source of truth for runtime entitlement resolution (Stage 8 Tahap 1).
 *
 * Security & fail-closed invariants:
 * - Normal runtime uses `from_repository()` exclusively (reading persisted
 *   state from LicenseRepository with real UTC time(), official Ed25519 verifier,
 *   and canonical current site_hash).
 * - Test fixture factories are strictly restricted to CLI test execution
 *   (`PHP_SAPI === 'cli'` AND `ADAB_RUNNING_TESTS === true`).
 * - Legacy `woocommerce` (LMFWC) state NEVER grants automatic Premium
 *   entitlement and NEVER auto-migrates to `archondigital`.
 * - For `archondigital`, all entitling states REQUIRE valid Sodium Ed25519
 *   attestation matching the evaluated fields, canonical `site_hash`, valid
 *   `verified_at` within bounded offline TTL, and bounded grace limits.
 * - Hard caps enforced internally regardless of server payload claims:
 *   - `MAX_OFFLINE_TTL_SECONDS` = 7 days (604800s)
 *   - `MAX_GRACE_PERIOD_SECONDS` = 7 days (604800s)
 *   - `EXACT_TRIAL_DURATION_SECONDS` = 30 days (2592000s)
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;

defined( 'ABSPATH' ) || exit;

final class EntitlementResolver {

	/** Exact duration for the 30-day Full Access Trial policy (in seconds). */
	public const EXACT_TRIAL_DURATION_SECONDS = 2592000; // 30 * 86400

	/** Backwards-compatible alias for the 30-day trial policy duration (in seconds). */
	public const MAX_TRIAL_DURATION_SECONDS = self::EXACT_TRIAL_DURATION_SECONDS;

	/** Hard cap for offline cached entitlement validity without successful re-verification. */
	public const MAX_OFFLINE_TTL_SECONDS = 604800; // 7 * 86400

	/** Hard cap for post-expiry annual grace period regardless of server grace_until. */
	public const MAX_GRACE_PERIOD_SECONDS = 604800; // 7 * 86400

	/** Default offline cache ceiling for Freemius SDK states. */
	public const DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS = 604800; // 7 * 86400

	/**
	 * Explicit per-provider plan/product policy mapping to tier, allowed
	 * license types, and default feature grant policy.
	 * Legacy `woocommerce` is intentionally omitted (fail-closed).
	 *
	 * @var array<string,array<string,array{tier:string,types:string[],grant_all_premium:bool}>>
	 */
	private const PROVIDER_PLAN_MAP = array(
		LicenseStatus::PROVIDER_FREEMIUS      => array(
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
		LicenseStatus::PROVIDER_ARCHONDIGITAL => array(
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

	/** @var LicenseSignatureVerifier */
	private $verifier;

	/** @var string|null */
	private $site_url_override;

	/**
	 * @param array<string,mixed>|null $in_memory_state
	 */
	private function __construct(
		?LicenseRepository $repository,
		?callable $clock,
		?array $in_memory_state,
		bool $is_fixture,
		?LicenseSignatureVerifier $verifier = null,
		?string $site_url_override = null
	) {
		$this->repository        = $repository ?? new LicenseRepository();
		$this->clock             = $clock ?? static function (): int {
			return time();
		};
		$this->in_memory_state   = $in_memory_state;
		$this->is_fixture        = $is_fixture;
		$this->verifier          = $verifier ?? LicenseSignatureVerifier::from_config();
		$this->site_url_override = $site_url_override;
	}

	/**
	 * Production resolver backed strictly by LicenseRepository, UTC clock,
	 * official Ed25519 verifier, and canonical current site_hash.
	 */
	public static function from_repository( ?LicenseRepository $repository = null ): self {
		return new self( $repository, null, null, false, LicenseSignatureVerifier::from_config(), null );
	}

	/**
	 * Test-only factory with an in-memory state fixture, optional deterministic clock,
	 * optional Ed25519 test verifier, and optional site URL override.
	 *
	 * @param array<string,mixed> $state
	 * @throws \LogicException Outside CLI test execution.
	 */
	public static function for_testing(
		array $state,
		?int $now_utc = null,
		?LicenseSignatureVerifier $verifier = null,
		?string $site_url_override = null
	): self {
		self::assert_test_context();

		$clock = $now_utc !== null
			? static function () use ( $now_utc ): int {
				return $now_utc;
			}
			: null;

		return new self( null, $clock, $state, true, $verifier, $site_url_override );
	}

	/**
	 * Test-only factory backed by a repository and deterministic test clock.
	 *
	 * @throws \LogicException Outside CLI test execution.
	 */
	public static function for_testing_with_repository(
		LicenseRepository $repository,
		?callable $clock = null,
		?LicenseSignatureVerifier $verifier = null,
		?string $site_url_override = null
	): self {
		self::assert_test_context();

		return new self( $repository, $clock, null, true, $verifier, $site_url_override );
	}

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
	 * @return array<string,mixed>
	 */
	public function resolve(): array {
		if ( $this->is_fixture && ! self::can_create_test_fixture() ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'test_fixture_disallowed' );
		}

		$raw_state = $this->in_memory_state !== null
			? $this->in_memory_state
			: $this->repository->get();

		$now_utc  = (int) call_user_func( $this->clock );
		$decision = $this->evaluate_state( $raw_state, $now_utc );

		if (
			! $this->is_fixture
			&& ! empty( $decision['is_premium'] )
			&& ( $decision['provider'] ?? '' ) === LicenseStatus::PROVIDER_FREEMIUS
		) {
			return $this->cross_check_live_freemius( $decision );
		}

		return $decision;
	}

	/**
	 * Validate raw or persisted license state fail-closed.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	public function evaluate_state( array $state, int $now_utc ): array {
		$registry         = FeatureManager::registry();
		$provider         = isset( $state['provider'] ) && is_string( $state['provider'] )
			? LicenseStatus::migrate_legacy_provider( $state['provider'] )
			: LicenseStatus::PROVIDER_NONE;
		$checkout_channel = isset( $state['checkout_channel'] ) && is_string( $state['checkout_channel'] )
			? strtolower( trim( $state['checkout_channel'] ) )
			: '';
		$status           = LicenseStatus::normalize_status( isset( $state['status'] ) && is_string( $state['status'] ) ? $state['status'] : LicenseStatus::FREE );
		$default_type     = ( $status === LicenseStatus::PENDING || $status === LicenseStatus::UNKNOWN )
			? LicenseStatus::TYPE_UNKNOWN
			: LicenseStatus::TYPE_FREE;
		$license_type     = LicenseStatus::normalize_type( isset( $state['license_type'] ) && is_string( $state['license_type'] ) ? $state['license_type'] : $default_type );
		$plan             = isset( $state['plan'] ) && is_string( $state['plan'] )
			? strtolower( trim( $state['plan'] ) )
			: LicenseStatus::PLAN_FREE;

		$expires_raw        = $state['expires_at'] ?? null;
		$expires_str        = LicenseRepository::normalize_utc_string( $expires_raw );
		$expires_ts         = LicenseRepository::parse_utc_timestamp( $expires_raw );
		$grace_raw          = $state['grace_until'] ?? null;
		$grace_str          = LicenseRepository::normalize_utc_string( $grace_raw );
		$grace_ts           = LicenseRepository::parse_utc_timestamp( $grace_raw );
		$verified_str       = LicenseRepository::normalize_utc_string( $state['verified_at'] ?? null );
		$verified_ts        = LicenseRepository::parse_utc_timestamp( $state['verified_at'] ?? null );
		$expected_site_hash = LicenseRepository::current_site_hash( $this->site_url_override );

		$deny = static function ( string $resolved_status, string $reason ) use (
			$registry,
			$license_type,
			$provider,
			$checkout_channel,
			$plan,
			$expires_str,
			$grace_str,
			$verified_str,
			$expected_site_hash
		): array {
			$entitled = array();
			foreach ( $registry as $feature_key => $meta ) {
				$entitled[ $feature_key ] = ( $meta['min'] === FeatureManager::EDITION_FREE );
			}
			return array(
				'edition'            => FeatureManager::EDITION_FREE,
				'is_premium'         => false,
				'status'             => $resolved_status,
				'license_type'       => $license_type,
				'provider'           => $provider,
				'checkout_channel'   => $checkout_channel,
				'plan'               => $plan,
				'expires_at'         => $expires_str,
				'grace_until'        => $grace_str,
				'offline_expires_at' => null,
				'verified_at'        => $verified_str,
				'site_hash'          => $expected_site_hash,
				'entitled_features'  => $entitled,
				'reason'             => $reason,
			);
		};

		// 0. Legacy WooCommerce LMFWC state NEVER grants automatic Premium entitlement.
		if ( $provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			return $deny( LicenseStatus::FREE, 'legacy_woocommerce_requires_reclaim' );
		}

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

		// 4. Site identity binding check (clone protection across all active providers).
		$stored_site_hash = isset( $state['site_hash'] ) && is_string( $state['site_hash'] ) ? $state['site_hash'] : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $stored_site_hash ) || ! hash_equals( $expected_site_hash, $stored_site_hash ) ) {
			return $deny( LicenseStatus::FREE, 'domain_mismatch' );
		}

		// 5. ArchonDigital provider strictly requires valid Sodium Ed25519 attestation
		// matching evaluated state fields (no unsigned entitlement / no DB tampering).
		if ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			if ( ! isset( $state['server_issued'] ) || $state['server_issued'] !== true ) {
				return $deny( LicenseStatus::FREE, 'unverified_server_issued' );
			}

			$att = $state['attestation'] ?? null;
			if ( ! is_array( $att ) || ( $att['alg'] ?? '' ) !== 'ed25519' || ! isset( $att['sig'] ) || ! is_string( $att['sig'] ) || ! isset( $att['payload'] ) || ! is_array( $att['payload'] ) ) {
				return $deny( LicenseStatus::FREE, 'missing_or_invalid_attestation' );
			}

			$verifier = $this->verifier;
			if ( $verifier->is_test_override() && ! self::can_create_test_fixture() ) {
				$verifier = LicenseSignatureVerifier::from_config();
			}

			$sig_check = $verifier->verify_entitlement_payload(
				$att['payload'],
				$att['sig'],
				$provider,
				$expected_site_hash,
				$now_utc,
				'offline_cache'
			);
			if ( empty( $sig_check['ok'] ) || ! is_array( $sig_check['canonical'] ) ) {
				if ( ( $sig_check['error_code'] ?? '' ) === LicenseStatus::ERROR_EXPIRED_LICENSE ) {
					$expired_status = $status === LicenseStatus::TRIAL_ACTIVE
						? LicenseStatus::TRIAL_EXPIRED
						: LicenseStatus::EXPIRED;
					return $deny( $expired_status, (string) ( $sig_check['reason'] ?? 'expired' ) );
				}
				return $deny( LicenseStatus::FREE, 'signature_' . ( $sig_check['reason'] ?? 'invalid' ) );
			}

			$signed = $sig_check['canonical'];
			$act_id = isset( $state['activation_id'] ) && is_string( $state['activation_id'] ) ? trim( $state['activation_id'] ) : '';
			$ttl    = isset( $state['offline_ttl_seconds'] ) && is_numeric( $state['offline_ttl_seconds'] ) ? (int) $state['offline_ttl_seconds'] : -1;

			if (
				$signed['provider'] !== $provider
				|| $signed['plan'] !== $plan
				|| $signed['license_type'] !== $license_type
				|| $signed['status'] !== $status
				|| $signed['expires_at'] !== $expires_str
				|| $signed['grace_until'] !== $grace_str
				|| $signed['offline_ttl_seconds'] !== $ttl
				|| $signed['activation_id'] !== $act_id
			) {
				return $deny( LicenseStatus::FREE, 'attestation_state_mismatch' );
			}
		}

		// 6. Bounded offline verification TTL check (never extends entitlement infinitely offline).
		if ( $verified_ts === null || $verified_ts > ( $now_utc + LicenseSignatureVerifier::MAX_FUTURE_SKEW_SECONDS ) ) {
			return $deny( LicenseStatus::UNKNOWN, 'missing_or_invalid_verified_at' );
		}

		$raw_offline_ttl = isset( $state['offline_ttl_seconds'] ) && is_numeric( $state['offline_ttl_seconds'] )
			? (int) $state['offline_ttl_seconds']
			: null;

		if ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			if ( $raw_offline_ttl === null || $raw_offline_ttl < 0 ) {
				return $deny( LicenseStatus::UNKNOWN, 'missing_offline_ttl' );
			}
			$effective_offline_ttl = min( $raw_offline_ttl, self::MAX_OFFLINE_TTL_SECONDS );
		} else {
			$effective_offline_ttl = ( $raw_offline_ttl !== null && $raw_offline_ttl > 0 )
				? min( $raw_offline_ttl, self::MAX_OFFLINE_TTL_SECONDS )
				: self::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS;
		}

		$offline_deadline_ts = $verified_ts + $effective_offline_ttl;
		if ( $now_utc > $offline_deadline_ts ) {
			return $deny( LicenseStatus::UNKNOWN, 'offline_cache_expired' );
		}
		$offline_expires_str = gmdate( 'Y-m-d H:i:s', $offline_deadline_ts );

		// 7. Status <-> license_type & strict temporal/trial/grace validation.
		$effective_status    = $status;
		$effective_grace_str = null;

		if ( $status === LicenseStatus::TRIAL_ACTIVE ) {
			if ( $license_type !== LicenseStatus::TYPE_TRIAL ) {
				return $deny( LicenseStatus::FREE, 'trial_type_mismatch' );
			}
			if ( ! isset( $state['server_issued'] ) || $state['server_issued'] !== true ) {
				return $deny( LicenseStatus::FREE, 'trial_not_server_issued' );
			}
			if ( $expires_ts === null ) {
				return $deny( LicenseStatus::FREE, 'trial_missing_or_invalid_expiry' );
			}

			$started_raw = $state['trial_started_at'] ?? null;
			$has_started = $started_raw !== null && $started_raw !== '';

			if ( $provider === LicenseStatus::PROVIDER_FREEMIUS && ! $has_started ) {
				if ( $expires_ts <= $now_utc ) {
					return $deny( LicenseStatus::TRIAL_EXPIRED, 'trial_expired' );
				}
				if ( ( $expires_ts - $now_utc ) > ( self::EXACT_TRIAL_DURATION_SECONDS + LicenseSignatureVerifier::MAX_FUTURE_SKEW_SECONDS ) ) {
					return $deny( LicenseStatus::FREE, 'trial_duration_invalid' );
				}
			} else {
				$started_ts = LicenseRepository::parse_utc_timestamp( $started_raw );
				if ( $started_ts === null ) {
					return $deny( LicenseStatus::FREE, 'trial_missing_or_invalid_start' );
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
			}
		} elseif ( $license_type === LicenseStatus::TYPE_ANNUAL ) {
			if ( $expires_ts === null ) {
				return $deny( LicenseStatus::UNKNOWN, 'annual_missing_expiry' );
			}

			$capped_grace_ts = null;
			if ( $grace_raw !== null && $grace_raw !== '' ) {
				if ( $grace_ts === null || $grace_ts < $expires_ts ) {
					return $deny( LicenseStatus::UNKNOWN, 'invalid_grace_until' );
				}
				$capped_grace_ts     = min( $grace_ts, $expires_ts + self::MAX_GRACE_PERIOD_SECONDS );
				$effective_grace_str = gmdate( 'Y-m-d H:i:s', $capped_grace_ts );
			}

			if ( $status === LicenseStatus::ACTIVE ) {
				if ( $expires_ts <= $now_utc ) {
					if ( $capped_grace_ts !== null && $now_utc < $capped_grace_ts ) {
						$effective_status = LicenseStatus::GRACE;
					} else {
						return $deny( LicenseStatus::EXPIRED, 'paid_expired' );
					}
				}
			} else {
				// Status === GRACE.
				if ( $capped_grace_ts === null ) {
					return $deny( LicenseStatus::EXPIRED, 'grace_missing_bounds' );
				}
				if ( $now_utc < $expires_ts ) {
					return $deny( LicenseStatus::UNKNOWN, 'grace_before_expiry' );
				}
				if ( $now_utc >= $capped_grace_ts ) {
					return $deny( LicenseStatus::EXPIRED, 'grace_expired' );
				}
			}
		} elseif ( $license_type === LicenseStatus::TYPE_LIFETIME ) {
			if ( $status !== LicenseStatus::ACTIVE ) {
				return $deny( LicenseStatus::UNKNOWN, 'lifetime_invalid_status' );
			}
			if ( $expires_raw !== null && $expires_raw !== '' ) {
				if ( $provider === LicenseStatus::PROVIDER_FREEMIUS ) {
					return $deny( LicenseStatus::UNKNOWN, 'lifetime_invalid_expiry' );
				}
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

		// 8. Strict entitlement map resolution.
		$explicit_map = null;
		if ( array_key_exists( 'entitlements', $state ) && $state['entitlements'] !== null ) {
			if ( ! is_array( $state['entitlements'] ) ) {
				return $deny( $effective_status, 'invalid_entitlement_mapping' );
			}
			if ( $state['entitlements'] === array() ) {
				return $deny( $effective_status, 'empty_entitlement_mapping' );
			}
			$explicit_map = self::validate_entitlements_map( $state['entitlements'], $registry );
			if ( $explicit_map === null ) {
				return $deny( $effective_status, 'invalid_entitlement_mapping' );
			}
		} elseif ( empty( $plan_rule['grant_all_premium'] ) ) {
			return $deny( $effective_status, 'plan_grants_no_premium' );
		}

		// 9. Compute final feature entitlement map (checkout_channel NEVER influences grants).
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
			'edition'            => $has_any_premium ? FeatureManager::EDITION_PREMIUM : FeatureManager::EDITION_FREE,
			'is_premium'         => $has_any_premium,
			'status'             => $effective_status,
			'license_type'       => $license_type,
			'provider'           => $provider,
			'checkout_channel'   => $checkout_channel,
			'plan'               => $plan,
			'expires_at'         => $expires_str,
			'grace_until'        => $effective_grace_str ?? $grace_str,
			'offline_expires_at' => $offline_expires_str,
			'verified_at'        => $verified_str,
			'site_hash'          => $expected_site_hash,
			'entitled_features'  => $entitled_features,
			'reason'             => $effective_status === LicenseStatus::GRACE ? 'ok_grace' : 'ok',
		);
	}

	public static function is_valid_provider_plan( string $provider, string $plan, string $license_type ): bool {
		$provider     = LicenseStatus::migrate_legacy_provider( $provider );
		$plan         = strtolower( trim( $plan ) );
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
	 * @return array<string,mixed>
	 */
	private function fail_closed_free( string $status, string $reason ): array {
		$entitled = array();
		foreach ( FeatureManager::registry() as $feature_key => $meta ) {
			$entitled[ $feature_key ] = ( $meta['min'] === FeatureManager::EDITION_FREE );
		}
		return array(
			'edition'            => FeatureManager::EDITION_FREE,
			'is_premium'         => false,
			'status'             => $status,
			'license_type'       => ( $status === LicenseStatus::PENDING || $status === LicenseStatus::UNKNOWN ) ? LicenseStatus::TYPE_UNKNOWN : LicenseStatus::TYPE_FREE,
			'provider'           => LicenseStatus::PROVIDER_NONE,
			'checkout_channel'   => '',
			'plan'               => LicenseStatus::PLAN_FREE,
			'expires_at'         => null,
			'grace_until'        => null,
			'offline_expires_at' => null,
			'verified_at'        => null,
			'site_hash'          => LicenseRepository::current_site_hash( $this->site_url_override ),
			'entitled_features'  => $entitled,
			'reason'             => $reason,
		);
	}

	/**
	 * Cross-check persisted Freemius option state against live `FreemiusBootstrap` SDK
	 * at runtime so tampered `wp_options` or `indonesia_pro` installs never grant Premium.
	 *
	 * @param array<string,mixed> $decision
	 * @return array<string,mixed>
	 */
	private function cross_check_live_freemius( array $decision ): array {
		if ( ! UpdateGuard::is_valid_distribution_channel() ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'channel_invalid' );
		}

		$channel = UpdateGuard::distribution_channel();
		if ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'channel_indonesia_pro_isolated' );
		}

		if ( ! FreemiusBootstrap::is_loaded() ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'freemius_sdk_not_loaded' );
		}

		$live_sdk = FreemiusBootstrap::instance();
		if ( ! is_object( $live_sdk ) ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'freemius_sdk_not_loaded' );
		}

		$live = ( new FreemiusLicenseProvider() )->normalize_from_sdk( $live_sdk, 'get_status' );
		if ( empty( $live['ok'] ) || ! LicenseStatus::is_entitling_status( (string) ( $live['status'] ?? '' ) ) ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'freemius_sdk_not_entitled' );
		}

		if ( $channel === UpdateGuard::CHANNEL_WP_ORG_FREE ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'channel_wp_org_free_no_premium' );
		}

		if (
			( $live['plan'] ?? '' ) !== ( $decision['plan'] ?? '' )
			|| ( $live['license_type'] ?? '' ) !== ( $decision['license_type'] ?? '' )
		) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'freemius_sdk_state_mismatch' );
		}

		if ( LicenseRepository::normalize_utc_string( $live['expires_at'] ?? null ) !== ( $decision['expires_at'] ?? null ) ) {
			return $this->fail_closed_free( LicenseStatus::FREE, 'freemius_sdk_expiry_mismatch' );
		}

		return $decision;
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
