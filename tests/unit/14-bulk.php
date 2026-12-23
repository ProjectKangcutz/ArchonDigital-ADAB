<?php
/**
 * Stage 5 Bulk Generation & Batch Processing Suite:
 * - Class autoloading & Schema v5 + v4->v5 migration & idempotency
 * - BulkRequest validation, deduplication, fail-all bounds, deterministic topics
 * - K-07 PreflightChecker independent timestamp fallback, elapsed_unknown, SAPI & stale math
 * - Final Closure 7-state Transaction State Machine + 2-connection COMMIT ambiguity (Cases 1–4)
 * - K-05 Lost Lease non-destructive preservation, Late Draft Gate B adoption, Gate C Quarantine,
 *   article_ownership_conflict, extra late draft reconciliation, 3-phase Stale Recovery
 * - K-06 Advisory lock `skipped_locked` [60, 180]s backoff & Watchdog >= 375s & cron clearing
 * - H-06 Cancel lifecycle (`cancelling -> cancelled` only when `processing==0 && queued==0`)
 * - End-to-end AI-Only & Web Research batches, fail-closed Tavily, Pause/Resume, Manual Retry,
 *   ownership authorization, BulkPage rendering, and capability/nonce/HTTP-method probes.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\BulkPage;
use ArchonDigital\AutoBlog\Bulk\BatchCronDispatcher;
use ArchonDigital\AutoBlog\Bulk\BatchRepository;
use ArchonDigital\AutoBlog\Bulk\BatchService;
use ArchonDigital\AutoBlog\Bulk\BatchTxExecutor;
use ArchonDigital\AutoBlog\Bulk\BatchWorker;
use ArchonDigital\AutoBlog\Bulk\BulkRequest;
use ArchonDigital\AutoBlog\Bulk\JobRepository;
use ArchonDigital\AutoBlog\Bulk\PreflightChecker;
use ArchonDigital\AutoBlog\Bulk\TransactionIndeterminateException;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\Providers\GeminiProvider;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Research\KeywordAnalyzer;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;
use ArchonDigital\AutoBlog\Research\TavilyProvider;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '14 Stage 5 Bulk Generation & Transaction Safety' );

global $wpdb;

// --- 1. Autoloading ---------------------------------------------------------
$stage5_classes = array(
	TransactionIndeterminateException::class,
	BatchTxExecutor::class,
	BulkRequest::class,
	PreflightChecker::class,
	BatchRepository::class,
	JobRepository::class,
	BatchCronDispatcher::class,
	BatchWorker::class,
	BatchService::class,
	BulkPage::class,
);
foreach ( $stage5_classes as $cls ) {
	$runner->assert( class_exists( $cls ), "class_exists({$cls})" );
}

// --- 2. Schema v5 columns, indexes, & v4 -> v5 migration --------------------
$batches_table  = Database::table_name( 'batches' );
$jobs_table     = Database::table_name( 'jobs' );
$research_table = Database::table_name( 'research_sources' );
$articles_table = Database::table_name( 'articles' );
$versions_table = Database::table_name( 'article_versions' );
$usage_table    = Database::table_name( 'usage_logs' );
$logs_table     = Database::table_name( 'logs' );
$keywords_table = Database::table_name( 'keywords' );
$cfg_table      = Database::table_name( 'provider_configs' );

$get_cols = static function ( string $table ) use ( $wpdb ): array {
	$cols = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
			$table
		)
	);
	return is_array( $cols ) ? $cols : array();
};

$batch_cols = $get_cols( $batches_table );
foreach ( array( 'user_id', 'cancelled_jobs' ) as $col ) {
	$runner->assert( in_array( $col, $batch_cols, true ), "adab_batches has column {$col}" );
}
$job_cols = $get_cols( $jobs_table );
foreach ( array( 'article_id', 'locked_by', 'locked_at', 'error_code', 'payload_json' ) as $col ) {
	$runner->assert( in_array( $col, $job_cols, true ), "adab_jobs has column {$col}" );
}
$res_cols = $get_cols( $research_table );
$runner->assert( in_array( 'job_id', $res_cols, true ), 'adab_research_sources has column job_id' );

$v5_msgs = Installer::install_schema_v5();
$runner->assert_same( array(), $v5_msgs, 'install_schema_v5() is idempotent on re-run' );

update_option( 'adab_schema_version', 4 );
$runner->assert( MigrationManager::run_pending(), 'MigrationManager upgrades cleanly from v4 to v5' );
$runner->assert_same( MigrationManager::TARGET_VERSION, MigrationManager::current_version(), 'schema version reaches TARGET_VERSION 5' );

// --- 3. BulkRequest validation, deduplication, & deterministic topic --------
$valid_tok = hash( 'sha256', 'bulk-req-test-' . bin2hex( random_bytes( 4 ) ) );

try {
	BulkRequest::from_array( array( 'keywords' => "   \n  \n", 'batch_token' => $valid_tok ) );
	$runner->assert( false, 'BulkRequest rejects empty/whitespace keywords' );
} catch ( \InvalidArgumentException $e ) {
	$runner->assert( true, 'BulkRequest rejects empty/whitespace keywords' );
}

try {
	BulkRequest::from_array( array( 'keywords' => "valid keyword\nx", 'batch_token' => $valid_tok ) );
	$runner->assert( false, 'BulkRequest fails all if any line is 1 char' );
} catch ( \InvalidArgumentException $e ) {
	$runner->assert( true, 'BulkRequest fails all if any line is 1 char' );
}

try {
	BulkRequest::from_array( array( 'keywords' => str_repeat( 'a', 121 ), 'batch_token' => $valid_tok ) );
	$runner->assert( false, 'BulkRequest fails all if any line is >120 chars' );
} catch ( \InvalidArgumentException $e ) {
	$runner->assert( true, 'BulkRequest fails all if any line is >120 chars' );
}

$over_50 = array();
for ( $i = 1; $i <= 51; $i++ ) {
	$over_50[] = "seo topic keyword {$i}";
}
try {
	BulkRequest::from_array( array( 'keywords' => implode( "\n", $over_50 ), 'batch_token' => $valid_tok ) );
	$runner->assert( false, 'BulkRequest rejects >50 unique keywords' );
} catch ( \InvalidArgumentException $e ) {
	$runner->assert( true, 'BulkRequest rejects >50 unique keywords' );
}

$exact_50 = array_slice( $over_50, 0, 50 );
$req_50   = BulkRequest::from_array( array( 'keywords' => implode( "\n", $exact_50 ), 'batch_token' => $valid_tok ) );
$runner->assert_same( 50, count( $req_50->items ), 'BulkRequest accepts exactly 50 unique keywords' );

$dedup_req_id = BulkRequest::from_array(
	array(
		'batch_name'  => 'Dedup ID Test',
		'keywords'    => "  WordPress   SEO \nwordpress seo\nCore Web Vitals\n\nCORE WEB VITALS",
		'language'    => 'id',
		'batch_token' => $valid_tok,
	)
);
$runner->assert_same( 2, count( $dedup_req_id->items ), 'BulkRequest deduplicates via KeywordAnalyzer::normalize() SHA-256' );
$runner->assert_same( 2, $dedup_req_id->deduplicated_count, 'BulkRequest tracks deduplicated count' );
$runner->assert_same( 'Artikel: WordPress SEO', $dedup_req_id->items[0]['topic'], 'BulkRequest derives Artikel: prefix for id' );
$runner->assert_same( hash( 'sha256', KeywordAnalyzer::normalize( 'WordPress SEO' ) ), $dedup_req_id->items[0]['keyword_hash'], 'BulkRequest stores SHA-256 keyword_hash' );

$dedup_req_en = BulkRequest::from_array(
	array(
		'keywords'    => 'Core Web Vitals',
		'language'    => 'en',
		'batch_token' => $valid_tok,
	)
);
$runner->assert_same( 'Guide: Core Web Vitals', $dedup_req_en->items[0]['topic'], 'BulkRequest derives Guide: prefix for en' );

try {
	BulkRequest::from_array( array( 'keywords' => 'valid keyword', 'batch_token' => 'short-token' ) );
	$runner->assert( false, 'BulkRequest rejects non-64-hex batch_token' );
} catch ( \InvalidArgumentException $e ) {
	$runner->assert( true, 'BulkRequest rejects non-64-hex batch_token' );
}

// --- 4. K-07 PreflightChecker independent fallbacks & windows ---------------
$prev_req_float = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
$prev_req_time  = $_SERVER['REQUEST_TIME'] ?? null;
$now_ts         = 1700000100.0;

$_SERVER['REQUEST_TIME_FLOAT'] = $now_ts - 5.0;
$_SERVER['REQUEST_TIME']       = (int) ( $now_ts - 10 );
$pf_fallback_float = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'    => GenerationRequest::MODE_AI_ONLY,
		'llm_timeout'        => 30,
		'now'                => $now_ts,
		'request_start'      => -10, // Present but invalid! Must fall back to REQUEST_TIME_FLOAT.
		'max_execution_time' => 120,
		'sapi'               => 'fpm-fcgi',
	)
);
$runner->assert_same( 'request_time_float', $pf_fallback_float['time_source'], 'K-07 falls back independently to REQUEST_TIME_FLOAT when injected request_start is invalid' );
$runner->assert( $pf_fallback_float['ok'] && abs( (float) $pf_fallback_float['elapsed_seconds'] - 5.0 ) < 0.01, 'K-07 computes elapsed from fallback REQUEST_TIME_FLOAT' );

$_SERVER['REQUEST_TIME_FLOAT'] = $now_ts + 50.0; // Invalid (> $now) -> must fall back to REQUEST_TIME!
$_SERVER['REQUEST_TIME']       = (int) ( $now_ts - 12 );
$pf_fallback_time = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'    => GenerationRequest::MODE_AI_ONLY,
		'llm_timeout'        => 30,
		'now'                => $now_ts,
		'request_start'      => 'not-a-timestamp',
		'max_execution_time' => 120,
		'sapi'               => 'fpm-fcgi',
	)
);
$runner->assert_same( 'request_time', $pf_fallback_time['time_source'], 'K-07 falls back independently to REQUEST_TIME when REQUEST_TIME_FLOAT is future/invalid' );

// All time sources invalid -> blocked_elapsed_unknown when max_execution_time > 0.
$pf_unknown_blocked = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'        => GenerationRequest::MODE_AI_ONLY,
		'llm_timeout'            => 30,
		'now'                    => $now_ts,
		'request_start'          => 0,
		'use_server_superglobal' => false,
		'max_execution_time'     => 120,
		'sapi'                   => 'fpm-fcgi',
	)
);
$runner->assert( ! $pf_unknown_blocked['ok'] && $pf_unknown_blocked['verdict'] === 'blocked_elapsed_unknown', 'K-07 blocks when elapsed is unknown and max_execution_time > 0' );

$pf_insufficient = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'    => GenerationRequest::MODE_WEB_RESEARCH,
		'llm_timeout'        => 30,
		'research_timeout'   => 30,
		'now'                => $now_ts,
		'request_start'      => $now_ts - 50.0,
		'max_execution_time' => 100, // remaining 50s < required 75s (30+30+15)
		'sapi'               => 'fpm-fcgi',
	)
);
$runner->assert( ! $pf_insufficient['ok'] && $pf_insufficient['verdict'] === 'blocked_insufficient_time', 'K-07 blocks when remaining PHP time < required window' );
$runner->assert_same( 75, $pf_insufficient['required_window_seconds'], 'K-07 Web Research required window = research+llm+15' );
$runner->assert_same( 360, $pf_insufficient['effective_stale_threshold'], 'K-07 enforces MIN_STALE_THRESHOLD >= 360' );

$pf_max = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'    => GenerationRequest::MODE_WEB_RESEARCH,
		'llm_timeout'        => 120,
		'research_timeout'   => 60,
		'now'                => $now_ts,
		'request_start'      => $now_ts - 1.0,
		'max_execution_time' => 0,
		'sapi'               => 'cli',
	)
);
$runner->assert_same( 'cli_external_limits_only', $pf_max['verdict'], 'K-07 classifies max_execution_time=0 on CLI as cli_external_limits_only' );
$runner->assert_same( 195, $pf_max['required_window_seconds'], 'K-07 Web Research max required window = 60+120+15 = 195' );
$runner->assert_same( 360, $pf_max['effective_stale_threshold'], 'K-07 effective stale threshold = max(360, 210+150) = 360' );
$runner->assert_same( 375, $pf_max['watchdog_delay_seconds'], 'K-07 watchdog delay = effective_stale + 15' );
$runner->assert( $pf_max['locked_backoff_seconds'] >= 60 && $pf_max['locked_backoff_seconds'] <= 180, 'K-06 locked backoff clamped in [60, 180]' );

$pf_web_zero = PreflightChecker::evaluate_preflight(
	array(
		'generation_mode'    => GenerationRequest::MODE_AI_ONLY,
		'now'                => $now_ts,
		'request_start'      => $now_ts - 1.0,
		'max_execution_time' => 0,
		'sapi'               => 'fpm-fcgi',
	)
);
$runner->assert_same( 'warning_unknown_web_limits', $pf_web_zero['verdict'], 'K-07 warns on max_execution_time=0 on Web SAPI instead of assuming infinite runtime' );

if ( $prev_req_float !== null ) {
	$_SERVER['REQUEST_TIME_FLOAT'] = $prev_req_float;
} else {
	unset( $_SERVER['REQUEST_TIME_FLOAT'] );
}
if ( $prev_req_time !== null ) {
	$_SERVER['REQUEST_TIME'] = $prev_req_time;
} else {
	unset( $_SERVER['REQUEST_TIME'] );
}

// --- Setup isolated mock providers & environment for TX/Worker/E2E tests ---
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
$admin_id = $admins ? (int) $admins[0]->ID : 1;

// Ensure we also test non-owner Editor capability isolation if possible.
$editors = get_users( array( 'role' => 'editor', 'number' => 1 ) );
$editor_id = $editors ? (int) $editors[0]->ID : 0;

$existing_cfgs = $wpdb->get_results( "SELECT * FROM {$cfg_table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$need_temp_env = ( getenv( 'ADAB_MASTER_KEY' ) === false || trim( (string) getenv( 'ADAB_MASTER_KEY' ) ) === '' );
if ( $need_temp_env ) {
	putenv( 'ADAB_MASTER_KEY=' . base64_encode( random_bytes( 32 ) ) );
}

$created_batches   = array();
$created_posts     = array();
$created_arts      = array();
$created_usage     = array();
$created_logs      = array();
$created_terms     = array();
$created_trans     = array();
$second_wpdb       = null;

$track_batch_resources = static function ( int $batch_id ) use ( $wpdb, $jobs_table, $articles_table, $usage_table, $research_table, &$created_batches, &$created_posts, &$created_arts, &$created_usage ): void {
	$created_batches[] = $batch_id;
	$job_rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, article_id, idempotency_key FROM {$jobs_table} WHERE batch_id = %d", $batch_id ), ARRAY_A ); // phpcs:ignore
	if ( is_array( $job_rows ) ) {
		foreach ( $job_rows as $jr ) {
			$jid = (int) $jr['id'];
			$tok = (string) $jr['idempotency_key'];
			if ( ! empty( $jr['article_id'] ) ) {
				$created_arts[] = (int) $jr['article_id'];
			}
			$art_rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, public_post_id FROM {$articles_table} WHERE idempotency_key = %s OR job_id = %d", $tok, $jid ), ARRAY_A ); // phpcs:ignore
			if ( is_array( $art_rows ) ) {
				foreach ( $art_rows as $ar ) {
					$created_arts[] = (int) $ar['id'];
					if ( ! empty( $ar['public_post_id'] ) ) {
						$created_posts[] = (int) $ar['public_post_id'];
					}
				}
			}
			$pm_pids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", ArticleRepository::META_TOKEN, $tok ) ); // phpcs:ignore
			if ( is_array( $pm_pids ) ) {
				foreach ( $pm_pids as $pp ) {
					$created_posts[] = (int) $pp;
				}
			}
			$u_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$usage_table} WHERE job_id = %d", $jid ) ); // phpcs:ignore
			if ( is_array( $u_ids ) ) {
				foreach ( $u_ids as $uid ) {
					$created_usage[] = (int) $uid;
				}
			}
		}
	}
};

$fake_gem_key = 'AIzaBulkMock_' . bin2hex( random_bytes( 5 ) );
$fake_tav_key = 'tvly-BulkMock-' . bin2hex( random_bytes( 5 ) );
$mock_state   = array(
	'llm_calls'     => 0,
	'tavily_calls'  => 0,
	'llm_fail_once' => false,
	'tavily_fail'   => false,
);

try {
	// Build mock HttpTransport registry for GenerationService & BatchService.
	$mock_llm_transport = new HttpTransport(
		static function () use ( &$mock_state ) {
			$mock_state['llm_calls']++;
			if ( $mock_state['llm_fail_once'] ) {
				$mock_state['llm_fail_once'] = false;
				return array(
					'response' => array( 'code' => 503 ),
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Simulated upstream 503' ) ) ),
				);
			}
			$article_payload = array(
				'title'           => 'Bulk Guide ' . $mock_state['llm_calls'] . ': Core Web Vitals',
				'excerpt'         => 'Concise WordPress performance optimization summary for editors.',
				'content_html'    => '<h2>Core Web Vitals Overview</h2>'
					. '<p>Optimizing Core Web Vitals on WordPress starts with measuring real user performance across Largest Contentful Paint (LCP), Interaction to Next Paint (INP), and Cumulative Layout Shift (CLS). Teams should audit above-the-fold hero images, font loading behavior, and server response times before deploying theme or plugin changes to production.</p>'
					. '<h3>Improving Largest Contentful Paint and Interactivity</h3>'
					. '<p>Fast page rendering depends on clean HTML delivery, efficient page caching, and keeping main-thread JavaScript work small during initial hydration. Deferring non-critical third-party scripts, preloading the primary hero asset, and sizing media containers explicitly help prevent visual jitter while ensuring buttons and navigation menus respond quickly on mobile devices.</p>'
					. '<p>Before publishing any automated draft, human editors should verify factual claims, review internal links, and confirm that technical recommendations match the target site architecture and WordPress configuration.</p>'
					. '<h3>Editorial Review and Ongoing Monitoring</h3>'
					. '<p>Teams should monitor field telemetry after every theme update, plugin upgrade, or hosting adjustment so regressions in rendering speed or layout stability are caught early. Combining lightweight caching rules with disciplined asset management keeps WordPress drafts fast, accessible, and ready for editorial review across desktop and mobile connections.</p>',
				'seo_title'       => 'Core Web Vitals WordPress Guide',
				'seo_description' => 'Optimize WordPress Core Web Vitals safely with human editorial review.',
				'category_id'     => null,
				'tags'            => array( 'wordpress', 'core web vitals' ),
			);
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'candidates'    => array(
							array(
								'finishReason' => 'STOP',
								'content'      => array(
									'parts' => array(
										array( 'text' => wp_json_encode( $article_payload ) ),
									),
								),
							),
						),
						'usageMetadata' => array(
							'promptTokenCount'     => 140,
							'candidatesTokenCount' => 320,
						),
					)
				),
			);
		}
	);
	$mock_res_transport = new HttpTransport(
		static function () use ( &$mock_state ) {
			$mock_state['tavily_calls']++;
			if ( $mock_state['tavily_fail'] ) {
				return array(
					'response' => array( 'code' => 429 ),
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'detail' => array( 'error' => 'Simulated rate limit' ) ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'results' => array(
							array(
								'url'            => 'https://web.dev/articles/vitals?utm_source=test',
								'title'          => 'Web Vitals Overview',
								'content'        => 'Essential metrics for a healthy site.',
								'score'          => 0.94,
								'published_date' => '2026-01-15',
							),
						),
						'usage'   => array( 'credits' => 1 ),
					)
				),
			);
		}
	);

	$mock_prov_reg = new ProviderRegistry( $mock_llm_transport );
	$mock_res_reg  = new ResearchProviderRegistry( $mock_res_transport );
	$prov_cfg      = new ProviderConfigRepository( $mock_prov_reg );
	$res_cfg       = new ResearchConfigRepository( $mock_res_reg );

	$prov_cfg->save_all(
		'gemini',
		array(
			'gemini' => array(
				'model'           => 'gemini-3.8-flash',
				'timeout_seconds' => 30,
				'api_key'         => $fake_gem_key,
			),
		)
	);
	$res_cfg->save(
		'tavily',
		array(
			'timeout_seconds'      => 20,
			'default_search_depth' => 'basic',
			'default_max_results'  => 3,
			'api_key'              => $fake_tav_key,
			'is_active'            => true,
		)
	);

	require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';
	$bulk_kp      = LicenseTestHelper::generate_keypair();
	$bulk_lic_now = time();
	$prem_features = new FeatureManager(
		EntitlementResolver::for_testing(
			LicenseTestHelper::signed_archondigital_state(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', $bulk_lic_now + 86400 ),
					'server_issued' => true,
				),
				$bulk_kp['secret_bin'],
				$bulk_lic_now
			),
			$bulk_lic_now,
			$bulk_kp['verifier']
		)
	);
	$free_features = new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state() ) );
	$articles_repo = new ArticleRepository();
	$batch_repo    = new BatchRepository();
	$job_repo      = new JobRepository();
	$gen_service   = new GenerationService(
		$mock_prov_reg,
		$prov_cfg,
		$articles_repo,
		$prem_features,
		null,
		$mock_res_reg,
		$res_cfg
	);

	$prem_service = new BatchService( $batch_repo, $job_repo, $articles_repo, $prem_features, $mock_prov_reg, $prov_cfg, $mock_res_reg, $res_cfg );
	$free_service = new BatchService( $batch_repo, $job_repo, $articles_repo, $free_features, $mock_prov_reg, $prov_cfg, $mock_res_reg, $res_cfg );

	// --- 5. Free vs Premium Batch Creation & Validation ---------------------
	$tok_free = BatchService::issue_batch_token( $admin_id );
	$created_trans[] = BatchService::token_transient_key( $admin_id, $tok_free );
	$req_free = BulkRequest::from_array( array( 'keywords' => 'free blocked test', 'batch_token' => $tok_free ) );
	$res_free = $free_service->create_batch( $req_free, $admin_id );
	$runner->assert( ! $res_free['ok'] && ( $res_free['error_code'] ?? '' ) === 'feature_unavailable', 'Free edition cannot create bulk batch' );

	// Helper to create small test batch cleanly.
	$make_batch = static function ( array $keywords, string $mode = GenerationRequest::MODE_AI_ONLY, string $name = 'Stage 5 Test Batch' ) use ( $prem_service, $admin_id, $track_batch_resources, &$created_trans ): array {
		$tok             = BatchService::issue_batch_token( $admin_id );
		$created_trans[] = BatchService::token_transient_key( $admin_id, $tok );
		$req             = BulkRequest::from_array(
			array(
				'batch_name'      => $name,
				'keywords'        => implode( "\n", $keywords ),
				'language'        => 'en',
				'length'          => 'short',
				'style'           => 'informative',
				'generation_mode' => $mode,
				'batch_token'     => $tok,
			)
		);
		$res = $prem_service->create_batch( $req, $admin_id );
		if ( ! empty( $res['batch_id'] ) ) {
			$track_batch_resources( (int) $res['batch_id'] );
		}
		return $res;
	};

	// --- 5b. Preflight API Key Regression Tests (sodium_memzero safety) ------
	$pf_ok_ai = $make_batch( array( 'preflight valid llm key' ), GenerationRequest::MODE_AI_ONLY, 'Preflight Valid AI' );
	$runner->assert(
		! empty( $pf_ok_ai['ok'] ) && ( $pf_ok_ai['error_code'] ?? '' ) !== 'missing_key',
		'Preflight accepts valid mock LLM API key without false missing_key after sodium_memzero'
	);
	if ( ! empty( $pf_ok_ai['batch_id'] ) ) {
		BatchCronDispatcher::clear_batch_cron_events( (int) $pf_ok_ai['batch_id'] );
	}

	$pf_ok_wr = $make_batch( array( 'preflight valid tavily key' ), GenerationRequest::MODE_WEB_RESEARCH, 'Preflight Valid Research' );
	$runner->assert(
		! empty( $pf_ok_wr['ok'] ) && ( $pf_ok_wr['error_code'] ?? '' ) !== 'research_missing_key',
		'Preflight accepts valid mock Tavily API key without false research_missing_key after sodium_memzero'
	);
	if ( ! empty( $pf_ok_wr['batch_id'] ) ) {
		BatchCronDispatcher::clear_batch_cron_events( (int) $pf_ok_wr['batch_id'] );
	}

	$make_preflight_req = static function ( string $mode, string $kw ) use ( $admin_id, &$created_trans ): BulkRequest {
		$tok             = BatchService::issue_batch_token( $admin_id );
		$created_trans[] = BatchService::token_transient_key( $admin_id, $tok );
		return BulkRequest::from_array(
			array(
				'keywords'        => $kw,
				'generation_mode' => $mode,
				'batch_token'     => $tok,
			)
		);
	};

	$restore_mock_providers = static function () use ( $prov_cfg, $res_cfg, $fake_gem_key, $fake_tav_key ): void {
		$prov_cfg->save_all(
			'gemini',
			array(
				'gemini' => array(
					'model'           => 'gemini-3.8-flash',
					'timeout_seconds' => 30,
					'api_key'         => $fake_gem_key,
				),
			)
		);
		$res_cfg->save(
			'tavily',
			array(
				'timeout_seconds'      => 20,
				'default_search_depth' => 'basic',
				'default_max_results'  => 3,
				'api_key'              => $fake_tav_key,
				'is_active'            => true,
			)
		);
	};

	try {
		// SecretUnavailableException & SecretDecryptionException (LLM) remain fail-closed.
		$unavail_svc = new BatchService( $batch_repo, $job_repo, $articles_repo, $prem_features, $mock_prov_reg, $prov_cfg, $mock_res_reg, $res_cfg, new SecretManager( '' ) );
		$unavail_res = $unavail_svc->create_batch( $make_preflight_req( GenerationRequest::MODE_AI_ONLY, 'pf secret unavailable' ), $admin_id );
		$runner->assert(
			empty( $unavail_res['ok'] ) && ( $unavail_res['error_code'] ?? '' ) === 'secret_unavailable',
			'Preflight fails closed with secret_unavailable when SecretManager master key is unavailable'
		);

		$wrong_key_mgr = new SecretManager( base64_encode( random_bytes( 32 ) ) );
		$dec_fail_svc  = new BatchService( $batch_repo, $job_repo, $articles_repo, $prem_features, $mock_prov_reg, $prov_cfg, $mock_res_reg, $res_cfg, $wrong_key_mgr );
		$dec_fail_res  = $dec_fail_svc->create_batch( $make_preflight_req( GenerationRequest::MODE_AI_ONLY, 'pf decrypt fail' ), $admin_id );
		$runner->assert(
			empty( $dec_fail_res['ok'] ) && ( $dec_fail_res['error_code'] ?? '' ) === 'secret_decryption_failed',
			'Preflight fails closed with secret_decryption_failed on SecretDecryptionException'
		);

		// Empty / NULL LLM key rejected with missing_key.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cfg_table} SET encrypted_key = NULL WHERE provider = %s AND name = %s",
				'gemini',
				ProviderConfigRepository::DEFAULT_NAME
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$empty_llm_res = $prem_service->create_batch( $make_preflight_req( GenerationRequest::MODE_AI_ONLY, 'pf empty llm key' ), $admin_id );
		$runner->assert(
			empty( $empty_llm_res['ok'] ) && ( $empty_llm_res['error_code'] ?? '' ) === 'missing_key',
			'Preflight rejects empty LLM API key with missing_key'
		);

		// Whitespace-only encrypted LLM key rejected with missing_key.
		$ws_payload = SecretManager::from_config()->encrypt( '   ' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cfg_table} SET encrypted_key = %s, key_alg = %s, key_nonce = %s, key_tag = %s WHERE provider = %s AND name = %s",
				$ws_payload['ciphertext'],
				$ws_payload['alg'],
				$ws_payload['nonce'],
				$ws_payload['tag'],
				'gemini',
				ProviderConfigRepository::DEFAULT_NAME
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ws_llm_res = $prem_service->create_batch( $make_preflight_req( GenerationRequest::MODE_AI_ONLY, 'pf whitespace llm key' ), $admin_id );
		$runner->assert(
			empty( $ws_llm_res['ok'] ) && ( $ws_llm_res['error_code'] ?? '' ) === 'missing_key',
			'Preflight rejects whitespace-only decrypted LLM API key with missing_key'
		);

		$restore_mock_providers();

		// Empty / NULL Tavily Research key rejected with research_missing_key.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cfg_table} SET encrypted_key = NULL WHERE provider = %s AND name = %s",
				'tavily',
				ResearchConfigRepository::SCOPE_NAME
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$empty_res_res = $prem_service->create_batch( $make_preflight_req( GenerationRequest::MODE_WEB_RESEARCH, 'pf empty tavily key' ), $admin_id );
		$runner->assert(
			empty( $empty_res_res['ok'] ) && ( $empty_res_res['error_code'] ?? '' ) === 'research_missing_key',
			'Preflight rejects empty Tavily API key on Web Research mode with research_missing_key'
		);

		// Whitespace-only encrypted Tavily Research key rejected with research_missing_key.
		$ws_res_payload = SecretManager::from_config()->encrypt( ' ' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cfg_table} SET encrypted_key = %s, key_alg = %s, key_nonce = %s, key_tag = %s WHERE provider = %s AND name = %s",
				$ws_res_payload['ciphertext'],
				$ws_res_payload['alg'],
				$ws_res_payload['nonce'],
				$ws_res_payload['tag'],
				'tavily',
				ResearchConfigRepository::SCOPE_NAME
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ws_res_res = $prem_service->create_batch( $make_preflight_req( GenerationRequest::MODE_WEB_RESEARCH, 'pf whitespace tavily key' ), $admin_id );
		$runner->assert(
			( $ws_res_res['ok'] ?? null ) === false && ( $ws_res_res['error_code'] ?? '' ) === 'research_missing_key',
			'Preflight rejects whitespace-only decrypted Tavily API key on Web Research mode with research_missing_key'
		);

		// Tavily SecretDecryptionException fails closed cleanly.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cfg_table} SET encrypted_key = %s WHERE provider = %s AND name = %s",
				base64_encode( 'tampered-ciphertext' ),
				'tavily',
				ResearchConfigRepository::SCOPE_NAME
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$bad_res_dec = $prem_service->create_batch( $make_preflight_req( GenerationRequest::MODE_WEB_RESEARCH, 'pf decrypt tavily fail' ), $admin_id );
		$runner->assert(
			empty( $bad_res_dec['ok'] ) && ( $bad_res_dec['error_code'] ?? '' ) === 'secret_decryption_failed',
			'Preflight fails closed with secret_decryption_failed when Tavily API key cannot be decrypted'
		);
	} finally {
		$restore_mock_providers();
	}

	// --- 6. Transaction Closure Contracts (Scenarios 1–8) -------------------
	$tx_seed = $make_batch( array( 'tx contract keyword' ), GenerationRequest::MODE_AI_ONLY, 'TX Closure Contract Batch' );
	$runner->assert( ! empty( $tx_seed['ok'] ), 'TX seed batch created' );
	$tx_bid = (int) $tx_seed['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $tx_bid );

	// 1. Anti-nested transaction guard.
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function ( object $c ) use ( $tx_bid ): array {
				BatchTxExecutor::run_parent_first_tx(
					$tx_bid,
					static function (): array {
						return array( 'tx_action' => 'COMMIT' );
					},
					$c
				);
				return array( 'tx_action' => 'COMMIT' );
			}
		);
		$runner->assert( false, 'Anti-nested transaction throws LogicException' );
	} catch ( \LogicException $e ) {
		$runner->assert_same( 0, BatchTxExecutor::current_depth(), 'Anti-nested TX throws LogicException and restores depth to 0' );
	}

	// 2. Parent missing in run_parent_first_tx -> rollback without invoking callback.
	$cb_called_missing = false;
	$missing_res       = BatchTxExecutor::run_parent_first_tx(
		99999999,
		static function () use ( &$cb_called_missing ): array {
			$cb_called_missing = true;
			return array( 'tx_action' => 'COMMIT' );
		}
	);
	$runner->assert( ! $cb_called_missing && ! $missing_res['committed'] && $missing_res['tx_state'] === BatchTxExecutor::STATE_ROLLBACK_VERIFIED, 'Missing parent batch rolls back cleanly without running callback' );

	// 3. Missing tx_action rejected cleanly.
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function (): array {
				return array( 'ok' => true );
			}
		);
		$runner->assert( false, 'Missing explicit tx_action rejected with LogicException' );
	} catch ( \LogicException $e ) {
		$runner->assert_same( 0, BatchTxExecutor::current_depth(), 'Missing tx_action rolls back and restores depth' );
	}

	// 4. assert_sql_ok() accepts 0 affected rows, rejects false/last_error.
	$zero_ok = true;
	try {
		$wpdb->last_error = '';
		BatchTxExecutor::assert_sql_ok( $wpdb, 0, 'noop update' );
	} catch ( \Throwable $e ) {
		$zero_ok = false;
	}
	$runner->assert( $zero_ok, 'assert_sql_ok() accepts 0 affected rows' );

	$err_caught = false;
	try {
		$wpdb->last_error = 'Simulated SQL syntax error';
		BatchTxExecutor::assert_sql_ok( $wpdb, 1, 'sql fail' );
	} catch ( \RuntimeException $e ) {
		$err_caught = true;
	} finally {
		$wpdb->last_error = '';
	}
	$runner->assert( $err_caught, 'assert_sql_ok() throws on non-empty last_error' );

	// 5–8. Proxy connection tests for single rollback, START/ROLLBACK failure, and 2-connection COMMIT ambiguity.
	$assert_wpdb_props = static function ( object $db_conn, string $label ): void {
		foreach ( array( 'posts', 'postmeta', 'prefix' ) as $prop ) {
			if ( ! isset( $db_conn->$prop ) || ! is_string( $db_conn->$prop ) || $db_conn->$prop === '' ) {
				throw new \RuntimeException( "{$label} missing initialized non-empty string property '{$prop}'." );
			}
		}
	};

	$second_wpdb = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	if ( property_exists( $wpdb, 'field_types' ) && is_array( $wpdb->field_types ) ) {
		$second_wpdb->field_types = $wpdb->field_types;
	}
	$is_ms           = function_exists( 'is_multisite' ) && is_multisite();
	$primary_blog_id = isset( $wpdb->blogid ) ? (int) $wpdb->blogid : 0;
	$primary_site_id = isset( $wpdb->siteid ) ? (int) $wpdb->siteid : 0;
	if ( $is_ms && $primary_site_id <= 0 ) {
		throw new \RuntimeException(
			'Multisite is active but primary $wpdb->siteid is missing or invalid.'
		);
	}
	if ( $is_ms && $primary_blog_id <= 0 ) {
		throw new \RuntimeException( 'Multisite is active but primary $wpdb->blogid is missing or invalid.' );
	}
	if ( $is_ms ) {
		if ( ! isset( $wpdb->base_prefix ) || ! is_string( $wpdb->base_prefix ) || $wpdb->base_prefix === '' ) {
			throw new \RuntimeException( 'Multisite is active but primary $wpdb->base_prefix is missing or invalid.' );
		}
		$base_prefix = $wpdb->base_prefix;
	} else {
		$base_prefix = ( isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && $wpdb->prefix !== '' )
			? $wpdb->prefix
			: ( ( isset( $wpdb->base_prefix ) && is_string( $wpdb->base_prefix ) ) ? $wpdb->base_prefix : '' );
		if ( $base_prefix === '' ) {
			throw new \RuntimeException( 'Primary $wpdb connection has no valid table prefix.' );
		}
	}

	// 1. Establish & validate base_prefix first without relying on set_prefix() while blogid is 0.
	$base_res = $second_wpdb->set_prefix( $base_prefix, false );
	if ( function_exists( 'is_wp_error' ) && is_wp_error( $base_res ) ) {
		throw new \RuntimeException( 'Failed to set secondary wpdb base_prefix: ' . $base_res->get_error_message() );
	}

	// 2. Assign primary connection's actual blog ID and site ID so multisite blog prefix & tables resolve accurately.
	if ( method_exists( $second_wpdb, 'set_blog_id' ) ) {
		$second_wpdb->set_blog_id( $primary_blog_id, $primary_site_id );
	} else {
		$second_wpdb->blogid = $primary_blog_id;
		$second_wpdb->siteid = $primary_site_id;
	}

	// 3. Populate all global, ms_global, blog, and old table properties now that base_prefix and blogid are initialized.
	$table_res = $second_wpdb->set_prefix( $base_prefix, true );
	if ( function_exists( 'is_wp_error' ) && is_wp_error( $table_res ) ) {
		throw new \RuntimeException( 'Failed to initialize secondary wpdb tables: ' . $table_res->get_error_message() );
	}

	$assert_wpdb_props( $second_wpdb, 'Secondary $second_wpdb' );
	if ( $second_wpdb->prefix !== $wpdb->prefix || $second_wpdb->posts !== $wpdb->posts || $second_wpdb->postmeta !== $wpdb->postmeta ) {
		throw new \RuntimeException( 'Secondary $second_wpdb table resolution diverges from primary $wpdb.' );
	}

	// Lightweight delegating proxy wrapping $second_wpdb to intercept START TRANSACTION / ROLLBACK / COMMIT deterministically.
	$proxy_factory = static function ( object $inner, array $behavior ) use ( $assert_wpdb_props ) {
		$assert_wpdb_props( $inner, 'Proxy 1 inner wpdb' );
		return new class( $inner, $behavior, $assert_wpdb_props ) {
			public string $last_error = '';
			public int $insert_id     = 0;
			public int $rows_affected = 0;
			public string $posts;
			public string $postmeta;
			public string $prefix;
			public int $rollbacks     = 0;
			private object $inner;
			private array $behavior;

			public function __construct( object $inner, array $behavior, callable $assert_wpdb_props ) {
				$assert_wpdb_props( $inner, 'Proxy 1 inner wpdb' );
				$this->inner    = $inner;
				$this->behavior = $behavior;
				$this->posts    = $inner->posts;
				$this->postmeta = $inner->postmeta;
				$this->prefix   = $inner->prefix;
			}

			public function prepare( string $query, ...$args ) {
				return $this->inner->prepare( $query, ...$args );
			}

			public function query( string $query ) {
				$upper = strtoupper( trim( $query ) );
				if ( $upper === 'START TRANSACTION' && ! empty( $this->behavior['fail_start'] ) ) {
					$this->last_error = 'Simulated START failure';
					return false;
				}
				if ( $upper === 'ROLLBACK' ) {
					$this->rollbacks++;
					if ( ! empty( $this->behavior['fail_rollback'] ) ) {
						$this->last_error = 'Simulated ROLLBACK failure';
						return false;
					}
				}
				if ( $upper === 'COMMIT' ) {
					if ( ( $this->behavior['commit_mode'] ?? '' ) === 'commit_then_fail' ) {
						$this->inner->query( 'COMMIT' );
						$this->last_error = 'Lost connection after server COMMIT';
						return false;
					}
					if ( ( $this->behavior['commit_mode'] ?? '' ) === 'rollback_and_fail' ) {
						$this->inner->query( 'ROLLBACK' );
						$this->last_error = 'Lost connection before COMMIT';
						return false;
					}
				}
				$this->inner->last_error = '';
				$res                     = $this->inner->query( $query );
				$this->last_error        = (string) $this->inner->last_error;
				$this->insert_id         = (int) $this->inner->insert_id;
				$this->rows_affected     = (int) $this->inner->rows_affected;
				return $res;
			}

			public function get_var( $query = null, int $x = 0, int $y = 0 ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->get_var( $query, $x, $y );
				$this->last_error        = (string) $this->inner->last_error;
				return $res;
			}

			public function get_row( $query = null, string $output = OBJECT, int $y = 0 ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->get_row( $query, $output, $y );
				$this->last_error        = (string) $this->inner->last_error;
				return $res;
			}

			public function get_results( $query = null, string $output = OBJECT ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->get_results( $query, $output );
				$this->last_error        = (string) $this->inner->last_error;
				return $res;
			}

			public function get_col( $query = null, int $x = 0 ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->get_col( $query, $x );
				$this->last_error        = (string) $this->inner->last_error;
				return $res;
			}

			public function insert( string $table, array $data, $format = null ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->insert( $table, $data, $format );
				$this->last_error        = (string) $this->inner->last_error;
				$this->insert_id         = (int) $this->inner->insert_id;
				$this->rows_affected     = (int) $this->inner->rows_affected;
				return $res;
			}

			public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
				$this->inner->last_error = '';
				$res                     = $this->inner->update( $table, $data, $where, $format, $where_format );
				$this->last_error        = (string) $this->inner->last_error;
				$this->rows_affected     = (int) $this->inner->rows_affected;
				return $res;
			}
		};
	};

	// Scenario 5: Single rollback when callback throws.
	$rb_proxy = $proxy_factory( $second_wpdb, array() );
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function (): array {
				throw new \RuntimeException( 'Callback boom' );
			},
			$rb_proxy
		);
	} catch ( \RuntimeException $e ) {
		// Expected.
	}
	$runner->assert_same( 1, $rb_proxy->rollbacks, 'Single rollback executed exactly once when callback throws' );

	// Scenario 7 & 6: START failure -> indeterminate + poisons connection -> subsequent call rejected.
	$start_fail_proxy = $proxy_factory( $second_wpdb, array( 'fail_start' => true ) );
	$start_indet      = false;
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function (): array {
				return array( 'tx_action' => 'COMMIT' );
			},
			$start_fail_proxy
		);
	} catch ( TransactionIndeterminateException $e ) {
		$start_indet = true;
	}
	$runner->assert( $start_indet && BatchTxExecutor::is_connection_poisoned( $start_fail_proxy ), 'START TRANSACTION failure throws TransactionIndeterminateException and poisons connection' );

	$poison_blocked = false;
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function (): array {
				return array( 'tx_action' => 'COMMIT' );
			},
			$start_fail_proxy
		);
	} catch ( TransactionIndeterminateException $e ) {
		$poison_blocked = true;
	}
	$runner->assert( $poison_blocked, 'Poisoned connection rejects subsequent run_parent_first_tx() calls' );
	BatchTxExecutor::reset_connection_poison_for_test( $start_fail_proxy );

	// Scenario 8: ROLLBACK failure -> indeterminate.
	$rb_fail_proxy = $proxy_factory( $second_wpdb, array( 'fail_rollback' => true ) );
	$rb_indet      = false;
	try {
		BatchTxExecutor::run_parent_first_tx(
			$tx_bid,
			static function (): array {
				return array( 'tx_action' => 'ROLLBACK' );
			},
			$rb_fail_proxy
		);
	} catch ( TransactionIndeterminateException $e ) {
		$rb_indet = true;
	}
	$runner->assert( $rb_indet && BatchTxExecutor::is_connection_poisoned( $rb_fail_proxy ), 'ROLLBACK failure throws TransactionIndeterminateException and poisons connection' );
	BatchTxExecutor::reset_connection_poison_for_test( $rb_fail_proxy );

	// --- Scenario 9: 2-Connection COMMIT Ambiguity Case 1 (Commit Succeeded on Server) ---
	$c1_batch = $make_batch( array( 'commit ambiguity case 1' ), GenerationRequest::MODE_AI_ONLY, 'Commit Ambiguity 1' );
	$c1_bid   = (int) $c1_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $c1_bid );
	$c1_job_id = (int) $job_repo->list_for_batch( $c1_bid, 1, 10 )['items'][0]['id'];
	$c1_proxy  = $proxy_factory( $second_wpdb, array( 'commit_mode' => 'commit_then_fail' ) );
	$c1_worker = new BatchWorker( $batch_repo, $job_repo, $articles_repo, $gen_service, $prov_cfg, $res_cfg, $prem_features, $c1_proxy );
	// Gate A commits on $c1_proxy -> Gate A itself hits commit_then_fail! Let's allow Gate A & B cleanly and fail ONLY on Gate C commit using a stateful proxy!
	$assert_wpdb_props( $second_wpdb, 'Proxy 2 inner wpdb' );
	$c1_gate_proxy = new class( $second_wpdb, $assert_wpdb_props ) {
		public string $last_error = '';
		public int $insert_id     = 0;
		public int $rows_affected = 0;
		public string $posts;
		public string $postmeta;
		public string $prefix;
		public int $commit_num    = 0;
		private object $inner;

		public function __construct( object $inner, callable $assert_wpdb_props ) {
			$assert_wpdb_props( $inner, 'Proxy 2 inner wpdb' );
			$this->inner    = $inner;
			$this->posts    = $inner->posts;
			$this->postmeta = $inner->postmeta;
			$this->prefix   = $inner->prefix;
		}
		public function prepare( string $q, ...$a ) { return $this->inner->prepare( $q, ...$a ); }
		public function query( string $q ) {
			if ( strtoupper( trim( $q ) ) === 'COMMIT' ) {
				$this->commit_num++;
				$this->inner->query( 'COMMIT' );
				if ( $this->commit_num === 2 ) {
					$this->last_error = 'Simulated Gate C post-commit disconnect';
					return false;
				}
				$this->last_error = '';
				return true;
			}
			$this->inner->last_error = '';
			$r                       = $this->inner->query( $q );
			$this->last_error        = (string) $this->inner->last_error;
			$this->insert_id         = (int) $this->inner->insert_id;
			$this->rows_affected     = (int) $this->inner->rows_affected;
			return $r;
		}
		public function get_var( $q = null, int $x = 0, int $y = 0 ) { $r = $this->inner->get_var( $q, $x, $y ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_row( $q = null, string $o = OBJECT, int $y = 0 ) { $r = $this->inner->get_row( $q, $o, $y ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_results( $q = null, string $o = OBJECT ) { $r = $this->inner->get_results( $q, $o ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_col( $q = null, int $x = 0 ) { $r = $this->inner->get_col( $q, $x ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function insert( string $t, array $d, $f = null ) { $r = $this->inner->insert( $t, $d, $f ); $this->last_error = (string) $this->inner->last_error; $this->insert_id = (int) $this->inner->insert_id; return $r; }
		public function update( string $t, array $d, array $w, $f = null, $wf = null ) { $r = $this->inner->update( $t, $d, $w, $f, $wf ); $this->last_error = (string) $this->inner->last_error; $this->rows_affected = (int) $this->inner->rows_affected; return $r; }
	};
	$c1_worker2 = new BatchWorker( $batch_repo, $job_repo, $articles_repo, $gen_service, $prov_cfg, $res_cfg, $prem_features, $c1_gate_proxy );
	$c1_res     = $c1_worker2->process_batch_step( $c1_bid, 'cron' );
	$track_batch_resources( $c1_bid );
	$runner->assert( ! empty( $c1_res['shutdown_worker'] ) && ( $c1_res['status'] ?? '' ) === 'tx_state_indeterminate', '2-Conn Case 1: Worker shuts down cleanly on Gate C COMMIT ambiguity' );
	$runner->assert( wp_next_scheduled( BatchCronDispatcher::CRON_PROCESS_HOOK, array( $c1_bid ) ) === false, '2-Conn Case 1: Zero +2s cron re-armed on worker shutdown' );
	$c1_usage_pre = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$usage_table} WHERE job_id = %d", $c1_job_id ) ); // phpcs:ignore
	$runner->assert_same( 0, $c1_usage_pre, '2-Conn Case 1: Zero post-commit usage side effect after ambiguous COMMIT' );

	// Separate healthy connection ($wpdb) reconciles indeterminate state.
	$c1_rec = $job_repo->reconcile_indeterminate_state( $c1_bid, $c1_job_id, $articles_repo, $wpdb );
	$runner->assert( ! empty( $c1_rec['committed'] ) && ( $c1_rec['status'] ?? '' ) === 'already_committed_verified', '2-Conn Case 1: Healthy connection verifies server COMMIT succeeded' );
	$runner->assert( BatchTxExecutor::is_connection_poisoned( $c1_gate_proxy ), '2-Conn Case 1: Poisoned connection stays poisoned after releasing advisory lock' );
	BatchTxExecutor::reset_connection_poison_for_test( $c1_gate_proxy );

	// --- Scenario 10: 2-Connection COMMIT Ambiguity Case 2 (Commit Rolled Back After Draft Created) ---
	$c2_batch = $make_batch( array( 'commit ambiguity case 2' ), GenerationRequest::MODE_AI_ONLY, 'Commit Ambiguity 2' );
	$c2_bid   = (int) $c2_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $c2_bid );
	$c2_job_id    = (int) $job_repo->list_for_batch( $c2_bid, 1, 10 )['items'][0]['id'];
	$assert_wpdb_props( $second_wpdb, 'Proxy 3 inner wpdb' );
	$c2_gate_proxy = new class( $second_wpdb, $assert_wpdb_props ) {
		public string $last_error = '';
		public int $insert_id     = 0;
		public int $rows_affected = 0;
		public string $posts;
		public string $postmeta;
		public string $prefix;
		public int $commit_num    = 0;
		private object $inner;

		public function __construct( object $inner, callable $assert_wpdb_props ) {
			$assert_wpdb_props( $inner, 'Proxy 3 inner wpdb' );
			$this->inner    = $inner;
			$this->posts    = $inner->posts;
			$this->postmeta = $inner->postmeta;
			$this->prefix   = $inner->prefix;
		}
		public function prepare( string $q, ...$a ) { return $this->inner->prepare( $q, ...$a ); }
		public function query( string $q ) {
			if ( strtoupper( trim( $q ) ) === 'COMMIT' ) {
				$this->commit_num++;
				if ( $this->commit_num === 2 ) {
					$this->inner->query( 'ROLLBACK' );
					$this->last_error = 'Simulated Gate C dropped before COMMIT';
					return false;
				}
				$this->inner->query( 'COMMIT' );
				$this->last_error = '';
				return true;
			}
			$this->inner->last_error = '';
			$r                       = $this->inner->query( $q );
			$this->last_error        = (string) $this->inner->last_error;
			$this->insert_id         = (int) $this->inner->insert_id;
			$this->rows_affected     = (int) $this->inner->rows_affected;
			return $r;
		}
		public function get_var( $q = null, int $x = 0, int $y = 0 ) { $r = $this->inner->get_var( $q, $x, $y ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_row( $q = null, string $o = OBJECT, int $y = 0 ) { $r = $this->inner->get_row( $q, $o, $y ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_results( $q = null, string $o = OBJECT ) { $r = $this->inner->get_results( $q, $o ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function get_col( $q = null, int $x = 0 ) { $r = $this->inner->get_col( $q, $x ); $this->last_error = (string) $this->inner->last_error; return $r; }
		public function insert( string $t, array $d, $f = null ) { $r = $this->inner->insert( $t, $d, $f ); $this->last_error = (string) $this->inner->last_error; $this->insert_id = (int) $this->inner->insert_id; return $r; }
		public function update( string $t, array $d, array $w, $f = null, $wf = null ) { $r = $this->inner->update( $t, $d, $w, $f, $wf ); $this->last_error = (string) $this->inner->last_error; $this->rows_affected = (int) $this->inner->rows_affected; return $r; }
	};
	$c2_worker = new BatchWorker( $batch_repo, $job_repo, $articles_repo, $gen_service, $prov_cfg, $res_cfg, $prem_features, $c2_gate_proxy );
	$c2_res    = $c2_worker->process_batch_step( $c2_bid, 'cron' );
	$track_batch_resources( $c2_bid );
	$runner->assert( ! empty( $c2_res['shutdown_worker'] ), '2-Conn Case 2: Worker shuts down cleanly on Gate C dropped COMMIT' );
	$c2_job_mid = $job_repo->find_by_id( $c2_job_id, $wpdb );
	$runner->assert_same( JobRepository::STATUS_PROCESSING, $c2_job_mid['status'] ?? '', '2-Conn Case 2: Job remained processing after Gate C rollback' );
	$c2_rec = $job_repo->reconcile_indeterminate_state( $c2_bid, $c2_job_id, $articles_repo, $wpdb );
	$track_batch_resources( $c2_bid );
	$runner->assert( ! empty( $c2_rec['committed'] ) && ( $c2_rec['status'] ?? '' ) === 'recovered_orphan_adopted', '2-Conn Case 2: Healthy connection non-destructively adopts orphan WP Draft' );
	$c2_post_count = count( $articles_repo->find_all_wp_posts_by_token( (string) $c2_job_mid['idempotency_key'], $wpdb ) );
	$runner->assert_same( 1, $c2_post_count, '2-Conn Case 2: Exactly 1 WP Draft preserved (0 duplicates, 0 deletes)' );
	BatchTxExecutor::reset_connection_poison_for_test( $c2_gate_proxy );

	// --- Scenario 11 & 12: COMMIT Ambiguity Case 3 (0 drafts -> queued) & Case 4 (2 drafts -> quarantined) ---
	$c3_batch  = $make_batch( array( 'indet case 3 empty', 'indet case 4 dup' ), GenerationRequest::MODE_AI_ONLY, 'Commit Ambiguity 3 & 4' );
	$c3_bid    = (int) $c3_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $c3_bid );
	$c3_jobs   = $job_repo->list_for_batch( $c3_bid, 1, 10 )['items'];
	$c3_j3_id  = (int) $c3_jobs[0]['id'];
	$c3_j4_id  = (int) $c3_jobs[1]['id'];
	$c3_j4_tok = (string) $c3_jobs[1]['idempotency_key'];
	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 1, 'locked_by' => 'w_dead', 'locked_at' => Database::now_utc() ), array( 'id' => $c3_j3_id ) ); // phpcs:ignore
	$c3_rec = $job_repo->reconcile_indeterminate_state( $c3_bid, $c3_j3_id, $articles_repo, $wpdb );
	$runner->assert( ! empty( $c3_rec['committed'] ) && ( $c3_rec['job_status'] ?? '' ) === JobRepository::STATUS_QUEUED, '2-Conn Case 3: Processing job without draft safely resets to queued' );

	// Case 4: Two drafts exist for token -> quarantined without deleting.
	$d4_a = $articles_repo->create_wp_draft_only( array( 'title' => 'Dup Draft A', 'content_html' => '<p>A</p>', 'excerpt' => 'A' ), $c3_j4_tok, $admin_id, GenerationRequest::MODE_AI_ONLY, $c3_j4_id, 'w1' );
	$d4_b = $articles_repo->create_wp_draft_only( array( 'title' => 'Dup Draft B', 'content_html' => '<p>B</p>', 'excerpt' => 'B' ), $c3_j4_tok, $admin_id, GenerationRequest::MODE_AI_ONLY, $c3_j4_id, 'w2' );
	$created_posts[] = $d4_a;
	$created_posts[] = $d4_b;
	$c4_rec = $job_repo->reconcile_indeterminate_state( $c3_bid, $c3_j4_id, $articles_repo, $wpdb );
	$c4_job = $job_repo->find_by_id( $c3_j4_id, $wpdb );
	$runner->assert_same( JobRepository::STATUS_QUARANTINED, $c4_job['status'] ?? '', '2-Conn Case 4: Duplicate drafts during indeterminate recovery mark job quarantined' );
	$runner->assert_same( 2, count( $articles_repo->find_all_wp_posts_by_token( $c3_j4_tok, $wpdb ) ), '2-Conn Case 4: Neither duplicate draft was deleted' );

	// --- Scenario 13: K-05 Lost Lease after wp_insert_post() -----------------
	$ll_batch = $make_batch( array( 'lost lease draft preserved' ), GenerationRequest::MODE_AI_ONLY, 'K-05 Lost Lease Batch' );
	$ll_bid   = (int) $ll_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $ll_bid );
	$ll_job_id   = (int) $job_repo->list_for_batch( $ll_bid, 1, 10 )['items'][0]['id'];
	$ll_job_tok  = (string) $job_repo->list_for_batch( $ll_bid, 1, 10 )['items'][0]['idempotency_key'];
	$ll_inserted = 0;
	$ll_worker   = new BatchWorker(
		$batch_repo,
		$job_repo,
		$articles_repo,
		$gen_service,
		$prov_cfg,
		$res_cfg,
		$prem_features,
		null,
		null,
		static function ( int $b, int $j, string $wid, int $pid ) use ( $wpdb, $jobs_table, &$ll_inserted ): void {
			$ll_inserted = $pid;
			$wpdb->update( $jobs_table, array( 'locked_by' => 'w_stolen_lease' ), array( 'id' => $j ) ); // phpcs:ignore
		}
	);
	$ll_res = $ll_worker->process_batch_step( $ll_bid, 'manual' );
	$created_posts[] = $ll_inserted;
	$runner->assert_same( 'lease_lost_draft_preserved', $ll_res['status'] ?? '', 'K-05 Lost lease after wp_insert_post() returns lease_lost_draft_preserved' );
	$ll_post = get_post( $ll_inserted );
	$runner->assert( is_object( $ll_post ) && $ll_post->post_status === 'draft', 'K-05 Lost lease NEVER deletes the WP Draft' );
	$runner->assert_same( $ll_job_tok, (string) get_post_meta( $ll_inserted, ArticleRepository::META_TOKEN, true ), 'K-05 Lost lease preserves _adab_generation_token metadata' );
	$runner->assert( trim( (string) get_post_meta( $ll_inserted, ArticleRepository::META_WORKER_ID, true ) ) !== '', 'K-05 Lost lease preserves _adab_worker_id metadata' );

	// --- Scenario 14: K-05 Late Draft vs Gate B -----------------------------
	$ld_batch = $make_batch( array( 'late draft gate b adoption' ), GenerationRequest::MODE_AI_ONLY, 'K-05 Late Draft Gate B' );
	$ld_bid   = (int) $ld_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $ld_bid );
	$ld_job_row = $job_repo->list_for_batch( $ld_bid, 1, 10 )['items'][0];
	$ld_job_id  = (int) $ld_job_row['id'];
	$ld_job_tok = (string) $ld_job_row['idempotency_key'];
	$ld_late_pid = 0;
	$ld_worker   = new BatchWorker(
		$batch_repo,
		$job_repo,
		$articles_repo,
		$gen_service,
		$prov_cfg,
		$res_cfg,
		$prem_features,
		null,
		static function () use ( $articles_repo, $ld_job_tok, $admin_id, $ld_job_id, &$ld_late_pid ): void {
			$ld_late_pid = $articles_repo->create_wp_draft_only(
				array( 'title' => 'Late Draft Adopted at Gate B', 'content_html' => '<p>Late content</p>', 'excerpt' => 'Late excerpt' ),
				$ld_job_tok,
				$admin_id,
				GenerationRequest::MODE_AI_ONLY,
				$ld_job_id,
				'w_late_old'
			);
		}
	);
	$ld_res = $ld_worker->process_batch_step( $ld_bid, 'manual' );
	$track_batch_resources( $ld_bid );
	$created_posts[] = $ld_late_pid;
	$runner->assert_same( 'completed_adopted_gate_b', $ld_res['status'] ?? '', 'K-05 Late draft inserted before Gate B is adopted cleanly' );
	$runner->assert_same( $ld_late_pid, (int) ( $ld_res['post_id'] ?? 0 ), 'K-05 Gate B adoption binds exact late draft without extra wp_insert_post()' );

	// --- Scenario 15 & 16: Gate C Duplicate Draft -> Quarantine Gate C & Terminal protection ---
	$qd_batch = $make_batch( array( 'gate c duplicate quarantine' ), GenerationRequest::MODE_AI_ONLY, 'K-05 Gate C Quarantine' );
	$qd_bid   = (int) $qd_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $qd_bid );
	$qd_job_row = $job_repo->list_for_batch( $qd_bid, 1, 10 )['items'][0];
	$qd_job_id  = (int) $qd_job_row['id'];
	$qd_job_tok = (string) $qd_job_row['idempotency_key'];
	$qd_extra   = 0;
	$qd_worker  = new BatchWorker(
		$batch_repo,
		$job_repo,
		$articles_repo,
		$gen_service,
		$prov_cfg,
		$res_cfg,
		$prem_features,
		null,
		null,
		static function ( int $b, int $j, string $wid, int $pid ) use ( $articles_repo, $qd_job_tok, $admin_id, $qd_job_id, &$qd_extra, &$created_posts ): void {
			$created_posts[] = $pid;
			$qd_extra = $articles_repo->create_wp_draft_only(
				array( 'title' => 'Extra Concurrent Draft', 'content_html' => '<p>Dup</p>', 'excerpt' => 'Dup' ),
				$qd_job_tok,
				$admin_id,
				GenerationRequest::MODE_AI_ONLY,
				$qd_job_id,
				'w_other'
			);
			$created_posts[] = $qd_extra;
		}
	);
	$qd_res = $qd_worker->process_batch_step( $qd_bid, 'manual' );
	$track_batch_resources( $qd_bid );
	$runner->assert_same( JobRepository::STATUS_QUARANTINED, $qd_res['status'] ?? '', 'K-05 Gate C duplicate draft runs Quarantine Gate C cleanly after rollback_verified' );
	$runner->assert_same( 'quarantine_duplicate_draft', (string) get_post_meta( $qd_extra, ArticleRepository::META_QUARANTINE_REASON, true ), 'K-05 Quarantine Gate C sets _adab_quarantine_reason without deleting drafts' );

	// Scenario 16: Quarantine never overwrites completed job.
	$term_q = BatchTxExecutor::run_job_scoped_tx(
		$ld_bid,
		$ld_job_id,
		static function ( object $conn, array $b_row, array $j_row ) use ( $job_repo ): array {
			return $job_repo->mark_job_quarantined_in_tx( $conn, $b_row, $j_row, 'test_blocked', 'Should not overwrite completed', Database::now_utc() );
		}
	);
	$runner->assert( ! $term_q['committed'] && ( $term_q['error_code'] ?? '' ) === 'terminal_status_preserved', 'K-05 Quarantine never overwrites terminal completed job' );

	// --- Scenario 17: article_ownership_conflict at Gate B & Gate C ----------
	$oc_batch = $make_batch( array( 'ownership conflict one', 'ownership conflict two' ), GenerationRequest::MODE_AI_ONLY, 'K-05 Ownership Conflict' );
	$oc_bid   = (int) $oc_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $oc_bid );
	$oc_jobs  = $job_repo->list_for_batch( $oc_bid, 1, 10 )['items'];
	$oc_j1_id = (int) $oc_jobs[0]['id'];
	$oc_j2_id = (int) $oc_jobs[1]['id'];
	$oc_j2_tok = (string) $oc_jobs[1]['idempotency_key'];

	// Pre-create a post whose _adab_generation_token matches Job 2, but belongs to an existing article from Job 1!
	$oc_shared_pid = $articles_repo->create_wp_draft_only(
		array( 'title' => 'Job 1 Canonical Draft', 'content_html' => '<p>Owner 1</p>', 'excerpt' => '1' ),
		(string) $oc_jobs[0]['idempotency_key'],
		$admin_id,
		GenerationRequest::MODE_AI_ONLY,
		$oc_j1_id,
		'w_owner1'
	);
	$created_posts[] = $oc_shared_pid;
	$oc_art1_id = 0;
	BatchTxExecutor::run_job_scoped_tx(
		$oc_bid,
		$oc_j1_id,
		static function ( object $conn ) use ( $articles_repo, $oc_jobs, $oc_shared_pid, $admin_id, $oc_j1_id, &$oc_art1_id ): array {
			$oc_art1_id = $articles_repo->insert_article_records_in_caller_tx(
				array(
					'idempotency_key' => (string) $oc_jobs[0]['idempotency_key'],
					'title'           => 'Job 1 Canonical Article',
					'content'         => '<p>Owner 1</p>',
					'excerpt'         => '1',
					'seo_title'       => 'Owner 1',
					'seo_description' => '1',
				),
				$oc_shared_pid,
				$admin_id,
				'Owner 1 seed',
				null,
				$oc_j1_id,
				null,
				$conn
			);
			return array( 'tx_action' => 'COMMIT' );
		}
	);
	$created_arts[] = $oc_art1_id;
	// Tag same post with Job 2 token too (simulating cross-job collision).
	add_post_meta( $oc_shared_pid, ArticleRepository::META_TOKEN, $oc_j2_tok );
	$oc_j2_row = $job_repo->find_by_id( $oc_j2_id, $wpdb );
	$oc_check  = BatchTxExecutor::run_job_scoped_tx(
		$oc_bid,
		$oc_j2_id,
		static function ( object $conn, array $b_row, array $j_row ) use ( $job_repo, $articles_repo, $admin_id ): array {
			$posts = $articles_repo->find_all_wp_posts_by_token( (string) $j_row['idempotency_key'], $conn );
			$chk   = $job_repo->check_all_token_posts_for_conflicts( $conn, $posts, $j_row, $admin_id, $articles_repo );
			return array(
				'tx_action'  => $chk['ok'] ? 'COMMIT' : 'ROLLBACK',
				'ok'         => $chk['ok'],
				'error_code' => $chk['reason'],
			);
		}
	);
	$runner->assert( ! $oc_check['committed'] && ( $oc_check['error_code'] ?? '' ) === 'article_ownership_conflict', 'K-05 check_all_token_posts_for_conflicts() detects cross-job public_post_id / _adab_job_id conflict and triggers ROLLBACK' );

	// --- Scenario 18 & 19: Extra late draft + 3-phase Stale Recovery ---------
	$sr_batch = $make_batch( array( 'stale empty', 'stale single orphan', 'stale two drafts', 'stale max attempts' ), GenerationRequest::MODE_AI_ONLY, 'K-05 3-Phase Stale Recovery' );
	$sr_bid   = (int) $sr_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $sr_bid );
	$sr_jobs   = $job_repo->list_for_batch( $sr_bid, 1, 10 )['items'];
	$stale_at  = gmdate( 'Y-m-d H:i:s', time() - 500 );

	$sr_j1 = (int) $sr_jobs[0]['id']; // 0 drafts, attempts=1 -> queued
	$sr_j2 = (int) $sr_jobs[1]['id']; // 1 valid orphan -> completed
	$sr_j3 = (int) $sr_jobs[2]['id']; // 2 drafts -> quarantined
	$sr_j4 = (int) $sr_jobs[3]['id']; // 0 drafts, attempts=3 -> failed

	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 1, 'locked_by' => 'w_dead1', 'locked_at' => $stale_at ), array( 'id' => $sr_j1 ) ); // phpcs:ignore
	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 1, 'locked_by' => 'w_dead2', 'locked_at' => $stale_at ), array( 'id' => $sr_j2 ) ); // phpcs:ignore
	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 1, 'locked_by' => 'w_dead3', 'locked_at' => $stale_at ), array( 'id' => $sr_j3 ) ); // phpcs:ignore
	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 3, 'locked_by' => 'w_dead4', 'locked_at' => $stale_at ), array( 'id' => $sr_j4 ) ); // phpcs:ignore

	$sr_p2 = $articles_repo->create_wp_draft_only( array( 'title' => 'Stale Orphan Valid', 'content_html' => '<p>Recovered</p>', 'excerpt' => 'Rec' ), (string) $sr_jobs[1]['idempotency_key'], $admin_id, GenerationRequest::MODE_AI_ONLY, $sr_j2, 'w_dead2' );
	$sr_p3a = $articles_repo->create_wp_draft_only( array( 'title' => 'Stale Dup A', 'content_html' => '<p>A</p>', 'excerpt' => 'A' ), (string) $sr_jobs[2]['idempotency_key'], $admin_id, GenerationRequest::MODE_AI_ONLY, $sr_j3, 'w_dead3a' );
	$sr_p3b = $articles_repo->create_wp_draft_only( array( 'title' => 'Stale Dup B', 'content_html' => '<p>B</p>', 'excerpt' => 'B' ), (string) $sr_jobs[2]['idempotency_key'], $admin_id, GenerationRequest::MODE_AI_ONLY, $sr_j3, 'w_dead3b' );
	$created_posts[] = $sr_p2;
	$created_posts[] = $sr_p3a;
	$created_posts[] = $sr_p3b;

	$sr_stats = $job_repo->recover_stale_jobs_for_batch( $sr_bid, 360, 'rec_test', $articles_repo, $wpdb );
	$track_batch_resources( $sr_bid );
	$runner->assert_same( JobRepository::STATUS_QUEUED, $job_repo->find_by_id( $sr_j1, $wpdb )['status'] ?? '', 'Stale Recovery: 0 drafts re-queues job cleanly' );
	$runner->assert_same( JobRepository::STATUS_COMPLETED, $job_repo->find_by_id( $sr_j2, $wpdb )['status'] ?? '', 'Stale Recovery: 1 valid orphan draft adopts -> completed' );
	$runner->assert_same( JobRepository::STATUS_QUARANTINED, $job_repo->find_by_id( $sr_j3, $wpdb )['status'] ?? '', 'Stale Recovery: >=2 drafts quarantines non-destructively' );
	$runner->assert_same( JobRepository::STATUS_FAILED, $job_repo->find_by_id( $sr_j4, $wpdb )['status'] ?? '', 'Stale Recovery: 0 drafts at max_attempts=3 marks failed' );
	$runner->assert( is_object( get_post( $sr_p3a ) ) && is_object( get_post( $sr_p3b ) ), 'Stale Recovery preserves all quarantined drafts (0 wp_delete_post)' );

	// Extra late draft when canonical article already exists -> canonical reconciled + duplicate_late_wp_draft logged.
	$ld_extra_pid = $articles_repo->create_wp_draft_only( array( 'title' => 'Extra Late After Canonical', 'content_html' => '<p>Late</p>', 'excerpt' => 'Late' ), (string) $sr_jobs[1]['idempotency_key'], $admin_id, GenerationRequest::MODE_AI_ONLY, $sr_j2, 'w_very_late' );
	$created_posts[] = $ld_extra_pid;
	$ex_rec = $job_repo->reconcile_indeterminate_state( $sr_bid, $sr_j2, $articles_repo, $wpdb );
	$runner->assert( ! empty( $ex_rec['committed'] ) && count( (array) ( $ex_rec['extra_draft_ids'] ?? array() ) ) === 1, 'Canonical reconciliation flags extra late draft without deleting it' );
	$dup_log_cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logs_table} WHERE context = 'bulk' AND message = 'duplicate_late_wp_draft'" ); // phpcs:ignore
	$runner->assert( $dup_log_cnt >= 1, 'Canonical reconciliation records duplicate_late_wp_draft warning log' );

	// --- Scenario 20: K-06 Advisory Lock `skipped_locked` & backoff ---------
	$k6_batch = $make_batch( array( 'locked backoff keyword' ), GenerationRequest::MODE_AI_ONLY, 'K-06 Backoff Batch' );
	$k6_bid   = (int) $k6_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $k6_bid );
	$k6_lock_name = 'adab_bw_' . sha1( (string) $k6_bid );
	$second_wpdb->get_var( $second_wpdb->prepare( 'SELECT GET_LOCK( %s, 2 )', $k6_lock_name ) );
	try {
		$k6_worker = new BatchWorker( $batch_repo, $job_repo, $articles_repo, $gen_service, $prov_cfg, $res_cfg, $prem_features, $wpdb );
		$k6_res    = $k6_worker->process_batch_step( $k6_bid, 'cron' );
		$runner->assert_same( 'skipped_locked', $k6_res['status'] ?? '', 'K-06 returns skipped_locked when advisory lock is held' );
		$next_cron = wp_next_scheduled( BatchCronDispatcher::CRON_PROCESS_HOOK, array( $k6_bid ) );
		$delta     = is_int( $next_cron ) ? ( $next_cron - time() ) : -1;
		$runner->assert( $delta >= 55 && $delta <= 185, "K-06 skipped_locked backoff scheduled in [60, 180]s window (got {$delta}s)" );
	} finally {
		$second_wpdb->get_var( $second_wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $k6_lock_name ) );
		BatchCronDispatcher::clear_batch_cron_events( $k6_bid );
	}

	// --- Scenario 21: H-06 Cancel Lifecycle (`cancelling -> cancelled`) -------
	$h6_batch = $make_batch( array( 'h6 cancel active', 'h6 cancel queued' ), GenerationRequest::MODE_AI_ONLY, 'H-06 Cancel Batch' );
	$h6_bid   = (int) $h6_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $h6_bid );
	$h6_jobs = $job_repo->list_for_batch( $h6_bid, 1, 10 )['items'];
	$h6_j1   = (int) $h6_jobs[0]['id'];
	$h6_j2   = (int) $h6_jobs[1]['id'];
	// Put job 1 into processing, leave job 2 queued.
	$wpdb->update( $jobs_table, array( 'status' => JobRepository::STATUS_PROCESSING, 'attempts' => 1, 'locked_by' => 'w_h6', 'locked_at' => Database::now_utc() ), array( 'id' => $h6_j1 ) ); // phpcs:ignore
	$c_res1 = $prem_service->cancel_batch( $h6_bid, $admin_id );
	$runner->assert_same( BatchRepository::STATUS_CANCELLING, $c_res1['batch_status'] ?? '', 'H-06 Cancel with active processing job enters cancelling' );
	$runner->assert_same( JobRepository::STATUS_CANCELLED, $job_repo->find_by_id( $h6_j2, $wpdb )['status'] ?? '', 'H-06 Cancel marks queued job cancelled' );
	$runner->assert_same( JobRepository::STATUS_PROCESSING, $job_repo->find_by_id( $h6_j1, $wpdb )['status'] ?? '', 'H-06 Cancel preserves processing job untouched' );

	// Simulate final processing job ending FAILED -> cancelling MUST transition to cancelled!
	BatchTxExecutor::run_job_scoped_tx(
		$h6_bid,
		$h6_j1,
		static function ( object $conn, array $b_row, array $j_row ): array {
			$now = Database::now_utc();
			$conn->update(
				Database::table_name( 'jobs' ),
				array( 'status' => JobRepository::STATUS_FAILED, 'locked_by' => null, 'locked_at' => null, 'error_code' => 'mock_err', 'finished_at' => $now, 'updated_at' => $now ),
				array( 'id' => (int) $j_row['id'] )
			);
			$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $b_row['id'], (string) $b_row['status'], $now );
			return array( 'tx_action' => 'COMMIT', 'batch_status' => $sync['status'] );
		}
	);
	$h6_final = $batch_repo->find_by_id( $h6_bid, $wpdb );
	$runner->assert_same( BatchRepository::STATUS_CANCELLED, $h6_final['status'] ?? '', 'H-06 Final failed processing job transitions cancelling -> cancelled' );

	$retry_blocked = $prem_service->manual_retry_job( $h6_bid, $h6_j1, $admin_id );
	$runner->assert( ! $retry_blocked['ok'] && ( $retry_blocked['error_code'] ?? '' ) === 'retry_blocked_cancelling', 'H-06 Manual retry is blocked on cancelled/cancelling batch' );

	// --- Scenario 22: End-to-End AI-Only, Web Research, Fail-Closed, Retry, Pause/Resume, Auth, & UI ---
	// 22a. AI-Only batch of 2 jobs -> completed.
	$e2e_ai = $make_batch( array( 'e2e ai alpha', 'e2e ai beta' ), GenerationRequest::MODE_AI_ONLY, 'E2E AI-Only Batch' );
	$e2e_bid = (int) $e2e_ai['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $e2e_bid );
	$e2e_worker = new BatchWorker( $batch_repo, $job_repo, $articles_repo, $gen_service, $prov_cfg, $res_cfg, $prem_features, $wpdb );
	$s1 = $e2e_worker->process_batch_step( $e2e_bid, 'manual' );
	$s2 = $e2e_worker->process_batch_step( $e2e_bid, 'manual' );
	$track_batch_resources( $e2e_bid );
	$runner->assert_same( 'completed', $s1['status'] ?? '', 'E2E AI-Only Step 1 completes draft' );
	$runner->assert_same( 'completed', $s2['status'] ?? '', 'E2E AI-Only Step 2 completes draft' );
	$e2e_after = $batch_repo->find_by_id( $e2e_bid, $wpdb );
	$runner->assert_same( BatchRepository::STATUS_COMPLETED, $e2e_after['status'] ?? '', 'E2E AI-Only batch reaches completed' );
	$runner->assert_same( 2, (int) $e2e_after['completed_jobs'], 'E2E AI-Only batch records 2 completed_jobs' );

	// 22b. Web Research batch (1 success + 1 Tavily fail-closed + Manual Retry recovery).
	$e2e_wr = $make_batch( array( 'web research ok', 'web research retry' ), GenerationRequest::MODE_WEB_RESEARCH, 'E2E Web Research Batch' );
	$wr_bid = (int) $e2e_wr['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $wr_bid );
	$s_wr1 = $e2e_worker->process_batch_step( $wr_bid, 'manual' );
	$mock_state['tavily_fail'] = true;
	$s_wr2 = $e2e_worker->process_batch_step( $wr_bid, 'manual' );
	$mock_state['tavily_fail'] = false;
	$track_batch_resources( $wr_bid );

	$runner->assert_same( 'completed', $s_wr1['status'] ?? '', 'E2E Web Research job 1 succeeds with References & Tavily sources' );
	$runner->assert_same( 'failed', $s_wr2['status'] ?? '', 'E2E Web Research job 2 fails closed when Tavily returns HTTP 429 (0 silent fallback)' );
	$wr_mid = $batch_repo->find_by_id( $wr_bid, $wpdb );
	$runner->assert_same( BatchRepository::STATUS_COMPLETED_WITH_ERRORS, $wr_mid['status'] ?? '', 'Batch transitions to completed_with_errors when 1 succeeded and 1 failed' );

	// Pause/Resume check + Manual Retry on job 2.
	$wr_j2_id = (int) $job_repo->list_for_batch( $wr_bid, 1, 10 )['items'][1]['id'];
	$ret_res  = $prem_service->manual_retry_job( $wr_bid, $wr_j2_id, $admin_id );
	$runner->assert( ! empty( $ret_res['ok'] ) && ( $ret_res['batch_status'] ?? '' ) === BatchRepository::STATUS_RUNNING, 'Manual retry re-queues failed job and returns batch to running' );
	$s_wr2_retry = $e2e_worker->process_batch_step( $wr_bid, 'manual' );
	$track_batch_resources( $wr_bid );
	$runner->assert_same( 'completed', $s_wr2_retry['status'] ?? '', 'Retried Web Research job completes once Tavily recovers' );
	$wr_done = $batch_repo->find_by_id( $wr_bid, $wpdb );
	$runner->assert_same( BatchRepository::STATUS_COMPLETED, $wr_done['status'] ?? '', 'Batch transitions from completed_with_errors -> completed after retry succeeds' );

	// 22b-2. Manual Retry draft-adoption consistency when batch is completed_with_errors with remaining queued job.
	$ra_batch = $make_batch( array( 'retry adopt failed kw', 'retry adopt queued kw' ), GenerationRequest::MODE_AI_ONLY, 'Retry Adopt Consistency Batch' );
	$ra_bid   = (int) $ra_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $ra_bid );
	$ra_jobs = $job_repo->list_for_batch( $ra_bid, 1, 10 )['items'];
	$ra_j1   = (int) $ra_jobs[0]['id'];
	$ra_tok1 = (string) $ra_jobs[0]['idempotency_key'];
	$wpdb->update(
		$jobs_table,
		array(
			'status'      => JobRepository::STATUS_FAILED,
			'attempts'    => 1,
			'error_code'  => 'mock_err',
			'finished_at' => Database::now_utc(),
		),
		array( 'id' => $ra_j1 )
	); // phpcs:ignore
	$wpdb->update(
		$batches_table,
		array( 'status' => BatchRepository::STATUS_COMPLETED_WITH_ERRORS ),
		array( 'id' => $ra_bid )
	); // phpcs:ignore
	$ra_draft_pid = $articles_repo->create_wp_draft_only(
		array(
			'title'        => 'Retry Adopt Orphan Draft',
			'content_html' => '<p>Adopted draft body</p>',
			'excerpt'      => 'Adopted draft excerpt',
		),
		$ra_tok1,
		$admin_id,
		GenerationRequest::MODE_AI_ONLY,
		$ra_j1,
		'w_retry_adopt'
	);
	$created_posts[] = $ra_draft_pid;
	$ra_res          = $prem_service->manual_retry_job( $ra_bid, $ra_j1, $admin_id );
	$track_batch_resources( $ra_bid );
	$runner->assert(
		! empty( $ra_res['ok'] ) && ( $ra_res['status'] ?? '' ) === 'completed_adopted_on_retry',
		'Manual retry adopts valid existing WP draft without re-calling AI'
	);
	$runner->assert_same(
		BatchRepository::STATUS_RUNNING,
		$ra_res['batch_status'] ?? '',
		'Manual retry draft-adoption promotes completed_with_errors -> running when queued jobs remain'
	);
	$ra_after = $batch_repo->find_by_id( $ra_bid, $wpdb );
	$runner->assert_same(
		BatchRepository::STATUS_RUNNING,
		$ra_after['status'] ?? '',
		'Manual retry draft-adoption persists batch status=running when queued jobs remain'
	);
	BatchCronDispatcher::clear_batch_cron_events( $ra_bid );

	// 22c. Pause & Resume behavior (all jobs still queued).
	$pr_batch = $make_batch( array( 'pause resume kw' ), GenerationRequest::MODE_AI_ONLY, 'Pause Resume Batch' );
	$pr_bid   = (int) $pr_batch['batch_id'];
	BatchCronDispatcher::clear_batch_cron_events( $pr_bid );
	$pr_pending_sync = BatchTxExecutor::run_parent_first_tx(
		$pr_bid,
		static function ( object $conn, array $b_row ): array {
			$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $b_row['id'], (string) $b_row['status'], Database::now_utc() );
			return array(
				'tx_action'    => 'COMMIT',
				'batch_status' => $sync['status'],
			);
		}
	);
	$runner->assert_same( BatchRepository::STATUS_PENDING, $pr_pending_sync['batch_status'] ?? '', 'New pending batch with all queued jobs stays pending after recalculation' );
	$p_res = $prem_service->pause_batch( $pr_bid, $admin_id );
	$runner->assert_same( BatchRepository::STATUS_PAUSED, $p_res['batch_status'] ?? '', 'pause_batch() transitions batch to paused' );
	$step_paused = $e2e_worker->process_batch_step( $pr_bid, 'manual' );
	$runner->assert_same( 'batch_paused', $step_paused['status'] ?? '', 'Worker skips paused batch without claiming jobs' );
	$r_res = $prem_service->resume_batch( $pr_bid, $admin_id );
	$runner->assert_same( BatchRepository::STATUS_RUNNING, $r_res['batch_status'] ?? '', 'resume_batch() transitions paused -> running' );
	$pr_after_resume = $batch_repo->find_by_id( $pr_bid, $wpdb );
	$runner->assert_same( BatchRepository::STATUS_RUNNING, $pr_after_resume['status'] ?? '', 'Resumed batch persists status=running while all jobs remain queued' );
	BatchCronDispatcher::clear_batch_cron_events( $pr_bid );

	// 22d. Authorization: non-owner Editor denied access to Admin batch; explicit $user_id respected when current_user=0.
	wp_set_current_user( 0 );
	$auth_anon = $prem_service->authorize_batch_access( $e2e_bid, 0 );
	$runner->assert( is_array( $auth_anon ) && ( $auth_anon['error_code'] ?? '' ) === 'forbidden', 'Anonymous caller (user_id=0, current_user=0) is denied batch access' );
	$auth_admin_explicit = $prem_service->authorize_batch_access( $e2e_bid, $admin_id );
	$runner->assert( $auth_admin_explicit === null, 'Admin user_id is authorized via user_can() even when global current_user is 0' );
	if ( $editor_id > 0 && $editor_id !== $admin_id ) {
		$auth_editor_explicit = $prem_service->authorize_batch_access( $e2e_bid, $editor_id );
		$runner->assert( is_array( $auth_editor_explicit ) && ( $auth_editor_explicit['error_code'] ?? '' ) === 'forbidden', 'Non-owner Editor user_id is denied batch access even when global current_user is 0' );
		wp_set_current_user( $editor_id );
		$auth_denied = $prem_service->authorize_batch_access( $e2e_bid, $editor_id );
		$runner->assert( is_array( $auth_denied ) && ( $auth_denied['error_code'] ?? '' ) === 'forbidden', 'Editor cannot access another user batch' );
	}

	// 22e. BulkPage rendering (anonymous denied; Free locked; Premium renders; secret-free).
	wp_set_current_user( 0 );
	ob_start();
	BulkPage::render();
	$anon_bulk = ob_get_clean();
	$runner->assert( strpos( $anon_bulk, 'do not have permission' ) !== false, 'BulkPage denies anonymous user' );

	wp_set_current_user( $admin_id );
	$prev_get         = $_GET;
	$_GET['batch_id'] = (string) $e2e_bid;

	ob_start();
	BulkPage::render( $free_features );
	$free_bulk_html = ob_get_clean();
	$runner->assert( strpos( $free_bulk_html, 'Premium Feature Locked' ) !== false, 'BulkPage renders Premium Feature Locked gate when Free edition active' );
	$runner->assert( strpos( $free_bulk_html, 'Create Bulk Draft Batch' ) === false, 'BulkPage hides creation form when Free edition active' );

	ob_start();
	BulkPage::render( $prem_features );
	$bulk_html = ob_get_clean();
	$_GET      = $prev_get;

	$runner->assert( strpos( $bulk_html, 'Create Bulk Draft Batch' ) !== false && strpos( $bulk_html, 'adab-bulk-monitor' ) !== false, 'BulkPage renders creation form and live monitor on Premium' );
	$runner->assert( strpos( $bulk_html, $fake_gem_key ) === false && strpos( $bulk_html, $fake_tav_key ) === false, 'BulkPage HTML never leaks API keys' );

	// 22e.1 WordPress WP_Hook simulation: do_action invokes callback with '' as Argument #1 (must not TypeError).
	$bulk_hook_tag = 'adab_test_autoblog_page_' . Admin::BULK_SLUG;
	add_action( $bulk_hook_tag, array( BulkPage::class, 'render' ) );
	try {
		wp_set_current_user( 0 );
		ob_start();
		do_action( $bulk_hook_tag );
		$bulk_hook_anon = ob_get_clean();
		$runner->assert( strpos( $bulk_hook_anon, 'do not have permission' ) !== false, 'BulkPage WordPress hook callback with empty-string arg denies unauthorized user without TypeError' );

		wp_set_current_user( $admin_id );
		ob_start();
		do_action( $bulk_hook_tag );
		$bulk_hook_admin = ob_get_clean();
		$runner->assert(
			strpos( $bulk_hook_admin, 'adab-wrap' ) !== false
				&& ( strpos( $bulk_hook_admin, 'Create Bulk Draft Batch' ) !== false || strpos( $bulk_hook_admin, 'Premium Feature Locked' ) !== false ),
			'BulkPage WordPress hook callback renders cleanly for authorized admin without TypeError'
		);

		ob_start();
		BulkPage::render( '' );
		$bulk_str_arg = ob_get_clean();
		$runner->assert( strpos( $bulk_str_arg, 'adab-wrap' ) !== false, 'BulkPage::render(\'\') safely ignores empty-string argument' );
	} finally {
		remove_action( $bulk_hook_tag, array( BulkPage::class, 'render' ) );
	}

	// 22f. Subprocess capability / nonce / HTTP 405 probes.
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	foreach ( array( 'bulk-create-cap-denied', 'bulk-action-cap-denied' ) as $cap_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $cap_probe . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$cap_probe} denies unauthorized user with HTTP 403"
		);
	}
	foreach ( array( 'bulk-create-nonce-invalid', 'bulk-action-nonce-invalid' ) as $nonce_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $nonce_probe . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$nonce_probe} rejects invalid nonce"
		);
	}
	foreach ( array( 'bulk-ajax-status-cap-denied', 'bulk-ajax-step-cap-denied', 'bulk-ajax-status-nonce-invalid', 'bulk-ajax-step-nonce-invalid', 'bulk-ajax-step-get-rejected' ) as $ajax_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $ajax_probe . ' 2>&1' );
		$runner->assert(
			strpos( $out, '"success":false' ) !== false,
			"{$ajax_probe} returns JSON error"
		);
	}
} finally {
	BatchTxExecutor::reset_connection_poison_for_test( $wpdb );
	if ( $second_wpdb instanceof \wpdb ) {
		$second_wpdb->close();
	}
	foreach ( array_unique( $created_batches ) as $cb ) {
		if ( $cb > 0 ) {
			BatchCronDispatcher::clear_batch_cron_events( $cb );
			$wpdb->delete( $jobs_table, array( 'batch_id' => $cb ) ); // phpcs:ignore
			$wpdb->delete( $batches_table, array( 'id' => $cb ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_posts ) as $pid ) {
		if ( $pid > 0 ) {
			wp_delete_post( $pid, true );
		}
	}
	foreach ( array_unique( $created_arts ) as $aid ) {
		if ( $aid > 0 ) {
			$wpdb->delete( $research_table, array( 'article_id' => $aid ) ); // phpcs:ignore
			$wpdb->delete( $versions_table, array( 'article_id' => $aid ) ); // phpcs:ignore
			$wpdb->delete( $articles_table, array( 'id' => $aid ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_usage ) as $uid ) {
		if ( $uid > 0 ) {
			$wpdb->delete( $usage_table, array( 'id' => $uid ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_trans ) as $tk ) {
		delete_transient( $tk );
	}
	$wpdb->query( "DELETE FROM {$logs_table} WHERE context = 'bulk' AND message = 'duplicate_late_wp_draft'" ); // phpcs:ignore
	$wpdb->query( "DELETE FROM {$cfg_table}" ); // phpcs:ignore
	if ( is_array( $existing_cfgs ) ) {
		foreach ( $existing_cfgs as $row ) {
			unset( $row['id'] );
			$wpdb->insert( $cfg_table, $row ); // phpcs:ignore
		}
	}
	if ( $need_temp_env ) {
		putenv( 'ADAB_MASTER_KEY' );
	}
	wp_set_current_user( 0 );
}
