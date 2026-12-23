<?php
/**
 * Stage 8B Dual-Channel License Integration Test Suite (Updated for Stage 8 Tahap 1):
 * - LicenseManager::create_default() registers `freemius` and `archondigital` only (no legacy auto-migration).
 * - Freemius (Global) adapter normalization, explicit plan allowlist, lifetime/annual/trial,
 *   fail-closed missing SDK, single-initialization probe, zero secret_key storage.
 * - Legacy WooCommerce (`lmfwc/v2`) adapter remains fail-closed / @deprecated and never auto-grants Premium.
 * - Trial tampering immunity (server_issued + Ed25519 signature + exact 2592000s window).
 * - Free (6 features) vs Premium (9 implemented enabled, 4 unimplemented strictly locked).
 * - Atomic LicenseManager::switch_provider() bidirectional (Freemius <-> ArchonDigital), abort on failure.
 * - UpdateGuard build-marker isolation (`wp_org_free`, `global_pro`, `indonesia_pro`) & unsigned/tamper immunity.
 * - Logger scrubbing & zero raw key/token leakage across activation/switching/logs.
 * - LicensePage rendering (`freemius` / `archondigital` channels, Remaining Trial, Freemius URLs,
 *   masked key_hint, empty input, missing ADAB_MASTER_KEY warning) & capability/nonce probes.
 * - Stage 1–7 schema & DB non-regression + autoload=false.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\LicensePage;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\WooCommerceLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Security\SecretManager;

require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';

$runner->suite( '18 Stage 8 Dual-Channel License Integration' );

$fixed_now   = 1780000000;
$clock_fn    = static function () use ( $fixed_now ): int {
	return $fixed_now;
};
$trial_start = gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 );
$trial_end   = gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS );
$future_utc  = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 120 );
$past_utc    = gmdate( 'Y-m-d H:i:s', $fixed_now - 120 );

$kp           = LicenseTestHelper::generate_keypair();
$test_secrets = new SecretManager( str_repeat( 'a1', 32 ) );

$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$captured_logs = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ) {
		$captured_logs[] = $entry;
	}
);

try {
	delete_option( LicenseRepository::OPTION_KEY );
	delete_option( LicenseRepository::INSTANCE_OPTION_KEY );

	// --- 0. Factory Registration & No Auto-Migration Isolation --------------
	$default_mgr = LicenseManager::create_default( $repo );
	$providers   = $default_mgr->providers();
	$runner->assert( isset( $providers[ LicenseStatus::PROVIDER_FREEMIUS ] ), 'create_default() registers freemius adapter' );
	$runner->assert( isset( $providers[ LicenseStatus::PROVIDER_ARCHONDIGITAL ] ), 'create_default() registers archondigital adapter' );
	$runner->assert( ! isset( $providers[ LicenseStatus::PROVIDER_WOOCOMMERCE ] ), 'create_default() does NOT register legacy woocommerce adapter' );
	$runner->assert_same( 2, count( $providers ), 'create_default() registers exactly two active providers' );
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, LicenseStatus::migrate_legacy_provider( LicenseStatus::PROVIDER_WOOCOMMERCE ), 'Legacy woocommerce stays woocommerce (never auto-migrated)' );
	$runner->assert_same( LicenseStatus::PROVIDER_ARCHONDIGITAL, LicenseStatus::migrate_legacy_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL ), 'archondigital stays archondigital' );

	// --- 1. Freemius Default Fails Closed Without Bundled SDK / Credentials ---
	FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_WP_ORG_FREE, '' );
	$fs_default = new FreemiusLicenseProvider( null, array(), $clock_fn );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $fs_default->id(), 'Freemius adapter id is freemius' );
	$runner->assert( ! $fs_default->is_ready(), 'Freemius adapter reports not ready without configured SDK/credentials' );
	$fs_unavail = $fs_default->activate( array() );
	$runner->assert( ! $fs_unavail['ok'] && $fs_unavail['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, 'Freemius without SDK fails closed with provider_unavailable' );

	// --- 2. Freemius SDK Normalization & Explicit Product/Plan/Pricing Allowlist ---
	$fs_norm = new FreemiusLicenseProvider( null, array(), $clock_fn );
	$runner->assert(
		$fs_norm->map_plan( '86810' ) === LicenseStatus::PLAN_FREE
			&& $fs_norm->map_plan( '86806' ) === LicenseStatus::PLAN_PRO_ANNUAL
			&& $fs_norm->map_plan( '9999' ) === null,
		'Freemius plan_map maps official plan IDs 86810/86806 and rejects unknown plan IDs'
	);

	// 2a. Unmapped Freemius plan ID rejected fail-closed.
	$unmapped_fs = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '9999',
			'license_plan_id'    => '9999',
			'pricing_id'         => '136458',
			'quota'              => 1,
			'expiration'         => $future_utc,
		)
	);
	$runner->assert( ! $unmapped_fs['ok'] && $unmapped_fs['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Freemius unmapped plan ID fails closed' );

	// 2b. Freemius Pro Annual & Lifetime normalization + zero secret_key leakage (SDK 2.13.5 contract).
	$fs_sdk_double = new class( $future_utc ) {
		private $exp;
		public function __construct( string $exp ) { $this->exp = $exp; }
		public function get_id(): string { return '49149'; }
		public function is_anonymous(): bool { return false; }
		public function is_pending_activation(): bool { return false; }
		public function is_registered( bool $ignore_anon = false ): bool { return true; }
		public function is_paying(): bool { return true; }
		public function is_free_plan(): bool { return false; }
		public function is_trial(): bool { return false; }
		public function is_trial_utilized(): bool { return false; }
		public function has_active_valid_license( bool $check_expiration = true ): bool { return true; }
		public function can_use_premium_code(): bool { return true; }
		public function get_upgrade_url(): string { return 'https://checkout.freemius.example/upgrade'; }
		public function get_account_url(): string { return 'https://example.org/wp-admin/admin.php?page=archondigital-autoblog-account'; }
		public function _get_license(): object {
			$exp = $this->exp;
			return new class( $exp ) {
				public $plugin_id         = 49149;
				public $plan_id           = 86806;
				public $pricing_id        = 136458;
				public $quota             = 1;
				public $activated         = 1;
				public $activated_local   = 0;
				public $expiration;
				public $is_cancelled      = false;
				public $is_block_features = true;
				public $secret_key        = 'sk_live_freemius_9988AABB';
				public function __construct( string $exp ) { $this->expiration = $exp; }
				public function is_lifetime(): bool { return false; }
				public function is_expired(): bool { return false; }
				public function is_valid(): bool { return true; }
				public function is_active(): bool { return true; }
				public function is_features_enabled(): bool { return true; }
				public function is_unlimited(): bool { return false; }
				public function total_activations(): int { return 1; }
			};
		}
		public function get_site(): object {
			return (object) array(
				'id'             => 77,
				'plugin_id'      => 49149,
				'plan_id'        => 86806,
				'is_active'      => true,
				'is_uninstalled' => false,
			);
		}
	};
	$fs_adapter = new FreemiusLicenseProvider( $fs_sdk_double, array(), $clock_fn );
	$mgr_fs     = new LicenseManager( $repo, array( $fs_adapter ), null, $clock_fn, $test_secrets );
	$fs_act     = $mgr_fs->activate( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( $fs_act['ok'] === true && $fs_act['status'] === LicenseStatus::ACTIVE, 'Freemius Pro Annual SDK activation succeeds' );
	$stored_fs = get_option( LicenseRepository::OPTION_KEY, array() );
	$runner->assert_same( '****-AABB', (string) ( $stored_fs['key_hint'] ?? '' ), 'Freemius masks secret_key into ****-AABB hint' );
	$runner->assert( strpos( (string) wp_json_encode( $stored_fs ), 'sk_live_freemius_9988AABB' ) === false, 'Freemius raw secret_key never persisted locally' );

	$fs_lifetime = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'license_plan_id'    => '86806',
			'pricing_id'         => '136455',
			'quota'              => 5,
			'is_lifetime'        => true,
			'expiration'         => null,
		)
	);
	$runner->assert(
		$fs_lifetime['ok'] === true
			&& $fs_lifetime['plan'] === LicenseStatus::PLAN_PRO_LIFETIME
			&& $fs_lifetime['license_type'] === LicenseStatus::TYPE_LIFETIME
			&& ( $fs_lifetime['site_quota'] ?? 0 ) === 5,
		'Freemius Pro Lifetime (pricing_id 136455, quota 5) normalizes cleanly'
	);

	$fm_fs = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert( $fm_fs->is_premium() && $fm_fs->is_available( 'bulk_generation' ), 'Freemius Pro Annual unlocks implemented Premium features' );
	foreach ( array( 'image_retrieval', 'ai_image_generation', 'advanced_queue', 'adsense_optimization' ) as $unimpl ) {
		$runner->assert( ! $fm_fs->is_available( $unimpl ), "Freemius Pro still locks unimplemented feature '{$unimpl}'" );
	}

	// 2c. Freemius 30-day cardless trial succeeds without trial_started_at and validates UTC expiry.
	$fs_trial_ok = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86806',
			'trial_ends'              => $trial_end,
		)
	);
	$runner->assert(
		$fs_trial_ok['ok'] === true
			&& $fs_trial_ok['status'] === LicenseStatus::TRIAL_ACTIVE
			&& $fs_trial_ok['trial_started_at'] === null,
		'Freemius valid 30-day cardless trial normalizes cleanly without fabricating trial_started_at'
	);

	$fs_trial_missing_end = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'               => '49149',
			'is_registered'           => true,
			'is_registered_for_trial' => true,
			'is_trial'                => true,
			'is_free_plan'            => true,
			'can_use_premium'         => true,
			'trial_plan_id'           => '86806',
			'trial_ends'              => null,
		)
	);
	$runner->assert( ! $fs_trial_missing_end['ok'] && $fs_trial_missing_end['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Freemius trial without trial_ends fails closed' );

	// 2d. Freemius cancelled & expired fail closed.
	$fs_cancelled = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => true,
			'can_use_premium'    => true,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'license_plan_id'    => '86806',
			'pricing_id'         => '136458',
			'quota'              => 1,
			'is_cancelled'       => true,
			'expiration'         => $future_utc,
		)
	);
	$runner->assert( ! $fs_cancelled['ok'] && $fs_cancelled['error_code'] === LicenseStatus::ERROR_REVOKED_LICENSE, 'Cancelled Freemius license resolves to revoked_license' );

	$fs_expired = $fs_norm->normalize_sdk_snapshot(
		array(
			'plugin_id'          => '49149',
			'is_registered'      => true,
			'is_paying'          => false,
			'can_use_premium'    => false,
			'has_license_object' => true,
			'plan_id'            => '86806',
			'license_plan_id'    => '86806',
			'pricing_id'         => '136458',
			'quota'              => 1,
			'is_lifetime'        => false,
			'expiration'         => $past_utc,
		)
	);
	$runner->assert( ! $fs_expired['ok'] && $fs_expired['error_code'] === LicenseStatus::ERROR_EXPIRED_LICENSE, 'Expired Freemius license fails closed' );

	// --- 3. Deprecated WooCommerce LMFWC Contract & Isolation ----------------
	$wc_default = new WooCommerceLicenseProvider( array(), null, null, $clock_fn );
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, $wc_default->id(), 'Legacy WooCommerce adapter id is woocommerce' );
	$runner->assert( ! $wc_default->is_broker_configured(), 'Legacy WooCommerce adapter has no built-in broker or embedded consumer secrets' );
	$wc_unavail = $wc_default->activate( array( 'license_key' => 'WC-PRO-1111-2222' ) );
	$runner->assert( ! $wc_unavail['ok'] && $wc_unavail['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, 'Legacy WooCommerce activate without broker fails closed' );
	$wc_numeric_map = ( new WooCommerceLicenseProvider( array( '501' => LicenseStatus::PLAN_PRO_ANNUAL ), null, null, $clock_fn ) )->product_plan_map();
	$runner->assert( ( $wc_numeric_map['501'] ?? null ) === LicenseStatus::PLAN_PRO_ANNUAL, 'WooCommerce product_plan_map preserves numeric product IDs without reindexing' );

	$wc_src = (string) file_get_contents( ADAB_PLUGIN_DIR . 'includes/License/Providers/WooCommerceLicenseProvider.php' );
	$runner->assert(
		strpos( $wc_src, 'ck_' ) === false
			&& strpos( $wc_src, 'cs_' ) === false
			&& ! preg_match( '/\b(?:ck|cs)_[A-Za-z0-9]{8,}/', $wc_src ),
		'WooCommerceLicenseProvider contains zero embedded ck_/cs_ credentials'
	);

	// Legacy state in EntitlementResolver always resolves Free (requires re-claim).
	$legacy_wc_resolved = EntitlementResolver::for_testing(
		array(
			'provider'      => LicenseStatus::PROVIDER_WOOCOMMERCE,
			'status'        => LicenseStatus::ACTIVE,
			'license_type'  => LicenseStatus::TYPE_ANNUAL,
			'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
			'server_issued' => true,
			'expires_at'    => $future_utc,
			'site_hash'     => LicenseRepository::current_site_hash(),
		),
		$fixed_now
	)->resolve();
	$runner->assert(
		! $legacy_wc_resolved['is_premium'] && $legacy_wc_resolved['reason'] === 'legacy_woocommerce_requires_reclaim',
		'Legacy woocommerce state NEVER grants automatic Premium entitlement'
	);

	// Trial Tamper Immunity (local option tamper / forged trial duration).
	$forged_trial = EntitlementResolver::for_testing(
		array(
			'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'           => LicenseStatus::TRIAL_ACTIVE,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => LicenseStatus::PLAN_TRIAL_30D,
			'server_issued'    => false,
			'trial_started_at' => $trial_start,
			'expires_at'       => $trial_end,
			'site_hash'        => LicenseRepository::current_site_hash(),
		),
		$fixed_now,
		$kp['verifier']
	)->resolve();
	$runner->assert( ! $forged_trial['is_premium'] && $forged_trial['edition'] === 'free', 'Forged local trial (server_issued=false) fails closed to Free' );

	$forged_duration_trial = EntitlementResolver::for_testing(
		array(
			'provider'         => LicenseStatus::PROVIDER_FREEMIUS,
			'status'           => LicenseStatus::TRIAL_ACTIVE,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => LicenseStatus::PLAN_TRIAL_30D,
			'server_issued'    => true,
			'trial_started_at' => $trial_start,
			'verified_at'      => gmdate( 'Y-m-d H:i:s', $fixed_now - 60 ),
			'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + 31 * 86400 ),
			'site_hash'        => LicenseRepository::current_site_hash(),
		),
		$fixed_now
	)->resolve();
	$runner->assert( ! $forged_duration_trial['is_premium'], 'Forged 31-day trial fails closed to Free' );

	// --- 4. Bidirectional Atomic Provider Switching (Freemius <-> ArchonDigital) ---
	$ad_default = new ArchonDigitalLicenseProvider( null, $kp['verifier'], null, null, $clock_fn );
	$runner->assert_same( LicenseStatus::PROVIDER_ARCHONDIGITAL, $ad_default->id(), 'ArchonDigital adapter id is archondigital' );

	// 4a. Currently Freemius is active in $repo. Failed ArchonDigital switch preserves Freemius.
	$ad_net_fail_http = new HttpTransport(
		static function (): \WP_Error {
			return new \WP_Error( 'http_request_failed', 'License server unreachable' );
		}
	);
	$ad_net_fail = new ArchonDigitalLicenseProvider(
		$ad_net_fail_http,
		$kp['verifier'],
		'https://license.archondigital.id',
		array( 'license.archondigital.id' ),
		$clock_fn
	);
	$resolver_with_kp = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] );
	$mgr_switch_fail  = new LicenseManager( $repo, array( $fs_adapter, $ad_net_fail ), $resolver_with_kp, $clock_fn, $test_secrets );
	$switch_err_res   = $mgr_switch_fail->switch_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-ID-7788-LIVE' ) );
	$runner->assert( ! $switch_err_res['ok'] && $switch_err_res['error_code'] === LicenseStatus::ERROR_NETWORK, 'Failed target switch preserves network_error' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Failed switch preserves previous Freemius provider state' );

	// 4b. Previous provider deactivation failure aborts switch cleanly.
	$fs_fail_deact = new class( $fs_adapter ) implements LicenseProviderInterface {
		private $inner;
		public function __construct( FreemiusLicenseProvider $inner ) { $this->inner = $inner; }
		public function id(): string { return $this->inner->id(); }
		public function label(): string { return $this->inner->label(); }
		public function activate( array $payload ): array { return $this->inner->activate( $payload ); }
		public function validate( array $payload = array() ): array { return $this->inner->validate( $payload ); }
		public function get_status( array $payload = array() ): array { return $this->inner->get_status( $payload ); }
		public function deactivate( array $payload = array() ): array {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_UNKNOWN,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'expires_at'   => null,
				'error_code'   => LicenseStatus::ERROR_INVALID_RESPONSE,
				'message'      => 'Simulated previous provider deactivation rejection.',
			);
		}
	};
	$signed_ad_act_body = (string) wp_json_encode(
		LicenseTestHelper::signed_archondigital_response(
			array(
				'checkout_channel' => 'woocommerce',
				'activation_id'    => 'act_switch_881',
				'instance_token'   => 'inst_switch_secret_token_9911',
				'expires_at'       => $future_utc,
				'key_hint'         => '****-7788',
			),
			$kp['secret_bin'],
			$fixed_now
		)
	);
	$ad_deact_calls = 0;
	$ad_http_ok     = new HttpTransport(
		static function ( string $url ) use ( $signed_ad_act_body, &$ad_deact_calls ): array {
			if ( strpos( $url, ArchonDigitalLicenseProvider::ENDPOINT_DEACTIVATE ) !== false ) {
				$ad_deact_calls++;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => (string) wp_json_encode( array( 'ok' => true, 'deactivated' => true ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => $signed_ad_act_body,
			);
		}
	);
	$ad_provider_ok = new ArchonDigitalLicenseProvider(
		$ad_http_ok,
		$kp['verifier'],
		'https://license.archondigital.id',
		array( 'license.archondigital.id' ),
		$clock_fn
	);
	$mgr_abort_deact = new LicenseManager(
		$repo,
		array( $fs_fail_deact, $ad_provider_ok ),
		$resolver_with_kp,
		$clock_fn,
		$test_secrets
	);
	$abort_res = $mgr_abort_deact->switch_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-ID-7788-LIVE' ) );
	$runner->assert( ! $abort_res['ok'], 'Failed previous provider deactivation aborts provider switch' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Aborted switch leaves single Freemius provider intact (never dual active)' );

	// 4c. Freemius -> ArchonDigital success (disconnects Freemius locally, encrypts instance_token, stores zero raw secrets).
	$mgr_switch_ok = new LicenseManager( $repo, array( $fs_adapter, $ad_provider_ok ), $resolver_with_kp, $clock_fn, $test_secrets );
	$switch_ok_res = $mgr_switch_ok->switch_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-ID-7788-LIVE' ) );
	$runner->assert( $switch_ok_res['ok'] === true && ! empty( $switch_ok_res['entitlement']['is_premium'] ), 'Valid switch Freemius -> ArchonDigital succeeds with Ed25519 signature' );
	$after_switch_state = $repo->get();
	$runner->assert_same( LicenseStatus::PROVIDER_ARCHONDIGITAL, $after_switch_state['provider'], 'Stored provider switched cleanly to archondigital' );
	$runner->assert_same( 'woocommerce', $after_switch_state['checkout_channel'], 'Checkout channel recorded distinctly from provider ID' );
	$runner->assert( $repo->has_encrypted_instance_token(), 'Encrypted instance token stored after switch' );
	$runner->assert_same( 'inst_switch_secret_token_9911', (string) $repo->get_instance_token( null, $test_secrets ), 'Encrypted instance token decrypts accurately under master key' );
	$runner->assert(
		strpos( (string) wp_json_encode( $after_switch_state ), 'ADAB-ID-7788-LIVE' ) === false
			&& strpos( (string) wp_json_encode( $after_switch_state ), 'inst_switch_secret_token_9911' ) === false,
		'Persisted ArchonDigital license state omits raw key and plaintext instance token'
	);

	// 4d. Reverse switch: ArchonDigital -> Freemius (failure keeps AD intact, success deactivates AD once & clears encrypted token).
	$mgr_rev_fail = new LicenseManager( $repo, array( $fs_default, $ad_provider_ok ), $resolver_with_kp, $clock_fn, $test_secrets );
	$rev_fail_res = $mgr_rev_fail->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( ! $rev_fail_res['ok'], 'Reverse switch ArchonDigital -> unavailable Freemius fails closed' );
	$runner->assert_same( LicenseStatus::PROVIDER_ARCHONDIGITAL, $repo->get()['provider'], 'Failed reverse switch preserves active ArchonDigital license' );
	$runner->assert_same( 0, $ad_deact_calls, 'Failed reverse switch never deactivates ArchonDigital server slot' );

	$rev_ok_res = $mgr_switch_ok->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( $rev_ok_res['ok'] === true, 'Valid reverse switch ArchonDigital -> Freemius succeeds' );
	$runner->assert_same( 1, $ad_deact_calls, 'Successful reverse switch deactivated previous ArchonDigital activation once' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Stored provider switched back cleanly to freemius' );
	$runner->assert( ! $repo->has_encrypted_instance_token(), 'Reverse switch clears previous encrypted instance token' );

	// --- 5. UpdateGuard Channel Isolation & Build Marker Anti-Tamper ---------
	$plugin_basename = plugin_basename( ADAB_PLUGIN_FILE );
	$fake_transient  = (object) array(
		'response' => array(
			$plugin_basename => (object) array(
				'slug'    => 'archondigital-autoblog',
				'package' => 'https://downloads.wordpress.org/plugin/archondigital-autoblog.1.0.1.zip',
				'url'     => 'https://wordpress.org/plugins/archondigital-autoblog/',
			),
		),
	);

	// 5a. wp_org_free + tampered/unsigned 'provider' => 'archondigital' MUST NOT block wp.org.
	$tampered_ad_free = array(
		'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
		'status'        => LicenseStatus::ACTIVE,
		'license_type'  => LicenseStatus::TYPE_ANNUAL,
		'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
		'server_issued' => true,
		'expires_at'    => $future_utc,
		'site_hash'     => LicenseRepository::current_site_hash(),
	);
	$guard_tamper = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		$tampered_ad_free,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_WP_ORG_FREE,
		$fixed_now,
		$kp['verifier']
	);
	$runner->assert( isset( $guard_tamper->response[ $plugin_basename ] ), 'UpdateGuard does not trust tampered/unsigned local archondigital option on wp_org_free' );

	// 5b. wp_org_free + Ed25519-verified active ArchonDigital Pro license blocks wp.org auto-overwrite.
	$verified_ad_state = LicenseTestHelper::signed_archondigital_state(
		array(
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
			'expires_at'   => $future_utc,
		),
		$kp['secret_bin'],
		$fixed_now
	);
	$guard_ad = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		$verified_ad_state,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_WP_ORG_FREE,
		$fixed_now,
		$kp['verifier']
	);
	$runner->assert( ! isset( $guard_ad->response[ $plugin_basename ] ), 'UpdateGuard strips wordpress.org update package on Ed25519-verified ArchonDigital Pro license' );

	// 5c. Build markers `indonesia_pro` and `global_pro` block wp.org even if local option is free/deleted.
	$guard_id_marker = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		LicenseRepository::default_state(),
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_INDONESIA_PRO,
		$fixed_now
	);
	$runner->assert( ! isset( $guard_id_marker->response[ $plugin_basename ] ), 'UpdateGuard indonesia_pro build marker blocks wordpress.org even on free local state' );

	$guard_global_marker = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		LicenseRepository::default_state(),
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_GLOBAL_PRO,
		$fixed_now
	);
	$runner->assert( ! isset( $guard_global_marker->response[ $plugin_basename ] ), 'UpdateGuard global_pro build marker blocks wordpress.org updates' );

	// 5d. Custom/private update URLs are preserved.
	$fake_transient_custom = (object) array(
		'response' => array(
			$plugin_basename => (object) array(
				'slug'    => 'archondigital-autoblog',
				'package' => 'https://updates.example.com/adab.zip',
			),
		),
	);
	$guard_custom = UpdateGuard::filter_update_transient(
		$fake_transient_custom,
		$verified_ad_state,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_INDONESIA_PRO,
		$fixed_now,
		$kp['verifier']
	);
	$runner->assert( isset( $guard_custom->response[ $plugin_basename ] ), 'UpdateGuard preserves non-wordpress.org private package entries' );

	// --- 6. Deactivate Reverts to Deactivated / Free With Zero Lingering Privileges ---
	$deact_fs = $mgr_switch_ok->deactivate();
	$runner->assert( $deact_fs['ok'] === true && $deact_fs['status'] === LicenseStatus::DEACTIVATED, 'Deactivate transitions cleanly to deactivated status' );
	$fm_after_deact = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert( ! $fm_after_deact->is_premium() && ! $fm_after_deact->is_available( 'bulk_generation' ), 'After deactivation ZERO Premium features remain enabled' );
	foreach ( array( 'basic_dashboard', 'article_generation', 'basic_seo_analysis', 'readability_analysis', 'content_quality_score', 'seo_metadata_integration' ) as $free_feat ) {
		$runner->assert( $fm_after_deact->is_available( $free_feat ), "Free feature '{$free_feat}' remains enabled after deactivation" );
	}

	// --- 7. Logger Redacts Dual-Channel Secrets & Zero Log Key Leaks ---------
	$scrub_wc = Logger::scrub(
		array(
			'consumer_key'    => 'ck_123456',
			'consumer_secret' => 'cs_abcdef',
			'public_key'      => 'pk_999999',
			'instance_token'  => 'inst_secret_123',
			'license_key'     => 'ADAB-ID-7788-LIVE',
			'safe'            => 'ok',
		)
	);
	$runner->assert_same( '[redacted]', $scrub_wc['consumer_key'], 'Logger scrubs consumer_key' );
	$runner->assert_same( '[redacted]', $scrub_wc['consumer_secret'], 'Logger scrubs consumer_secret' );
	$runner->assert_same( '[redacted]', $scrub_wc['public_key'], 'Logger scrubs public_key' );
	$runner->assert_same( '[redacted]', $scrub_wc['instance_token'], 'Logger scrubs instance_token' );
	$runner->assert_same( '[redacted]', $scrub_wc['license_key'], 'Logger scrubs license_key' );
	$runner->assert_same( 'ok', $scrub_wc['safe'], 'Logger preserves safe field' );

	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, 'ADAB-ID-7788-LIVE' ) === false
			&& strpos( $logs_json, 'sk_live_freemius_9988AABB' ) === false
			&& strpos( $logs_json, 'inst_switch_secret_token_9911' ) === false,
		'Captured logs contain zero raw license keys, Freemius secret keys, or instance tokens'
	);

	// --- 8. LicensePage Rendering & Admin Security Probes --------------------
	$render_ref = new \ReflectionMethod( LicensePage::class, 'render' );
	$runner->assert_same( 0, $render_ref->getNumberOfParameters(), 'LicensePage::render() declares 0 parameters so WordPress empty-string callback args never throw TypeError' );

	wp_set_current_user( 0 );
	ob_start();
	LicensePage::render();
	$lic_anon = ob_get_clean();
	$runner->assert( strpos( $lic_anon, 'do not have permission' ) !== false, 'LicensePage denies anonymous user' );

	// Exact WordPress WP_Hook simulation: do_action invokes callback with '' as Argument #1.
	$wp_hook_tag = 'adab_test_autoblog_page_' . Admin::LICENSE_SLUG;
	add_action( $wp_hook_tag, array( LicensePage::class, 'render' ) );
	try {
		ob_start();
		do_action( $wp_hook_tag );
		$lic_hook_anon = ob_get_clean();
		$runner->assert( strpos( $lic_hook_anon, 'do not have permission' ) !== false, 'WordPress hook callback with empty-string arg denies unauthorized user without TypeError' );

		$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
		if ( $admins ) {
			wp_set_current_user( $admins[0]->ID );

			// Production callback rendering with unconfigured providers & Free state (must not fatal or grant Premium).
			$repo->clear( true );
			ob_start();
			do_action( $wp_hook_tag );
			$lic_prod_unconfigured = ob_get_clean();
			$runner->assert(
				strpos( $lic_prod_unconfigured, 'License &amp; Edition' ) !== false
					&& strpos( $lic_prod_unconfigured, 'FREE' ) !== false
					&& ! ( new FeatureManager() )->is_premium(),
				'Production callback renders LicensePage cleanly via WordPress hook when providers are unconfigured and stays fail-closed Free'
			);
		}
	} finally {
		remove_action( $wp_hook_tag, array( LicensePage::class, 'render' ) );
	}

	if ( ! empty( $admins ) ) {
		wp_set_current_user( $admins[0]->ID );

		$trial_state = LicenseTestHelper::signed_archondigital_state(
			array(
				'checkout_channel' => 'fluentcart',
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'plan'             => LicenseStatus::PLAN_TRIAL_30D,
				'trial_started_at' => $trial_start,
				'issued_at'        => $trial_start,
				'expires_at'       => $trial_end,
				'key_hint'         => '****-7788',
			),
			$kp['secret_bin'],
			$fixed_now
		);
		$repo->save( $trial_state );
		$repo->save_instance_token( 'inst_page_secret_9900', 'act_test_001', LicenseRepository::current_site_hash(), $test_secrets );

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fs_adapter, $ad_default, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
		} finally {
			$lic_html = (string) ob_get_clean();
		}

		ob_start();
		try {
			LicensePage::render_with_dependencies( $fs_adapter, $ad_default, $fixed_now, $test_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_INDONESIA_PRO );
		} finally {
			$lic_id_html = (string) ob_get_clean();
		}

		$runner->assert( strpos( $lic_html, 'License &amp; Edition' ) !== false, 'LicensePage renders heading for authorized admin' );
		$runner->assert(
			strpos( $lic_html, 'value="freemius"' ) !== false
				&& strpos( $lic_html, 'value="archondigital"' ) === false
				&& strpos( $lic_id_html, 'value="archondigital"' ) !== false
				&& strpos( $lic_id_html, 'value="freemius"' ) === false,
			'LicensePage strictly isolates Global Pro (freemius only) and Indonesia Pro (archondigital only) UI sections'
		);
		$runner->assert(
			strpos( $lic_html, 'value="woocommerce"' ) === false
				&& strpos( $lic_html, 'value="fluentcart"' ) === false
				&& strpos( $lic_id_html, 'value="woocommerce"' ) === false
				&& strpos( $lic_id_html, 'value="fluentcart"' ) === false,
			'LicensePage never exposes woocommerce or fluentcart as client providers'
		);
		$runner->assert( strpos( $lic_html, 'License Type' ) !== false && strpos( $lic_html, '<code>trial</code>' ) !== false, 'LicensePage renders License Type field' );
		$runner->assert( strpos( $lic_html, 'Remaining Trial' ) !== false && strpos( $lic_html, '29 days' ) !== false, 'LicensePage renders verified UTC Remaining Trial duration' );
		$runner->assert( strpos( $lic_html, 'https://checkout.freemius.example/upgrade' ) !== false && strpos( $lic_html, 'admin.php?page=archondigital-autoblog-account' ) !== false, 'LicensePage renders escaped Freemius upgrade and account links' );
		$runner->assert( strpos( $lic_html, '****-7788' ) !== false, 'LicensePage renders masked key_hint' );
		$runner->assert(
			strpos( $lic_html, 'type="password"' ) === false && strpos( $lic_id_html, 'type="password"' ) !== false && strpos( $lic_id_html, 'value=""' ) !== false,
			'LicensePage removes password input from Global Pro and keeps Indonesia Pro password input empty'
		);
		$runner->assert( strpos( $lic_html, 'ADAB-ID-7788-LIVE' ) === false && strpos( $lic_html, 'inst_page_secret_9900' ) === false, 'LicensePage never echoes raw key or encrypted instance token' );
		$runner->assert( strpos( $lic_html, 'Active' ) !== false, 'LicensePage shows Background Validation Active when ADAB_MASTER_KEY + encrypted token present' );

		// Honest missing ADAB_MASTER_KEY state: Background Validation reports Inactive + warning banner.
		$no_key_secrets = new SecretManager( '' );
		ob_start();
		LicensePage::render_with_dependencies( $fs_adapter, $ad_default, $fixed_now, $no_key_secrets, $kp['verifier'], null, null, UpdateGuard::CHANNEL_GLOBAL_PRO );
		$lic_no_key_html = ob_get_clean();
		$runner->assert(
			strpos( $lic_no_key_html, 'Secure Key Storage Unavailable:' ) !== false
				&& strpos( $lic_no_key_html, 'ADAB_MASTER_KEY' ) !== false
				&& strpos( $lic_no_key_html, 'Inactive' ) !== false,
			'LicensePage honestly warns when ADAB_MASTER_KEY is unavailable and reports Background Validation Inactive'
		);

		wp_dequeue_style( 'adab-admin' );
		wp_deregister_style( 'adab-admin' );
		Admin::enqueue_assets( 'autoblog_page_' . Admin::LICENSE_SLUG );
		$runner->assert( wp_style_is( 'adab-admin', 'enqueued' ), 'admin.css enqueued on License screen' );
	}

	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	$single_init_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-single-init 2>&1' );
	$runner->assert(
		strpos( $single_init_out, 'FREEMIUS_SINGLE_INIT_OK=1' ) !== false,
		'freemius-single-init probe verifies fs_dynamic_init() executes at most once'
	);

	foreach ( array( 'license-activate-cap-denied', 'license-deactivate-cap-denied', 'license-refresh-cap-denied', 'license-activate-editor-denied' ) as $cap_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $cap_probe ) . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$cap_probe} denies access with HTTP 403"
		);
	}
	foreach ( array( 'license-activate-nonce-invalid', 'license-deactivate-nonce-invalid', 'license-refresh-nonce-invalid' ) as $nonce_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $nonce_probe ) . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$nonce_probe} rejects invalid nonce cleanly"
		);
	}

	// --- 9. Stage 1–9.10 Non-Regression & Autoload=false Checks -------------
	$runner->assert_same( 8, MigrationManager::TARGET_VERSION, 'MigrationManager::TARGET_VERSION is 8 (Stage 9.10 Prompt Studio schema)' );
	$runner->assert_same( 14, count( Database::TABLES ), 'Database::TABLES contains 14 tables' );
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) ) {
		$autoload_val = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", LicenseRepository::OPTION_KEY ) );
		$runner->assert( in_array( $autoload_val, array( 'no', 'off', false, '0', 0 ), true ), 'adab_license_state option uses autoload=false' );
		$inst_autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", LicenseRepository::INSTANCE_OPTION_KEY ) );
		$runner->assert( in_array( $inst_autoload, array( 'no', 'off', false, '0', 0 ), true ), 'adab_license_instance option uses autoload=false' );
	}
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
