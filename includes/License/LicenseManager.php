<?php
/**
 * Central License Manager (Stage 8A).
 *
 * Coordinates registered LicenseProviderInterface adapters, validates and
 * normalizes provider responses, separates transport/network failures from
 * license state rejections, prevents client-clock trial issuance, and persists
 * non-secret license metadata through LicenseRepository.
 *
 * Out of scope for Stage 8A (deferred to later stages):
 * - Full Freemius SDK & webhooks
 * - ArchonDigital License Server HTTP API & key issuance
 * - Payment checkout / WooCommerce / FluentCart / Midtrans
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\Logging\Logger;

defined( 'ABSPATH' ) || exit;

final class LicenseManager {

	/** @var LicenseRepository */
	private $repository;

	/** @var EntitlementResolver */
	private $resolver;

	/** @var array<string,LicenseProviderInterface> */
	private $providers = array();

	/** @var callable */
	private $clock;

	/**
	 * @param LicenseProviderInterface[] $providers
	 */
	public function __construct(
		?LicenseRepository $repository = null,
		array $providers = array(),
		?EntitlementResolver $resolver = null,
		?callable $clock = null
	) {
		$this->repository = $repository ?? new LicenseRepository();
		$this->clock      = $clock ?? static function (): int {
			return time();
		};
		$this->resolver   = $resolver ?? EntitlementResolver::from_repository( $this->repository, $this->clock );

		foreach ( $providers as $provider ) {
			if ( $provider instanceof LicenseProviderInterface ) {
				$this->register_provider( $provider );
			}
		}
	}

	public function register_provider( LicenseProviderInterface $provider ): void {
		$id = strtolower( trim( $provider->id() ) );
		if ( $id !== '' && $id !== LicenseStatus::PROVIDER_NONE ) {
			$this->providers[ $id ] = $provider;
		}
	}

	public function get_provider( string $provider_id ): ?LicenseProviderInterface {
		$id = strtolower( trim( $provider_id ) );
		return $this->providers[ $id ] ?? null;
	}

	/**
	 * @return array<string,LicenseProviderInterface>
	 */
	public function providers(): array {
		return $this->providers;
	}

	/**
	 * Current persisted state (without raw keys or secrets).
	 *
	 * @return array<string,mixed>
	 */
	public function current_state(): array {
		return $this->repository->get();
	}

	/**
	 * Current resolved entitlement decision.
	 *
	 * @return array<string,mixed>
	 */
	public function resolve_entitlements( ?int $now_utc_override = null ): array {
		return $this->resolver->resolve( $now_utc_override );
	}

	/**
	 * Activate a license or server-issued trial via a registered provider.
	 * Never elevates privileges when provider is unavailable, throws, returns
	 * network failure, or returns an invalid/unverified response.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( string $provider_id, array $payload = array() ): array {
		$provider = $this->get_provider( $provider_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $provider_id );
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? $payload['license_key']
			: '';

		try {
			$response = $provider->activate( $payload );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'License provider activation threw an exception.',
				array(
					'provider'   => $provider->id(),
					'error_code' => $e->getCode(),
				)
			);
			return $this->network_or_unavailable_failure(
				$provider->id(),
				LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				__( 'License provider is currently unavailable.', 'archondigital-autoblog' )
			);
		}

		return $this->process_provider_outcome( $provider, 'activate', $response, $raw_key );
	}

	/**
	 * Validate existing stored license against its provider (or specified provider).
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( ?string $provider_id = null, array $payload = array() ): array {
		$current     = $this->repository->get();
		$target_id   = $provider_id !== null && trim( $provider_id ) !== ''
			? strtolower( trim( $provider_id ) )
			: (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$provider    = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? $payload['license_key']
			: '';

		try {
			$response = $provider->validate( $payload );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'License provider validation threw an exception.',
				array(
					'provider'   => $provider->id(),
					'error_code' => $e->getCode(),
				)
			);
			return $this->network_or_unavailable_failure(
				$provider->id(),
				LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				__( 'License provider validation is unavailable.', 'archondigital-autoblog' )
			);
		}

		return $this->process_provider_outcome( $provider, 'validate', $response, $raw_key );
	}

	/**
	 * Deactivate the active license cleanly and fall back to Free.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( ?string $provider_id = null, array $payload = array() ): array {
		$current   = $this->repository->get();
		$target_id = $provider_id !== null && trim( $provider_id ) !== ''
			? strtolower( trim( $provider_id ) )
			: (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$provider  = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		try {
			$response = $provider->deactivate( $payload );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'License provider deactivation threw an exception.',
				array(
					'provider'   => $provider->id(),
					'error_code' => $e->getCode(),
				)
			);
			return $this->network_or_unavailable_failure(
				$provider->id(),
				LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				__( 'License provider deactivation is unavailable.', 'archondigital-autoblog' )
			);
		}

		if ( ! is_array( $response ) || ! array_key_exists( 'ok', $response ) || ! is_bool( $response['ok'] ) ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		if ( ! $response['ok'] ) {
			$err_code = LicenseStatus::normalize_error_code( isset( $response['error_code'] ) && is_string( $response['error_code'] ) ? $response['error_code'] : LicenseStatus::ERROR_NETWORK );
			if ( $err_code === LicenseStatus::ERROR_NONE ) {
				$err_code = LicenseStatus::ERROR_INVALID_RESPONSE;
			}
			return $this->network_or_unavailable_failure(
				$provider->id(),
				$err_code,
				isset( $response['message'] ) && is_string( $response['message'] ) && $response['message'] !== ''
					? $response['message']
					: __( 'License deactivation failed.', 'archondigital-autoblog' )
			);
		}

		$free_state = LicenseRepository::default_state();
		$free_state['last_check_at'] = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
		$saved = $this->repository->save( $free_state );

		return array(
			'ok'          => true,
			'status'      => $saved['status'],
			'error_code'  => LicenseStatus::ERROR_NONE,
			'message'     => __( 'License deactivated. Plugin reverted to Free edition.', 'archondigital-autoblog' ),
			'state'       => $saved,
			'entitlement' => $this->resolver->resolve(),
		);
	}

	/**
	 * Fetch and persist normalized status from provider without elevating on error.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function refresh_status( ?string $provider_id = null, array $payload = array() ): array {
		$current   = $this->repository->get();
		$target_id = $provider_id !== null && trim( $provider_id ) !== ''
			? strtolower( trim( $provider_id ) )
			: (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$provider  = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		try {
			$response = $provider->get_status( $payload );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'License provider get_status threw an exception.',
				array(
					'provider'   => $provider->id(),
					'error_code' => $e->getCode(),
				)
			);
			return $this->network_or_unavailable_failure(
				$provider->id(),
				LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				__( 'License status check is currently unavailable.', 'archondigital-autoblog' )
			);
		}

		return $this->process_provider_outcome( $provider, 'get_status', $response, '' );
	}

	/**
	 * Validate, normalize, and persist provider outcome safely (fail-closed).
	 *
	 * @param mixed $response
	 * @return array<string,mixed>
	 */
	private function process_provider_outcome(
		LicenseProviderInterface $provider,
		string $operation,
		$response,
		string $raw_key
	): array {
		if ( ! is_array( $response ) || ! array_key_exists( 'ok', $response ) || ! is_bool( $response['ok'] ) ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		$now_ts  = (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );

		if ( ! array_key_exists( 'status', $response ) || ! is_string( $response['status'] ) ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		$status       = LicenseStatus::normalize_status( $response['status'] );
		$license_type = LicenseStatus::normalize_type( isset( $response['license_type'] ) && is_string( $response['license_type'] ) ? $response['license_type'] : LicenseStatus::TYPE_UNKNOWN );
		$error_code   = LicenseStatus::normalize_error_code( isset( $response['error_code'] ) && is_string( $response['error_code'] ) ? $response['error_code'] : '' );
		$message      = isset( $response['message'] ) && is_string( $response['message'] ) ? $response['message'] : '';

		// Transport / provider outage failures: NEVER fabricate or promote entitlements.
		if ( ! $response['ok'] && in_array( $error_code, array( LicenseStatus::ERROR_NETWORK, LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, LicenseStatus::ERROR_INVALID_RESPONSE ), true ) ) {
			$current                  = $this->repository->get();
			$current['last_check_at'] = $now_str;
			$current['last_error_code'] = $error_code;
			$this->repository->save( $current );

			Logger::warning(
				'license',
				'License check failed due to transport or provider error.',
				array(
					'provider'   => $provider->id(),
					'operation'  => $operation,
					'error_code' => $error_code,
				)
			);

			return array(
				'ok'          => false,
				'status'      => $current['status'],
				'error_code'  => $error_code,
				'message'     => $message !== '' ? $message : __( 'Unable to reach license authority.', 'archondigital-autoblog' ),
				'state'       => $current,
				'entitlement' => $this->resolver->resolve( $now_ts ),
			);
		}

		// Explicit license rejections (invalid, expired, revoked, suspended, trial ineligible).
		if ( ! $response['ok'] ) {
			$rejected_status = $status !== LicenseStatus::UNKNOWN
				? $status
				: $this->status_from_error_code( $error_code );
			if ( $error_code === LicenseStatus::ERROR_NONE ) {
				$error_code = $this->error_code_from_status( $rejected_status );
			}

			$prev    = $this->repository->get();
			$updated = array(
				'provider'         => $provider->id(),
				'status'           => $rejected_status,
				'license_type'     => $license_type !== LicenseStatus::TYPE_UNKNOWN ? $license_type : (string) ( $prev['license_type'] ?? LicenseStatus::TYPE_FREE ),
				'plan'             => isset( $response['plan'] ) && is_string( $response['plan'] ) ? $response['plan'] : 'free',
				'product_id'       => isset( $response['product_id'] ) && is_string( $response['product_id'] ) ? $response['product_id'] : '',
				'entitlements'     => array(),
				'server_issued'    => false,
				'trial_started_at' => $prev['trial_started_at'] ?? null,
				'expires_at'       => LicenseRepository::normalize_utc_string( $response['expires_at'] ?? ( $prev['expires_at'] ?? null ) ),
				'verified_at'      => $prev['verified_at'] ?? null,
				'last_check_at'    => $now_str,
				'last_error_code'  => $error_code,
				'key_hint'         => isset( $response['key_hint'] ) && is_string( $response['key_hint'] ) ? $response['key_hint'] : ( $raw_key !== '' ? LicenseRepository::mask_key_hint( $raw_key ) : (string) ( $prev['key_hint'] ?? '' ) ),
				'key_fingerprint'  => isset( $response['key_fingerprint'] ) && is_string( $response['key_fingerprint'] ) ? $response['key_fingerprint'] : ( $raw_key !== '' ? LicenseRepository::fingerprint_key( $raw_key ) : (string) ( $prev['key_fingerprint'] ?? '' ) ),
			);
			$saved = $this->repository->save( $updated );

			Logger::info(
				'license',
				'License check returned non-entitling status.',
				array(
					'provider'   => $provider->id(),
					'operation'  => $operation,
					'status'     => $saved['status'],
					'error_code' => $error_code,
				)
			);

			return array(
				'ok'          => false,
				'status'      => $saved['status'],
				'error_code'  => $error_code,
				'message'     => $message !== '' ? $message : __( 'License is not active.', 'archondigital-autoblog' ),
				'state'       => $saved,
				'entitlement' => $this->resolver->resolve( $now_ts ),
			);
		}

		// Provider claims ok === true: strictly validate before saving!
		if ( ! LicenseStatus::is_entitling_status( $status ) && $status !== LicenseStatus::FREE ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		$candidate_state = array(
			'provider'         => $provider->id(),
			'status'           => $status,
			'license_type'     => $license_type,
			'plan'             => isset( $response['plan'] ) && is_string( $response['plan'] ) ? $response['plan'] : 'free',
			'product_id'       => isset( $response['product_id'] ) && is_string( $response['product_id'] ) ? $response['product_id'] : '',
			'entitlements'     => $response['entitlements'] ?? array(),
			'server_issued'    => ! empty( $response['server_issued'] ),
			'trial_started_at' => $response['issued_at'] ?? null,
			'expires_at'       => $response['expires_at'] ?? null,
			'verified_at'      => $response['verified_at'] ?? $now_str,
			'last_check_at'    => $now_str,
			'last_error_code'  => LicenseStatus::ERROR_NONE,
			'key_hint'         => isset( $response['key_hint'] ) && is_string( $response['key_hint'] ) ? $response['key_hint'] : ( $raw_key !== '' ? LicenseRepository::mask_key_hint( $raw_key ) : '' ),
			'key_fingerprint'  => isset( $response['key_fingerprint'] ) && is_string( $response['key_fingerprint'] ) ? $response['key_fingerprint'] : ( $raw_key !== '' ? LicenseRepository::fingerprint_key( $raw_key ) : '' ),
		);

		// Validate candidate against EntitlementResolver BEFORE persisting if status claims Premium!
		if ( LicenseStatus::is_entitling_status( $status ) ) {
			$evaluated = $this->resolver->evaluate_state( $candidate_state, $now_ts );
			if ( ! $evaluated['is_premium'] ) {
				Logger::warning(
					'license',
					'Provider claimed active license/trial but failed strict entitlement validation.',
					array(
						'provider' => $provider->id(),
						'reason'   => $evaluated['reason'],
					)
				);
				return $this->invalid_response_failure( $provider->id(), $evaluated['reason'] );
			}
		}

		$saved       = $this->repository->save( $candidate_state );
		$entitlement = $this->resolver->resolve( $now_ts );

		Logger::info(
			'license',
			'License state updated safely.',
			array(
				'provider'     => $provider->id(),
				'operation'    => $operation,
				'status'       => $saved['status'],
				'license_type' => $saved['license_type'],
				'edition'      => $entitlement['edition'],
			)
		);

		return array(
			'ok'          => true,
			'status'      => $saved['status'],
			'error_code'  => LicenseStatus::ERROR_NONE,
			'message'     => $message !== '' ? $message : __( 'License verified.', 'archondigital-autoblog' ),
			'state'       => $saved,
			'entitlement' => $entitlement,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function provider_unavailable_result( string $provider_id ): array {
		return $this->network_or_unavailable_failure(
			$provider_id,
			LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
			__( 'No active license provider is configured or available.', 'archondigital-autoblog' )
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function network_or_unavailable_failure( string $provider_id, string $error_code, string $message ): array {
		$current = $this->repository->get();
		return array(
			'ok'          => false,
			'status'      => $current['status'],
			'error_code'  => $error_code,
			'message'     => $message,
			'state'       => $current,
			'entitlement' => $this->resolver->resolve(),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function invalid_response_failure( string $provider_id, string $reason = '' ): array {
		$current                    = $this->repository->get();
		$current['last_check_at']   = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
		$current['last_error_code'] = LicenseStatus::ERROR_INVALID_RESPONSE;
		$this->repository->save( $current );

		return array(
			'ok'          => false,
			'status'      => $current['status'],
			'error_code'  => LicenseStatus::ERROR_INVALID_RESPONSE,
			'reason'      => $reason,
			'message'     => __( 'Provider returned an invalid or unverified license response.', 'archondigital-autoblog' ),
			'state'       => $current,
			'entitlement' => $this->resolver->resolve(),
		);
	}

	private function status_from_error_code( string $error_code ): string {
		switch ( $error_code ) {
			case LicenseStatus::ERROR_EXPIRED_LICENSE:
				return LicenseStatus::EXPIRED;
			case LicenseStatus::ERROR_REVOKED_LICENSE:
				return LicenseStatus::REVOKED;
			case LicenseStatus::ERROR_SUSPENDED_LICENSE:
				return LicenseStatus::SUSPENDED;
			case LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE:
				return LicenseStatus::FREE;
			case LicenseStatus::ERROR_INVALID_LICENSE:
				return LicenseStatus::FREE;
			default:
				return LicenseStatus::UNKNOWN;
		}
	}

	private function error_code_from_status( string $status ): string {
		switch ( $status ) {
			case LicenseStatus::EXPIRED:
			case LicenseStatus::TRIAL_EXPIRED:
				return LicenseStatus::ERROR_EXPIRED_LICENSE;
			case LicenseStatus::REVOKED:
				return LicenseStatus::ERROR_REVOKED_LICENSE;
			case LicenseStatus::SUSPENDED:
				return LicenseStatus::ERROR_SUSPENDED_LICENSE;
			default:
				return LicenseStatus::ERROR_INVALID_LICENSE;
		}
	}
}
