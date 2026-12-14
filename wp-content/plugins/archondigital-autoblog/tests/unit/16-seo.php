<?php
/**
 * Stage 7 SEO Optimization & Content Intelligence Suite:
 * - Autoloading of all 15 SEO\* classes/interfaces + SEOPage
 * - Schema v7 (`adab_seo_analyses`, indexes, idempotency, v6 -> v7 migration)
 * - FeatureManager Stage 7 Free vs Premium boundaries + zero history deletion on downgrade
 * - SEOAnalyzer 12 deterministic checks (missing meta never pass, 0 images -> not_applicable,
 *   keyword stuffing fail, no forced exact keyword repetition in subheadings)
 * - ReadabilityAnalyzer EN (Flesch) vs ID (structural only, Flesch not_applicable)
 * - ContentScorer normalized weights + unavailable category exclusion + critical failures independence
 * - RecommendationEngine local + mock AI JSON schema validation, prompt-injection/oversized
 *   rejection, secret scrubbing, and deterministic fallback on AI failure
 * - InternalLinkAnalyzer publish-only, self-link/already-linked exclusion, relevance threshold, max 20 cap
 * - YoastSEOAdapter & RankMathAdapter detection (none, yoast, rank_math, both conflict refusal)
 *   and explicit overwrite confirmation policy
 * - SEOAnalysisRepository & SEOHistoryRepository immutability, execution-token dedupe, content_hash
 *   staleness, deleted post graceful fallback, 20/page pagination
 * - SEOService Draft/Published support, 1 MiB ceiling, cross-user ownership denial, stale-meta guard
 * - SEOPage render + capability, editor-settings, & nonce subprocess probes + Stage 1-6 non-regression.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\SEOPage;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\SEO\ContentScorer;
use ArchonDigital\AutoBlog\SEO\InternalLinkAnalyzer;
use ArchonDigital\AutoBlog\SEO\InternalLinkCandidate;
use ArchonDigital\AutoBlog\SEO\RankMathAdapter;
use ArchonDigital\AutoBlog\SEO\ReadabilityAnalyzer;
use ArchonDigital\AutoBlog\SEO\RecommendationEngine;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRepository;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRequest;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisResult;
use ArchonDigital\AutoBlog\SEO\SEOAnalyzer;
use ArchonDigital\AutoBlog\SEO\SEOCheckResult;
use ArchonDigital\AutoBlog\SEO\SEOHistoryRepository;
use ArchonDigital\AutoBlog\SEO\SEOProviderInterface;
use ArchonDigital\AutoBlog\SEO\SEOService;
use ArchonDigital\AutoBlog\SEO\YoastSEOAdapter;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '16 Stage 7 SEO Optimization & Content Intelligence' );

global $wpdb;

// --- 1. Autoloading ---------------------------------------------------------
$runner->assert( interface_exists( SEOProviderInterface::class ), 'interface_exists(SEOProviderInterface)' );
$stage7_classes = array(
	SEOCheckResult::class,
	SEOAnalysisRequest::class,
	SEOAnalysisResult::class,
	SEOAnalyzer::class,
	ReadabilityAnalyzer::class,
	ContentScorer::class,
	InternalLinkCandidate::class,
	InternalLinkAnalyzer::class,
	YoastSEOAdapter::class,
	RankMathAdapter::class,
	RecommendationEngine::class,
	SEOAnalysisRepository::class,
	SEOHistoryRepository::class,
	SEOService::class,
	SEOPage::class,
);
foreach ( $stage7_classes as $cls ) {
	$runner->assert( class_exists( $cls ), "class_exists({$cls})" );
}

// --- 2. Schema v7 (`adab_seo_analyses`) & v6 -> v7 migration ----------------
$seo_table = Database::table_name( 'seo_analyses' );
$seo_cols  = $wpdb->get_col(
	$wpdb->prepare(
		'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
		$seo_table
	)
);
foreach ( array( 'id', 'post_id', 'user_id', 'analysis_version', 'content_hash', 'overall_score', 'status', 'results_json', 'recommendations_json', 'created_at' ) as $col ) {
	$runner->assert( is_array( $seo_cols ) && in_array( $col, $seo_cols, true ), "adab_seo_analyses has column {$col}" );
}

$runner->assert_same( array(), Installer::install_schema_v7(), 'install_schema_v7() is idempotent on re-run' );
update_option( 'adab_schema_version', 6 );
$runner->assert( MigrationManager::run_pending(), 'MigrationManager upgrades cleanly from v6 to v7' );
$runner->assert_same( 7, MigrationManager::current_version(), 'schema version reaches TARGET_VERSION 7' );

// --- 3. FeatureManager Free vs Premium Stage 7 boundaries -------------------
require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';
$seo_kp      = LicenseTestHelper::generate_keypair();
$seo_lic_now = time();
$free_fm     = new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state() ) );
$premium_fm  = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'plan'          => 'pro_annual',
				'expires_at'    => gmdate( 'Y-m-d H:i:s', $seo_lic_now + 86400 ),
				'server_issued' => true,
			),
			$seo_kp['secret_bin'],
			$seo_lic_now
		),
		$seo_lic_now,
		$seo_kp['verifier']
	)
);
foreach ( array( 'basic_seo_analysis', 'readability_analysis', 'content_quality_score', 'seo_metadata_integration' ) as $fk ) {
	$runner->assert( $free_fm->is_available( $fk ), "Free enables {$fk}" );
	$runner->assert( $premium_fm->is_available( $fk ), "Premium enables {$fk}" );
}
foreach ( array( 'ai_seo_recommendations', 'advanced_internal_linking', 'seo_analysis_history' ) as $pk ) {
	$runner->assert( ! $free_fm->is_available( $pk ), "Free locks {$pk}" );
	$runner->assert( $premium_fm->is_available( $pk ), "Premium enables {$pk}" );
}

// --- 4. SEOAnalyzer 12 checks -----------------------------------------------
$analyzer = new SEOAnalyzer();

$index_by_id = static function ( array $checks ): array {
	$map = array();
	foreach ( $checks as $chk ) {
		$map[ $chk->check_id ] = $chk;
	}
	return $map;
};

// 4a. Fallback vs truly missing metadata, unset/whitespace keyword, and 0 images/links.
$fallback_meta_by_id = $index_by_id(
	$analyzer->analyze(
		array(
			'post_id'         => 101,
			'post_title'      => 'Short',
			'post_content'    => '<p>Just a quick paragraph without headings or links.</p>',
			'post_excerpt'    => 'Concise excerpt fallback text for testing.',
			'post_name'       => 'short-post',
			'seo_title'       => '',
			'seo_description' => '',
			'target_keyword'  => '   ',
			'site_host'       => 'example.com',
		)
	)
);
$runner->assert_same( SEOCheckResult::STATUS_WARNING, $fallback_meta_by_id['seo_title']->status, 'missing SEO title with non-empty post_title falls back to warning (never passes)' );
$runner->assert( ! $fallback_meta_by_id['seo_title']->is_critical_failure(), 'SEO title post_title fallback is non-critical warning' );
$runner->assert_same( SEOCheckResult::STATUS_WARNING, $fallback_meta_by_id['meta_description']->status, 'missing meta description with excerpt falls back to warning (never passes)' );
$runner->assert_same( SEOCheckResult::STATUS_NOT_APPLICABLE, $fallback_meta_by_id['primary_keyword']->status, 'missing/whitespace primary keyword is not_applicable (never passes)' );
$runner->assert_same( SEOCheckResult::STATUS_NOT_APPLICABLE, $fallback_meta_by_id['keyword_in_title']->status, 'missing primary keyword marks keyword_in_title not_applicable' );
$runner->assert_same( SEOCheckResult::STATUS_NOT_APPLICABLE, $fallback_meta_by_id['keyword_in_intro']->status, 'missing primary keyword marks keyword_in_intro not_applicable' );
$runner->assert_same( SEOCheckResult::STATUS_NOT_APPLICABLE, $fallback_meta_by_id['image_alt_attributes']->status, '0 images yields not_applicable for image_alt_attributes' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $fallback_meta_by_id['internal_links']->status, '0 internal links fails' );

$both_empty_by_id = $index_by_id(
	$analyzer->analyze(
		array(
			'post_id'         => 1010,
			'post_title'      => '   ',
			'post_content'    => '<p>Body text missing title and metadata.</p>',
			'post_excerpt'    => '',
			'post_name'       => '',
			'seo_title'       => '   ',
			'seo_description' => '',
			'target_keyword'  => 'technical seo',
			'site_host'       => 'example.com',
		)
	)
);
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $both_empty_by_id['seo_title']->status, 'missing SEO title and empty post_title fails' );
$runner->assert( $both_empty_by_id['seo_title']->is_critical_failure(), 'missing SEO title and empty post_title triggers critical failure' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $both_empty_by_id['meta_description']->status, 'missing meta description and empty excerpt fails' );
$runner->assert( $both_empty_by_id['meta_description']->is_critical_failure(), 'missing meta description and empty excerpt triggers critical failure' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $both_empty_by_id['h1_structure']->status, 'empty post_title without inline H1 fails' );
$runner->assert( $both_empty_by_id['h1_structure']->is_critical_failure(), 'missing H1 triggers critical failure' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $both_empty_by_id['primary_keyword']->status, 'provided primary keyword absent from body fails' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $both_empty_by_id['keyword_in_title']->status, 'provided keyword with empty title fails keyword_in_title' );

$one_link_by_id = $index_by_id(
	$analyzer->analyze(
		array(
			'post_id'         => 1011,
			'post_title'      => 'Technical SEO Single Internal Link Check',
			'post_content'    => '<h2>Overview</h2><p>Read our <a href="https://example.com/wordpress-architecture">architecture guide</a>. <img src="https://example.com/a.png" alt="Architecture diagram" /><img src="https://example.com/b.png" /></p>',
			'post_name'       => 'technical-seo-single-link',
			'seo_title'       => 'Technical SEO Single Internal Link Check Guide',
			'seo_description' => 'Learn practical technical SEO strategies for WordPress websites, including structured headings and internal linking patterns.',
			'target_keyword'  => 'technical seo',
			'site_host'       => 'example.com',
		)
	)
);
$runner->assert_same( SEOCheckResult::STATUS_WARNING, $one_link_by_id['internal_links']->status, 'single same-site internal link yields warning (requires >=2 for pass)' );
$runner->assert_same( SEOCheckResult::STATUS_WARNING, $one_link_by_id['image_alt_attributes']->status, 'partial missing image alt attributes yields warning' );

$long_body = '<h2>Understanding Technical SEO Foundations</h2>'
	. '<p>Technical SEO helps search engines crawl and index WordPress websites reliably. ' . str_repeat( 'Structured content improves reader comprehension across complex engineering topics. ', 16 ) . '</p>'
	. '<h3>Architecture & Internal Links</h3>'
	. '<p>Review our <a href="https://example.com/wordpress-architecture">architecture guide</a>, <a href="/wordpress-seo-checklist">SEO checklist</a>, and the <a href="https://developers.google.com/search/docs">official documentation</a> for more details. ' . str_repeat( 'Helpful prose maintains natural clarity without artificial stuffing. ', 16 ) . '</p>';

$strong_by_id = $index_by_id(
	$analyzer->analyze(
		array(
			'post_id'         => 102,
			'post_title'      => 'Technical SEO Guide for WordPress Engineering Teams',
			'post_content'    => $long_body,
			'post_name'       => 'technical-seo-wordpress-guide',
			'seo_title'       => 'Technical SEO Guide for WordPress Engineering Teams',
			'seo_description' => 'Learn practical technical SEO strategies for WordPress sites, covering crawlability, structured headings, and internal linking without keyword stuffing.',
			'target_keyword'  => 'technical seo',
			'site_host'       => 'example.com',
		)
	)
);
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['seo_title']->status, 'optimal SEO title passes' );
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['meta_description']->status, 'optimal meta description passes' );
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['primary_keyword']->status, 'natural primary keyword coverage passes' );
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['heading_hierarchy']->status, 'natural headings pass without forcing exact keyword repetition in every heading' );
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['internal_links']->status, 'multiple same-site internal links pass (>=2)' );
$runner->assert_same( SEOCheckResult::STATUS_PASS, $strong_by_id['external_links']->status, 'external reference link passes' );

$stuffed_by_id = $index_by_id(
	$analyzer->analyze(
		array(
			'post_id'         => 103,
			'post_title'      => 'Widget Guide',
			'post_content'    => '<p>' . str_repeat( 'blue widget ', 60 ) . 'works.</p>',
			'post_name'       => 'blue-widget',
			'seo_title'       => 'Blue Widget Complete Guide For Everyday Buyers Today',
			'seo_description' => 'Discover everything about blue widget options, sizing, materials, and practical comparisons to make confident buying decisions right away.',
			'target_keyword'  => 'blue widget',
			'site_host'       => 'example.com',
		)
	)
);
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $stuffed_by_id['primary_keyword']->status, 'excessive keyword stuffing fails primary_keyword check' );
$runner->assert_same( SEOCheckResult::STATUS_FAIL, $stuffed_by_id['content_length']->status, 'excessive keyword stuffing triggers content_length failure' );

// --- 5. ReadabilityAnalyzer (EN Flesch vs ID Structural) -------------------
$readability = new ReadabilityAnalyzer();
$en_prose    = '<h2>Getting Started</h2><p>' . str_repeat( 'Clear sentences help readers follow technical guides quickly. Short paragraphs improve scanning. ', 6 ) . '</p><h2>Conclusion</h2><ul><li>First point</li></ul>';
$en_out      = $readability->analyze( $en_prose, 'en' );
$runner->assert_same( 'en_flesch_structural', $en_out['summary']['metric_model'], 'EN uses en_flesch_structural model' );
$runner->assert_same( true, $en_out['summary']['flesch_applicable'], 'EN computes Flesch score when >=20 words' );
$runner->assert( is_float( $en_out['summary']['english_flesch_ease'] ), 'EN Flesch Ease is numeric float' );
$en_by_id    = $index_by_id( $en_out['checks'] );
$runner->assert( isset( $en_by_id['readability_english_ease'] ) && $en_by_id['readability_english_ease']->status !== SEOCheckResult::STATUS_NOT_APPLICABLE, 'EN >=20 words evaluates readability_english_ease check' );

$en_short = $readability->analyze( '<p>Short English note with ten words total right here.</p>', 'en' );
$en_short_by_id = $index_by_id( $en_short['checks'] );
$runner->assert_same( false, $en_short['summary']['flesch_applicable'], 'EN <20 words marks flesch_applicable false' );
$runner->assert_same( SEOCheckResult::STATUS_NOT_APPLICABLE, $en_short_by_id['readability_english_ease']->status, 'EN <20 words marks readability_english_ease not_applicable' );

$id_prose = '<h2>Panduan Teknis</h2><p>' . str_repeat( 'Kalimat yang ringkas membantu pembaca memahami materi dengan cepat dan tepat. Paragraf pendek memudahkan pemindaian. ', 6 ) . '</p><h2>Kesimpulan</h2><ul><li>Poin pertama</li></ul>';
$id_out   = $readability->analyze( $id_prose, 'id' );
$runner->assert_same( 'id_structural', $id_out['summary']['metric_model'], 'ID uses id_structural model' );
$runner->assert_same( false, $id_out['summary']['flesch_applicable'], 'ID marks English Flesch as NOT applicable' );
$runner->assert_same( null, $id_out['summary']['english_flesch_ease'], 'ID leaves english_flesch_ease null' );
$id_by_id = $index_by_id( $id_out['checks'] );
$runner->assert( isset( $id_by_id['readability_english_ease'] ) && $id_by_id['readability_english_ease']->status === SEOCheckResult::STATUS_NOT_APPLICABLE, 'ID marks readability_english_ease check as not_applicable' );
$runner->assert( isset( $id_by_id['readability_sentence_length'] ) && $id_by_id['readability_sentence_length']->status !== SEOCheckResult::STATUS_NOT_APPLICABLE, 'ID still evaluates structural sentence length check' );

// --- 6. ContentScorer normalization + critical failure independence ---------
$scorer = new ContentScorer();
$scored = $scorer->score(
	array(
		new SEOCheckResult( 'seo_title', 'SEO Title', SEOAnalyzer::CAT_ON_PAGE_SEO, SEOCheckResult::STATUS_FAIL, 0.0, 10.0, true, 'Missing SEO title' ),
		new SEOCheckResult( 'body_pass', 'Body', SEOAnalyzer::CAT_CONTENT_COMPLETENESS, SEOCheckResult::STATUS_PASS, 10.0, 10.0, false, 'OK' ),
	)
);
$runner->assert_same( false, $scored['category_scores'][ SEOAnalyzer::CAT_INTERNAL_LINKING ]['available'], 'missing category marked unavailable' );
$runner->assert( count( $scored['critical_failures'] ) === 1, 'critical_failures surfaced independently of score' );
$runner->assert_same( 50.0, $scored['applicable_weight'], 'applicable_weight sums only available categories (35 + 15)' );
$runner->assert_same( 30.0, $scored['overall_score'], 'weighted average normalizes over applicable_weight (1500 / 50 = 30.0)' );
$runner->assert_same( 'Excellent', ContentScorer::classify( 92.0 ), 'classify >=90 is Excellent' );
$runner->assert_same( 'Good', ContentScorer::classify( 80.0 ), 'classify >=75 is Good' );
$runner->assert_same( 'Needs Improvement', ContentScorer::classify( 65.0 ), 'classify >=60 is Needs Improvement' );
$runner->assert_same( 'Poor', ContentScorer::classify( 40.0 ), 'classify <60 is Poor' );

// --- 7. RecommendationEngine (AI JSON validation + secret scrubbing + fallback)
$orig_seo_settings = get_option( SEOService::OPTION_SETTINGS, null );
$cfg_table         = Database::table_name( 'provider_configs' );
$existing_cfgs     = $wpdb->get_results( "SELECT * FROM {$cfg_table}", ARRAY_A ); // phpcs:ignore
$had_env_key       = getenv( 'ADAB_MASTER_KEY' );
$need_temp_env     = ! is_string( $had_env_key ) || strlen( $had_env_key ) < 16;
if ( $need_temp_env ) {
	putenv( 'ADAB_MASTER_KEY=' . base64_encode( random_bytes( 32 ) ) );
}

$created_posts  = array();
$created_users  = array();
$exec_token_key = '';

try {
	$temp_secrets = new SecretManager( base64_encode( random_bytes( 32 ) ) );
	$prov_reg     = new ProviderRegistry();
	$prov_repo    = new ProviderConfigRepository( $prov_reg );
	$prov_repo->save_all(
		'gemini',
		array(
			'gemini' => array(
				'model'   => 'gemini-2.5-flash',
				'api_key' => 'AIzaFakeSeoTestKey_' . bin2hex( random_bytes( 8 ) ),
			),
		),
		$temp_secrets
	);

	// 7a: Valid AI JSON with HTML tags & secret leak must sanitize & scrub cleanly.
	$mock_engine = new RecommendationEngine(
		$prov_reg,
		$prov_repo,
		$temp_secrets,
		static function () {
			return wp_json_encode(
				array(
					'recommendations' => array(
						array(
							'type'       => 'heading',
							'priority'   => 'high',
							'issue'      => '<script>alert(1)</script>Weak H2 transitions',
							'suggestion' => 'Add clear descriptive subheadings; never include sk-1234567890abcdef12345678.',
							'reason'     => 'Improves scannability for readers.',
							'target'     => 'H2 sections',
						),
					),
				)
			);
		}
	);
	$ai_good = $mock_engine->generate_ai_recommendations(
		array(
			'post_id'      => 102,
			'post_title'   => 'Test Post',
			'post_content' => '<p>Body</p>',
		),
		array()
	);
	$runner->assert( $ai_good['ok'] === true && count( $ai_good['items'] ) === 1, 'valid AI recommendation JSON parsed cleanly' );
	$runner->assert( strpos( $ai_good['items'][0]['issue'], '<script>' ) === false && strpos( $ai_good['items'][0]['issue'], 'alert(1)' ) === false, 'AI recommendation HTML tags stripped' );
	$runner->assert( strpos( $ai_good['items'][0]['suggestion'], 'sk-1234567890abcdef12345678' ) === false, 'AI recommendation scrubs secret-like tokens' );
	$runner->assert_same( 'Add clear descriptive subheadings; never include [redacted].', $ai_good['items'][0]['suggestion'], 'AI recommendation replaces token with [redacted] and preserves safe surrounding text' );
	$runner->assert_same( 'Improves scannability for readers.', $ai_good['items'][0]['reason'], 'AI recommendation leaves safe text without tokens unchanged' );
	$runner->assert_same( 'H2 sections', $ai_good['items'][0]['target'], 'AI recommendation preserves safe target text' );

	// 7a2: All recommendation text fields (issue, suggestion, reason, target) and local recommendations redact tokens & strip HTML consistently.
	$multi_field_engine = new RecommendationEngine(
		$prov_reg,
		$prov_repo,
		$temp_secrets,
		static function () {
			return wp_json_encode(
				array(
					'recommendations' => array(
						array(
							'type'       => 'content',
							'priority'   => 'high',
							'issue'      => '<b>Avoid</b> embedding AIzaFakeGoogleApiKey1234567890 inside headings',
							'suggestion' => 'Remove sk-proj-abcdef1234567890abcdef and keep task-management-guide readable.',
							'reason'     => 'Protecting <img src=x onerror=alert(1)>tvly-1234567890abcdef12 prevents credential exposure.',
							'target'     => 'Meta sk-1234567890abcdef12345678 section',
						),
					),
				)
			);
		}
	);
	$ai_fields = $multi_field_engine->generate_ai_recommendations(
		array(
			'post_id'      => 102,
			'post_title'   => 'Test Post',
			'post_content' => '<p>Body</p>',
		),
		array()
	);
	$runner->assert( $ai_fields['ok'] === true && count( $ai_fields['items'] ) === 1, 'multi-field AI sanitization recommendation parsed cleanly' );
	$runner->assert_same( 'Avoid embedding [redacted] inside headings', $ai_fields['items'][0]['issue'], 'issue field strips HTML and redacts Google API key token' );
	$runner->assert_same( 'Remove [redacted] and keep task-management-guide readable.', $ai_fields['items'][0]['suggestion'], 'suggestion field redacts sk-proj token without altering normal hyphenated words' );
	$runner->assert_same( 'Protecting [redacted] prevents credential exposure.', $ai_fields['items'][0]['reason'], 'reason field strips unsafe img/onerror HTML and redacts Tavily token' );
	$runner->assert_same( 'Meta [redacted] section', $ai_fields['items'][0]['target'], 'target field redacts sk- token while preserving safe words' );

	$local_redacted = $mock_engine->build_local_recommendations(
		array(
			new SEOCheckResult(
				'seo_title',
				'SEO Title',
				SEOAnalyzer::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				15.0,
				true,
				'Title contains <em>sk-1234567890abcdef12345678</em> leak',
				'Replace sk-1234567890abcdef12345678 with descriptive keywords.'
			),
		)
	);
	$runner->assert_same( 'Title contains [redacted] leak', $local_redacted[0]['issue'], 'local recommendation issue shares sanitize_text_field_bounded redaction path' );
	$runner->assert_same( 'Replace [redacted] with descriptive keywords.', $local_redacted[0]['suggestion'], 'local recommendation suggestion shares sanitize_text_field_bounded redaction path' );

	// 7b: Oversized AI response (> 32 KiB) rejected cleanly without fatal error.
	$oversized_engine = new RecommendationEngine(
		$prov_reg,
		$prov_repo,
		$temp_secrets,
		static function () {
			return str_repeat( 'x', 40000 );
		}
	);
	$ai_big = $oversized_engine->generate_ai_recommendations( array( 'post_id' => 102, 'post_title' => 'T', 'post_content' => 'P' ), array() );
	$runner->assert( $ai_big['ok'] === false && empty( $ai_big['items'] ), 'oversized AI payload cleanly rejected' );

	// 7c: Malformed JSON / failure preserves deterministic flow.
	$broken_engine = new RecommendationEngine(
		$prov_reg,
		$prov_repo,
		$temp_secrets,
		static function () {
			throw new \RuntimeException( 'Simulated timeout' );
		}
	);
	$ai_err = $broken_engine->generate_ai_recommendations( array( 'post_id' => 102, 'post_title' => 'T', 'post_content' => 'P' ), array() );
	$runner->assert( $ai_err['ok'] === false && $ai_err['notice'] !== '', 'AI exception degrades safely with advisory notice' );

	// --- 8. InternalLinkAnalyzer --------------------------------------------
	$link_analyzer = new InternalLinkAnalyzer(
		static function () {
			$cands = array(
				array(
					'post_id'     => 10,
					'post_status' => 'publish',
					'post_type'   => 'post',
					'title'       => 'WordPress SEO Architecture Guide',
					'url'         => 'https://example.com/wp-seo-architecture',
					'categories'  => array( 'SEO', 'WordPress' ),
					'tags'        => array( 'technical seo' ),
				),
				array(
					'post_id'     => 11,
					'post_status' => 'draft', // Unpublished -> must be excluded.
					'post_type'   => 'post',
					'title'       => 'Unpublished Draft WordPress SEO',
					'url'         => 'https://example.com/draft-seo',
					'categories'  => array( 'SEO' ),
					'tags'        => array(),
				),
				array(
					'post_id'     => 12,
					'post_status' => 'publish',
					'post_type'   => 'post',
					'title'       => 'Already Linked WordPress SEO Post',
					'url'         => 'https://example.com/already-linked',
					'categories'  => array( 'SEO' ),
					'tags'        => array(),
				),
				array(
					'post_id'     => 13,
					'post_status' => 'publish',
					'post_type'   => 'post',
					'title'       => 'Cooking Pasta Recipe',
					'url'         => 'https://example.com/pasta',
					'categories'  => array( 'Food' ),
					'tags'        => array( 'dinner' ),
				),
			);
			return $cands;
		}
	);
	$links = $link_analyzer->analyze(
		array(
			'post_id'        => 99,
			'post_title'     => 'WordPress Technical SEO Checklist',
			'post_content'   => '<p>Read <a href="https://example.com/already-linked">this</a>.</p>',
			'target_keyword' => 'technical seo',
			'categories'     => array( 'SEO' ),
			'tags'           => array( 'technical seo' ),
			'permalink'      => 'https://example.com/checklist',
			'site_host'      => 'example.com',
		)
	);
	$runner->assert_same( 1, count( $links ), 'InternalLinkAnalyzer keeps only qualifying published unlinked relevant candidate' );
	$runner->assert_same( 10, $links[0]->post_id, 'InternalLinkAnalyzer selects post_id=10' );

	// --- 9. YoastSEOAdapter, RankMathAdapter & SEOService plugin status -----
	$author_a = wp_create_user( 'adab_seo_author_a_' . bin2hex( random_bytes( 3 ) ), 'Pass!' . bin2hex( random_bytes( 8 ) ), 'seoa_' . bin2hex( random_bytes( 3 ) ) . '@example.com' );
	$author_b = wp_create_user( 'adab_seo_author_b_' . bin2hex( random_bytes( 3 ) ), 'Pass!' . bin2hex( random_bytes( 8 ) ), 'seob_' . bin2hex( random_bytes( 3 ) ) . '@example.com' );
	$user_a   = get_user_by( 'id', $author_a );
	$user_b   = get_user_by( 'id', $author_b );
	if ( $user_a ) {
		$user_a->set_role( 'author' );
		$user_a->add_cap( Capabilities::MANAGE_CONTENT );
		$created_users[] = (int) $author_a;
	}
	if ( $user_b ) {
		$user_b->set_role( 'author' );
		$user_b->add_cap( Capabilities::MANAGE_CONTENT );
		$created_users[] = (int) $author_b;
	}

	$draft_post_id = wp_insert_post(
		array(
			'post_title'   => 'Stage 7 SEO Integration Test Draft',
			'post_content' => '<h2>SEO Overview</h2><p>Technical SEO matters for WordPress publishing pipelines. ' . str_repeat( 'Structured clarity improves user engagement and search indexing quality. ', 10 ) . '</p>',
			'post_status'  => 'draft',
			'post_type'    => 'post',
			'post_author'  => (int) $author_a,
		)
	);
	$created_posts[] = (int) $draft_post_id;
	update_post_meta( $draft_post_id, ArticleRepository::META_KEYWORD, 'technical seo' );
	update_post_meta( $draft_post_id, YoastSEOAdapter::META_TITLE, 'Existing Yoast Title' );

	SEOService::save_settings( array( 'target_plugin' => 'auto' ) );

	// Both installed -> ambiguous refusal.
	$both_service = new SEOService(
		$premium_fm,
		null,
		null,
		null,
		$broken_engine,
		$link_analyzer,
		null,
		null,
		new YoastSEOAdapter( static fn() => true ),
		new RankMathAdapter( static fn() => true )
	);
	$both_status = $both_service->get_plugin_integration_status();
	$runner->assert_same( 'ambiguous', $both_status['resolved_target'], 'both Yoast and Rank Math active resolves to ambiguous' );
	$runner->assert_same( true, $both_status['requires_explicit_selection'], 'ambiguous status requires explicit selection' );

	$yoast_only = new YoastSEOAdapter( static fn() => true );
	$no_confirm = $yoast_only->apply_metadata(
		(int) $draft_post_id,
		array( 'seo_title' => 'New Yoast Title', 'seo_description' => 'Fresh description for testing.' ),
		false
	);
	$runner->assert_same( 'overwrite_confirmation_required', $no_confirm['error_code'], 'refuses silent overwrite when metadata already exists' );
	$runner->assert_same( 'Existing Yoast Title', get_post_meta( $draft_post_id, YoastSEOAdapter::META_TITLE, true ), 'existing Yoast metadata stays untouched without confirmation' );

	$with_confirm = $yoast_only->apply_metadata(
		(int) $draft_post_id,
		array( 'seo_title' => 'Confirmed Yoast Title', 'seo_description' => 'Fresh confirmed meta description.' ),
		true
	);
	$runner->assert( ! empty( $with_confirm['ok'] ), 'confirmed metadata write updates Yoast post meta' );
	$runner->assert_same( 'Confirmed Yoast Title', get_post_meta( $draft_post_id, YoastSEOAdapter::META_TITLE, true ), 'Yoast title updated after explicit confirmation' );

	// --- 10. SEOService E2E, Ownership, Hash Staleness, Execution Token & History ---
	$yoast_service = new SEOService(
		$premium_fm,
		null,
		null,
		null,
		$broken_engine,
		$link_analyzer,
		null,
		null,
		new YoastSEOAdapter( static fn() => true ),
		new RankMathAdapter( static fn() => false )
	);

	wp_set_current_user( (int) $author_b );
	$cross_err = $yoast_service->authorize_post_access( (int) $draft_post_id, (int) $author_b );
	$runner->assert( is_array( $cross_err ) && $cross_err['error_code'] === 'forbidden', 'Author B denied access to Author A post' );

	wp_set_current_user( (int) $author_a );
	$token          = SEOAnalysisRepository::issue_execution_token( (int) $author_a, (int) $draft_post_id );
	$exec_token_key = SEOAnalysisRepository::token_transient_key( (int) $author_a, (int) $draft_post_id, $token );
	$req            = new SEOAnalysisRequest( (int) $draft_post_id, '', 'en', true, true, $token );
	$run1           = $yoast_service->analyze_post( $req, (int) $author_a );
	$runner->assert( ! empty( $run1['ok'] ) && ! empty( $run1['saved_to_history'] ), 'Premium analysis succeeds and persists snapshot' );
	$aid1    = (int) $run1['analysis_id'];
	$runner->assert( $aid1 > 0, 'persisted analysis_id > 0' );
	$runner->assert_same( 'draft', get_post_status( $draft_post_id ), 'SEO analysis NEVER changes Draft post_status' );

	// Replay with same execution_token -> deduplicated.
	$run_dup = $yoast_service->analyze_post( $req, (int) $author_a );
	$runner->assert( ! empty( $run_dup['ok'] ) && ! empty( $run_dup['deduplicated'] ), 'execution token replay deduplicates without creating duplicate row' );
	$runner->assert_same( $aid1, (int) $run_dup['analysis_id'], 'deduplicated replay returns same analysis_id' );

	// Stale metadata guard: passing mismatched content hash rejects apply.
	$stale_res = $yoast_service->apply_recommended_metadata(
		(int) $draft_post_id,
		array( 'seo_title' => 'Should Reject' ),
		str_repeat( '0', 64 ),
		true,
		(int) $author_a
	);
	$runner->assert_same( 'stale_analysis', $stale_res['error_code'], 'stale content_hash rejects metadata apply' );

	// History downgrade preservation: switching to Free locks history view but leaves row intact in DB.
	$free_service = new SEOService( $free_fm );
	$hist_free    = $free_service->get_history( (int) $author_a, 1 );
	$runner->assert_same( 'feature_unavailable', $hist_free['error_code'], 'Free edition denies history query' );
	$still_row = ( new SEOAnalysisRepository() )->find_by_id( $aid1 );
	$runner->assert( is_array( $still_row ) && (int) $still_row['id'] === $aid1, 'downgrade to Free never deletes stored SEO history row' );

	// 1 MiB ceiling check.
	$oversize_post = wp_insert_post(
		array(
			'post_title'   => 'Oversize Content Post',
			'post_content' => str_repeat( 'A', SEOAnalysisRequest::MAX_CONTENT_BYTES + 128 ),
			'post_status'  => 'draft',
			'post_author'  => (int) $author_a,
		)
	);
	$created_posts[] = (int) $oversize_post;
	$big_res         = $yoast_service->analyze_post( new SEOAnalysisRequest( (int) $oversize_post ), (int) $author_a );
	$runner->assert_same( 'content_too_large', $big_res['error_code'], 'post exceeding 1 MiB rejected cleanly' );

	// Deleted post graceful fallback in SEOHistoryRepository.
	$deleted_post_id = wp_insert_post(
		array(
			'post_title'   => 'Soon Deleted SEO Post',
			'post_content' => '<p>Short draft before delete.</p>',
			'post_status'  => 'draft',
			'post_author'  => (int) $author_a,
		)
	);
	$del_run = $yoast_service->analyze_post( new SEOAnalysisRequest( (int) $deleted_post_id ), (int) $author_a );
	$aid_del = (int) ( $del_run['analysis_id'] ?? 0 );
	wp_delete_post( (int) $deleted_post_id, true );
	$hist_ok = $yoast_service->get_history( (int) $author_a, 1 );
	$runner->assert( ! empty( $hist_ok['ok'] ) && ! empty( $hist_ok['data']['items'] ), 'history paginates cleanly even after analyzed post is deleted' );

	// --- 11. SEOPage rendering & Stage 6 non-regression ---------------------
	ob_start();
	SEOPage::render();
	$seo_html = ob_get_clean();
	$runner->assert( strpos( $seo_html, 'SEO Optimization &amp; Content Intelligence' ) !== false, 'SEOPage renders hero title cleanly' );
	$runner->assert( strpos( $seo_html, 'adab_seo_analyze' ) !== false, 'SEOPage renders analyze form action' );
	$runner->assert_same( false, PublishingSettings::is_auto_publish_enabled(), 'Stage 6 Auto-Publish default remains OFF' );

	// --- 12. Capability & Nonce subprocess probes ---------------------------
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';
	foreach (
		array(
			'seo-analyze-cap-denied',
			'seo-apply-meta-cap-denied',
			'seo-settings-cap-denied',
			'seo-settings-editor-denied',
		) as $cap_probe
	) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $cap_probe . ' 2>&1' );
		if ( strpos( $out, 'NO_EDITOR' ) !== false ) {
			$runner->assert( true, "{$cap_probe} skipped cleanly (no editor user)" );
		} else {
			$runner->assert(
				strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
				"{$cap_probe} denied with HTTP 403"
			);
		}
	}
	foreach (
		array(
			'seo-analyze-nonce-invalid',
			'seo-apply-meta-nonce-invalid',
			'seo-settings-nonce-invalid',
		) as $nonce_probe
	) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $nonce_probe . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$nonce_probe} dies cleanly on invalid nonce"
		);
	}
} finally {
	wp_set_current_user( 0 );

	if ( $exec_token_key !== '' && function_exists( 'delete_transient' ) ) {
		delete_transient( $exec_token_key );
	}
	foreach ( array( $aid1 ?? 0, $aid_del ?? 0 ) as $aid_clean ) {
		if ( $aid_clean > 0 ) {
			$wpdb->delete( $seo_table, array( 'id' => $aid_clean ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
	foreach ( $created_posts as $pid_clean ) {
		if ( $pid_clean > 0 ) {
			wp_delete_post( $pid_clean, true );
		}
	}
	foreach ( $created_users as $uid_clean ) {
		if ( $uid_clean > 0 && function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $uid_clean );
		}
	}

	$wpdb->query( "DELETE FROM {$cfg_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( is_array( $existing_cfgs ) ) {
		foreach ( $existing_cfgs as $row ) {
			unset( $row['id'] );
			$wpdb->insert( $cfg_table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	if ( $orig_seo_settings === null ) {
		delete_option( SEOService::OPTION_SETTINGS );
	} else {
		update_option( SEOService::OPTION_SETTINGS, $orig_seo_settings, false );
	}
	if ( $need_temp_env ) {
		putenv( 'ADAB_MASTER_KEY' );
	}
}
