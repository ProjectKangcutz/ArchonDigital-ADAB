<?php
/**
 * Stage 8A License Core & Entitlement Hardening Suite:
 * - Autoloading of License Core classes & LicenseProviderInterface
 * - Free (all 6 features), Trial (active/pending/expired/unverified/duration), Paid Annual & Lifetime
 * - Suspended, Revoked, Unknown status fail-closed behavior
 * - Entitlement map strict distinction: omitted/null, empty [], valid map/list,
 *   malformed, unknown feature, & partial-valid + partial-invalid wholesale rejection
 * - Test fixture & DI context guards (CLI + ADAB_RUNNING_TESTS only)
 * - Strict trial validation: server_issued === true, mandatory trial_started_at & expires_at,
 *   start < expiry, exact 30-day (2592000s) policy, & valid UTC calendar dates
 * - Rejection of production overrides (ADAB_EDITION, adab_edition, string 'premium' ctor)
 * - Secret/plaintext license key & key_fingerprint exclusion in LicenseRepository & Logger
 * - Unimplemented Premium features locked & Stage 1–7 schema compatibility checks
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

require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';

$runner->suite( '17 Stage 8A License Core & Entitlements' );

// --- 1. Autoloading ---------------------------------------------------------
$runner->assert( interface_exists( LicenseProviderInterface::class ), 'interface_exists(LicenseProviderInterface)' );
foreach ( array( LicenseStatus::class, LicenseRepository::class, EntitlementResolver::class, LicenseManager::class ) as $cls ) {
	$runner->assert( class_exists( $cls ), "class_exists({$cls})" );
}

$fixed_now      = 1780000000; // 2026-05-27T19:06:40Z deterministic clock.
$kp17           = LicenseTestHelper::generate_keypair();
$trial_start    = gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 );
$trial_expires  = gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS ); // Exactly 30 days (2592000s) from start, still active at $fixed_now.
$future_utc     = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 30 );
$past_utc       = gmdate( 'Y-m-d H:i:s', $fixed_now - 60 );
$clock_fn       = static function () use ( $fixed_now ): int {
	return $fixed_now;
};

// --- 2. Free Edition Baseline (All 6 Free Features + Locked Premium) --------
$free_fm = new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state(), $fixed_now ) );
$runner->assert_same( 'free', $free_fm->edition(), 'Free license resolves to free edition' );
$runner->assert( ! $free_fm->is_premium(), 'Free license is_premium is false' );

$free_features = array(
	'basic_dashboard',
	'article_generation',
	'basic_seo_analysis',
	'readability_analysis',
	'content_quality_score',
	'seo_metadata_integration',
);
foreach ( $free_features as $free_key ) {
	$runner->assert( $free_fm->is_available( $free_key ), "Free feature '{$free_key}' remains available on Free edition" );
}

$implemented_premium_features = array(
	'keyword_research',
	'source_research',
	'publishing_workflow',
	'bulk_generation',
	'batch_processing',
	'scheduling_automation',
	'ai_seo_recommendations',
	'advanced_internal_linking',
	'seo_analysis_history',
);
foreach ( $implemented_premium_features as $prem_key ) {
	$runner->assert( ! $free_fm->is_available( $prem_key ), "Free locks implemented Premium feature '{$prem_key}'" );
}

$unimplemented_premium_features = array(
	'image_retrieval',
	'ai_image_generation',
	'advanced_queue',
	'adsense_optimization',
);
foreach ( $unimplemented_premium_features as $unimpl_key ) {
	$runner->assert( ! $free_fm->is_available( $unimpl_key ), "Free locks unimplemented feature '{$unimpl_key}'" );
}

// --- 3. 30-Day Full Access Trial (Strict Hardened Validation) ---------------
// Test 16: Valid 30-day trial enables implemented Premium features & preserves unimplemented locks.
$trial_active_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'plan'             => 'trial_30d',
				'server_issued'    => true,
				'trial_started_at' => $trial_start,
				'issued_at'        => $trial_start,
				'expires_at'       => $trial_expires,
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert_same( 'premium', $trial_active_fm->edition(), 'Valid 30-day server-issued trial resolves to premium edition' );
$runner->assert( $trial_active_fm->is_premium(), 'Valid 30-day trial grants is_premium' );
$runner->assert_same( LicenseStatus::TRIAL_ACTIVE, $trial_active_fm->license_status(), 'Valid trial preserves trial_active status' );
foreach ( $free_features as $free_key ) {
	$runner->assert( $trial_active_fm->is_available( $free_key ), "Valid trial keeps Free feature '{$free_key}' available" );
}
foreach ( $implemented_premium_features as $prem_key ) {
	$runner->assert( $trial_active_fm->is_available( $prem_key ), "Valid 30-day trial enables implemented Premium feature '{$prem_key}'" );
}
foreach ( $unimplemented_premium_features as $unimpl_key ) {
	$runner->assert( ! $trial_active_fm->is_available( $unimpl_key ), "Valid 30-day trial keeps unimplemented '{$unimpl_key}' locked" );
}

// Test 8-15: Trial strict server_issued boolean & mandatory UTC bounds checks.
$trial_cases_fail = array(
	'server_issued false' => array(
		'server_issued'    => false,
		'trial_started_at' => $trial_start,
		'expires_at'       => $trial_expires,
	),
	'server_issued string "true"' => array(
		'server_issued'    => 'true',
		'trial_started_at' => $trial_start,
		'expires_at'       => $trial_expires,
	),
	'server_issued string "false"' => array(
		'server_issued'    => 'false',
		'trial_started_at' => $trial_start,
		'expires_at'       => $trial_expires,
	),
	'server_issued string "yes"' => array(
		'server_issued'    => 'yes',
		'trial_started_at' => $trial_start,
		'expires_at'       => $trial_expires,
	),
	'server_issued int 1' => array(
		'server_issued'    => 1,
		'trial_started_at' => $trial_start,
		'expires_at'       => $trial_expires,
	),
	'missing trial_started_at (null)' => array(
		'server_issued'    => true,
		'trial_started_at' => null,
		'expires_at'       => $future_utc,
	),
	'missing trial_started_at (omitted)' => array(
		'server_issued' => true,
		'expires_at'    => $future_utc,
	),
	'missing expires_at (null)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => null,
	),
	'missing expires_at (omitted)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
	),
	'invalid calendar date Feb 31' => array(
		'server_issued'    => true,
		'trial_started_at' => '2026-02-31 00:00:00',
		'expires_at'       => $future_utc,
	),
	'invalid calendar date string' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => 'not-a-timestamp',
	),
	'non-UTC ISO timestamp format' => array(
		'server_issued'    => true,
		'trial_started_at' => gmdate( 'c', $fixed_now - 3600 ),
		'expires_at'       => $trial_expires,
	),
	'trial_started_at equals expires_at' => array(
		'server_issued'    => true,
		'trial_started_at' => $future_utc,
		'expires_at'       => $future_utc,
	),
	'trial_started_at after expires_at' => array(
		'server_issued'    => true,
		'trial_started_at' => $future_utc,
		'expires_at'       => $trial_start,
	),
	'trial duration < 30 days (29d 23h)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + ( 29 * 86400 ) + ( 23 * 3600 ) ),
	),
	'trial duration < 30 days (30d - 1s)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS - 1 ),
	),
	'trial duration > 30 days (30d + 1s)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS + 1 ),
	),
	'trial duration > 30 days (31d)' => array(
		'server_issued'    => true,
		'trial_started_at' => $trial_start,
		'expires_at'       => gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + 86400 * 31 ),
	),
);

foreach ( $trial_cases_fail as $label => $overrides ) {
	$trial_state = array_merge(
		array(
			'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'       => LicenseStatus::TRIAL_ACTIVE,
			'license_type' => LicenseStatus::TYPE_TRIAL,
			'plan'         => 'trial_30d',
		),
		$overrides
	);
	$fm = new FeatureManager( EntitlementResolver::for_testing( $trial_state, $fixed_now ) );
	$runner->assert( ! $fm->is_premium(), "Trial fail-closed check ({$label}) denies Premium" );
	$runner->assert( ! $fm->is_available( 'bulk_generation' ), "Trial fail-closed check ({$label}) locks bulk_generation" );
}

$trial_pending_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		array(
			'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'           => LicenseStatus::TRIAL_PENDING,
			'license_type'     => LicenseStatus::TYPE_TRIAL,
			'plan'             => 'trial_30d',
			'server_issued'    => true,
			'trial_started_at' => $trial_start,
			'expires_at'       => $trial_expires,
		),
		$fixed_now
	)
);
$runner->assert( ! $trial_pending_fm->is_premium(), 'Pending trial denies Premium access' );

$trial_past_start = gmdate( 'Y-m-d H:i:s', ( $fixed_now - 60 ) - EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS );
$trial_past_expiry_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'         => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'plan'             => 'trial_30d',
				'server_issued'    => true,
				'trial_started_at' => $trial_past_start,
				'issued_at'        => $trial_past_start,
				'expires_at'       => $past_utc,
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( ! $trial_past_expiry_fm->is_premium(), 'trial_active with past expires_at fails closed to Free' );
$runner->assert_same( LicenseStatus::TRIAL_EXPIRED, $trial_past_expiry_fm->license_status(), 'Past trial expiry normalizes to trial_expired' );

// --- 4. Paid Annual & Lifetime Licenses (Tests 17–18 Included) --------------
$annual_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		array(
			'provider'      => LicenseStatus::PROVIDER_FREEMIUS,
			'status'        => LicenseStatus::ACTIVE,
			'license_type'  => LicenseStatus::TYPE_ANNUAL,
			'plan'          => 'pro_annual',
			'expires_at'    => $future_utc,
			'verified_at'   => gmdate( 'Y-m-d H:i:s', $fixed_now ),
			'site_hash'     => LicenseRepository::current_site_hash(),
			'server_issued' => true,
		),
		$fixed_now
	)
);
$runner->assert( $annual_fm->is_premium(), 'Valid Freemius annual license grants Premium' );
$runner->assert( $annual_fm->is_available( 'seo_analysis_history' ), 'Paid annual enables seo_analysis_history' );
foreach ( $free_features as $free_key ) {
	$runner->assert( $annual_fm->is_available( $free_key ), "Paid annual preserves Free feature '{$free_key}'" );
}
foreach ( $unimplemented_premium_features as $unimpl_key ) {
	$runner->assert( ! $annual_fm->is_available( $unimpl_key ), "Paid annual locks unimplemented '{$unimpl_key}'" );
}

$lifetime_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_LIFETIME,
				'plan'          => 'pro_lifetime',
				'expires_at'    => null,
				'server_issued' => true,
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( $lifetime_fm->is_premium(), 'Valid ArchonDigital lifetime license grants Premium without expiry' );
$runner->assert( $lifetime_fm->is_available( 'advanced_internal_linking' ), 'Paid lifetime enables advanced_internal_linking' );
foreach ( $unimplemented_premium_features as $unimpl_key ) {
	$runner->assert( ! $lifetime_fm->is_available( $unimpl_key ), "Paid lifetime locks unimplemented '{$unimpl_key}'" );
}

// --- 5. Expired, Suspended, Revoked, Unknown Fail-Closed --------------------
$paid_expired_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		array(
			'provider'     => LicenseStatus::PROVIDER_FREEMIUS,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_ANNUAL,
			'plan'         => 'pro_annual',
			'expires_at'   => $past_utc,
			'verified_at'  => gmdate( 'Y-m-d H:i:s', $fixed_now ),
			'site_hash'    => LicenseRepository::current_site_hash(),
		),
		$fixed_now
	)
);
$runner->assert( ! $paid_expired_fm->is_premium(), 'Paid annual with past expires_at fails closed to Free' );
$runner->assert_same( LicenseStatus::EXPIRED, $paid_expired_fm->license_status(), 'Expired annual license resolves status=expired' );

foreach ( array( LicenseStatus::EXPIRED, LicenseStatus::SUSPENDED, LicenseStatus::REVOKED, LicenseStatus::PENDING, LicenseStatus::UNKNOWN, 'something_made_up' ) as $bad_status ) {
	$bad_fm = new FeatureManager(
		EntitlementResolver::for_testing(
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

// --- 6. Entitlement Map Hardening (Temuan 1: Tests 1–6) ---------------------
// Test 1: Omitted / null entitlements uses explicit validated plan policy (`grant_all_premium = true`).
$null_map_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'       => LicenseStatus::ACTIVE,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'plan'         => 'pro_annual',
				'expires_at'   => $future_utc,
				'entitlements' => null,
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( $null_map_fm->is_premium() && $null_map_fm->is_available( 'bulk_generation' ), 'Test 1: Explicit null entitlements uses validated plan grant_all_premium policy' );

// Test 2: Empty entitlement array [] MUST grant ZERO Premium features (never fail open).
$empty_map_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'       => LicenseStatus::ACTIVE,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'plan'         => 'pro_annual',
				'expires_at'   => $future_utc,
				'entitlements' => array(),
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( ! $empty_map_fm->is_premium(), 'Test 2: Empty entitlement array [] denies is_premium fail-closed' );
$runner->assert( ! $empty_map_fm->is_available( 'bulk_generation' ), 'Test 2: Empty entitlement array [] denies bulk_generation' );
$runner->assert( $empty_map_fm->is_available( 'article_generation' ), 'Test 2: Empty entitlement array [] preserves Free features' );

// Test 3: Valid explicit entitlement map (associative & indexed list).
$valid_assoc_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'       => LicenseStatus::ACTIVE,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'plan'         => 'pro_annual',
				'expires_at'   => $future_utc,
				'entitlements' => array(
					'bulk_generation'        => true,
					'ai_seo_recommendations' => false,
				),
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( $valid_assoc_fm->is_premium(), 'Test 3a: Valid explicit assoc entitlement map enables Premium scope' );
$runner->assert( $valid_assoc_fm->is_available( 'bulk_generation' ), 'Test 3a: Valid explicit assoc map enables explicitly granted feature' );
$runner->assert( ! $valid_assoc_fm->is_available( 'ai_seo_recommendations' ), 'Test 3a: Valid explicit assoc map denies false feature' );
$runner->assert( ! $valid_assoc_fm->is_available( 'keyword_research' ), 'Test 3a: Valid explicit assoc map denies unlisted Premium feature' );

$valid_list_fm = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'       => LicenseStatus::ACTIVE,
				'license_type' => LicenseStatus::TYPE_ANNUAL,
				'plan'         => 'pro_annual',
				'expires_at'   => $future_utc,
				'entitlements' => array( 'keyword_research', 'source_research' ),
			),
			$kp17['secret_bin'],
			$fixed_now
		),
		$fixed_now,
		$kp17['verifier']
	)
);
$runner->assert( $valid_list_fm->is_available( 'keyword_research' ) && ! $valid_list_fm->is_available( 'bulk_generation' ), 'Test 3b: Valid list entitlement map grants only listed features' );

// Test 4, 5, 6: Malformed, unknown feature, & partial-valid + partial-invalid maps rejected wholesale.
$bad_entitlement_maps = array(
	'Test 4a malformed string'               => 'bulk_generation',
	'Test 4b malformed integer'              => 123,
	'Test 4c non-bool value'                 => array( 'bulk_generation' => 'yes' ),
	'Test 4d non-string list item'           => array( 0 => 456 ),
	'Test 5 unknown feature true'            => array( 'unknown_feature_key' => true ),
	'Test 5b unknown feature in list'        => array( 'imaginary_feature' ),
	'Test 6 partial valid + unknown feature' => array( 'bulk_generation' => true, 'unknown_feature_key' => true ),
	'Test 6b partial valid + bad value type' => array( 'bulk_generation' => true, 'ai_seo_recommendations' => 'yes' ),
	'Test 6c partial valid list + unknown'   => array( 'bulk_generation', 'imaginary_feature' ),
);

foreach ( $bad_entitlement_maps as $label => $bad_map ) {
	$fm = new FeatureManager(
		EntitlementResolver::for_testing(
			LicenseTestHelper::signed_archondigital_state(
				array(
					'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'       => LicenseStatus::ACTIVE,
					'license_type' => LicenseStatus::TYPE_ANNUAL,
					'plan'         => 'pro_annual',
					'expires_at'   => $future_utc,
					'entitlements' => $bad_map,
				),
				$kp17['secret_bin'],
				$fixed_now
			),
			$fixed_now,
			$kp17['verifier']
		)
	);
	$runner->assert( ! $fm->is_premium(), "{$label}: rejects entire mapping fail-closed" );
	$runner->assert( ! $fm->is_available( 'bulk_generation' ), "{$label}: valid entry bulk_generation is NOT granted when map contains invalid entry" );
}

// Verify LicenseRepository::save() NEVER converts partial/malformed entitlement maps into [] or null!
$repo_test      = new LicenseRepository();
$orig_repo_opt  = get_option( LicenseRepository::OPTION_KEY, null );
try {
	foreach ( array( 'string' => 'bad', 'partial' => array( 'bulk_generation' => true, 'unknown_key' => true ), 'empty' => array() ) as $case_name => $case_map ) {
		$saved_case = $repo_test->save(
			LicenseTestHelper::signed_archondigital_state(
				array(
					'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'       => LicenseStatus::ACTIVE,
					'license_type' => LicenseStatus::TYPE_ANNUAL,
					'plan'         => 'pro_annual',
					'expires_at'   => $future_utc,
					'entitlements' => $case_map,
				),
				$kp17['secret_bin'],
				$fixed_now
			)
		);
		$fm_saved = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo_test, $clock_fn, $kp17['verifier'] ) );
		$runner->assert( ! $fm_saved->is_premium() && ! $fm_saved->is_available( 'bulk_generation' ), "Persisted entitlement case '{$case_name}' fails closed and never leaks Premium" );
		if ( $case_name !== 'empty' ) {
			$runner->assert_same( false, $saved_case['entitlements'], "Repository marks malformed/partial '{$case_name}' map as false instead of empty/null" );
		} else {
			$runner->assert_same( array(), $saved_case['entitlements'], 'Repository preserves empty entitlement array as [] (not null)' );
		}
	}
} finally {
	if ( $orig_repo_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_repo_opt, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
}

$runner->assert( ! $lifetime_fm->entitled( 'imaginary_feature' ), 'Unknown feature is never entitled' );
$runner->assert( ! $lifetime_fm->is_available( 'imaginary_feature' ), 'Unknown feature is never available' );

$cross_provider_mismatch = new FeatureManager(
	EntitlementResolver::for_testing(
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
	EntitlementResolver::for_testing(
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

// --- 7. Test Fixture DI Context Guards & Production Override Rejection (Temuan 2: Test 7) ---
$runner->assert( EntitlementResolver::can_create_test_fixture( 'cli', true ), 'CLI + ADAB_RUNNING_TESTS=true allows test fixtures' );
$runner->assert( ! EntitlementResolver::can_create_test_fixture( 'fpm-fcgi', true ), 'Test 7: Web FPM SAPI disallows test fixtures even if constant true' );
$runner->assert( ! EntitlementResolver::can_create_test_fixture( 'apache2handler', true ), 'Test 7: Apache SAPI disallows test fixtures' );
$runner->assert( ! EntitlementResolver::can_create_test_fixture( 'cli', false ), 'Test 7: CLI without ADAB_RUNNING_TESTS=true disallows test fixtures' );
$runner->assert( ! method_exists( EntitlementResolver::class, 'from_state' ), 'Legacy EntitlementResolver::from_state() bypass factory is removed' );

$ctor_ref = new \ReflectionMethod( EntitlementResolver::class, '__construct' );
$runner->assert( $ctor_ref->isPrivate(), 'EntitlementResolver::__construct() is private' );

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

// --- 8. LicenseManager Lifecycle, Strict Provider Rejection & Fingerprint/Secret Policy (Temuan 3 & 4) ---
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

	// 8c. Provider returning trial with string server_issued='false' or non-30d duration (e.g. 29d 23h) is rejected fail-closed!
	$forged_trial_provider = new class( $trial_start, gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + 86400 * 35 ) ) implements LicenseProviderInterface {
		private $s;
		private $e;
		public function __construct( string $s, string $e ) { $this->s = $s; $this->e = $e; }
		public function id(): string { return LicenseStatus::PROVIDER_ARCHONDIGITAL; }
		public function label(): string { return 'ArchonDigital Forged Trial Mock'; }
		public function activate( array $payload ): array {
			return array(
				'ok'               => true,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'provider'         => $this->id(),
				'plan'             => 'trial_30d',
				'server_issued'    => 'false',
				'trial_started_at' => $this->s,
				'expires_at'       => $this->e,
				'error_code'       => '',
				'message'          => 'Forged trial',
			);
		}
		public function validate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function deactivate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function get_status( array $payload = array() ): array { return $this->activate( $payload ); }
	};
	$mgr_forged_trial = new LicenseManager( $repo, array( $forged_trial_provider ), null, $clock_fn );
	$forged_res       = $mgr_forged_trial->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( ! $forged_res['ok'] && $forged_res['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'LicenseManager rejects trial with non-boolean server_issued or non-30d duration' );
	$runner->assert( ! ( new FeatureManager() )->is_premium(), 'Rejected trial never grants Premium' );

	$short_trial_provider = new class( $trial_start, gmdate( 'Y-m-d H:i:s', ( $fixed_now - 3600 ) + ( 29 * 86400 ) + ( 23 * 3600 ) ) ) implements LicenseProviderInterface {
		private $s;
		private $e;
		public function __construct( string $s, string $e ) { $this->s = $s; $this->e = $e; }
		public function id(): string { return LicenseStatus::PROVIDER_ARCHONDIGITAL; }
		public function label(): string { return 'ArchonDigital Short Trial Mock'; }
		public function activate( array $payload ): array {
			return array(
				'ok'               => true,
				'status'           => LicenseStatus::TRIAL_ACTIVE,
				'license_type'     => LicenseStatus::TYPE_TRIAL,
				'provider'         => $this->id(),
				'plan'             => 'trial_30d',
				'server_issued'    => true,
				'trial_started_at' => $this->s,
				'expires_at'       => $this->e,
				'error_code'       => '',
				'message'          => 'Short trial',
			);
		}
		public function validate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function deactivate( array $payload = array() ): array { return $this->activate( $payload ); }
		public function get_status( array $payload = array() ): array { return $this->activate( $payload ); }
	};
	$mgr_short_trial = new LicenseManager( $repo, array( $short_trial_provider ), null, $clock_fn );
	$short_res       = $mgr_short_trial->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( ! $short_res['ok'] && $short_res['error_code'] === LicenseStatus::ERROR_INVALID_RESPONSE, 'LicenseManager rejects 29d 23h trial that is not exact 30 days' );
	$runner->assert( ! ( new FeatureManager() )->is_premium(), 'Short non-30d trial never grants Premium' );

	// 8d. Valid activation via mock provider + zero secret & zero fingerprint storage + revocation + deactivation.
	$raw_test_key   = 'ADAB-LIVE-SECRET-KEY-8F3C';
	$valid_provider = new class( $future_utc, $kp17['secret_bin'], $fixed_now ) implements LicenseProviderInterface {
		private $exp;
		private $sk;
		private $now;
		public function __construct( string $exp, string $sk, int $now ) {
			$this->exp = $exp;
			$this->sk  = $sk;
			$this->now = $now;
		}
		public function id(): string { return LicenseStatus::PROVIDER_ARCHONDIGITAL; }
		public function label(): string { return 'ArchonDigital Mock'; }
		public function activate( array $payload ): array {
			$signed = LicenseTestHelper::signed_archondigital_state(
				array(
					'provider'      => $this->id(),
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => $this->exp,
					'server_issued' => true,
					'key_hint'      => '',
				),
				$this->sk,
				$this->now
			);
			return array_merge(
				$signed,
				array(
					'ok'              => true,
					'license_key'     => $payload['license_key'] ?? '', // Repo MUST strip.
					'key_fingerprint' => hash( 'sha256', (string) ( $payload['license_key'] ?? 'x' ) ), // Repo MUST strip.
					'api_secret'      => 'super-secret-provider-token', // Repo MUST strip.
					'error_code'      => '',
					'message'         => 'Activated.',
				)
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
				'status'       => LicenseStatus::DEACTIVATED,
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

	$resolver17 = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp17['verifier'] );
	$mgr_ok     = new LicenseManager( $repo, array( $valid_provider ), $resolver17, $clock_fn );
	$act_res    = $mgr_ok->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => $raw_test_key ) );
	$runner->assert( $act_res['ok'] === true, 'Valid provider activation succeeds' );

	$stored_option = get_option( LicenseRepository::OPTION_KEY, array() );
	$stored_json   = (string) wp_json_encode( $stored_option );
	$raw_fp        = hash( 'sha256', $raw_test_key );
	$runner->assert( strpos( $stored_json, $raw_test_key ) === false, 'Stored license option contains ZERO plaintext license key' );
	$runner->assert( strpos( $stored_json, 'super-secret-provider-token' ) === false, 'Stored license option contains ZERO provider secrets' );
	$runner->assert( ! array_key_exists( 'key_fingerprint', $stored_option ) && strpos( $stored_json, $raw_fp ) === false, 'Temuan 4: Stored license option omits key_fingerprint completely' );
	$runner->assert_same( '****-8F3C', (string) ( $stored_option['key_hint'] ?? '' ), 'Stored option keeps masked key_hint only' );

	$scrubbed = Logger::scrub(
		array(
			'license_key'     => $raw_test_key,
			'key_fingerprint' => $raw_fp,
			'safe'            => 'ok',
		)
	);
	$runner->assert_same( '[redacted]', $scrubbed['license_key'], 'Logger scrubs license_key' );
	$runner->assert_same( '[redacted]', $scrubbed['key_fingerprint'], 'Temuan 4: Logger scrubs key_fingerprint' );
	$runner->assert_same( 'ok', $scrubbed['safe'], 'Logger preserves safe context fields' );

	$live_fm = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp17['verifier'] ) );
	$runner->assert( $live_fm->is_premium() && $live_fm->is_available( 'bulk_generation' ), 'Persisted valid annual license unlocks implemented Premium features' );

	// Validation returns revoked -> immediately revokes Premium.
	$rev_res = $mgr_ok->validate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( ! $rev_res['ok'] && $rev_res['error_code'] === LicenseStatus::ERROR_REVOKED_LICENSE, 'Revoked validation maps to revoked_license' );
	$after_rev_fm = new FeatureManager( EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp17['verifier'] ) );
	$runner->assert( ! $after_rev_fm->is_premium() && ! $after_rev_fm->is_available( 'bulk_generation' ), 'Revoked validation immediately removes Premium access' );

	// Deactivation cleanly reverts to Free (deactivated status).
	$deact_res = $mgr_ok->deactivate( LicenseStatus::PROVIDER_ARCHONDIGITAL );
	$runner->assert( $deact_res['ok'] === true && $deact_res['status'] === LicenseStatus::DEACTIVATED, 'Deactivation reverts license state cleanly to deactivated' );

	$logs_json = (string) wp_json_encode( $captured_logs );
	$runner->assert(
		strpos( $logs_json, $raw_test_key ) === false && strpos( $logs_json, 'super-secret-provider-token' ) === false && strpos( $logs_json, $raw_fp ) === false,
		'License logs contain ZERO plaintext keys, provider secrets, or fingerprints'
	);
} finally {
	Logger::set_sink( null );
	$repo->clear_instance_token();
	if ( $orig_opt_before_mgr !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt_before_mgr, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
}

// --- 9. Stage 1–7 Non-Regression Checks -------------------------------------
$runner->assert_same( 7, MigrationManager::TARGET_VERSION, 'MigrationManager::TARGET_VERSION remains 7 (no DB table churn in Stage 8A)' );
$runner->assert_same( 12, count( Database::TABLES ), 'Database::TABLES remains 12 Stage 1-7 tables' );
