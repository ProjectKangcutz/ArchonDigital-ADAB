<?php
/**
 * Stage 8C-3E: Comprehensive Licensing Audit, Defect Fixes & E2E Contract Regression Suite.
 *
 * Verifies:
 * - S8E-01..03: `unverified_local` Freemius validate() preserves existing `verified_at`
 *               (never extends 7-day offline TTL indefinitely), expires cleanly after
 *               604800s (`offline_cache_expired`), and never overwrites protected
 *               `archondigital` state or encrypted instance tokens.
 * - S8E-04:     `EntitlementResolver::evaluate_state()` strictly rejects Freemius
 *               Lifetime records carrying any non-null `expires_at` (`lifetime_invalid_expiry`)
 *               and allows valid Lifetime records with `expires_at === null`.
 * - S8E-05:     Cancelled and disabled-features Freemius Lifetime snapshots preserve
 *               `license_type === 'lifetime'` instead of coercing to `annual`.
 * - S8E-06:     `LicenseCronScheduler::run_sync()` enforces explicit channel pre-flight
 *               isolation for `freemius` on `indonesia_pro`, `wp_org_free`, and invalid
 *               channels without calling `validate()` or polluting cooldown backoff.
 * - S8E-07:     E2E-01 unregistered, pending email activation, and repeated
 *               `after_account_connection` callbacks remain Free with zero `start_trial()`
 *               or `_sync_licenses()` calls.
 * - S8E-08:     E2E-02 post-lock TOCTOU guard blocks `start_trial()` if SDK flips from
 *               sandbox to live inside the lock while `ADAB_FREEMIUS_REQUIRE_SANDBOX=1`.
 * - S8E-09:     E2E-03A/B all 4 official paid combos (1-site/5-site Annual/Lifetime),
 *               quota exceeded rejected, and unlimited quota rejected.
 * - S8E-10:     E2E-04 duplicate `after_license_change` / `after_account_plan_sync`
 *               idempotency, zero `start_trial()` / `_sync_licenses()`, and recursion guard.
 * - S8E-11:     E2E-05 Annual renewal recovers cleanly from `expired` state when
 *               verified remote sync confirms HTTP 2xx active paid license; grace capped
 *               strictly to 604800s.
 * - S8E-12:     E2E-06 honest local-only disconnect (`remote_slot_released === false`)
 *               preserving `legacy_woocommerce` summary, plus `UpdateGuard` suppression
 *               on `global_pro`, `indonesia_pro`, and invalid channel.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusSyncListener;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '25 Stage 8C-3E E2E Validation & Defect Regressions' );

$fixed_now        = 1790000000;
$mutable_now      = $fixed_now;
$clock_fn         = static function () use ( &$mutable_now ): int {
	return $mutable_now;
};
$repo             = new LicenseRepository();
$orig_opt         = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt    = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$orig_cooldown    = get_option( LicenseCronScheduler::COOLDOWN_OPTION, null );
$orig_lock        = get_transient( LicenseCronScheduler::LOCK_TRANSIENT );
$orig_env_raw     = getenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' );
$test_secrets     = new SecretManager( str_repeat( 'e5', 32 ) );
$site_hash        = LicenseRepository::current_site_hash();
$trial_lock_key   = FreemiusTrialService::LOCK_OPTION_PREFIX . substr( $site_hash, 0, 24 );
$orig_trial_lock  = get_option( $trial_lock_key, null );
$annual_future    = gmdate( 'Y-m-d H:i:s', $fixed_now + 365 * 86400 );
$trial_future     = gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS - 600 );

$restore_env = static function () use ( $orig_env_raw ): void {
	if ( $orig_env_raw === false ) {
		putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' );
	} else {
		putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX=' . $orig_env_raw );
	}
};

$make_license_obj = static function ( array $overrides = array() ) use ( $annual_future ): object {
	$defaults = array(
		'id'                => '9001',
		'plan_id'           => '86806',
		'pricing_id'        => '136458',
		'quota'             => 1,
		'activated'         => 1,
		'activated_local'   => 0,
		'is_free_localhost' => false,
		'is_unlimited'      => false,
		'is_cancelled'      => false,
		'is_active'         => true,
		'is_lifetime'       => false,
		'is_expired'        => false,
		'is_valid'          => true,
		'features_enabled'  => true,
		'is_block_features' => false,
		'expiration'        => $annual_future,
		'secret_key'        => 'sk_test_0000_0000_0000_8e3e',
	);
	$cfg = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		public $id;
		public $plan_id;
		public $pricing_id;
		public $quota;
		public $activated;
		public $activated_local;
		public $is_free_localhost;
		public $is_cancelled;
		public $is_block_features;
		public $expiration;
		public $secret_key;
		private bool $active;
		private bool $lifetime;
		private bool $expired;
		private bool $valid;
		private bool $features_enabled;
		private bool $unlimited;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->id                = $cfg['id'];
			$this->plan_id           = $cfg['plan_id'];
			$this->pricing_id        = $cfg['pricing_id'];
			$this->quota             = $cfg['quota'];
			$this->activated         = $cfg['activated'];
			$this->activated_local   = $cfg['activated_local'];
			$this->is_free_localhost = $cfg['is_free_localhost'];
			$this->is_cancelled      = $cfg['is_cancelled'];
			$this->is_block_features = $cfg['is_block_features'];
			$this->expiration        = $cfg['expiration'];
			$this->secret_key        = $cfg['secret_key'];
			$this->active            = (bool) $cfg['is_active'];
			$this->lifetime          = (bool) $cfg['is_lifetime'];
			$this->expired           = (bool) $cfg['is_expired'];
			$this->valid             = (bool) $cfg['is_valid'];
			$this->features_enabled  = (bool) $cfg['features_enabled'];
			$this->unlimited         = (bool) $cfg['is_unlimited'];
		}
		public function is_active(): bool { return $this->active; }
		public function is_lifetime(): bool { return $this->lifetime; }
		public function is_expired(): bool { return $this->expired; }
		public function is_valid(): bool { return $this->valid; }
		public function is_features_enabled(): bool { return $this->features_enabled; }
		public function is_unlimited(): bool { return $this->unlimited; }
		public function total_activations(): int { return (int) $this->activated + (int) $this->activated_local; }
	};
};

$make_sdk = static function ( array $overrides = array() ) use ( $trial_future ): object {
	$defaults = array(
		'plugin_id'                => '49149',
		'is_payments_sandbox'      => true,
		'is_live'                  => false,
		'is_anonymous'             => false,
		'is_pending_activation'    => false,
		'is_registered'            => true,
		'is_registered_trial'      => true,
		'is_paying'                => false,
		'is_free_plan'             => true,
		'has_active_valid_license' => false,
		'can_use_premium'          => false,
		'is_trial'                 => false,
		'is_trial_utilized'        => false,
		'user'                     => (object) array( 'id' => 920, 'email' => 'e2e@example.org' ),
		'site'                     => (object) array(
			'id'             => 720,
			'plugin_id'      => '49149',
			'is_active'      => true,
			'is_uninstalled' => false,
			'trial_plan_id'  => null,
			'trial_ends'     => null,
		),
		'plan'                     => (object) array(
			'id'                      => '86806',
			'name'                    => 'premium',
			'title'                   => 'Premium',
			'trial_period'            => 30,
			'is_require_subscription' => false,
		),
		'license_obj'              => null,
		'on_sync'                  => null,
		'sync_return'              => array(),
		'on_start_trial'           => null,
		'sync_calls'               => 0,
		'start_trial_calls'        => 0,
		'trial_future'             => $trial_future,
	);
	$cfg = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		/** @var array<string,mixed> */
		public array $cfg;
		public int $sync_calls = 0;
		public int $start_trial_calls = 0;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->cfg = $cfg;
		}
		public function get_id(): string { return (string) $this->cfg['plugin_id']; }
		public function is_payments_sandbox(): bool { return (bool) $this->cfg['is_payments_sandbox']; }
		public function is_live(): bool { return (bool) $this->cfg['is_live']; }
		public function is_anonymous(): bool { return (bool) $this->cfg['is_anonymous']; }
		public function is_pending_activation(): bool { return (bool) $this->cfg['is_pending_activation']; }
		public function is_registered( bool $include_trial = false ): bool {
			return $include_trial ? (bool) $this->cfg['is_registered_trial'] : (bool) $this->cfg['is_registered'];
		}
		public function is_paying(): bool { return (bool) $this->cfg['is_paying']; }
		public function is_free_plan(): bool { return (bool) $this->cfg['is_free_plan']; }
		public function has_active_valid_license(): bool { return (bool) $this->cfg['has_active_valid_license']; }
		public function can_use_premium_code(): bool { return (bool) $this->cfg['can_use_premium']; }
		public function is_trial(): bool { return (bool) $this->cfg['is_trial']; }
		public function is_trial_utilized(): bool { return (bool) $this->cfg['is_trial_utilized']; }
		public function get_user() { return $this->cfg['user']; }
		public function get_site() { return $this->cfg['site']; }
		public function _get_license() { return $this->cfg['license_obj']; }
		public function _get_plan_by_id( string $plan_id, bool $sync = true ) {
			unset( $sync );
			return $plan_id === '86806' ? $this->cfg['plan'] : false;
		}
		public function start_trial( string $plan_name, bool $is_require_payment = false ) {
			$this->start_trial_calls++;
			if ( is_callable( $this->cfg['on_start_trial'] ) ) {
				return call_user_func( $this->cfg['on_start_trial'], $this, $plan_name, $is_require_payment );
			}
			$this->cfg['is_trial']            = true;
			$this->cfg['can_use_premium']     = true;
			$this->cfg['site']->trial_plan_id = '86806';
			$this->cfg['site']->trial_ends    = $this->cfg['trial_future'];
			return true;
		}
		public function _sync_licenses() {
			$this->sync_calls++;
			if ( is_callable( $this->cfg['on_sync'] ) ) {
				return call_user_func( $this->cfg['on_sync'], $this );
			}
			return $this->cfg['sync_return'];
		}
	};
};

try {
	// S8E-01 & S8E-02: unverified_local Freemius validate() MUST NOT extend offline TTL verified_at,
	// and MUST fail closed once 604800s elapse since original verified_at.
	$mutable_now = $fixed_now;
	$repo->clear( true );
	$t0_str = gmdate( 'Y-m-d H:i:s', $fixed_now );
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
			'server_issued'       => true,
			'expires_at'          => $annual_future,
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => $t0_str,
			'last_check_at'       => $t0_str,
			'site_hash'           => $site_hash,
		)
	);
	$cached_lic = $make_license_obj( array( 'expiration' => $annual_future ) );
	$unver_sdk  = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $cached_lic,
			'sync_return'              => array(), // SDK returns cached array without HTTP 2xx proof -> unverified_local.
		)
	);
	$fs_unver_prov = new FreemiusLicenseProvider( $unver_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$resolver_e    = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn );
	$mgr_unver     = new LicenseManager( $repo, array( $fs_unver_prov ), $resolver_e, $clock_fn, $test_secrets );

	$mutable_now = $fixed_now + 3600; // +1h still within 7-day offline TTL.
	$val_within  = $mgr_unver->validate( LicenseStatus::PROVIDER_FREEMIUS );
	$state_1h    = $repo->get();
	$runner->assert(
		! empty( $val_within['ok'] )
			&& ( $state_1h['verified_at'] ?? '' ) === $t0_str
			&& $unver_sdk->sync_calls === 1,
		'S8E-01. unverified_local Freemius validate() preserves original verified_at instead of extending offline TTL'
	);

	$mutable_now = $fixed_now + EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS + 1; // +7d 1s -> expired!
	$val_expired = $mgr_unver->validate( LicenseStatus::PROVIDER_FREEMIUS );
	$state_exp   = $repo->get();
	$eval_exp    = $resolver_e->evaluate_state( $state_exp, $mutable_now );
	$runner->assert(
		empty( $val_expired['ok'] )
			&& ( $val_expired['error_code'] ?? '' ) === LicenseStatus::ERROR_INVALID_RESPONSE
			&& ( $state_exp['verified_at'] ?? '' ) === $t0_str
			&& empty( $eval_exp['is_premium'] )
			&& ( $eval_exp['reason'] ?? '' ) === 'offline_cache_expired',
		'S8E-02. unverified_local Freemius validate() after 604800s fails closed with offline_cache_expired and preserves verified_at'
	);

	// S8E-03: unverified_local Freemius validate() refuses to overwrite protected archondigital state & token.
	$mutable_now = $fixed_now;
	$repo->clear( true );
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'activation_id'       => 'act_ad_protected',
			'server_issued'       => true,
			'expires_at'          => $annual_future,
			'offline_ttl_seconds' => 86400,
			'verified_at'         => $t0_str,
			'last_check_at'       => $t0_str,
			'site_hash'           => $site_hash,
		)
	);
	$repo->save_instance_token( 'tok_ad_protected_secret', 'act_ad_protected', $site_hash, $test_secrets );
	$res_prot   = $mgr_unver->validate( LicenseStatus::PROVIDER_FREEMIUS );
	$after_prot = $repo->get();
	$runner->assert(
		empty( $res_prot['ok'] )
			&& ( $res_prot['error_code'] ?? '' ) === LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT
			&& ( $after_prot['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& $repo->get_instance_token( $site_hash, $test_secrets ) === 'tok_ad_protected_secret',
		'S8E-03. unverified_local Freemius validate() refuses to overwrite protected archondigital state or instance token'
	);

	// S8E-04: EntitlementResolver rejects Freemius Lifetime with non-null expires_at, allows null.
	$lt_bad_expiry = array(
		'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
		'status'              => LicenseStatus::ACTIVE,
		'license_type'        => LicenseStatus::TYPE_LIFETIME,
		'plan'                => LicenseStatus::PLAN_PRO_LIFETIME,
		'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
		'server_issued'       => true,
		'expires_at'          => $annual_future,
		'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
		'verified_at'         => $t0_str,
		'site_hash'           => $site_hash,
	);
	$lt_good_null = array_merge( $lt_bad_expiry, array( 'expires_at' => null ) );
	$eval_lt_bad  = $resolver_e->evaluate_state( $lt_bad_expiry, $fixed_now );
	$eval_lt_good = $resolver_e->evaluate_state( $lt_good_null, $fixed_now );
	$runner->assert(
		empty( $eval_lt_bad['is_premium'] )
			&& ( $eval_lt_bad['reason'] ?? '' ) === 'lifetime_invalid_expiry'
			&& ! empty( $eval_lt_good['is_premium'] )
			&& ( $eval_lt_good['license_type'] ?? '' ) === LicenseStatus::TYPE_LIFETIME,
		'S8E-04. EntitlementResolver strictly denies Freemius Lifetime with non-null expires_at and permits null'
	);

	// S8E-05: Cancelled and disabled-features Freemius Lifetime licenses preserve TYPE_LIFETIME.
	$lt_cancelled_sdk = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $make_license_obj(
				array(
					'is_lifetime'  => true,
					'expiration'   => null,
					'is_cancelled' => true,
					'is_active'    => false,
				)
			),
		)
	);
	$lt_disabled_sdk = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $make_license_obj(
				array(
					'is_lifetime'      => true,
					'expiration'       => null,
					'features_enabled' => false,
				)
			),
		)
	);
	$lt_cancel_res  = ( new FreemiusLicenseProvider( $lt_cancelled_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$lt_disable_res = ( new FreemiusLicenseProvider( $lt_disabled_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$runner->assert(
		empty( $lt_cancel_res['ok'] )
			&& ( $lt_cancel_res['status'] ?? '' ) === LicenseStatus::REVOKED
			&& ( $lt_cancel_res['license_type'] ?? '' ) === LicenseStatus::TYPE_LIFETIME
			&& empty( $lt_disable_res['ok'] )
			&& ( $lt_disable_res['status'] ?? '' ) === LicenseStatus::REVOKED
			&& ( $lt_disable_res['license_type'] ?? '' ) === LicenseStatus::TYPE_LIFETIME,
		'S8E-05. Cancelled and disabled-features Freemius Lifetime licenses preserve license_type === lifetime'
	);

	// S8E-06: LicenseCronScheduler::run_sync() skips Freemius on invalid/indonesia_pro/wp_org_free without calling validate or polluting cooldown.
	delete_option( LicenseCronScheduler::COOLDOWN_OPTION );
	delete_transient( LicenseCronScheduler::LOCK_TRANSIENT );
	$repo->clear( true );
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'server_issued'       => true,
			'expires_at'          => $annual_future,
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => $t0_str,
			'last_check_at'       => $t0_str,
			'site_hash'           => $site_hash,
		)
	);
	$cron_sdk = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $cached_lic,
		)
	);
	$cron_mgr     = new LicenseManager( $repo, array( new FreemiusLicenseProvider( $cron_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ), $resolver_e, $clock_fn );
	$cron_invalid = LicenseCronScheduler::run_sync( $cron_mgr, $repo, null, $clock_fn, 'bad_channel' );
	$cron_id      = LicenseCronScheduler::run_sync( $cron_mgr, $repo, null, $clock_fn, UpdateGuard::CHANNEL_INDONESIA_PRO );
	$cron_wporg   = LicenseCronScheduler::run_sync( $cron_mgr, $repo, null, $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$runner->assert(
		empty( $cron_invalid['ok'] ) && ( $cron_invalid['outcome'] ?? '' ) === 'skipped_channel_invalid'
			&& empty( $cron_id['ok'] ) && ( $cron_id['outcome'] ?? '' ) === 'skipped_channel_isolated'
			&& empty( $cron_wporg['ok'] ) && ( $cron_wporg['outcome'] ?? '' ) === 'skipped_channel_isolated'
			&& $cron_sdk->sync_calls === 0
			&& ! LicenseCronScheduler::is_in_cooldown( $fixed_now ),
		'S8E-06. LicenseCronScheduler skips Freemius on invalid, indonesia_pro, and wp_org_free without calling validate or setting cooldown'
	);

	// S8E-07 (E2E-01): Unregistered, pending confirmation, and repeated after_account_connection remain Free with zero start_trial/sync.
	$repo->clear( true );
	$unreg_sdk = $make_sdk( array( 'is_registered' => false, 'is_registered_trial' => false, 'user' => null, 'site' => null ) );
	$pend_sdk  = $make_sdk( array( 'is_pending_activation' => true, 'is_registered' => false, 'is_registered_trial' => false ) );
	$free_sdk  = $make_sdk();
	$unreg_res = ( new FreemiusLicenseProvider( $unreg_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$pend_res  = ( new FreemiusLicenseProvider( $pend_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$free_mgr  = new LicenseManager( $repo, array( new FreemiusLicenseProvider( $free_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ), $resolver_e, $clock_fn );
	$conn_1    = FreemiusSyncListener::sync_from_event( 'after_account_connection', $free_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$conn_2    = FreemiusSyncListener::sync_from_event( 'after_account_connection', $free_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$runner->assert(
		( $unreg_res['status'] ?? '' ) === LicenseStatus::FREE
			&& ( $pend_res['status'] ?? '' ) === LicenseStatus::PENDING
			&& $conn_1 !== array() && $conn_2 !== array()
			&& $free_sdk->start_trial_calls === 0
			&& $free_sdk->sync_calls === 0
			&& empty( $resolver_e->resolve()['is_premium'] ),
		'S8E-07. E2E-01 unregistered, pending confirmation, and repeated after_account_connection stay Free with zero trial/sync'
	);

	// S8E-08 (E2E-02): Post-lock TOCTOU guard blocks start_trial() if SDK flips from sandbox to live inside lock.
	putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX=1' );
	$repo->clear( true );
	delete_option( $trial_lock_key );
	$flip_sdk = $make_sdk(
		array(
			'is_payments_sandbox' => true,
			'is_live'             => false,
			'on_start_trial'      => null,
		)
	);
	$toctou_svc = new FreemiusTrialService( $flip_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$pre_flip   = $toctou_svc->check_eligibility();
	// Simulate SDK switching to live right after eligibility check / before start_trial call.
	$flip_sdk->cfg['is_payments_sandbox'] = false;
	$flip_sdk->cfg['is_live']             = true;
	$flip_res                             = $toctou_svc->request_trial();
	$runner->assert(
		! empty( $pre_flip['eligible'] )
			&& empty( $flip_res['ok'] )
			&& ( $flip_res['error_code'] ?? '' ) === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE
			&& $flip_sdk->start_trial_calls === 0,
		'S8E-08. E2E-02 sandbox guard blocks request_trial() when SDK flips to live after eligibility check'
	);
	$restore_env();

	// S8E-09 (E2E-03A/B): All 4 official paid combos + quota exceeded + unlimited rejected.
	$combos = array(
		array( 'pricing' => '136458', 'quota' => 1, 'lifetime' => false, 'exp' => $annual_future, 'expected_type' => LicenseStatus::TYPE_ANNUAL ),
		array( 'pricing' => '136455', 'quota' => 5, 'lifetime' => false, 'exp' => $annual_future, 'expected_type' => LicenseStatus::TYPE_ANNUAL ),
		array( 'pricing' => '136458', 'quota' => 1, 'lifetime' => true, 'exp' => null, 'expected_type' => LicenseStatus::TYPE_LIFETIME ),
		array( 'pricing' => '136455', 'quota' => 5, 'lifetime' => true, 'exp' => null, 'expected_type' => LicenseStatus::TYPE_LIFETIME ),
	);
	$combos_ok = true;
	foreach ( $combos as $c ) {
		$c_sdk = $make_sdk(
			array(
				'is_paying'                => true,
				'is_free_plan'             => false,
				'has_active_valid_license' => true,
				'can_use_premium'          => true,
				'license_obj'              => $make_license_obj(
					array(
						'pricing_id'  => $c['pricing'],
						'quota'       => $c['quota'],
						'activated'   => 1,
						'is_lifetime' => $c['lifetime'],
						'expiration'  => $c['exp'],
					)
				),
			)
		);
		$c_res = ( new FreemiusLicenseProvider( $c_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
		if (
			empty( $c_res['ok'] )
			|| ( $c_res['status'] ?? '' ) !== LicenseStatus::ACTIVE
			|| ( $c_res['license_type'] ?? '' ) !== $c['expected_type']
			|| (int) ( $c_res['activation_limit'] ?? 0 ) !== $c['quota']
		) {
			$combos_ok = false;
		}
	}
	$over_quota_res = ( new FreemiusLicenseProvider(
		$make_sdk(
			array(
				'is_paying'                => true,
				'is_free_plan'             => false,
				'has_active_valid_license' => true,
				'can_use_premium'          => true,
				'license_obj'              => $make_license_obj( array( 'pricing_id' => '136458', 'quota' => 1, 'activated' => 2 ) ),
			)
		),
		array(),
		$clock_fn,
		UpdateGuard::CHANNEL_GLOBAL_PRO
	) )->get_status();
	$unlimited_res = ( new FreemiusLicenseProvider(
		$make_sdk(
			array(
				'is_paying'                => true,
				'is_free_plan'             => false,
				'has_active_valid_license' => true,
				'can_use_premium'          => true,
				'license_obj'              => $make_license_obj( array( 'pricing_id' => '136455', 'quota' => 5, 'is_unlimited' => true ) ),
			)
		),
		array(),
		$clock_fn,
		UpdateGuard::CHANNEL_GLOBAL_PRO
	) )->get_status();
	$runner->assert(
		$combos_ok
			&& empty( $over_quota_res['ok'] )
			&& empty( $unlimited_res['ok'] ),
		'S8E-09. E2E-03A/B all 4 official pricing/term combos accepted; over-quota and unlimited rejected'
	);

	// S8E-10 (E2E-04): Duplicate after_license_change / after_account_plan_sync idempotency & recursion guard.
	$repo->clear( true );
	$ev_sdk = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $cached_lic,
		)
	);
	$ev_mgr = new LicenseManager( $repo, array( new FreemiusLicenseProvider( $ev_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ), $resolver_e, $clock_fn );
	$ev_1   = FreemiusSyncListener::sync_from_event( 'after_license_change', $ev_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$ev_2   = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $ev_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$in_fl  = new \ReflectionProperty( FreemiusSyncListener::class, 'in_flight' );
	$in_fl->setAccessible( true );
	$in_fl->setValue( null, true );
	try {
		$reentrant = FreemiusSyncListener::sync_from_event( 'after_license_change', $ev_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	} finally {
		$in_fl->setValue( null, false );
	}
	$runner->assert(
		! empty( $ev_1['ok'] )
			&& ! empty( $ev_2['ok'] )
			&& $ev_sdk->start_trial_calls === 0
			&& $ev_sdk->sync_calls === 0
			&& empty( $reentrant['ok'] )
			&& ( $reentrant['reason'] ?? '' ) === 'reentrant_sync_blocked',
		'S8E-10. E2E-04 duplicate SDK sync events are idempotent without trial/network calls and block recursion'
	);

	// S8E-11 (E2E-05): Annual renewal recovers cleanly from expired via verified HTTP 2xx sync; grace capped at 604800s.
	$mutable_now = $fixed_now;
	$repo->clear( true );
	$old_verified = gmdate( 'Y-m-d H:i:s', $fixed_now - 10 * 86400 );
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::EXPIRED,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_FREE,
			'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
			'server_issued'       => true,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $fixed_now - 86400 ),
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => $old_verified,
			'site_hash'           => $site_hash,
		)
	);
	$renewed_sdk = $make_sdk(
		array(
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'license_obj'              => $make_license_obj( array( 'expiration' => $annual_future ) ),
			'on_sync'                  => static function (): array {
				do_action(
					'http_api_debug',
					array(
						'response' => array( 'code' => 200 ),
						'body'     => '{"licenses":[{"id":9001}]}',
					),
					'response',
					'Requests',
					array(),
					'https://api.freemius.com/v1/installs/720/licenses.json'
				);
				return array();
			},
		)
	);
	$renew_mgr   = new LicenseManager( $repo, array( new FreemiusLicenseProvider( $renewed_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ), $resolver_e, $clock_fn );
	$renew_res   = $renew_mgr->validate( LicenseStatus::PROVIDER_FREEMIUS );
	$renew_state = $repo->get();
	$grace_over  = $resolver_e->evaluate_state(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::GRACE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
			'server_issued'       => true,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $fixed_now - EntitlementResolver::MAX_GRACE_PERIOD_SECONDS - 10 ),
			'grace_until'         => gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 30 ),
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => $t0_str,
			'site_hash'           => $site_hash,
		),
		$fixed_now
	);
	$runner->assert(
		! empty( $renew_res['ok'] )
			&& ( $renew_state['status'] ?? '' ) === LicenseStatus::ACTIVE
			&& ( $renew_state['verified_at'] ?? '' ) === $t0_str
			&& empty( $grace_over['is_premium'] )
			&& ( $grace_over['reason'] ?? '' ) === 'grace_expired',
		'S8E-11. E2E-05 Annual renewal recovers via verified HTTP 2xx sync and grace stays capped at 604800s'
	);

	// S8E-12 (E2E-06): Honest local-only disconnect preserves legacy_woocommerce summary; UpdateGuard strips wp.org updates.
	$repo->clear( true );
	$legacy_wc = array(
		'provider'     => LicenseStatus::PROVIDER_WOOCOMMERCE,
		'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
		'license_type' => LicenseStatus::TYPE_ANNUAL,
		'product_id'   => 'wc_prod_8e',
		'key_hint'     => '****-8E3E',
		'expires_at'   => $annual_future,
		'preserved_at' => $t0_str,
	);
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'          => FreemiusLicenseProvider::PRODUCT_ID,
			'server_issued'       => true,
			'expires_at'          => $annual_future,
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => $t0_str,
			'site_hash'           => $site_hash,
			'legacy_woocommerce'  => $legacy_wc,
		)
	);
	$disc_prov  = new FreemiusLicenseProvider( $ev_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$disc_raw   = $disc_prov->deactivate();
	$disc_mgr   = new LicenseManager( $repo, array( $disc_prov ), $resolver_e, $clock_fn );
	$disc_res   = $disc_mgr->deactivate( LicenseStatus::PROVIDER_FREEMIUS );
	$disc_state = $repo->get();

	$target_file     = defined( 'ADAB_PLUGIN_FILE' ) ? (string) ADAB_PLUGIN_FILE : dirname( __DIR__, 2 ) . '/archondigital-autoblog.php';
	$target_basename = function_exists( 'plugin_basename' )
		? plugin_basename( $target_file )
		: basename( dirname( $target_file ) ) . '/' . basename( $target_file );
	$make_transient  = static function () use ( $target_basename ): object {
		$t           = new \stdClass();
		$t->response = array(
			$target_basename => (object) array(
				'slug'        => 'archondigital-autoblog',
				'new_version' => '9.9.9',
				'package'     => 'https://downloads.wordpress.org/plugin/archondigital-autoblog.9.9.9.zip',
			),
		);
		return $t;
	};
	$ug_global  = UpdateGuard::filter_update_transient( $make_transient(), null, $target_file, UpdateGuard::CHANNEL_GLOBAL_PRO, $fixed_now );
	$ug_id      = UpdateGuard::filter_update_transient( $make_transient(), null, $target_file, UpdateGuard::CHANNEL_INDONESIA_PRO, $fixed_now );
	$ug_invalid = UpdateGuard::filter_update_transient( $make_transient(), null, $target_file, 'invalid_channel', $fixed_now );
	$runner->assert(
		! empty( $disc_raw['ok'] )
			&& array_key_exists( 'remote_slot_released', $disc_raw )
			&& $disc_raw['remote_slot_released'] === false
			&& ! empty( $disc_res['ok'] )
			&& ( $disc_state['status'] ?? '' ) === LicenseStatus::DEACTIVATED
			&& ( $disc_state['legacy_woocommerce']['product_id'] ?? '' ) === 'wc_prod_8e'
			&& empty( $ug_global->response[ $target_basename ] )
			&& empty( $ug_id->response[ $target_basename ] )
			&& empty( $ug_invalid->response[ $target_basename ] ),
		'S8E-12. E2E-06 local-only disconnect is honest, preserves legacy_woocommerce, and UpdateGuard blocks wp.org updates'
	);
} finally {
	$restore_env();
	if ( $orig_opt === null ) {
		delete_option( LicenseRepository::OPTION_KEY );
	} else {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt, false );
	}
	if ( $orig_inst_opt === null ) {
		delete_option( LicenseRepository::INSTANCE_OPTION_KEY );
	} else {
		update_option( LicenseRepository::INSTANCE_OPTION_KEY, $orig_inst_opt, false );
	}
	if ( $orig_cooldown === null ) {
		delete_option( LicenseCronScheduler::COOLDOWN_OPTION );
	} else {
		update_option( LicenseCronScheduler::COOLDOWN_OPTION, $orig_cooldown, false );
	}
	if ( $orig_lock === false ) {
		delete_transient( LicenseCronScheduler::LOCK_TRANSIENT );
	} else {
		set_transient( LicenseCronScheduler::LOCK_TRANSIENT, $orig_lock, LicenseCronScheduler::LOCK_TTL_SECONDS );
	}
	if ( $orig_trial_lock === null ) {
		delete_option( $trial_lock_key );
	} else {
		update_option( $trial_lock_key, $orig_trial_lock, false );
	}
}
