<?php
/**
 * Stage 8C-3C.3: Freemius Native Cardless Trial Integration Test Suite.
 *
 * Covers:
 * - Part 1 (14 tests): Eligibility checks (`global_pro`, opt-in, anonymous, pending,
 *   already in trial, trial utilized, paying, site inactive/uninstalled, plan 86806
 *   not found / no trial / requires payment / wrong period, channel isolation, lock).
 * - Part 2 (12 tests): User-initiated `request_trial()` workflow, single `start_trial($plan->name, false)`,
 *   zero retries on false/exception, atomic `add_option(..., false)` lock, expired lock CAS
 *   recovery, owner-checked release, post-lock TOCTOU re-check, and static re-entrancy guard.
 * - Part 3 (10 tests): Post-start re-read verification, fail-closed rejections (false trial,
 *   wrong `trial_plan_id`, invalid/tampered `trial_ends`, `can_use_premium_code=false`,
 *   `is_paying=true`), never fabricating `trial_started_at`, `FeatureManager` & `LicenseCronScheduler`.
 * - Part 4 (6 tests): Zero automatic `start_trial()` calls across Activator, Plugin::boot(),
 *   FreemiusBootstrap::boot(), LicensePage::render(), LicenseCronScheduler::run_sync(), and read-only checks.
 * - Part 5 (6 tests): LicensePage 5-state UI rendering, `admin_post_adab_start_trial`
 *   capability/editor/nonce/GET-rejection probes, log secret/email scrubbing, `\LogicException`
 *   guards, static SDK contract audit, and `--probe=freemius-trial-real-sdk`.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\LicensePage;
use ArchonDigital\AutoBlog\Core\Activator;
use ArchonDigital\AutoBlog\Core\Plugin;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;

$runner->suite( '22 Freemius Native Trial (Stage 8C-3C.3)' );

$plugin_dir = dirname( __DIR__, 2 );
$fixed_now  = 1780000000;
$clock_now  = $fixed_now;
$clock_fn   = static function () use ( &$clock_now ): int {
	return $clock_now;
};
$trial_end  = gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS - 600 );
$past_utc   = gmdate( 'Y-m-d H:i:s', $fixed_now - 300 );

$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$lock_key      = FreemiusTrialService::LOCK_OPTION_PREFIX . substr( LicenseRepository::current_site_hash(), 0, 24 );
$captured_logs = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ): void {
		$captured_logs[] = $entry;
	}
);

$make_plan = static function ( array $overrides = array() ): object {
	$cfg = array_merge(
		array(
			'id'                      => '86806',
			'name'                    => 'premium',
			'title'                   => 'Premium',
			'trial_period'            => 30,
			'is_require_subscription' => false,
			'free'                    => false,
			'has_trial'               => true,
		),
		$overrides
	);

	return new class( $cfg ) {
		public $id;
		public $name;
		public $title;
		public $trial_period;
		public $is_require_subscription;
		/** @var array<string,mixed> */
		private $cfg;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->cfg                     = $cfg;
			$this->id                      = $cfg['id'];
			$this->name                    = $cfg['name'];
			$this->title                   = $cfg['title'];
			$this->trial_period            = $cfg['trial_period'];
			$this->is_require_subscription = $cfg['is_require_subscription'];
		}
		public function is_free(): bool { return (bool) $this->cfg['free']; }
		public function has_trial(): bool { return (bool) $this->cfg['has_trial']; }
	};
};

$make_trial_sdk = static function ( array $overrides = array() ) use ( $make_plan, $trial_end ): object {
	$defaults = array(
		'plugin_id'              => '49149',
		'anonymous'              => false,
		'pending_activation'     => false,
		'registered'             => true,
		'registered_ignore_anon' => true,
		'paying'                 => false,
		'free_plan'              => true,
		'trial'                  => false,
		'trial_utilized'         => false,
		'has_active_valid_lic'   => false,
		'can_use_premium'        => false,
		'user'                   => (object) array( 'id' => 901, 'email' => 'owner@example.org' ),
		'site'                   => (object) array(
			'id'             => 5100,
			'plugin_id'      => 49149,
			'plan_id'        => 86810,
			'trial_plan_id'  => null,
			'trial_ends'     => null,
			'is_active'      => true,
			'is_uninstalled' => false,
		),
		'license'                => null,
		'plan_86806'             => $make_plan(),
		'start_return'           => true,
		'start_exception'        => null,
		'on_start_trial'         => null,
		'post_trial'             => true,
		'post_paying'            => false,
		'post_can_use_premium'   => true,
		'post_trial_plan_id'     => 86806,
		'post_trial_ends'        => $trial_end,
		'activation_url'         => 'https://example.org/wp-admin/admin.php?page=archondigital-autoblog',
		'upgrade_url'            => 'https://checkout.freemius.example/adab',
		'account_url'            => 'https://example.org/wp-admin/admin.php?page=archondigital-autoblog-account',
		'is_payments_sandbox'    => true,
	);

	$cfg = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		/** @var array<string,mixed> */
		public array $cfg;
		public int $start_trial_calls    = 0;
		/** @var array<int,array<int,mixed>> */
		public array $start_trial_args     = array();
		public int $sync_calls           = 0;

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
		public function has_active_valid_license( bool $check_exp = true ): bool {
			unset( $check_exp );
			return (bool) $this->cfg['has_active_valid_lic'];
		}
		public function can_use_premium_code(): bool { return (bool) $this->cfg['can_use_premium']; }
		public function get_user() { return $this->cfg['user']; }
		public function get_site() { return $this->cfg['site']; }
		public function _get_license() { return $this->cfg['license']; }
		public function _sync_licenses( $site_license_id = false, $blog_id = null ) {
			unset( $site_license_id, $blog_id );
			$this->sync_calls++;
			return null;
		}
		public function _get_plan_by_id( $id, $allow_sync = true ) {
			unset( $allow_sync );
			if ( (string) $id === '86806' ) {
				return $this->cfg['plan_86806'];
			}
			return false;
		}
		public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
			$this->start_trial_calls++;
			$this->start_trial_args[] = array( $plan_name, $add_sticky_notice );

			if ( is_callable( $this->cfg['on_start_trial'] ) ) {
				call_user_func( $this->cfg['on_start_trial'], $this, $plan_name, $add_sticky_notice );
			}
			if ( $this->cfg['start_exception'] instanceof \Throwable ) {
				throw $this->cfg['start_exception'];
			}
			if ( $this->cfg['start_return'] === true && is_object( $this->cfg['site'] ) ) {
				$this->cfg['trial']                 = (bool) $this->cfg['post_trial'];
				$this->cfg['paying']                = (bool) $this->cfg['post_paying'];
				$this->cfg['can_use_premium']       = (bool) $this->cfg['post_can_use_premium'];
				$this->cfg['trial_utilized']        = true;
				$this->cfg['site']->trial_plan_id   = $this->cfg['post_trial_plan_id'];
				$this->cfg['site']->trial_ends      = $this->cfg['post_trial_ends'];
			}
			return (bool) $this->cfg['start_return'];
		}
		public function get_activation_url(): string { return (string) $this->cfg['activation_url']; }
		public function get_upgrade_url(): string { return (string) $this->cfg['upgrade_url']; }
		public function get_account_url(): string { return (string) $this->cfg['account_url']; }
		public function is_payments_sandbox(): bool { return (bool) $this->cfg['is_payments_sandbox']; }
	};
};

try {
	delete_option( LicenseRepository::OPTION_KEY );
	delete_option( LicenseRepository::INSTANCE_OPTION_KEY );
	delete_option( $lock_key );
	FreemiusTrialService::reset_for_testing();
	LicenseCronScheduler::clear_all();

	// --- PART 1: Eligibility Checks (14 tests) -------------------------------
	$elig_sdk = $make_trial_sdk();
	$elig_ok  = ( new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert(
		$elig_ok['eligible'] === true && $elig_ok['reason'] === 'eligible' && $elig_ok['plan_name'] === 'premium',
		'1. Eligible registered global_pro Free user passes check_eligibility() with plan_name=premium'
	);

	$not_opt_sdk = $make_trial_sdk( array( 'registered' => false, 'registered_ignore_anon' => false, 'user' => null, 'site' => null ) );
	$r2 = ( new FreemiusTrialService( $not_opt_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r2['eligible'] && $r2['reason'] === 'not_opted_in', '2. Not opted-in user fails eligibility closed (not_opted_in)' );

	$anon_sdk = $make_trial_sdk( array( 'anonymous' => true, 'registered' => false, 'registered_ignore_anon' => false ) );
	$r3 = ( new FreemiusTrialService( $anon_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r3['eligible'] && $r3['reason'] === 'anonymous_mode', '3. Anonymous mode user fails eligibility closed (anonymous_mode)' );

	$pend_sdk = $make_trial_sdk( array( 'pending_activation' => true, 'registered' => false ) );
	$r4 = ( new FreemiusTrialService( $pend_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r4['eligible'] && $r4['reason'] === 'pending_activation', '4. Pending activation user fails eligibility closed (pending_activation)' );

	$in_tr_sdk = $make_trial_sdk( array( 'trial' => true, 'free_plan' => true, 'trial_utilized' => true ) );
	$r5 = ( new FreemiusTrialService( $in_tr_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r5['eligible'] && $r5['reason'] === 'already_in_trial', '5. Active trial user fails eligibility closed (already_in_trial)' );

	$used_sdk = $make_trial_sdk( array( 'trial' => false, 'trial_utilized' => true ) );
	$r6 = ( new FreemiusTrialService( $used_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r6['eligible'] && $r6['reason'] === 'trial_already_utilized', '6. Utilized trial fails eligibility closed (trial_already_utilized)' );

	$paid_sdk = $make_trial_sdk( array( 'paying' => true, 'free_plan' => false, 'has_active_valid_lic' => true ) );
	$r7 = ( new FreemiusTrialService( $paid_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r7['eligible'] && $r7['reason'] === 'already_paid', '7. Paid license fails eligibility closed (already_paid)' );

	$inactive_sdk = $make_trial_sdk( array(
		'site' => (object) array( 'plugin_id' => 49149, 'is_active' => false, 'is_uninstalled' => true, 'trial_plan_id' => null ),
	) );
	$r8 = ( new FreemiusTrialService( $inactive_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r8['eligible'] && $r8['reason'] === 'site_inactive', '8. Inactive or uninstalled site fails eligibility closed (site_inactive)' );

	$no_plan_sdk = $make_trial_sdk( array( 'plan_86806' => false ) );
	$r9 = ( new FreemiusTrialService( $no_plan_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r9['eligible'] && $r9['reason'] === 'trial_plan_unavailable', '9. Missing Plan 86806 fails eligibility closed (trial_plan_unavailable)' );

	$no_trial_plan_sdk = $make_trial_sdk( array( 'plan_86806' => $make_plan( array( 'has_trial' => false ) ) ) );
	$r10 = ( new FreemiusTrialService( $no_trial_plan_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r10['eligible'] && $r10['reason'] === 'trial_not_supported_by_plan', '10. Plan 86806 with has_trial=false fails eligibility closed' );

	$pay_req_sdk = $make_trial_sdk( array( 'plan_86806' => $make_plan( array( 'is_require_subscription' => '1' ) ) ) );
	$r11 = ( new FreemiusTrialService( $pay_req_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r11['eligible'] && $r11['reason'] === 'trial_requires_payment', '11. Plan 86806 requiring payment fails eligibility closed (cardless only)' );

	$wrong_days_sdk = $make_trial_sdk( array( 'plan_86806' => $make_plan( array( 'trial_period' => 14 ) ) ) );
	$r12 = ( new FreemiusTrialService( $wrong_days_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	$runner->assert( ! $r12['eligible'] && $r12['reason'] === 'trial_duration_mismatch', '12. Plan 86806 with trial_period != 30 fails eligibility closed' );

	$r13a = ( new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ) )->check_eligibility();
	$r13b = ( new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_INDONESIA_PRO ) )->check_eligibility();
	$runner->assert(
		! $r13a['eligible'] && $r13a['reason'] === 'channel_not_global_pro'
			&& ! $r13b['eligible'] && $r13b['reason'] === 'channel_indonesia_pro_isolated',
		'13. Non-global_pro channels (wp_org_free and indonesia_pro) fail eligibility closed'
	);

	add_option(
		$lock_key,
		array( 'owner' => 'other_worker', 'acquired_at' => $clock_now - 5, 'expires_at' => $clock_now + 55 ),
		'',
		false
	);
	$r14 = ( new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility();
	delete_option( $lock_key );
	$runner->assert( ! $r14['eligible'] && $r14['reason'] === 'trial_start_in_progress', '14. Active duplicate-start DB lock marks check_eligibility() as in_progress' );

	// --- PART 2: Start Trial Workflow & Concurrency (12 tests) ---------------
	$lock_autoload_during_call = null;
	$lock_row_present_during   = false;
	$happy_sdk = $make_trial_sdk(
		array(
			'on_start_trial' => static function () use ( $lock_key, &$lock_autoload_during_call, &$lock_row_present_during ): void {
				global $wpdb;
				$row = get_option( $lock_key, null );
				$lock_row_present_during = is_array( $row ) && ! empty( $row['owner'] );
				if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) ) {
					$lock_autoload_during_call = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $lock_key ) );
				}
			},
		)
	);
	$happy_svc = new FreemiusTrialService( $happy_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$happy_res = $happy_svc->request_trial();

	$runner->assert(
		! empty( $happy_res['ok'] )
			&& ! empty( $happy_res['started'] )
			&& ( $happy_sdk->start_trial_args[0][0] ?? '' ) === 'premium'
			&& ( $happy_sdk->start_trial_args[0][1] ?? true ) === false,
		'15. request_trial() passes $plan->name ("premium", not "86806") and add_sticky_notice=false'
	);
	$runner->assert_same( 1, $happy_sdk->start_trial_calls, '16. start_trial() executes strictly once on happy path' );
	$runner->assert(
		$lock_row_present_during && in_array( $lock_autoload_during_call, array( 'no', 'off', false, '0', 0 ), true ),
		'20. Layer-2 atomic DB lock exists during start_trial() with autoload=false'
	);

	// 17 & 18. Zero retries on false or exception; 24. lock released after exception.
	$repo->clear( true );
	$false_sdk = $make_trial_sdk( array( 'start_return' => false ) );
	$false_res = ( new FreemiusTrialService( $false_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert( empty( $false_res['ok'] ) && $false_sdk->start_trial_calls === 1, '17. Returning false from start_trial() fails closed without retry' );

	$ex_sdk = $make_trial_sdk( array( 'start_exception' => new \RuntimeException( 'Timeout pk_test_99887766 owner@example.org' ) ) );
	$ex_res = ( new FreemiusTrialService( $ex_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert( empty( $ex_res['ok'] ) && $ex_sdk->start_trial_calls === 1, '18. Exception from start_trial() fails closed without retry' );
	$runner->assert_same( null, get_option( $lock_key, null ), '24. DB lock is released cleanly in finally after start_trial() exception' );

	// 19. Ineligible pre-check skips start_trial completely.
	$inelig_res = ( new FreemiusTrialService( $used_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert( empty( $inelig_res['ok'] ) && $used_sdk->start_trial_calls === 0, '19. Ineligible pre-check blocks before calling start_trial()' );

	// 21. Active DB lock blocks concurrent call.
	add_option(
		$lock_key,
		array( 'owner' => 'worker_alpha', 'acquired_at' => $clock_now, 'expires_at' => $clock_now + 60 ),
		'',
		false
	);
	$fresh_sdk = $make_trial_sdk();
	$locked_res = ( new FreemiusTrialService( $fresh_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert(
		empty( $locked_res['ok'] ) && $locked_res['reason'] === 'trial_start_in_progress' && $fresh_sdk->start_trial_calls === 0,
		'21. Active atomic DB lock blocks duplicate request_trial() with trial_start_in_progress'
	);

	// 23. Owner-checked lock release does not remove another worker's lock.
	$still_held = get_option( $lock_key, null );
	$runner->assert(
		is_array( $still_held ) && ( $still_held['owner'] ?? '' ) === 'worker_alpha',
		'23. Lock ownership guard preserves active lock owned by another worker'
	);
	delete_option( $lock_key );

	// 22. Expired lock CAS recovery allows clean acquisition & start.
	$repo->clear( true );
	add_option(
		$lock_key,
		array( 'owner' => 'stale_worker', 'acquired_at' => $clock_now - 120, 'expires_at' => $clock_now - 10 ),
		'',
		false
	);
	$rec_sdk = $make_trial_sdk();
	$rec_res = ( new FreemiusTrialService( $rec_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert(
		! empty( $rec_res['ok'] ) && $rec_sdk->start_trial_calls === 1 && get_option( $lock_key, null ) === null,
		'22. Expired stale lock recovers cleanly via CAS delete and completes single trial start'
	);

	// 25 & 26. Layer-1 re-entrancy guard & post-lock TOCTOU check.
	$repo->clear( true );
	$reentrant_res = null;
	$reentrant_sdk = null;
	$reentrant_sdk = $make_trial_sdk(
		array(
			'on_start_trial' => static function () use ( &$reentrant_sdk, &$reentrant_res, $repo, $clock_fn ): void {
				$inner         = new FreemiusTrialService( $reentrant_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
				$reentrant_res = $inner->request_trial();
			},
		)
	);
	$outer_res = ( new FreemiusTrialService( $reentrant_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert(
		! empty( $outer_res['ok'] )
			&& is_array( $reentrant_res )
			&& empty( $reentrant_res['ok'] )
			&& ( $reentrant_res['reason'] ?? '' ) === 'trial_start_in_progress'
			&& $reentrant_sdk->start_trial_calls === 1,
		'26. Layer-1 in-flight static guard blocks nested re-entrant request_trial() execution'
	);

	// 25. Simulated TOCTOU: state changes after pre-lock is_trial_utilized() check and before post-lock check_eligibility(true).
	$repo->clear( true );
	$toctou_sdk = $make_trial_sdk();
	// Wrapper flips trial_utilized=true on the 1st _get_plan_by_id() call (end of pre-lock check, after pre-lock is_trial_utilized() already ran).
	$toctou_wrapper = new class( $toctou_sdk ) {
		private object $inner;
		private int $plan_lookups = 0;
		public function __construct( object $inner ) { $this->inner = $inner; }
		public function get_id(): string { return $this->inner->get_id(); }
		public function is_anonymous(): bool { return $this->inner->is_anonymous(); }
		public function is_pending_activation(): bool { return $this->inner->is_pending_activation(); }
		public function is_registered( bool $ignore_anon = false ): bool { return $this->inner->is_registered( $ignore_anon ); }
		public function is_paying(): bool { return $this->inner->is_paying(); }
		public function is_free_plan(): bool { return $this->inner->is_free_plan(); }
		public function is_trial(): bool { return $this->inner->is_trial(); }
		public function is_trial_utilized(): bool { return $this->inner->is_trial_utilized(); }
		public function has_active_valid_license(): bool { return $this->inner->has_active_valid_license(); }
		public function can_use_premium_code(): bool { return $this->inner->can_use_premium_code(); }
		public function get_user() { return $this->inner->get_user(); }
		public function get_site() { return $this->inner->get_site(); }
		public function _get_license() { return $this->inner->_get_license(); }
		public function _get_plan_by_id( $id ) {
			$this->plan_lookups++;
			$plan = $this->inner->_get_plan_by_id( $id );
			if ( $this->plan_lookups === 1 ) {
				$this->inner->cfg['trial_utilized'] = true;
			}
			return $plan;
		}
		public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
			return $this->inner->start_trial( $plan_name, $add_sticky_notice );
		}
		public function is_payments_sandbox(): bool { return $this->inner->is_payments_sandbox(); }
	};
	$toctou_res = ( new FreemiusTrialService( $toctou_wrapper, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert(
		empty( $toctou_res['ok'] ) && $toctou_res['reason'] === 'trial_already_utilized' && $toctou_sdk->start_trial_calls === 0 && get_option( $lock_key, null ) === null,
		'25. Post-lock eligibility re-check aborts TOCTOU race without calling start_trial()'
	);

	// R3. Regression: true lock-acquisition TOCTOU race via WordPress added_option hook between pre-check and post-lock re-check.
	$repo->clear( true );
	$hook_toctou_sdk = $make_trial_sdk();
	$toctou_hook_cb  = static function ( string $option ) use ( $lock_key, $hook_toctou_sdk ): void {
		if ( $option === $lock_key ) {
			$hook_toctou_sdk->cfg['trial_utilized'] = true;
		}
	};
	add_action( 'added_option', $toctou_hook_cb );
	try {
		$hook_toctou_res = ( new FreemiusTrialService( $hook_toctou_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	} finally {
		remove_action( 'added_option', $toctou_hook_cb );
	}
	$runner->assert(
		empty( $hook_toctou_res['ok'] )
			&& ( $hook_toctou_res['reason'] ?? '' ) === 'trial_already_utilized'
			&& $hook_toctou_sdk->start_trial_calls === 0
			&& get_option( $lock_key, null ) === null,
		'R3. Regression: added_option race during DB lock acquisition is caught by post-lock eligibility re-check and releases lock'
	);

	// R2. Regression: corrupt lock CAS recovery and CAS mismatch safety (never deletes newer owner lock).
	$repo->clear( true );
	add_option( $lock_key, 'corrupt-lock-payload', '', false );
	$corrupt_sdk = $make_trial_sdk();
	$corrupt_res = ( new FreemiusTrialService( $corrupt_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$cas_svc     = new FreemiusTrialService( $make_trial_sdk(), $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$cas_ref     = new \ReflectionMethod( FreemiusTrialService::class, 'cas_delete_option' );
	$cas_ref->setAccessible( true );
	$stale_val   = array( 'owner' => 'stale_worker', 'acquired_at' => $clock_now - 120, 'expires_at' => $clock_now - 10 );
	$newer_val   = array( 'owner' => 'newer_worker', 'acquired_at' => $clock_now, 'expires_at' => $clock_now + 60 );
	add_option( $lock_key, $newer_val, '', false );
	$cas_mismatch_del = $cas_ref->invoke( $cas_svc, $lock_key, $stale_val );
	$cas_preserved    = get_option( $lock_key, null );
	delete_option( $lock_key );
	$runner->assert(
		! empty( $corrupt_res['ok'] )
			&& $corrupt_sdk->start_trial_calls === 1
			&& $cas_mismatch_del === false
			&& is_array( $cas_preserved )
			&& ( $cas_preserved['owner'] ?? '' ) === 'newer_worker',
		'R2. Regression: corrupt lock recovers via CAS delete while CAS mismatch preserves newer worker lock'
	);

	// --- PART 3: Post-Start Verification & Persistence (10 tests) ------------
	$repo->clear( true );
	LicenseCronScheduler::clear_all();
	$ver_sdk = $make_trial_sdk();
	$ver_res = ( new FreemiusTrialService( $ver_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$persisted = $repo->get();

	$runner->assert(
		! empty( $ver_res['ok'] )
			&& $persisted['provider'] === LicenseStatus::PROVIDER_FREEMIUS
			&& $persisted['checkout_channel'] === 'freemius'
			&& $persisted['status'] === LicenseStatus::TRIAL_ACTIVE
			&& $persisted['plan'] === LicenseStatus::PLAN_TRIAL_30D
			&& $persisted['license_type'] === LicenseStatus::TYPE_TRIAL
			&& $persisted['server_issued'] === true,
		'27. Verified trial persists canonical Freemius trial_active state'
	);
	$runner->assert(
		array_key_exists( 'trial_started_at', $persisted ) && $persisted['trial_started_at'] === null,
		'28. trial_started_at remains null and is never fabricated from trial_ends'
	);

	$fm_after = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert(
		$fm_after->is_premium()
			&& $fm_after->is_available( 'bulk_generation' )
			&& ! $fm_after->is_available( 'image_retrieval' ),
		'29. Active Freemius trial unlocks implemented Premium features via FeatureManager while unimplemented remain locked'
	);
	$runner->assert(
		LicenseCronScheduler::should_schedule_sync( $repo ),
		'36. Verified Freemius trial integrates cleanly with LicenseCronScheduler sync eligibility'
	);

	// R1 & R4. Regression: verify_active_trial_state() accepts null trial_started_at, FeatureManager unlocks all implemented Premium features only, and LicenseCronScheduler runs sync on persisted state.
	$verify_ref = new \ReflectionMethod( FreemiusTrialService::class, 'verify_active_trial_state' );
	$verify_ref->setAccessible( true );
	$verify_svc_r1 = new FreemiusTrialService( $ver_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$verify_r1_res = $verify_ref->invoke( $verify_svc_r1, $ver_sdk );
	$r4_cron_mgr   = new \ArchonDigital\AutoBlog\License\LicenseManager(
		$repo,
		array(
			new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider(
				$ver_sdk,
				array(),
				$clock_fn,
				UpdateGuard::CHANNEL_GLOBAL_PRO
			),
		),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn
	);
	$r4_cron_res = LicenseCronScheduler::run_sync( $r4_cron_mgr, $repo, null, $clock_fn );
	$runner->assert(
		! empty( $verify_r1_res['ok'] )
			&& array_key_exists( 'trial_started_at', $verify_r1_res['normalized'] )
			&& $verify_r1_res['normalized']['trial_started_at'] === null
			&& $fm_after->is_available( 'keyword_research' )
			&& $fm_after->is_available( 'publishing_workflow' )
			&& $fm_after->is_available( 'scheduling_automation' )
			&& $fm_after->is_available( 'ai_seo_recommendations' )
			&& ! $fm_after->is_available( 'ai_image_generation' )
			&& ! $fm_after->is_available( 'adsense_optimization' )
			&& ! empty( $r4_cron_res['ok'] )
			&& ( $r4_cron_res['outcome'] ?? '' ) === 'validated'
			&& $ver_sdk->start_trial_calls === 1,
		'R1 & R4. Regression: verify_active_trial_state accepts null trial_started_at, unlocks implemented Premium features only, and syncs via LicenseCronScheduler'
	);

	$fail_post_cases = array(
		'30. start_trial()=true but post is_trial()=false fails closed' => array(
			'post_trial' => false,
		),
		'31. start_trial()=true but post trial_plan_id=86810 fails closed' => array(
			'post_trial_plan_id' => 86810,
		),
		'32. start_trial()=true but post trial_ends in past fails closed' => array(
			'post_trial_ends' => $past_utc,
		),
		'33. start_trial()=true but post trial_ends > 30d+300s fails closed' => array(
			'post_trial_ends' => gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS + 900 ),
		),
		'34. start_trial()=true but post can_use_premium_code=false fails closed' => array(
			'post_can_use_premium' => false,
		),
		'35. start_trial()=true but post is_paying=true fails closed' => array(
			'post_paying' => true,
		),
	);
	foreach ( $fail_post_cases as $label => $ovr ) {
		$repo->clear( true );
		$bad_sdk = $make_trial_sdk( $ovr );
		$bad_res = ( new FreemiusTrialService( $bad_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
		$after_st = $repo->get();
		$runner->assert(
			empty( $bad_res['ok'] )
				&& empty( $bad_res['entitlement']['is_premium'] )
				&& $after_st['status'] === LicenseStatus::FREE,
			$label
		);
	}

	// --- PART 4: Lifecycle & No Auto-Start Invariants (6 tests) --------------
	$repo->clear( true );
	$spy_sdk = $make_trial_sdk();
	$runner->assert_same( 0, $spy_sdk->start_trial_calls, '37-base. Fresh SDK double starts at 0 start_trial calls' );

	// 37. Activator static source contains zero start_trial.
	$act_src = (string) file_get_contents( $plugin_dir . '/includes/Core/Activator.php' );
	$runner->assert( strpos( $act_src, 'start_trial' ) === false, '37. Activator.php never calls start_trial() on plugin activation' );

	// 38 & 39. Plugin::boot() and FreemiusBootstrap::boot_for_testing(global_pro) never call start_trial() (isolated subprocess).
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';
	Plugin::boot();
	$no_auto_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-trial-no-autostart 2>&1' );
	$runner->assert(
		strpos( $no_auto_out, 'FREEMIUS_TRIAL_NO_AUTOSTART_OK=1' ) !== false,
		'38 & 39. Plugin::boot() and FreemiusBootstrap::boot_for_testing(global_pro) never start trial automatically'
	);

	// 40. LicensePage render never calls start_trial.
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	$runner->assert( ! empty( $admins ), '40-pre. Administrator account exists for LicensePage rendering tests' );
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );
		$render_svc = new FreemiusTrialService( $spy_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		ob_start();
		LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $render_svc );
		ob_end_clean();
	}
	$runner->assert_same( 0, $spy_sdk->start_trial_calls, '40. LicensePage::render_with_dependencies() never triggers start_trial()' );

	// 41. LicenseCronScheduler::run_sync() never triggers start_trial (both free and active Freemius trial sync).
	$cron_free = LicenseCronScheduler::run_sync( null, $repo, null, $clock_fn );
	$active_sync_sdk = $make_trial_sdk(
		array(
			'trial'           => true,
			'trial_utilized'  => true,
			'can_use_premium' => true,
			'site'            => (object) array(
				'id'             => 5102,
				'plugin_id'      => 49149,
				'plan_id'        => 86810,
				'trial_plan_id'  => 86806,
				'trial_ends'     => $trial_end,
				'is_active'      => true,
				'is_uninstalled' => false,
			),
		)
	);
	$repo->save(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'checkout_channel'    => 'freemius',
			'status'              => LicenseStatus::TRIAL_ACTIVE,
			'license_type'        => LicenseStatus::TYPE_TRIAL,
			'plan'                => LicenseStatus::PLAN_TRIAL_30D,
			'product_id'          => '49149',
			'server_issued'       => true,
			'trial_started_at'    => null,
			'expires_at'          => $trial_end,
			'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
			'verified_at'         => gmdate( 'Y-m-d H:i:s', $fixed_now ),
			'last_check_at'       => gmdate( 'Y-m-d H:i:s', $fixed_now ),
			'site_hash'           => LicenseRepository::current_site_hash(),
		)
	);
	$sync_resolver = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn );
	$sync_mgr      = new \ArchonDigital\AutoBlog\License\LicenseManager(
		$repo,
		array(
			new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider(
				$active_sync_sdk,
				array(),
				$clock_fn,
				UpdateGuard::CHANNEL_GLOBAL_PRO
			),
		),
		$sync_resolver,
		$clock_fn
	);
	$cron_active = LicenseCronScheduler::run_sync( $sync_mgr, $repo, null, $clock_fn );
	$repo->clear( true );
	$runner->assert(
		( $cron_free['outcome'] ?? '' ) === 'skipped_no_active_provider'
			&& ! empty( $cron_active['ok'] )
			&& ( $cron_active['outcome'] ?? '' ) === 'validated'
			&& $active_sync_sdk->sync_calls === 1
			&& $active_sync_sdk->start_trial_calls === 0
			&& $spy_sdk->start_trial_calls === 0,
		'41. LicenseCronScheduler::run_sync() never triggers start_trial() across free or active trial syncs'
	);

	// 42. Read-only methods never call start_trial or mutate adab_license_state.
	$before_ro = $repo->get();
	$ro_svc    = new FreemiusTrialService( $spy_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$ro_svc->check_eligibility();
	$ro_svc->get_status_summary();
	$after_ro = $repo->get();
	$runner->assert(
		$spy_sdk->start_trial_calls === 0 && $before_ro === $after_ro,
		'42. check_eligibility() and get_status_summary() never invoke start_trial() or mutate persisted license state'
	);

	// --- PART 5: Security, UI, & Static Contract Checks (6 tests) ------------
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );

		// 43a. Eligible UI.
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $make_trial_sdk(), $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
			UpdateGuard::CHANNEL_GLOBAL_PRO
		);
		$html_elig = (string) ob_get_clean();

		// 43b. Trial Active UI.
		$active_trial_sdk = $make_trial_sdk(
			array(
				'trial'           => true,
				'trial_utilized'  => true,
				'can_use_premium' => true,
				'site'            => (object) array(
					'id'             => 5101,
					'plugin_id'      => 49149,
					'plan_id'        => 86810,
					'trial_plan_id'  => 86806,
					'trial_ends'     => $trial_end,
					'is_active'      => true,
					'is_uninstalled' => false,
				),
			)
		);
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $active_trial_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
			UpdateGuard::CHANNEL_GLOBAL_PRO
		);
		$html_active = (string) ob_get_clean();

		// 43c. Not Opted-In UI.
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $not_opt_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
			UpdateGuard::CHANNEL_GLOBAL_PRO
		);
		$html_not_opt = (string) ob_get_clean();

		// 43d. Utilized / Ineligible UI.
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $used_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
			UpdateGuard::CHANNEL_GLOBAL_PRO
		);
		$html_used = (string) ob_get_clean();

		// 43e. indonesia_pro isolated UI.
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_INDONESIA_PRO ),
			UpdateGuard::CHANNEL_INDONESIA_PRO
		);
		$html_id = (string) ob_get_clean();

		// 43f. wp_org_free UI.
		ob_start();
		LicensePage::render_with_dependencies(
			null,
			null,
			$fixed_now,
			null,
			null,
			null,
			new FreemiusTrialService( $elig_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE ),
			UpdateGuard::CHANNEL_WP_ORG_FREE
		);
		$html_wp_free = (string) ob_get_clean();

		$runner->assert(
			strpos( $html_elig, 'value="adab_start_trial"' ) !== false
				&& strpos( $html_elig, 'Start 30-Day Premium Trial' ) !== false
				&& strpos( $html_active, 'Trial Active' ) !== false
				&& strpos( $html_active, '86806' ) !== false
				&& strpos( $html_active, $trial_end . ' UTC' ) !== false
				&& strpos( $html_active, 'Start 30-Day Premium Trial' ) === false
				&& strpos( $html_not_opt, 'Complete Freemius Opt-In' ) !== false
				&& strpos( $html_not_opt, 'Start 30-Day Premium Trial' ) === false
				&& strpos( $html_used, 'Start 30-Day Premium Trial' ) === false
				&& strpos( $html_id, 'adab-trial-card' ) === false
				&& strpos( $html_wp_free, 'adab-trial-card' ) === false
				&& strpos( $html_wp_free, 'adab-wporg-free-card' ) !== false
				&& strpos( $html_wp_free, 'WordPress.org Free Edition' ) !== false
				&& strpos( $html_wp_free, 'Start 30-Day Premium Trial' ) === false,
			'43. LicensePage renders all Global Pro, wp_org_free, and indonesia_pro trial UI states safely without showing Start button when ineligible/isolated'
		);
	} else {
		$runner->assert( false, '43. Administrator account missing for LicensePage UI assertions' );
	}

	// R5-R11. Hardened License Admin GET Rendering & Freemius Plan Lookup Boundary Regressions.
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );

		// R5. SDK unavailable during LicensePage GET (ui_state=sdk_unavailable, no Start button, no trial start, no Premium).
		$repo->clear( true );
		FreemiusBootstrap::reset_for_testing();
		try {
			$unavail_svc    = new FreemiusTrialService( null, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$unavail_status = $unavail_svc->get_status_summary();
			ob_start();
			LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $unavail_svc );
			$html_unavail = (string) ob_get_clean();
			$fm_unavail   = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
			$runner->assert(
				( $unavail_status['ui_state'] ?? '' ) === 'sdk_unavailable'
					&& ( $unavail_status['reason'] ?? '' ) === 'sdk_unavailable'
					&& empty( $unavail_status['eligible'] )
					&& ( $unavail_status['entitlement_status'] ?? '' ) === LicenseStatus::FREE
					&& ! $fm_unavail->is_premium()
					&& ! $fm_unavail->is_available( 'bulk_generation' )
					&& strpos( $html_unavail, 'Start 30-Day Premium Trial' ) === false
					&& strpos( $html_unavail, 'adab-notice' ) !== false,
				'R5. Regression: SDK unavailable during LicensePage GET renders sdk_unavailable cleanly without trial start or Premium'
			);
		} finally {
			FreemiusBootstrap::boot();
		}

		// R6. Plan lookup returning false on GET uses allow_sync=false, never grants Premium, never starts trial, and renders sdk_unavailable.
		$repo->clear( true );
		$false_plan_allow_sync_args = array();
		$false_plan_base            = $make_trial_sdk( array( 'plan_86806' => false ) );
		$false_plan_sdk             = new class( $false_plan_base, $false_plan_allow_sync_args ) {
			private object $inner;
			/** @var array<int,bool> */
			private $args_ref;
			public int $start_trial_calls = 0;
			/** @param array<int,bool> $args_ref */
			public function __construct( object $inner, array &$args_ref ) {
				$this->inner    = $inner;
				$this->args_ref = &$args_ref;
			}
			public function get_id(): string { return $this->inner->get_id(); }
			public function is_anonymous(): bool { return $this->inner->is_anonymous(); }
			public function is_pending_activation(): bool { return $this->inner->is_pending_activation(); }
			public function is_registered( bool $ignore_anon = false ): bool { return $this->inner->is_registered( $ignore_anon ); }
			public function is_paying(): bool { return $this->inner->is_paying(); }
			public function is_free_plan(): bool { return $this->inner->is_free_plan(); }
			public function is_trial(): bool { return $this->inner->is_trial(); }
			public function is_trial_utilized(): bool { return $this->inner->is_trial_utilized(); }
			public function has_active_valid_license(): bool { return $this->inner->has_active_valid_license(); }
			public function can_use_premium_code(): bool { return $this->inner->can_use_premium_code(); }
			public function get_user() { return $this->inner->get_user(); }
			public function get_site() { return $this->inner->get_site(); }
			public function _get_license() { return $this->inner->_get_license(); }
			public function _get_plan_by_id( $id, $allow_sync = true ) {
				$this->args_ref[] = (bool) $allow_sync;
				return $this->inner->_get_plan_by_id( $id, $allow_sync );
			}
			public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
				$this->start_trial_calls++;
				return $this->inner->start_trial( $plan_name, $add_sticky_notice );
			}
			public function get_activation_url(): string { return $this->inner->get_activation_url(); }
			public function get_upgrade_url(): string { return $this->inner->get_upgrade_url(); }
			public function get_account_url(): string { return $this->inner->get_account_url(); }
			public function is_payments_sandbox(): bool { return $this->inner->is_payments_sandbox(); }
		};
		$false_plan_svc    = new FreemiusTrialService( $false_plan_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$false_plan_status = $false_plan_svc->get_status_summary();
		ob_start();
		LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $false_plan_svc );
		$html_false_plan = (string) ob_get_clean();
		$fm_false_plan   = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
		$runner->assert(
			! empty( $false_plan_allow_sync_args )
				&& $false_plan_allow_sync_args[0] === false
				&& ( $false_plan_status['ui_state'] ?? '' ) === 'sdk_unavailable'
				&& ( $false_plan_status['reason'] ?? '' ) === 'trial_plan_unavailable'
				&& empty( $false_plan_status['eligible'] )
				&& empty( $false_plan_status['trial_active'] )
				&& ( $false_plan_status['entitlement_status'] ?? '' ) === LicenseStatus::FREE
				&& ! $fm_false_plan->is_premium()
				&& ! $fm_false_plan->is_available( 'bulk_generation' )
				&& $false_plan_sdk->start_trial_calls === 0
				&& strpos( $html_false_plan, 'Start 30-Day Premium Trial' ) === false,
			'R6. Regression: _get_plan_by_id() returning false uses allow_sync=false on GET, renders sdk_unavailable, never starts trial or grants Premium'
		);

		// R7. Plan synchronization failure matching Freemius SDK 2.13.5 (`$_plans = false` -> `foreach(false)` E_WARNING) without crashing or globally suppressing errors.
		$repo->clear( true );
		$sync_fail_base = $make_trial_sdk();
		$sync_fail_sdk  = new class( $sync_fail_base ) {
			private object $inner;
			/** @var mixed */
			private $_plans = false;
			public int $sync_plans_calls = 0;
			public int $start_trial_calls = 0;
			public function __construct( object $inner ) { $this->inner = $inner; }
			public function get_id(): string { return $this->inner->get_id(); }
			public function is_anonymous(): bool { return $this->inner->is_anonymous(); }
			public function is_pending_activation(): bool { return $this->inner->is_pending_activation(); }
			public function is_registered( bool $ignore_anon = false ): bool { return $this->inner->is_registered( $ignore_anon ); }
			public function is_paying(): bool { return $this->inner->is_paying(); }
			public function is_free_plan(): bool { return $this->inner->is_free_plan(); }
			public function is_trial(): bool { return $this->inner->is_trial(); }
			public function is_trial_utilized(): bool { return $this->inner->is_trial_utilized(); }
			public function has_active_valid_license(): bool { return $this->inner->has_active_valid_license(); }
			public function can_use_premium_code(): bool { return $this->inner->can_use_premium_code(); }
			public function get_user() { return $this->inner->get_user(); }
			public function get_site() { return $this->inner->get_site(); }
			public function _get_license() { return $this->inner->_get_license(); }
			public function _sync_plans() {
				$this->sync_plans_calls++;
				return $this->_plans;
			}
			public function _get_plan_by_id( $id, $allow_sync = true ) {
				if ( $allow_sync && ( ! is_array( $this->_plans ) || 0 === count( $this->_plans ) ) ) {
					$this->_sync_plans();
				}
				foreach ( $this->_plans as $plan ) {
					if ( $id == $plan->id ) {
						return $plan;
					}
				}
				return false;
			}
			public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
				$this->start_trial_calls++;
				return $this->inner->start_trial( $plan_name, $add_sticky_notice );
			}
			public function get_activation_url(): string { return $this->inner->get_activation_url(); }
			public function get_upgrade_url(): string { return $this->inner->get_upgrade_url(); }
			public function get_account_url(): string { return $this->inner->get_account_url(); }
			public function is_payments_sandbox(): bool { return $this->inner->is_payments_sandbox(); }
		};
		$unrelated_warnings     = array();
		$leaked_foreach_warning = false;
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$unrelated_warnings, &$leaked_foreach_warning ): bool {
				unset( $errno );
				if ( strpos( $errstr, 'adab_unrelated_probe_warning' ) !== false ) {
					$unrelated_warnings[] = $errstr;
					return true;
				}
				if ( stripos( $errstr, 'foreach()' ) !== false ) {
					$leaked_foreach_warning = true;
					return true;
				}
				return false;
			}
		);
		try {
			$sync_fail_svc    = new FreemiusTrialService( $sync_fail_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$sync_fail_get    = $sync_fail_svc->get_status_summary();
			ob_start();
			LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $sync_fail_svc );
			$html_sync_fail        = (string) ob_get_clean();
			$sync_calls_during_get = $sync_fail_sdk->sync_plans_calls;
			$sync_fail_post        = $sync_fail_svc->check_eligibility( false, true );
			// Confirm unrelated warnings are NOT suppressed globally after resolve_eligible_trial_plan() returns.
			trigger_error( 'adab_unrelated_probe_warning', E_USER_WARNING );
		} finally {
			restore_error_handler();
		}
		$fm_sync_fail = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
		$runner->assert(
			( $sync_fail_get['ui_state'] ?? '' ) === 'sdk_unavailable'
				&& ( $sync_fail_get['reason'] ?? '' ) === 'trial_plan_unavailable'
				&& $sync_calls_during_get === 0
				&& empty( $sync_fail_post['eligible'] )
				&& ( $sync_fail_post['reason'] ?? '' ) === 'trial_plan_unavailable'
				&& $sync_fail_sdk->sync_plans_calls === 1
				&& $sync_fail_sdk->start_trial_calls === 0
				&& ! $fm_sync_fail->is_premium()
				&& ! $leaked_foreach_warning
				&& count( $unrelated_warnings ) === 1
				&& strpos( $html_sync_fail, 'Start 30-Day Premium Trial' ) === false,
			'R7. Regression: SDK 2.13.5 _sync_plans() failure / foreach(false) warning fails closed cleanly on GET (zero remote sync) and POST without globally suppressing PHP warnings'
		);

		// R8. Plan lookup throwing an exception does not crash GET, scrubs secrets in diagnostic logs, never starts trial, and never grants Premium.
		$repo->clear( true );
		$log_count_before_ex = count( $captured_logs );
		$ex_plan_base        = $make_trial_sdk();
		$ex_plan_sdk         = new class( $ex_plan_base ) {
			private object $inner;
			public int $start_trial_calls = 0;
			public function __construct( object $inner ) { $this->inner = $inner; }
			public function get_id(): string { return $this->inner->get_id(); }
			public function is_anonymous(): bool { return $this->inner->is_anonymous(); }
			public function is_pending_activation(): bool { return $this->inner->is_pending_activation(); }
			public function is_registered( bool $ignore_anon = false ): bool { return $this->inner->is_registered( $ignore_anon ); }
			public function is_paying(): bool { return $this->inner->is_paying(); }
			public function is_free_plan(): bool { return $this->inner->is_free_plan(); }
			public function is_trial(): bool { return $this->inner->is_trial(); }
			public function is_trial_utilized(): bool { return $this->inner->is_trial_utilized(); }
			public function has_active_valid_license(): bool { return $this->inner->has_active_valid_license(); }
			public function can_use_premium_code(): bool { return $this->inner->can_use_premium_code(); }
			public function get_user() { return $this->inner->get_user(); }
			public function get_site() { return $this->inner->get_site(); }
			public function _get_license() { return $this->inner->_get_license(); }
			public function _get_plan_by_id( $id, $allow_sync = true ) {
				unset( $id, $allow_sync );
				throw new \RuntimeException( 'Plan sync HTTP error pk_test_1234567890abcdef sk_test_secretvalue123' );
			}
			public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
				$this->start_trial_calls++;
				return $this->inner->start_trial( $plan_name, $add_sticky_notice );
			}
			public function get_activation_url(): string { return $this->inner->get_activation_url(); }
			public function get_upgrade_url(): string { return $this->inner->get_upgrade_url(); }
			public function get_account_url(): string { return $this->inner->get_account_url(); }
			public function is_payments_sandbox(): bool { return $this->inner->is_payments_sandbox(); }
		};
		$ex_plan_svc    = new FreemiusTrialService( $ex_plan_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$ex_plan_status = $ex_plan_svc->get_status_summary();
		ob_start();
		LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $ex_plan_svc );
		$html_ex_plan  = (string) ob_get_clean();
		$fm_ex_plan    = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
		$new_ex_logs   = (string) wp_json_encode( array_slice( $captured_logs, $log_count_before_ex ) );
		$runner->assert(
			( $ex_plan_status['ui_state'] ?? '' ) === 'sdk_unavailable'
				&& ( $ex_plan_status['reason'] ?? '' ) === 'trial_plan_unavailable'
				&& empty( $ex_plan_status['eligible'] )
				&& ! $fm_ex_plan->is_premium()
				&& $ex_plan_sdk->start_trial_calls === 0
				&& strpos( $html_ex_plan, 'Start 30-Day Premium Trial' ) === false
				&& strpos( $new_ex_logs, 'Freemius plan lookup threw an exception' ) !== false
				&& strpos( $new_ex_logs, 'RuntimeException' ) !== false
				&& strpos( $new_ex_logs, 'exception_code' ) !== false
				&& strpos( $new_ex_logs, 'Plan sync HTTP error' ) === false
				&& strpos( $new_ex_logs, 'pk_test_1234567890abcdef' ) === false
				&& strpos( $new_ex_logs, 'sk_test_secretvalue123' ) === false,
			'R8. Regression: _get_plan_by_id() exception renders sdk_unavailable safely, scrubs secrets in logs, never starts trial or grants Premium'
		);

		// R9. Eligible cached plan & active Freemius trial status remain unaffected on GET rendering.
		$repo->clear( true );
		$cached_ok_sdk    = $make_trial_sdk();
		$cached_ok_svc    = new FreemiusTrialService( $cached_ok_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$cached_ok_status = $cached_ok_svc->get_status_summary();
		$active_get_sdk   = $make_trial_sdk(
			array(
				'trial'           => true,
				'trial_utilized'  => true,
				'can_use_premium' => true,
				'plan_86806'      => false,
				'site'            => (object) array(
					'id'             => 5109,
					'plugin_id'      => 49149,
					'plan_id'        => 86810,
					'trial_plan_id'  => 86806,
					'trial_ends'     => $trial_end,
					'is_active'      => true,
					'is_uninstalled' => false,
				),
			)
		);
		$active_get_status = ( new FreemiusTrialService( $active_get_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status_summary();
		$runner->assert(
			( $cached_ok_status['ui_state'] ?? '' ) === 'eligible'
				&& ! empty( $cached_ok_status['eligible'] )
				&& ( $cached_ok_status['plan_name'] ?? '' ) === 'premium'
				&& $cached_ok_sdk->start_trial_calls === 0
				&& ( $active_get_status['ui_state'] ?? '' ) === 'trial_active'
				&& ! empty( $active_get_status['trial_active'] )
				&& $active_get_sdk->start_trial_calls === 0,
			'R9. Regression: Existing eligible trial and active trial GET statuses remain accurate without calling start_trial()'
		);
	} else {
		$runner->assert( false, 'R5-R9. Administrator account missing for LicensePage GET hardening assertions' );
	}

	// 44. Subprocess admin-post probes.
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	foreach ( array( 'license-start-trial-cap-denied', 'license-start-trial-editor-denied' ) as $probe_403 ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $probe_403 ) . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"44a. {$probe_403} denies access with HTTP 403"
		);
	}
	$get_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-start-trial-get-rejected 2>&1' );
	$runner->assert(
		strpos( $get_out, 'WP_DIE_STATUS=405' ) !== false && strpos( $get_out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
		'44b. license-start-trial-get-rejected rejects GET even with valid nonce using HTTP 405'
	);
	$nonce_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-start-trial-nonce-invalid 2>&1' );
	$runner->assert(
		strpos( $nonce_out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
		'44c. license-start-trial-nonce-invalid rejects missing/invalid nonce cleanly'
	);

	// 45. Admin::handle_start_trial signature + action constant.
	$hst_ref = new \ReflectionMethod( Admin::class, 'handle_start_trial' );
	$runner->assert(
		$hst_ref->getNumberOfParameters() === 0
			&& Admin::LICENSE_START_TRIAL_NONCE === 'adab_start_trial'
			&& has_action( 'admin_post_adab_start_trial', array( Admin::class, 'handle_start_trial' ) ) !== false,
		'45. Admin::handle_start_trial() declares 0 parameters and is registered on admin_post_adab_start_trial'
	);

	// 46. Logs never leak pk_test_* or sk_* secrets.
	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, 'pk_test_99887766' ) === false
			&& strpos( $logs_json, 'pk_test_1234567890abcdef' ) === false,
		'46. Captured logs redact Freemius keys/secrets cleanly'
	);

	// 47. Subprocess LogicException guard outside ADAB_RUNNING_TESTS=true.
	$guard_script = tempnam( sys_get_temp_dir(), 'adab_fst_guard_' );
	if ( is_string( $guard_script ) && $guard_script !== '' ) {
		try {
			$g_src = "<?php\n"
				. 'define( \'ABSPATH\', ' . var_export( rtrim( $plugin_dir, '/\\' ) . DIRECTORY_SEPARATOR, true ) . " );\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. 'require_once ' . var_export( $plugin_dir . '/includes/Autoloader.php', true ) . ";\n"
				. "\\ArchonDigital\\AutoBlog\\Autoloader::register();\n"
				. "\$c1 = false; \$c2 = false;\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService( new \\stdClass() ); } catch ( \\LogicException \$e ) { \$c1 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService::reset_for_testing(); } catch ( \\LogicException \$e ) { \$c2 = true; }\n"
				. "echo ( \$c1 && \$c2 ) ? \"TRIAL_GUARD_OK=1\\n\" : \"TRIAL_GUARD_OK=0\\n\";\n";
			file_put_contents( $guard_script, $g_src );
			$g_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $guard_script ) . ' 2>&1' );
			$runner->assert( strpos( $g_out, 'TRIAL_GUARD_OK=1' ) !== false, '47. FreemiusTrialService test overrides & reset throw LogicException outside ADAB_RUNNING_TESTS=true' );
		} finally {
			if ( file_exists( $guard_script ) ) {
				unlink( $guard_script );
			}
		}
	}

	// 48. Static contract check & real SDK probe.
	$trial_src = (string) file_get_contents( $plugin_dir . '/includes/License/FreemiusTrialService.php' );
	$code_only = '';
	foreach ( token_get_all( $trial_src ) as $tok ) {
		if ( is_array( $tok ) ) {
			if ( $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT ) {
				continue;
			}
			$code_only .= $tok[1];
		} else {
			$code_only .= $tok;
		}
	}
	$forbidden = array(
		'/\bfs_dynamic_init\s*\(/',
		'/vendor\/freemius\/start\.php/',
		'/->\s*get_plan_by_name\s*\(/',
		'/->\s*_sync_license\s*\(/',
		'/->\s*activate_license\s*\(/',
		'/->\s*_deactivate_license\s*\(/',
		'/delete_account_event/',
		'/\b(?:get|set|delete)_transient\s*\(/',
	);
	$hits = array();
	foreach ( $forbidden as $pat ) {
		if ( preg_match( $pat, $code_only ) === 1 ) {
			$hits[] = $pat;
		}
	}
	$real_probe     = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-trial-real-sdk 2>&1' );
	$real_probe_out = $real_probe['output'];
	$runner->assert(
		$hits === array()
			&& $real_probe['exit_code'] === 0
			&& strpos( $real_probe_out, 'FREEMIUS_TRIAL_REAL_SDK_FAIL' ) === false
			&& ( strpos( $real_probe_out, 'FREEMIUS_TRIAL_REAL_SDK_OK=1' ) !== false
				|| strpos( $real_probe_out, 'FREEMIUS_TRIAL_REAL_SDK_SKIPPED=1' ) !== false ),
		'48. FreemiusTrialService passes static SDK/lock contract audit and real vendor/freemius trial probe'
	);

	// R10. Production-mode (ADAB_RUNNING_TESTS=false) construction, get_status_summary(), LicensePage::render(), and strict constructor guards.
	$prod_script = tempnam( sys_get_temp_dir(), 'adab_prod_render_' );
	if ( is_string( $prod_script ) && $prod_script !== '' ) {
		try {
			$p_src = "<?php\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. 'require_once ' . var_export( $plugin_dir . '/tests/bootstrap.php', true ) . ";\n"
				. "\$ctx_disabled = ( \\ArchonDigital\\AutoBlog\\License\\EntitlementResolver::can_create_test_fixture() === false );\n"
				. "\$svc = new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService();\n"
				. "\$clock_ref = new \\ReflectionProperty( \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService::class, 'clock' );\n"
				. "\$clock_ref->setAccessible( true );\n"
				. "\$no_prod_closure = ( \$clock_ref->getValue( \$svc ) === null );\n"
				. "\$summary = \$svc->get_status_summary();\n"
				. "\$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );\n"
				. "if ( ! empty( \$admins ) ) { wp_set_current_user( \$admins[0]->ID ); }\n"
				. "ob_start();\n"
				. "\\ArchonDigital\\AutoBlog\\Admin\\LicensePage::render();\n"
				. "\$html = (string) ob_get_clean();\n"
				. "\$g1 = false; \$g2 = false; \$g3 = false; \$g4 = false; \$g5 = false; \$g6 = false;\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService( new \\stdClass() ); } catch ( \\LogicException \$e ) { \$g1 = true; }\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService( null, null, null, static function (): int { return 1; } ); } catch ( \\LogicException \$e ) { \$g2 = true; }\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService( null, null, null, null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$g3 = true; }\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\Providers\\FreemiusLicenseProvider( new \\stdClass() ); } catch ( \\LogicException \$e ) { \$g4 = true; }\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\Providers\\FreemiusLicenseProvider( null, array(), static function (): int { return 1; } ); } catch ( \\LogicException \$e ) { \$g5 = true; }\n"
				. "try { new \\ArchonDigital\\AutoBlog\\License\\Providers\\FreemiusLicenseProvider( null, array(), null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$g6 = true; }\n"
				. "\$render_ok = ! empty( \$summary['channel'] ) && strpos( \$html, 'adab-wrap' ) !== false && strpos( \$html, 'Resolved Feature Entitlements' ) !== false && strpos( \$html, 'Start 30-Day Premium Trial' ) === false;\n"
				. "\$all_ok = \$ctx_disabled && \$no_prod_closure && \$render_ok && \$g1 && \$g2 && \$g3 && \$g4 && \$g5 && \$g6;\n"
				. "echo \$all_ok ? \"PROD_LICENSE_GET_OK=1\\n\" : \"PROD_LICENSE_GET_FAIL\\n\";\n";
			file_put_contents( $prod_script, $p_src );
			$prod_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $prod_script ) . ' 2>&1' );
			$runner->assert(
				strpos( $prod_out, 'PROD_LICENSE_GET_OK=1' ) !== false
					&& strpos( $prod_out, 'LogicException' ) === false
					&& strpos( $prod_out, 'Fatal error' ) === false,
				'R10. Regression: Production FreemiusTrialService & LicensePage::render() outside CLI test mode throw zero LogicException, allocate zero closures, and reject test overrides'
			);
		} finally {
			if ( file_exists( $prod_script ) ) {
				unlink( $prod_script );
			}
		}
	}

	// R11. Production-mode (ADAB_RUNNING_TESTS=false) LicensePage::render() with Global Pro FreemiusBootstrap singleton initialized.
	$prod_fs_script = tempnam( sys_get_temp_dir(), 'adab_prod_fs_render_' );
	if ( is_string( $prod_fs_script ) && $prod_fs_script !== '' ) {
		try {
			$pf_src = "<?php\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. "if ( ! defined( 'ADAB_DISTRIBUTION_CHANNEL' ) ) { define( 'ADAB_DISTRIBUTION_CHANNEL', 'global_pro' ); }\n"
				. "if ( ! defined( 'ADAB_FREEMIUS_PUBLIC_KEY' ) ) { define( 'ADAB_FREEMIUS_PUBLIC_KEY', 'pk_test_1234567890abcdef' ); }\n"
				. 'require_once ' . var_export( $plugin_dir . '/tests/bootstrap.php', true ) . ";\n"
				. "\$svc = new \\ArchonDigital\\AutoBlog\\License\\FreemiusTrialService();\n"
				. "\$summary = \$svc->get_status_summary();\n"
				. "\$init_before = \\ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap::init_count();\n"
				. "\$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );\n"
				. "if ( ! empty( \$admins ) ) { wp_set_current_user( \$admins[0]->ID ); }\n"
				. "ob_start();\n"
				. "\\ArchonDigital\\AutoBlog\\Admin\\LicensePage::render();\n"
				. "\$html = (string) ob_get_clean();\n"
				. "\$init_after = \\ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap::init_count();\n"
				. "\$ch = \\ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap::resolve_channel();\n"
				. "\$single_sdk_ok = ( \$ch !== 'global_pro' ) ? ( \$init_after === 0 ) : ( \$init_before <= 1 && \$init_after === \$init_before );\n"
				. "\$ok = ( \\ArchonDigital\\AutoBlog\\License\\EntitlementResolver::can_create_test_fixture() === false )\n"
				. "    && \$single_sdk_ok\n"
				. "    && is_array( \$summary )\n"
				. "    && isset( \$summary['ui_state'] )\n"
				. "    && strpos( \$html, 'adab-wrap' ) !== false;\n"
				. "echo \$ok ? \"PROD_FS_SINGLETON_GET_OK=1\\n\" : \"PROD_FS_SINGLETON_GET_FAIL\\n\";\n";
			file_put_contents( $prod_fs_script, $pf_src );
			$prod_fs_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $prod_fs_script ) . ' 2>&1' );
			$runner->assert(
				strpos( $prod_fs_out, 'PROD_FS_SINGLETON_GET_OK=1' ) !== false
					&& strpos( $prod_fs_out, 'LogicException' ) === false
					&& strpos( $prod_fs_out, 'Fatal error' ) === false,
				'R11. Regression: Production Global Pro LicensePage::render() reuses FreemiusBootstrap singleton cleanly without second SDK init or LogicException'
			);
		} finally {
			if ( file_exists( $prod_fs_script ) ) {
				unlink( $prod_fs_script );
			}
		}
	}

	// R12. Static audit: FreemiusTrialService never passes $this->clock, $this->sdk, or $sdk directly to new FreemiusLicenseProvider() outside create_freemius_provider().
	$create_count = substr_count( $code_only, 'new FreemiusLicenseProvider' );
	$runner->assert(
		$create_count === 2
			&& strpos( $code_only, '$this->create_freemius_provider()' ) !== false
			&& strpos( $code_only, 'new FreemiusLicenseProvider( $sdk' ) === false
			&& strpos( $code_only, 'new FreemiusLicenseProvider($sdk' ) === false,
		'R12. Regression: FreemiusTrialService routes all provider instantiation through create_freemius_provider() with separated production/test paths'
	);

	// R13. Stage 8C-3C.4-R2: All 9 cardless trial UI states, accurate trial/pending key hint, & invalid-channel dispatch_start_trial fail-closed.
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );
		$repo->clear( true );

		// R13a: sdk_unavailable (incomplete SDK configuration message).
		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, '' );
		try {
			$r13_unavail_svc    = new FreemiusTrialService( null, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$r13_unavail_status = $r13_unavail_svc->get_status_summary();
			ob_start();
			try {
				LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $r13_unavail_svc, UpdateGuard::CHANNEL_GLOBAL_PRO );
			} finally {
				$r13_unavail_html = (string) ob_get_clean();
			}
		} finally {
			FreemiusBootstrap::reset_for_testing();
		}

		// R13b: not_opted_in & pending_activation.
		$r13_not_opt_sdk  = $make_trial_sdk( array( 'registered' => false, 'registered_ignore_anon' => false, 'anonymous' => false, 'user' => null, 'site' => null ) );
		$r13_not_opt_stat = ( new FreemiusTrialService( $r13_not_opt_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status_summary();

		$r13_pend_sdk  = $make_trial_sdk( array( 'pending_activation' => true, 'registered' => false, 'registered_ignore_anon' => false ) );
		$r13_pend_svc  = new FreemiusTrialService( $r13_pend_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$r13_pend_stat = $r13_pend_svc->get_status_summary();
		ob_start();
		try {
			LicensePage::render_with_dependencies(
				new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider( $r13_pend_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
				null,
				$fixed_now,
				null,
				null,
				null,
				$r13_pend_svc,
				UpdateGuard::CHANNEL_GLOBAL_PRO
			);
		} finally {
			$r13_pend_html = (string) ob_get_clean();
		}

		// R13c: eligible + trial_active (verifies cardless trial hint instead of "None") + trial_expired + paid_active.
		$r13_elig_stat = ( new FreemiusTrialService( $make_trial_sdk(), $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status_summary();

		$r13_active_sdk = $make_trial_sdk(
			array(
				'trial'           => true,
				'trial_utilized'  => true,
				'can_use_premium' => true,
				'site'            => (object) array(
					'id'             => 5120,
					'plugin_id'      => 49149,
					'plan_id'        => 86810,
					'trial_plan_id'  => 86806,
					'trial_ends'     => $trial_end,
					'is_active'      => true,
					'is_uninstalled' => false,
				),
			)
		);
		$r13_active_svc  = new FreemiusTrialService( $r13_active_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$r13_active_stat = $r13_active_svc->get_status_summary();
		ob_start();
		try {
			LicensePage::render_with_dependencies(
				new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider( $r13_active_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
				null,
				$fixed_now,
				null,
				null,
				null,
				$r13_active_svc,
				UpdateGuard::CHANNEL_GLOBAL_PRO
			);
		} finally {
			$r13_active_html = (string) ob_get_clean();
		}
		$hint_pos        = strpos( $r13_active_html, 'License Key Hint' );
		$hint_slice      = $hint_pos !== false ? substr( $r13_active_html, $hint_pos, 320 ) : '';

		$r13_exp_stat  = ( new FreemiusTrialService( $used_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status_summary();
		$r13_paid_sdk  = $make_trial_sdk( array( 'paying' => true, 'has_active_valid_lic' => true, 'free_plan' => false, 'can_use_premium' => true ) );
		$r13_paid_stat = ( new FreemiusTrialService( $r13_paid_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status_summary();

		// R13d: existing_provider_protected blocks trial offer when active AD license exists.
		$kp_r13 = LicenseTestHelper::generate_keypair();
		$repo->save(
			LicenseTestHelper::signed_archondigital_state(
				array(
					'status'       => LicenseStatus::ACTIVE,
					'license_type' => LicenseStatus::TYPE_ANNUAL,
					'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
					'expires_at'   => $trial_end,
					'key_hint'     => '****-R13A',
				),
				$kp_r13['secret_bin'],
				$fixed_now
			)
		);
		$r13_prot_svc  = new FreemiusTrialService( $make_trial_sdk(), $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$r13_prot_stat = $r13_prot_svc->get_status_summary();
		ob_start();
		try {
			LicensePage::render_with_dependencies( null, null, $fixed_now, null, $kp_r13['verifier'], null, $r13_prot_svc, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$r13_prot_html = (string) ob_get_clean();
		}

		// R13e: remote_sync_unverified blocks trial offer when persisted status === UNKNOWN.
		$repo->save(
			array(
				'provider'         => LicenseStatus::PROVIDER_FREEMIUS,
				'checkout_channel' => 'freemius',
				'status'           => LicenseStatus::UNKNOWN,
				'license_type'     => LicenseStatus::TYPE_UNKNOWN,
				'plan'             => LicenseStatus::PLAN_FREE,
				'last_error_code'  => LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				'site_hash'        => LicenseRepository::current_site_hash(),
			)
		);
		$r13_unk_svc  = new FreemiusTrialService( $make_trial_sdk(), $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$r13_unk_stat = $r13_unk_svc->get_status_summary();
		$r13_unk_req  = $r13_unk_svc->request_trial();
		ob_start();
		try {
			LicensePage::render_with_dependencies( null, null, $fixed_now, null, null, null, $r13_unk_svc, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$r13_unk_html = (string) ob_get_clean();
		}

		// R13f: Invalid channel POST Admin::dispatch_start_trial fails closed with HTTP 400 and preserves persisted state.
		$orig_post_r13   = $_POST;
		$orig_req_r13    = $_REQUEST;
		$orig_method_r13 = $_SERVER['REQUEST_METHOD'] ?? null;
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'action'   => 'adab_start_trial',
				'_wpnonce' => wp_create_nonce( Admin::LICENSE_START_TRIAL_NONCE ),
			);
			$_REQUEST                  = $_POST;
			$r13_inv_ch_res            = Admin::dispatch_start_trial( null, 'invalid_channel_r13', false );
		} finally {
			$_POST    = $orig_post_r13;
			$_REQUEST = $orig_req_r13;
			if ( $orig_method_r13 !== null ) {
				$_SERVER['REQUEST_METHOD'] = $orig_method_r13;
			} else {
				unset( $_SERVER['REQUEST_METHOD'] );
			}
		}

		$runner->assert(
			( $r13_unavail_status['ui_state'] ?? '' ) === 'sdk_unavailable'
				&& strpos( (string) ( $r13_unavail_status['diagnostic_message'] ?? '' ), 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false
				&& strpos( $r13_unavail_html, 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false
				&& ( $r13_not_opt_stat['ui_state'] ?? '' ) === 'not_opted_in'
				&& ( $r13_pend_stat['ui_state'] ?? '' ) === 'pending_activation'
				&& strpos( $r13_pend_html, 'Freemius Email Confirmation Pending:' ) !== false
				&& strpos( $r13_pend_html, 'Pending email confirmation / sync incomplete' ) !== false
				&& ( $r13_elig_stat['ui_state'] ?? '' ) === 'eligible'
				&& ( $r13_active_stat['ui_state'] ?? '' ) === 'trial_active'
				&& strpos( $r13_active_html, 'License Key not required for cardless trial' ) !== false
				&& $hint_slice !== ''
				&& strpos( $hint_slice, 'License Key not required for cardless trial' ) !== false
				&& strpos( $hint_slice, '<code>None</code>' ) === false
				&& ( $r13_exp_stat['ui_state'] ?? '' ) === 'trial_expired'
				&& ( $r13_paid_stat['ui_state'] ?? '' ) === 'paid_active'
				&& ( $r13_prot_stat['ui_state'] ?? '' ) === 'existing_provider_protected'
				&& empty( $r13_prot_stat['eligible'] )
				&& strpos( $r13_prot_html, 'Start 30-Day Premium Trial' ) === false
				&& ( $r13_unk_stat['ui_state'] ?? '' ) === 'remote_sync_unverified'
				&& empty( $r13_unk_stat['eligible'] )
				&& empty( $r13_unk_req['ok'] )
				&& ( $r13_unk_req['reason'] ?? '' ) === 'remote_sync_unverified'
				&& strpos( $r13_unk_html, 'Start 30-Day Premium Trial' ) === false
				&& is_array( $r13_inv_ch_res )
				&& (int) ( $r13_inv_ch_res['http_status'] ?? 0 ) === 400
				&& ( $r13_inv_ch_res['notice_type'] ?? '' ) === 'error'
				&& ( $repo->get()['status'] ?? '' ) === LicenseStatus::UNKNOWN,
			'R13. Regression: All 9 cardless trial UI states, cardless key-hint accuracy, protected/unverified blockers, and invalid-channel dispatch_start_trial HTTP 400 guard work fail-closed'
		);
		$repo->clear( true );
	}
} finally {
	wp_set_current_user( 0 );
	Logger::set_sink( null );
	delete_option( $lock_key );
	FreemiusTrialService::reset_for_testing();
	LicenseCronScheduler::clear_all();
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
