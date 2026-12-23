<?php
/**
 * Stage 8C-3D: Freemius Sandbox E2E Readiness, Safeguards & Regression Test Suite.
 *
 * Covers:
 * - FreemiusBootstrap authoritative SDK version check, Sandbox/Live environment
 *   detection (never inferred from localhost), optional ADAB_FREEMIUS_REQUIRE_SANDBOX
 *   guard, non-secret environment_diagnostics(), and Suite 20 static-scan invariants.
 * - FreemiusTrialService sandbox E2E guard enforcement (pre-lock and post-lock TOCTOU),
 *   blocking trial restart when trial_already_utilized even in sandbox mode,
 *   post-start valid user verification, and secret-free exception/warning logging.
 * - FreemiusLicenseProvider strict http_probe JSON validation on HTTP 2xx bodies
 *   (malformed JSON / HTML error pages fail closed as remote_failed and preserve AD state)
 *   plus strict integer/digit-string quota enforcement and plan/expiration contradictions.
 * - Admin symmetric cross-channel isolation for ArchonDigital refresh/deactivate
 *   outside indonesia_pro (preserving persisted state & encrypted instance token).
 * - LicensePage channel-accurate ArchonDigital Retry Deactivation visibility,
 *   non-secret Freemius Environment / SDK Version rendering, and Sandbox Guard warning.
 * - Deterministic offline TTL cap (604800s), grace cap (604800s), expired trial -> Free,
 *   and corrupt local state fail-closed behavior.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\LicensePage;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '24 Freemius Sandbox E2E Readiness (Stage 8C-3D)' );

$plugin_dir    = dirname( __DIR__, 2 );
$fixed_now     = 1785000000;
$clock_fn      = static function () use ( $fixed_now ): int {
	return $fixed_now;
};
$trial_end     = gmdate( 'Y-m-d H:i:s', $fixed_now + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS - 600 );
$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$orig_method   = $_SERVER['REQUEST_METHOD'] ?? null;
$orig_post     = $_POST;
$orig_request  = $_REQUEST;
$orig_env_raw  = getenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' );
$test_secrets  = new SecretManager( str_repeat( 'd4', 32 ) );
$kp            = LicenseTestHelper::generate_keypair();
$site_hash     = LicenseRepository::current_site_hash();
$lock_key      = FreemiusTrialService::LOCK_OPTION_PREFIX . substr( $site_hash, 0, 24 );
$captured_logs = array();

$restore_sandbox_env = static function () use ( $orig_env_raw ): void {
	if ( $orig_env_raw === false ) {
		putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' );
	} else {
		putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX=' . $orig_env_raw );
	}
};

$make_env_sdk = static function ( array $overrides = array() ) use ( $trial_end ): object {
	$defaults = array(
		'plugin_id'                => '49149',
		'is_payments_sandbox'      => true,
		'is_live'                  => false,
		'has_sandbox_method'       => true,
		'has_live_method'          => true,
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
		'user'                     => (object) array(
			'id'    => 910,
			'email' => 'sandbox@example.org',
		),
		'site'                     => (object) array(
			'id'             => 710,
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
		'on_start_trial'           => null,
		'on_plan_lookup'           => null,
		'on_sync'                  => null,
		'sync_return'              => array(),
		'license_obj'              => null,
		'start_trial_calls'        => 0,
		'activation_url'           => 'https://example.test/wp-admin/admin.php?page=archondigital-autoblog',
		'upgrade_url'              => 'https://example.test/wp-admin/admin.php?page=archondigital-autoblog-pricing',
		'account_url'              => 'https://example.test/wp-admin/admin.php?page=archondigital-autoblog-account',
		'trial_end'                => $trial_end,
	);
	$cfg      = array_merge( $defaults, $overrides );

	return new class( $cfg ) {
		/** @var array<string,mixed> */
		public array $cfg;

		/** @param array<string,mixed> $cfg */
		public function __construct( array $cfg ) {
			$this->cfg = $cfg;
		}
		public function get_id(): string { return (string) $this->cfg['plugin_id']; }
		public function is_payments_sandbox(): bool {
			if ( empty( $this->cfg['has_sandbox_method'] ) ) {
				throw new \BadMethodCallException( 'Unavailable' );
			}
			return (bool) $this->cfg['is_payments_sandbox'];
		}
		public function is_live(): bool {
			if ( empty( $this->cfg['has_live_method'] ) ) {
				throw new \BadMethodCallException( 'Unavailable' );
			}
			return (bool) $this->cfg['is_live'];
		}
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
		public function get_activation_url(): string { return (string) $this->cfg['activation_url']; }
		public function get_upgrade_url(): string { return (string) $this->cfg['upgrade_url']; }
		public function get_account_url(): string { return (string) $this->cfg['account_url']; }
		public function _get_plan_by_id( string $plan_id, bool $sync = true ) {
			if ( is_callable( $this->cfg['on_plan_lookup'] ) ) {
				return call_user_func( $this->cfg['on_plan_lookup'], $plan_id, $sync );
			}
			return $plan_id === '86806' ? $this->cfg['plan'] : false;
		}
		public function start_trial( string $plan_name, bool $is_require_payment = false ) {
			$this->cfg['start_trial_calls']++;
			if ( is_callable( $this->cfg['on_start_trial'] ) ) {
				return call_user_func( $this->cfg['on_start_trial'], $this, $plan_name, $is_require_payment );
			}
			$this->cfg['is_trial']           = true;
			$this->cfg['can_use_premium']    = true;
			$this->cfg['site']->trial_plan_id = '86806';
			$this->cfg['site']->trial_ends    = $this->cfg['trial_end'];
			return true;
		}
		public function _sync_licenses() {
			if ( is_callable( $this->cfg['on_sync'] ) ) {
				call_user_func( $this->cfg['on_sync'], $this );
			}
			return $this->cfg['sync_return'];
		}
	};
};

Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ): void {
		$captured_logs[] = $entry;
	}
);

try {
	// 1. FreemiusBootstrap static-scan invariants preserved + SDK version & environment mode detection.
	$bs_src = (string) file_get_contents( $plugin_dir . '/includes/License/FreemiusBootstrap.php' );
	$runner->assert(
		strpos( $bs_src, 'secret_key' ) === false
			&& strpos( $bs_src, '->start_trial' ) === false
			&& strpos( $bs_src, 'delete_account_event' ) === false
			&& strpos( $bs_src, 'wp_org_gatekeeper' ) === false,
		'S8D-01. FreemiusBootstrap.php preserves all Suite 20 static-scan invariants (no secret_key, start_trial, delete_account_event, wp_org_gatekeeper)'
	);

	$sandbox_sdk = $make_env_sdk( array( 'is_payments_sandbox' => true, 'is_live' => false ) );
	$live_sdk    = $make_env_sdk( array( 'is_payments_sandbox' => false, 'is_live' => true ) );
	$unknown_sdk = new \stdClass();
	$live_only   = new class() {
		public function is_live(): bool { return true; }
	};
	$sand_only   = new class() {
		public function is_live(): bool { return false; }
	};

	$runner->assert(
		FreemiusBootstrap::environment_mode( $sandbox_sdk ) === 'sandbox'
			&& FreemiusBootstrap::environment_mode( $live_sdk ) === 'live'
			&& FreemiusBootstrap::environment_mode( $unknown_sdk ) === 'unknown'
			&& FreemiusBootstrap::environment_mode( $live_only ) === 'live'
			&& FreemiusBootstrap::environment_mode( $sand_only ) === 'sandbox'
			&& FreemiusBootstrap::environment_mode( null ) === 'unknown',
		'S8D-02. environment_mode() resolves sandbox/live/unknown solely from authoritative SDK flags (never localhost)'
	);

	putenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX=1' );
	$allow_sandbox = FreemiusBootstrap::is_transaction_action_allowed( $sandbox_sdk );
	$block_live    = FreemiusBootstrap::is_transaction_action_allowed( $live_sdk );
	$block_unknown = FreemiusBootstrap::is_transaction_action_allowed( $unknown_sdk );
	$diag          = FreemiusBootstrap::environment_diagnostics( $sandbox_sdk );
	$diag_json     = (string) wp_json_encode( $diag );
	$runner->assert(
		FreemiusBootstrap::is_sandbox_e2e_guard_enabled() === true
			&& ( $allow_sandbox['allowed'] ?? false ) === true
			&& ( $block_live['allowed'] ?? true ) === false
			&& ( $block_live['reason'] ?? '' ) === 'sandbox_required_live_detected'
			&& ( $block_unknown['allowed'] ?? true ) === false
			&& ( $block_unknown['reason'] ?? '' ) === 'sandbox_mode_unverified'
			&& ( $diag['environment_mode'] ?? '' ) === 'sandbox'
			&& ( $diag['sandbox_guard_enabled'] ?? false ) === true
			&& strpos( $diag_json, 'pk_' ) === false
			&& strpos( $diag_json, 'sk_' ) === false,
		'S8D-03. ADAB_FREEMIUS_REQUIRE_SANDBOX blocks live/unknown SDKs, allows sandbox SDK, and emits non-secret diagnostics'
	);

	$expected_ver_compat = FreemiusBootstrap::sdk_version() !== ''
		? version_compare( FreemiusBootstrap::sdk_version(), FreemiusBootstrap::MIN_SDK_VERSION, '>=' )
		: false;
	$runner->assert_same(
		$expected_ver_compat,
		FreemiusBootstrap::is_sdk_version_compatible(),
		'S8D-04. is_sdk_version_compatible() matches WP_FS__SDK_VERSION against MIN_SDK_VERSION'
	);

	// 2. FreemiusTrialService sandbox guard enforcement (pre-lock + post-lock TOCTOU), utilized block, user check, and log scrubbing.
	$repo->clear( true );
	FreemiusTrialService::reset_for_testing();
	delete_option( $lock_key );

	$live_trial_sdk = $make_env_sdk( array( 'is_payments_sandbox' => false, 'is_live' => true ) );
	$live_trial_svc = new FreemiusTrialService( $live_trial_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$live_req       = $live_trial_svc->request_trial();
	$live_sum       = $live_trial_svc->get_status_summary();
	$runner->assert(
		( $live_req['ok'] ?? true ) === false
			&& ( $live_req['reason'] ?? '' ) === 'sandbox_required_live_detected'
			&& ( $live_req['error_code'] ?? '' ) === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE
			&& $live_trial_sdk->cfg['start_trial_calls'] === 0
			&& ( $live_sum['ui_state'] ?? '' ) === 'sandbox_blocked',
		'S8D-05. FreemiusTrialService blocks request_trial() on live SDK when ADAB_FREEMIUS_REQUIRE_SANDBOX=1 and exposes sandbox_blocked UI state'
	);

	// Sandbox mode still strictly blocks trial restart when trial_already_utilized is true.
	$used_sand_sdk = $make_env_sdk( array( 'is_payments_sandbox' => true, 'is_trial_utilized' => true ) );
	$used_sand_svc = new FreemiusTrialService( $used_sand_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$used_req      = $used_sand_svc->request_trial();
	$runner->assert(
		( $used_req['ok'] ?? true ) === false
			&& ( $used_req['reason'] ?? '' ) === 'trial_already_utilized'
			&& $used_sand_sdk->cfg['start_trial_calls'] === 0,
		'S8D-06. FreemiusTrialService blocks duplicate trial restart even when SDK reports sandbox mode'
	);

	// Post-start verification fails closed if registered user disappears during start_trial().
	$no_user_post_sdk = $make_env_sdk(
		array(
			'is_payments_sandbox' => true,
			'on_start_trial'      => static function ( object $s ): bool {
				$s->cfg['is_trial']           = true;
				$s->cfg['can_use_premium']    = true;
				$s->cfg['user']               = null;
				$s->cfg['site']->trial_plan_id = '86806';
				$s->cfg['site']->trial_ends    = $s->cfg['trial_end'];
				return true;
			},
		)
	);
	$no_user_post_res = ( new FreemiusTrialService( $no_user_post_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$runner->assert(
		( $no_user_post_res['ok'] ?? true ) === false
			&& ( $no_user_post_res['reason'] ?? '' ) === 'post_start_trial_inactive'
			&& ( $repo->get()['status'] ?? LicenseStatus::FREE ) !== LicenseStatus::TRIAL_ACTIVE,
		'S8D-07. Post-start trial verification fails closed if user object is missing/invalid after start_trial()'
	);

	// Secret-free logging on start_trial() exception and plan lookup exception/warning.
	$captured_logs = array();
	$exc_sdk       = $make_env_sdk(
		array(
			'is_payments_sandbox' => true,
			'on_start_trial'      => static function (): bool {
				throw new \RuntimeException( 'Upstream failure sk_secret_in_exc_99', 503 );
			},
		)
	);
	$exc_res       = ( new FreemiusTrialService( $exc_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->request_trial();
	$exc_plan_sdk  = $make_env_sdk(
		array(
			'is_payments_sandbox' => true,
			'on_plan_lookup'      => static function () {
				throw new \RuntimeException( 'Plan error sk_plan_secret_88', 502 );
			},
		)
	);
	( new FreemiusTrialService( $exc_plan_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->check_eligibility( false, true );
	$logs_blob = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		( $exc_res['ok'] ?? true ) === false
			&& ( $exc_res['reason'] ?? '' ) === 'trial_start_exception'
			&& strpos( $logs_blob, 'sk_secret_in_exc_99' ) === false
			&& strpos( $logs_blob, 'sk_plan_secret_88' ) === false
			&& strpos( $logs_blob, 'RuntimeException' ) !== false
			&& strpos( $logs_blob, '503' ) !== false,
		'S8D-08. Trial service exception logs omit raw exception messages/secrets and record only class and code'
	);

	// Restore sandbox guard env so following tests run in standard mode.
	$restore_sandbox_env();

	// 3. FreemiusLicenseProvider malformed JSON / HTML HTTP 200 body fails closed and preserves AD state.
	$ad_state = array(
		'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
		'status'           => LicenseStatus::ACTIVE,
		'license_type'     => LicenseStatus::TYPE_ANNUAL,
		'plan'             => LicenseStatus::PLAN_PRO_ANNUAL,
		'site_hash'        => $site_hash,
		'activation_id'    => 'act_s8d_keep',
		'key_hint'         => '****-8D01',
	);
	$repo->save( $ad_state );
	$repo->save_instance_token( 'tok_s8d_preserved_999', 'act_s8d_keep', $site_hash, $test_secrets );

	$malformed_json_sdk = $make_env_sdk(
		array(
			'on_sync'     => static function (): void {
				do_action(
					'http_api_debug',
					array(
						'response' => array( 'code' => 200 ),
						'body'     => '{broken_json',
					),
					'response',
					'WP_Http_Curl',
					array(),
					'https://api.freemius.com/v1/installs/710/licenses.json'
				);
			},
			'sync_return' => array( (object) array( 'id' => 1 ) ),
		)
	);
	$html_200_sdk       = $make_env_sdk(
		array(
			'on_sync'     => static function (): void {
				do_action(
					'http_api_debug',
					array(
						'response' => array( 'code' => 200 ),
						'body'     => '<html>502 Bad Gateway</html>',
					),
					'response',
					'WP_Http_Curl',
					array(),
					'https://api.freemius.com/v1/installs/710/licenses.json'
				);
			},
			'sync_return' => array( (object) array( 'id' => 1 ) ),
		)
	);
	$sync_malformed     = ( new FreemiusLicenseProvider( $malformed_json_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->synchronize_sdk();
	$sync_html          = ( new FreemiusLicenseProvider( $html_200_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->synchronize_sdk();
	$ad_after_bad_http  = $repo->get();
	$tok_after_bad_http = $repo->get_instance_token( $site_hash, $test_secrets );
	$runner->assert(
		( $sync_malformed['ok'] ?? true ) === false
			&& ( $sync_malformed['sync_status'] ?? '' ) === 'remote_failed'
			&& ( $sync_html['ok'] ?? true ) === false
			&& ( $sync_html['sync_status'] ?? '' ) === 'remote_failed'
			&& ( $ad_after_bad_http['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& ( $ad_after_bad_http['activation_id'] ?? '' ) === 'act_s8d_keep'
			&& $tok_after_bad_http === 'tok_s8d_preserved_999',
		'S8D-09. HTTP 200 with malformed JSON or HTML body fails closed as remote_failed and preserves AD state and encrypted token'
	);

	// Strict quota type validation + plan/expiration contradictions in normalize_sdk_snapshot().
	$fm_norm   = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$base_snap = array(
		'plugin_id'                => '49149',
		'plan_id'                  => '86806',
		'license_plan_id'          => '86806',
		'pricing_id'               => '136458',
		'quota'                    => 1,
		'is_unlimited'             => false,
		'is_registered'            => true,
		'is_registered_for_trial'  => true,
		'has_site_object'          => true,
		'site_is_active'           => true,
		'site_uninstalled'         => false,
		'is_free_plan'             => false,
		'is_paying'                => true,
		'has_license_object'       => true,
		'can_use_premium'          => true,
		'has_active_valid_license' => true,
		'is_cancelled'             => false,
		'license_is_expired'       => false,
		'license_is_valid'         => true,
		'license_features_enabled' => true,
		'is_lifetime'              => false,
		'expiration'               => gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 30 ),
		'activated'                => 1,
		'activated_local'          => 0,
		'is_free_localhost'        => true,
		'key_hint'                 => '****-8D10',
	);
	$q_valid   = $fm_norm->normalize_sdk_snapshot( $base_snap, 'validate' );
	$q_float   = $fm_norm->normalize_sdk_snapshot( array_merge( $base_snap, array( 'quota' => '1.5' ) ), 'validate' );
	$q_alnum   = $fm_norm->normalize_sdk_snapshot( array_merge( $base_snap, array( 'quota' => '1abc' ) ), 'validate' );
	$q_bad_pid = $fm_norm->normalize_sdk_snapshot( array_merge( $base_snap, array( 'pricing_id' => '999999' ) ), 'validate' );
	$q_life_ex = $fm_norm->normalize_sdk_snapshot( array_merge( $base_snap, array( 'is_lifetime' => true ) ), 'validate' );
	$q_ann_no  = $fm_norm->normalize_sdk_snapshot( array_merge( $base_snap, array( 'is_lifetime' => false, 'expiration' => null ) ), 'validate' );
	$runner->assert(
		! empty( $q_valid['ok'] )
			&& empty( $q_float['ok'] )
			&& empty( $q_alnum['ok'] )
			&& empty( $q_bad_pid['ok'] )
			&& empty( $q_life_ex['ok'] )
			&& empty( $q_ann_no['ok'] ),
		'S8D-10. normalize_sdk_snapshot() accepts valid integer quota and rejects float/non-digit quotas, unknown pricing_id, lifetime+expiration contradiction, and annual without expiration'
	);

	// 4. Symmetric cross-channel Admin POST isolation + LicensePage channel-accurate Retry Deactivation & Environment display.
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$ad_pending = array_merge(
			$ad_state,
			array(
				'status' => LicenseStatus::DEACTIVATION_PENDING,
			)
		);
		$repo->save( $ad_pending );
		$repo->save_instance_token( 'tok_s8d_preserved_999', 'act_s8d_keep', $site_hash, $test_secrets );

		$mgr_sym = new LicenseManager(
			$repo,
			array(
				new FreemiusLicenseProvider( $sandbox_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
				new ArchonDigitalLicenseProvider(),
			),
			EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
			$clock_fn,
			$test_secrets
		);

		$_POST    = array( 'action' => 'adab_refresh_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_REFRESH_NONCE ) );
		$_REQUEST = $_POST;
		$gp_ref   = Admin::dispatch_refresh_license( $mgr_sym, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
		$wp_ref   = Admin::dispatch_refresh_license( $mgr_sym, UpdateGuard::CHANNEL_WP_ORG_FREE, false );

		$_POST    = array( 'action' => 'adab_deactivate_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_DEACTIVATE_NONCE ) );
		$_REQUEST = $_POST;
		$gp_deact = Admin::dispatch_deactivate_license( $mgr_sym, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
		$wp_deact = Admin::dispatch_deactivate_license( $mgr_sym, UpdateGuard::CHANNEL_WP_ORG_FREE, false );

		$after_sym = $repo->get();
		$tok_sym   = $repo->get_instance_token( $site_hash, $test_secrets );
		$runner->assert(
			( $gp_ref['notice_type'] ?? '' ) === 'error'
				&& ( $wp_ref['notice_type'] ?? '' ) === 'error'
				&& ( $gp_deact['notice_type'] ?? '' ) === 'error'
				&& ( $wp_deact['notice_type'] ?? '' ) === 'error'
				&& ( $after_sym['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
				&& ( $after_sym['status'] ?? '' ) === LicenseStatus::DEACTIVATION_PENDING
				&& $tok_sym === 'tok_s8d_preserved_999',
			'S8D-11. Admin POST blocks cross-channel ArchonDigital refresh/deactivate on global_pro and wp_org_free while preserving state and encrypted token'
		);

		// LicensePage: ArchonDigital DEACTIVATION_PENDING Retry Deactivation only on indonesia_pro, never global_pro.
		$fm_ready_ui    = new FreemiusLicenseProvider( $sandbox_sdk, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$trial_ready_ui = new FreemiusTrialService( $sandbox_sdk, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_ready_ui, null, $fixed_now, $test_secrets, $kp['verifier'], null, $trial_ready_ui, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$html_gp_pend = (string) ob_get_clean();
		}

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_ready_ui, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_INDONESIA_PRO );
		} finally {
			$html_id_pend = (string) ob_get_clean();
		}

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_ready_ui, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_WP_ORG_FREE );
		} finally {
			$html_wp_pend = (string) ob_get_clean();
		}

		$runner->assert(
			strpos( $html_gp_pend, 'Retry Deactivation' ) === false
				&& strpos( $html_wp_pend, 'Retry Deactivation' ) === false
				&& strpos( $html_wp_pend, 'Freemius Environment' ) === false
				&& strpos( $html_id_pend, 'Retry Deactivation' ) !== false
				&& strpos( $html_gp_pend, 'Freemius Environment' ) !== false
				&& strpos( $html_gp_pend, 'Sandbox' ) !== false
				&& strpos( $html_gp_pend, 'tok_s8d_preserved_999' ) === false,
			'S8D-12. LicensePage scopes ArchonDigital Retry Deactivation to indonesia_pro, renders non-secret Sandbox badge on global_pro, and never leaks tokens'
		);
	}

	// 5. Deterministic expiry / offline TTL / grace cap / corrupt local state fail-closed policy checks.
	$resolver = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] );
	$expired_trial_eval = $resolver->evaluate_state(
		array(
			'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
			'status'              => LicenseStatus::TRIAL_ACTIVE,
			'license_type'        => LicenseStatus::TYPE_TRIAL,
			'plan'                => LicenseStatus::PLAN_TRIAL_30D,
			'server_issued'       => true,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $fixed_now - 10 ),
			'verified_at'         => gmdate( 'Y-m-d H:i:s', $fixed_now - 600 ),
			'offline_ttl_seconds' => 3600,
			'site_hash'           => $site_hash,
		),
		$fixed_now
	);
	$corrupt_eval       = $resolver->evaluate_state(
		array(
			'provider' => 'unknown_corrupt',
			'status'   => 'active',
			'plan'     => 'pro_lifetime',
		),
		$fixed_now
	);
	$runner->assert(
		EntitlementResolver::MAX_OFFLINE_TTL_SECONDS === 604800
			&& EntitlementResolver::MAX_GRACE_PERIOD_SECONDS === 604800
			&& empty( $expired_trial_eval['is_premium'] )
			&& empty( $corrupt_eval['is_premium'] ),
		'S8D-13. EntitlementResolver enforces 604800s offline/grace caps and fails closed to Free on expired trial or corrupt state'
	);
} finally {
	$restore_sandbox_env();
	Logger::set_sink( null );
	FreemiusBootstrap::reset_for_testing();
	FreemiusTrialService::reset_for_testing();
	delete_option( $lock_key );
	wp_set_current_user( 0 );
	$_POST    = $orig_post;
	$_REQUEST = $orig_request;
	if ( $orig_method === null ) {
		unset( $_SERVER['REQUEST_METHOD'] );
	} else {
		$_SERVER['REQUEST_METHOD'] = $orig_method;
	}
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
}
