<?php
/**
 * Central License Manager (Stage 8 Tahap 1).
 *
 * Coordinates registered LicenseProviderInterface adapters (`freemius` and
 * `archondigital`), validates and normalizes provider responses, separates
 * transport/network failures from license state rejections, encrypts
 * instance tokens strictly via SecretManager (`ADAB_MASTER_KEY`), verifies
 * Ed25519 attestations via EntitlementResolver, enforces legacy WooCommerce
 * transition isolation, and handles atomic provider switching and
 * `deactivated` / `deactivation_pending` states cleanly.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\SecretManager;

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

	/** @var SecretManager */
	private $secrets;

	/** @var string|null */
	private $site_url_override;

	/**
	 * @param LicenseProviderInterface[] $providers
	 */
	public function __construct(
		?LicenseRepository $repository = null,
		array $providers = array(),
		?EntitlementResolver $resolver = null,
		?callable $clock = null,
		?SecretManager $secrets = null,
		?string $site_url_override = null
	) {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		if ( ( $clock !== null || $site_url_override !== null ) && ! $is_test_ctx ) {
			throw new \LogicException( 'Custom license clocks and site URL overrides are restricted to CLI test execution.' );
		}

		$this->repository        = $repository ?? new LicenseRepository();
		$this->secrets           = $secrets ?? SecretManager::from_config();
		$this->site_url_override = $is_test_ctx ? $site_url_override : null;
		$this->clock             = $clock ?? static function (): int {
			return time();
		};
		$this->resolver          = $resolver ?? (
			( $clock !== null || $this->site_url_override !== null )
				? EntitlementResolver::for_testing_with_repository( $this->repository, $this->clock, null, $this->site_url_override )
				: EntitlementResolver::from_repository( $this->repository )
		);

		foreach ( $providers as $provider ) {
			if ( $provider instanceof LicenseProviderInterface ) {
				$this->register_provider( $provider );
			}
		}
	}

	/**
	 * Build production LicenseManager with active global (`freemius`) and
	 * Indonesia (`archondigital`) provider adapters registered.
	 */
	public static function create_default(
		?LicenseRepository $repository = null,
		?SecretManager $secrets = null
	): self {
		$repo = $repository ?? new LicenseRepository();
		return new self(
			$repo,
			array(
				new FreemiusLicenseProvider(),
				new ArchonDigitalLicenseProvider(),
			),
			null,
			null,
			$secrets
		);
	}

	public function register_provider( LicenseProviderInterface $provider ): void {
		$id = strtolower( trim( $provider->id() ) );
		if ( $id !== '' && $id !== LicenseStatus::PROVIDER_NONE ) {
			$this->providers[ $id ] = $provider;
		}
	}

	public function get_provider( string $provider_id ): ?LicenseProviderInterface {
		$id = LicenseStatus::migrate_legacy_provider( $provider_id );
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
	public function resolve_entitlements(): array {
		return $this->resolver->resolve();
	}

	/**
	 * Whether the currently persisted provider record must be protected against being
	 * overwritten by Freemius Free, invalid, expired, revoked, or unverified states.
	 *
	 * Protects active, trial, grace, `deactivation_pending`, retry/lifecycle states,
	 * any state holding an encrypted site-bound instance token, and legacy WooCommerce records.
	 */
	public function is_previous_provider_protected(): bool {
		$prev          = $this->repository->get();
		$prev_provider = LicenseStatus::migrate_legacy_provider( (string) ( $prev['provider'] ?? LicenseStatus::PROVIDER_NONE ) );
		$prev_status   = LicenseStatus::normalize_status( (string) ( $prev['status'] ?? LicenseStatus::FREE ) );

		if ( $prev_provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			return true;
		}

		if ( $prev_provider === LicenseStatus::PROVIDER_NONE || $prev_provider === LicenseStatus::PROVIDER_FREEMIUS ) {
			return false;
		}

		return $prev_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL
			|| LicenseStatus::is_entitling_status( $prev_status )
			|| $prev_status === LicenseStatus::DEACTIVATION_PENDING
			|| $this->has_pending_token_for_state( $prev );
	}

	/**
	 * Whether ADAB_MASTER_KEY encryption is currently available.
	 */
	public function secrets_available(): bool {
		return $this->secrets->is_available();
	}

	/**
	 * Honest runtime check whether scheduled background validation can actually execute
	 * with stored encrypted instance credentials (or active Freemius SDK).
	 */
	public function is_background_validation_active(): bool {
		$state    = $this->repository->get();
		$provider = (string) ( $state['provider'] ?? LicenseStatus::PROVIDER_NONE );

		if ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			return $this->secrets->is_available()
				&& $this->repository->has_encrypted_instance_token( $this->current_site_hash() );
		}

		if ( $provider === LicenseStatus::PROVIDER_FREEMIUS ) {
			$adapter = $this->get_provider( LicenseStatus::PROVIDER_FREEMIUS );
			return $adapter instanceof FreemiusLicenseProvider && $adapter->is_ready();
		}

		return false;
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
	 * Atomically switch active license provider following safety order:
	 * 1. Verify target provider activation response + EntitlementResolver validation.
	 * 2. Deactivate previously active registered provider (if different & currently entitling).
	 * 3. Persist normalized new provider state (+ encrypted instance_token) and preserve
	 *    non-secret legacy WooCommerce summary if transitioning off legacy WooCommerce.
	 * 4. Resolve entitlements via EntitlementResolver (single source of truth).
	 *
	 * Failures never grant unverified Premium, never leave two providers active,
	 * and never delete legacy WooCommerce state before a verified target succeeds.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function switch_provider( string $target_provider_id, array $payload = array() ): array {
		$target_id = LicenseStatus::migrate_legacy_provider( $target_provider_id );
		$target    = $this->get_provider( $target_id );
		if ( $target === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		$prev_state    = $this->repository->get();
		$prev_provider = LicenseStatus::migrate_legacy_provider( (string) ( $prev_state['provider'] ?? LicenseStatus::PROVIDER_NONE ) );
		$prev_status   = LicenseStatus::normalize_status( (string) ( $prev_state['status'] ?? LicenseStatus::FREE ) );
		$raw_key       = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? $payload['license_key']
			: '';

		// Same provider, no active/pending previous provider, or legacy WooCommerce (unregistered)
		// -> standard activation path, which preserves legacy WooCommerce on failure and records
		// non-secret legacy summary only after verified target activation succeeds.
		$has_pending_cleanup = $prev_status === LicenseStatus::DEACTIVATION_PENDING
			|| ( $prev_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL && $this->has_pending_token_for_state( $prev_state ) );

		if (
			$prev_provider === LicenseStatus::PROVIDER_NONE
			|| $prev_provider === LicenseStatus::PROVIDER_WOOCOMMERCE
			|| $prev_provider === $target_id
			|| ( ! LicenseStatus::is_entitling_status( $prev_status ) && ! $has_pending_cleanup )
		) {
			return $this->activate( $target_id, $payload );
		}

		// Step 1: Verify target provider BEFORE touching previous active state.
		try {
			$response = $target->activate( $payload );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'Target provider verification threw during provider switch.',
				array(
					'provider'   => $target->id(),
					'error_code' => $e->getCode(),
				)
			);
			return $this->network_or_unavailable_failure(
				$target->id(),
				LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				__( 'Target license provider is currently unavailable; existing license state preserved.', 'archondigital-autoblog' )
			);
		}

		if ( ! is_array( $response ) || ! array_key_exists( 'ok', $response ) || ! is_bool( $response['ok'] ) || ! array_key_exists( 'status', $response ) || ! is_string( $response['status'] ) ) {
			return $this->switch_failure_preserve_prev(
				$target->id(),
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'Target provider returned an invalid or unverified license response.', 'archondigital-autoblog' )
			);
		}

		if ( ! $response['ok'] ) {
			$err_code = LicenseStatus::normalize_error_code( isset( $response['error_code'] ) && is_string( $response['error_code'] ) ? $response['error_code'] : LicenseStatus::ERROR_INVALID_LICENSE );
			if ( $err_code === LicenseStatus::ERROR_NONE ) {
				$err_code = LicenseStatus::ERROR_INVALID_RESPONSE;
			}
			$msg = isset( $response['message'] ) && is_string( $response['message'] ) && $response['message'] !== ''
				? $response['message']
				: __( 'Target license verification failed.', 'archondigital-autoblog' );
			return $this->switch_failure_preserve_prev( $target->id(), $err_code, $msg );
		}

		$now_ts  = (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );
		$status  = LicenseStatus::normalize_status( $response['status'] );

		if ( ! LicenseStatus::is_entitling_status( $status ) ) {
			return $this->switch_failure_preserve_prev(
				$target->id(),
				LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				__( 'Target provider did not verify an active license.', 'archondigital-autoblog' )
			);
		}

		$candidate_state = $this->build_candidate_state( $target, $response, $raw_key, $now_str, $prev_state );
		$evaluated       = $this->resolver->evaluate_state( $candidate_state, $now_ts );
		if ( ! $evaluated['is_premium'] ) {
			Logger::warning(
				'license',
				'Target provider claimed active status during switch but failed strict entitlement validation.',
				array(
					'provider' => $target->id(),
					'reason'   => $evaluated['reason'],
				)
			);
			return $this->switch_failure_preserve_prev(
				$target->id(),
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'Target license failed strict entitlement validation.', 'archondigital-autoblog' )
			);
		}

		// Step 2: Deactivate previous registered provider cleanly.
		$prev_obj = $this->get_provider( $prev_provider );
		if ( $prev_obj !== null ) {
			$deact_payload = array(
				'reason'        => 'provider_switch',
				'activation_id' => (string) ( $prev_state['activation_id'] ?? '' ),
				'site_hash'     => $this->current_site_hash(),
			);
			$prev_token    = null;
			if ( $prev_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
				$prev_hash = ( ! empty( $prev_state['site_hash'] ) && is_string( $prev_state['site_hash'] ) )
					? $prev_state['site_hash']
					: $this->current_site_hash();
				$has_enc   = $this->repository->has_encrypted_instance_token( $prev_hash )
					|| ( $prev_hash !== $this->current_site_hash() && $this->repository->has_encrypted_instance_token( $this->current_site_hash() ) );
				$prev_token = $this->repository->get_instance_token( $prev_hash, $this->secrets );
				if ( ( ! is_string( $prev_token ) || $prev_token === '' ) && $prev_hash !== $this->current_site_hash() ) {
					$prev_token = $this->repository->get_instance_token( $this->current_site_hash(), $this->secrets );
				}
				if ( $has_enc && ( ! is_string( $prev_token ) || $prev_token === '' ) ) {
					return $this->switch_failure_preserve_prev(
						$prev_provider,
						LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE,
						__( 'Cannot decrypt previous ArchonDigital instance token to release server activation. Provider switch aborted.', 'archondigital-autoblog' )
					);
				}
				if ( is_string( $prev_token ) && $prev_token !== '' ) {
					$deact_payload['instance_token'] = $prev_token;
				}
				$deact_payload['site_hash'] = $prev_hash;
			}

			try {
				$prev_deact = $prev_obj->deactivate( $deact_payload );
			} catch ( \Throwable $e ) {
				Logger::warning(
					'license',
					'Previous provider deactivation threw during provider switch.',
					array(
						'previous_provider' => $prev_provider,
						'target_provider'   => $target->id(),
						'error_code'        => $e->getCode(),
					)
				);
				return $this->switch_failure_preserve_prev(
					$prev_provider,
					LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
					__( 'Could not deactivate the previous license provider. Provider switch aborted to prevent dual active licenses.', 'archondigital-autoblog' )
				);
			} finally {
				if ( is_string( $prev_token ) && $prev_token !== '' && function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $prev_token );
				}
				if ( isset( $deact_payload['instance_token'] ) && is_string( $deact_payload['instance_token'] ) && function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $deact_payload['instance_token'] );
				}
			}

			if ( ! is_array( $prev_deact ) || empty( $prev_deact['ok'] ) ) {
				$deact_err = is_array( $prev_deact ) && isset( $prev_deact['error_code'] ) && is_string( $prev_deact['error_code'] )
					? LicenseStatus::normalize_error_code( $prev_deact['error_code'] )
					: LicenseStatus::ERROR_PROVIDER_UNAVAILABLE;
				if ( $deact_err === LicenseStatus::ERROR_NONE ) {
					$deact_err = LicenseStatus::ERROR_PROVIDER_UNAVAILABLE;
				}
				return $this->switch_failure_preserve_prev(
					$prev_provider,
					$deact_err,
					__( 'Failed to deactivate the previous license provider cleanly. Provider switch aborted.', 'archondigital-autoblog' )
				);
			}

			$this->repository->clear_instance_token();
		}

		// Step 3 & 4: Persist encrypted instance token (if applicable), normalized state & resolve entitlements.
		$token_warning = $this->persist_instance_token_from_response( $target->id(), $candidate_state, $response );
		$saved         = $this->repository->save( $candidate_state );
		$entitlement   = $this->resolver->resolve();

		Logger::info(
			'license',
			'License provider switched cleanly.',
			array(
				'previous_provider' => $prev_provider,
				'provider'          => $saved['provider'],
				'status'            => $saved['status'],
				'plan'              => $saved['plan'],
				'edition'           => $entitlement['edition'],
			)
		);

		$msg = isset( $response['message'] ) && is_string( $response['message'] ) && $response['message'] !== ''
			? $response['message']
			: __( 'License provider switched and verified.', 'archondigital-autoblog' );
		if ( $token_warning ) {
			$msg .= ' ' . __( 'Warning: ADAB_MASTER_KEY is unavailable, so encrypted instance credentials were not stored and background validation is inactive.', 'archondigital-autoblog' );
		}

		return array(
			'ok'                           => true,
			'status'                       => $saved['status'],
			'error_code'                   => LicenseStatus::ERROR_NONE,
			'warning_code'                 => $token_warning ? LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE : LicenseStatus::ERROR_NONE,
			'token_storage_warning'        => $token_warning,
			'background_validation_active' => $this->is_background_validation_active(),
			'message'                      => $msg,
			'state'                        => $saved,
			'entitlement'                  => $entitlement,
		);
	}

	/**
	 * Validate existing stored license against its provider (or specified provider).
	 * Automatically retries pending deactivation if state is `deactivation_pending`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( ?string $provider_id = null, array $payload = array() ): array {
		$current   = $this->repository->get();
		$target_id = $provider_id !== null && trim( $provider_id ) !== ''
			? strtolower( trim( $provider_id ) )
			: (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE );

		if (
			$provider_id === null
			&& LicenseStatus::normalize_status( (string) ( $current['status'] ?? '' ) ) === LicenseStatus::DEACTIVATION_PENDING
		) {
			return $this->deactivate( $target_id, $payload );
		}

		$provider = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		$prep = $this->hydrate_archondigital_credentials( $provider, $current, $payload );
		if ( $prep['blocked'] ) {
			return $prep['result'];
		}
		$hydrated = $prep['payload'];

		$raw_key = isset( $hydrated['license_key'] ) && is_string( $hydrated['license_key'] )
			? $hydrated['license_key']
			: '';

		try {
			$response = $provider->validate( $hydrated );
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
		} finally {
			$this->zero_sensitive_payload( $hydrated );
		}

		return $this->process_provider_outcome( $provider, 'validate', $response, $raw_key );
	}

	/**
	 * Deactivate the active license cleanly and fall back to `deactivated` (or `deactivation_pending` on outage).
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( ?string $provider_id = null, array $payload = array() ): array {
		$current   = $this->repository->get();
		$target_id = $provider_id !== null && trim( $provider_id ) !== ''
			? strtolower( trim( $provider_id ) )
			: (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE );

		if ( $target_id === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			return array(
				'ok'          => false,
				'status'      => $current['status'],
				'error_code'  => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				'message'     => __( 'Legacy WooCommerce license state is preserved read-only. Activate a new ArchonDigital or Freemius license instead.', 'archondigital-autoblog' ),
				'state'       => $current,
				'entitlement' => $this->resolver->resolve(),
			);
		}

		$provider = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		$hydrated = $payload;
		$now_str  = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );

		if ( $provider->id() === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			$site_hash = $this->current_site_hash();
			if ( empty( $hydrated['activation_id'] ) && ! empty( $current['activation_id'] ) ) {
				$hydrated['activation_id'] = (string) $current['activation_id'];
			}
			if ( empty( $hydrated['instance_token'] ) && empty( $hydrated['license_key'] ) ) {
				$has_enc = $this->repository->has_encrypted_instance_token( $site_hash );
				if ( $has_enc && ! $this->secrets->is_available() ) {
					$pending = $this->mark_deactivation_pending( $current, LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE, $now_str );
					return array(
						'ok'          => false,
						'status'      => LicenseStatus::DEACTIVATION_PENDING,
						'error_code'  => LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE,
						'message'     => __( 'Local license disabled, but ADAB_MASTER_KEY is unavailable to decrypt instance token for server deactivation.', 'archondigital-autoblog' ),
						'state'       => $pending,
						'entitlement' => $this->resolver->resolve(),
					);
				}
				$tok = $this->repository->get_instance_token( $site_hash, $this->secrets );
				if ( is_string( $tok ) && $tok !== '' ) {
					$hydrated['instance_token'] = $tok;
				}
			}
		}

		try {
			$response = $provider->deactivate( $hydrated );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'License provider deactivation threw an exception.',
				array(
					'provider'   => $provider->id(),
					'error_code' => $e->getCode(),
				)
			);
			$pending = $this->mark_deactivation_pending( $current, LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, $now_str );
			return array(
				'ok'          => false,
				'status'      => $pending['status'],
				'error_code'  => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				'message'     => __( 'License deactivated locally, pending server confirmation.', 'archondigital-autoblog' ),
				'state'       => $pending,
				'entitlement' => $this->resolver->resolve(),
			);
		} finally {
			$this->zero_sensitive_payload( $hydrated );
		}

		if ( ! is_array( $response ) || ! array_key_exists( 'ok', $response ) || ! is_bool( $response['ok'] ) ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		if ( ! $response['ok'] ) {
			$err_code = LicenseStatus::normalize_error_code( isset( $response['error_code'] ) && is_string( $response['error_code'] ) ? $response['error_code'] : LicenseStatus::ERROR_NETWORK );
			if ( $err_code === LicenseStatus::ERROR_NONE ) {
				$err_code = LicenseStatus::ERROR_INVALID_RESPONSE;
			}

			$resp_status = isset( $response['status'] ) && is_string( $response['status'] )
				? LicenseStatus::normalize_status( $response['status'] )
				: LicenseStatus::UNKNOWN;

			if (
				in_array( $err_code, array( LicenseStatus::ERROR_NETWORK, LicenseStatus::ERROR_PROVIDER_UNAVAILABLE ), true )
				|| $resp_status === LicenseStatus::DEACTIVATION_PENDING
			) {
				$pending = $this->mark_deactivation_pending( $current, $err_code, $now_str );
				return array(
					'ok'          => false,
					'status'      => $pending['status'],
					'error_code'  => $err_code,
					'message'     => isset( $response['message'] ) && is_string( $response['message'] ) && $response['message'] !== ''
						? $response['message']
						: __( 'License disabled locally; server slot release pending retry.', 'archondigital-autoblog' ),
					'state'       => $pending,
					'entitlement' => $this->resolver->resolve(),
				);
			}

			return $this->network_or_unavailable_failure(
				$provider->id(),
				$err_code,
				isset( $response['message'] ) && is_string( $response['message'] ) && $response['message'] !== ''
					? $response['message']
					: __( 'License deactivation failed.', 'archondigital-autoblog' )
			);
		}

		$this->repository->clear_instance_token();

		$deactivated_state                       = LicenseRepository::default_state();
		$deactivated_state['status']             = LicenseStatus::DEACTIVATED;
		$deactivated_state['last_check_at']      = $now_str;
		$deactivated_state['site_hash']          = $this->current_site_hash();
		$deactivated_state['legacy_woocommerce'] = $current['legacy_woocommerce'] ?? null;
		$saved                                   = $this->repository->save( $deactivated_state );

		$remote_slot_released = array_key_exists( 'remote_slot_released', $response )
			? (bool) $response['remote_slot_released']
			: true;
		$deact_message        = (
			! $remote_slot_released
			&& isset( $response['message'] )
			&& is_string( $response['message'] )
			&& $response['message'] !== ''
		)
			? $response['message']
			: __( 'License deactivated. Plugin reverted to Free edition.', 'archondigital-autoblog' );

		Logger::info(
			'license',
			'License deactivated cleanly.',
			array(
				'previous_provider'    => $provider->id(),
				'remote_slot_released' => $remote_slot_released,
			)
		);

		return array(
			'ok'                   => true,
			'status'               => $saved['status'],
			'error_code'           => LicenseStatus::ERROR_NONE,
			'remote_slot_released' => $remote_slot_released,
			'message'              => $deact_message,
			'state'                => $saved,
			'entitlement'          => $this->resolver->resolve(),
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

		if (
			$provider_id === null
			&& LicenseStatus::normalize_status( (string) ( $current['status'] ?? '' ) ) === LicenseStatus::DEACTIVATION_PENDING
		) {
			return $this->deactivate( $target_id, $payload );
		}

		$provider = $this->get_provider( $target_id );
		if ( $provider === null ) {
			return $this->provider_unavailable_result( $target_id );
		}

		$prep = $this->hydrate_archondigital_credentials( $provider, $current, $payload );
		if ( $prep['blocked'] ) {
			return $prep['result'];
		}
		$hydrated = $prep['payload'];

		try {
			$response = $provider->get_status( $hydrated );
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
		} finally {
			$this->zero_sensitive_payload( $hydrated );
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
		$prev         = $this->repository->get();

		// Transport / outage / invalid signature / malformed response failures:
		// NEVER fabricate entitlements and NEVER overwrite valid offline/legacy state with forged/unsigned status.
		if (
			! $response['ok']
			&& in_array(
				$error_code,
				array(
					LicenseStatus::ERROR_NETWORK,
					LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					LicenseStatus::ERROR_INVALID_SIGNATURE,
					LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE,
				),
				true
			)
		) {
			if ( ! ( $operation === 'activate' && ( $prev['provider'] ?? '' ) === LicenseStatus::PROVIDER_WOOCOMMERCE ) ) {
				$prev['last_check_at']   = $now_str;
				$prev['last_error_code'] = $error_code;
				$this->repository->save( $prev );
			}

			Logger::warning(
				'license',
				'License check did not complete cleanly; preserving existing verified state.',
				array(
					'provider'   => $provider->id(),
					'operation'  => $operation,
					'error_code' => $error_code,
				)
			);

			return array(
				'ok'          => false,
				'status'      => $prev['status'],
				'error_code'  => $error_code,
				'message'     => $message !== '' ? $message : __( 'Unable to reach license authority.', 'archondigital-autoblog' ),
				'state'       => $prev,
				'entitlement' => $this->resolver->resolve(),
			);
		}

		// Explicit license rejections (invalid, expired, revoked, suspended, activation limit, domain mismatch, trial ineligible).
		if ( ! $response['ok'] ) {
			// When attempting a fresh activation over legacy WooCommerce or an already active entitlement,
			// preserve existing state instead of erasing legacy records or downgrading on a typo key.
			if (
				$operation === 'activate'
				&& (
					( $prev['provider'] ?? '' ) === LicenseStatus::PROVIDER_WOOCOMMERCE
					|| LicenseStatus::is_entitling_status( (string) ( $prev['status'] ?? '' ) )
				)
			) {
				return array(
					'ok'          => false,
					'status'      => $prev['status'],
					'error_code'  => $error_code !== LicenseStatus::ERROR_NONE ? $error_code : LicenseStatus::ERROR_INVALID_LICENSE,
					'message'     => $message !== '' ? $message : __( 'License activation was rejected.', 'archondigital-autoblog' ),
					'state'       => $prev,
					'entitlement' => $this->resolver->resolve(),
				);
			}

			$rejected_status = $status !== LicenseStatus::UNKNOWN
				? $status
				: $this->status_from_error_code( $error_code );
			if ( $error_code === LicenseStatus::ERROR_NONE ) {
				$error_code = $this->error_code_from_status( $rejected_status );
			}

			if ( $operation !== 'activate' ) {
				$this->repository->clear_instance_token();
			}

			$prev_provider        = LicenseStatus::migrate_legacy_provider( (string) ( $prev['provider'] ?? LicenseStatus::PROVIDER_NONE ) );
			$same_provider        = ( $prev_provider === $provider->id() );
			$is_unverified_status = in_array( $rejected_status, array( LicenseStatus::PENDING, LicenseStatus::UNKNOWN ), true );
			$resolved_type        = $license_type !== LicenseStatus::TYPE_UNKNOWN
				? $license_type
				: ( $is_unverified_status
					? LicenseStatus::TYPE_UNKNOWN
					: ( $same_provider ? (string) ( $prev['license_type'] ?? LicenseStatus::TYPE_FREE ) : LicenseStatus::TYPE_FREE ) );

			$updated = array(
				'provider'            => $provider->id(),
				'checkout_channel'    => isset( $response['checkout_channel'] ) && is_string( $response['checkout_channel'] ) ? $response['checkout_channel'] : ( $same_provider ? (string) ( $prev['checkout_channel'] ?? '' ) : '' ),
				'status'              => $rejected_status,
				'license_type'        => $resolved_type,
				'plan'                => isset( $response['plan'] ) && is_string( $response['plan'] ) ? $response['plan'] : 'free',
				'product_id'          => isset( $response['product_id'] ) && is_string( $response['product_id'] ) ? $response['product_id'] : '',
				'activation_id'       => '',
				'entitlements'        => array(),
				'server_issued'       => false,
				'trial_started_at'    => array_key_exists( 'trial_started_at', $response ) ? LicenseRepository::normalize_utc_string( $response['trial_started_at'] ) : ( $same_provider ? ( $prev['trial_started_at'] ?? null ) : null ),
				'issued_at'           => array_key_exists( 'issued_at', $response ) ? LicenseRepository::normalize_utc_string( $response['issued_at'] ) : ( $same_provider ? ( $prev['issued_at'] ?? null ) : null ),
				'expires_at'          => array_key_exists( 'expires_at', $response ) ? LicenseRepository::normalize_utc_string( $response['expires_at'] ) : ( $same_provider ? ( $prev['expires_at'] ?? null ) : null ),
				'grace_until'         => array_key_exists( 'grace_until', $response ) ? LicenseRepository::normalize_utc_string( $response['grace_until'] ) : ( $same_provider ? ( $prev['grace_until'] ?? null ) : null ),
				'offline_ttl_seconds' => 0,
				'verified_at'         => array_key_exists( 'verified_at', $response ) ? LicenseRepository::normalize_utc_string( $response['verified_at'] ) : ( $same_provider ? ( $prev['verified_at'] ?? null ) : null ),
				'last_check_at'       => $now_str,
				'last_error_code'     => $error_code,
				'activation_used'     => isset( $response['activation_used'] ) && is_numeric( $response['activation_used'] ) ? (int) $response['activation_used'] : ( $same_provider ? (int) ( $prev['activation_used'] ?? 0 ) : 0 ),
				'activation_limit'    => isset( $response['activation_limit'] ) && is_numeric( $response['activation_limit'] ) ? (int) $response['activation_limit'] : ( $same_provider ? (int) ( $prev['activation_limit'] ?? 0 ) : 0 ),
				'key_hint'            => isset( $response['key_hint'] ) && is_string( $response['key_hint'] ) && $response['key_hint'] !== '' ? $response['key_hint'] : ( $raw_key !== '' ? LicenseRepository::mask_key_hint( $raw_key ) : ( $same_provider ? (string) ( $prev['key_hint'] ?? '' ) : '' ) ),
				'site_hash'           => $this->current_site_hash(),
				'attestation'         => null,
				'legacy_woocommerce'  => $prev['legacy_woocommerce'] ?? null,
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
				'entitlement' => $this->resolver->resolve(),
			);
		}

		// Provider claims ok === true: strictly validate before saving!
		if ( ! LicenseStatus::is_entitling_status( $status ) && $status !== LicenseStatus::FREE ) {
			return $this->invalid_response_failure( $provider->id() );
		}

		$is_unverified_fs_validate = (
			$provider->id() === LicenseStatus::PROVIDER_FREEMIUS
			&& $operation === 'validate'
			&& ( $response['sync_status'] ?? '' ) === 'unverified_local'
			&& empty( $response['remote_sync_verified'] )
		);

		if ( $is_unverified_fs_validate && $this->is_previous_provider_protected() ) {
			Logger::warning(
				'license',
				'Unverified local Freemius validate response refused to overwrite protected provider state.',
				array(
					'provider'  => $provider->id(),
					'operation' => $operation,
				)
			);

			return array(
				'ok'          => false,
				'status'      => $prev['status'],
				'error_code'  => LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				'message'     => __( 'Freemius sync could not be verified remotely; preserving existing provider state.', 'archondigital-autoblog' ),
				'state'       => $prev,
				'entitlement' => $this->resolver->resolve(),
			);
		}

		$candidate_state = $this->build_candidate_state( $provider, $response, $raw_key, $now_str, $prev, $is_unverified_fs_validate );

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

		$token_warning = $this->persist_instance_token_from_response( $provider->id(), $candidate_state, $response );
		$saved         = $this->repository->save( $candidate_state );
		$entitlement   = $this->resolver->resolve();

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

		$final_message = $message !== '' ? $message : __( 'License verified.', 'archondigital-autoblog' );
		if ( $token_warning ) {
			$final_message .= ' ' . __( 'Warning: ADAB_MASTER_KEY is unavailable, so encrypted instance credentials could not be stored and background validation is inactive.', 'archondigital-autoblog' );
		}

		return array(
			'ok'                           => true,
			'status'                       => $saved['status'],
			'error_code'                   => LicenseStatus::ERROR_NONE,
			'warning_code'                 => $token_warning ? LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE : LicenseStatus::ERROR_NONE,
			'token_storage_warning'        => $token_warning,
			'background_validation_active' => $this->is_background_validation_active(),
			'message'                      => $final_message,
			'state'                        => $saved,
			'entitlement'                  => $entitlement,
		);
	}

	/**
	 * @param array<string,mixed> $prev_state
	 * @param array<string,mixed> $response
	 * @return array<string,mixed>
	 */
	private function build_candidate_state(
		LicenseProviderInterface $provider,
		array $response,
		string $raw_key,
		string $now_str,
		array $prev_state = array(),
		bool $preserve_verified_at = false
	): array {
		$status        = LicenseStatus::normalize_status( isset( $response['status'] ) && is_string( $response['status'] ) ? $response['status'] : LicenseStatus::FREE );
		$license_type  = LicenseStatus::normalize_type( isset( $response['license_type'] ) && is_string( $response['license_type'] ) ? $response['license_type'] : LicenseStatus::TYPE_UNKNOWN );
		$prev_provider = LicenseStatus::migrate_legacy_provider( (string) ( $prev_state['provider'] ?? LicenseStatus::PROVIDER_NONE ) );
		$same_provider = ( $prev_provider === $provider->id() );

		$legacy_wc = $prev_state['legacy_woocommerce'] ?? null;
		if ( ( $prev_state['provider'] ?? '' ) === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			$legacy_wc = LicenseRepository::build_legacy_woocommerce_summary( $prev_state, $now_str );
		}

		$resolved_hint = '';
		if ( isset( $response['key_hint'] ) && is_string( $response['key_hint'] ) && $response['key_hint'] !== '' ) {
			$resolved_hint = $response['key_hint'];
		} elseif ( $raw_key !== '' ) {
			$resolved_hint = LicenseRepository::mask_key_hint( $raw_key );
		} elseif ( $same_provider && isset( $prev_state['key_hint'] ) && is_string( $prev_state['key_hint'] ) ) {
			$resolved_hint = $prev_state['key_hint'];
		}

		$site_hash = isset( $response['site_hash'] ) && is_string( $response['site_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', $response['site_hash'] )
			? $response['site_hash']
			: $this->current_site_hash();

		$offline_ttl = isset( $response['offline_ttl_seconds'] ) && is_numeric( $response['offline_ttl_seconds'] )
			? max( 0, (int) $response['offline_ttl_seconds'] )
			: ( $provider->id() === LicenseStatus::PROVIDER_FREEMIUS ? EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS : 0 );

		return array(
			'provider'            => $provider->id(),
			'checkout_channel'    => isset( $response['checkout_channel'] ) && is_string( $response['checkout_channel'] ) ? $response['checkout_channel'] : '',
			'status'              => $status,
			'license_type'        => $license_type,
			'plan'                => isset( $response['plan'] ) && is_string( $response['plan'] ) ? $response['plan'] : LicenseStatus::PLAN_FREE,
			'product_id'          => isset( $response['product_id'] ) && is_string( $response['product_id'] ) ? $response['product_id'] : ( $same_provider ? (string) ( $prev_state['product_id'] ?? '' ) : '' ),
			'activation_id'       => isset( $response['activation_id'] ) && is_string( $response['activation_id'] ) && $response['activation_id'] !== '' ? $response['activation_id'] : ( $same_provider ? (string) ( $prev_state['activation_id'] ?? '' ) : '' ),
			'entitlements'        => array_key_exists( 'entitlements', $response ) ? $response['entitlements'] : null,
			'server_issued'       => isset( $response['server_issued'] ) && $response['server_issued'] === true,
			'trial_started_at'    => $response['trial_started_at'] ?? ( $response['issued_at'] ?? null ),
			'issued_at'           => $response['issued_at'] ?? null,
			'expires_at'          => $response['expires_at'] ?? null,
			'grace_until'         => $response['grace_until'] ?? null,
			'offline_ttl_seconds' => $offline_ttl,
			'verified_at'         => $preserve_verified_at
				? ( $same_provider ? ( $prev_state['verified_at'] ?? null ) : null )
				: ( $response['verified_at'] ?? $now_str ),
			'last_check_at'       => $now_str,
			'last_error_code'     => LicenseStatus::ERROR_NONE,
			'activation_used'     => isset( $response['activation_used'] ) && is_numeric( $response['activation_used'] ) ? (int) $response['activation_used'] : ( $same_provider ? (int) ( $prev_state['activation_used'] ?? 0 ) : 0 ),
			'activation_limit'    => isset( $response['activation_limit'] ) && is_numeric( $response['activation_limit'] ) ? (int) $response['activation_limit'] : ( $same_provider ? (int) ( $prev_state['activation_limit'] ?? 0 ) : 0 ),
			'key_hint'            => $resolved_hint,
			'site_hash'           => $site_hash,
			'attestation'         => $response['attestation'] ?? null,
			'legacy_woocommerce'  => $legacy_wc,
		);
	}

	/**
	 * Persist encrypted instance_token if provided. Returns true when master-key unavailability
	 * prevented storage (warning required; NEVER stores plaintext).
	 *
	 * @param array<string,mixed> $candidate_state
	 * @param array<string,mixed> $response
	 */
	private function persist_instance_token_from_response(
		string $provider_id,
		array $candidate_state,
		array $response
	): bool {
		if ( $provider_id !== LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			return false;
		}

		$raw_token = isset( $response['instance_token'] ) && is_string( $response['instance_token'] )
			? trim( $response['instance_token'] )
			: '';

		if ( $raw_token === '' ) {
			return ! $this->secrets->is_available() && ! $this->repository->has_encrypted_instance_token( (string) $candidate_state['site_hash'] );
		}

		$stored = $this->repository->save_instance_token(
			$raw_token,
			(string) ( $candidate_state['activation_id'] ?? '' ),
			(string) ( $candidate_state['site_hash'] ?? $this->current_site_hash() ),
			$this->secrets
		);

		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $raw_token );
		}

		if ( ! $stored ) {
			$this->repository->clear_instance_token();
			Logger::warning(
				'license',
				'Unable to encrypt instance token because ADAB_MASTER_KEY is unavailable; plaintext was not stored.',
				array(
					'provider' => $provider_id,
					'reason'   => $this->secrets->unavailable_reason(),
				)
			);
			return true;
		}

		return false;
	}

	/**
	 * Hydrate `activation_id` and decrypted `instance_token` for `archondigital` validate/status calls.
	 *
	 * @param array<string,mixed> $current
	 * @param array<string,mixed> $payload
	 * @return array{blocked:bool,payload:array<string,mixed>,result:array<string,mixed>}
	 */
	private function hydrate_archondigital_credentials(
		LicenseProviderInterface $provider,
		array $current,
		array $payload
	): array {
		if ( $provider->id() !== LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			return array( 'blocked' => false, 'payload' => $payload, 'result' => array() );
		}

		$site_hash = $this->current_site_hash();
		$hydrated  = $payload;

		if ( empty( $hydrated['activation_id'] ) && ! empty( $current['activation_id'] ) ) {
			$hydrated['activation_id'] = (string) $current['activation_id'];
		}
		if ( empty( $hydrated['key_hint'] ) && ! empty( $current['key_hint'] ) ) {
			$hydrated['key_hint'] = (string) $current['key_hint'];
		}

		$has_explicit_token = ! empty( $hydrated['instance_token'] ) && is_string( $hydrated['instance_token'] );
		$has_encrypted      = $this->repository->has_encrypted_instance_token( $site_hash );

		if ( ! $has_explicit_token ) {
			if ( ! $this->secrets->is_available() && ( $has_encrypted || ! empty( $current['activation_id'] ) ) ) {
				$now_str                    = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
				$current['last_check_at']   = $now_str;
				$current['last_error_code'] = LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE;
				$this->repository->save( $current );

				Logger::warning(
					'license',
					'License background validation skipped: ADAB_MASTER_KEY is unavailable to decrypt instance credentials.',
					array( 'provider' => $provider->id() )
				);

				return array(
					'blocked' => true,
					'payload' => $hydrated,
					'result'  => array(
						'ok'                           => false,
						'status'                       => $current['status'],
						'error_code'                   => LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE,
						'background_validation_active' => false,
						'message'                      => __( 'Master key (ADAB_MASTER_KEY) is unavailable; cannot decrypt stored instance credentials.', 'archondigital-autoblog' ),
						'state'                        => $current,
						'entitlement'                  => $this->resolver->resolve(),
					),
				);
			}

			if ( $has_encrypted ) {
				$decrypted = $this->repository->get_instance_token( $site_hash, $this->secrets );
				if ( is_string( $decrypted ) && $decrypted !== '' ) {
					$hydrated['instance_token'] = $decrypted;
				}
			} elseif ( $this->repository->has_encrypted_instance_token( '' ) === false && isset( $current['site_hash'] ) && is_string( $current['site_hash'] ) && ! hash_equals( $site_hash, $current['site_hash'] ) ) {
				// Stored site_hash mismatch (cloned/migrated site): fail closed without sending old site's token.
				$now_str                    = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
				$current['last_check_at']   = $now_str;
				$current['last_error_code'] = LicenseStatus::ERROR_DOMAIN_MISMATCH;
				$this->repository->save( $current );

				return array(
					'blocked' => true,
					'payload' => $hydrated,
					'result'  => array(
						'ok'          => false,
						'status'      => LicenseStatus::FREE,
						'error_code'  => LicenseStatus::ERROR_DOMAIN_MISMATCH,
						'message'     => __( 'Site identity changed; please re-activate this license on the current domain.', 'archondigital-autoblog' ),
						'state'       => $current,
						'entitlement' => $this->resolver->resolve(),
					),
				);
			}
		}

		return array( 'blocked' => false, 'payload' => $hydrated, 'result' => array() );
	}

	/**
	 * @param array<string,mixed> $current
	 * @return array<string,mixed>
	 */
	private function mark_deactivation_pending( array $current, string $error_code, string $now_str ): array {
		$pending = $current;
		$pending['status']          = LicenseStatus::DEACTIVATION_PENDING;
		$pending['entitlements']    = array();
		$pending['server_issued']   = false;
		$pending['attestation']     = null;
		$pending['last_check_at']   = $now_str;
		$pending['last_error_code'] = $error_code;

		return $this->repository->save( $pending );
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function zero_sensitive_payload( array &$payload ): void {
		if ( ! function_exists( 'sodium_memzero' ) ) {
			return;
		}
		foreach ( array( 'instance_token', 'license_key' ) as $k ) {
			if ( isset( $payload[ $k ] ) && is_string( $payload[ $k ] ) && $payload[ $k ] !== '' ) {
				sodium_memzero( $payload[ $k ] );
			}
		}
	}

	private function current_site_hash(): string {
		return LicenseRepository::current_site_hash( $this->site_url_override );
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
	private function switch_failure_preserve_prev( string $provider_id, string $error_code, string $message ): array {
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
			case LicenseStatus::ERROR_INVALID_LICENSE:
			case LicenseStatus::ERROR_DOMAIN_MISMATCH:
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

	/**
	 * @param array<string,mixed> $state
	 */
	private function has_pending_token_for_state( array $state ): bool {
		if ( $this->repository->has_encrypted_instance_token( $this->current_site_hash() ) ) {
			return true;
		}
		if ( ! empty( $state['site_hash'] ) && is_string( $state['site_hash'] ) ) {
			return $this->repository->has_encrypted_instance_token( $state['site_hash'] );
		}
		return false;
	}
}
