<?php
/**
 * Stage 8B Dual-Channel License Integration Test Suite (Comprehensive Coverage):
 * - LicenseManager::create_default() registers `freemius` and `woocommerce` only, plus legacy migration.
 * - Freemius (Global) adapter normalization, explicit plan allowlist, lifetime/annual/trial,
 *   fail-closed missing SDK, single-initialization probe, zero secret_key storage.
 * - WooCommerce + License Manager (`lmfwc/v2`) adapter normalization, explicit productId allowlist,
 *   fail-closed missing broker, local/client-clock trial rejection, status 1..5 / HTTP / JSON errors,
 *   zero consumer_key/consumer_secret credentials.
 * - Trial tampering immunity (server_issued boolean/duration/clock checks).
 * - Free (6 features) vs Premium (9 implemented enabled, 4 unimplemented strictly locked).
 * - Atomic LicenseManager::switch_provider() bidirectional (Freemius <-> WooCommerce), abort on failure.
 * - UpdateGuard build-marker isolation (`wp_org_free`, `global_pro`, `indonesia_pro`) & local option tamper immunity.
 * - Logger scrubbing & zero raw key leakage across activation/switching/logs.
 * - LicensePage rendering (License Type, Remaining Trial, Freemius URLs, masked key_hint, empty input) & capability/nonce probes.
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
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\WooCommerceLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderException;

$runner->suite( '18 Stage 8B Dual-Channel License Integration' );

$fixed_now   = 1780000000;
$clock_fn    = static function () use ( $fixed_now ): int {
	return $fixed_now;
};
$trial_start = gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 );
$trial_end   = gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS );
$future_utc  = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 120 );
$past_utc    = gmdate( 'Y-m-d H:i:s', $fixed_now - 120 );

$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$captured_logs = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ) {
		$captured_logs[] = $entry;
	}
);

try {
	delete_option( LicenseRepository::OPTION_KEY );

	// --- 0. Factory Registration & Legacy Migration -------------------------
	$default_mgr = LicenseManager::create_default( $repo );
	$providers   = $default_mgr->providers();
	$runner->assert( isset( $providers[ LicenseStatus::PROVIDER_FREEMIUS ] ), 'create_default() registers freemius adapter' );
	$runner->assert( isset( $providers[ LicenseStatus::PROVIDER_WOOCOMMERCE ] ), 'create_default() registers woocommerce adapter' );
	$runner->assert_same( 2, count( $providers ), 'create_default() registers exactly two active channels' );
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, LicenseStatus::migrate_legacy_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL ), 'Legacy archondigital migrates cleanly to woocommerce' );

	// --- 1. Freemius Default Fails Closed Without Bundled SDK / Credentials ---
	$fs_default = new FreemiusLicenseProvider( null, array(), $clock_fn );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $fs_default->id(), 'Freemius adapter id is freemius' );
	$runner->assert( ! $fs_default->is_ready(), 'Freemius adapter reports not ready without configured SDK/credentials' );
	$fs_unavail = $fs_default->activate( array() );
	$runner->assert( ! $fs_unavail['ok'] && $fs_unavail['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, 'Freemius without SDK fails closed with provider_unavailable' );

	// --- 2. Freemius SDK Normalization & Explicit Plan Allowlist --------------
	$fs_plan_map = array(
		'1001' => LicenseStatus::PLAN_PRO_ANNUAL,
		'1002' => LicenseStatus::PLAN_PRO_LIFETIME,
		'1003' => LicenseStatus::PLAN_TRIAL_30D,
	);
	$fs_norm = new FreemiusLicenseProvider( null, $fs_plan_map, $clock_fn );

	// 2a. Unmapped Freemius plan ID rejected fail-closed.
	$unmapped_fs = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered'      => true,
			'is_paying'          => true,
			'has_license_object' => true,
			'plan_id'            => '9999',
			'expiration'         => $future_utc,
		)
	);
	$runner->assert( ! $unmapped_fs['ok'] && $unmapped_fs['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Freemius unmapped plan ID fails closed' );

	// 2b. Freemius Pro Annual & Lifetime normalization + zero secret_key leakage.
	$fs_sdk_double = new class( $future_utc ) {
		public $deactivated = 0;
		private $exp;
		public function __construct( string $exp ) { $this->exp = $exp; }
		public function is_registered(): bool { return true; }
		public function is_paying(): bool { return true; }
		public function is_trial(): bool { return false; }
		public function can_use_premium_code(): bool { return true; }
		public function is_plan( string $plan ): bool { return $plan === '1001'; }
		public function get_upgrade_url(): string { return 'https://checkout.freemius.example/upgrade'; }
		public function get_account_url(): string { return 'https://example.org/wp-admin/admin.php?page=archondigital-autoblog-account'; }
		public function _get_license(): object {
			return (object) array(
				'plan_id'     => 1001,
				'expiration'  => $this->exp,
				'is_lifetime' => false,
				'secret_key'  => 'sk_live_freemius_9988AABB',
			);
		}
		public function _get_site(): object { return (object) array( 'id' => 77 ); }
		public function deactivate_license() { $this->deactivated++; return true; }
	};
	$fs_adapter = new FreemiusLicenseProvider( $fs_sdk_double, $fs_plan_map, $clock_fn );
	$mgr_fs     = new LicenseManager( $repo, array( $fs_adapter ), null, $clock_fn );
	$fs_act     = $mgr_fs->activate( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( $fs_act['ok'] === true && $fs_act['status'] === LicenseStatus::ACTIVE, 'Freemius Pro Annual SDK activation succeeds' );
	$stored_fs = get_option( LicenseRepository::OPTION_KEY, array() );
	$runner->assert_same( '****-AABB', (string) ( $stored_fs['key_hint'] ?? '' ), 'Freemius masks secret_key into ****-AABB hint' );
	$runner->assert( strpos( (string) wp_json_encode( $stored_fs ), 'sk_live_freemius_9988AABB' ) === false, 'Freemius raw secret_key never persisted locally' );

	$fs_lifetime = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered'      => true,
			'is_paying'          => true,
			'has_license_object' => true,
			'plan_id'            => '1002',
			'is_lifetime'        => true,
			'expiration'         => null,
		)
	);
	$runner->assert( $fs_lifetime['ok'] === true && $fs_lifetime['plan'] === LicenseStatus::PLAN_PRO_LIFETIME && $fs_lifetime['license_type'] === LicenseStatus::TYPE_LIFETIME, 'Freemius Pro Lifetime normalizes cleanly' );

	$fm_fs = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn ) );
	$runner->assert( $fm_fs->is_premium() && $fm_fs->is_available( 'bulk_generation' ), 'Freemius Pro Annual unlocks implemented Premium features' );
	foreach ( array( 'image_retrieval', 'ai_image_generation', 'advanced_queue', 'adsense_optimization' ) as $unimpl ) {
		$runner->assert( ! $fm_fs->is_available( $unimpl ), "Freemius Pro still locks unimplemented feature '{$unimpl}'" );
	}

	// 2c. Freemius Trial requires strict server_issued + exact 2592000s window.
	$fs_trial_ok = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered'    => true,
			'is_trial'         => true,
			'plan_id'          => '1003',
			'trial_started_at' => $trial_start,
			'trial_ends'       => $trial_end,
		)
	);
	$runner->assert( $fs_trial_ok['ok'] === true && $fs_trial_ok['status'] === LicenseStatus::TRIAL_ACTIVE, 'Freemius valid 30-day trial normalizes cleanly' );

	$fs_trial_missing_start = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered' => true,
			'is_trial'      => true,
			'plan_id'       => '1003',
			'trial_ends'    => $trial_end,
		)
	);
	$runner->assert( ! $fs_trial_missing_start['ok'] && $fs_trial_missing_start['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Freemius trial without trial_started_at fails closed' );

	// 2d. Freemius cancelled & expired fail closed.
	$fs_cancelled = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered'      => true,
			'is_paying'          => true,
			'has_license_object' => true,
			'plan_id'            => '1001',
			'is_cancelled'       => true,
			'expiration'         => $future_utc,
		)
	);
	$runner->assert( ! $fs_cancelled['ok'] && $fs_cancelled['error_code'] === LicenseStatus::ERROR_REVOKED_LICENSE, 'Cancelled Freemius license resolves to revoked_license' );

	$fs_expired = $fs_norm->normalize_sdk_snapshot(
		array(
			'is_registered'      => true,
			'is_paying'          => true,
			'has_license_object' => true,
			'plan_id'            => '1001',
			'is_lifetime'        => false,
			'expiration'         => $past_utc,
		)
	);
	$runner->assert( ! $fs_expired['ok'] && $fs_expired['error_code'] === LicenseStatus::ERROR_EXPIRED_LICENSE, 'Expired Freemius license fails closed' );

	// --- 3. WooCommerce License Manager Default Fail-Closed & lmfwc/v2 Contract ---
	$wc_default = new WooCommerceLicenseProvider( array(), null, null, $clock_fn );
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, $wc_default->id(), 'WooCommerce adapter id is woocommerce' );
	$runner->assert( ! $wc_default->is_broker_configured(), 'WooCommerce adapter has no built-in broker or embedded consumer secrets' );
	$wc_unavail = $wc_default->activate( array( 'license_key' => 'WC-PRO-1111-2222' ) );
	$runner->assert( ! $wc_unavail['ok'] && $wc_unavail['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, 'WooCommerce activate without broker fails closed' );
	$wc_trial_blocked = $wc_default->activate( array( 'action' => 'trial', 'license_type' => LicenseStatus::TYPE_TRIAL ) );
	$runner->assert( ! $wc_trial_blocked['ok'] && $wc_trial_blocked['error_code'] === LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE, 'Indonesia client-side trial blocked fail-closed without server authority' );

	// Ensure no WooCommerce consumer keys or secrets appear in provider source.
	$wc_src = (string) file_get_contents( ADAB_PLUGIN_DIR . 'includes/License/Providers/WooCommerceLicenseProvider.php' );
	$runner->assert(
		strpos( $wc_src, 'ck_' ) === false
			&& strpos( $wc_src, 'cs_' ) === false
			&& ! preg_match( '/\b(?:ck|cs)_[A-Za-z0-9]{8,}/', $wc_src ),
		'WooCommerceLicenseProvider contains zero embedded ck_/cs_ credentials'
	);

	// 3b. lmfwc/v2 JSON normalization assertions (annual + lifetime + errors).
	$wc_product_map = array(
		'501' => LicenseStatus::PLAN_PRO_ANNUAL,
		'502' => LicenseStatus::PLAN_PRO_LIFETIME,
		'503' => LicenseStatus::PLAN_TRIAL_30D,
	);
	$wc_norm = new WooCommerceLicenseProvider( $wc_product_map, null, null, $clock_fn );

	$lmfwc_annual_body = (string) wp_json_encode(
		array(
			'success' => true,
			'data'    => array(
				'id'              => 42,
				'orderId'         => 9901,
				'productId'       => 501,
				'licenseKey'      => 'IDWC-LIVE-KEY-7788',
				'expiresAt'       => $future_utc,
				'status'          => WooCommerceLicenseProvider::LMFWC_STATUS_ACTIVE,
				'timesActivated'  => 1,
				'activationData'  => array(
					array(
						'token'          => 'secret_lmfwc_activation_token_xyz',
						'deactivated_at' => null,
					),
				),
			),
		)
	);
	$wc_annual = $wc_norm->normalize_lmfwc_response( 200, $lmfwc_annual_body, 'IDWC-LIVE-KEY-7788', 'activate' );
	$runner->assert( $wc_annual['ok'] === true && $wc_annual['status'] === LicenseStatus::ACTIVE && $wc_annual['plan'] === LicenseStatus::PLAN_PRO_ANNUAL, 'lmfwc/v2 status 3 active maps cleanly to pro_annual' );
	$runner->assert_same( '****-7788', (string) ( $wc_annual['key_hint'] ?? '' ), 'lmfwc/v2 normalizer outputs masked tail hint only' );

	$wc_lifetime = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 502, 'status' => 3, 'expiresAt' => null, 'timesActivated' => 1 ) ) ),
		'IDWC-LIFE-KEY-4455',
		'activate'
	);
	$runner->assert( $wc_lifetime['ok'] === true && $wc_lifetime['plan'] === LicenseStatus::PLAN_PRO_LIFETIME && $wc_lifetime['license_type'] === LicenseStatus::TYPE_LIFETIME, 'lmfwc/v2 status 3 lifetime with null expiresAt normalizes cleanly' );

	$wc_disabled = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 501, 'status' => 5, 'expiresAt' => $future_utc ) ) )
	);
	$runner->assert( ! $wc_disabled['ok'] && $wc_disabled['error_code'] === LicenseStatus::ERROR_REVOKED_LICENSE, 'lmfwc/v2 status 5 (DISABLED) maps to revoked_license' );

	$wc_inactive = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 501, 'status' => 4, 'expiresAt' => $future_utc ) ) )
	);
	$runner->assert( ! $wc_inactive['ok'] && $wc_inactive['error_code'] === LicenseStatus::ERROR_SUSPENDED_LICENSE, 'lmfwc/v2 status 4 (INACTIVE) maps to suspended_license' );

	$wc_unmapped_prod = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 99999, 'status' => 3, 'expiresAt' => $future_utc ) ) )
	);
	$runner->assert( ! $wc_unmapped_prod['ok'] && $wc_unmapped_prod['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'lmfwc/v2 unmapped WC productId fails closed' );

	$wc_expired = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 501, 'status' => 3, 'expiresAt' => $past_utc ) ) )
	);
	$runner->assert( ! $wc_expired['ok'] && $wc_expired['error_code'] === LicenseStatus::ERROR_EXPIRED_LICENSE, 'lmfwc/v2 expired expiresAt fails closed' );

	$wc_zero_act = $wc_norm->normalize_lmfwc_response(
		200,
		(string) wp_json_encode( array( 'success' => true, 'data' => array( 'productId' => 501, 'status' => 3, 'timesActivated' => 0, 'expiresAt' => $future_utc ) ) ),
		'',
		'validate'
	);
	$runner->assert( ! $wc_zero_act['ok'] && $wc_zero_act['error_code'] === LicenseStatus::ERROR_INVALID_LICENSE, 'lmfwc/v2 validate with 0 active activations fails closed' );

	$wc_404 = $wc_norm->normalize_lmfwc_response( 404, '{"code":"lmfwc_rest_data_error"}' );
	$runner->assert( ! $wc_404['ok'] && $wc_404['error_code'] === LicenseStatus::ERROR_INVALID_LICENSE, 'lmfwc/v2 HTTP 404 maps to invalid_license' );

	$wc_401 = $wc_norm->normalize_lmfwc_response( 401, '{}' );
	$runner->assert( ! $wc_401['ok'] && $wc_401['error_code'] === LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, 'lmfwc/v2 HTTP 401 maps to provider_unavailable' );

	$wc_bad_json = $wc_norm->normalize_lmfwc_response( 200, '{not-json' );
	$runner->assert( ! $wc_bad_json['ok'] && $wc_bad_json['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'lmfwc/v2 malformed JSON fails closed' );

	// 3c. Trial Tamper Immunity (local option tamper / forged trial duration).
	$forged_trial = EntitlementResolver::for_testing(
		array(
			'provider'         => LicenseStatus::PROVIDER_WOOCOMMERCE,
			'status'           => LicenseStatus::TRIAL_ACTIVE,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => LicenseStatus::PLAN_TRIAL_30D,
			'server_issued'    => false,
			'trial_started_at' => $trial_start,
			'expires_at'       => $trial_end,
		),
		$fixed_now
	)->resolve();
	$runner->assert( ! $forged_trial['is_premium'] && $forged_trial['edition'] === 'free', 'Forged local trial (server_issued=false) fails closed to Free' );

	$forged_duration_trial = EntitlementResolver::for_testing(
		array(
			'provider'         => LicenseStatus::PROVIDER_WOOCOMMERCE,
			'status'           => LicenseStatus::TRIAL_ACTIVE,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => LicenseStatus::PLAN_TRIAL_30D,
			'server_issued'    => true,
			'trial_started_at' => $trial_start,
			'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + 31 * 86400 ),
		),
		$fixed_now
	)->resolve();
	$runner->assert( ! $forged_duration_trial['is_premium'], 'Forged 31-day trial fails closed to Free' );

	// --- 4. Bidirectional Atomic Provider Switching & Failure Preservation ---
	// 4a. Currently Freemius is active in $repo. Failed WooCommerce switch preserves Freemius.
	$wc_net_fail = new WooCommerceLicenseProvider(
		$wc_product_map,
		static function () {
			throw new ProviderException( 'network_error', 'Broker timeout' );
		},
		new HttpTransport(),
		$clock_fn
	);
	$mgr_switch_fail = new LicenseManager( $repo, array( $fs_adapter, $wc_net_fail ), null, $clock_fn );
	$switch_err_res  = $mgr_switch_fail->switch_provider( LicenseStatus::PROVIDER_WOOCOMMERCE, array( 'license_key' => 'IDWC-LIVE-KEY-7788' ) );
	$runner->assert( ! $switch_err_res['ok'] && $switch_err_res['error_code'] === LicenseStatus::ERROR_NETWORK, 'Failed target switch preserves network_error' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Failed switch preserves previous Freemius provider state' );
	$runner->assert_same( 0, $fs_sdk_double->deactivated, 'Failed target verification NEVER deactivates previous provider' );

	// 4b. Previous provider deactivation failure aborts switch cleanly.
	$fs_fail_deact = new class( $future_utc ) {
		private $exp;
		public function __construct( string $exp ) { $this->exp = $exp; }
		public function is_registered(): bool { return true; }
		public function is_paying(): bool { return true; }
		public function _get_license(): object {
			return (object) array( 'plan_id' => 1001, 'expiration' => $this->exp, 'is_lifetime' => false );
		}
		public function deactivate_license() { return false; }
	};
	$wc_deact_calls = 0;
	$wc_broker_ok   = new WooCommerceLicenseProvider(
		$wc_product_map,
		static function ( string $op ) use ( $lmfwc_annual_body, &$wc_deact_calls ): array {
			if ( $op === 'deactivate' ) {
				$wc_deact_calls++;
				return array( 'status' => 200, 'body' => (string) wp_json_encode( array( 'success' => true, 'data' => array() ) ) );
			}
			return array( 'status' => 200, 'body' => $lmfwc_annual_body );
		},
		new HttpTransport(),
		$clock_fn
	);
	$mgr_abort_deact = new LicenseManager(
		$repo,
		array( new FreemiusLicenseProvider( $fs_fail_deact, $fs_plan_map, $clock_fn ), $wc_broker_ok ),
		null,
		$clock_fn
	);
	$abort_res = $mgr_abort_deact->switch_provider( LicenseStatus::PROVIDER_WOOCOMMERCE, array( 'license_key' => 'IDWC-LIVE-KEY-7788' ) );
	$runner->assert( ! $abort_res['ok'], 'Failed previous provider deactivation aborts provider switch' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Aborted switch leaves single Freemius provider intact (never dual active)' );

	// 4c. Freemius -> WooCommerce success.
	$mgr_switch_ok = new LicenseManager( $repo, array( $fs_adapter, $wc_broker_ok ), null, $clock_fn );
	$switch_ok_res = $mgr_switch_ok->switch_provider( LicenseStatus::PROVIDER_WOOCOMMERCE, array( 'license_key' => 'IDWC-LIVE-KEY-7788' ) );
	$runner->assert( $switch_ok_res['ok'] === true, 'Valid switch Freemius -> WooCommerce succeeds' );
	$runner->assert_same( 1, $fs_sdk_double->deactivated, 'Successful switch deactivated previous Freemius provider once' );
	$after_switch_state = $repo->get();
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, $after_switch_state['provider'], 'Stored provider switched cleanly to woocommerce' );
	$runner->assert(
		strpos( (string) wp_json_encode( $after_switch_state ), 'IDWC-LIVE-KEY-7788' ) === false
			&& strpos( (string) wp_json_encode( $after_switch_state ), 'secret_lmfwc_activation_token_xyz' ) === false,
		'Persisted WooCommerce license state omits raw key and activation token'
	);

	// 4d. Reverse switch: WooCommerce -> Freemius (failure keeps WC intact, success deactivates WC once).
	$mgr_rev_fail = new LicenseManager( $repo, array( $fs_default, $wc_broker_ok ), null, $clock_fn );
	$rev_fail_res = $mgr_rev_fail->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( ! $rev_fail_res['ok'], 'Reverse switch WooCommerce -> unavailable Freemius fails closed' );
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, $repo->get()['provider'], 'Failed reverse switch preserves active WooCommerce license' );
	$runner->assert_same( 0, $wc_deact_calls, 'Failed reverse switch never deactivates WooCommerce' );

	$rev_ok_res = $mgr_switch_ok->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
	$runner->assert( $rev_ok_res['ok'] === true, 'Valid reverse switch WooCommerce -> Freemius succeeds' );
	$runner->assert_same( 1, $wc_deact_calls, 'Successful reverse switch deactivated previous WooCommerce broker once' );
	$runner->assert_same( LicenseStatus::PROVIDER_FREEMIUS, $repo->get()['provider'], 'Stored provider switched back cleanly to freemius' );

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

	// 5a. wp_org_free + tampered local 'provider' => 'woocommerce' with free/unverified status MUST NOT block wp.org.
	$tampered_wc_free = array(
		'provider' => LicenseStatus::PROVIDER_WOOCOMMERCE,
		'status'   => LicenseStatus::FREE,
	);
	$guard_tamper = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		$tampered_wc_free,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_WP_ORG_FREE,
		$fixed_now
	);
	$runner->assert( isset( $guard_tamper->response[ $plugin_basename ] ), 'UpdateGuard does not trust tampered unverified local woocommerce option on wp_org_free' );

	// 5b. wp_org_free + verified active WooCommerce Pro license blocks wp.org auto-overwrite.
	$verified_wc_state = array(
		'provider'      => LicenseStatus::PROVIDER_WOOCOMMERCE,
		'status'        => LicenseStatus::ACTIVE,
		'license_type'  => LicenseStatus::TYPE_ANNUAL,
		'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
		'server_issued' => true,
		'expires_at'    => $future_utc,
	);
	$guard_wc = UpdateGuard::filter_update_transient(
		(object) array( 'response' => $fake_transient->response ),
		$verified_wc_state,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_WP_ORG_FREE,
		$fixed_now
	);
	$runner->assert( ! isset( $guard_wc->response[ $plugin_basename ] ), 'UpdateGuard strips wordpress.org update package on verified WooCommerce Pro license' );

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
		$verified_wc_state,
		ADAB_PLUGIN_FILE,
		UpdateGuard::CHANNEL_INDONESIA_PRO,
		$fixed_now
	);
	$runner->assert( isset( $guard_custom->response[ $plugin_basename ] ), 'UpdateGuard preserves non-wordpress.org private package entries' );

	// --- 6. Deactivate Reverts to Free With Zero Lingering Privileges ---------
	$deact_fs = $mgr_switch_ok->deactivate();
	$runner->assert( $deact_fs['ok'] === true && $deact_fs['status'] === LicenseStatus::FREE, 'Deactivate reverts cleanly to free' );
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
			'license_key'     => 'IDWC-LIVE-KEY-7788',
			'safe'            => 'ok',
		)
	);
	$runner->assert_same( '[redacted]', $scrub_wc['consumer_key'], 'Logger scrubs consumer_key' );
	$runner->assert_same( '[redacted]', $scrub_wc['consumer_secret'], 'Logger scrubs consumer_secret' );
	$runner->assert_same( '[redacted]', $scrub_wc['public_key'], 'Logger scrubs public_key' );
	$runner->assert_same( '[redacted]', $scrub_wc['license_key'], 'Logger scrubs license_key' );
	$runner->assert_same( 'ok', $scrub_wc['safe'], 'Logger preserves safe field' );

	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, 'IDWC-LIVE-KEY-7788' ) === false
			&& strpos( $logs_json, 'sk_live_freemius_9988AABB' ) === false,
		'Captured logs contain zero raw license keys or Freemius secret keys'
	);

	// --- 8. LicensePage Rendering & Admin Security Probes --------------------
	wp_set_current_user( 0 );
	ob_start();
	LicensePage::render();
	$lic_anon = ob_get_clean();
	$runner->assert( strpos( $lic_anon, 'do not have permission' ) !== false, 'LicensePage denies anonymous user' );

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );
		$repo->save(
			array(
				'provider'         => LicenseStatus::PROVIDER_WOOCOMMERCE,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'plan'             => LicenseStatus::PLAN_TRIAL_30D,
				'server_issued'    => true,
				'trial_started_at' => $trial_start,
				'expires_at'       => $trial_end,
				'key_hint'         => '****-7788',
			)
		);
		ob_start();
		LicensePage::render( $fs_adapter, $wc_default, $fixed_now );
		$lic_html = ob_get_clean();
		$runner->assert( strpos( $lic_html, 'License &amp; Edition' ) !== false, 'LicensePage renders heading for authorized admin' );
		$runner->assert( strpos( $lic_html, 'License Type' ) !== false && strpos( $lic_html, '<code>trial</code>' ) !== false, 'LicensePage renders License Type field' );
		$runner->assert( strpos( $lic_html, 'Remaining Trial' ) !== false && strpos( $lic_html, '29 days' ) !== false, 'LicensePage renders verified UTC Remaining Trial duration' );
		$runner->assert( strpos( $lic_html, 'https://checkout.freemius.example/upgrade' ) !== false && strpos( $lic_html, 'admin.php?page=archondigital-autoblog-account' ) !== false, 'LicensePage renders escaped Freemius upgrade and account links' );
		$runner->assert( strpos( $lic_html, '****-7788' ) !== false, 'LicensePage renders masked key_hint' );
		$runner->assert( strpos( $lic_html, 'value=""' ) !== false, 'LicensePage keeps password input empty' );
		$runner->assert( strpos( $lic_html, 'IDWC-LIVE-KEY-7788' ) === false, 'LicensePage never echoes raw key' );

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

	// --- 9. Stage 1–7 Non-Regression & Autoload=false Checks ----------------
	$runner->assert_same( 7, MigrationManager::TARGET_VERSION, 'MigrationManager::TARGET_VERSION remains 7 in Stage 8B' );
	$runner->assert_same( 12, count( Database::TABLES ), 'Database::TABLES remains 12 in Stage 8B' );
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) ) {
		$autoload_val = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", LicenseRepository::OPTION_KEY ) );
		$runner->assert( in_array( $autoload_val, array( 'no', 'off', false, '0', 0 ), true ), 'adab_license_state option uses autoload=false' );
	}
} finally {
	wp_set_current_user( 0 );
	Logger::set_sink( null );
	if ( $orig_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
}
