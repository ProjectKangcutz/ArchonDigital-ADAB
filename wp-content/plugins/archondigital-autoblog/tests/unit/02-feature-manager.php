<?php
/**
 * Feature Manager: Free/Premium entitlements via EntitlementResolver,
 * implemented-vs-entitled checks, and rejection of production overrides.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;

$runner->suite( '02 Feature Manager' );

$free = new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state() ) );
$runner->assert_same( 'free', $free->edition(), 'free edition resolves' );
$runner->assert( $free->entitled( 'basic_dashboard' ), 'free entitled to basic_dashboard' );
$runner->assert( $free->entitled( 'article_generation' ), 'free entitled to article_generation (Stage 3)' );
$runner->assert( ! $free->entitled( 'bulk_generation' ), 'free NOT entitled to bulk_generation' );
$runner->assert( ! $free->entitled( 'batch_processing' ), 'free NOT entitled to batch_processing' );
$runner->assert( ! $free->entitled( 'keyword_research' ), 'free NOT entitled to keyword_research' );
$runner->assert( $free->is_implemented( 'basic_dashboard' ), 'basic_dashboard implemented in stage 1' );
$runner->assert( $free->is_implemented( 'article_generation' ), 'article_generation implemented in stage 3' );
$runner->assert( $free->is_implemented( 'bulk_generation' ), 'bulk_generation implemented in stage 5' );
$runner->assert( $free->is_implemented( 'batch_processing' ), 'batch_processing implemented in stage 5' );
$runner->assert( $free->is_implemented( 'publishing_workflow' ), 'publishing_workflow implemented in stage 6' );
$runner->assert( $free->is_implemented( 'scheduling_automation' ), 'scheduling_automation implemented in stage 6' );
$runner->assert( ! $free->is_premium(), 'free is not premium' );

require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';

$fm_now = time();
$fm_kp  = LicenseTestHelper::generate_keypair();
$premium = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'plan'          => 'pro_annual',
				'expires_at'    => gmdate( 'Y-m-d H:i:s', $fm_now + 86400 ),
				'server_issued' => true,
			),
			$fm_kp['secret_bin'],
			$fm_now
		),
		$fm_now,
		$fm_kp['verifier']
	)
);
$runner->assert_same( 'premium', $premium->edition(), 'premium edition resolves via valid EntitlementResolver state' );
$runner->assert( $premium->is_premium(), 'premium flag set' );
$runner->assert( $premium->entitled( 'article_generation' ), 'premium entitled to article_generation' );
$runner->assert( $premium->entitled( 'scheduling_automation' ), 'premium entitled to scheduling_automation (recognition)' );
$runner->assert( $premium->is_implemented( 'article_generation' ), 'article_generation implemented for premium' );
$runner->assert( ! $premium->is_implemented( 'image_retrieval' ), 'premium entitlement does NOT imply unbuilt features are implemented' );

$runner->assert( ! $free->entitled( 'no_such_feature' ), 'unknown feature never entitled (free)' );
$runner->assert( ! $premium->entitled( 'no_such_feature' ), 'unknown feature never entitled (premium)' );
$runner->assert( ! $premium->is_implemented( 'no_such_feature' ), 'unknown feature never implemented' );

$invalid_state = new FeatureManager(
	EntitlementResolver::for_testing(
		array(
			'provider'     => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'status'       => LicenseStatus::ACTIVE,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'plan'         => 'enterprise',
		)
	)
);
$runner->assert_same( 'free', $invalid_state->edition(), 'invalid license state falls back to free' );

// Verify adab_edition filter and string constructor bypasses are rejected.
$bypass_filter = static function () {
	return 'premium';
};
add_filter( 'adab_edition', $bypass_filter );
$orig_license_opt = get_option( LicenseRepository::OPTION_KEY, null );
delete_option( LicenseRepository::OPTION_KEY );
try {
	$default_fm = new FeatureManager();
	$runner->assert_same( 'free', $default_fm->edition(), 'adab_edition filter bypass is ignored without valid license' );
} finally {
	remove_filter( 'adab_edition', $bypass_filter );
	if ( $orig_license_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_license_opt, false );
	}
}

$string_ctor_rejected = false;
try {
	new FeatureManager( 'premium' );
} catch ( \TypeError $e ) {
	$string_ctor_rejected = true;
}
$runner->assert( $string_ctor_rejected, 'raw string "premium" constructor override is rejected' );

$runner->assert( $free->is_available( 'article_generation' ), 'free is_available(article_generation) is true' );
$runner->assert( ! $free->is_available( 'keyword_research' ), 'free is_available(keyword_research) is false' );
$runner->assert( ! $free->is_available( 'source_research' ), 'free is_available(source_research) is false' );
$runner->assert( $premium->is_available( 'keyword_research' ), 'premium is_available(keyword_research) is true (Stage 4)' );
$runner->assert( $premium->is_available( 'source_research' ), 'premium is_available(source_research) is true (Stage 4)' );
$runner->assert( ! $free->is_available( 'bulk_generation' ), 'free is_available(bulk_generation) is false' );
$runner->assert( ! $free->is_available( 'batch_processing' ), 'free is_available(batch_processing) is false' );
$runner->assert( $premium->is_available( 'bulk_generation' ), 'premium is_available(bulk_generation) is true (Stage 5)' );
$runner->assert( $premium->is_available( 'batch_processing' ), 'premium is_available(batch_processing) is true (Stage 5)' );
$runner->assert( ! $free->is_available( 'publishing_workflow' ), 'free is_available(publishing_workflow) is false' );
$runner->assert( ! $free->is_available( 'scheduling_automation' ), 'free is_available(scheduling_automation) is false' );
$runner->assert( $premium->is_available( 'publishing_workflow' ), 'premium is_available(publishing_workflow) is true (Stage 6)' );
$runner->assert( $premium->is_available( 'scheduling_automation' ), 'premium is_available(scheduling_automation) is true (Stage 6)' );
$runner->assert( $free->is_available( 'basic_seo_analysis' ), 'free is_available(basic_seo_analysis) is true (Stage 7)' );
$runner->assert( $free->is_available( 'readability_analysis' ), 'free is_available(readability_analysis) is true (Stage 7)' );
$runner->assert( $free->is_available( 'content_quality_score' ), 'free is_available(content_quality_score) is true (Stage 7)' );
$runner->assert( $free->is_available( 'seo_metadata_integration' ), 'free is_available(seo_metadata_integration) is true (Stage 7)' );
$runner->assert( ! $free->is_available( 'ai_seo_recommendations' ), 'free is_available(ai_seo_recommendations) is false (Stage 7)' );
$runner->assert( ! $free->is_available( 'advanced_internal_linking' ), 'free is_available(advanced_internal_linking) is false (Stage 7)' );
$runner->assert( ! $free->is_available( 'seo_analysis_history' ), 'free is_available(seo_analysis_history) is false (Stage 7)' );
$runner->assert( $premium->is_available( 'ai_seo_recommendations' ), 'premium is_available(ai_seo_recommendations) is true (Stage 7)' );
$runner->assert( $premium->is_available( 'advanced_internal_linking' ), 'premium is_available(advanced_internal_linking) is true (Stage 7)' );
$runner->assert( $premium->is_available( 'seo_analysis_history' ), 'premium is_available(seo_analysis_history) is true (Stage 7)' );
$runner->assert( ! $premium->is_available( 'image_retrieval' ), 'premium is_available(image_retrieval) remains false in Stage 7' );
$runner->assert( ! $premium->is_available( 'adsense_optimization' ), 'premium is_available(adsense_optimization) remains false in Stage 7' );

$registry = FeatureManager::registry();
$runner->assert( isset( $registry['keyword_research'] ), 'registry contains keyword_research' );
$runner->assert_same( 'premium', $registry['keyword_research']['min'], 'keyword_research requires premium' );
$runner->assert( isset( $registry['source_research'] ) && $registry['source_research']['min'] === 'premium', 'source_research requires premium' );
$runner->assert( isset( $registry['basic_seo_analysis'] ) && $registry['basic_seo_analysis']['min'] === 'free', 'basic_seo_analysis requires free' );
$runner->assert( isset( $registry['ai_seo_recommendations'] ) && $registry['ai_seo_recommendations']['min'] === 'premium', 'ai_seo_recommendations requires premium' );
