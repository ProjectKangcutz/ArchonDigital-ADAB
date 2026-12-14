<?php
/**
 * Freemius (Global Channel — USD) License Provider Adapter (Stage 8B).
 *
 * Wraps the official Freemius WordPress SDK (`fs_dynamic_init` / `Freemius`)
 * without fabricating SDK methods, dummy credentials, or client-side bypasses.
 *
 * Security invariants:
 * - Requires real bundled/loaded Freemius SDK and configured product credentials
 *   (`ADAB_FREEMIUS_PRODUCT_ID` and `ADAB_FREEMIUS_PUBLIC_KEY`) unless an SDK
 *   instance is injected in tests. Fails closed (`provider_unavailable`) otherwise.
 * - Maps Freemius plan IDs/slugs explicitly via configured allowlist to canonical
 *   plan IDs (`free`, `trial_30d`, `pro_annual`, `pro_lifetime`).
 * - Never returns or persists Freemius `secret_key` or raw license keys; exposes
 *   only masked `key_hint` (`****-XXXX`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Providers;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;

defined( 'ABSPATH' ) || exit;

final class FreemiusLicenseProvider implements LicenseProviderInterface {

	/** @var object|null */
	private static $initialized_sdk = null;

	/** @var int */
	private static $init_count = 0;

	/** @var object|null */
	private $sdk;

	/** @var array<string,string> Freemius plan ID/slug => canonical plan ID */
	private $plan_map;

	/** @var callable */
	private $clock;

	/**
	 * @param object|null          $sdk      Optional Freemius SDK instance (or test double).
	 * @param array<string,string> $plan_map Explicit Freemius plan ID/slug -> canonical plan allowlist.
	 * @param callable|null        $clock    Optional clock (CLI test context only).
	 */
	public function __construct(
		?object $sdk = null,
		array $plan_map = array(),
		?callable $clock = null
	) {
		if ( $clock !== null && ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'Custom license clocks are restricted to CLI test execution.' );
		}

		$this->sdk      = $sdk;
		$this->plan_map = self::build_plan_map( $plan_map );
		$this->clock    = $clock ?? static function (): int {
			return time();
		};
	}

	public function id(): string {
		return LicenseStatus::PROVIDER_FREEMIUS;
	}

	public function label(): string {
		return __( 'Freemius (Global)', 'archondigital-autoblog' );
	}

	/**
	 * Whether the Freemius SDK + product configuration are present at runtime.
	 */
	public function is_ready(): bool {
		return $this->resolve_sdk() !== null;
	}

	/**
	 * Official Freemius checkout/upgrade URL when SDK is ready, or empty string.
	 */
	public function get_upgrade_url(): string {
		$sdk = $this->resolve_sdk();
		if ( $sdk !== null && method_exists( $sdk, 'get_upgrade_url' ) ) {
			$url = $sdk->get_upgrade_url();
			return is_string( $url ) ? $url : '';
		}
		return '';
	}

	/**
	 * Official Freemius Account URL inside WP Admin when SDK is ready, or empty string.
	 */
	public function get_account_url(): string {
		$sdk = $this->resolve_sdk();
		if ( $sdk !== null && method_exists( $sdk, 'get_account_url' ) ) {
			$url = $sdk->get_account_url();
			return is_string( $url ) ? $url : '';
		}
		return '';
	}

	/**
	 * Sync or activate via official Freemius SDK state.
	 * Standard Freemius WordPress SDK activates keys via Freemius Account/Opt-In UI;
	 * client-side raw-key REST activation is never fabricated here.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( array $payload ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result(
				__( 'Freemius SDK or product credentials are not configured yet.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		if ( $raw_key !== '' ) {
			if ( method_exists( $sdk, 'activate_license' ) ) {
				$act = $sdk->activate_license( $raw_key );
				if ( is_wp_error( $act ) ) {
					return $this->network_failure(
						__( 'Unable to reach Freemius licensing API.', 'archondigital-autoblog' )
					);
				}
				if ( is_array( $act ) && isset( $act['error'] ) ) {
					return $this->rejected_result(
						LicenseStatus::FREE,
						LicenseStatus::TYPE_FREE,
						LicenseStatus::ERROR_INVALID_LICENSE,
						__( 'Freemius rejected the provided license key.', 'archondigital-autoblog' )
					);
				}
			} else {
				// Standard Freemius WordPress SDK binds keys via its built-in Opt-In / Account UI.
				return $this->unavailable_result(
					__( 'Freemius license keys must be activated via the Freemius Account / Opt-In screen once product credentials are configured.', 'archondigital-autoblog' )
				);
			}
		}

		return $this->normalize_from_sdk( $sdk, 'activate', $raw_key );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( array $payload = array() ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result(
				__( 'Freemius SDK or product credentials are not configured yet.', 'archondigital-autoblog' )
			);
		}

		if ( method_exists( $sdk, '_sync_license' ) ) {
			$sync = $sdk->_sync_license();
			if ( is_wp_error( $sync ) ) {
				return $this->network_failure(
					__( 'Unable to reach Freemius licensing API during validation.', 'archondigital-autoblog' )
				);
			}
		}

		return $this->normalize_from_sdk( $sdk, 'validate' );
	}

	/**
	 * Deactivate the active license using official Freemius SDK `deactivate_license()`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( array $payload = array() ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result(
				__( 'Freemius SDK is unavailable for deactivation.', 'archondigital-autoblog' )
			);
		}

		if ( ! method_exists( $sdk, 'deactivate_license' ) ) {
			return $this->unavailable_result(
				__( 'Freemius SDK does not expose deactivate_license().', 'archondigital-autoblog' )
			);
		}

		$result = $sdk->deactivate_license();
		if ( is_wp_error( $result ) ) {
			return $this->network_failure(
				__( 'Failed to communicate with Freemius during deactivation.', 'archondigital-autoblog' )
			);
		}

		if ( $result === false || ( is_array( $result ) && ! empty( $result['error'] ) ) ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_UNKNOWN,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'expires_at'   => null,
				'error_code'   => LicenseStatus::ERROR_INVALID_RESPONSE,
				'message'      => __( 'Freemius license deactivation was rejected by the server.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'            => true,
			'status'        => LicenseStatus::DEACTIVATED,
			'license_type'  => LicenseStatus::TYPE_FREE,
			'provider'      => $this->id(),
			'plan'          => LicenseStatus::PLAN_FREE,
			'server_issued' => true,
			'expires_at'    => null,
			'error_code'    => LicenseStatus::ERROR_NONE,
			'message'       => __( 'Freemius license deactivated.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function get_status( array $payload = array() ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result(
				__( 'Freemius SDK or product credentials are not configured yet.', 'archondigital-autoblog' )
			);
		}

		return $this->normalize_from_sdk( $sdk, 'get_status' );
	}

	/**
	 * Normalize live Freemius SDK methods & entities (`FS_Plugin_License`, `FS_Site`)
	 * into the Stage 8 LicenseProviderInterface result contract.
	 *
	 * @return array<string,mixed>
	 */
	public function normalize_from_sdk( object $sdk, string $operation = 'get_status', string $raw_key = '' ): array {
		$license = method_exists( $sdk, '_get_license' ) ? $sdk->_get_license() : null;
		$site    = method_exists( $sdk, '_get_site' ) ? $sdk->_get_site() : null;

		$plan_id     = '';
		$expiration  = null;
		$is_lifetime = false;
		$is_cancelled = false;
		$is_blocked  = false;
		$secret_hint = '';

		if ( is_object( $license ) ) {
			if ( isset( $license->plan_id ) ) {
				$plan_id = (string) $license->plan_id;
			}
			if ( isset( $license->expiration ) ) {
				$expiration = $license->expiration;
			}
			if ( isset( $license->is_lifetime ) ) {
				$is_lifetime = (bool) $license->is_lifetime;
			} elseif ( $expiration === null ) {
				$is_lifetime = false;
			}
			if ( ! empty( $license->is_cancelled ) ) {
				$is_cancelled = true;
			}
			if ( ! empty( $license->is_block_features ) ) {
				$is_blocked = true;
			}
			if ( isset( $license->secret_key ) && is_string( $license->secret_key ) && $license->secret_key !== '' ) {
				$secret_hint = LicenseRepository::mask_key_hint( $license->secret_key );
			}
		}

		if ( $secret_hint === '' && $raw_key !== '' ) {
			$secret_hint = LicenseRepository::mask_key_hint( $raw_key );
		}

		$trial_started_at = null;
		$trial_ends       = null;
		if ( is_object( $site ) ) {
			if ( $plan_id === '' && isset( $site->trial_plan_id ) && $site->trial_plan_id !== null ) {
				$plan_id = (string) $site->trial_plan_id;
			}
			if ( isset( $site->trial_ends ) ) {
				$trial_ends = $site->trial_ends;
			}
			if ( isset( $site->trial_started_at ) ) {
				$trial_started_at = $site->trial_started_at;
			}
		}

		// If plan_id is not set directly, resolve against explicitly mapped SDK plan slugs via is_plan().
		if ( $plan_id === '' && method_exists( $sdk, 'is_plan' ) ) {
			foreach ( $this->plan_map as $fs_key => $canonical_plan ) {
				if ( $canonical_plan === LicenseStatus::PLAN_FREE ) {
					continue;
				}
				if ( $sdk->is_plan( (string) $fs_key ) ) {
					$plan_id = (string) $fs_key;
					break;
				}
			}
		}

		$snapshot = array(
			'is_registered'      => method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered() : is_object( $site ),
			'is_paying'          => method_exists( $sdk, 'is_paying' ) ? (bool) $sdk->is_paying() : false,
			'is_trial'           => method_exists( $sdk, 'is_trial' ) ? (bool) $sdk->is_trial() : false,
			'can_use_premium'    => method_exists( $sdk, 'can_use_premium_code' ) ? (bool) $sdk->can_use_premium_code() : false,
			'has_license_object' => is_object( $license ),
			'plan_id'            => $plan_id,
			'is_lifetime'        => $is_lifetime,
			'is_cancelled'       => $is_cancelled,
			'is_block_features'  => $is_blocked,
			'expiration'         => $expiration,
			'trial_started_at'   => $trial_started_at,
			'trial_ends'         => $trial_ends,
			'key_hint'           => $secret_hint,
		);

		return $this->normalize_sdk_snapshot( $snapshot, $operation );
	}

	/**
	 * Normalize a Freemius SDK snapshot into the canonical provider result array.
	 * Exposed as public helper so unit tests verify real normalization logic without mocks bypassing checks.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	public function normalize_sdk_snapshot( array $snapshot, string $operation = 'get_status' ): array {
		$now_ts  = (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );

		$is_registered    = ! empty( $snapshot['is_registered'] );
		$is_paying        = ! empty( $snapshot['is_paying'] );
		$is_trial         = ! empty( $snapshot['is_trial'] );
		$is_cancelled     = ! empty( $snapshot['is_cancelled'] );
		$is_blocked       = ! empty( $snapshot['is_block_features'] );
		$has_license_obj  = ! empty( $snapshot['has_license_object'] );
		$raw_plan_id      = isset( $snapshot['plan_id'] ) ? trim( (string) $snapshot['plan_id'] ) : '';
		$key_hint         = isset( $snapshot['key_hint'] ) && is_string( $snapshot['key_hint'] ) ? $snapshot['key_hint'] : '';

		if ( $is_cancelled || $is_blocked ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::REVOKED,
				'license_type' => $is_trial ? LicenseStatus::TYPE_TRIAL : LicenseStatus::TYPE_ANNUAL,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'product_id'   => $raw_plan_id,
				'expires_at'   => null,
				'key_hint'     => $key_hint,
				'error_code'   => LicenseStatus::ERROR_REVOKED_LICENSE,
				'message'      => __( 'Freemius license has been cancelled or blocked.', 'archondigital-autoblog' ),
			);
		}

		// Trial path (requires explicit mapping to trial_30d + server-issued start & end UTC timestamps).
		if ( $is_trial ) {
			if ( ! $is_registered ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
					__( 'Freemius trial requires server-side site registration.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$canonical_plan = $this->map_plan( $raw_plan_id );
			if ( $canonical_plan !== LicenseStatus::PLAN_TRIAL_30D ) {
				return $this->rejected_result(
					LicenseStatus::UNKNOWN,
					LicenseStatus::TYPE_TRIAL,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius trial plan is not explicitly mapped to trial_30d.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$start_str = self::normalize_freemius_utc( $snapshot['trial_started_at'] ?? null );
			$end_str   = self::normalize_freemius_utc( $snapshot['trial_ends'] ?? ( $snapshot['expiration'] ?? null ) );
			$start_ts  = LicenseRepository::parse_utc_timestamp( $start_str );
			$end_ts    = LicenseRepository::parse_utc_timestamp( $end_str );

			if ( $end_ts !== null && $end_ts <= $now_ts ) {
				return array(
					'ok'               => false,
					'status'           => LicenseStatus::TRIAL_EXPIRED,
					'license_type'     => LicenseStatus::TYPE_TRIAL,
					'provider'         => $this->id(),
					'plan'             => LicenseStatus::PLAN_TRIAL_30D,
					'product_id'       => $raw_plan_id,
					'server_issued'    => true,
					'trial_started_at' => $start_str,
					'expires_at'       => $end_str,
					'key_hint'         => $key_hint,
					'error_code'       => LicenseStatus::ERROR_EXPIRED_LICENSE,
					'message'          => __( 'Freemius trial has expired.', 'archondigital-autoblog' ),
				);
			}

			if (
				$start_ts === null
				|| $end_ts === null
				|| $start_ts >= $end_ts
				|| ( $end_ts - $start_ts ) !== EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS
			) {
				return $this->rejected_result(
					LicenseStatus::UNKNOWN,
					LicenseStatus::TYPE_TRIAL,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius trial metadata failed strict 30-day UTC validation.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			return array(
				'ok'                  => true,
				'status'              => LicenseStatus::TRIAL_ACTIVE,
				'license_type'        => LicenseStatus::TYPE_TRIAL,
				'provider'            => $this->id(),
				'checkout_channel'    => 'freemius',
				'plan'                => LicenseStatus::PLAN_TRIAL_30D,
				'product_id'          => $raw_plan_id,
				'entitlements'        => null,
				'server_issued'       => true,
				'trial_started_at'    => $start_str,
				'issued_at'           => $start_str,
				'expires_at'          => $end_str,
				'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
				'verified_at'         => $now_str,
				'site_hash'           => LicenseRepository::current_site_hash(),
				'key_hint'            => $key_hint,
				'error_code'          => LicenseStatus::ERROR_NONE,
				'message'             => __( 'Freemius 30-day trial is active.', 'archondigital-autoblog' ),
			);
		}

		// Paid path.
		if ( $is_paying || $has_license_obj ) {
			$canonical_plan = $this->map_plan( $raw_plan_id );
			if ( $canonical_plan === null || $canonical_plan === LicenseStatus::PLAN_FREE || $canonical_plan === LicenseStatus::PLAN_TRIAL_30D ) {
				return $this->rejected_result(
					LicenseStatus::UNKNOWN,
					LicenseStatus::TYPE_UNKNOWN,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius plan ID is not explicitly mapped to a supported Pro plan.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$is_lifetime  = ! empty( $snapshot['is_lifetime'] );
			$expires_str  = self::normalize_freemius_utc( $snapshot['expiration'] ?? null );
			$expires_ts   = LicenseRepository::parse_utc_timestamp( $expires_str );

			if ( $canonical_plan === LicenseStatus::PLAN_PRO_LIFETIME ) {
				if ( $expires_str !== null && ( $expires_ts === null || $expires_ts <= $now_ts ) ) {
					return array(
						'ok'           => false,
						'status'       => LicenseStatus::EXPIRED,
						'license_type' => LicenseStatus::TYPE_LIFETIME,
						'provider'     => $this->id(),
						'plan'         => $canonical_plan,
						'product_id'   => $raw_plan_id,
						'expires_at'   => $expires_str,
						'key_hint'     => $key_hint,
						'error_code'   => LicenseStatus::ERROR_EXPIRED_LICENSE,
						'message'      => __( 'Freemius license has expired.', 'archondigital-autoblog' ),
					);
				}

				return array(
					'ok'                  => true,
					'status'              => LicenseStatus::ACTIVE,
					'license_type'        => LicenseStatus::TYPE_LIFETIME,
					'provider'            => $this->id(),
					'checkout_channel'    => 'freemius',
					'plan'                => LicenseStatus::PLAN_PRO_LIFETIME,
					'product_id'          => $raw_plan_id,
					'entitlements'        => null,
					'server_issued'       => true,
					'expires_at'          => $is_lifetime ? null : $expires_str,
					'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
					'verified_at'         => $now_str,
					'site_hash'           => LicenseRepository::current_site_hash(),
					'key_hint'            => $key_hint,
					'error_code'          => LicenseStatus::ERROR_NONE,
					'message'             => __( 'Freemius Pro Lifetime license is active.', 'archondigital-autoblog' ),
				);
			}

			// PLAN_PRO_ANNUAL.
			if ( $is_lifetime || $expires_ts === null ) {
				return $this->rejected_result(
					LicenseStatus::UNKNOWN,
					LicenseStatus::TYPE_ANNUAL,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius annual license is missing a valid UTC expiration timestamp.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			if ( $expires_ts <= $now_ts ) {
				return array(
					'ok'           => false,
					'status'       => LicenseStatus::EXPIRED,
					'license_type' => LicenseStatus::TYPE_ANNUAL,
					'provider'     => $this->id(),
					'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
					'product_id'   => $raw_plan_id,
					'expires_at'   => $expires_str,
					'key_hint'     => $key_hint,
					'error_code'   => LicenseStatus::ERROR_EXPIRED_LICENSE,
					'message'      => __( 'Freemius annual license has expired.', 'archondigital-autoblog' ),
				);
			}

			return array(
				'ok'                  => true,
				'status'              => LicenseStatus::ACTIVE,
				'license_type'        => LicenseStatus::TYPE_ANNUAL,
				'provider'            => $this->id(),
				'checkout_channel'    => 'freemius',
				'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
				'product_id'          => $raw_plan_id,
				'entitlements'        => null,
				'server_issued'       => true,
				'expires_at'          => $expires_str,
				'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
				'verified_at'         => $now_str,
				'site_hash'           => LicenseRepository::current_site_hash(),
				'key_hint'            => $key_hint,
				'error_code'          => LicenseStatus::ERROR_NONE,
				'message'             => __( 'Freemius Pro Annual license is active.', 'archondigital-autoblog' ),
			);
		}

		// No active trial or paying license.
		if ( $operation === 'activate' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'No active Freemius paid license or trial found on this site.', 'archondigital-autoblog' ),
				$key_hint
			);
		}

		return array(
			'ok'            => true,
			'status'        => LicenseStatus::FREE,
			'license_type'  => LicenseStatus::TYPE_FREE,
			'provider'      => $this->id(),
			'plan'          => LicenseStatus::PLAN_FREE,
			'server_issued' => $is_registered,
			'expires_at'    => null,
			'verified_at'   => $now_str,
			'key_hint'      => $key_hint,
			'error_code'    => LicenseStatus::ERROR_NONE,
			'message'       => __( 'Site is currently on the Freemius Free plan.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Explicit Freemius plan ID/slug -> canonical plan ID allowlist lookup.
	 */
	public function map_plan( string $provider_plan_id ): ?string {
		$key = strtolower( trim( $provider_plan_id ) );
		if ( $key === '' ) {
			return null;
		}
		return $this->plan_map[ $key ] ?? null;
	}

	/**
	 * @return array<string,string>
	 */
	public function plan_map(): array {
		return $this->plan_map;
	}

	/**
	 * @param array<string,string> $override
	 * @return array<string,string>
	 */
	private static function build_plan_map( array $override ): array {
		$configured = array();

		if ( defined( 'ADAB_FREEMIUS_PLAN_MAP' ) && is_array( ADAB_FREEMIUS_PLAN_MAP ) ) {
			$configured = ADAB_FREEMIUS_PLAN_MAP;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'adab_freemius_plan_map', $configured );
			if ( is_array( $filtered ) ) {
				$configured = $filtered;
			}
		}

		$clean = array();
		foreach ( array( $configured, $override ) as $source ) {
			foreach ( $source as $fs_id => $canonical ) {
				if ( ! is_string( $fs_id ) && ! is_int( $fs_id ) ) {
					continue;
				}
				if ( ! is_string( $canonical ) ) {
					continue;
				}
				$k = strtolower( trim( (string) $fs_id ) );
				$v = strtolower( trim( $canonical ) );
				if ( $k !== '' && in_array( $v, LicenseStatus::CANONICAL_PLANS, true ) ) {
					$clean[ $k ] = $v;
				}
			}
		}

		return $clean;
	}

	public static function init_count(): int {
		return self::$init_count;
	}

	/**
	 * Reset cached Freemius SDK singleton state (restricted to CLI test runner).
	 *
	 * @throws \LogicException Outside CLI test execution.
	 */
	public static function reset_singleton_for_testing(): void {
		if ( ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'Freemius singleton reset is restricted to CLI test execution.' );
		}
		self::$initialized_sdk = null;
		self::$init_count      = 0;
	}

	private function resolve_sdk(): ?object {
		if ( $this->sdk !== null ) {
			return $this->sdk;
		}

		if ( self::$initialized_sdk !== null ) {
			return self::$initialized_sdk;
		}

		if ( ! defined( 'ADAB_FREEMIUS_PRODUCT_ID' ) || ! defined( 'ADAB_FREEMIUS_PUBLIC_KEY' ) ) {
			return null;
		}

		$product_id = (int) ADAB_FREEMIUS_PRODUCT_ID;
		$public_key = trim( (string) ADAB_FREEMIUS_PUBLIC_KEY );
		if ( $product_id <= 0 || $public_key === '' || strpos( $public_key, 'pk_' ) !== 0 ) {
			return null;
		}

		if ( ! function_exists( 'fs_dynamic_init' ) && defined( 'ADAB_PLUGIN_DIR' ) ) {
			$sdk_entry = ADAB_PLUGIN_DIR . 'vendor/freemius/start.php';
			if ( file_exists( $sdk_entry ) ) {
				require_once $sdk_entry;
			}
		}

		if ( ! function_exists( 'fs_dynamic_init' ) ) {
			return null;
		}

		global $adab_fs;
		if ( isset( $adab_fs ) && is_object( $adab_fs ) ) {
			self::$initialized_sdk = $adab_fs;
			return $adab_fs;
		}

		$sdk = fs_dynamic_init(
			array(
				'id'               => (string) $product_id,
				'slug'             => 'archondigital-autoblog',
				'type'             => 'plugin',
				'public_key'       => $public_key,
				'is_premium'       => false,
				'has_addons'       => false,
				'has_paid_plans'   => true,
				'is_org_compliant' => true,
				'menu'             => array(
					'slug' => 'archondigital-autoblog',
				),
			)
		);
		self::$init_count++;

		if ( is_object( $sdk ) ) {
			$adab_fs               = $sdk;
			self::$initialized_sdk = $sdk;
			return $sdk;
		}

		return null;
	}

	/**
	 * Convert a Freemius UTC datetime/ISO string or timestamp into strict 'Y-m-d H:i:s' UTC.
	 *
	 * @param mixed $value
	 */
	private static function normalize_freemius_utc( $value ): ?string {
		if ( $value === null || $value === '' ) {
			return null;
		}
		if ( is_int( $value ) ) {
			return $value > 0 ? gmdate( 'Y-m-d H:i:s', $value ) : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$raw = trim( $value );
		if ( $raw === '' ) {
			return null;
		}
		$strict = LicenseRepository::normalize_utc_string( $raw );
		if ( $strict !== null ) {
			return $strict;
		}

		try {
			$dt = new \DateTimeImmutable( $raw, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function unavailable_result( string $message ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function network_failure( string $message ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => LicenseStatus::ERROR_NETWORK,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function rejected_result(
		string $status,
		string $license_type,
		string $error_code,
		string $message,
		string $key_hint = ''
	): array {
		return array(
			'ok'           => false,
			'status'       => $status,
			'license_type' => $license_type,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'key_hint'     => $key_hint,
			'error_code'   => $error_code,
			'message'      => $message,
		);
	}
}
