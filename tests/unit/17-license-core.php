<?php
/**
 * Stage 8A License Core & Entitlement Refactor Suite:
 * - Autoloading of License Core classes & LicenseProviderInterface
 * - Free, Trial (pending/active/expired/unverified), Paid Annual & Lifetime
 * - Suspended, Revoked, Unknown status fail-closed behavior
 * - Unknown feature & Unimplemented feature rejection regardless of license tier
 * - Provider unavailable, network failure, invalid provider response, & invalid mapping rejection
 * - Rejection of production overrides (ADAB_EDITION, adab_edition, string 'premium' ctor)
 * - Secret/plaintext license key stripping in LicenseRepository & Logger
 * - Clean DI test fixture & Stage 1–7 compatibility checks
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Logging\Logger;

$runner->suite( '17 Stage 8A License Core & Entitlements' );

// --- 1. Autoloading ---------------------------------------------------------
$runner->assert( interface_exists( LicenseProviderInterface::class ), 'interface_exists(LicenseProviderInterface)' );
foreach ( array( LicenseStatus::class, LicenseRepository::class, EntitlementResolver::class, LicenseManager::class ) as $cls ) {
	$runner->assert( class_exists( $cls ), "class_exists({$cls})" );
}

$fixed_now      = 1780000000; // 2026-05-27T19:06:40Z deterministic clock.
$future_utc     = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 30 );
$past_utc       = gmdate( 'Y-m-d H:i:s', $fixed_now - 60 );
$trial_start    = gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 );

// --- 2. Free Edition Baseline -----------------------------------------------
$free_fm = new FeatureManager( EntitlementResolver::from_state( LicenseRepository::default_state(), $fixed_now ) );
$runner->assert_same( 'free', $free_fm->edition(), 'Free license resolves to free edition' );
$runner->assert( ! $free_fm->is_premium(), 'Free license is_premium is false' );
$runner->assert( $free_fm->is_available( 'article_generation' ), 'Free enables Stage 3 article_generation' );
$runner->assert( $free_fm->is_available( 'basic_seo_analysis' ), 'Free enables Stage 7 basic_seo_analysis' );
$runner->assert( ! $free_fm->is_available( 'keyword_research' ), 'Free locks keyword_research' );
$runner->assert( ! $free_fm->is_available( 'bulk_generation' ), 'Free locks bulk_generation' );
$runner->assert( ! $free_fm->is_available( 'publishing_workflow' ), 'Free locks publishing_workflow' );
$runner->assert( ! $free_fm->is_available( 'ai_seo_recommendations' ), 'Free locks ai_seo_recommendations' );

// --- 3. 30-Day Full Access Trial (Active / Pending / Expired / Unverified) ---
$trial_active_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'           => LicenseStatus::TRIAL_ACTIVE,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => 'trial_30d',
			'server_issued'    => true,
			'trial_started_at' => $trial_start,
			'expires_at'       => $future_utc,
		),
		$fixed_now
	)
);
$runner->assert_same( 'premium', $trial_active_fm->edition(), 'Active server-issued trial resolves to premium edition' );
$runner->assert( $trial_active_fm->is_premium(), 'Active trial grants is_premium' );
$runner->assert_same( LicenseStatus::TRIAL_ACTIVE, $trial_active_fm->license_status(), 'Active trial preserves trial_active status' );
$runner->assert( $trial_active_fm->is_available( 'keyword_research' ), 'Active trial enables implemented Premium keyword_research' );
$runner->assert( $trial_active_fm->is_available( 'bulk_generation' ), 'Active trial enables implemented Premium bulk_generation' );
$runner->assert( $trial_active_fm->is_available( 'publishing_workflow' ), 'Active trial enables implemented Premium publishing_workflow' );
$runner->assert( $trial_active_fm->is_available( 'ai_seo_recommendations' ), 'Active trial enables implemented Premium ai_seo_recommendations' );
$runner->assert( ! $trial_active_fm->is_available( 'image_retrieval' ), 'Active trial does NOT enable unimplemented image_retrieval' );
$runner->assert( ! $trial_active_fm->is_available( 'adsense_optimization' ), 'Active trial does NOT enable unimplemented adsense_optimization' );

$trial_pending_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'        => LicenseStatus::TRIAL_PENDING,
			'license_type'  => LicenseStatus::TYPE_TRIAL,
			'plan'          => 'trial_30d',
			'server_issued' => true,
			'expires_at'    => $future_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $trial_pending_fm->is_premium(), 'Pending trial denies Premium access' );
$runner->assert( ! $trial_pending_fm->is_available( 'bulk_generation' ), 'Pending trial locks bulk_generation' );

$trial_expired_status_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'        => LicenseStatus::TRIAL_EXPIRED,
			'license_type'  => LicenseStatus::TYPE_TRIAL,
			'plan'          => 'trial_30d',
			'server_issued' => true,
			'expires_at'    => $past_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $trial_expired_status_fm->is_premium(), 'Explicit trial_expired denies Premium access' );

$trial_past_expiry_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'        => LicenseStatus::TRIAL_ACTIVE,
			'license_type'  => LicenseStatus::TYPE_TRIAL,
			'plan'          => 'trial_30d',
			'server_issued' => true,
			'expires_at'    => $past_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $trial_past_expiry_fm->is_premium(), 'trial_active with past expires_at fails closed to Free' );
$runner->assert_same( LicenseStatus::TRIAL_EXPIRED, $trial_past_expiry_fm->license_status(), 'Past trial expiry normalizes to trial_expired' );

$trial_unverified_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'        => LicenseStatus::TRIAL_ACTIVE,
			'license_type'  => LicenseStatus::TYPE_TRIAL,
			'plan'          => 'trial_30d',
			'server_issued' => false,
			'expires_at'    => $future_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $trial_unverified_fm->is_premium(), 'Client-forged trial without server_issued=true is denied' );

// --- 4. Paid Annual & Paid Lifetime Licenses --------------------------------
$annual_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_FREEMIUS,
			'status'        => LicenseStatus::ACTIVE,
			'license_type'  => LicenseStatus::TYPE_ANNUAL,
			'plan'          => 'pro_annual',
			'expires_at'    => $future_utc,
			'server_issued' => true,
		),
		$fixed_now
	)
);
$runner->assert( $annual_fm->is_premium(), 'Valid Freemius annual license grants Premium' );
$runner->assert( $annual_fm->is_available( 'seo_analysis_history' ), 'Paid annual enables seo_analysis_history' );
$runner->assert( ! $annual_fm->is_available( 'image_retrieval' ), 'Paid annual keeps unimplemented image_retrieval disabled' );

$lifetime_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'        => LicenseStatus::ACTIVE,
			'license_type'  => LicenseStatus::TYPE_LIFETIME,
			'plan'          => 'pro_lifetime',
			'expires_at'    => null,
			'server_issued' => true,
		),
		$fixed_now
	)
);
$runner->assert( $lifetime_fm->is_premium(), 'Valid ArchonDigital lifetime license grants Premium without expiry' );
$runner->assert( $lifetime_fm->is_available( 'advanced_internal_linking' ), 'Paid lifetime enables advanced_internal_linking' );
$runner->assert( ! $lifetime_fm->is_available( 'adsense_optimization' ), 'Paid lifetime keeps unimplemented adsense_optimization disabled' );

// --- 5. Expired, Suspended, Revoked, Unknown Fail-Closed --------------------
$paid_expired_fm = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'     => LicenseStatus::PROVIDER_FREEMIUS,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => 'pro_annual',
			'expires_at'   => $past_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $paid_expired_fm->is_premium(), 'Paid annual with past expires_at fails closed to Free' );
$runner->assert_same( LicenseStatus::EXPIRED, $paid_expired_fm->license_status(), 'Expired annual license resolves status=expired' );

foreach ( array( LicenseStatus::EXPIRED, LicenseStatus::SUSPENDED, LicenseStatus::REVOKED, LicenseStatus::PENDING, LicenseStatus::UNKNOWN, 'something_made_up' ) as $bad_status ) {
	$bad_fm = new FeatureManager(
		EntitlementResolver::from_state(
			array(
				'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'       => $bad_status,
				'license_type' => LicenseStatus::TYPE_LIFETIME,
				'plan'         => 'pro_lifetime',
			),
			$fixed_now
		)
	);
	$runner->assert( ! $bad_fm->is_premium(), "Non-active status '{$bad_status}' denies Premium fail-closed" );
}

// --- 6. Unknown Feature & Invalid Mapping Rejection -------------------------
$runner->assert( ! $lifetime_fm->entitled( 'imaginary_feature' ), 'Unknown feature is never entitled' );
$runner->assert( ! $lifetime_fm->is_available( 'imaginary_feature' ), 'Unknown feature is never available' );

$bad_map_unknown_feat = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => 'pro_annual',
			'expires_at'   => $future_utc,
			'entitlements' => array( 'unknown_feature_key' => true ),
		),
		$fixed_now
	)
);
$runner->assert( ! $bad_map_unknown_feat->is_premium(), 'Entitlement map containing unknown feature key is rejected fail-closed' );

$bad_map_type = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => 'pro_annual',
			'expires_at'   => $future_utc,
			'entitlements' => array( 'bulk_generation' => 'yes' ),
		),
		$fixed_now
	)
);
$runner->assert( ! $bad_map_type->is_premium(), 'Entitlement map with non-bool value is rejected fail-closed' );

$cross_provider_mismatch = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'     => LicenseStatus::PROVIDER_FREEMIUS,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => 'annual', // ArchonDigital local slug, NOT valid Freemius mapping.
			'expires_at'   => $future_utc,
		),
		$fixed_now
	)
);
$runner->assert( ! $cross_provider_mismatch->is_premium(), 'Cross-provider plan slug assumption is rejected without explicit mapping' );

$unregistered_provider = new FeatureManager(
	EntitlementResolver::from_state(
		array(
			'provider'     => 'test',
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_LIFETIME,
			'plan'         => 'pro_lifetime',
		),
		$fixed_now
	)
);
$runner->assert( ! $unregistered_provider->is_premium(), 'Arbitrary/test provider string in state is rejected' );

// --- 7. Production Override Rejection ---------------------------------------
if ( ! defined( 'ADAB_EDITION' ) ) {
	define( 'ADAB_EDITION', 'premium' );
}
$orig_license_opt = get_option( LicenseRepository::OPTION_KEY, null );
delete_option( LicenseRepository::OPTION_KEY );
$filter_cb = static function () {
	return 'premium';
};
add_filter( 'adab_edition', $filter_cb );
try {
	$prod_fm = new FeatureManager();
	$runner->assert_same( 'free', $prod_fm->edition(), 'Production FeatureManager ignores ADAB_EDITION and adab_edition filter overrides' );
	$runner->assert( ! $prod_fm->is_premium(), 'Production FeatureManager does not elevate to Premium without valid license' );
} finally {
	remove_filter( 'adab_edition', $filter_cb );
	if ( $orig_license_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_license_opt, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
}

$type_error_thrown = false;
try {
	new FeatureManager( 'premium' );
} catch ( \TypeError $e ) {
	$type_error_thrown = true;
}
$runner->assert( $type_error_thrown, 'Constructor rejects string "premium" bypass with TypeError' );

// --- 8. LicenseManager Provider Lifecycle, Failures & Zero Secret Storage ----
$repo = new LicenseRepository();
$orig_opt_before_mgr = get_option( LicenseRepository::OPTION_KEY, null );
$captured_logs = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ) {
		$captured_logs[] = $entry;
	}
);

try {
	delete_option( LicenseRepository::OPTION_KEY );
	$clock_fn = static function () use ( $fixed_now ): int {
		return $fixed_now;
	};

	// 8a. Missing/unavailable provider.
	$mgr_empty = new LicenseManager( $repo, array(), null, $clock_fn );
	$unavail   = $mgr_empty->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'SECRET-RAW-KEY-9999' ) );
	$runner->assert( ! $unavail['ok'], 'Missing provider activate fails closed' );
	$runner->assert_same( LicenseStatus::ERROR_PROVIDER_UNAVAILABLE, $unavail['error_code'], 'Missing provider returns provider_unavailable' );
	$runner->assert( ! ( new FeatureManager() )->is_premium(), 'Missing provider never grants Premium' );

	// 8b. Network error mock provider.
	$net_err_provider = new class implements LicenseProviderInterface {
		public function id(): string { return LicenseStatus::PROVIDER_ARCHONDIGITAL; }
		public function label(): string { return 'ArchonDigital Mock'; }
		public function activate( array $payload ): array {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_UNKNOWN,
				'provider'     => $this->id(),
				'plan'         => 'free',
				'expires_at'   => null,
				'error_code'   => LicenseStatus::ERROR_NETWORK,
				'message'      => 'Connection timed out.',
			);
		}
		public function validate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function deactivate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function get_status( array $payload = array() ): array { return $this->activate( $payload ); }
	};
	$mgr_net = new LicenseManager( $repo, array( $net_err_provider ), null, $clock_fn );
	$net_res = $mgr_net->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-RAW-KEY-1234' ) );
	$runner->assert( ! $net_res['ok'] && $net_res['error_code'] === LicenseStatus::ERROR_NETWORK, 'Network failure preserves network_error category' );
	$runner->assert( ! ( new FeatureManager() )->is_premium(), 'Network failure never grants Premium' );

	// 8c. Invalid/malformed provider response (claims ok=true but status='unknown').
	$bad_resp_provider = new class implements LicenseProviderInterface {
		public function id(): string { return LicenseStatus::PROVIDER_FREEMIUS; }
		public function label(): string { return 'Freemius Broken Mock'; }
		public function activate( array $payload ): array {
			return array(
				'ok'           => true,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'provider'     => $this->id(),
				'plan'         => 'pro_annual',
				'expires_at'   => null,
				'error_code'   => '',
				'message'      => 'Corrupt response',
			);
		}
		public function validate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function deactivate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function get_status( array $payload = array() ): array { return $this->activate( $payload ); }
	};
	$mgr_bad = new LicenseManager( $repo, array( $bad_resp_provider ), null, $clock_fn );
	$bad_res = $mgr_bad->activate( LicenseStatus::PROVIDER_FREEMIUS, array( 'license_key' => 'FS-RAW-KEY-5678' ) );
	$runner->assert( ! $bad_res['ok'] && $bad_res['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'Invalid provider response rejected with invalid_response' );
	$runner->assert( ! ( new FeatureManager() )->is_premium(), 'Invalid provider response never elevates privileges' );

	// 8d. Valid activation via mock provider + secret-free storage + revocation + deactivation.
	$raw_test_key    = 'ADAB-LIVE-SECRET-KEY-8F3C';
	$valid_provider  = new class( $future_utc ) implements LicenseProviderInterface {
		private $exp;
		public function __construct( string $exp ) { $this->exp = $exp; }
		public function id(): string { return LicenseStatus::PROVIDER_ARCHONDIGITAL; }
		public function label(): string { return 'ArchonDigital Mock'; }
		public function activate( array $payload ): array {
			return array(
				'ok'            => true,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'provider'      => $this->id(),
				'plan'          => 'pro_annual',
				'expires_at'    => $this->exp,
				'server_issued' => true,
				'license_key'   => $payload['license_key'] ?? '', // Even if a provider echoed this, repo MUST strip it.
				'api_secret'    => 'super-secret-provider-token',
				'error_code'    => '',
				'message'       => 'Activated.',
			);
		}
		public function validate( array $payload = array() ): array {
			return array(
				'ok'            => false,
				'status'        => LicenseStatus::REVOKED,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'provider'      => $this->id(),
				'plan'          => 'pro_annual',
				'expires_at'    => $this->exp,
				'error_code'    => LicenseStatus::ERROR_REVOKED_LICENSE,
				'message'       => 'License revoked.',
			);
		}
		public function deactivate( array $payload = array() ): array {
			return array(
				'ok'           => true,
				'status'       => LicenseStatus::FREE,
				'license_type' => LicenseStatus::TYPE_FREE,
				'provider'     => $this->id(),
				'plan'         => 'free',
				'expires_at'   => null,
				'error_code'   => '',
				'message'      => 'Deactivated.',
			);
		}
		public function get_status( array $payload = array() ): array { return $this->activate( $payload ); }
	};

	$mgr_ok  = new LicenseManager( $repo, array( $valid_provider ), null, $clock_fn );
	$act_res = $mgr_ok->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => $raw_test_key ) );
	$runner->assert( $act_res['ok'] === true, 'Valid provider activation succeeds' );

	$stored_option = get_option( LicenseRepository::OPTION_KEY, array() );
	$stored_json   = (string) wp_json_encode( $stored_option );
	$runner->assert( strpos( $stored_json, $raw_test_key ) === false, 'Stored license option contains ZERO plaintext license key' );
	$runner->assert( strpos( $stored_json, 'super-secret-provider-token' ) === false, 'Stored license option contains ZERO provider secrets' );
	$runner->assert_same( '****-8F3C', (string) ( $stored_option['key_hint'] ?? '' ), 'Stored option keeps masked key_hint only' );
	$runner->assert_same( hash( 'sha256', $raw_test_key ), (string) ( $stored_option['key_fingerprint'] ?? '' ), 'Stored option keeps SHA-256 fingerprint only' );

	$live_fm = new FeatureManager( EntitlementResolver::from_repository( $repo, $clock_fn ) );
	$runner->assert( $live_fm->is_premium() && $live_fm->is_available( 'bulk_generation' ), 'Persisted valid annual license unlocks implemented Premium features' );

	// Validation returns revoked -> immediately revokes Premium.
	$rev_res = $mgr_ok->validate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( ! $rev_res['ok'] && $rev_res['error_code'] === LicenseStatus::ERROR_REVOKED_LICENSE, 'Revoked validation maps to revoked_license' );
	$after_rev_fm = new FeatureManager( EntitlementResolver::from_repository( $repo, $clock_fn ) );
	$runner->assert( ! $after_rev_fm->is_premium() && ! $after_rev_fm->is_available( 'bulk_generation' ), 'Revoked validation immediately removes Premium access' );

	// Deactivation cleanly reverts to Free.
	$deact_res = $mgr_ok->deactivate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( $deact_res['ok'] === true && $deact_res['status'] === LicenseStatus::FREE, 'Deactivation reverts license state cleanly to free' );

	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, $raw_test_key ) === false && strpos( $logs_json, 'super-secret-provider-token' ) === false,
		'License logs contain ZERO plaintext license keys or provider secrets'
	);
} finally {
	Logger::set_sink( null );
	if ( $orig_opt_before_mgr !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt_before_mgr, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
}

// --- 9. Stage 1–7 Non-Regression Checks -------------------------------------
$runner->assert_same( 7, MigrationManager::TARGET_VERSION, 'MigrationManager::TARGET_VERSION remains 7 (no DB table churn in Stage 8A)' );
$runner->assert_same( 12, count( Database::TABLES ), 'Database::TABLES remains 12 Stage 1-7 tables' );
