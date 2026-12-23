<?php
/**
 * WooCommerce + License Manager for WooCommerce (Indonesia Channel — IDR)
 * License Provider Adapter (Stage 8B).
 *
 * Security & architectural boundaries:
 * - Official License Manager for WooCommerce REST API endpoints
 *   (`/wp-json/lmfwc/v2/licenses/activate/{key}`, `deactivate/{key}`,
 *   `validate/{key}`, `licenses/{key}`) require WooCommerce REST API
 *   `consumer_key` and `consumer_secret`.
 * - This plugin NEVER embeds, stores, or requests WooCommerce Consumer Keys/Secrets
 *   and NEVER fabricates unapproved custom bridge endpoints.
 * - Without an approved server-side Broker / client callable injected via DI,
 *   remote operations fail closed with `provider_unavailable`.
 * - Indonesia 30-day Trial issuance is NEVER performed on the local client clock;
 *   trial requests fail closed (`trial_not_eligible`) unless backed by a
 *   verified server-side trial authority response with exact 2592000s bounds.
 * - Maps WooCommerce `productId` explicitly via allowlist to canonical plan IDs
 *   (`free`, `trial_30d`, `pro_annual`, `pro_lifetime`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Providers;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderException;

defined( 'ABSPATH' ) || exit;

final class WooCommerceLicenseProvider implements LicenseProviderInterface {

	/**
	 * Official `lmfwc` (`Enums\LicenseStatus`) numeric codes.
	 */
	public const LMFWC_STATUS_SOLD      = 1;
	public const LMFWC_STATUS_DELIVERED = 2;
	public const LMFWC_STATUS_ACTIVE    = 3;
	public const LMFWC_STATUS_INACTIVE  = 4;
	public const LMFWC_STATUS_DISABLED  = 5;

	/** @var array<string,string> WooCommerce productId => canonical plan ID */
	private $product_plan_map;

	/** @var callable|null Approved server-side Broker / CLI test transport callable */
	private $broker_client;

	/** @var HttpTransport */
	private $http;

	/** @var callable */
	private $clock;

	/**
	 * @param array<string,string> $product_plan_map Explicit WooCommerce productId -> canonical plan ID allowlist.
	 * @param callable|null        $broker_client    Optional fn(string $op, array $payload, HttpTransport $http): array{status:int,body:string}|array.
	 * @param HttpTransport|null   $http             Bounded HTTPS transport (5..30s, redirection=0, sslverify=true).
	 * @param callable|null        $clock            Optional deterministic clock (CLI test context only).
	 */
	public function __construct(
		array $product_plan_map = array(),
		?callable $broker_client = null,
		?HttpTransport $http = null,
		?callable $clock = null
	) {
		if ( $clock !== null && ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'Custom license clocks are restricted to CLI test execution.' );
		}

		$this->product_plan_map = self::build_product_plan_map( $product_plan_map );
		$this->broker_client    = $broker_client;
		$this->http             = $http ?? new HttpTransport();
		$this->clock            = $clock ?? static function (): int {
			return time();
		};
	}

	public function id(): string {
		return LicenseStatus::PROVIDER_WOOCOMMERCE;
	}

	public function label(): string {
		return __( 'WooCommerce License Manager (Indonesia)', 'archondigital-autoblog' );
	}

	public function is_broker_configured(): bool {
		return $this->broker_client !== null;
	}

	/**
	 * Activate a WooCommerce license key via an approved server-side Broker bridge.
	 * Never fabricates local trials or embeds WC Consumer Keys/Secrets.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( array $payload ): array {
		$action = isset( $payload['action'] ) && is_string( $payload['action'] )
			? strtolower( trim( $payload['action'] ) )
			: '';
		$type   = isset( $payload['license_type'] ) && is_string( $payload['license_type'] )
			? strtolower( trim( $payload['license_type'] ) )
			: '';

		if ( ( $action === 'trial' || $type === LicenseStatus::TYPE_TRIAL ) && $this->broker_client === null ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
				__( 'Indonesia server-side 30-day trial verification endpoint is not configured; local trials are disabled.', 'archondigital-autoblog' )
			);
		}

		if ( $this->broker_client === null ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager requires an approved server-side Broker bridge. Consumer secrets are never stored in the plugin.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		if ( $action !== 'trial' && $type !== LicenseStatus::TYPE_TRIAL && $raw_key === '' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'License key is required for WooCommerce activation.', 'archondigital-autoblog' )
			);
		}

		return $this->dispatch_broker( 'activate', $payload, $raw_key );
	}

	/**
	 * Re-validate license status against `lmfwc/v2/licenses/validate/{key}` via broker.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( array $payload = array() ): array {
		if ( $this->broker_client === null ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager broker bridge is not configured.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		return $this->dispatch_broker( 'validate', $payload, $raw_key );
	}

	/**
	 * Deactivate site activation against `lmfwc/v2/licenses/deactivate/{key}` via broker.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( array $payload = array() ): array {
		if ( $this->broker_client === null ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager broker bridge is unavailable for deactivation.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		return $this->dispatch_broker( 'deactivate', $payload, $raw_key );
	}

	/**
	 * Query current license record against `lmfwc/v2/licenses/{key}` via broker.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function get_status( array $payload = array() ): array {
		if ( $this->broker_client === null ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager broker bridge is not configured.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		return $this->dispatch_broker( 'get_status', $payload, $raw_key );
	}

	/**
	 * Parse and validate an official License Manager for WooCommerce (`lmfwc/v2`)
	 * HTTP JSON response fail-closed into the LicenseProviderInterface contract.
	 *
	 * Official `lmfwc/v2` response contract references:
	 * - `success` (bool), `data` (array) on 200 OK
	 * - `/licenses/activate/{key}` & `/licenses/{key}`:
	 *   `id`, `orderId`, `productId`, `licenseKey`, `expiresAt`, `validFor`,
	 *   `status` (1=SOLD, 2=DELIVERED, 3=ACTIVE, 4=INACTIVE, 5=DISABLED),
	 *   `timesActivated`, `timesActivatedMax`, `activationData[]`
	 * - `/licenses/validate/{key}`:
	 *   `timesActivated`, `timesActivatedMax`, `remainingActivations`, `activationData[]`,
	 *   optional `productId`/`status`/`expiresAt`
	 * - `/licenses/deactivate/{key}`: `success: true, data: [...]`
	 *
	 * @return array<string,mixed>
	 */
	public function normalize_lmfwc_response(
		int $http_status,
		string $raw_body,
		string $raw_key = '',
		string $operation = 'activate'
	): array {
		$now_ts  = (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );
		$hint    = $raw_key !== '' ? LicenseRepository::mask_key_hint( $raw_key ) : '';

		if ( $http_status === 0 || ( $http_status >= 300 && $http_status < 400 ) ) {
			return $this->network_failure(
				__( 'Unexpected redirect or unreachable response from WooCommerce license authority.', 'archondigital-autoblog' )
			);
		}

		if ( $http_status === 401 || $http_status === 403 ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager authentication rejected by remote store or broker.', 'archondigital-autoblog' )
			);
		}

		if ( $http_status === 404 ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'License key was not found.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( $http_status >= 500 ) {
			return $this->unavailable_result(
				__( 'WooCommerce License Manager store is temporarily unavailable.', 'archondigital-autoblog' )
			);
		}

		if ( $http_status < 200 || $http_status >= 300 ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'License verification request was rejected.', 'archondigital-autoblog' ),
				$hint
			);
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'WooCommerce License Manager returned malformed JSON.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( empty( $decoded['success'] ) || ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'WooCommerce License Manager returned an unsuccessful or incomplete payload.', 'archondigital-autoblog' ),
				$hint
			);
		}

		$data = $decoded['data'];
		if ( $hint === '' && isset( $data['licenseKey'] ) && is_string( $data['licenseKey'] ) ) {
			$hint = LicenseRepository::mask_key_hint( $data['licenseKey'] );
		}

		if ( $operation === 'deactivate' ) {
			return array(
				'ok'            => true,
				'status'        => LicenseStatus::FREE,
				'license_type'  => LicenseStatus::TYPE_FREE,
				'provider'      => $this->id(),
				'plan'          => LicenseStatus::PLAN_FREE,
				'server_issued' => true,
				'expires_at'    => null,
				'key_hint'      => $hint,
				'error_code'    => LicenseStatus::ERROR_NONE,
				'message'       => __( 'WooCommerce license deactivated.', 'archondigital-autoblog' ),
			);
		}

		$wc_status = self::parse_lmfwc_status( $data['status'] ?? null );
		if ( $wc_status === self::LMFWC_STATUS_DISABLED ) {
			return $this->rejected_result(
				LicenseStatus::REVOKED,
				LicenseStatus::TYPE_ANNUAL,
				LicenseStatus::ERROR_REVOKED_LICENSE,
				__( 'WooCommerce license is disabled/revoked.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( $wc_status === self::LMFWC_STATUS_INACTIVE ) {
			return $this->rejected_result(
				LicenseStatus::SUSPENDED,
				LicenseStatus::TYPE_ANNUAL,
				LicenseStatus::ERROR_SUSPENDED_LICENSE,
				__( 'WooCommerce license is inactive or suspended.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( $wc_status === self::LMFWC_STATUS_SOLD ) {
			return $this->rejected_result(
				LicenseStatus::PENDING,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'WooCommerce license has not been activated yet.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( $wc_status !== self::LMFWC_STATUS_ACTIVE && $wc_status !== self::LMFWC_STATUS_DELIVERED ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'WooCommerce License Manager returned an unrecognized license status.', 'archondigital-autoblog' ),
				$hint
			);
		}

		// When validating, require active activation count (> 0) or non-deactivated activationData when reported.
		if ( $operation === 'validate' && isset( $data['timesActivated'] ) && (int) $data['timesActivated'] <= 0 ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'License has zero active site activations.', 'archondigital-autoblog' ),
				$hint
			);
		}

		$product_id     = isset( $data['productId'] ) ? trim( (string) $data['productId'] ) : '';
		$canonical_plan = $this->map_product( $product_id );
		if ( $canonical_plan === null ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'WooCommerce productId is not explicitly mapped to a canonical plan ID.', 'archondigital-autoblog' ),
				$hint
			);
		}

		$expires_str = self::normalize_wc_utc( $data['expiresAt'] ?? null );
		$expires_ts  = LicenseRepository::parse_utc_timestamp( $expires_str );

		if ( $canonical_plan === LicenseStatus::PLAN_TRIAL_30D ) {
			$server_issued    = isset( $data['server_issued'] ) && $data['server_issued'] === true;
			$trial_start_str  = self::normalize_wc_utc( $data['trialStartedAt'] ?? ( $data['trial_started_at'] ?? null ) );
			$trial_start_ts   = LicenseRepository::parse_utc_timestamp( $trial_start_str );

			if ( $expires_ts !== null && $expires_ts <= $now_ts ) {
				return array(
					'ok'               => false,
					'status'           => LicenseStatus::TRIAL_EXPIRED,
					'license_type'     => LicenseStatus::TYPE_TRIAL,
					'provider'         => $this->id(),
					'plan'             => LicenseStatus::PLAN_TRIAL_30D,
					'product_id'       => $product_id,
					'server_issued'    => $server_issued,
					'trial_started_at' => $trial_start_str,
					'expires_at'       => $expires_str,
					'key_hint'         => $hint,
					'error_code'       => LicenseStatus::ERROR_EXPIRED_LICENSE,
					'message'          => __( 'Indonesia 30-day trial has expired.', 'archondigital-autoblog' ),
				);
			}

			if (
				! $server_issued
				|| $trial_start_ts === null
				|| $expires_ts === null
				|| $trial_start_ts >= $expires_ts
				|| ( $expires_ts - $trial_start_ts ) !== EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS
			) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_TRIAL,
					LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
					__( 'Indonesia trial failed strict server-issued 30-day UTC verification.', 'archondigital-autoblog' ),
					$hint
				);
			}

			return array(
				'ok'               => true,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'provider'         => $this->id(),
				'plan'             => LicenseStatus::PLAN_TRIAL_30D,
				'product_id'       => $product_id,
				'entitlements'     => null,
				'server_issued'    => true,
				'trial_started_at' => $trial_start_str,
				'expires_at'       => $expires_str,
				'verified_at'      => $now_str,
				'key_hint'         => $hint,
				'error_code'       => LicenseStatus::ERROR_NONE,
				'message'          => __( 'Indonesia 30-day server-verified trial is active.', 'archondigital-autoblog' ),
			);
		}

		if ( $canonical_plan === LicenseStatus::PLAN_FREE ) {
			return array(
				'ok'            => $operation !== 'activate',
				'status'        => LicenseStatus::FREE,
				'license_type'  => LicenseStatus::TYPE_FREE,
				'provider'      => $this->id(),
				'plan'          => LicenseStatus::PLAN_FREE,
				'product_id'    => $product_id,
				'server_issued' => true,
				'expires_at'    => null,
				'verified_at'   => $now_str,
				'key_hint'      => $hint,
				'error_code'    => $operation === 'activate' ? LicenseStatus::ERROR_INVALID_LICENSE : LicenseStatus::ERROR_NONE,
				'message'       => __( 'Product maps to Free edition.', 'archondigital-autoblog' ),
			);
		}

		if ( $canonical_plan === LicenseStatus::PLAN_PRO_LIFETIME ) {
			if ( array_key_exists( 'expiresAt', $data ) && $data['expiresAt'] !== null && $data['expiresAt'] !== '' ) {
				if ( $expires_ts === null ) {
					return $this->rejected_result(
						LicenseStatus::UNKNOWN,
						LicenseStatus::TYPE_LIFETIME,
						LicenseStatus::ERROR_INVALID_RESPONSE,
						__( 'WooCommerce lifetime license returned an invalid expiration timestamp.', 'archondigital-autoblog' ),
						$hint
					);
				}
				if ( $expires_ts <= $now_ts ) {
					return array(
						'ok'           => false,
						'status'       => LicenseStatus::EXPIRED,
						'license_type' => LicenseStatus::TYPE_LIFETIME,
						'provider'     => $this->id(),
						'plan'         => $canonical_plan,
						'product_id'   => $product_id,
						'expires_at'   => $expires_str,
						'key_hint'     => $hint,
						'error_code'   => LicenseStatus::ERROR_EXPIRED_LICENSE,
						'message'      => __( 'WooCommerce license has expired.', 'archondigital-autoblog' ),
					);
				}
			}

			return array(
				'ok'            => true,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_LIFETIME,
				'provider'      => $this->id(),
				'plan'          => LicenseStatus::PLAN_PRO_LIFETIME,
				'product_id'    => $product_id,
				'entitlements'  => null,
				'server_issued' => true,
				'expires_at'    => null,
				'verified_at'   => $now_str,
				'key_hint'      => $hint,
				'error_code'    => LicenseStatus::ERROR_NONE,
				'message'       => __( 'WooCommerce Pro Lifetime license is active.', 'archondigital-autoblog' ),
			);
		}

		// PLAN_PRO_ANNUAL.
		if ( $expires_ts === null ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_ANNUAL,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'WooCommerce annual license is missing a valid UTC expiration timestamp.', 'archondigital-autoblog' ),
				$hint
			);
		}

		if ( $expires_ts <= $now_ts ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::EXPIRED,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
				'product_id'   => $product_id,
				'expires_at'   => $expires_str,
				'key_hint'     => $hint,
				'error_code'   => LicenseStatus::ERROR_EXPIRED_LICENSE,
				'message'      => __( 'WooCommerce annual license has expired.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'            => true,
			'status'        => LicenseStatus::ACTIVE,
			'license_type'  => LicenseStatus::TYPE_ANNUAL,
			'provider'      => $this->id(),
			'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'    => $product_id,
			'entitlements'  => null,
			'server_issued' => true,
			'expires_at'    => $expires_str,
			'verified_at'   => $now_str,
			'key_hint'      => $hint,
			'error_code'    => LicenseStatus::ERROR_NONE,
			'message'       => __( 'WooCommerce Pro Annual license is active.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Explicit WooCommerce productId -> canonical plan ID lookup.
	 */
	public function map_product( string $product_id ): ?string {
		$key = trim( $product_id );
		if ( $key === '' ) {
			return null;
		}
		return $this->product_plan_map[ $key ] ?? null;
	}

	/**
	 * @return array<string,string>
	 */
	public function product_plan_map(): array {
		return $this->product_plan_map;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	private function dispatch_broker( string $operation, array $payload, string $raw_key ): array {
		try {
			$broker_resp = call_user_func( $this->broker_client, $operation, $payload, $this->http );
		} catch ( ProviderException $e ) {
			return $this->network_failure(
				__( 'Network error communicating with WooCommerce license broker.', 'archondigital-autoblog' )
			);
		} catch ( \Throwable $e ) {
			return $this->unavailable_result(
				__( 'WooCommerce license broker raised an unexpected error.', 'archondigital-autoblog' )
			);
		}

		if ( ! is_array( $broker_resp ) ) {
			return $this->rejected_result(
				LicenseStatus::UNKNOWN,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'Invalid response returned by WooCommerce license broker.', 'archondigital-autoblog' )
			);
		}

		if ( isset( $broker_resp['status'] ) && is_int( $broker_resp['status'] ) && array_key_exists( 'body', $broker_resp ) && is_string( $broker_resp['body'] ) ) {
			return $this->normalize_lmfwc_response( $broker_resp['status'], $broker_resp['body'], $raw_key, $operation );
		}

		return $this->rejected_result(
			LicenseStatus::UNKNOWN,
			LicenseStatus::TYPE_UNKNOWN,
			LicenseStatus::ERROR_INVALID_RESPONSE,
			__( 'WooCommerce broker response must provide HTTP status and raw body.', 'archondigital-autoblog' )
		);
	}

	/**
	 * @param array<string,string> $override
	 * @return array<string,string>
	 */
	private static function build_product_plan_map( array $override ): array {
		$configured = array();

		if ( defined( 'ADAB_WC_PRODUCT_PLAN_MAP' ) && is_array( ADAB_WC_PRODUCT_PLAN_MAP ) ) {
			$configured = ADAB_WC_PRODUCT_PLAN_MAP;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'adab_woocommerce_product_plan_map', $configured );
			if ( is_array( $filtered ) ) {
				$configured = $filtered;
			}
		}

		$clean = array();
		foreach ( array( $configured, $override ) as $source ) {
			foreach ( $source as $product_id => $canonical ) {
				if ( ! is_string( $product_id ) && ! is_int( $product_id ) ) {
					continue;
				}
				if ( ! is_string( $canonical ) ) {
					continue;
				}
				$k = trim( (string) $product_id );
				$v = strtolower( trim( $canonical ) );
				if ( $k !== '' && in_array( $v, LicenseStatus::CANONICAL_PLANS, true ) ) {
					$clean[ $k ] = $v;
				}
			}
		}

		return $clean;
	}

	/**
	 * @param mixed $raw_status
	 */
	private static function parse_lmfwc_status( $raw_status ): int {
		if ( is_int( $raw_status ) ) {
			return $raw_status;
		}
		if ( is_string( $raw_status ) ) {
			$clean = strtolower( trim( $raw_status ) );
			if ( is_numeric( $clean ) ) {
				return (int) $clean;
			}
			switch ( $clean ) {
				case 'sold':
					return self::LMFWC_STATUS_SOLD;
				case 'delivered':
					return self::LMFWC_STATUS_DELIVERED;
				case 'active':
					return self::LMFWC_STATUS_ACTIVE;
				case 'inactive':
					return self::LMFWC_STATUS_INACTIVE;
				case 'disabled':
					return self::LMFWC_STATUS_DISABLED;
			}
		}
		return 0;
	}

	/**
	 * @param mixed $value
	 */
	private static function normalize_wc_utc( $value ): ?string {
		if ( $value === null || $value === '' ) {
			return null;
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
