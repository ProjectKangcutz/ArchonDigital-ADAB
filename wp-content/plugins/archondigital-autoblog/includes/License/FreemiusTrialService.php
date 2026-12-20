<?php
/**
 * Freemius Native Cardless 30-Day Trial Lifecycle Service (Stage 8C-3C.3).
 *
 * Strictly owns Freemius Native Trial eligibility checking, atomic
 * concurrency/duplicate-start locking, explicit user-initiated `start_trial()`
 * invocation, post-start SDK verification, fail-closed persistence, and
 * read-only status reporting for the admin UI.
 *
 * Security & SDK contract invariants:
 * - Only runs trial actions on distribution channel `global_pro` (never on
 *   `indonesia_pro` or `wp_org_free`).
 * - Consumes ONLY the single `FreemiusBootstrap` / `ada_fs()` SDK instance;
 *   never includes `vendor/freemius/start.php` or calls `fs_dynamic_init()`.
 * - Never auto-starts trials on activation, `Plugin::boot()`, `FreemiusBootstrap::boot()`,
 *   admin page renders, or cron syncs.
 * - Uses ONLY public Freemius SDK 2.13.5 APIs (`_get_plan_by_id()`, `start_trial()`,
 *   `is_anonymous()`, `is_pending_activation()`, `is_registered()`, `get_user()`,
 *   `get_site()`, `_get_license()`, `is_paying()`, `has_active_valid_license()`,
 *   `is_trial()`, `is_trial_utilized()`, `can_use_premium_code()`,
 *   `get_activation_url()`, `get_upgrade_url()`, `get_account_url()`, plus
 *   `FS_Plugin_Plan::is_free()`, `FS_Plugin_Plan::has_trial()`).
 * - Resolves Premium Plan `86806` via `_get_plan_by_id('86806')`, validates
 *   30-day cardless contract (`trial_period == 30`, `!is_require_subscription`),
 *   and passes `$plan->name` (NOT numeric plan ID) to `$sdk->start_trial($plan->name, false)`.
 * - Uses two-layer duplicate-start guard: in-request static flag + atomic WordPress
 *   `add_option` lock with random owner token, UTC expiry, CAS expired recovery,
 *   and owner-checked lock release inside `try/finally`.
 * - Never retries `start_trial()` automatically on failure/exception.
 * - Re-reads live SDK state after `start_trial()` and fails closed without
 *   fabricating `trial_started_at` or `trial_ends`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\Logging\Logger;

defined( 'ABSPATH' ) || exit;

final class FreemiusTrialService {

	public const EXPECTED_TRIAL_DAYS    = 30;
	public const EXACT_TRIAL_SECONDS    = EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS;
	public const FUTURE_SKEW_SECONDS    = 300;
	public const LOCK_OPTION_PREFIX     = 'adab_fs_trial_lock_';
	public const LOCK_TTL_SECONDS       = 60;

	/**
	 * Layer-1 per-request in-flight re-entrancy guard keyed by site lock key.
	 *
	 * @var array<string,bool>
	 */
	private static array $in_flight = array();

	/** @var object|null */
	private $sdk;

	/** @var LicenseRepository */
	private $repository;

	/** @var EntitlementResolver */
	private $resolver;

	/** @var callable|null */
	private $clock;

	/** @var string|null */
	private $channel_override;

	/** @var string|null */
	private $site_url_override;

	/** @var bool */
	private bool $is_test_instance = false;

	/**
	 * @param object|null              $sdk               Optional SDK instance / test double (CLI test context only).
	 * @param LicenseRepository|null   $repository        Optional repository (CLI test context only if non-null).
	 * @param EntitlementResolver|null $resolver          Optional resolver (CLI test context only if non-null).
	 * @param callable|null            $clock             Optional clock (CLI test context only).
	 * @param string|null              $channel_override  Optional channel override (CLI test context only).
	 * @param string|null              $site_url_override Optional site URL override (CLI test context only).
	 *
	 * @throws \LogicException When test-only parameters are supplied outside CLI test execution.
	 */
	public function __construct(
		?object $sdk = null,
		?LicenseRepository $repository = null,
		?EntitlementResolver $resolver = null,
		?callable $clock = null,
		?string $channel_override = null,
		?string $site_url_override = null
	) {
		$has_test_overrides = $sdk !== null
			|| $repository !== null
			|| $resolver !== null
			|| $clock !== null
			|| $channel_override !== null
			|| $site_url_override !== null;

		if ( $has_test_overrides && ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'FreemiusTrialService test dependencies are restricted to CLI test execution.' );
		}

		$this->is_test_instance = $has_test_overrides && EntitlementResolver::can_create_test_fixture();

		if ( $this->is_test_instance ) {
			$this->sdk               = $sdk;
			$this->repository        = $repository ?? new LicenseRepository();
			$this->clock             = $clock;
			$this->channel_override  = $channel_override;
			$this->site_url_override = $site_url_override;

			if ( $resolver !== null ) {
				$this->resolver = $resolver;
			} elseif ( $sdk !== null || $clock !== null || $site_url_override !== null ) {
				$this->resolver = EntitlementResolver::for_testing_with_repository(
					$this->repository,
					$this->clock,
					null,
					$this->site_url_override
				);
			} else {
				$this->resolver = EntitlementResolver::from_repository( $this->repository );
			}
			return;
		}

		$this->sdk               = null;
		$this->repository        = new LicenseRepository();
		$this->clock             = null;
		$this->channel_override  = null;
		$this->site_url_override = null;
		$this->resolver          = EntitlementResolver::from_repository( $this->repository );
	}

	/**
	 * Reset in-request re-entrancy map in CLI test execution.
	 *
	 * @throws \LogicException Outside CLI test execution.
	 */
	public static function reset_for_testing(): void {
		if ( ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'FreemiusTrialService reset is restricted to CLI test execution.' );
		}
		self::$in_flight = array();
	}

	/**
	 * 1. Eligibility check (pure verification; never mutates SDK or triggers start_trial).
	 *
	 * @param bool $ignore_lock     Skip active lock checks (post-lock re-check inside request_trial).
	 * @param bool $allow_plan_sync Whether SDK `_get_plan_by_id()` may trigger network `_sync_plans()`.
	 *                              Must remain `false` for read-only admin GET status rendering.
	 *
	 * @return array{
	 *     eligible: bool,
	 *     reason: string,
	 *     message: string,
	 *     channel: string,
	 *     plan_id: string,
	 *     plan_name: string,
	 *     trial_days: int,
	 *     is_opted_in: bool,
	 *     is_anonymous: bool,
	 *     is_pending_activation: bool,
	 *     trial_active: bool,
	 *     trial_utilized: bool,
	 *     is_paying: bool,
	 *     sdk_ready: bool
	 * }
	 */
	public function check_eligibility( bool $ignore_lock = false, bool $allow_plan_sync = true ): array {
		$is_valid_channel = FreemiusBootstrap::is_valid_channel( $this->channel_override );
		$channel          = $is_valid_channel ? FreemiusBootstrap::resolve_channel( $this->channel_override ) : '';
		$now_ts           = $this->now();

		$base = array(
			'eligible'              => false,
			'reason'                => '',
			'message'               => '',
			'channel'               => $channel,
			'plan_id'               => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
			'plan_name'             => '',
			'trial_days'            => self::EXPECTED_TRIAL_DAYS,
			'is_opted_in'           => false,
			'is_anonymous'          => false,
			'is_pending_activation' => false,
			'trial_active'          => false,
			'trial_utilized'        => false,
			'is_paying'             => false,
			'sdk_ready'             => false,
		);

		if ( ! $is_valid_channel ) {
			$base['reason']  = 'channel_invalid';
			$base['message'] = __( 'Invalid distribution channel configuration. Cardless trial availability cannot be evaluated.', 'archondigital-autoblog' );
			return $base;
		}

		if ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			$base['reason']  = 'channel_indonesia_pro_isolated';
			$base['message'] = __( 'Freemius native trials are isolated on the Indonesia Pro channel.', 'archondigital-autoblog' );
			return $base;
		}

		if ( $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
			$base['reason']  = 'channel_not_global_pro';
			$base['message'] = __( 'The 30-day cardless Freemius trial is only available on the Global Pro channel.', 'archondigital-autoblog' );
			return $base;
		}

		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			$base['reason']  = 'sdk_unavailable';
			$base['message'] = $this->create_freemius_provider()->unavailable_diagnostic_reason();
			return $base;
		}

		$base['sdk_ready'] = true;

		$plugin_id = method_exists( $sdk, 'get_id' ) ? trim( (string) $sdk->get_id() ) : '';
		if ( $plugin_id !== '' && $plugin_id !== FreemiusLicenseProvider::PRODUCT_ID ) {
			$base['reason']  = 'product_id_mismatch';
			$base['message'] = __( 'Freemius SDK product ID does not match ArchonDigital AutoBlog.', 'archondigital-autoblog' );
			return $base;
		}

		$tx_guard = FreemiusBootstrap::is_transaction_action_allowed( $sdk );
		if ( empty( $tx_guard['allowed'] ) ) {
			$base['reason']  = (string) ( $tx_guard['reason'] ?? 'sandbox_mode_unverified' );
			$base['message'] = (string) ( $tx_guard['message'] ?? __( 'Trial start is blocked because sandbox mode could not be verified.', 'archondigital-autoblog' ) );
			return $base;
		}

		try {
			$is_anonymous     = method_exists( $sdk, 'is_anonymous' ) ? (bool) $sdk->is_anonymous() : false;
			$is_pending       = method_exists( $sdk, 'is_pending_activation' ) ? (bool) $sdk->is_pending_activation() : false;
			$is_registered    = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered() : false;
			$is_reg_trial     = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered( true ) : false;
			$user             = method_exists( $sdk, 'get_user' ) ? $sdk->get_user() : null;
			$site             = method_exists( $sdk, 'get_site' ) ? $sdk->get_site() : null;
			$license          = method_exists( $sdk, '_get_license' ) ? $sdk->_get_license() : null;
			$is_trial         = method_exists( $sdk, 'is_trial' ) ? (bool) $sdk->is_trial() : false;
			$sdk_trial_used   = method_exists( $sdk, 'is_trial_utilized' ) ? (bool) $sdk->is_trial_utilized() : false;
			$is_paying        = method_exists( $sdk, 'is_paying' ) ? (bool) $sdk->is_paying() : false;
			$has_active_lic   = method_exists( $sdk, 'has_active_valid_license' ) ? (bool) $sdk->has_active_valid_license() : false;
		} catch ( \Throwable $e ) {
			$base['reason']  = 'sdk_read_failed';
			$base['message'] = __( 'Unable to inspect Freemius SDK installation state.', 'archondigital-autoblog' );
			return $base;
		}

		$site_trial_plan_id = ( is_object( $site ) && isset( $site->trial_plan_id ) && $site->trial_plan_id !== null )
			? trim( (string) $site->trial_plan_id )
			: '';
		$trial_utilized     = $sdk_trial_used || ( $site_trial_plan_id !== '' && $site_trial_plan_id !== '0' );

		$has_valid_user = is_object( $user ) && ( ! isset( $user->id ) || ( is_scalar( $user->id ) && trim( (string) $user->id ) !== '' && (string) $user->id !== '0' ) );
		$has_site_obj   = is_object( $site );
		$is_opted_in    = ! $is_anonymous && ! $is_pending && $is_registered && $is_reg_trial && $has_valid_user && $has_site_obj;

		$base['is_anonymous']          = $is_anonymous;
		$base['is_pending_activation'] = $is_pending;
		$base['is_opted_in']           = $is_opted_in;
		$base['trial_active']          = $is_trial;
		$base['trial_utilized']        = $trial_utilized;
		$base['is_paying']             = $is_paying;

		if ( $is_anonymous ) {
			$base['reason']  = 'anonymous_mode';
			$base['message'] = __( 'Complete Freemius Opt-In first before starting your 30-day cardless trial (site is currently in anonymous mode).', 'archondigital-autoblog' );
			return $base;
		}

		if ( $is_pending ) {
			$base['reason']  = 'pending_activation';
			$base['message'] = __( 'Please confirm your Freemius activation email before starting a trial.', 'archondigital-autoblog' );
			return $base;
		}

		if ( ! $is_registered || ! $is_reg_trial || ! $has_valid_user || ! $has_site_obj ) {
			$base['reason']  = 'not_opted_in';
			$base['message'] = __( 'Opt in with Freemius first to register this site before starting the 30-day cardless trial.', 'archondigital-autoblog' );
			return $base;
		}

		if ( isset( $site->plugin_id ) && $site->plugin_id !== null && trim( (string) $site->plugin_id ) !== '' ) {
			if ( trim( (string) $site->plugin_id ) !== FreemiusLicenseProvider::PRODUCT_ID ) {
				$base['reason']  = 'product_id_mismatch';
				$base['message'] = __( 'Freemius site record belongs to a different product ID.', 'archondigital-autoblog' );
				return $base;
			}
		}

		$site_active      = ! isset( $site->is_active ) || (bool) $site->is_active;
		$site_uninstalled = ! empty( $site->is_uninstalled );
		if ( ! $site_active || $site_uninstalled ) {
			$base['reason']  = 'site_inactive';
			$base['message'] = __( 'This Freemius site installation is inactive or uninstalled.', 'archondigital-autoblog' );
			return $base;
		}

		// Evaluate active trial strictly before any free-plan checks (is_free_plan() is true during Freemius trials).
		if ( $is_trial ) {
			$base['reason']  = 'already_in_trial';
			$base['message'] = __( 'A Freemius trial is already active on this site.', 'archondigital-autoblog' );
			return $base;
		}

		if ( $is_paying || $has_active_lic || $this->has_active_paid_license_object( $license ) ) {
			$base['reason']  = 'already_paid';
			$base['message'] = __( 'An active paid license is already installed on this site.', 'archondigital-autoblog' );
			return $base;
		}

		$local_entitlement  = $this->resolver->resolve();
		$persisted          = $this->repository->get();
		$persisted_provider = LicenseStatus::migrate_legacy_provider( (string) ( $persisted['provider'] ?? LicenseStatus::PROVIDER_NONE ) );
		$persisted_status   = LicenseStatus::normalize_status( (string) ( $persisted['status'] ?? LicenseStatus::FREE ) );
		$persisted_hash     = ( isset( $persisted['site_hash'] ) && is_string( $persisted['site_hash'] ) && $persisted['site_hash'] !== '' )
			? $persisted['site_hash']
			: $this->current_site_hash();
		$has_protected_tok  = $persisted_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& ( $this->repository->has_encrypted_instance_token( $this->current_site_hash() )
				|| $this->repository->has_encrypted_instance_token( $persisted_hash ) );

		$is_existing_protected = $persisted_provider === LicenseStatus::PROVIDER_WOOCOMMERCE
			|| ( $persisted_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL
				&& ( LicenseStatus::is_entitling_status( $persisted_status )
					|| $persisted_status === LicenseStatus::DEACTIVATION_PENDING
					|| $has_protected_tok
					|| ! empty( $local_entitlement['is_premium'] ) ) );

		if ( $is_existing_protected ) {
			if ( ! empty( $local_entitlement['is_premium'] ) && $persisted_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
				$base['is_paying'] = true;
			}
			$base['reason']  = 'existing_provider_protected';
			$base['message'] = $persisted_provider === LicenseStatus::PROVIDER_WOOCOMMERCE
				? __( 'A preserved legacy WooCommerce license record exists on this site. Activate or re-claim a paid license instead of starting a trial.', 'archondigital-autoblog' )
				: __( 'An active or protected ArchonDigital license record exists on this site. Trial start is disabled to preserve your existing license.', 'archondigital-autoblog' );
			return $base;
		}

		if (
			$persisted_status === LicenseStatus::UNKNOWN
			|| ( $local_entitlement['status'] ?? '' ) === LicenseStatus::UNKNOWN
		) {
			$base['reason']  = 'remote_sync_unverified';
			$base['message'] = __( 'Remote license verification is incomplete (unverified entitlement state). Synchronize your Freemius license status before starting a trial.', 'archondigital-autoblog' );
			return $base;
		}

		if ( $persisted_provider === LicenseStatus::PROVIDER_FREEMIUS && $persisted_status === LicenseStatus::PENDING ) {
			$base['is_pending_activation'] = true;
			$base['reason']                = 'pending_activation';
			$base['message']               = __( 'Please confirm your Freemius activation email before starting a trial.', 'archondigital-autoblog' );
			return $base;
		}

		if ( $trial_utilized ) {
			$base['reason']  = 'trial_already_utilized';
			$base['message'] = __( 'The 30-day cardless trial has already been utilized on this site.', 'archondigital-autoblog' );
			return $base;
		}

		$plan_check = $this->resolve_eligible_trial_plan( $sdk, $allow_plan_sync );
		if ( ! $plan_check['ok'] ) {
			$base['reason']  = $plan_check['reason'];
			$base['message'] = $plan_check['message'];
			return $base;
		}

		$base['plan_name'] = $plan_check['plan_name'];

		if ( ! $ignore_lock ) {
			$lock_key = $this->lock_key();
			if ( ! empty( self::$in_flight[ $lock_key ] ) || $this->has_active_db_lock( $lock_key, $now_ts ) ) {
				$base['reason']  = 'trial_start_in_progress';
				$base['message'] = __( 'A trial start request is already in progress. Please wait a moment and try again.', 'archondigital-autoblog' );
				return $base;
			}
		}

		$base['eligible'] = true;
		$base['reason']   = 'eligible';
		$base['message']  = __( 'Eligible to start the 30-day cardless Freemius Premium trial.', 'archondigital-autoblog' );

		return $base;
	}

	/**
	 * 2 & 3. User-initiated trial start workflow:
	 * - Pre-lock eligibility check
	 * - Two-layer concurrency lock (in-request + atomic add_option DB lock)
	 * - Post-lock eligibility re-check
	 * - Single `$sdk->start_trial($plan->name, false)` execution (zero auto-retry)
	 * - Post-start SDK re-read + fail-closed verification + safe state persistence
	 *
	 * @return array<string,mixed>
	 */
	public function request_trial(): array {
		$pre_check = $this->check_eligibility( false, true );
		if ( ! $pre_check['eligible'] ) {
			return $this->failure_result(
				$pre_check['reason'],
				$pre_check['message'],
				$this->error_code_for_reason( $pre_check['reason'] ),
				$pre_check
			);
		}

		$lock_key = $this->lock_key();
		if ( ! empty( self::$in_flight[ $lock_key ] ) ) {
			return $this->failure_result(
				'trial_start_in_progress',
				__( 'A trial start request is already in progress. Please wait a moment and try again.', 'archondigital-autoblog' ),
				LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
				$pre_check
			);
		}

		self::$in_flight[ $lock_key ] = true;
		$db_owner                     = null;

		try {
			$now_ts    = $this->now();
			$site_hash = $this->current_site_hash();
			$db_owner  = $this->acquire_db_lock( $lock_key, $site_hash, $now_ts );

			if ( $db_owner === null ) {
				return $this->failure_result(
					'trial_start_in_progress',
					__( 'A trial start request is already in progress. Please wait a moment and try again.', 'archondigital-autoblog' ),
					LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
					$pre_check
				);
			}

			try {
				$post_lock = $this->check_eligibility( true, true );
				if ( ! $post_lock['eligible'] ) {
					return $this->failure_result(
						$post_lock['reason'],
						$post_lock['message'],
						$this->error_code_for_reason( $post_lock['reason'] ),
						$post_lock
					);
				}

				$sdk = $this->resolve_sdk();
				if ( $sdk === null || ! method_exists( $sdk, 'start_trial' ) ) {
					Logger::warning(
						'license',
						'Freemius start_trial blocked: SDK or start_trial() method unavailable.',
						array( 'channel' => $post_lock['channel'] )
					);
					return $this->failure_result(
						'sdk_unavailable',
						__( 'Freemius SDK trial starter is currently unavailable.', 'archondigital-autoblog' ),
						LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
						$post_lock
					);
				}

				$tx_guard_locked = FreemiusBootstrap::is_transaction_action_allowed( $sdk );
				if ( empty( $tx_guard_locked['allowed'] ) ) {
					return $this->failure_result(
						(string) ( $tx_guard_locked['reason'] ?? 'sandbox_mode_unverified' ),
						(string) ( $tx_guard_locked['message'] ?? __( 'Trial start is blocked because sandbox mode could not be verified.', 'archondigital-autoblog' ) ),
						LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
						$post_lock
					);
				}

				try {
					$started = $sdk->start_trial( $post_lock['plan_name'], false );
				} catch ( \Throwable $e ) {
					Logger::error(
						'license',
						'Freemius start_trial threw an exception.',
						array(
							'channel'         => $post_lock['channel'],
							'plan_id'         => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
							'exception_class' => get_class( $e ),
							'exception_code'  => (string) $e->getCode(),
						)
					);
					return $this->failure_result(
						'trial_start_exception',
						__( 'Unable to start the 30-day Freemius trial at this time. Premium remains inactive.', 'archondigital-autoblog' ),
						LicenseStatus::ERROR_NETWORK,
						$post_lock
					);
				}

				if ( $started !== true ) {
					Logger::warning(
						'license',
						'Freemius start_trial returned false.',
						array(
							'channel' => $post_lock['channel'],
							'plan_id' => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
						)
					);
					return $this->failure_result(
						'trial_start_failed',
						__( 'Freemius could not activate the 30-day trial for this site. Premium remains inactive.', 'archondigital-autoblog' ),
						LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
						$post_lock
					);
				}

				// Post-start re-read and strict verification.
				$verify = $this->verify_active_trial_state( $sdk );
				if ( ! $verify['ok'] ) {
					Logger::warning(
						'license',
						'Freemius start_trial succeeded but post-start verification failed closed.',
						array(
							'channel' => $post_lock['channel'],
							'reason'  => $verify['reason'],
						)
					);
					return $this->failure_result(
						$verify['reason'],
						$verify['message'],
						LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
						$post_lock
					);
				}

				$now_after = $this->now();
				$now_str   = gmdate( 'Y-m-d H:i:s', $now_after );
				$prev      = $this->repository->get();
				$norm      = $verify['normalized'];

				$candidate = array(
					'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
					'checkout_channel'    => 'freemius',
					'status'              => LicenseStatus::TRIAL_ACTIVE,
					'license_type'        => LicenseStatus::TYPE_TRIAL,
					'plan'                => LicenseStatus::PLAN_TRIAL_30D,
					'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
					'activation_id'       => '',
					'entitlements'        => null,
					'server_issued'       => true,
					'trial_started_at'    => null,
					'issued_at'           => null,
					'expires_at'          => $norm['expires_at'],
					'grace_until'         => null,
					'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
					'verified_at'         => $now_str,
					'last_check_at'       => $now_str,
					'last_error_code'     => LicenseStatus::ERROR_NONE,
					'activation_used'     => 0,
					'activation_limit'    => 0,
					'key_hint'            => '',
					'site_hash'           => $site_hash,
					'attestation'         => null,
					'legacy_woocommerce'  => $prev['legacy_woocommerce'] ?? null,
				);

				$pre_eval = $this->resolver->evaluate_state( $candidate, $now_after );
				if ( empty( $pre_eval['is_premium'] ) ) {
					Logger::warning(
						'license',
						'Freemius post-start candidate failed EntitlementResolver state validation.',
						array(
							'channel' => $post_lock['channel'],
							'reason'  => (string) ( $pre_eval['reason'] ?? 'invalid' ),
						)
					);
					return $this->failure_result(
						(string) ( $pre_eval['reason'] ?? 'trial_verification_failed' ),
						__( 'Freemius trial failed strict entitlement verification. Premium remains inactive.', 'archondigital-autoblog' ),
						LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
						$post_lock
					);
				}

				$saved       = $this->repository->save( $candidate );
				$entitlement = $this->resolver->resolve();

				if ( empty( $entitlement['is_premium'] ) ) {
					Logger::warning(
						'license',
						'Freemius post-start live cross-check did not confirm Premium entitlement.',
						array(
							'channel' => $post_lock['channel'],
							'reason'  => (string) ( $entitlement['reason'] ?? 'unverified' ),
						)
					);
					return $this->failure_result(
						(string) ( $entitlement['reason'] ?? 'trial_verification_failed' ),
						__( 'Freemius trial could not be confirmed against live SDK entitlement state.', 'archondigital-autoblog' ),
						LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
						$post_lock
					);
				}

				LicenseCronScheduler::ensure_scheduled( false, $now_after );

				Logger::info(
					'license',
					'Freemius 30-day cardless trial started and verified.',
					array(
						'provider'   => LicenseStatus::PROVIDER_FREEMIUS,
						'channel'    => $post_lock['channel'],
						'plan_id'    => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
						'expires_at' => $saved['expires_at'],
						'trial_days' => self::EXPECTED_TRIAL_DAYS,
					)
				);

				return array(
					'ok'          => true,
					'started'     => true,
					'status'      => $saved['status'],
					'error_code'  => LicenseStatus::ERROR_NONE,
					'reason'      => 'trial_started',
					'message'     => __( 'Your 30-day cardless Freemius Premium trial is now active.', 'archondigital-autoblog' ),
					'eligibility' => $post_lock,
					'state'       => $saved,
					'entitlement' => $entitlement,
				);
			} finally {
				$this->release_db_lock( $lock_key, $db_owner );
			}
		} finally {
			unset( self::$in_flight[ $lock_key ] );
		}
	}

	/**
	 * 4. Read-only status reporting for LicensePage UI.
	 * Never starts a trial and never mutates options.
	 *
	 * @return array<string,mixed>
	 */
	public function get_status_summary(): array {
		// Read-only admin GET status rendering uses cached SDK plans ($allow_plan_sync = false)
		// to avoid redundant network plan sync calls and gracefully handle uninitialized plan state.
		$eligibility      = $this->check_eligibility( false, false );
		$is_valid_channel = FreemiusBootstrap::is_valid_channel( $this->channel_override );
		$channel          = $eligibility['channel'];
		$now_ts           = $this->now();
		$fm_provider      = $this->create_freemius_provider();

		$sdk            = $this->resolve_sdk();
		$trial_ends     = null;
		$trial_plan_id  = '';
		$remaining_text = '';

		if ( $sdk !== null && $is_valid_channel && $channel === UpdateGuard::CHANNEL_GLOBAL_PRO ) {
			try {
				$site = method_exists( $sdk, 'get_site' ) ? $sdk->get_site() : null;
				if ( is_object( $site ) ) {
					if ( isset( $site->trial_plan_id ) && $site->trial_plan_id !== null ) {
						$trial_plan_id = trim( (string) $site->trial_plan_id );
					}
					if ( isset( $site->trial_ends ) ) {
						$norm_end = self::normalize_utc_datetime( $site->trial_ends );
						if ( $norm_end !== null ) {
							$trial_ends = $norm_end;
						}
					}
				}
			} catch ( \Throwable $e ) {
				// Read-only view stays fail-closed without throwing into admin HTML.
			}
		}

		$persisted        = $this->repository->get();
		$persisted_status = LicenseStatus::normalize_status( (string) ( $persisted['status'] ?? LicenseStatus::FREE ) );
		$entitlement      = $this->resolver->resolve();
		$is_trial_ok      = $eligibility['trial_active']
			&& $trial_plan_id === FreemiusLicenseProvider::PREMIUM_PLAN_ID
			&& $trial_ends !== null;

		if ( $is_trial_ok ) {
			$end_ts = LicenseRepository::parse_utc_timestamp( $trial_ends );
			if ( $end_ts !== null && $end_ts > $now_ts ) {
				$remaining_text = self::format_remaining_utc( $end_ts - $now_ts );
			} else {
				$is_trial_ok = false;
			}
		}

		$ui_state = 'ineligible';
		if ( ! $is_valid_channel || $eligibility['reason'] === 'channel_invalid' ) {
			$ui_state = 'channel_invalid';
		} elseif ( $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
			$ui_state = 'isolated';
		} elseif (
			! $eligibility['sdk_ready']
			|| in_array(
				$eligibility['reason'],
				array( 'sdk_unavailable', 'sdk_read_failed', 'trial_plan_unavailable' ),
				true
			)
		) {
			$ui_state = 'sdk_unavailable';
		} elseif ( $is_trial_ok ) {
			$ui_state = 'trial_active';
		} elseif ( $eligibility['reason'] === 'pending_activation' ) {
			$ui_state = 'pending_activation';
		} elseif ( in_array( $eligibility['reason'], array( 'not_opted_in', 'anonymous_mode' ), true ) ) {
			$ui_state = 'not_opted_in';
		} elseif ( $eligibility['is_paying'] || $eligibility['reason'] === 'already_paid' ) {
			$ui_state = 'paid_active';
		} elseif ( $eligibility['reason'] === 'existing_provider_protected' ) {
			$ui_state = 'existing_provider_protected';
		} elseif ( $eligibility['reason'] === 'remote_sync_unverified' ) {
			$ui_state = 'remote_sync_unverified';
		} elseif (
			$eligibility['reason'] === 'trial_already_utilized'
			|| $persisted_status === LicenseStatus::TRIAL_EXPIRED
			|| ( $eligibility['trial_active'] && ! $is_trial_ok )
		) {
			$ui_state = 'trial_expired';
		} elseif ( in_array( $eligibility['reason'], array( 'sandbox_required_live_detected', 'sandbox_mode_unverified' ), true ) ) {
			$ui_state = 'sandbox_blocked';
		} elseif ( $eligibility['reason'] === 'trial_start_in_progress' ) {
			$ui_state = 'in_progress';
		} elseif ( $eligibility['eligible'] ) {
			$ui_state = 'eligible';
		}

		$can_urls = $is_valid_channel && $channel === UpdateGuard::CHANNEL_GLOBAL_PRO && $fm_provider->is_ready();
		$env_mode = ( $is_valid_channel && $channel === UpdateGuard::CHANNEL_GLOBAL_PRO && $sdk !== null )
			? FreemiusBootstrap::environment_mode( $sdk )
			: 'unknown';

		return array(
			'ui_state'              => $ui_state,
			'eligible'              => $eligibility['eligible'],
			'reason'                => $eligibility['reason'],
			'message'               => $eligibility['message'],
			'diagnostic_message'    => ! $eligibility['sdk_ready'] ? $fm_provider->unavailable_diagnostic_reason() : '',
			'channel'               => $channel,
			'sdk_ready'             => $eligibility['sdk_ready'],
			'environment_mode'      => $env_mode,
			'sdk_version'           => FreemiusBootstrap::sdk_version(),
			'sandbox_guard_enabled' => FreemiusBootstrap::is_sandbox_e2e_guard_enabled(),
			'is_opted_in'           => $eligibility['is_opted_in'],
			'is_anonymous'          => $eligibility['is_anonymous'],
			'is_pending_activation' => $eligibility['is_pending_activation'],
			'trial_active'          => $is_trial_ok,
			'trial_utilized'        => $eligibility['trial_utilized'],
			'is_paying'             => $eligibility['is_paying'],
			'plan_id'               => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
			'plan_name'             => $eligibility['plan_name'],
			'trial_days'            => self::EXPECTED_TRIAL_DAYS,
			'trial_plan_id'         => $trial_plan_id,
			'trial_ends'            => $trial_ends,
			'remaining_display'     => $remaining_text,
			'activation_url'        => $can_urls ? $fm_provider->get_activation_url() : '',
			'upgrade_url'           => $can_urls ? $fm_provider->get_upgrade_url() : '',
			'account_url'           => $can_urls ? $fm_provider->get_account_url() : '',
			'entitlement_status'    => (string) ( $entitlement['status'] ?? LicenseStatus::FREE ),
		);
	}

	/**
	 * Re-read live Freemius SDK state after `start_trial()` and verify all
	 * cardless trial invariants fail-closed before granting Premium entitlement.
	 *
	 * @return array{ok:bool,reason:string,message:string,normalized:array<string,mixed>}
	 */
	private function verify_active_trial_state( object $sdk ): array {
		try {
			$is_reg_trial = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered( true ) : false;
			$is_anon      = method_exists( $sdk, 'is_anonymous' ) ? (bool) $sdk->is_anonymous() : false;
			$is_pending   = method_exists( $sdk, 'is_pending_activation' ) ? (bool) $sdk->is_pending_activation() : false;
			$is_paying    = method_exists( $sdk, 'is_paying' ) ? (bool) $sdk->is_paying() : false;
			$is_trial     = method_exists( $sdk, 'is_trial' ) ? (bool) $sdk->is_trial() : false;
			$can_premium  = method_exists( $sdk, 'can_use_premium_code' ) ? (bool) $sdk->can_use_premium_code() : false;
			$user         = method_exists( $sdk, 'get_user' ) ? $sdk->get_user() : null;
			$site         = method_exists( $sdk, 'get_site' ) ? $sdk->get_site() : null;
		} catch ( \Throwable $e ) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_sdk_read_failed',
				'message'    => __( 'Failed to verify trial status from Freemius SDK.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		$has_valid_user = is_object( $user )
			&& ( ! isset( $user->id )
				|| ( is_scalar( $user->id ) && trim( (string) $user->id ) !== '' && (string) $user->id !== '0' ) );

		if (
			! $is_reg_trial
			|| $is_anon
			|| $is_pending
			|| $is_paying
			|| ! $is_trial
			|| ! $can_premium
			|| ! $has_valid_user
			|| ! is_object( $site )
		) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_trial_inactive',
				'message'    => __( 'Freemius SDK did not confirm an active trial after request. Premium remains inactive.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		if ( isset( $site->plugin_id ) && $site->plugin_id !== null && trim( (string) $site->plugin_id ) !== '' ) {
			if ( trim( (string) $site->plugin_id ) !== FreemiusLicenseProvider::PRODUCT_ID ) {
				return array(
					'ok'         => false,
					'reason'     => 'post_start_product_mismatch',
					'message'    => __( 'Freemius trial product ID mismatch.', 'archondigital-autoblog' ),
					'normalized' => array(),
				);
			}
		}

		$site_active      = ! isset( $site->is_active ) || (bool) $site->is_active;
		$site_uninstalled = ! empty( $site->is_uninstalled );
		if ( ! $site_active || $site_uninstalled ) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_site_inactive',
				'message'    => __( 'Freemius site record is inactive after trial start.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		$trial_plan_id = isset( $site->trial_plan_id ) && $site->trial_plan_id !== null
			? trim( (string) $site->trial_plan_id )
			: '';
		if ( $trial_plan_id !== FreemiusLicenseProvider::PREMIUM_PLAN_ID ) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_wrong_plan',
				'message'    => __( 'Freemius trial plan ID does not match the official Premium plan.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		$fm         = $this->create_freemius_provider();
		$normalized = $fm->normalize_from_sdk( $sdk, 'get_status' );

		if (
			empty( $normalized['ok'] )
			|| ( $normalized['status'] ?? '' ) !== LicenseStatus::TRIAL_ACTIVE
			|| ( $normalized['plan'] ?? '' ) !== LicenseStatus::PLAN_TRIAL_30D
			|| ( $normalized['license_type'] ?? '' ) !== LicenseStatus::TYPE_TRIAL
			|| empty( $normalized['server_issued'] )
			|| ! array_key_exists( 'trial_started_at', $normalized )
			|| $normalized['trial_started_at'] !== null
		) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_normalization_failed',
				'message'    => isset( $normalized['message'] ) && is_string( $normalized['message'] ) && $normalized['message'] !== ''
					? $normalized['message']
					: __( 'Freemius trial state did not pass validation.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		$now_ts = $this->now();
		$end_ts = LicenseRepository::parse_utc_timestamp( $normalized['expires_at'] ?? null );
		if (
			$end_ts === null
			|| $end_ts <= $now_ts
			|| ( $end_ts - $now_ts ) > ( self::EXACT_TRIAL_SECONDS + self::FUTURE_SKEW_SECONDS )
		) {
			return array(
				'ok'         => false,
				'reason'     => 'post_start_invalid_trial_ends',
				'message'    => __( 'Freemius trial expiration window is invalid or outside the 30-day policy.', 'archondigital-autoblog' ),
				'normalized' => array(),
			);
		}

		return array(
			'ok'         => true,
			'reason'     => 'verified',
			'message'    => __( 'Freemius trial verified.', 'archondigital-autoblog' ),
			'normalized' => $normalized,
		);
	}

	/**
	 * Resolve and strictly validate Premium Plan `86806` for a 30-day cardless trial.
	 *
	 * Guards Freemius SDK 2.13.5 `_get_plan_by_id()` / `_sync_plans()` at the
	 * integration boundary without modifying vendor SDK files or suppressing
	 * unrelated PHP errors globally.
	 *
	 * @return array{ok:bool,plan_name:string,reason:string,message:string}
	 */
	private function resolve_eligible_trial_plan( object $sdk, bool $allow_sync = true ): array {
		if ( ! method_exists( $sdk, '_get_plan_by_id' ) ) {
			Logger::warning(
				'license',
				'Freemius SDK plan lookup method unavailable.',
				array(
					'channel'    => FreemiusBootstrap::resolve_channel( $this->channel_override ),
					'plan_id'    => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
					'allow_sync' => $allow_sync,
				)
			);
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_plan_unavailable',
				'message'   => __( 'Freemius SDK plan lookup is unavailable.', 'archondigital-autoblog' ),
			);
		}

		$plan        = false;
		$sdk_warning = null;

		// Freemius SDK 2.13.5 `_get_plan_by_id()` iterates `$this->_plans` with `foreach()`
		// without guarding `is_array($this->_plans)`. When `_sync_plans()` fails or
		// `$allow_sync = false` and `$_plans === false`, catch only that narrow SDK warning.
		set_error_handler(
			static function ( int $errno, string $errstr, string $errfile = '', int $errline = 0 ) use ( &$sdk_warning ): bool {
				unset( $errline );
				$is_warning  = in_array( $errno, array( E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE ), true );
				$norm_file   = str_replace( '\\', '/', $errfile );
				$in_freemius = strpos( $norm_file, '/vendor/freemius/' ) !== false;
				$is_foreach  = stripos( $errstr, 'foreach()' ) !== false;

				if ( $is_warning && ( $in_freemius || $is_foreach ) ) {
					$sdk_warning = $errstr;
					return true;
				}

				return false;
			}
		);

		try {
			$plan = $sdk->_get_plan_by_id( FreemiusLicenseProvider::PREMIUM_PLAN_ID, $allow_sync );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'license',
				'Freemius plan lookup threw an exception.',
				array(
					'channel'    => FreemiusBootstrap::resolve_channel( $this->channel_override ),
					'plan_id'    => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
					'allow_sync' => $allow_sync,
					'exception'  => get_class( $e ),
					'exception_code' => (string) $e->getCode(),
				)
			);
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_plan_unavailable',
				'message'   => __( 'Unable to load the Freemius Premium trial plan.', 'archondigital-autoblog' ),
			);
		} finally {
			restore_error_handler();
		}

		if ( ! is_object( $plan ) || trim( (string) ( $plan->id ?? '' ) ) !== FreemiusLicenseProvider::PREMIUM_PLAN_ID ) {
			Logger::warning(
				'license',
				'Freemius Premium plan unavailable during trial eligibility lookup.',
				array(
					'channel'              => FreemiusBootstrap::resolve_channel( $this->channel_override ),
					'plan_id'              => FreemiusLicenseProvider::PREMIUM_PLAN_ID,
					'allow_sync'           => $allow_sync,
					'returned_type'        => gettype( $plan ),
					'sdk_warning_category' => $sdk_warning !== null ? 'sdk_plan_warning' : '',
				)
			);
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_plan_unavailable',
				'message'   => __( 'Official Freemius Premium plan (86806) was not found.', 'archondigital-autoblog' ),
			);
		}

		$plan_name = isset( $plan->name ) && is_string( $plan->name ) ? trim( $plan->name ) : '';
		if (
			$plan_name === ''
			|| strtolower( $plan_name ) === 'free'
			|| ( method_exists( $plan, 'is_free' ) && $plan->is_free() )
		) {
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_plan_invalid',
				'message'   => __( 'Freemius Premium plan metadata is invalid for trial activation.', 'archondigital-autoblog' ),
			);
		}

		if ( method_exists( $plan, 'has_trial' ) && ! $plan->has_trial() ) {
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_not_supported_by_plan',
				'message'   => __( 'The Freemius Premium plan does not currently offer a trial.', 'archondigital-autoblog' ),
			);
		}

		$trial_period = isset( $plan->trial_period ) && is_numeric( $plan->trial_period )
			? (int) $plan->trial_period
			: 0;
		if ( $trial_period !== self::EXPECTED_TRIAL_DAYS ) {
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_duration_mismatch',
				'message'   => __( 'Freemius plan trial duration does not match the authorized 30-day trial policy.', 'archondigital-autoblog' ),
			);
		}

		$require_payment = isset( $plan->is_require_subscription )
			? self::is_truthy_sdk_flag( $plan->is_require_subscription )
			: false;
		if ( $require_payment ) {
			return array(
				'ok'        => false,
				'plan_name' => '',
				'reason'    => 'trial_requires_payment',
				'message'   => __( 'Freemius plan configuration requires payment details and does not match cardless trial policy.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'        => true,
			'plan_name' => $plan_name,
			'reason'    => 'ok',
			'message'   => '',
		);
	}

	private function now(): int {
		return $this->clock !== null ? (int) call_user_func( $this->clock ) : time();
	}

	/**
	 * Construct FreemiusLicenseProvider via production singleton defaults
	 * unless guarded CLI test overrides were explicitly injected.
	 */
	private function create_freemius_provider(): FreemiusLicenseProvider {
		if (
			$this->is_test_instance
			&& ( $this->sdk !== null || $this->clock !== null || $this->channel_override !== null )
			&& EntitlementResolver::can_create_test_fixture()
		) {
			return new FreemiusLicenseProvider(
				$this->sdk,
				array(),
				$this->clock,
				$this->channel_override
			);
		}

		return new FreemiusLicenseProvider();
	}

	private function resolve_sdk(): ?object {
		if ( ! FreemiusBootstrap::is_valid_channel( $this->channel_override ) ) {
			return null;
		}

		if ( FreemiusBootstrap::resolve_channel( $this->channel_override ) === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			return null;
		}

		if ( $this->sdk !== null ) {
			return $this->sdk;
		}

		if ( ! FreemiusBootstrap::is_initialized() ) {
			return null;
		}

		$sdk = function_exists( 'ada_fs' ) ? ada_fs() : FreemiusBootstrap::instance();
		return is_object( $sdk ) ? $sdk : null;
	}

	private function has_active_paid_license_object( $license ): bool {
		if ( ! is_object( $license ) ) {
			return false;
		}
		if ( ! empty( $license->is_cancelled ) ) {
			return false;
		}
		if ( method_exists( $license, 'is_expired' ) && $license->is_expired() ) {
			return false;
		}
		if ( method_exists( $license, 'is_valid' ) && ! $license->is_valid() ) {
			return false;
		}
		if ( method_exists( $license, 'is_active' ) && ! $license->is_active() ) {
			return false;
		}
		return true;
	}

	private function lock_key(): string {
		return self::LOCK_OPTION_PREFIX . substr( $this->current_site_hash(), 0, 24 );
	}

	private function current_site_hash(): string {
		return LicenseRepository::current_site_hash( $this->site_url_override );
	}

	private function has_active_db_lock( string $lock_key, int $now_ts ): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$this->flush_option_cache( $lock_key );
		$row = get_option( $lock_key, null );
		return is_array( $row )
			&& isset( $row['expires_at'] )
			&& is_numeric( $row['expires_at'] )
			&& (int) $row['expires_at'] > $now_ts;
	}

	/**
	 * Acquire an atomic option-based concurrency lock (`add_option`), with
	 * compare-and-delete (CAS) expired/corrupt lock recovery via `$wpdb->prepare`.
	 */
	private function acquire_db_lock( string $lock_key, string $site_hash, int $now_ts ): ?string {
		if ( ! function_exists( 'add_option' ) ) {
			return null;
		}

		try {
			$owner = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return null;
		}

		$payload = array(
			'owner'       => $owner,
			'acquired_at' => $now_ts,
			'expires_at'  => $now_ts + self::LOCK_TTL_SECONDS,
			'site_hash'   => $site_hash,
		);

		$this->flush_option_cache( $lock_key );
		if ( add_option( $lock_key, $payload, '', false ) ) {
			return $owner;
		}

		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}

		$this->flush_option_cache( $lock_key );
		$existing = get_option( $lock_key, null );
		if (
			is_array( $existing )
			&& isset( $existing['expires_at'] )
			&& is_numeric( $existing['expires_at'] )
			&& (int) $existing['expires_at'] > $now_ts
		) {
			return null;
		}

		// Stale or corrupt lock observed: perform compare-and-delete against observed value only.
		if ( ! $this->cas_delete_option( $lock_key, $existing ) ) {
			return null;
		}

		$this->flush_option_cache( $lock_key );
		return add_option( $lock_key, $payload, '', false ) ? $owner : null;
	}

	private function release_db_lock( string $lock_key, ?string $owner ): void {
		if ( $owner === null || $owner === '' || ! function_exists( 'get_option' ) ) {
			return;
		}

		$this->flush_option_cache( $lock_key );
		$current = get_option( $lock_key, null );
		if (
			! is_array( $current )
			|| ! isset( $current['owner'] )
			|| ! is_string( $current['owner'] )
			|| ! hash_equals( $owner, $current['owner'] )
		) {
			return;
		}

		$this->cas_delete_option( $lock_key, $current );
	}

	/**
	 * Compare-and-delete `$lock_key` ONLY when the stored DB row still equals `$expected_value`.
	 *
	 * @param mixed $expected_value
	 */
	private function cas_delete_option( string $lock_key, $expected_value ): bool {
		global $wpdb;

		if (
			isset( $wpdb )
			&& is_object( $wpdb )
			&& ! empty( $wpdb->options )
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'query' )
		) {
			$serialized = function_exists( 'maybe_serialize' )
				? maybe_serialize( $expected_value )
				: ( is_string( $expected_value ) ? $expected_value : serialize( $expected_value ) );

			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					$lock_key,
					$serialized
				)
			);
			$this->flush_option_cache( $lock_key );

			return is_int( $deleted ) && $deleted === 1;
		}

		if ( function_exists( 'delete_option' ) ) {
			$ok = (bool) delete_option( $lock_key );
			$this->flush_option_cache( $lock_key );
			return $ok;
		}

		return false;
	}

	private function flush_option_cache( string $option_key ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * @param mixed $value
	 */
	private static function is_truthy_sdk_flag( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (int) $value === 1;
		}
		if ( is_string( $value ) ) {
			$norm = strtolower( trim( $value ) );
			return in_array( $norm, array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}

	/**
	 * @param mixed $value
	 */
	private static function normalize_utc_datetime( $value ): ?string {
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

	private static function format_remaining_utc( int $diff_seconds ): string {
		$rem_days  = (int) floor( $diff_seconds / 86400 );
		$rem_hours = (int) floor( ( $diff_seconds % 86400 ) / 3600 );
		if ( $rem_days > 0 || $rem_hours > 0 ) {
			return sprintf(
				/* translators: 1: days remaining, 2: hours remaining */
				__( '%1$d days, %2$d hours remaining (verified UTC)', 'archondigital-autoblog' ),
				$rem_days,
				$rem_hours
			);
		}

		$rem_minutes = max( 1, (int) floor( $diff_seconds / 60 ) );
		return sprintf(
			/* translators: %d: minutes remaining */
			__( '%d minutes remaining (verified UTC)', 'archondigital-autoblog' ),
			$rem_minutes
		);
	}

	private function error_code_for_reason( string $reason ): string {
		switch ( $reason ) {
			case 'channel_invalid':
			case 'channel_indonesia_pro_isolated':
			case 'channel_not_global_pro':
			case 'sdk_unavailable':
			case 'sandbox_required_live_detected':
			case 'sandbox_mode_unverified':
				return LicenseStatus::ERROR_PROVIDER_UNAVAILABLE;

			case 'remote_sync_unverified':
			case 'pending_activation':
			case 'post_start_trial_inactive':
			case 'post_start_product_mismatch':
			case 'post_start_site_inactive':
			case 'post_start_wrong_plan':
			case 'post_start_normalization_failed':
			case 'post_start_invalid_trial_ends':
			case 'post_start_sdk_read_failed':
				return LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT;

			default:
				return LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE;
		}
	}

	/**
	 * @param array<string,mixed> $eligibility
	 * @return array<string,mixed>
	 */
	private function failure_result(
		string $reason,
		string $message,
		string $error_code,
		array $eligibility
	): array {
		return array(
			'ok'          => false,
			'started'     => false,
			'status'      => ! empty( $eligibility['trial_active'] ) ? LicenseStatus::TRIAL_ACTIVE : LicenseStatus::FREE,
			'error_code'  => $error_code,
			'reason'      => $reason,
			'message'     => $message,
			'eligibility' => $eligibility,
			'state'       => $this->repository->get(),
			'entitlement' => $this->resolver->resolve(),
		);
	}
}
