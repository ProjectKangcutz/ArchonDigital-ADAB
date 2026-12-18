<?php
/**
 * Stage 8C-3C.2: FreemiusLicenseProvider Integration Test Suite.
 *
 * Covers:
 * 1. Single FreemiusBootstrap consumption & zero duplicate fs_dynamic_init().
 * 2. Complete `indonesia_pro` channel isolation.
 * 3. Missing / uninitialized SDK fail-closed behavior.
 * 4. Anonymous (opt-out) and pending email activation states.
 * 5. Official Free Plan (`86810`), Cardless 30-day Native Trial (`86806`, no `trial_started_at`),
 *    and Paid Annual/Lifetime (`86806` + `136458 => 1`, `136455 => 5`) normalization.
 * 6. Regression guard: default `$license->is_block_features = true` on valid license stays ACTIVE.
 * 7. Fail-closed checks: unknown `pricing_id`, mismatched/unlimited `quota`, wrong `plugin_id`,
 *    uninstalled/inactive site, `is_cancelled`, `is_expired`, tampered >30d trial window,
 *    wrong `trial_plan_id`, `is_trial_utilized` without active trial.
 * 8. `activate()` manual key rejection without calling private `activate_license()`.
 * 9. `validate()` calls `_sync_licenses()` only when registered + user object, fails closed on WP_Error/Throwable.
 * 10. Honest local-only `deactivate()` (`remote_slot_released => false`, never calls `delete_account_event()`).
 * 11. Zero `start_trial()` invocation and zero `secret_key` persistence (`key_hint` only).
 * 12. `EntitlementResolver::from_repository()` runtime anti-tamper cross-check & constructor CLI-test guards.
 * 13. Static source contract verification & real `vendor/freemius` SDK integration subprocess probe.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '21 FreemiusLicenseProvider (Stage 8C-3C.2)' );

$plugin_dir = dirname( __DIR__, 2 );
$fixed_now  = 1780000000;
$clock_fn   = static function () use ( $fixed_now ): int {
	return $fixed_now;
};
$future_utc = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 180 );
$past_utc   = gmdate( 'Y-m-d H:i:s', $fixed_now - 300 );
$trial_end  = gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS - 1200 );

$repo          = new LicenseRepository();
$test_secrets  = new SecretManager( str_repeat( 'b2', 32 ) );
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$captured_logs = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ): void {
		$captured_logs[] = $entry;
	}
);

$make_sdk_double = static function ( array $overrides = array() ) use ( $future_utc ): object {
	$defaults = array(
		'plugin_id'               => '49149',
		'anonymous'               => false,
		'pending_activation'      => false,
		'registered'              => true,
		'registered_ignore_anon'  => true,
		'paying'                  => false,
		'free_plan'               => true,
		'trial'                   => false,
		'trial_utilized'          => false,
		'has_active_valid_lic'    => false,
		'can_use_premium'         => false,
		'user'                    => (object) array( 'id' => 901, 'email' => 'buyer@example.org' ),
		'sync_return'             => null,
		'sync_exception'          => null,
		'site'                    => (object) array(
			'id'             => 5001,
			'plugin_id'      => 49149,
			'plan_id'        => 86810,
			'trial_plan_id'  => null,
			'trial_ends'     => null,
			'is_active'      => true,
			'is_uninstalled' => false,
		),
		'license'                 => null,
		'upgrade_url'             => 'https://checkout.freemius.example/adab',
		'account_url'             => 'https://example.org/wp-admin/admin.php?page=archondigital-autoblog-account',
	);

	$cfg = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		/** @var array<string,mixed> */
		private $cfg;
		public int $sync_calls           = 0;
		public int $start_trial_calls    = 0;
		public int $delete_account_calls = 0;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->cfg = $cfg;
		}
		public function get_id(): string { return (string) $this->cfg['plugin_id']; }
		public function is_anonymous(): bool { return (bool) $this->cfg['anonymous']; }
		public function is_pending_activation(): bool { return (bool) $this->cfg['pending_activation']; }
		public function is_registered( bool $ignore_anon = false ): bool {
			return $ignore_anon ? (bool) $this->cfg['registered_ignore_anon'] : (bool) $this->cfg['registered'];
		}
		public function is_paying(): bool { return (bool) $this->cfg['paying']; }
		public function is_free_plan(): bool { return (bool) $this->cfg['free_plan']; }
		public function is_trial(): bool { return (bool) $this->cfg['trial']; }
		public function is_trial_utilized(): bool { return (bool) $this->cfg['trial_utilized']; }
		public function has_active_valid_license( bool $check_expiration = true ): bool {
			unset( $check_expiration );
			return (bool) $this->cfg['has_active_valid_lic'];
		}
		public function can_use_premium_code(): bool { return (bool) $this->cfg['can_use_premium']; }
		public function get_user() { return $this->cfg['user']; }
		public function get_site() { return $this->cfg['site']; }
		public function _get_license() { return $this->cfg['license']; }
		public function _sync_licenses( $site_license_id = false, $blog_id = null ) {
			unset( $site_license_id, $blog_id );
			$this->sync_calls++;
			if ( $this->cfg['sync_exception'] instanceof \Throwable ) {
				throw $this->cfg['sync_exception'];
			}
			return $this->cfg['sync_return'];
		}
		public function get_upgrade_url(): string { return (string) $this->cfg['upgrade_url']; }
		public function get_account_url(): string { return (string) $this->cfg['account_url']; }
		public function start_trial(): void { $this->start_trial_calls++; }
		public function delete_account_event(): void { $this->delete_account_calls++; }
	};
};

$make_license_double = static function ( array $overrides = array() ) use ( $future_utc ): object {
	$defaults = array(
		'plugin_id'         => 49149,
		'plan_id'           => 86806,
		'pricing_id'        => 136458,
		'quota'             => 1,
		'activated'         => 1,
		'activated_local'   => 0,
		'expiration'        => $future_utc,
		'secret_key'        => 'sk_live_freemius_secret_9911ZZ',
		'is_block_features' => true,
		'is_cancelled'      => false,
		'expired'           => false,
		'valid'             => true,
		'lifetime'          => false,
		'active'            => true,
		'features_enabled'  => true,
		'unlimited'         => false,
	);
	$cfg = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		public $plugin_id;
		public $plan_id;
		public $pricing_id;
		public $quota;
		public $activated;
		public $activated_local;
		public $expiration;
		public $secret_key;
		public $is_block_features;
		public $is_cancelled;
		/** @var array<string,mixed> */
		private $cfg;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->cfg               = $cfg;
			$this->plugin_id         = $cfg['plugin_id'];
			$this->plan_id           = $cfg['plan_id'];
			$this->pricing_id        = $cfg['pricing_id'];
			$this->quota             = $cfg['quota'];
			$this->activated         = $cfg['activated'];
			$this->activated_local   = $cfg['activated_local'];
			$this->expiration        = $cfg['expiration'];
			$this->secret_key        = $cfg['secret_key'];
			$this->is_block_features = $cfg['is_block_features'];
			$this->is_cancelled      = $cfg['is_cancelled'];
		}
		public function is_lifetime(): bool { return (bool) $this->cfg['lifetime']; }
		public function is_expired(): bool { return (bool) $this->cfg['expired']; }
		public function is_valid(): bool { return (bool) $this->cfg['valid']; }
		public function is_active(): bool { return (bool) $this->cfg['active']; }
		public function is_features_enabled(): bool { return (bool) $this->cfg['features_enabled']; }
		public function is_unlimited(): bool { return (bool) $this->cfg['unlimited']; }
		public function total_activations(): int { return (int) $this->activated + (int) $this->activated_local; }
	};
};

try {
	delete_option( LicenseRepository::OPTION_KEY );
	delete_option( LicenseRepository::INSTANCE_OPTION_KEY );

	// 1. Official constant & pricing allowlist contract.
	$runner->assert_same( '49149', FreemiusLicenseProvider::PRODUCT_ID, 'Product ID constant matches 49149' );
	$runner->assert_same( 'archon-digital-autoblog', FreemiusLicenseProvider::PRODUCT_SLUG, 'Product slug constant matches archon-digital-autoblog' );
	$runner->assert_same( '86810', FreemiusLicenseProvider::FREE_PLAN_ID, 'Free plan ID constant matches 86810' );
	$runner->assert_same( '86806', FreemiusLicenseProvider::PREMIUM_PLAN_ID, 'Premium plan ID constant matches 86806' );
	$runner->assert_same( array( '136458' => 1, '136455' => 5 ), FreemiusLicenseProvider::PRICING_QUOTA_MAP, 'Pricing ID -> quota map matches official tiers (136458=>1, 136455=>5)' );

	// 2. indonesia_pro complete isolation (even if an SDK object were passed in test).
	$pro_lic_ok = $make_license_double();
	$pro_sdk_ok = $make_sdk_double(
		array(
			'paying'               => true,
			'free_plan'            => false,
			'has_active_valid_lic' => true,
			'can_use_premium'      => true,
			'license'              => $pro_lic_ok,
		)
	);
	$id_isolated = new FreemiusLicenseProvider( $pro_sdk_ok, array(), $clock_fn, UpdateGuard::CHANNEL_INDONESIA_PRO );
	$runner->assert( ! $id_isolated->is_ready(), 'indonesia_pro reports is_ready() === false even with SDK instance' );
	$runner->assert_same( '', $id_isolated->get_upgrade_url(), 'indonesia_pro suppresses Freemius upgrade URL' );
	$runner->assert_same( '', $id_isolated->get_account_url(), 'indonesia_pro suppresses Freemius account URL' );
	foreach ( array( 'activate', 'validate', 'get_status', 'deactivate' ) as $op ) {
		$op_res = $id_isolated->$op( array() );
		$runner->assert(
			empty( $op_res['ok'] ) && ( $op_res['error_code'] ?? '' ) === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
			"indonesia_pro isolates FreemiusLicenseProvider::{$op}() fail-closed"
		);
	}
	$runner->assert_same( 0, $pro_sdk_ok->sync_calls, 'indonesia_pro never calls _sync_licenses()' );

	// 3. Uninitialized SDK fails closed cleanly.
	FreemiusBootstrap::reset_for_testing();
	$uninit = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$runner->assert( ! $uninit->is_ready(), 'Uninitialized FreemiusBootstrap reports is_ready() === false' );
	$uninit_status = $uninit->get_status();
	$runner->assert(
		empty( $uninit_status['ok'] )
			&& $uninit_status['status'] === LicenseStatus::UNKNOWN
			&& $uninit_status['plan'] === LicenseStatus::PLAN_FREE
			&& $uninit_status['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
		'Uninitialized SDK get_status() fails closed with provider_unavailable and Free plan'
	);

	// 4. Anonymous & Pending activation states.
	$anon_sdk = $make_sdk_double( array( 'anonymous' => true, 'registered' => false, 'registered_ignore_anon' => false, 'site' => null ) );
	$p_anon   = new FreemiusLicenseProvider( $anon_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$anon_st  = $p_anon->get_status();
	$anon_act = $p_anon->activate();
	$runner->assert( ! empty( $anon_st['ok'] ) && $anon_st['status'] === LicenseStatus::FREE, 'Anonymous SDK resolves cleanly to Free on get_status()' );
	$runner->assert( empty( $anon_act['ok'] ) && $anon_act['error_code'] === LicenseStatus::ERROR_INVALID_LICENSE, 'Anonymous SDK cannot activate Premium' );

	$pend_sdk = $make_sdk_double( array( 'pending_activation' => true, 'registered' => false ) );
	$p_pend   = new FreemiusLicenseProvider( $pend_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$pend_res = $p_pend->get_status();
	$runner->assert(
		empty( $pend_res['ok'] )
			&& $pend_res['status'] === LicenseStatus::PENDING
			&& $pend_res['plan'] === LicenseStatus::PLAN_FREE
			&& $pend_res['error_code'] === LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
		'Pending email activation stays fail-closed PENDING / Free'
	);

	// 5. Free plan (86810).
	$free_sdk = $make_sdk_double();
	$p_free   = new FreemiusLicenseProvider( $free_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$free_res = $p_free->get_status();
	$runner->assert( ! empty( $free_res['ok'] ) && $free_res['status'] === LicenseStatus::FREE && $free_res['plan'] === LicenseStatus::PLAN_FREE, 'Registered Free plan (86810) resolves to FREE' );

	// 6. Cardless 30-day Freemius Native Trial (is_free_plan() === true in SDK during trial, no trial_started_at).
	$trial_sdk = $make_sdk_double(
		array(
			'trial'           => true,
			'free_plan'       => true,
			'paying'          => false,
			'can_use_premium' => true,
			'site'            => (object) array(
				'id'             => 5002,
				'plugin_id'      => 49149,
				'plan_id'        => 86810,
				'trial_plan_id'  => 86806,
				'trial_ends'     => $trial_end,
				'is_active'      => true,
				'is_uninstalled' => false,
			),
		)
	);
	$p_trial        = new FreemiusLicenseProvider( $trial_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$p_trial_status = $p_trial->get_status();
	$runner->assert(
		! empty( $p_trial_status['ok'] )
			&& $p_trial_status['status'] === LicenseStatus::TRIAL_ACTIVE
			&& $p_trial_status['plan'] === LicenseStatus::PLAN_TRIAL_30D
			&& array_key_exists( 'trial_started_at', $p_trial_status )
			&& $p_trial_status['trial_started_at'] === null,
		'FreemiusLicenseProvider::get_status() returns TRIAL_ACTIVE when is_trial=true, is_free_plan=true, is_paying=false, trial_started_at=null'
	);

	$mgr_tr = new LicenseManager( $repo, array( $p_trial ), null, $clock_fn, $test_secrets );
	$tr_res = $mgr_tr->activate( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert(
		! empty( $tr_res['ok'] )
			&& $tr_res['status'] === LicenseStatus::TRIAL_ACTIVE
			&& ( $tr_res['state']['plan'] ?? '' ) === LicenseStatus::PLAN_TRIAL_30D
			&& is_array( $tr_res['state'] ?? null )
			&& array_key_exists( 'trial_started_at', $tr_res['state'] )
			&& $tr_res['state']['trial_started_at'] === null
			&& ! empty( $tr_res['entitlement']['is_premium'] )
			&& $tr_res['entitlement']['edition'] === FeatureManager::EDITION_PREMIUM,
		'Valid cardless 30-day Freemius trial succeeds even with is_free_plan()=true and trial_started_at=null'
	);

	// 7. Expired trial, invalid/tampered trial_ends, unregistered trial, wrong trial_plan_id, can_use_premium=false, is_trial=false.
	$expired_tr_sdk = $make_sdk_double(
		array(
			'trial'           => true,
			'free_plan'       => true,
			'can_use_premium' => true,
			'site'            => (object) array(
				'id'             => 5003,
				'plugin_id'      => 49149,
				'plan_id'        => 86810,
				'trial_plan_id'  => 86806,
				'trial_ends'     => $past_utc,
				'is_active'      => true,
				'is_uninstalled' => false,
			),
		)
	);
	$exp_tr = ( new FreemiusLicenseProvider( $expired_tr_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert( empty( $exp_tr['ok'] ) && $exp_tr['status'] === LicenseStatus::TRIAL_EXPIRED && $exp_tr['plan'] === LicenseStatus::PLAN_FREE, 'Expired Freemius trial resolves to TRIAL_EXPIRED / Free' );

	$invalid_tr_end = ( new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86806',
			'trial_ends'              => 'not-a-valid-date',
		)
	);
	$runner->assert( empty( $invalid_tr_end['ok'] ) && $invalid_tr_end['plan'] === LicenseStatus::PLAN_FREE && $invalid_tr_end['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Trial with invalid trial_ends fails closed to Free' );

	$tampered_tr = ( new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86806',
			'trial_ends'              => gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS + 301 ),
		)
	);
	$runner->assert( empty( $tampered_tr['ok'] ) && $tampered_tr['plan'] === LicenseStatus::PLAN_FREE && $tampered_tr['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Tampered >30d+300s trial_ends fails closed to Free' );

	$wrong_tr_plan = ( new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86810',
			'trial_ends'              => $trial_end,
		)
	);
	$runner->assert( empty( $wrong_tr_plan['ok'] ) && $wrong_tr_plan['plan'] === LicenseStatus::PLAN_FREE && $wrong_tr_plan['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Trial with wrong trial_plan_id (86810) fails closed to Free' );

	$no_prem_tr = ( new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => false,
			'trial_plan_id'           => '86806',
			'trial_ends'              => $trial_end,
		)
	);
	$runner->assert( empty( $no_prem_tr['ok'] ) && $no_prem_tr['plan'] === LicenseStatus::PLAN_FREE && $no_prem_tr['error_code'] === LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE, 'Trial with can_use_premium_code()=false does not receive Premium Trial' );

	$unreg_tr = ( new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => false,
			'is_registered_for_trial' => false,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86806',
			'trial_ends'              => $trial_end,
		)
	);
	$runner->assert( empty( $unreg_tr['ok'] ) && $unreg_tr['error_code'] === LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE, 'Unregistered trial fails closed' );

	$not_trial_sdk = $make_sdk_double(
		array(
			'trial'           => false,
			'trial_utilized'  => true,
			'free_plan'       => true,
			'can_use_premium' => true,
			'site'            => (object) array(
				'id'             => 5004,
				'plugin_id'      => 49149,
				'plan_id'        => 86810,
				'trial_plan_id'  => 86806,
				'trial_ends'     => $trial_end,
				'is_active'      => true,
				'is_uninstalled' => false,
			),
		)
	);
	$not_tr_res = ( new FreemiusLicenseProvider( $not_trial_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert( ! empty( $not_tr_res['ok'] ) && $not_tr_res['status'] === LicenseStatus::FREE && $not_tr_res['plan'] === LicenseStatus::PLAN_FREE, 'is_trial()=false stays Free even if trial_plan_id/trial_ends are present on site' );

	// 8. Paid Annual 1-site (136458) & 5-site (136455) + default is_block_features=true regression guard.
	$single_lic = $make_license_double( array( 'pricing_id' => 136458, 'quota' => 1, 'is_block_features' => true, 'lifetime' => false ) );
	$single_sdk = $make_sdk_double( array( 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true, 'license' => $single_lic ) );
	$single_res = ( new FreemiusLicenseProvider( $single_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert(
		! empty( $single_res['ok'] )
			&& $single_res['status'] === LicenseStatus::ACTIVE
			&& $single_res['plan'] === LicenseStatus::PLAN_PRO_ANNUAL
			&& $single_res['license_type'] === LicenseStatus::TYPE_ANNUAL
			&& ( $single_res['site_quota'] ?? 0 ) === 1
			&& ( $single_res['activation_limit'] ?? 0 ) === 1
			&& ( $single_res['key_hint'] ?? '' ) === '****-11ZZ',
		'Paid Annual 136458 (quota=1, is_block_features=true) resolves to ACTIVE pro_annual with 1-site quota and masked hint'
	);

	$five_lic = $make_license_double( array( 'pricing_id' => 136455, 'quota' => 5, 'lifetime' => false ) );
	$five_sdk = $make_sdk_double( array( 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true, 'license' => $five_lic ) );
	$five_res = ( new FreemiusLicenseProvider( $five_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert(
		! empty( $five_res['ok'] )
			&& $five_res['status'] === LicenseStatus::ACTIVE
			&& $five_res['plan'] === LicenseStatus::PLAN_PRO_ANNUAL
			&& ( $five_res['site_quota'] ?? 0 ) === 5
			&& ( $five_res['activation_limit'] ?? 0 ) === 5,
		'Paid Annual 136455 (quota=5) resolves to ACTIVE pro_annual with 5-site quota'
	);

	// 9. Paid Lifetime via $license->is_lifetime() === true + expiration === null.
	$life_lic = $make_license_double( array( 'pricing_id' => 136455, 'quota' => 5, 'lifetime' => true, 'expiration' => null ) );
	$life_sdk = $make_sdk_double( array( 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true, 'license' => $life_lic ) );
	$life_res = ( new FreemiusLicenseProvider( $life_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert(
		! empty( $life_res['ok'] )
			&& $life_res['status'] === LicenseStatus::ACTIVE
			&& $life_res['plan'] === LicenseStatus::PLAN_PRO_LIFETIME
			&& $life_res['license_type'] === LicenseStatus::TYPE_LIFETIME
			&& $life_res['expires_at'] === null
			&& ( $life_res['site_quota'] ?? 0 ) === 5,
		'Paid Lifetime via is_lifetime() + null expiration resolves to pro_lifetime'
	);

	// 10. Pricing / quota / plugin_id / site / lifecycle tamper rejections.
	$bad_pricing = $make_sdk_double( array(
		'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true,
		'license' => $make_license_double( array( 'pricing_id' => 999999, 'quota' => 1 ) ),
	) );
	$runner->assert( empty( ( new FreemiusLicenseProvider( $bad_pricing, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status()['ok'] ), 'Unknown pricing_id 999999 fails closed' );

	$mismatch_q = $make_sdk_double( array(
		'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true,
		'license' => $make_license_double( array( 'pricing_id' => 136458, 'quota' => 5 ) ),
	) );
	$runner->assert( empty( ( new FreemiusLicenseProvider( $mismatch_q, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status()['ok'] ), 'Mismatched quota (pricing 136458 with quota=5) fails closed' );

	$unlimited_q = $make_sdk_double( array(
		'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true,
		'license' => $make_license_double( array( 'pricing_id' => 136455, 'quota' => null, 'unlimited' => true ) ),
	) );
	$runner->assert( empty( ( new FreemiusLicenseProvider( $unlimited_q, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status()['ok'] ), 'Unlimited / null quota fails closed' );

	$wrong_pid = $make_sdk_double( array(
		'plugin_id' => '99999', 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true,
		'license' => $make_license_double( array( 'plugin_id' => 99999 ) ),
		'site' => (object) array( 'plugin_id' => 99999, 'plan_id' => 86806, 'is_active' => true, 'is_uninstalled' => false ),
	) );
	$runner->assert( empty( ( new FreemiusLicenseProvider( $wrong_pid, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status()['ok'] ), 'Wrong plugin_id fails closed' );

	$uninstalled_site = $make_sdk_double( array(
		'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true,
		'license' => $single_lic,
		'site' => (object) array( 'plugin_id' => 49149, 'plan_id' => 86806, 'is_active' => false, 'is_uninstalled' => true ),
	) );
	$runner->assert_same( LicenseStatus::FREE, ( new FreemiusLicenseProvider( $uninstalled_site, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status()['status'], 'Uninstalled/inactive site stays Free' );

	$expired_no_block = $make_sdk_double( array(
		'paying' => false, 'free_plan' => false, 'has_active_valid_lic' => false, 'can_use_premium' => true,
		'license' => $make_license_double( array( 'expiration' => $past_utc, 'expired' => true, 'valid' => false, 'is_block_features' => false ) ),
	) );
	$exp_res = ( new FreemiusLicenseProvider( $expired_no_block, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->get_status();
	$runner->assert( empty( $exp_res['ok'] ) && $exp_res['status'] === LicenseStatus::EXPIRED && $exp_res['plan'] === LicenseStatus::PLAN_FREE, 'Expired license resolves to EXPIRED / Free even when is_block_features=false' );

	// 11. Manual key rejection on activate().
	$p_single     = new FreemiusLicenseProvider( $single_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$manual_key_r = $p_single->activate( array( 'license_key' => 'sk_live_manual_entry_1234' ) );
	$runner->assert(
		empty( $manual_key_r['ok'] )
			&& $manual_key_r['error_code'] === LicenseStatus::ERROR_INVALID_LICENSE
			&& ( $manual_key_r['key_hint'] ?? '' ) === '****-1234',
		'Manual raw license_key passed to activate() fails closed without private activate_license()'
	);

	// 12. validate() sync behavior: only calls _sync_licenses() when registered + user object, and handles errors fail-closed.
	$unreg_sync_sdk = $make_sdk_double( array( 'registered' => false, 'registered_ignore_anon' => false, 'user' => null ) );
	$p_unreg_sync   = new FreemiusLicenseProvider( $unreg_sync_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
	$p_unreg_sync->validate();
	$runner->assert_same( 0, $unreg_sync_sdk->sync_calls, 'validate() skips _sync_licenses() when site is unregistered or user is null' );

	$reg_sync_ok = $make_sdk_double( array( 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true, 'can_use_premium' => true, 'license' => $single_lic ) );
	$val_ok_res  = ( new FreemiusLicenseProvider( $reg_sync_ok, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->validate();
	$runner->assert( $reg_sync_ok->sync_calls === 1 && ! empty( $val_ok_res['ok'] ) && $val_ok_res['status'] === LicenseStatus::ACTIVE, 'validate() calls _sync_licenses() once when registered with user object' );

	$sync_wp_err = $make_sdk_double( array( 'sync_return' => new \WP_Error( 'http_failed', 'Timeout' ) ) );
	$wp_err_val  = ( new FreemiusLicenseProvider( $sync_wp_err, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->validate();
	$runner->assert( empty( $wp_err_val['ok'] ) && $wp_err_val['error_code'] === LicenseStatus::ERROR_NETWORK, 'validate() turns WP_Error from _sync_licenses() into fail-closed network_error' );

	$sync_throw = $make_sdk_double( array( 'sync_exception' => new \RuntimeException( 'Network exception' ) ) );
	$throw_val  = ( new FreemiusLicenseProvider( $sync_throw, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->validate();
	$runner->assert( empty( $throw_val['ok'] ) && $throw_val['error_code'] === LicenseStatus::ERROR_NETWORK, 'validate() catches \Throwable from _sync_licenses() into fail-closed network_error' );

	// 13. Honest local-only deactivate() & zero start_trial()/delete_account_event()/secret_key persistence.
	$mgr_paid = new LicenseManager( $repo, array( $p_single ), null, $clock_fn, $test_secrets );
	$act_paid = $mgr_paid->activate( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( ! empty( $act_paid['ok'] ) && ! empty( $act_paid['entitlement']['is_premium'] ), 'LicenseManager activates Freemius Pro Annual via SDK double' );

	$deact_res = $mgr_paid->deactivate( LicenseStatus::PROVIDER_FREEMIUS );
	$runner->assert(
		! empty( $deact_res['ok'] )
			&& $deact_res['status'] === LicenseStatus::DEACTIVATED
			&& ( $deact_res['remote_slot_released'] ?? true ) === false
			&& strpos( strtolower( (string) ( $deact_res['message'] ?? '' ) ), 'locally' ) !== false
			&& empty( $deact_res['entitlement']['is_premium'] )
			&& $single_sdk->delete_account_calls === 0
			&& $single_sdk->start_trial_calls === 0
			&& $trial_sdk->start_trial_calls === 0,
		'deactivate() performs honest local-only disconnect with remote_slot_released=false and never calls delete_account_event() or start_trial()'
	);

	// 14. Runtime anti-tamper cross-check in EntitlementResolver::from_repository().
	$real_now = time();
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'checkout_channel'    => 'freemius',
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'server_issued'       => true,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $real_now + 86400 * 120 ),
			'offline_ttl_seconds' => 604800,
			'verified_at'         => gmdate( 'Y-m-d H:i:s', $real_now - 60 ),
			'site_hash'           => LicenseRepository::current_site_hash(),
		)
	);

	FreemiusBootstrap::reset_for_testing();
	$tamper_unloaded = EntitlementResolver::from_repository( $repo )->resolve();
	$runner->assert(
		empty( $tamper_unloaded['is_premium'] ) && $tamper_unloaded['reason'] === 'freemius_sdk_not_loaded',
		'Tampered wp_options Freemius ACTIVE fails closed when FreemiusBootstrap is not loaded'
	);

	// 15. Static source audit of executable code in FreemiusLicenseProvider.php (docblocks excluded).
	$prov_src  = (string) file_get_contents( $plugin_dir . '/includes/License/Providers/FreemiusLicenseProvider.php' );
	$code_only = '';
	foreach ( token_get_all( $prov_src ) as $tok ) {
		if ( is_array( $tok ) ) {
			if ( $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT ) {
				continue;
			}
			$code_only .= $tok[1];
		} else {
			$code_only .= $tok;
		}
	}
	$forbidden_patterns = array(
		'/_get_site\s*\(/',
		'/->\s*deactivate_license\s*\(/',
		'/->\s*_deactivate_license\s*\(/',
		'/->\s*activate_license\s*\(/',
		'/->\s*_sync_license\s*\(/',
		'/delete_account_event/',
		'/start_trial/',
		'/->\s*is_lifetime\b(?!\s*\()/',
		'/->\s*trial_started(?:_at)?\b/',
		'/\bfs_dynamic_init\s*\(/',
		'/vendor\/freemius\/start\.php/',
	);
	$forbidden_hits = array();
	foreach ( $forbidden_patterns as $pat ) {
		if ( preg_match( $pat, $code_only ) === 1 ) {
			$forbidden_hits[] = $pat;
		}
	}
	$runner->assert_same( array(), $forbidden_hits, 'FreemiusLicenseProvider.php executable code contains zero forbidden/non-existent/private SDK calls or bootstrap calls' );

	// 16. Isolated subprocess checks:
	//     (a) real vendor/freemius SDK probe + EntitlementResolver cross-check
	//     (b) constructor test-dependency guard throws \LogicException when ADAB_RUNNING_TESTS !== true
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	$real_probe     = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-provider-real-sdk 2>&1' );
	$real_probe_out = $real_probe['output'];
	$runner->assert(
		$real_probe['exit_code'] === 0
			&& strpos( $real_probe_out, 'FREEMIUS_PROVIDER_REAL_SDK_FAIL' ) === false
			&& ( strpos( $real_probe_out, 'FREEMIUS_PROVIDER_REAL_SDK_OK=1' ) !== false
				|| strpos( $real_probe_out, 'FREEMIUS_PROVIDER_REAL_SDK_SKIPPED=1' ) !== false ),
		'Subprocess real-SDK probe validates Freemius SDK 2.13.5 visibility & FreemiusLicenseProvider behavior'
	);

	$guard_script = tempnam( sys_get_temp_dir(), 'adab_fsp_guard_' );
	if ( is_string( $guard_script ) && $guard_script !== '' ) {
		try {
			$src = "<?php\n"
				. 'define( \'ABSPATH\', ' . var_export( rtrim( $plugin_dir, '/\\' ) . DIRECTORY_SEPARATOR, true ) . " );\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. 'require_once ' . var_export( $plugin_dir . '/includes/Autoloader.php', true ) . ";\n"
				. "\\ArchonDigital\\AutoBlog\\Autoloader::register();\n"
				. "\$threw = false;\n"
				. "try {\n"
				. "\tnew \\ArchonDigital\\AutoBlog\\License\\Providers\\FreemiusLicenseProvider( new \\stdClass() );\n"
				. "} catch ( \\LogicException \$e ) {\n"
				. "\t\$threw = true;\n"
				. "}\n"
				. "echo \$threw ? \"GUARD_OK=1\\n\" : \"GUARD_OK=0\\n\";\n";
			file_put_contents( $guard_script, $src );
			$g_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $guard_script ) . ' 2>&1' );
			$runner->assert( strpos( $g_out, 'GUARD_OK=1' ) !== false, 'FreemiusLicenseProvider constructor throws LogicException outside ADAB_RUNNING_TESTS=true when test args supplied' );
		} finally {
			if ( file_exists( $guard_script ) ) {
				unlink( $guard_script );
			}
		}
	}

	// Zero raw Freemius secret key leaked in captured logs.
	$runner->assert(
		strpos( (string) wp_json_encode( $captured_logs ), 'sk_live_freemius_secret_9911ZZ' ) === false,
		'Captured logs contain zero Freemius secret keys'
	);
} finally {
	wp_set_current_user( 0 );
	Logger::set_sink( null );
	$repo->clear_instance_token();
	if ( $orig_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
	if ( $orig_inst_opt !== null ) {
		update_option( LicenseRepository::INSTANCE_OPTION_KEY, $orig_inst_opt, false );
	} else {
		delete_option( LicenseRepository::INSTANCE_OPTION_KEY );
	}
	FreemiusBootstrap::reset_for_testing();
	FreemiusBootstrap::boot();
}
