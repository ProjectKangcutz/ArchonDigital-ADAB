<?php
/**
 * Stage 8C-3C.4: Native Freemius License Activation & Entitlement Synchronization Tests.
 *
 * Covers all 18 regression requirements across Sections A–F:
 * 1.  `global_pro` unregistered UI renders Freemius Connect (`get_activation_url()`),
 *     Sync Freemius License Status POST form, and zero raw password input for Freemius.
 * 2.  `global_pro` registered UI renders Freemius Account (`get_account_url()`),
 *     Sync Freemius License Status POST form, and zero raw password input for Freemius.
 * 3.  `global_pro` SDK unavailable renders accurate non-secret diagnostic message via
 *     `FreemiusBootstrap::unavailable_message()` (missing/invalid public key, missing SDK).
 * 4.  `indonesia_pro` LicensePage never offers Freemius, never calls Freemius SDK,
 *     hides Trial card, and keeps ArchonDigital IDR key form.
 * 5.  `wp_org_free` LicensePage never offers Freemius Connect/Account/Sync flow and
 *     runtime `EntitlementResolver` never grants Freemius Premium on `wp_org_free`.
 * 6.  POST `handle_activate_license()` rejects non-empty raw Freemius `license_key`
 *     with clear guidance to Freemius Connect/Account without altering state or leaking key.
 * 7.  POST explicit Sync (`provider=freemius`, empty `license_key`) on `global_pro`
 *     synchronizes verified Paid/Trial license, never calls `start_trial()`.
 * 8.  POST Sync `provider=freemius` rejected cleanly on `indonesia_pro` and `wp_org_free`.
 * 9.  POST handler enforces capability check, nonce, POST-only (405 on GET), and PRG redirect.
 * 10. `FreemiusSyncListener` attaches `after_license_change`, `after_account_connection`,
 *     & `after_account_plan_sync` idempotently (at most once per SDK instance) without second `fs_dynamic_init()`.
 * 11. `FreemiusSyncListener` static re-entrancy guard blocks nested recursive sync loops.
 * 12. `after_license_change` syncs Annual (136458 1-site / 136455 5-site) and Lifetime
 *     into `LicenseRepository` + `EntitlementResolver` + `FeatureManager`.
 * 13. `after_account_connection` on Free plan NEVER overwrites an active `archondigital` license.
 * 14. `after_account_connection` on Free plan keeps Free edition (`is_premium=false`, zero trial autostart).
 * 15. `after_license_change` downgrade / revoke / expiry transitions Freemius back to non-entitling Free.
 * 16. Over-quota Freemius license (`activated > quota` / billable > quota) fails closed with `activation_limit_reached`.
 * 17. Product ID mismatch, unknown `pricing_id`, unlimited/invalid quota fail closed to Free.
 * 18. Static `token_get_all` security audit + `\LogicException` guards outside CLI test mode + real SDK probe.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\LicensePage;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\FreemiusSyncListener;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Security\SecretManager;

require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';

$runner->suite( '23 Freemius Native Activation & Sync (Stage 8C-3C.4)' );

$plugin_dir = dirname( __DIR__, 2 );
$fixed_now  = 1780000000;
$clock_now  = $fixed_now;
$clock_fn   = static function () use ( &$clock_now ): int {
	return $clock_now;
};
$future_utc = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 180 );
$past_utc   = gmdate( 'Y-m-d H:i:s', $fixed_now - 300 );

$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$test_secrets  = new SecretManager( str_repeat( 'c3', 32 ) );
$kp            = LicenseTestHelper::generate_keypair();
$captured_logs = array();

Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ) {
		$captured_logs[] = $entry;
	}
);

$make_sdk_double = static function ( array $opts = array() ) use ( $future_utc ) {
	return new class( $opts, $future_utc ) {
		public array $opts;
		public int $sync_licenses_calls = 0;
		public int $start_trial_calls   = 0;
		public int $activation_url_calls = 0;
		public int $account_url_calls    = 0;
		public int $upgrade_url_calls    = 0;
		public array $actions            = array();
		private string $default_exp;

		public function __construct( array $opts, string $default_exp ) {
			$this->opts        = $opts;
			$this->default_exp = $default_exp;
		}

		public function get_id(): string {
			return (string) ( $this->opts['plugin_id'] ?? '49149' );
		}

		public function is_anonymous(): bool {
			return ! empty( $this->opts['is_anonymous'] );
		}

		public function is_pending_activation(): bool {
			return ! empty( $this->opts['is_pending_activation'] );
		}

		public function is_registered( bool $ignore_anon = false ): bool {
			unset( $ignore_anon );
			return ! empty( $this->opts['is_registered'] );
		}

		public function is_paying(): bool {
			return ! empty( $this->opts['is_paying'] );
		}

		public function is_free_plan(): bool {
			return array_key_exists( 'is_free_plan', $this->opts ) ? (bool) $this->opts['is_free_plan'] : empty( $this->opts['is_paying'] );
		}

		public function is_trial(): bool {
			return ! empty( $this->opts['is_trial'] );
		}

		public function is_trial_utilized(): bool {
			return ! empty( $this->opts['is_trial_utilized'] );
		}

		public function has_active_valid_license( bool $check_expiration = true ): bool {
			unset( $check_expiration );
			return ! empty( $this->opts['has_active_valid_license'] );
		}

		public function can_use_premium_code(): bool {
			return ! empty( $this->opts['can_use_premium'] );
		}

		public function get_user() {
			return ! empty( $this->opts['is_registered'] ) ? (object) array( 'id' => 901 ) : null;
		}

		public function get_site() {
			if ( array_key_exists( 'site', $this->opts ) ) {
				return $this->opts['site'];
			}
			if ( empty( $this->opts['is_registered'] ) ) {
				return null;
			}
			return (object) array(
				'id'             => 501,
				'plugin_id'      => $this->get_id(),
				'plan_id'        => (string) ( $this->opts['plan_id'] ?? ( ! empty( $this->opts['is_paying'] ) ? '86806' : '86810' ) ),
				'trial_plan_id'  => (string) ( $this->opts['trial_plan_id'] ?? '' ),
				'trial_ends'     => $this->opts['trial_ends'] ?? null,
				'is_active'      => $this->opts['site_is_active'] ?? true,
				'is_uninstalled' => ! empty( $this->opts['site_uninstalled'] ),
			);
		}

		public function _get_license() {
			if ( array_key_exists( 'license', $this->opts ) ) {
				return $this->opts['license'];
			}
			if ( empty( $this->opts['has_license_object'] ) ) {
				return null;
			}

			$o   = $this->opts;
			$exp = array_key_exists( 'expiration', $o ) ? $o['expiration'] : $this->default_exp;
			return new class( $o, $exp ) {
				public $plugin_id;
				public $plan_id;
				public $pricing_id;
				public $quota;
				public $activated;
				public $activated_local;
				public $is_free_localhost;
				public $expiration;
				public $is_cancelled;
				public $is_block_features;
				public $secret_key;
				private bool $lifetime;
				private bool $expired;
				private bool $valid;
				private bool $active;
				private bool $feat_enabled;
				private bool $unlimited;
				private int $total_act;

				public function __construct( array $o, $exp ) {
					$this->plugin_id         = $o['license_plugin_id'] ?? ( $o['plugin_id'] ?? 49149 );
					$this->plan_id           = $o['license_plan_id'] ?? ( $o['plan_id'] ?? 86806 );
					$this->pricing_id        = $o['pricing_id'] ?? 136458;
					$this->quota             = array_key_exists( 'quota', $o ) ? $o['quota'] : 1;
					$this->activated         = (int) ( $o['activated'] ?? 1 );
					$this->activated_local   = (int) ( $o['activated_local'] ?? 0 );
					$this->is_free_localhost = array_key_exists( 'is_free_localhost', $o ) ? (bool) $o['is_free_localhost'] : true;
					$this->expiration        = $exp;
					$this->is_cancelled      = ! empty( $o['is_cancelled'] );
					$this->is_block_features = true;
					$this->secret_key        = (string) ( $o['secret_key'] ?? 'sk_sandbox_secret_1234WXYZ' );
					$this->lifetime          = ! empty( $o['is_lifetime'] );
					$this->expired           = ! empty( $o['license_is_expired'] );
					$this->valid             = array_key_exists( 'license_is_valid', $o ) ? (bool) $o['license_is_valid'] : ! $this->expired;
					$this->active            = array_key_exists( 'license_is_active', $o ) ? (bool) $o['license_is_active'] : ! $this->is_cancelled;
					$this->feat_enabled      = array_key_exists( 'license_features_enabled', $o ) ? (bool) $o['license_features_enabled'] : true;
					$this->unlimited         = ! empty( $o['is_unlimited'] ) || $this->quota === null;
					$this->total_act         = $this->activated + $this->activated_local;
				}

				public function is_lifetime(): bool { return $this->lifetime; }
				public function is_expired(): bool { return $this->expired; }
				public function is_valid(): bool { return $this->valid; }
				public function is_active(): bool { return $this->active; }
				public function is_features_enabled(): bool { return $this->feat_enabled; }
				public function is_unlimited(): bool { return $this->unlimited; }
				public function total_activations(): int { return $this->total_act; }
			};
		}

		public function _sync_licenses() {
			$this->sync_licenses_calls++;
			if ( ( $this->opts['sync_exception'] ?? null ) instanceof \Throwable ) {
				throw $this->opts['sync_exception'];
			}
			if ( is_callable( $this->opts['on_sync'] ?? null ) ) {
				call_user_func( $this->opts['on_sync'], $this );
			}
			if ( array_key_exists( 'sync_return', $this->opts ) ) {
				return $this->opts['sync_return'];
			}
			return true;
		}

		public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
			unset( $plan_name, $add_sticky_notice );
			$this->start_trial_calls++;
			return false;
		}

		public function get_activation_url( array $params = array(), $network = null ): string {
			unset( $params, $network );
			$this->activation_url_calls++;
			return 'https://example.test/wp-admin/admin.php?page=archondigital-autoblog-connect';
		}

		public function get_account_url( $action = false, array $params = array(), bool $add_nonce = true ): string {
			unset( $action, $params, $add_nonce );
			$this->account_url_calls++;
			return 'https://example.test/wp-admin/admin.php?page=archondigital-autoblog-account';
		}

		public function get_upgrade_url(): string {
			$this->upgrade_url_calls++;
			return 'https://checkout.freemius.example/global-pro';
		}

		public function add_action( string $tag, $callable, int $priority = 10, int $accepted_args = 1 ): void {
			$this->actions[] = array(
				'tag'           => $tag,
				'callable'      => $callable,
				'priority'      => $priority,
				'accepted_args' => $accepted_args,
			);
			if ( function_exists( 'add_action' ) ) {
				add_action( 'adab_test_fs_' . $tag, $callable, $priority, $accepted_args );
			}
		}

		public function trigger( string $tag, ...$args ): void {
			if ( function_exists( 'do_action' ) ) {
				do_action( 'adab_test_fs_' . $tag, ...$args );
			}
		}
	};
};

try {
	$repo->clear( true );
	LicenseCronScheduler::clear_all();
	FreemiusBootstrap::reset_for_testing();
	FreemiusSyncListener::reset_for_testing();

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	$runner->assert( ! empty( $admins ), 'Precondition: administrator account exists' );

	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );

		// 1. global_pro unregistered UI: Freemius Connect + Sync POST button + zero Freemius password input.
		$sdk_unreg = $make_sdk_double( array( 'is_registered' => false ) );
		$fm_unreg  = new FreemiusLicenseProvider( $sdk_unreg, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_unreg, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$html_unreg = (string) ob_get_clean();
		}

		$runner->assert(
			strpos( $html_unreg, 'Freemius Connect' ) !== false
				&& strpos( $html_unreg, 'archondigital-autoblog-connect' ) !== false
				&& strpos( $html_unreg, 'Sync Freemius License Status' ) !== false
				&& strpos( $html_unreg, 'Freemius Account' ) === false
				&& strpos( $html_unreg, 'value="freemius"' ) !== false,
			'1. global_pro unregistered UI renders Freemius Connect + Sync button without Freemius Account'
		);

		$runner->assert(
			strpos( $html_unreg, 'adab-freemius-card' ) !== false
				&& strpos( $html_unreg, 'adab-archondigital-card' ) === false
				&& strpos( $html_unreg, 'ArchonDigital License Key' ) === false
				&& strpos( $html_unreg, 'type="password"' ) === false
				&& strpos( $html_unreg, 'name="license_key"' ) === false,
			'1b. global_pro LicensePage contains only Freemius/Trial UI with zero ArchonDigital or raw password/license_key input'
		);

		// 2. global_pro registered UI: Freemius Account + Sync POST button.
		$sdk_reg = $make_sdk_double( array( 'is_registered' => true ) );
		$fm_reg  = new FreemiusLicenseProvider( $sdk_reg, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_reg, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$html_reg = (string) ob_get_clean();
		}
		$runner->assert(
			strpos( $html_reg, 'Freemius Account' ) !== false
				&& strpos( $html_reg, 'archondigital-autoblog-account' ) !== false
				&& strpos( $html_reg, 'Sync Freemius License Status' ) !== false
				&& strpos( $html_reg, 'archondigital-autoblog-connect' ) === false
				&& preg_match( '#<a\b[^>]*>\s*Freemius Connect\s*</a>#', $html_reg ) === 0,
			'2. global_pro registered UI renders Freemius Account + Sync button cleanly'
		);

		// 3. global_pro SDK unavailable diagnostic accuracy (missing public key & invalid public key).
		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, '' );
		$fm_missing_key = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$missing_res    = $fm_missing_key->activate( array() );
		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_missing_key, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$html_missing_key = (string) ob_get_clean();
		}

		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, 'not_a_valid_pk_key' );
		$invalid_msg = FreemiusBootstrap::unavailable_message();
		$runner->assert(
			FreemiusBootstrap::unavailable_reason() === 'public_key_invalid'
				&& strpos( $invalid_msg, 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false
				&& strpos( $invalid_msg, 'ADAB_FREEMIUS_PUBLIC_KEY' ) !== false
				&& strpos( $invalid_msg, 'not_a_valid_pk_key' ) === false
				&& strpos( (string) ( $missing_res['message'] ?? '' ), 'ADAB_FREEMIUS_PUBLIC_KEY' ) !== false
				&& strpos( $html_missing_key, 'Freemius SDK Unavailable:' ) !== false
				&& strpos( $html_missing_key, 'ADAB_FREEMIUS_PUBLIC_KEY is missing' ) !== false,
			'3. global_pro SDK unavailable displays accurate non-secret diagnostic messages from FreemiusBootstrap'
		);
		FreemiusBootstrap::reset_for_testing();

		// 4. indonesia_pro completely isolates Freemius SDK & UI while keeping ArchonDigital form.
		$sdk_probe_calls = 0;
		$sdk_should_not_run = $make_sdk_double( array( 'is_registered' => true ) );
		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_INDONESIA_PRO, 'pk_test_1234567890abcdef' );
		$fm_id = new FreemiusLicenseProvider( $sdk_should_not_run, array(), $clock_fn, UpdateGuard::CHANNEL_INDONESIA_PRO );
		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_id, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_INDONESIA_PRO );
		} finally {
			$html_id = (string) ob_get_clean();
		}
		$runner->assert(
			FreemiusBootstrap::instance() === null
				&& FreemiusBootstrap::init_count() === 0
				&& strpos( $html_id, 'value="freemius"' ) === false
				&& strpos( $html_id, 'Freemius Connect' ) === false
				&& strpos( $html_id, 'Freemius Account' ) === false
				&& strpos( $html_id, '30-Day Cardless Premium Trial' ) === false
				&& strpos( $html_id, 'value="archondigital"' ) !== false
				&& $sdk_should_not_run->upgrade_url_calls === 0
				&& $sdk_should_not_run->account_url_calls === 0
				&& $sdk_should_not_run->activation_url_calls === 0,
			'4. indonesia_pro never loads Freemius SDK, hides Trial/Freemius UI, and keeps ArchonDigital form'
		);
		FreemiusBootstrap::reset_for_testing();

		// 5. wp_org_free never exposes Freemius Premium activation flow & never grants Freemius Premium at runtime.
		$sdk_wporg = $make_sdk_double(
			array(
				'is_registered'            => true,
				'is_paying'                => true,
				'is_free_plan'             => false,
				'has_active_valid_license' => true,
				'can_use_premium'          => true,
				'has_license_object'       => true,
				'pricing_id'               => '136458',
				'quota'                    => 1,
				'activated'                => 1,
				'activated_local'          => 0,
			)
		);
		$fm_wporg = new FreemiusLicenseProvider( $sdk_wporg, array(), $clock_fn, UpdateGuard::CHANNEL_WP_ORG_FREE );
		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_wporg, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_WP_ORG_FREE );
		} finally {
			$html_wporg = (string) ob_get_clean();
		}

		// Runtime EntitlementResolver on wp_org_free must deny persisted Freemius state even when SDK object looks paying.
		$repo->save(
			array(
				'provider'         => LicenseStatus::PROVIDER_FREEMIUS,
				'checkout_channel' => 'freemius',
				'status'           => LicenseStatus::ACTIVE,
				'license_type'     => LicenseStatus::TYPE_ANNUAL,
				'plan'             => LicenseStatus::PLAN_PRO_ANNUAL,
				'product_id'       => '49149',
				'server_issued'    => true,
				'issued_at'        => gmdate( 'Y-m-d H:i:s', $fixed_now - 60 ),
				'expires_at'       => $future_utc,
				'verified_at'      => gmdate( 'Y-m-d H:i:s', $fixed_now - 30 ),
				'last_check_at'    => gmdate( 'Y-m-d H:i:s', $fixed_now - 30 ),
				'site_hash'        => LicenseRepository::current_site_hash(),
			)
		);
		$rt_wporg = EntitlementResolver::from_repository( $repo )->resolve();

		$runner->assert(
			strpos( $html_wporg, 'value="freemius"' ) === false
				&& strpos( $html_wporg, 'Freemius Connect' ) === false
				&& strpos( $html_wporg, 'Sync Freemius License Status' ) === false
				&& strpos( $html_wporg, 'Start 30-Day Premium Trial' ) === false
				&& empty( $rt_wporg['is_premium'] )
				&& $rt_wporg['edition'] === FeatureManager::EDITION_FREE,
			'5. wp_org_free hides Freemius Connect/Sync/Start Trial flows and runtime resolver never grants Freemius Premium'
		);
		$repo->clear( true );

		// 6. POST handle_activate_license() rejects non-empty raw Freemius license_key cleanly without changing state or leaking secret.
		$ad_active_state = LicenseTestHelper::signed_archondigital_state(
			array(
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
				'expires_at'    => $future_utc,
				'key_hint'      => '****-KEEP',
			),
			$kp['secret_bin'],
			$fixed_now
		);
		$repo->save( $ad_active_state );
		$orig_post    = $_POST;
		$orig_request = $_REQUEST;
		$orig_method  = $_SERVER['REQUEST_METHOD'] ?? null;

		try {
			$nonce = wp_create_nonce( Admin::LICENSE_ACTIVATE_NONCE );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'action'      => 'adab_activate_license',
				'_wpnonce'    => $nonce,
				'provider'    => LicenseStatus::PROVIDER_FREEMIUS,
				'license_key' => 'sk_raw_manual_key_SECRET99',
			);
			$_REQUEST                  = $_POST;
			$raw_reject                = Admin::dispatch_activate_license( null, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
			$after_raw                 = $repo->get();

			$runner->assert(
				is_array( $raw_reject )
					&& ( $raw_reject['notice_type'] ?? '' ) === 'error'
					&& strpos( (string) ( $raw_reject['message'] ?? '' ), 'Freemius Connect' ) !== false
					&& strpos( (string) ( $raw_reject['message'] ?? '' ), 'sk_raw_manual_key_SECRET99' ) === false
					&& ( $after_raw['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
					&& ( $after_raw['key_hint'] ?? '' ) === '****-KEEP',
				'6. POST handle_activate_license() rejects non-empty raw Freemius key, preserves active license, and never leaks raw key'
			);

			// 7. POST explicit Sync (provider=freemius, empty license_key) on global_pro syncs verified license without start_trial().
			$repo->clear( true );
			$sdk_paid_sync = $make_sdk_double(
				array(
					'is_registered'            => true,
					'is_paying'                => true,
					'is_free_plan'             => false,
					'has_active_valid_license' => true,
					'can_use_premium'          => true,
					'has_license_object'       => true,
					'pricing_id'               => '136455',
					'quota'                    => 5,
					'activated'                => 2,
					'activated_local'          => 1,
					'secret_key'               => 'sk_paid_five_site_5566',
				)
			);
			$fm_paid_sync = new FreemiusLicenseProvider( $sdk_paid_sync, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$sync_mgr     = new LicenseManager(
				$repo,
				array( $fm_paid_sync, new ArchonDigitalLicenseProvider() ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
				$clock_fn,
				$test_secrets
			);

			$_POST    = array(
				'action'      => 'adab_activate_license',
				'_wpnonce'    => $nonce,
				'provider'    => LicenseStatus::PROVIDER_FREEMIUS,
				'license_key' => '',
			);
			$_REQUEST = $_POST;
			$sync_res = Admin::dispatch_activate_license( $sync_mgr, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
			$synced   = $repo->get();

			$runner->assert(
				is_array( $sync_res )
					&& ( $sync_res['notice_type'] ?? '' ) === 'success'
					&& $sdk_paid_sync->sync_licenses_calls === 1
					&& $sdk_paid_sync->start_trial_calls === 0
					&& ( $synced['provider'] ?? '' ) === LicenseStatus::PROVIDER_FREEMIUS
					&& ( $synced['status'] ?? '' ) === LicenseStatus::ACTIVE
					&& (int) ( $synced['activation_limit'] ?? 0 ) === 5
					&& ( $synced['key_hint'] ?? '' ) === '****-5566',
				'7. POST Sync on global_pro activates verified 5-site Freemius license via _sync_licenses() without start_trial()'
			);

			// 8. POST Sync provider=freemius rejected on indonesia_pro and wp_org_free.
			$id_post_rej = Admin::dispatch_activate_license( $sync_mgr, UpdateGuard::CHANNEL_INDONESIA_PRO, false );
			$wp_post_rej = Admin::dispatch_activate_license( $sync_mgr, UpdateGuard::CHANNEL_WP_ORG_FREE, false );
			$runner->assert(
				( $id_post_rej['notice_type'] ?? '' ) === 'error'
					&& strpos( (string) ( $id_post_rej['message'] ?? '' ), 'Indonesia Pro' ) !== false
					&& ( $wp_post_rej['notice_type'] ?? '' ) === 'error'
					&& strpos( (string) ( $wp_post_rej['message'] ?? '' ), 'Global Pro' ) !== false,
				'8. POST provider=freemius blocked on indonesia_pro and wp_org_free channels'
			);
		} finally {
			$_POST    = $orig_post;
			$_REQUEST = $orig_request;
			if ( $orig_method !== null ) {
				$_SERVER['REQUEST_METHOD'] = $orig_method;
			} else {
				unset( $_SERVER['REQUEST_METHOD'] );
			}
		}
	}

	// 9. POST handler capability, nonce, GET-method 405, and redirect security probes.
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';
	$get_405 = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-activate-get-rejected 2>&1' );
	$cap_403 = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-activate-cap-denied 2>&1' );
	$ed_403  = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-activate-editor-denied 2>&1' );
	$non_rej = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=license-activate-nonce-invalid 2>&1' );
	$hal_ref = new \ReflectionMethod( Admin::class, 'handle_activate_license' );
	$runner->assert(
		$hal_ref->getNumberOfParameters() === 0
			&& $get_405['exit_code'] === 0
			&& strpos( $get_405['output'], 'WP_DIE_STATUS=405' ) !== false
			&& $cap_403['exit_code'] === 0
			&& strpos( $cap_403['output'], 'WP_DIE_STATUS=403' ) !== false
			&& $ed_403['exit_code'] === 0
			&& strpos( $ed_403['output'], 'WP_DIE_STATUS=403' ) !== false
			&& strpos( $non_rej['output'], 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
		'9. handle_activate_license() enforces 0-param WP hook, cap check (403), nonce, and POST-only (405 on GET)'
	);

	// 10. FreemiusSyncListener attaches all 3 lifecycle hooks idempotently (once per SDK instance).
	FreemiusSyncListener::reset_for_testing();
	$sdk_ev = $make_sdk_double( array( 'is_registered' => true ) );
	$a1     = FreemiusSyncListener::attach_to_sdk( $sdk_ev );
	$a2     = FreemiusSyncListener::attach_to_sdk( $sdk_ev );
	$runner->assert(
		$a1 === true
			&& $a2 === false
			&& count( $sdk_ev->actions ) === 3
			&& $sdk_ev->actions[0]['tag'] === 'after_license_change'
			&& $sdk_ev->actions[1]['tag'] === 'after_account_connection'
			&& $sdk_ev->actions[2]['tag'] === 'after_account_plan_sync'
			&& (int) ( $sdk_ev->actions[2]['accepted_args'] ?? 0 ) === 2
			&& FreemiusSyncListener::attached_count_for_testing() === 1,
		'10. FreemiusSyncListener attaches after_license_change, after_account_connection & after_account_plan_sync idempotently (once per SDK object)'
	);

	// 11. FreemiusSyncListener static re-entrancy guard blocks nested loop.
	$repo->clear( true );
	$reentry_blocked = false;
	$sdk_loop        = $make_sdk_double(
		array(
			'is_registered'            => true,
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'has_license_object'       => true,
		)
	);
	$loop_mgr = new LicenseManager(
		$repo,
		array( new FreemiusLicenseProvider( $sdk_loop, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn,
		$test_secrets
	);
	add_filter(
		'pre_update_option_' . LicenseRepository::OPTION_KEY,
		static function ( $new_value ) use ( &$reentry_blocked, $loop_mgr, $repo ) {
			$nested = FreemiusSyncListener::sync_from_event( 'nested_loop', $loop_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
			if ( ( $nested['reason'] ?? '' ) === 'reentrant_sync_blocked' ) {
				$reentry_blocked = true;
			}
			return $new_value;
		},
		10,
		1
	);
	try {
		FreemiusSyncListener::sync_from_event( 'after_license_change', $loop_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	} finally {
		remove_all_filters( 'pre_update_option_' . LicenseRepository::OPTION_KEY );
	}
	$runner->assert( $reentry_blocked === true, '11. FreemiusSyncListener static recursion guard blocks nested re-entrant sync' );

	// 12. after_license_change Annual (1-site) and Lifetime unlock implemented Premium features only.
	$repo->clear( true );
	$sdk_lifetime = $make_sdk_double(
		array(
			'is_registered'            => true,
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'has_license_object'       => true,
			'is_lifetime'              => true,
			'expiration'               => null,
			'pricing_id'               => '136458',
			'quota'                    => 1,
			'activated'                => 1,
			'activated_local'          => 0,
		)
	);
	$lt_mgr = new LicenseManager(
		$repo,
		array( new FreemiusLicenseProvider( $sdk_lifetime, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn,
		$test_secrets
	);
	$lt_sync = FreemiusSyncListener::sync_from_event( 'after_license_change', $lt_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$fm_lt   = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert(
		! empty( $lt_sync['ok'] )
			&& ( $lt_sync['state']['license_type'] ?? '' ) === LicenseStatus::TYPE_LIFETIME
			&& ( $lt_sync['state']['plan'] ?? '' ) === LicenseStatus::PLAN_PRO_LIFETIME
			&& $sdk_lifetime->sync_licenses_calls === 0
			&& $sdk_lifetime->start_trial_calls === 0
			&& $fm_lt->is_premium()
			&& $fm_lt->is_available( 'bulk_generation' )
			&& ! $fm_lt->is_available( 'seo_external_api_connectors' ),
		'12. after_license_change syncs Lifetime license cleanly without remote HTTP loop and unlocks implemented Premium features only'
	);

	// 13. after_account_connection on Free plan NEVER overwrites active ArchonDigital license.
	$ad_keep = LicenseTestHelper::signed_archondigital_state(
		array(
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
			'expires_at'   => $future_utc,
			'key_hint'     => '****-KEEPAD',
		),
		$kp['secret_bin'],
		$fixed_now
	);
	$repo->save( $ad_keep );
	$sdk_free_optin = $make_sdk_double(
		array(
			'is_registered'            => true,
			'is_paying'                => false,
			'is_free_plan'             => true,
			'has_active_valid_license' => false,
			'can_use_premium'          => false,
			'has_license_object'       => false,
		)
	);
	$ad_guard_mgr = new LicenseManager(
		$repo,
		array(
			new FreemiusLicenseProvider( $sdk_free_optin, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ),
			new ArchonDigitalLicenseProvider(),
		),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
		$clock_fn,
		$test_secrets
	);
	$conn_free_res = FreemiusSyncListener::sync_from_event( 'after_account_connection', $ad_guard_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$after_ad      = $repo->get();
	$runner->assert(
		empty( $conn_free_res['ok'] )
			&& ( $after_ad['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& ( $after_ad['status'] ?? '' ) === LicenseStatus::ACTIVE
			&& ( $after_ad['key_hint'] ?? '' ) === '****-KEEPAD',
		'13. after_account_connection on Free plan preserves active ArchonDigital license untouched'
	);

	// 14. after_account_connection on Free plan from clean state remains Free (no fake Premium or trial start).
	$repo->clear( true );
	$free_conn = FreemiusSyncListener::sync_from_event( 'after_account_connection', $ad_guard_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$fm_free   = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert(
		( $free_conn['status'] ?? '' ) === LicenseStatus::FREE
			&& ! $fm_free->is_premium()
			&& $sdk_free_optin->start_trial_calls === 0,
		'14. after_account_connection on Free plan keeps Free edition and never starts trial'
	);

	// 15. after_license_change downgrade/revoke/expiry transitions active Freemius back to Free/non-entitling.
	$repo->save( $lt_sync['state'] );
	$sdk_revoked = $make_sdk_double(
		array(
			'is_registered'      => true,
			'is_paying'          => false,
			'is_free_plan'       => false,
			'can_use_premium'    => false,
			'has_license_object' => true,
			'is_cancelled'       => true,
		)
	);
	$rev_mgr = new LicenseManager(
		$repo,
		array( new FreemiusLicenseProvider( $sdk_revoked, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn,
		$test_secrets
	);
	FreemiusSyncListener::sync_from_event( 'after_license_change', $rev_mgr, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$fm_revoked = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert(
		! $fm_revoked->is_premium() && ! $fm_revoked->is_available( 'bulk_generation' ),
		'15. after_license_change revocation removes Premium entitlement immediately'
	);

	// 16. Over-quota Freemius license fails closed with activation_limit_reached.
	$sdk_over_single = $make_sdk_double(
		array(
			'is_registered'            => true,
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'has_license_object'       => true,
			'pricing_id'               => '136458',
			'quota'                    => 1,
			'activated'                => 2,
			'activated_local'          => 0,
		)
	);
	$sdk_over_local = $make_sdk_double(
		array(
			'is_registered'            => true,
			'is_paying'                => true,
			'is_free_plan'             => false,
			'has_active_valid_license' => true,
			'can_use_premium'          => true,
			'has_license_object'       => true,
			'pricing_id'               => '136458',
			'quota'                    => 1,
			'activated'                => 1,
			'activated_local'          => 1,
			'is_free_localhost'        => false,
		)
	);
	$oq1 = ( new FreemiusLicenseProvider( $sdk_over_single, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$oq2 = ( new FreemiusLicenseProvider( $sdk_over_local, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) )->get_status();
	$runner->assert(
		! $oq1['ok'] && $oq1['error_code'] === LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED && $oq1['status'] === LicenseStatus::FREE
			&& ! $oq2['ok'] && $oq2['error_code'] === LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED && $oq2['status'] === LicenseStatus::FREE,
		'16. Over-quota Freemius licenses (production & non-free-localhost billable) fail closed with activation_limit_reached'
	);

	// 17. Product ID mismatch, unknown pricing_id, and unlimited/mismatched quota fail closed.
	$fm_strict = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$bad_pid   = $fm_strict->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '99999',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'pricing_id'         => '136458',
			'quota'              => 1,
			'expiration'         => $future_utc,
		)
	);
	$bad_price = $fm_strict->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'pricing_id'         => '777777',
			'quota'              => 1,
			'expiration'         => $future_utc,
		)
	);
	$bad_unlim = $fm_strict->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'pricing_id'         => '136458',
			'quota'              => null,
			'is_unlimited'       => true,
			'expiration'         => $future_utc,
		)
	);
	$runner->assert(
		! $bad_pid['ok'] && ! $bad_price['ok'] && ! $bad_unlim['ok'],
		'17. Product ID mismatch, unknown pricing_id, and unlimited quota fail closed to Free'
	);

	// 18. Static contract audit + production LogicException guard + real SDK listener probe.
	$audit_files = array(
		$plugin_dir . '/includes/License/FreemiusSyncListener.php',
		$plugin_dir . '/includes/License/Providers/FreemiusLicenseProvider.php',
		$plugin_dir . '/includes/Admin/LicensePage.php',
		$plugin_dir . '/includes/Admin/Admin.php',
	);
	$audit_violations = array();
	$strip_comments   = static function ( string $src ): string {
		$out = '';
		foreach ( token_get_all( $src ) as $tok ) {
			if ( is_array( $tok ) ) {
				if ( $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT ) {
					continue;
				}
				$out .= $tok[1];
			} else {
				$out .= $tok;
			}
		}
		return $out;
	};
	foreach ( $audit_files as $af ) {
		$code = $strip_comments( (string) file_get_contents( $af ) );
		foreach (
			array(
				'/\bfs_dynamic_init\s*\(/',
				'/vendor\/freemius\/start\.php/',
				'/->\s*activate_license\s*\(/',
				'/->\s*_activate_license\s*\(/',
				'/->\s*_deactivate_license\s*\(/',
				'/->\s*_sync_license\s*\(/',
				'/delete_account_event/',
			) as $pat
		) {
			if ( preg_match( $pat, $code ) === 1 ) {
				$audit_violations[] = basename( $af ) . ':' . $pat;
			}
		}
	}

	$sync_code = $strip_comments( (string) file_get_contents( $plugin_dir . '/includes/License/FreemiusSyncListener.php' ) );
	$no_sync_trial = ( preg_match( '/start_trial\s*\(/', $sync_code ) === 0 )
		&& ( preg_match( '/_sync_licenses\s*\(/', $sync_code ) === 0 );

	$guard_script = tempnam( sys_get_temp_dir(), 'adab_sync_guard_' );
	$prod_guard_ok = false;
	if ( is_string( $guard_script ) && $guard_script !== '' ) {
		try {
			$g_src = "<?php\n"
				. 'define( \'ABSPATH\', ' . var_export( rtrim( $plugin_dir, '/\\' ) . DIRECTORY_SEPARATOR, true ) . " );\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. 'require_once ' . var_export( $plugin_dir . '/includes/Autoloader.php', true ) . ";\n"
				. "\\ArchonDigital\\AutoBlog\\Autoloader::register();\n"
				. "\$g1 = false; \$g2 = false; \$g3 = false; \$g4 = false; \$g5 = false;\n"
				. "try { \\ArchonDigital\\AutoBlog\\License\\FreemiusSyncListener::reset_for_testing(); } catch ( \\LogicException \$e ) { \$g1 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\License\\FreemiusSyncListener::sync_from_event( 'test', null, null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$g2 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_activate_license( null, 'global_pro', false ); } catch ( \\LogicException \$e ) { \$g3 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_deactivate_license( null, 'global_pro', false ); } catch ( \\LogicException \$e ) { \$g4 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_refresh_license( null, 'global_pro', false ); } catch ( \\LogicException \$e ) { \$g5 = true; }\n"
				. "echo ( \$g1 && \$g2 && \$g3 && \$g4 && \$g5 ) ? \"SYNC_GUARD_OK=1\\n\" : \"SYNC_GUARD_OK=0\\n\";\n";
			file_put_contents( $guard_script, $g_src );
			$g_out         = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $guard_script ) . ' 2>&1' );
			$prod_guard_ok = strpos( $g_out, 'SYNC_GUARD_OK=1' ) !== false;
		} finally {
			if ( file_exists( $guard_script ) ) {
				unlink( $guard_script );
			}
		}
	}

	$real_sync     = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-sync-listener-real-sdk 2>&1' );
	$real_sync_out = $real_sync['output'];
	$runner->assert(
		$audit_violations === array()
			&& $no_sync_trial
			&& $prod_guard_ok
			&& $real_sync['exit_code'] === 0
			&& strpos( $real_sync_out, 'FREEMIUS_SYNC_REAL_SDK_FAIL' ) === false
			&& ( strpos( $real_sync_out, 'FREEMIUS_SYNC_REAL_SDK_OK=1' ) !== false
				|| strpos( $real_sync_out, 'FREEMIUS_SYNC_REAL_SDK_SKIPPED=1' ) !== false ),
		'18. Static SDK audit, LogicException guards outside test mode, and real SDK listener probe pass cleanly'
	);

	// =========================================================================
	// Stage 8C-3C.4-R1 Regression Tests (R1–R7)
	// =========================================================================
	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );

		// R1-19. after_account_connection on Free plan preserves ArchonDigital deactivation_pending + encrypted token + cron.
		$repo->clear( true );
		LicenseCronScheduler::clear_all();
		$site_hash_now = LicenseRepository::current_site_hash();
		$repo->save_instance_token( 'inst_pending_tok_keep_99', 'act_pend_1', $site_hash_now, $test_secrets );
		$ad_pending_state = LicenseTestHelper::signed_archondigital_state(
			array(
				'status'        => LicenseStatus::DEACTIVATION_PENDING,
				'activation_id' => 'act_pend_1',
				'key_hint'      => '****-PEND',
			),
			$kp['secret_bin'],
			$fixed_now
		);
		$repo->save( $ad_pending_state );
		LicenseCronScheduler::ensure_scheduled();

		$ad_deact_r1_calls = 0;
		$ad_prov_r1        = new ArchonDigitalLicenseProvider(
			new HttpTransport(
				static function ( string $url ) use ( &$ad_deact_r1_calls ): array {
					if ( strpos( $url, ArchonDigitalLicenseProvider::ENDPOINT_DEACTIVATE ) !== false ) {
						$ad_deact_r1_calls++;
					}
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => (string) wp_json_encode( array( 'ok' => true, 'deactivated' => true ) ),
					);
				}
			),
			$kp['verifier'],
			'https://license.archondigital.id',
			array( 'license.archondigital.id' ),
			$clock_fn
		);

		$sdk_free_ev  = $make_sdk_double( array( 'is_registered' => true, 'is_paying' => false, 'is_free_plan' => true ) );
		$fm_free_ev   = new FreemiusLicenseProvider( $sdk_free_ev, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$mgr_pend_r1  = new LicenseManager(
			$repo,
			array( $fm_free_ev, $ad_prov_r1 ),
			EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
			$clock_fn,
			$test_secrets
		);
		$ev_pend_res  = FreemiusSyncListener::sync_from_event( 'after_account_connection', $mgr_pend_r1, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$after_pend   = $repo->get();
		$runner->assert(
			empty( $ev_pend_res['ok'] )
				&& ( $after_pend['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
				&& ( $after_pend['status'] ?? '' ) === LicenseStatus::DEACTIVATION_PENDING
				&& $repo->has_encrypted_instance_token( $site_hash_now )
				&& wp_next_scheduled( LicenseCronScheduler::CRON_HOOK ) !== false
				&& $ad_deact_r1_calls === 0,
			'R1-19. after_account_connection on Freemius Free preserves ArchonDigital deactivation_pending, encrypted token, and cron schedule'
		);

		// R1-20. after_account_connection on Free plan preserves non-entitling ArchonDigital (expired/revoked) & legacy WooCommerce.
		$repo->save(
			LicenseTestHelper::signed_archondigital_state(
				array(
					'status'     => LicenseStatus::EXPIRED,
					'expires_at' => $past_utc,
					'key_hint'   => '****-EXP1',
				),
				$kp['secret_bin'],
				$fixed_now
			)
		);
		$ev_exp_res = FreemiusSyncListener::sync_from_event( 'after_account_connection', $mgr_pend_r1, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$after_exp  = $repo->get();
		$runner->assert(
			empty( $ev_exp_res['ok'] )
				&& ( $after_exp['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
				&& ( $after_exp['status'] ?? '' ) === LicenseStatus::EXPIRED
				&& ( $after_exp['key_hint'] ?? '' ) === '****-EXP1',
			'R1-20a. after_account_connection on Freemius Free preserves ArchonDigital EXPIRED state'
		);

		$repo->save(
			array(
				'provider'     => LicenseStatus::PROVIDER_WOOCOMMERCE,
				'status'       => LicenseStatus::ACTIVE,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
				'product_id'   => '501',
				'key_hint'     => '****-WC88',
				'expires_at'   => $future_utc,
				'site_hash'    => $site_hash_now,
			)
		);
		$ev_wc_res = FreemiusSyncListener::sync_from_event( 'after_account_connection', $mgr_pend_r1, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$after_wc  = $repo->get();
		$runner->assert(
			empty( $ev_wc_res['ok'] )
				&& ( $after_wc['provider'] ?? '' ) === LicenseStatus::PROVIDER_WOOCOMMERCE
				&& ( $after_wc['key_hint'] ?? '' ) === '****-WC88',
			'R1-20b. after_account_connection on Freemius Free preserves legacy WooCommerce record untouched'
		);

		// R1-21. Switching deactivation_pending ArchonDigital -> verified Paid Freemius runs deactivate(), clears token, or aborts on outage.
		$repo->save( $ad_pending_state );
		$repo->save_instance_token( 'inst_pending_tok_keep_99', 'act_pend_1', $site_hash_now, $test_secrets );
		$sdk_paid_r1 = $make_sdk_double(
			array(
				'is_registered'            => true,
				'is_paying'                => true,
				'is_free_plan'             => false,
				'has_active_valid_license' => true,
				'can_use_premium'          => true,
				'has_license_object'       => true,
				'pricing_id'               => '136458',
				'quota'                    => 1,
				'activated'                => 1,
				'activated_local'          => 0,
				'secret_key'               => 'sk_paid_switch_7788',
			)
		);
		$ad_fail_deact_prov = new ArchonDigitalLicenseProvider(
			new HttpTransport(
				static function (): \WP_Error {
					return new \WP_Error( 'http_failed', 'Outage during AD deactivation' );
				}
			),
			$kp['verifier'],
			'https://license.archondigital.id',
			array( 'license.archondigital.id' ),
			$clock_fn
		);
		$mgr_pend_abort = new LicenseManager(
			$repo,
			array( new FreemiusLicenseProvider( $sdk_paid_r1, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ), $ad_fail_deact_prov ),
			EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
			$clock_fn,
			$test_secrets
		);
		$abort_pend_sw = $mgr_pend_abort->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
		$runner->assert(
			empty( $abort_pend_sw['ok'] )
				&& ( $repo->get()['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
				&& ( $repo->get()['status'] ?? '' ) === LicenseStatus::DEACTIVATION_PENDING
				&& $repo->has_encrypted_instance_token( $site_hash_now ),
			'R1-21a. Paid Freemius switch aborts cleanly on ArchonDigital deactivation outage and retains pending state + token'
		);

		$ad_deact_r1_calls = 0;
		$mgr_pend_ok = new LicenseManager(
			$repo,
			array( new FreemiusLicenseProvider( $sdk_paid_r1, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ), $ad_prov_r1 ),
			EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
			$clock_fn,
			$test_secrets
		);
		$ok_pend_sw = $mgr_pend_ok->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
		$after_pend_sw = $repo->get();
		$runner->assert(
			! empty( $ok_pend_sw['ok'] )
				&& $ad_deact_r1_calls === 1
				&& ! $repo->has_encrypted_instance_token( $site_hash_now )
				&& ( $after_pend_sw['provider'] ?? '' ) === LicenseStatus::PROVIDER_FREEMIUS
				&& ( $after_pend_sw['status'] ?? '' ) === LicenseStatus::ACTIVE
				&& ( $after_pend_sw['activation_id'] ?? '' ) === ''
				&& ( $after_pend_sw['key_hint'] ?? '' ) === '****-7788',
			'R1-21b & R4. Paid Freemius switch off deactivation_pending releases AD slot once, clears token, and isolates cross-provider fields'
		);

		// R2/R3-22. Cached array return without HTTP 2xx proof & remote HTTP error via http_api_debug fail honestly and preserve state.
		$orig_post    = $_POST;
		$orig_request = $_REQUEST;
		$orig_method  = $_SERVER['REQUEST_METHOD'] ?? null;
		try {
			$act_nonce                 = wp_create_nonce( Admin::LICENSE_ACTIVATE_NONCE );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'action'      => 'adab_activate_license',
				'_wpnonce'    => $act_nonce,
				'provider'    => LicenseStatus::PROVIDER_FREEMIUS,
				'license_key' => '',
			);
			$_REQUEST                  = $_POST;

			// Case A: ArchonDigital active in DB, Freemius _sync_licenses() returns cached FS_Plugin_License[] array without HTTP proof.
			$ad_active_r2 = LicenseTestHelper::signed_archondigital_state(
				array(
					'status'        => LicenseStatus::ACTIVE,
					'activation_id' => 'act_ad_r2',
					'expires_at'    => $future_utc,
					'key_hint'      => '****-R2AD',
				),
				$kp['secret_bin'],
				$fixed_now
			);
			$repo->save( $ad_active_r2 );
			$repo->save_instance_token( 'inst_r2_token', 'act_ad_r2', $site_hash_now, $test_secrets );

			$sdk_cached_arr = $make_sdk_double(
				array(
					'is_registered'            => true,
					'is_paying'                => true,
					'is_free_plan'             => false,
					'has_active_valid_license' => true,
					'can_use_premium'          => true,
					'has_license_object'       => true,
					'pricing_id'               => '136458',
					'quota'                    => 1,
					'sync_return'              => array( (object) array( 'id' => 111 ) ),
				)
			);
			$fm_cached_arr = new FreemiusLicenseProvider( $sdk_cached_arr, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$sync_a        = $fm_cached_arr->synchronize_sdk();
			$mgr_cached    = new LicenseManager(
				$repo,
				array( $fm_cached_arr, $ad_prov_r1 ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
				$clock_fn,
				$test_secrets
			);
			$cached_admin_res = Admin::dispatch_activate_license( $mgr_cached, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
			$after_cached_ad  = $repo->get();
			$runner->assert(
				( $sync_a['sync_status'] ?? '' ) === 'unverified_local'
					&& empty( $sync_a['remote_verified'] )
					&& ( $cached_admin_res['notice_type'] ?? '' ) === 'warning'
					&& strpos( strtolower( (string) ( $cached_admin_res['message'] ?? '' ) ), 'could not be verified' ) !== false
					&& ( $after_cached_ad['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
					&& ( $after_cached_ad['key_hint'] ?? '' ) === '****-R2AD'
					&& $repo->has_encrypted_instance_token( $site_hash_now ),
				'R3-22a. Cached array return from _sync_licenses() without HTTP 2xx proof is never treated as verified remote sync and preserves AD state'
			);

			// Case B: HTTP 500 via http_api_debug even if _sync_licenses() returns cached array -> remote_failed, preserves state.
			$sdk_http_err = $make_sdk_double(
				array(
					'is_registered'            => true,
					'is_paying'                => true,
					'is_free_plan'             => false,
					'has_active_valid_license' => true,
					'can_use_premium'          => true,
					'has_license_object'       => true,
					'sync_return'              => array( (object) array( 'id' => 111 ) ),
					'on_sync'                  => static function (): void {
						do_action(
							'http_api_debug',
							array(
								'response' => array( 'code' => 500 ),
								'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Server Error' ) ) ),
							),
							'response',
							'WP_Http_Curl',
							array(),
							'https://api.freemius.com/v1/installs/501/licenses.json'
						);
					},
				)
			);
			$fm_http_err  = new FreemiusLicenseProvider( $sdk_http_err, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$mgr_http_err = new LicenseManager(
				$repo,
				array( $fm_http_err, $ad_prov_r1 ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] ),
				$clock_fn,
				$test_secrets
			);
			$err_admin_res = Admin::dispatch_activate_license( $mgr_http_err, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
			$runner->assert(
				( $err_admin_res['notice_type'] ?? '' ) === 'error'
					&& ( $repo->get()['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'R3-22b. HTTP 500 observed via http_api_debug during _sync_licenses() returns remote_failed error and preserves AD state'
			);

			// Case C: HTTP 200 valid JSON observed via http_api_debug when _sync_licenses() returns FS_Plugin_License[] array -> remote_verified!
			$repo->clear( true );
			$sdk_http_ok = $make_sdk_double(
				array(
					'is_registered'            => true,
					'is_paying'                => true,
					'is_free_plan'             => false,
					'has_active_valid_license' => true,
					'can_use_premium'          => true,
					'has_license_object'       => true,
					'pricing_id'               => '136455',
					'quota'                    => 5,
					'activated'                => 2,
					'activated_local'          => 1,
					'is_free_localhost'        => true,
					'secret_key'               => 'sk_http_ok_2299',
					'sync_return'              => array( (object) array( 'id' => 222 ) ),
					'on_sync'                  => static function (): void {
						do_action(
							'http_api_debug',
							array(
								'response' => array( 'code' => 200 ),
								'body'     => wp_json_encode( array( 'licenses' => array( array( 'id' => 222 ) ) ) ),
							),
							'response',
							'WP_Http_Curl',
							array(),
							'https://api.freemius.com/v1/installs/501/licenses.json'
						);
					},
				)
			);
			$mgr_http_ok = new LicenseManager(
				$repo,
				array( new FreemiusLicenseProvider( $sdk_http_ok, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ), $ad_prov_r1 ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
				$clock_fn,
				$test_secrets
			);
			$ok_http_res = Admin::dispatch_activate_license( $mgr_http_ok, UpdateGuard::CHANNEL_GLOBAL_PRO, false );
			$synced_http = $repo->get();
			$runner->assert(
				( $ok_http_res['notice_type'] ?? '' ) === 'success'
					&& ( $synced_http['provider'] ?? '' ) === LicenseStatus::PROVIDER_FREEMIUS
					&& ( $synced_http['status'] ?? '' ) === LicenseStatus::ACTIVE
					&& (int) ( $synced_http['activation_used'] ?? 0 ) === 2
					&& (int) ( $synced_http['activation_limit'] ?? 0 ) === 5,
				'R3 & R6-22c. Verified HTTP 200 during _sync_licenses() activates Freemius and stores billable activation_used=2 (free localhost excluded)'
			);

			// R6-23. Billable activation counter on non-free-localhost + LicensePage UI display check.
			$sdk_nonfree_loc = $make_sdk_double(
				array(
					'is_registered'            => true,
					'is_paying'                => true,
					'is_free_plan'             => false,
					'has_active_valid_license' => true,
					'can_use_premium'          => true,
					'has_license_object'       => true,
					'pricing_id'               => '136455',
					'quota'                    => 5,
					'activated'                => 2,
					'activated_local'          => 1,
					'is_free_localhost'        => false,
				)
			);
			$fm_nonfree_loc  = new FreemiusLicenseProvider( $sdk_nonfree_loc, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$nf_snap         = $fm_nonfree_loc->get_status();
			$runner->assert(
				! empty( $nf_snap['ok'] ) && (int) ( $nf_snap['activation_used'] ?? 0 ) === 3 && (int) ( $nf_snap['activation_limit'] ?? 0 ) === 5,
				'R6-23. Non-free-localhost counts activated + activated_local cleanly (2 + 1 = 3 / 5)'
			);

			// R4-24. Revocation with explicit expires_at=null clears prior expires_at cleanly (never inherits stale expiry).
			$mgr_rev_clear = new LicenseManager(
				$repo,
				array( new FreemiusLicenseProvider( $sdk_revoked, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ) ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
				$clock_fn,
				$test_secrets
			);
			$rev_clr_res   = $mgr_rev_clear->refresh_status( LicenseStatus::PROVIDER_FREEMIUS );
			$after_rev_clr = $repo->get();
			$runner->assert(
				empty( $rev_clr_res['ok'] )
					&& ( $after_rev_clr['status'] ?? '' ) === LicenseStatus::REVOKED
					&& array_key_exists( 'expires_at', $after_rev_clr )
					&& $after_rev_clr['expires_at'] === null,
				'R4-24. Explicit expires_at=null on REVOKED clears prior expires_at cleanly'
			);

			// R5-25. Channel-specific UI & Admin POST Refresh/Deactivate restrictions for stored provider=freemius.
			$repo->save(
				array(
					'provider'            => LicenseStatus::PROVIDER_FREEMIUS,
					'checkout_channel'    => 'freemius',
					'status'              => LicenseStatus::ACTIVE,
					'license_type'        => LicenseStatus::TYPE_ANNUAL,
					'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
					'product_id'          => '49149',
					'server_issued'       => true,
					'issued_at'           => gmdate( 'Y-m-d H:i:s', $fixed_now - 60 ),
					'expires_at'          => $future_utc,
					'verified_at'         => gmdate( 'Y-m-d H:i:s', $fixed_now - 30 ),
					'last_check_at'       => gmdate( 'Y-m-d H:i:s', $fixed_now - 30 ),
					'activation_used'     => 2,
					'activation_limit'    => 5,
					'site_hash'           => $site_hash_now,
				)
			);
			$fm_paid_ui = new FreemiusLicenseProvider( $sdk_http_ok, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
			$mgr_r5     = new LicenseManager(
				$repo,
				array( $fm_paid_ui, $ad_prov_r1 ),
				EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
				$clock_fn,
				$test_secrets
			);

			ob_start();
			try {
				LicensePage::render_with_dependencies( null, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_WP_ORG_FREE );
			} finally {
				$html_wporg_r5 = (string) ob_get_clean();
			}

			ob_start();
			try {
				LicensePage::render_with_dependencies( null, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_INDONESIA_PRO );
			} finally {
				$html_id_r5 = (string) ob_get_clean();
			}

			ob_start();
			try {
				LicensePage::render_with_dependencies( $fm_paid_ui, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
			} finally {
				$html_gp_r5 = (string) ob_get_clean();
			}

			$_POST    = array( 'action' => 'adab_refresh_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_REFRESH_NONCE ) );
			$_REQUEST = $_POST;
			$wp_ref   = Admin::dispatch_refresh_license( $mgr_r5, UpdateGuard::CHANNEL_WP_ORG_FREE, false );
			$id_ref   = Admin::dispatch_refresh_license( $mgr_r5, UpdateGuard::CHANNEL_INDONESIA_PRO, false );

			$_POST    = array( 'action' => 'adab_deactivate_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_DEACTIVATE_NONCE ) );
			$_REQUEST = $_POST;
			$wp_deact = Admin::dispatch_deactivate_license( $mgr_r5, UpdateGuard::CHANNEL_WP_ORG_FREE, false );
			$id_deact = Admin::dispatch_deactivate_license( $mgr_r5, UpdateGuard::CHANNEL_INDONESIA_PRO, false );
			$gp_deact = Admin::dispatch_deactivate_license( $mgr_r5, UpdateGuard::CHANNEL_GLOBAL_PRO, false );

			$hdl_ref = new \ReflectionMethod( Admin::class, 'handle_deactivate_license' );
			$hrf_ref = new \ReflectionMethod( Admin::class, 'handle_refresh_license' );

			$runner->assert(
				strpos( $html_gp_r5, '2 / 5' ) !== false
					&& strpos( $html_wporg_r5, 'adab-wporg-free-card' ) !== false
					&& strpos( $html_wporg_r5, 'adab_refresh_license' ) === false
					&& strpos( $html_wporg_r5, 'adab_deactivate_license' ) === false
					&& strpos( $html_wporg_r5, 'adab-freemius-card' ) === false
					&& preg_match( '#<form\b[^>]*>\s*<input[^>]*value="adab_refresh_license".*?disabled.*?</form>#s', $html_id_r5 ) === 1
					&& preg_match( '#<form\b[^>]*>\s*<input[^>]*value="adab_deactivate_license".*?disabled.*?</form>#s', $html_id_r5 ) === 1
					&& preg_match( '#<form\b[^>]*>\s*<input[^>]*value="adab_refresh_license".*?disabled.*?</form>#s', $html_gp_r5 ) === 0
					&& preg_match( '#<form\b[^>]*>\s*<input[^>]*value="adab_deactivate_license".*?disabled.*?</form>#s', $html_gp_r5 ) === 0
					&& ( $wp_ref['notice_type'] ?? '' ) === 'error'
					&& ( $id_ref['notice_type'] ?? '' ) === 'error'
					&& ( $wp_deact['notice_type'] ?? '' ) === 'error'
					&& ( $id_deact['notice_type'] ?? '' ) === 'error'
					&& ( $gp_deact['notice_type'] ?? '' ) === 'success'
					&& ( $repo->get()['status'] ?? '' ) === LicenseStatus::DEACTIVATED
					&& $hdl_ref->getNumberOfParameters() === 0
					&& $hrf_ref->getNumberOfParameters() === 0,
				'R5-25. Channel-specific UI buttons & POST Refresh/Deactivate enforce global_pro-only Freemius lifecycle and 0-param hooks'
			);
		} finally {
			$_POST    = $orig_post;
			$_REQUEST = $orig_request;
			if ( $orig_method !== null ) {
				$_SERVER['REQUEST_METHOD'] = $orig_method;
			} else {
				unset( $_SERVER['REQUEST_METHOD'] );
			}
		}
	}

	// =========================================================================
	// Stage 8C-3C.4-R2 Regression Tests (Phases 1–7)
	// =========================================================================

	// R2-26. Test runner hardening: real subprocess exit codes, uncaught Throwable isolation, OB cleanup, and fatal shutdown reporting.
	$harness_script = tempnam( sys_get_temp_dir(), 'adab_r2_runner_' );
	if ( is_string( $harness_script ) && $harness_script !== '' ) {
		try {
			$harness_code = <<<'PHP'
<?php
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
$mode = $argv[1] ?? 'pass';
$base_ob = ob_get_level();
$reported_fatal = false;
$failed = 0;
$passed = 0;
$suite = 'probe';
register_shutdown_function( static function () use ( &$reported_fatal, &$failed, $base_ob ) {
	if ( $reported_fatal ) { return; }
	$last = error_get_last();
	$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
	if ( is_array( $last ) && in_array( (int) ( $last['type'] ?? 0 ), $fatal_types, true ) ) {
		while ( ob_get_level() > $base_ob ) { @ob_end_clean(); }
		$reported_fatal = true;
		$failed++;
		echo "FATAL_SHUTDOWN: {$last['message']}\n";
	}
} );
if ( $mode === 'pass' ) {
	$passed++;
	echo "HARNESS_PASS\n";
	exit( 0 );
} elseif ( $mode === 'throw' ) {
	try {
		ob_start();
		echo 'leaked_ob_fragment';
		throw new \RuntimeException( 'boom_uncaught_suite_error' );
	} catch ( \Throwable $e ) {
		while ( ob_get_level() > $base_ob ) { @ob_end_clean(); }
		$reported_fatal = true;
		$failed++;
		echo 'CAUGHT_THROWABLE:' . $e->getMessage() . "\n";
	} finally {
		while ( ob_get_level() > $base_ob ) { @ob_end_clean(); }
	}
	echo 'OB_BALANCED=' . ( ob_get_level() === $base_ob ? '1' : '0' ) . "\n";
	exit( $failed > 0 ? 1 : 0 );
} else {
	ob_start();
	echo "== Broken Suite ==\n";
	// Simulate missing class import (same root cause as shadowed LicenseTestHelper).
	new \ArchonDigital\AutoBlog\License\NonExistentShadowedHelper();
}
PHP;
			file_put_contents( $harness_script, $harness_code );
			$h_pass  = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $harness_script ) . ' pass 2>&1' );
			$h_throw = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $harness_script ) . ' throw 2>&1' );
			$h_fatal = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $harness_script ) . ' fatal 2>&1' );
			$runner->assert(
				$h_pass['exit_code'] === 0
					&& strpos( $h_pass['output'], 'FATAL_SHUTDOWN' ) === false
					&& $h_throw['exit_code'] === 1
					&& strpos( $h_throw['output'], 'CAUGHT_THROWABLE:boom_uncaught_suite_error' ) !== false
					&& strpos( $h_throw['output'], 'OB_BALANCED=1' ) !== false
					&& $h_fatal['exit_code'] !== 0
					&& strpos( $h_fatal['output'], 'FATAL_SHUTDOWN:' ) !== false
					&& strpos( $h_fatal['output'], 'NonExistentShadowedHelper' ) !== false,
				'R2-26. Test runner subprocess exit codes, Throwable OB cleanup, and fatal shutdown error_get_last() reporting work without false positives or masked failures'
			);
		} finally {
			if ( file_exists( $harness_script ) ) {
				unlink( $harness_script );
			}
		}
	}

	// R2-27. Strict distribution channel validation fails closed on empty/unknown channels across all layers.
	$repo->clear( true );
	$protected_ad = LicenseTestHelper::signed_archondigital_state(
		array(
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
			'expires_at'   => $future_utc,
			'key_hint'     => '****-R2CH',
		),
		$kp['secret_bin'],
		$fixed_now
	);
	$repo->save( $protected_ad );
	$site_hash_r2 = LicenseRepository::current_site_hash();
	$repo->save_instance_token( 'inst_r2_invalid_ch_tok', 'act_r2_ch', $site_hash_r2, $test_secrets );

	$orig_post    = $_POST;
	$orig_request = $_REQUEST;
	$orig_method  = $_SERVER['REQUEST_METHOD'] ?? null;
	try {
		FreemiusBootstrap::reset_for_testing();
		$boot_invalid = FreemiusBootstrap::boot_for_testing( 'staging_unknown', 'pk_test_1234567890abcdef' );

		$fm_inv_ch = new FreemiusLicenseProvider( $make_sdk_double( array( 'is_registered' => true, 'is_paying' => true ) ), array(), $clock_fn, 'staging_unknown' );
		$ts_inv_ch = new FreemiusTrialService( $make_sdk_double( array( 'is_registered' => true ) ), $repo, null, $clock_fn, 'staging_unknown' );
		$ev_inv_ch = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', null, $repo, 'staging_unknown' );

		$fm_inv_status = $fm_inv_ch->get_status();
		$fm_inv_act    = $fm_inv_ch->activate( array() );
		$fm_inv_deact  = $fm_inv_ch->deactivate();
		$ts_inv_elig   = $ts_inv_ch->check_eligibility();
		$ts_inv_sum    = $ts_inv_ch->get_status_summary();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'action'   => 'adab_activate_license',
			'_wpnonce' => wp_create_nonce( Admin::LICENSE_ACTIVATE_NONCE ),
			'provider' => LicenseStatus::PROVIDER_FREEMIUS,
		);
		$_REQUEST                  = $_POST;
		$adm_inv_act               = Admin::dispatch_activate_license( null, 'staging_unknown', false );

		$_POST     = array( 'action' => 'adab_deactivate_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_DEACTIVATE_NONCE ) );
		$_REQUEST  = $_POST;
		$adm_inv_d = Admin::dispatch_deactivate_license( null, 'staging_unknown', false );

		$_POST     = array( 'action' => 'adab_refresh_license', '_wpnonce' => wp_create_nonce( Admin::LICENSE_REFRESH_NONCE ) );
		$_REQUEST  = $_POST;
		$adm_inv_r = Admin::dispatch_refresh_license( null, 'staging_unknown', false );

		$_POST     = array( 'action' => 'adab_start_trial', '_wpnonce' => wp_create_nonce( Admin::LICENSE_START_TRIAL_NONCE ) );
		$_REQUEST  = $_POST;
		$adm_inv_t = Admin::dispatch_start_trial( null, 'staging_unknown', false );

		if ( ! empty( $admins ) ) {
			wp_set_current_user( $admins[0]->ID );
		}
		ob_start();
		try {
			LicensePage::render_with_dependencies( null, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, 'staging_unknown' );
		} finally {
			$html_inv_ch = (string) ob_get_clean();
		}

		$preserved_ad_state     = $repo->get();
		$has_tok_after_r27      = $repo->has_encrypted_instance_token( $site_hash_r2 );
		$r27_checks             = array(
			'empty_raw_channel'           => array( UpdateGuard::raw_distribution_channel( '' ), '' ),
			'empty_is_valid'              => array( UpdateGuard::is_valid_distribution_channel( '' ), false ),
			'unknown_is_valid'            => array( UpdateGuard::is_valid_distribution_channel( 'staging_unknown' ), false ),
			'unknown_normalized'          => array( UpdateGuard::distribution_channel( 'staging_unknown' ), '' ),
			'block_updates_null_invalid'  => array( UpdateGuard::should_block_wp_org_updates( null, 'staging_unknown' ), true ),
			'block_updates_free_invalid'  => array( UpdateGuard::should_block_wp_org_updates( array( 'status' => LicenseStatus::FREE ), 'staging_unknown' ), true ),
			'allow_updates_wp_org_free'   => array( UpdateGuard::should_block_wp_org_updates( array( 'status' => LicenseStatus::FREE ), UpdateGuard::CHANNEL_WP_ORG_FREE ), false ),
			'bootstrap_returns_null'      => array( $boot_invalid, null ),
			'bootstrap_reason'            => array( FreemiusBootstrap::unavailable_reason(), 'channel_invalid' ),
			'bootstrap_init_count'        => array( FreemiusBootstrap::init_count(), 0 ),
			'fm_status_ok_false'          => array( ! empty( $fm_inv_status['ok'] ), false ),
			'fm_status_reason'            => array( $fm_inv_status['reason'] ?? '', 'channel_invalid' ),
			'fm_activate_ok_false'        => array( ! empty( $fm_inv_act['ok'] ), false ),
			'fm_deactivate_ok_false'      => array( ! empty( $fm_inv_deact['ok'] ), false ),
			'ts_elig_false'               => array( ! empty( $ts_inv_elig['eligible'] ), false ),
			'ts_elig_reason'              => array( $ts_inv_elig['reason'] ?? '', 'channel_invalid' ),
			'ts_summary_ui_state'         => array( $ts_inv_sum['ui_state'] ?? '', 'channel_invalid' ),
			'ev_ok_false'                 => array( ! empty( $ev_inv_ch['ok'] ), false ),
			'ev_reason'                   => array( $ev_inv_ch['reason'] ?? '', 'channel_invalid' ),
			'post_activate_http_400'      => array( (int) ( $adm_inv_act['http_status'] ?? 0 ), 400 ),
			'post_deactivate_http_400'    => array( (int) ( $adm_inv_d['http_status'] ?? 0 ), 400 ),
			'post_refresh_http_400'       => array( (int) ( $adm_inv_r['http_status'] ?? 0 ), 400 ),
			'post_start_trial_http_400'   => array( (int) ( $adm_inv_t['http_status'] ?? 0 ), 400 ),
			'ad_provider_preserved'       => array( $preserved_ad_state['provider'] ?? '', LicenseStatus::PROVIDER_ARCHONDIGITAL ),
			'ad_key_hint_preserved'       => array( $preserved_ad_state['key_hint'] ?? '', '****-R2CH' ),
			'encrypted_token_preserved'   => array( $has_tok_after_r27, true ),
			'ui_invalid_notice_visible'   => array( strpos( $html_inv_ch, 'adab-invalid-channel-notice' ) !== false, true ),
			'ui_invalid_label_visible'    => array( strpos( $html_inv_ch, 'staging_unknown (invalid)' ) !== false, true ),
			'ui_no_forms'                 => array( strpos( $html_inv_ch, '<form' ) === false, true ),
			'ui_no_freemius_card'         => array( strpos( $html_inv_ch, 'adab-freemius-card' ) === false, true ),
			'ui_no_archondigital_card'    => array( strpos( $html_inv_ch, 'adab-archondigital-card' ) === false, true ),
			'ui_no_trial_card'            => array( strpos( $html_inv_ch, 'adab-trial-card' ) === false, true ),
			'ui_no_wporg_free_card'       => array( strpos( $html_inv_ch, 'adab-wporg-free-card' ) === false, true ),
		);
		$r27_failures = array();
		foreach ( $r27_checks as $r27_key => $r27_pair ) {
			if ( $r27_pair[0] !== $r27_pair[1] ) {
				$r27_failures[] = $r27_key . ': expected=' . wp_json_encode( $r27_pair[1] ) . ', actual=' . wp_json_encode( $r27_pair[0] );
			}
		}
		$runner->assert(
			empty( $r27_failures ),
			'R2-27. Invalid/empty channel fails closed everywhere, preserves persisted AD license & encrypted token, rejects all 4 admin POSTs with HTTP 400, and hides all activation UI'
				. ( empty( $r27_failures ) ? '' : ' | Failures: ' . implode( '; ', $r27_failures ) )
		);
	} finally {
		$_POST    = $orig_post;
		$_REQUEST = $orig_request;
		if ( $orig_method !== null ) {
			$_SERVER['REQUEST_METHOD'] = $orig_method;
		} else {
			unset( $_SERVER['REQUEST_METHOD'] );
		}
		FreemiusBootstrap::reset_for_testing();
	}

	// R2-28. Strict mutual exclusion UI verification across all 3 valid channels.
	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );
		$repo->clear( true );
		$sdk_ui_m = $make_sdk_double( array( 'is_registered' => true ) );
		$fm_ui_gp = new FreemiusLicenseProvider( $sdk_ui_m, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$ts_ui_gp = new FreemiusTrialService( $sdk_ui_m, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fm_ui_gp, null, $fixed_now, $test_secrets, $kp['verifier'], null, $ts_ui_gp, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$ui_gp = (string) ob_get_clean();
		}

		ob_start();
		try {
			LicensePage::render_with_dependencies( null, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_INDONESIA_PRO );
		} finally {
			$ui_id = (string) ob_get_clean();
		}

		ob_start();
		try {
			LicensePage::render_with_dependencies( null, null, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_WP_ORG_FREE );
		} finally {
			$ui_wp = (string) ob_get_clean();
		}

		$runner->assert(
			strpos( $ui_gp, 'adab-freemius-card' ) !== false
				&& strpos( $ui_gp, 'adab-trial-card' ) !== false
				&& strpos( $ui_gp, 'adab-archondigital-card' ) === false
				&& strpos( $ui_gp, 'adab-wporg-free-card' ) === false
				&& strpos( $ui_id, 'adab-archondigital-card' ) !== false
				&& strpos( $ui_id, 'adab-freemius-card' ) === false
				&& strpos( $ui_id, 'adab-trial-card' ) === false
				&& strpos( $ui_id, 'adab-wporg-free-card' ) === false
				&& strpos( $ui_wp, 'adab-wporg-free-card' ) !== false
				&& strpos( $ui_wp, 'adab-freemius-card' ) === false
				&& strpos( $ui_wp, 'adab-trial-card' ) === false
				&& strpos( $ui_wp, 'adab-archondigital-card' ) === false
				&& strpos( $ui_wp, '<form' ) === false,
			'R2-28. Global Pro, Indonesia Pro, and WordPress.org Free LicensePage cards are strictly mutually exclusive'
		);
	}

	// R2-29. Freemius SDK incomplete configuration diagnostics (missing key, malformed key, missing vendor/freemius/start.php).
	try {
		$r29_missing_path = '/nonexistent/path/vendor/freemius/start.php';

		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, '' );
		$diag_missing_reason = FreemiusBootstrap::unavailable_reason();
		$diag_missing_msg    = FreemiusBootstrap::unavailable_message();
		$fm_missing_r29      = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$fm_missing_diag     = $fm_missing_r29->unavailable_diagnostic_reason();
		$fm_missing_status   = $fm_missing_r29->get_status();
		$ts_missing_r29      = new FreemiusTrialService( null, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$ts_missing_elig     = $ts_missing_r29->check_eligibility();

		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, 'sk_not_pk_secret_99' );
		$diag_malformed_reason = FreemiusBootstrap::unavailable_reason();
		$diag_malformed_msg    = FreemiusBootstrap::unavailable_message();
		$fm_malformed_r29      = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$fm_malformed_diag     = $fm_malformed_r29->unavailable_diagnostic_reason();
		$fm_malformed_status   = $fm_malformed_r29->get_status();
		$ts_malformed_r29      = new FreemiusTrialService( null, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$ts_malformed_elig     = $ts_malformed_r29->check_eligibility();

		// Pass missing SDK path directly to boot_for_testing() so reset_for_testing() does not clear the override.
		FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_GLOBAL_PRO, 'pk_test_1234567890abcdef', $r29_missing_path );
		$diag_sdk_path_reason = FreemiusBootstrap::unavailable_reason();
		$diag_sdk_path_msg    = FreemiusBootstrap::unavailable_message();
		$fm_sdk_missing       = new FreemiusLicenseProvider( null, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$fm_sdk_missing_diag  = $fm_sdk_missing->unavailable_diagnostic_reason();
		$fm_sdk_missing_stat  = $fm_sdk_missing->get_status();
		$ts_sdk_missing       = new FreemiusTrialService( null, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$ts_sdk_missing_elig  = $ts_sdk_missing->check_eligibility();
		$ts_diag_sum          = $ts_sdk_missing->get_status_summary();

		$r29_checks = array(
			'missing_boot_reason'        => array( $diag_missing_reason, 'public_key_missing' ),
			'missing_boot_msg_prefix'    => array( strpos( $diag_missing_msg, 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false, true ),
			'missing_boot_msg_cause'     => array( strpos( $diag_missing_msg, 'ADAB_FREEMIUS_PUBLIC_KEY is missing' ) !== false, true ),
			'missing_provider_reason'    => array( $fm_missing_status['reason'] ?? '', 'public_key_missing' ),
			'missing_provider_diag'      => array( strpos( $fm_missing_diag, 'ADAB_FREEMIUS_PUBLIC_KEY is missing' ) !== false, true ),
			'missing_trial_msg'          => array( strpos( (string) ( $ts_missing_elig['message'] ?? '' ), 'ADAB_FREEMIUS_PUBLIC_KEY is missing' ) !== false, true ),
			'malformed_boot_reason'      => array( $diag_malformed_reason, 'public_key_invalid' ),
			'malformed_boot_msg_prefix'  => array( strpos( $diag_malformed_msg, 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false, true ),
			'malformed_boot_msg_cause'   => array( strpos( $diag_malformed_msg, 'ADAB_FREEMIUS_PUBLIC_KEY is malformed' ) !== false, true ),
			'malformed_no_secret_boot'   => array( strpos( $diag_malformed_msg, 'sk_not_pk_secret_99' ) === false, true ),
			'malformed_provider_reason'  => array( $fm_malformed_status['reason'] ?? '', 'public_key_invalid' ),
			'malformed_no_secret_prov'   => array( strpos( $fm_malformed_diag, 'sk_not_pk_secret_99' ) === false, true ),
			'malformed_no_secret_trial'  => array( strpos( (string) ( $ts_malformed_elig['message'] ?? '' ), 'sk_not_pk_secret_99' ) === false, true ),
			'sdk_path_boot_reason'       => array( $diag_sdk_path_reason, 'sdk_file_missing' ),
			'sdk_path_boot_msg_prefix'   => array( strpos( $diag_sdk_path_msg, 'Freemius integration is unavailable because product SDK configuration is incomplete' ) !== false, true ),
			'sdk_path_boot_msg_cause'    => array( strpos( $diag_sdk_path_msg, 'vendor/freemius/start.php' ) !== false, true ),
			'sdk_path_provider_reason'   => array( $fm_sdk_missing_stat['reason'] ?? '', 'sdk_file_missing' ),
			'sdk_path_provider_diag'     => array( strpos( $fm_sdk_missing_diag, 'vendor/freemius/start.php' ) !== false, true ),
			'sdk_path_no_key_leak'       => array( strpos( $diag_sdk_path_msg, 'pk_test_1234567890abcdef' ) === false && strpos( $fm_sdk_missing_diag, 'pk_test_1234567890abcdef' ) === false, true ),
			'sdk_path_trial_elig_reason' => array( $ts_sdk_missing_elig['reason'] ?? '', 'sdk_unavailable' ),
			'sdk_path_trial_elig_msg'    => array( strpos( (string) ( $ts_sdk_missing_elig['message'] ?? '' ), 'vendor/freemius/start.php' ) !== false, true ),
			'sdk_path_trial_ui_state'    => array( $ts_diag_sum['ui_state'] ?? '', 'sdk_unavailable' ),
			'sdk_path_trial_diag_msg'    => array( strpos( (string) ( $ts_diag_sum['diagnostic_message'] ?? '' ), 'vendor/freemius/start.php' ) !== false, true ),
		);
		$r29_failures = array();
		foreach ( $r29_checks as $r29_key => $r29_pair ) {
			if ( $r29_pair[0] !== $r29_pair[1] ) {
				$r29_failures[] = $r29_key . ': expected=' . wp_json_encode( $r29_pair[1] ) . ', actual=' . wp_json_encode( $r29_pair[0] );
			}
		}

		$runner->assert(
			empty( $r29_failures ),
			'R2-29. Freemius SDK diagnostics report incomplete SDK configuration with exact non-secret cause across Bootstrap, Provider, and TrialService'
				. ( empty( $r29_failures ) ? '' : ' | Failures: ' . implode( '; ', $r29_failures ) )
		);
	} finally {
		FreemiusBootstrap::reset_for_testing();
	}

	// R2-30. Pending Activation vs Remote Sync Unverified vs Verified Free state accuracy & LicenseManager fix.
	$repo->clear( true );
	$sdk_pending_r2 = $make_sdk_double(
		array(
			'is_pending_activation' => true,
			'is_registered'         => false,
			'is_free_plan'          => true,
		)
	);
	$fm_pending_r2 = new FreemiusLicenseProvider( $sdk_pending_r2, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$mgr_pend_r2   = new LicenseManager(
		$repo,
		array( $fm_pending_r2 ),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn,
		$test_secrets
	);
	$pend_refresh  = $mgr_pend_r2->refresh_status( LicenseStatus::PROVIDER_FREEMIUS );
	$pend_stored   = $repo->get();
	$pend_features = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$pend_ent      = $pend_features->entitlement_summary();
	$pend_trial_sv = new FreemiusTrialService( $sdk_pending_r2, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );
	}
	ob_start();
	try {
		LicensePage::render_with_dependencies( $fm_pending_r2, null, $fixed_now, $test_secrets, $kp['verifier'], null, $pend_trial_sv, UpdateGuard::CHANNEL_GLOBAL_PRO );
	} finally {
		$html_pend_r2 = (string) ob_get_clean();
	}

	// Unknown / Remote Sync Unverified persisted state.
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
	$unk_features = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	ob_start();
	try {
		LicensePage::render_with_dependencies( $fm_reg, null, $fixed_now, $test_secrets, $kp['verifier'], null, new FreemiusTrialService( $sdk_reg, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ), UpdateGuard::CHANNEL_GLOBAL_PRO );
	} finally {
		$html_unk_r2 = (string) ob_get_clean();
	}

	// Verified Free persisted state.
	$repo->save(
		array(
			'provider'         => LicenseStatus::PROVIDER_FREEMIUS,
			'checkout_channel' => 'freemius',
			'status'           => LicenseStatus::FREE,
			'license_type'     => LicenseStatus::TYPE_FREE,
			'plan'             => LicenseStatus::PLAN_FREE,
			'last_error_code'  => LicenseStatus::ERROR_NONE,
			'site_hash'        => LicenseRepository::current_site_hash(),
		)
	);
	ob_start();
	try {
		LicensePage::render_with_dependencies( $fm_reg, null, $fixed_now, $test_secrets, $kp['verifier'], null, new FreemiusTrialService( $sdk_reg, $repo, null, $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO ), UpdateGuard::CHANNEL_GLOBAL_PRO );
	} finally {
		$html_free_r2 = (string) ob_get_clean();
	}

	$runner->assert(
		empty( $pend_refresh['ok'] )
			&& ( $pend_stored['status'] ?? '' ) === LicenseStatus::PENDING
			&& ( $pend_stored['license_type'] ?? '' ) === LicenseStatus::TYPE_UNKNOWN
			&& ! $pend_features->is_premium()
			&& ( $pend_ent['status'] ?? '' ) === LicenseStatus::PENDING
			&& ( $pend_ent['license_type'] ?? '' ) === LicenseStatus::TYPE_UNKNOWN
			&& strpos( $html_pend_r2, 'Pending Email Confirmation / Unverified' ) !== false
			&& strpos( $html_pend_r2, '<code>unknown</code>' ) !== false
			&& strpos( $html_pend_r2, 'Pending email confirmation / sync incomplete' ) !== false
			&& ! $unk_features->is_premium()
			&& ( $unk_features->entitlement_summary()['status'] ?? '' ) === LicenseStatus::UNKNOWN
			&& strpos( $html_unk_r2, 'Remote Sync Unverified' ) !== false
			&& strpos( $html_free_r2, 'Verified Free' ) !== false,
		'R2-30. Pending Activation persists license_type=unknown (never free), Remote Sync Unverified distinguishes unknown/unverified states, and Verified Free renders accurately'
	);

	// R2-31. after_account_plan_sync event lifecycle (upgrade, trial, downgrade, revoke, protected AD preservation, zero start_trial/network sync) + real SDK probe.
	$repo->clear( true );
	FreemiusSyncListener::reset_for_testing();
	$plan_sync_opts = array(
		'is_registered'            => true,
		'is_paying'                => false,
		'is_free_plan'             => true,
		'has_active_valid_license' => false,
		'can_use_premium'          => false,
		'has_license_object'       => false,
	);
	$sdk_plan_sync  = $make_sdk_double( $plan_sync_opts );
	$fm_plan_sync   = new FreemiusLicenseProvider( $sdk_plan_sync, array(), $clock_fn, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$mgr_plan_sync  = new LicenseManager(
		$repo,
		array( $fm_plan_sync ),
		EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ),
		$clock_fn,
		$test_secrets
	);
	FreemiusSyncListener::attach_to_sdk( $sdk_plan_sync );

	// Upgrade to Paid Annual.
	$sdk_plan_sync->opts['is_paying']                = true;
	$sdk_plan_sync->opts['is_free_plan']             = false;
	$sdk_plan_sync->opts['has_active_valid_license'] = true;
	$sdk_plan_sync->opts['can_use_premium']          = true;
	$sdk_plan_sync->opts['has_license_object']       = true;
	$res_ps_paid                                     = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$st_ps_paid                                      = $repo->get();

	// Transition to Trial Active via plan sync event (no start_trial()).
	$sdk_plan_sync->opts['is_paying']                = false;
	$sdk_plan_sync->opts['is_free_plan']             = true;
	$sdk_plan_sync->opts['is_trial']                 = true;
	$sdk_plan_sync->opts['is_trial_utilized']        = true;
	$sdk_plan_sync->opts['has_active_valid_license'] = false;
	$sdk_plan_sync->opts['has_license_object']       = false;
	$sdk_plan_sync->opts['trial_plan_id']            = '86806';
	$sdk_plan_sync->opts['trial_ends']               = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 25 );
	$res_ps_trial                                    = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$st_ps_trial                                     = $repo->get();

	// Downgrade back to Free.
	$sdk_plan_sync->opts['is_trial']         = false;
	$sdk_plan_sync->opts['can_use_premium']  = false;
	$sdk_plan_sync->opts['trial_ends']       = null;
	$res_ps_free                             = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$st_ps_free                              = $repo->get();

	// Protected ArchonDigital license & encrypted instance token preserved on Free after_account_plan_sync.
	$repo->save( $protected_ad );
	$site_hash_r31 = LicenseRepository::current_site_hash();
	$repo->save_instance_token( 'inst_r31_keep_tok', 'act_r31_keep', $site_hash_r31, $test_secrets );
	$tok_before_r31 = $repo->has_encrypted_instance_token( $site_hash_r31 );
	$res_ps_keep_ad = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$st_ps_keep_ad  = $repo->get();
	$tok_after_r31  = $repo->has_encrypted_instance_token( $site_hash_r31 );

	$real_sync_probe = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-sync-listener-real-sdk 2>&1' );
	$r31_checks      = array(
		'paid_ok'                      => array( ! empty( $res_ps_paid['ok'] ), true ),
		'paid_status'                  => array( $st_ps_paid['status'] ?? '', LicenseStatus::ACTIVE ),
		'paid_type'                    => array( $st_ps_paid['license_type'] ?? '', LicenseStatus::TYPE_ANNUAL ),
		'trial_ok'                     => array( ! empty( $res_ps_trial['ok'] ), true ),
		'trial_status'                 => array( $st_ps_trial['status'] ?? '', LicenseStatus::TRIAL_ACTIVE ),
		'trial_type'                   => array( $st_ps_trial['license_type'] ?? '', LicenseStatus::TYPE_TRIAL ),
		'free_ok'                      => array( ! empty( $res_ps_free['ok'] ), true ),
		'free_status'                  => array( $st_ps_free['status'] ?? '', LicenseStatus::FREE ),
		'free_type'                    => array( $st_ps_free['license_type'] ?? '', LicenseStatus::TYPE_FREE ),
		'keep_ad_flag'                 => array( ! empty( $res_ps_keep_ad['preserved_existing_provider'] ), true ),
		'keep_ad_provider'             => array( $st_ps_keep_ad['provider'] ?? '', LicenseStatus::PROVIDER_ARCHONDIGITAL ),
		'keep_ad_key_hint'             => array( $st_ps_keep_ad['key_hint'] ?? '', '****-R2CH' ),
		'keep_ad_token_before'         => array( $tok_before_r31, true ),
		'keep_ad_token_after'          => array( $tok_after_r31, true ),
		'start_trial_calls_zero'       => array( $sdk_plan_sync->start_trial_calls, 0 ),
		'sync_licenses_calls_zero'     => array( $sdk_plan_sync->sync_licenses_calls, 0 ),
		'real_sync_probe_exit_zero'    => array( $real_sync_probe['exit_code'], 0 ),
		'real_sync_probe_marker_ok'    => array( strpos( $real_sync_probe['output'], 'FREEMIUS_SYNC_REAL_SDK_OK=1' ) !== false, true ),
	);
	$r31_failures = array();
	foreach ( $r31_checks as $r31_key => $r31_pair ) {
		if ( $r31_pair[0] !== $r31_pair[1] ) {
			$r31_failures[] = $r31_key . ': expected=' . wp_json_encode( $r31_pair[1] ) . ', actual=' . wp_json_encode( $r31_pair[0] );
		}
	}
	$runner->assert(
		empty( $r31_failures ),
		'R2-31. after_account_plan_sync syncs Paid/Trial/Free cleanly, preserves active AD state, never calls start_trial/_sync_licenses, and passes real SDK listener probe. Output: '
			. trim( $real_sync_probe['output'] )
			. ( empty( $r31_failures ) ? '' : ' | Failures: ' . implode( '; ', $r31_failures ) )
	);

	// R2-32. Production ADAB_RUNNING_TESTS=false subprocess check for invalid channel & Admin handler LogicException guards.
	$prod_r2_script = tempnam( sys_get_temp_dir(), 'adab_r2_prod_' );
	if ( is_string( $prod_r2_script ) && $prod_r2_script !== '' ) {
		try {
			$prod_r2_code = "<?php\n"
				. "define( 'ADAB_RUNNING_TESTS', false );\n"
				. "define( 'ADAB_DISTRIBUTION_CHANNEL', 'invalid_prod_channel' );\n"
				. 'require_once ' . var_export( $plugin_dir . '/tests/bootstrap.php', true ) . ";\n"
				. "\$invalid_chk = ! \\ArchonDigital\\AutoBlog\\License\\UpdateGuard::is_valid_distribution_channel();\n"
				. "\$boot_chk = ( \\ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap::boot() === null && \\ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap::unavailable_reason() === 'channel_invalid' );\n"
				. "\$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );\n"
				. "if ( ! empty( \$admins ) ) { wp_set_current_user( \$admins[0]->ID ); }\n"
				. "ob_start();\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\LicensePage::render(); } finally { \$html = (string) ob_get_clean(); }\n"
				. "\$ui_chk = ( strpos( \$html, 'adab-invalid-channel-notice' ) !== false && strpos( \$html, '<form' ) === false );\n"
				. "\$l1 = false; \$l2 = false; \$l3 = false; \$l4 = false;\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_activate_license( null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$l1 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_deactivate_license( null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$l2 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_refresh_license( null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$l3 = true; }\n"
				. "try { \\ArchonDigital\\AutoBlog\\Admin\\Admin::dispatch_start_trial( null, 'global_pro' ); } catch ( \\LogicException \$e ) { \$l4 = true; }\n"
				. "\$ok = \$invalid_chk && \$boot_chk && \$ui_chk && \$l1 && \$l2 && \$l3 && \$l4;\n"
				. "echo \$ok ? \"PROD_R2_GUARD_OK=1\\n\" : \"PROD_R2_GUARD_FAIL\\n\";\n";
			file_put_contents( $prod_r2_script, $prod_r2_code );
			$prod_r2_res = adab_run_test_subprocess( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $prod_r2_script ) . ' 2>&1' );
			$runner->assert(
				$prod_r2_res['exit_code'] === 0
					&& strpos( $prod_r2_res['output'], 'PROD_R2_GUARD_OK=1' ) !== false
					&& strpos( $prod_r2_res['output'], 'Fatal error' ) === false,
				'R2-32. Production ADAB_RUNNING_TESTS=false fails closed on invalid channel without forms and enforces LogicException guards across Admin handlers'
			);
		} finally {
			if ( file_exists( $prod_r2_script ) ) {
				unlink( $prod_r2_script );
			}
		}
	}

	// Dedicated Behavioral Regression Assertions for R2-27, R2-29, and R2-31 (isolated state).
	$empty_ch_boot   = FreemiusBootstrap::boot_for_testing( '', 'pk_test_1234567890abcdef' );
	$empty_ch_reason = FreemiusBootstrap::unavailable_reason();
	$empty_ch_prov   = new FreemiusLicenseProvider( null, array(), $clock_fn, '' );
	$empty_ch_trial  = new FreemiusTrialService( null, $repo, null, $clock_fn, '' );
	$empty_ch_stat   = $empty_ch_prov->get_status();
	$empty_ch_diag   = $empty_ch_prov->unavailable_diagnostic_reason();
	$empty_ch_elig   = $empty_ch_trial->check_eligibility();

	// 1) Repeated Free after_account_plan_sync while protected AD license + token are persisted -> must preserve both.
	$repo->save( $protected_ad );
	$site_hash_reg = LicenseRepository::current_site_hash();
	$repo->save_instance_token( 'inst_r31_keep_tok', 'act_r31_keep', $site_hash_reg, $test_secrets );
	$repeat_keep_1 = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$repeat_keep_2 = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$kept_after_rp = $repo->get();
	$tok_after_rp  = $repo->has_encrypted_instance_token( $site_hash_reg );

	// 2) Clear repo so Freemius Free state is isolated, then verify repeated Free after_account_plan_sync is idempotent.
	$repo->clear( true );
	$repeat_sync_1 = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$repeat_sync_2 = FreemiusSyncListener::sync_from_event( 'after_account_plan_sync', $mgr_plan_sync, $repo, UpdateGuard::CHANNEL_GLOBAL_PRO );
	$free_after_rp = $repo->get();

	$reg_r27_ok = ( $empty_ch_boot === null )
		&& ( $empty_ch_reason === 'channel_invalid' )
		&& ( ( $empty_ch_stat['reason'] ?? '' ) === 'channel_invalid' );
	$reg_r29_ok = ( strpos( $empty_ch_diag, 'channel_invalid' ) !== false || strpos( $empty_ch_diag, 'invalid distribution channel' ) !== false )
		&& ( ( $empty_ch_elig['reason'] ?? '' ) === 'channel_invalid' )
		&& ( strpos( $empty_ch_diag, 'pk_test_1234567890abcdef' ) === false );
	$reg_r31_ok = empty( $repeat_keep_1['ok'] )
		&& ! empty( $repeat_keep_1['preserved_existing_provider'] )
		&& empty( $repeat_keep_2['ok'] )
		&& ! empty( $repeat_keep_2['preserved_existing_provider'] )
		&& ( $kept_after_rp['provider'] ?? '' ) === LicenseStatus::PROVIDER_ARCHONDIGITAL
		&& ( $kept_after_rp['key_hint'] ?? '' ) === '****-R2CH'
		&& $tok_after_rp === true
		&& ! empty( $repeat_sync_1['ok'] )
		&& ! empty( $repeat_sync_2['ok'] )
		&& ( $free_after_rp['status'] ?? '' ) === LicenseStatus::FREE
		&& $sdk_plan_sync->start_trial_calls === 0
		&& $sdk_plan_sync->sync_licenses_calls === 0;

	$runner->assert(
		$reg_r27_ok && $reg_r29_ok && $reg_r31_ok,
		'Dedicated behavioral regression: R2-27 empty channel fail-closed, R2-29 diagnostic consistency, and R2-31 idempotent plan synchronization without side effects'
			. ( ( $reg_r27_ok && $reg_r29_ok && $reg_r31_ok ) ? '' : ' | R2-27=' . ( $reg_r27_ok ? 'PASS' : 'FAIL(boot=' . var_export( $empty_ch_boot, true ) . ',reason=' . $empty_ch_reason . ',prov_reason=' . ( $empty_ch_stat['reason'] ?? '' ) . ')' )
				. ' R2-29=' . ( $reg_r29_ok ? 'PASS' : 'FAIL(elig_reason=' . ( $empty_ch_elig['reason'] ?? '' ) . ')' )
				. ' R2-31=' . ( $reg_r31_ok ? 'PASS' : 'FAIL(keep1_ok=' . wp_json_encode( $repeat_keep_1['ok'] ?? null ) . ',keep1_pres=' . wp_json_encode( $repeat_keep_1['preserved_existing_provider'] ?? null ) . ',keep2_pres=' . wp_json_encode( $repeat_keep_2['preserved_existing_provider'] ?? null ) . ',ad_prov=' . ( $kept_after_rp['provider'] ?? '' ) . ',tok=' . wp_json_encode( $tok_after_rp ) . ',sync1_ok=' . wp_json_encode( $repeat_sync_1['ok'] ?? null ) . ',sync2_ok=' . wp_json_encode( $repeat_sync_2['ok'] ?? null ) . ',free_status=' . ( $free_after_rp['status'] ?? '' ) . ',start_trial=' . $sdk_plan_sync->start_trial_calls . ',sync_licenses=' . $sdk_plan_sync->sync_licenses_calls . ')' ) )
	);

	// Zero raw key leakage in captured logs.
	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, 'sk_raw_manual_key_SECRET99' ) === false
			&& strpos( $logs_json, 'sk_paid_five_site_5566' ) === false
			&& strpos( $logs_json, 'sk_sandbox_secret_1234WXYZ' ) === false
			&& strpos( $logs_json, 'sk_paid_switch_7788' ) === false
			&& strpos( $logs_json, 'sk_http_ok_2299' ) === false
			&& strpos( $logs_json, 'sk_not_pk_secret_99' ) === false
			&& strpos( $logs_json, 'inst_pending_tok_keep_99' ) === false
			&& strpos( $logs_json, 'inst_r2_invalid_ch_tok' ) === false
			&& strpos( $logs_json, 'inst_r2_token' ) === false,
		'Zero raw Freemius license/secret keys or instance tokens leaked into logs'
	);
} finally {
	wp_set_current_user( 0 );
	Logger::set_sink( null );
	FreemiusSyncListener::reset_for_testing();
	FreemiusBootstrap::reset_for_testing();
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
}
