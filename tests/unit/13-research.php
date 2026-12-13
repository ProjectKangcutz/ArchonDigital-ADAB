<?php
/**
 * Stage 4 Web Research Engine (Tavily BYOK, Keyword Intent, SSRF/URL Hardening,
 * Research Context Integration, Schema v4, Atomic Persistence, Single Usage Log,
 * Feature Entitlements, Admin UI, & Security Probes):
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\GeneratePage;
use ArchonDigital\AutoBlog\Admin\ProvidersPage;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\ArticleValidator;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\Generation\PromptBuilder;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Research\KeywordAnalysisResult;
use ArchonDigital\AutoBlog\Research\KeywordAnalyzer;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchContext;
use ArchonDigital\AutoBlog\Research\ResearchContextBuilder;
use ArchonDigital\AutoBlog\Research\ResearchProviderInterface;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchReferenceFormatter;
use ArchonDigital\AutoBlog\Research\ResearchRequest;
use ArchonDigital\AutoBlog\Research\ResearchResult;
use ArchonDigital\AutoBlog\Research\ResearchSourceItem;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;
use ArchonDigital\AutoBlog\Research\TavilyProvider;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

$runner->suite( '13 Stage 4 Web Research Engine & Schema v4' );

global $wpdb;

// --- 1. Autoloader resolves all Stage 4 Research classes & interface --------
$runner->assert( interface_exists( ResearchProviderInterface::class ), 'interface_exists(ResearchProviderInterface)' );
$stage4_classes = array(
	ResearchRequest::class,
	ResearchSourceItem::class,
	ResearchResult::class,
	ResearchProviderRegistry::class,
	TavilyProvider::class,
	ResearchConfigRepository::class,
	KeywordAnalysisResult::class,
	KeywordAnalyzer::class,
	ResearchContext::class,
	ResearchContextBuilder::class,
	ResearchReferenceFormatter::class,
	ResearchSourceRepository::class,
);
foreach ( $stage4_classes as $class_name ) {
	$runner->assert( class_exists( $class_name ), "class_exists({$class_name})" );
}

// --- 2. Schema v4 (`adab_research_sources`) & migration v3 -> v4 ------------
$research_table = Database::table_name( 'research_sources' );
$keywords_table = Database::table_name( 'keywords' );
$articles_table = Database::table_name( 'articles' );
$versions_table = Database::table_name( 'article_versions' );
$usage_table    = Database::table_name( 'usage_logs' );
$cfg_table      = Database::table_name( 'provider_configs' );

$res_cols = $wpdb->get_results(
	$wpdb->prepare(
		"SELECT COLUMN_NAME, IS_NULLABLE
		 FROM information_schema.COLUMNS
		 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
		$research_table
	),
	ARRAY_A
);
$res_col_map = array();
if ( is_array( $res_cols ) ) {
	foreach ( $res_cols as $col_meta ) {
		$res_col_map[ (string) $col_meta['COLUMN_NAME'] ] = strtolower( (string) $col_meta['IS_NULLABLE'] );
	}
}
$runner->assert_same( 'yes', $res_col_map['article_id'] ?? '', 'adab_research_sources.article_id is NULLable in schema v4' );
foreach ( array( 'provider', 'research_token', 'extracted_content', 'published_date', 'fetched_at' ) as $v4_col ) {
	$runner->assert( array_key_exists( $v4_col, $res_col_map ), "adab_research_sources has schema v4 column {$v4_col}" );
}

$v4_messages = Installer::install_schema_v4();
$runner->assert_same( array(), $v4_messages, 'install_schema_v4() is idempotent on re-run' );

update_option( 'adab_schema_version', 3 );
$runner->assert( MigrationManager::run_pending(), 'MigrationManager upgrades cleanly from v3 to v4' );
$runner->assert_same( MigrationManager::TARGET_VERSION, MigrationManager::current_version(), 'schema version advances to TARGET_VERSION 4' );

// Regression: simulate pre-v4 Stage 3 `article_id BIGINT UNSIGNED NOT NULL`
// upgrade path safely (only when zero NULL article_id rows exist).
$null_article_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$research_table} WHERE article_id IS NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
if ( $null_article_rows === 0 ) {
	try {
		$wpdb->query( "ALTER TABLE `{$research_table}` MODIFY COLUMN `article_id` BIGINT UNSIGNED NOT NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'adab_schema_version', 3 );
		$runner->assert( MigrationManager::run_pending(), 'v3->v4 migration repairs NOT NULL article_id from Stage 3' );

		$repaired_nullable = $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'article_id'",
				$research_table
			)
		);
		$runner->assert_same( 'yes', strtolower( (string) $repaired_nullable ), 'Migrated research_sources.article_id transitions from NOT NULL to NULL' );

		$v4_indexes = $wpdb->get_col(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
				$research_table
			)
		);
		foreach ( array( 'uq_source_per_article', 'uq_source_per_session', 'idx_research_article', 'idx_research_token' ) as $req_idx ) {
			$runner->assert( in_array( $req_idx, $v4_indexes, true ), "v3->v4 migration preserves/adds index {$req_idx}" );
		}
		$runner->assert_same( array(), Installer::install_schema_v4(), 'install_schema_v4() remains idempotent after NOT NULL -> NULL upgrade' );
	} finally {
		Installer::install_schema_v4();
		update_option( 'adab_schema_version', MigrationManager::TARGET_VERSION, false );
	}
}

// Verify session-staged source persistence (SQL NULL), valid article_id, invalid 0/dual-NULL rejection, and attach flow.
$max_res_art_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(article_id), 0) FROM {$research_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$staged_tok     = 'stage4_null_check_' . bin2hex( random_bytes( 8 ) );
$attached_tok   = 'stage4_attach_check_' . bin2hex( random_bytes( 8 ) );
$direct_art_id  = $max_res_art_id + 10001;
$attach_art_id  = $max_res_art_id + 10002;
$staged_repo   = new ResearchSourceRepository();
$staged_src    = array(
	new ResearchSourceItem( 'https://example.org/stage4-null-test', 'Stage 4 Null Check', 'Snippet', 'example.org', 0.85, null, null, 'tavily' ),
);
try {
	// 1) article_id = NULL + valid research_token => SQL NULL stored.
	$staged_count = $staged_repo->save_sources( null, $staged_tok, $staged_src );
	$runner->assert_same( 1, $staged_count, 'ResearchSourceRepository inserts staged source with article_id = NULL' );
	$staged_rows = $staged_repo->find_by_research_token( $staged_tok );
	$runner->assert(
		is_array( $staged_rows ) && count( $staged_rows ) === 1 && array_key_exists( 'article_id', $staged_rows[0] ),
		'Staged research_sources row includes article_id column key'
	);
	$runner->assert_same( null, $staged_rows[0]['article_id'], 'Staged research_sources row stores SQL NULL for article_id' );
	$sql_null_matches = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$research_table} WHERE research_token = %s AND article_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$staged_tok
		)
	);
	$runner->assert_same( 1, $sql_null_matches, 'MySQL query confirms article_id IS NULL for staged research_sources row' );

	// 2) Valid positive article_id + valid research_token => article_id stored as integer ID.
	$direct_count = $staged_repo->save_sources( $direct_art_id, $attached_tok, $staged_src );
	$runner->assert_same( 1, $direct_count, 'ResearchSourceRepository inserts source with valid article_id and research_token' );
	$direct_rows = $staged_repo->find_by_article_id( $direct_art_id );
	$runner->assert_same( (string) $direct_art_id, (string) ( $direct_rows[0]['article_id'] ?? '' ), 'research_sources row stores valid integer article_id' );

	// 3) Both NULL (and NULL + whitespace token) rejected.
	try {
		$staged_repo->save_sources( null, '   ', $staged_src );
		$runner->assert( false, 'ResearchSourceRepository rejects NULL article_id with empty research_token' );
	} catch ( \InvalidArgumentException $e ) {
		$runner->assert( true, 'ResearchSourceRepository rejects NULL article_id with empty research_token' );
	}

	// 4) article_id = 0 rejected as invalid article ID (both save_sources and save_for_article).
	try {
		$staged_repo->save_sources( 0, $staged_tok, $staged_src );
		$runner->assert( false, 'ResearchSourceRepository::save_sources() rejects article_id = 0' );
	} catch ( \InvalidArgumentException $e ) {
		$runner->assert( true, 'ResearchSourceRepository::save_sources() rejects article_id = 0' );
	}
	try {
		$staged_repo->save_for_article( 0, $staged_tok, $staged_src );
		$runner->assert( false, 'ResearchSourceRepository::save_for_article() rejects article_id = 0' );
	} catch ( \InvalidArgumentException $e ) {
		$runner->assert( true, 'ResearchSourceRepository::save_for_article() rejects article_id = 0' );
	}

	// 5) Staged NULL row can be attached to an article after generation succeeds.
	$attached_num = $staged_repo->attach_to_article( $staged_tok, $attach_art_id );
	$runner->assert_same( 1, $attached_num, 'attach_to_article() links staged SQL NULL row to article_id' );
	$linked_rows = $staged_repo->find_by_article_id( $attach_art_id );
	$runner->assert_same( (string) $attach_art_id, (string) ( $linked_rows[0]['article_id'] ?? '' ), 'Attached staged row persists target article_id' );
	$remaining_nulls = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$research_table} WHERE research_token = %s AND article_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$staged_tok
		)
	);
	$runner->assert_same( 0, $remaining_nulls, 'Attached staged row no longer has article_id IS NULL' );
} finally {
	$wpdb->delete( $research_table, array( 'research_token' => $staged_tok ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->delete( $research_table, array( 'research_token' => $attached_tok ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

// --- 3. HttpTransport 2 MiB response size bound -----------------------------
$oversized_body_transport = new HttpTransport(
	static function () {
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => str_repeat( 'a', HttpTransport::MAX_RESPONSE_BYTES + 10 ),
		);
	}
);
try {
	$oversized_body_transport->get( 'https://api.tavily.com/usage', array(), 15 );
	$runner->assert( false, 'HttpTransport rejects >2 MiB body' );
} catch ( ProviderException $e ) {
	$runner->assert_same( 'response_too_large', $e->error_code(), 'HttpTransport maps >2 MiB body to response_too_large' );
}

$oversized_hdr_transport = new HttpTransport(
	static function () {
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'content-length' => (string) ( HttpTransport::MAX_RESPONSE_BYTES + 1 ) ),
			'body'     => '{}',
		);
	}
);
try {
	$oversized_hdr_transport->post_json( 'https://api.tavily.com/search', array(), array( 'query' => 'seo' ), 20 );
	$runner->assert( false, 'HttpTransport rejects >2 MiB Content-Length header' );
} catch ( ProviderException $e ) {
	$runner->assert_same( 'response_too_large', $e->error_code(), 'HttpTransport maps >2 MiB Content-Length to response_too_large' );
}

// --- 4. TavilyProvider GET /usage, POST /search, & error mapping ------------
$fake_tavily_key = 'tvly-test-stage4-' . bin2hex( random_bytes( 6 ) );
$tavily_captured = array();
$tavily_mock     = new TavilyProvider(
	new HttpTransport(
		static function ( string $url, array $args ) use ( &$tavily_captured ) {
			$tavily_captured[] = array( 'url' => $url, 'args' => $args );
			if ( substr( $url, -6 ) === '/usage' ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'key'     => array( 'usage' => 4, 'limit' => 1000 ),
							'account' => array( 'current_plan' => 'Bootstrap' ),
						)
					),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'query'   => 'wordpress core web vitals',
						'results' => array(
							array(
								'title'          => 'Core Web Vitals Documentation',
								'url'            => 'https://web.dev/articles/vitals?utm_source=tavily#intro',
								'content'        => 'Core Web Vitals measure loading, interactivity, and visual stability.',
								'score'          => 0.9312,
								'published_date' => '2026-01-15',
							),
						),
						'usage'   => array( 'credits' => 1 ),
					)
				),
			);
		}
	)
);

$tavily_test_res = $tavily_mock->test_connection( $fake_tavily_key, 99 );
$runner->assert( $tavily_test_res->ok, 'Tavily test_connection() succeeds on GET /usage 200 with key/account JSON' );
$runner->assert_same( '', $tavily_test_res->model, 'Tavily test_connection() leaves model empty string' );
$runner->assert_same( 'https://api.tavily.com/usage', $tavily_captured[0]['url'] ?? '', 'Tavily test_connection() calls GET https://api.tavily.com/usage' );
$runner->assert_same( 'GET', $tavily_captured[0]['args']['method'] ?? '', 'Tavily test_connection() uses HTTP GET' );
$runner->assert_same( 30, $tavily_captured[0]['args']['timeout'] ?? 0, 'Tavily test_connection() upper-clamps timeout to 30s' );
$runner->assert_same( 'Bearer ' . $fake_tavily_key, $tavily_captured[0]['args']['headers']['Authorization'] ?? '', 'Tavily sends Authorization Bearer header' );
$runner->assert( strpos( (string) ( $tavily_captured[0]['url'] ?? '' ), $fake_tavily_key ) === false, 'Tavily API key absent from GET /usage URL' );

$search_req = new ResearchRequest( 'wordpress core web vitals', 'basic', 'general', 25, 'month' );
$search_res = $tavily_mock->search( $fake_tavily_key, $search_req, 120 );
$runner->assert( $search_res->ok, 'Tavily search() succeeds on valid 200 payload' );
$runner->assert_same( 1, count( $search_res->sources ), 'Tavily search() parses result items' );
$runner->assert_same( 1.0, $search_res->credits_used, 'Tavily search() extracts usage.credits' );
$runner->assert_same( 'https://api.tavily.com/search', $tavily_captured[1]['url'] ?? '', 'Tavily search() calls POST https://api.tavily.com/search' );
$runner->assert_same( 60, $tavily_captured[1]['args']['timeout'] ?? 0, 'Tavily search() upper-clamps timeout to 60s' );
$runner->assert_same( 0, $tavily_captured[1]['args']['redirection'] ?? -1, 'Tavily search() enforces redirection = 0' );
$runner->assert( strpos( (string) ( $tavily_captured[1]['url'] ?? '' ), $fake_tavily_key ) === false, 'Tavily API key absent from POST /search URL' );

$tavily_body = json_decode( (string) ( $tavily_captured[1]['args']['body'] ?? '' ), true );
$runner->assert_same( 8, $tavily_body['max_results'] ?? 0, 'Tavily max_results clamped to maximum 8' );
$runner->assert_same( 'basic', $tavily_body['search_depth'] ?? '', 'Tavily search_depth sent as basic' );
$runner->assert_same( false, $tavily_body['include_answer'] ?? true, 'Tavily enforces include_answer = false' );
$runner->assert_same( false, $tavily_body['include_images'] ?? true, 'Tavily enforces include_images = false' );
$runner->assert_same( false, $tavily_body['include_raw_content'] ?? true, 'Tavily enforces include_raw_content = false' );
$runner->assert_same( true, $tavily_body['include_usage'] ?? false, 'Tavily enforces include_usage = true' );
$runner->assert( ! array_key_exists( 'auto_parameters', $tavily_body ), 'Tavily payload omits auto_parameters' );
$runner->assert( ! array_key_exists( 'chunks_per_source', $tavily_body ), 'Tavily basic search omits chunks_per_source' );

$tavily_err_map = array(
	302 => 'unexpected_redirect',
	400 => 'bad_request',
	401 => 'auth_failed',
	403 => 'auth_failed',
	429 => 'rate_limited',
	432 => 'plan_limit_exceeded',
	433 => 'payg_limit_exceeded',
	500 => 'server_error',
);
foreach ( $tavily_err_map as $http_code => $expected_err ) {
	$calls_for_err = 0;
	$sentinel_body = 'RAW_TAVILY_SECRET_LEAK_' . $http_code . '_' . $fake_tavily_key;
	$t_err         = new TavilyProvider(
		new HttpTransport(
			static function () use ( &$calls_for_err, $http_code, $sentinel_body ) {
				$calls_for_err++;
				return array( 'response' => array( 'code' => $http_code ), 'body' => $sentinel_body );
			}
		)
	);
	$res_err = $t_err->search( $fake_tavily_key, new ResearchRequest( 'seo keyword test' ), 15 );
	$runner->assert( ! $res_err->ok && $res_err->error_code === $expected_err, "Tavily search maps HTTP {$http_code} => {$expected_err}" );
	$runner->assert_same( 1, $calls_for_err, "Tavily HTTP {$http_code} runs with 0 retries" );
	$runner->assert( strpos( $res_err->message, $sentinel_body ) === false, "Tavily HTTP {$http_code} does not leak body or key" );
}

// Invalid /usage 200 HTML rejected; missing usage.credits keeps NULL.
$html_200_tavily = new TavilyProvider(
	new HttpTransport(
		static function ( string $url ) {
			if ( substr( $url, -6 ) === '/usage' ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => '<html>Login</html>' );
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'results' => array() ) ),
			);
		}
	)
);
$bad_usage_res = $html_200_tavily->test_connection( $fake_tavily_key, 15 );
$runner->assert( ! $bad_usage_res->ok && $bad_usage_res->error_code === 'invalid_response', 'Tavily rejects non-JSON 200 /usage body' );
$no_credits_res = $html_200_tavily->search( $fake_tavily_key, new ResearchRequest( 'seo test' ), 15 );
$runner->assert( $no_credits_res->ok && $no_credits_res->credits_used === null, 'Tavily preserves credits_used = NULL when usage.credits omitted' );

// --- 5. KeywordAnalyzer deterministic intent & zero API calls ---------------
$kw_info = KeywordAnalyzer::analyze( "  Cara Optimasi   Core Web Vitals  ", 'id' );
$runner->assert_same( KeywordAnalysisResult::INTENT_INFORMATIONAL, $kw_info->intent, 'KeywordAnalyzer detects informational intent' );
$runner->assert_same( hash( 'sha256', 'cara optimasi core web vitals' ), $kw_info->keyword_hash, 'KeywordAnalyzer produces deterministic normalized hash' );
$runner->assert_same( 'general', $kw_info->suggested_topic_scope, 'Non-news keyword defaults to general topic scope' );

$kw_commercial_en = KeywordAnalyzer::analyze( 'best wordpress caching plugin comparison 2026', 'en' );
$runner->assert_same( KeywordAnalysisResult::INTENT_COMMERCIAL, $kw_commercial_en->intent, 'KeywordAnalyzer detects commercial intent' );
$runner->assert_same( 'general', $kw_commercial_en->suggested_topic_scope, 'Commercial keyword with year 2026 keeps general topic scope' );

$kw_commercial_id = KeywordAnalyzer::analyze( 'perbandingan plugin seo wordpress terbaik 2026', 'id' );
$runner->assert_same( KeywordAnalysisResult::INTENT_COMMERCIAL, $kw_commercial_id->intent, 'KeywordAnalyzer detects Indonesian commercial intent even with year 2026' );
$runner->assert_same( 'general', $kw_commercial_id->suggested_topic_scope, 'Indonesian commercial keyword with year 2026 keeps general topic scope' );

$runner->assert_same( KeywordAnalysisResult::INTENT_TRANSACTIONAL, KeywordAnalyzer::analyze( 'harga paket hosting wordpress cloud', 'id' )->intent, 'KeywordAnalyzer detects transactional intent' );
$runner->assert_same( KeywordAnalysisResult::INTENT_NAVIGATIONAL, KeywordAnalyzer::analyze( 'tavily api dashboard login docs', 'en' )->intent, 'KeywordAnalyzer detects navigational intent' );

$kw_news = KeywordAnalyzer::analyze( 'update algoritma google core terbaru hari ini', 'id' );
$runner->assert_same( KeywordAnalysisResult::INTENT_NEWS_TIME_SENSITIVE, $kw_news->intent, 'KeywordAnalyzer detects news_time_sensitive intent' );
$runner->assert( $kw_news->is_time_sensitive && $kw_news->suggested_topic_scope === 'news', 'Time-sensitive keyword suggests news topic scope' );

$kw_news_en = KeywordAnalyzer::analyze( 'breaking wordpress security news today', 'en' );
$runner->assert_same( KeywordAnalysisResult::INTENT_NEWS_TIME_SENSITIVE, $kw_news_en->intent, 'KeywordAnalyzer detects English breaking news intent' );
$runner->assert( $kw_news_en->is_time_sensitive && $kw_news_en->suggested_topic_scope === 'news', 'English breaking news keyword suggests news topic scope' );

$kw_info_year = KeywordAnalyzer::analyze( 'panduan belajar technical seo 2026', 'id' );
$runner->assert_same( KeywordAnalysisResult::INTENT_INFORMATIONAL, $kw_info_year->intent, 'KeywordAnalyzer keeps informational intent when year 2026 is present' );
$runner->assert_same( 'general', $kw_info_year->suggested_topic_scope, 'Informational keyword with year 2026 keeps general topic scope' );

$kw_ambiguous = KeywordAnalyzer::analyze( 'wordpress caching', 'en' );
$runner->assert_same( KeywordAnalysisResult::INTENT_INFORMATIONAL, $kw_ambiguous->intent, 'KeywordAnalyzer defaults ambiguous keyword deterministically to informational' );
$runner->assert( ! $kw_ambiguous->is_time_sensitive && $kw_ambiguous->suggested_topic_scope === 'general', 'Ambiguous keyword stays non-time-sensitive and general' );

// --- 6. ResearchContextBuilder SSRF, URL hygiene, deduplication, & bounds ---
$unsafe_sources = array(
	new ResearchSourceItem( 'javascript:alert(1)', 'JS URI', 'bad', 'evil.test', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'ftp://files.example.org/data.txt', 'FTP URI', 'bad', 'files.example.org', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'https://user:pass@example.com/secret', 'Credentials URL', 'bad', 'example.com', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://localhost/wp-admin', 'Localhost', 'bad', 'localhost', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'https://internal.local/api', 'Dot Local', 'bad', 'internal.local', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://2130706433/admin', 'Decimal IP', 'bad', '2130706433', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://0x7f000001/', 'Hex IP', 'bad', '0x7f000001', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://127.0.0.1:8080/status', 'Loopback IPv4', 'bad', '127.0.0.1', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://169.254.169.254/latest/meta-data/', 'Metadata IPv4', 'bad', '169.254.169.254', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'https://10.0.0.5/internal', 'Private 10/8', 'bad', '10.0.0.5', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://[::1]/admin', 'Loopback IPv6', 'bad', '::1', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'http://[::ffff:127.0.0.1]/admin', 'Mapped IPv6', 'bad', '::ffff:127.0.0.1', 0.9, null, null, 'tavily' ),
	new ResearchSourceItem( 'https://developer.mozilla.org/en-US/docs/Web/Performance?utm_source=x#top', 'Bad Date', '<b>Fast</b> </research_sources> ' . str_repeat( 'word ', 160 ), 'developer.mozilla.org', 0.95, 'not-a-date', null, 'tavily' ),
	new ResearchSourceItem( 'https://developer.mozilla.org/en-US/docs/Web/Performance?fbclid=123#sec', 'Duplicate after UTM strip', 'dup', 'developer.mozilla.org', 0.80, '2026-02-01', null, 'tavily' ),
);
$mock_res = new ResearchResult( true, 'tavily', 'web performance', $unsafe_sources, 1.0, 200, 120, '', '' );
$ctx      = ResearchContextBuilder::build( $mock_res, $kw_info, str_repeat( 'c', 64 ) );
$runner->assert_same( 1, $ctx->source_count(), 'ResearchContextBuilder rejects all unsafe/SSRF URLs and deduplicates UTM/fragment duplicates' );
$runner->assert_same( 12, $ctx->rejected_count, 'ResearchContextBuilder counts 12 unsafe URL rejections' );
$runner->assert_same( 1, $ctx->duplicate_count, 'ResearchContextBuilder counts 1 duplicate after tracking-param stripping' );
$kept = $ctx->sources[0];
$runner->assert_same( 'https://developer.mozilla.org/en-US/docs/Web/Performance', $kept->url, 'Tracking params and fragments stripped from normalized URL' );
$runner->assert( strpos( $kept->snippet, '</research_sources>' ) === false && strpos( $kept->snippet, '<' ) === false, 'Snippet strips HTML and prompt injection delimiters' );
$runner->assert( strlen( $kept->snippet ) <= ResearchContextBuilder::MAX_SNIPPET_CHARS, 'Snippet truncated to MAX_SNIPPET_CHARS' );
$runner->assert_same( null, $kept->published_date, 'Invalid published_date coerced cleanly to NULL' );
$runner->assert_same( null, $kept->extracted_content, 'extracted_content remains NULL by default' );

// --- 7. PromptBuilder, ArticleValidator link allowlist, & ReferenceFormatter -
$req_web_sample = new GenerationRequest( 'Core Web Vitals optimization', 'en', 'medium', 'editorial', 'Engineers', str_repeat( 'd', 64 ), 'core web vitals', GenerationRequest::MODE_WEB_RESEARCH );
$prompt_web     = PromptBuilder::build( $req_web_sample, array( array( 'id' => 1, 'name' => 'General' ) ), $ctx );
$runner->assert( strpos( $prompt_web['user'], '<research_sources type="untrusted_data">' ) !== false, 'PromptBuilder adds <research_sources type="untrusted_data"> wrapper' );
$runner->assert( strpos( $prompt_web['user'], '<keyword_intent>' ) !== false, 'PromptBuilder adds <keyword_intent> metadata' );
$runner->assert( strpos( $prompt_web['system'], 'Do NOT write your own URLs, <a href> links' ) !== false, 'PromptBuilder system rules forbid LLM-authored external URLs' );

$long_html_with_hallucinated_link = '<p>Introduction explaining <a href="https://hallucinated.example/fake">invented claim</a> and <a href="https://developer.mozilla.org/en-US/docs/Web/Performance">MDN guide</a> cleanly.</p>'
	. '<h2>Core Metrics</h2>'
	. '<p>' . str_repeat( 'Detailed optimization explanation with verified engineering terminology and practical analysis. ', 16 ) . '</p>';
$hallucinated_payload = (string) wp_json_encode(
	array(
		'title'           => 'Core Web Vitals Optimization With Real References',
		'excerpt'         => 'Structured guide covering Core Web Vitals optimization backed by validated references.',
		'content_html'    => $long_html_with_hallucinated_link,
		'seo_title'       => 'Core Web Vitals Optimization Guide',
		'seo_description' => 'Learn verified Core Web Vitals optimization practices with grounded reference links.',
		'category_id'     => 1,
		'tags'            => array( 'Core Web Vitals', 'Performance', 'WordPress' ),
	)
);
$val_web = ArticleValidator::validate( $hallucinated_payload, array( array( 'id' => 1, 'name' => 'General' ) ), $ctx->allowed_urls );
$runner->assert( strpos( $val_web['content_html'], 'hallucinated.example' ) === false && strpos( $val_web['content_html'], 'invented claim' ) !== false, 'ArticleValidator strips ungrounded URL down to inner text' );
$runner->assert( strpos( $val_web['content_html'], 'https://developer.mozilla.org/en-US/docs/Web/Performance' ) !== false, 'ArticleValidator retains allowlisted source URL' );

$with_refs_en = ResearchReferenceFormatter::append_references( $val_web['content_html'], $ctx->sources, 'en' );
$runner->assert( strpos( $with_refs_en, '<h2>References</h2>' ) !== false && strpos( $with_refs_en, 'rel="noopener noreferrer"' ) !== false, 'ResearchReferenceFormatter appends deterministic English References section' );
$with_refs_id = ResearchReferenceFormatter::append_references( $val_web['content_html'], $ctx->sources, 'id' );
$runner->assert( strpos( $with_refs_id, '<h2>Referensi</h2>' ) !== false, 'ResearchReferenceFormatter appends deterministic Indonesian Referensi section' );

// --- 8. Repository isolation, GenerationService E2E, Rollback, UsageLogs ---
$existing_default_cfgs  = $wpdb->get_results( "SELECT * FROM {$cfg_table} WHERE name = 'default'", ARRAY_A ); // phpcs:ignore
$existing_research_cfgs = $wpdb->get_results( "SELECT * FROM {$cfg_table} WHERE name = 'research'", ARRAY_A ); // phpcs:ignore
$prev_master_env        = getenv( 'ADAB_MASTER_KEY' );
$need_temp_env          = ! ( defined( 'ADAB_MASTER_KEY' ) && is_string( ADAB_MASTER_KEY ) && ADAB_MASTER_KEY !== '' )
	&& ( $prev_master_env === false || $prev_master_env === '' );
if ( $need_temp_env ) {
	putenv( 'ADAB_MASTER_KEY=' . base64_encode( random_bytes( 32 ) ) );
}

$created_posts    = array();
$created_arts     = array();
$created_keywords = array();
$created_usage    = array();
$created_trans    = array();
$admins           = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
$admin_id         = $admins ? (int) $admins[0]->ID : 0;

try {
	$wpdb->query( "DELETE FROM {$cfg_table} WHERE name IN ('default', 'research')" ); // phpcs:ignore

	$test_secrets  = new SecretManager( base64_encode( random_bytes( 32 ) ) );
	$no_secrets    = new SecretManager( '' );
	$res_cfg_repo  = new ResearchConfigRepository();
	$llm_transport = new HttpTransport(
		static function () use ( &$llm_calls, $hallucinated_payload ) {
			$llm_calls++;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'candidates'    => array(
							array(
								'finishReason' => 'STOP',
								'content'      => array( 'parts' => array( array( 'text' => $hallucinated_payload ) ) ),
							),
						),
						'usageMetadata' => array( 'promptTokenCount' => 450, 'candidatesTokenCount' => 720 ),
					)
				),
			);
		}
	);
	$llm_calls     = 0;
	$llm_registry  = new ProviderRegistry( $llm_transport );
	$llm_cfg_repo  = new ProviderConfigRepository( $llm_registry );
	$fake_gem_key  = 'AIzaStage4Gem_' . bin2hex( random_bytes( 5 ) );
	$llm_cfg_repo->save_all(
		'gemini',
		array(
			'gemini' => array(
				'model'           => 'gemini-3.8-flash',
				'timeout_seconds' => 45,
				'api_key'         => $fake_gem_key,
			),
		),
		$test_secrets
	);

	// Fail closed saving Tavily key without ADAB_MASTER_KEY.
	try {
		$res_cfg_repo->save( 'tavily', array( 'api_key' => $fake_tavily_key, 'is_active' => true ), $no_secrets );
		$runner->assert( false, 'ResearchConfigRepository::save() fails closed without ADAB_MASTER_KEY' );
	} catch ( SecretUnavailableException $e ) {
		$runner->assert( true, 'ResearchConfigRepository::save() fails closed without ADAB_MASTER_KEY' );
	}

	// Save Tavily encrypted key & verify strict isolation from LLM rows.
	$res_cfg_repo->save(
		'tavily',
		array(
			'timeout_seconds'      => 200,
			'default_search_depth' => 'basic',
			'default_max_results'  => 12,
			'api_key'              => $fake_tavily_key,
			'is_active'            => true,
		),
		$test_secrets
	);
	$tavily_safe_cfg = $res_cfg_repo->get( 'tavily' );
	$runner->assert_same( 60, $tavily_safe_cfg['timeout_seconds'] ?? 0, 'ResearchConfigRepository upper-clamps timeout to 60s' );
	$runner->assert_same( 8, $tavily_safe_cfg['default_max_results'] ?? 0, 'ResearchConfigRepository upper-clamps max_results to 8' );
	$runner->assert( ! array_key_exists( 'encrypted_key', $tavily_safe_cfg ), 'ResearchConfigRepository::get() never exposes ciphertext' );
	$runner->assert_same( $fake_tavily_key, $res_cfg_repo->decrypt_key( 'tavily', $test_secrets ), 'ResearchConfigRepository roundtrips Tavily key' );
	$runner->assert_same( 'gemini', $llm_cfg_repo->get_active_provider(), 'Saving/activating Tavily does NOT affect active LLM provider' );
	$runner->assert_same( $fake_gem_key, $llm_cfg_repo->decrypt_key( 'gemini', $test_secrets ), 'Saving Tavily does NOT alter LLM encrypted key' );

	// Free edition cannot bypass Premium gate for web_research (even via forged POST input).
	$tavily_calls  = 0;
	$res_transport = new HttpTransport(
		static function () use ( &$tavily_calls ) {
			$tavily_calls++;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'results' => array(
							array(
								'title'   => 'MDN Web Performance Guide',
								'url'     => 'https://developer.mozilla.org/en-US/docs/Web/Performance',
								'content' => 'Verified web performance optimization metrics and best practices.',
								'score'   => 0.91,
							),
						),
						'usage'   => array( 'credits' => 1 ),
					)
				),
			);
		}
	);
	$res_reg      = new ResearchProviderRegistry( $res_transport );
	$articles     = new ArticleRepository();
	$sources_repo = new ResearchSourceRepository();

	$free_svc = new GenerationService(
		$llm_registry,
		$llm_cfg_repo,
		$articles,
		new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state() ) ),
		$test_secrets,
		$res_reg,
		$res_cfg_repo,
		$sources_repo
	);
	$tok_free_block   = GenerationService::issue_token( $admin_id );
	$created_trans[]  = GenerationService::token_transient_key( $admin_id, $tok_free_block );
	$free_block_res   = $free_svc->generate_and_save_draft(
		GenerationRequest::from_array(
			array(
				'keyword'          => 'core web vitals',
				'topic'            => 'Blocked Web Research On Free Edition',
				'generation_mode'  => 'web_research',
				'generation_token' => $tok_free_block,
			)
		),
		$admin_id
	);
	$runner->assert_same( 'feature_unavailable', $free_block_res['error_code'], 'Free edition blocks web_research generation with feature_unavailable' );
	$runner->assert_same( 0, $tavily_calls, 'Blocked Free web_research triggers 0 Tavily calls' );
	$runner->assert_same( 0, $llm_calls, 'Blocked Free web_research triggers 0 LLM calls' );

	// Free edition + ai_only continues working WITHOUT any Tavily key configured.
	$res_cfg_repo->clear_key( 'tavily' );
	$runner->assert_same( 'gemini', $llm_cfg_repo->get_active_provider(), 'Clearing Tavily key does NOT deactivate Gemini LLM provider' );
	$tok_free_ai     = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_free_ai );
	$free_ai_res     = $free_svc->generate_and_save_draft(
		GenerationRequest::from_array(
			array(
				'keyword'          => 'ai only regression check',
				'topic'            => 'AI-Only Generation Without Tavily',
				'generation_mode'  => 'ai_only',
				'generation_token' => $tok_free_ai,
			)
		),
		$admin_id
	);
	$runner->assert( $free_ai_res['ok'] && $free_ai_res['research_mode'] === 'ai_only', 'Free edition ai_only succeeds without Tavily configured' );
	if ( ! empty( $free_ai_res['article_id'] ) ) {
		$created_arts[] = (int) $free_ai_res['article_id'];
	}
	if ( ! empty( $free_ai_res['post_id'] ) ) {
		$created_posts[] = (int) $free_ai_res['post_id'];
	}
	$free_ai_usage_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$usage_table} WHERE article_id = %d AND operation = 'article_generation' ORDER BY id DESC LIMIT 1", (int) ( $free_ai_res['article_id'] ?? 0 ) ) ); // phpcs:ignore
	if ( $free_ai_usage_id > 0 ) {
		$created_usage[] = $free_ai_usage_id;
	}

	// Re-save Tavily key and run Premium Web Research E2E.
	$res_cfg_repo->save( 'tavily', array( 'api_key' => $fake_tavily_key, 'is_active' => true ), $test_secrets );
	$prem_svc = new GenerationService(
		$llm_registry,
		$llm_cfg_repo,
		$articles,
		new FeatureManager(
			EntitlementResolver::for_testing(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
					'server_issued' => true,
				)
			)
		),
		$test_secrets,
		$res_reg,
		$res_cfg_repo,
		$sources_repo
	);

	// Pre-seed keyword with non-null volume/difficulty to ensure upsert preserves existing metrics.
	$kw_test_phrase = 'core web vitals wordpress';
	$kw_test_hash   = KeywordAnalyzer::analyze( $kw_test_phrase, 'en' )->keyword_hash;
	$wpdb->insert(
		$keywords_table,
		array(
			'keyword'      => $kw_test_phrase,
			'keyword_hash' => $kw_test_hash,
			'language'     => 'en',
			'status'       => 'new',
			'intent'       => null,
			'volume'       => 1200,
			'difficulty'   => 35,
			'created_at'   => Database::now_utc(),
			'updated_at'   => Database::now_utc(),
		)
	); // phpcs:ignore
	$seeded_kw_id = (int) $wpdb->insert_id;
	if ( $seeded_kw_id > 0 ) {
		$created_keywords[] = $seeded_kw_id;
	}

	$tok_web_e2e     = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_web_e2e );
	$web_req_e2e     = GenerationRequest::from_array(
		array(
			'keyword'          => $kw_test_phrase,
			'topic'            => 'Optimizing Core Web Vitals With Verified Sources',
			'language'         => 'en',
			'generation_mode'  => 'web_research',
			'search_depth'     => 'basic',
			'max_results'      => 5,
			'generation_token' => $tok_web_e2e,
		)
	);

	$tavily_calls_before = $tavily_calls;
	$llm_calls_before    = $llm_calls;
	$web_e2e_res         = $prem_svc->generate_and_save_draft( $web_req_e2e, $admin_id );

	$runner->assert( $web_e2e_res['ok'] && ! $web_e2e_res['deduplicated'], 'Premium Web Research generation succeeds E2E' );
	$runner->assert_same( 1, $tavily_calls - $tavily_calls_before, 'Web Research E2E calls Tavily once' );
	$runner->assert_same( 1, $llm_calls - $llm_calls_before, 'Web Research E2E calls LLM once' );
	$runner->assert_same( 'web_research', $web_e2e_res['research_mode'], 'Web Research result marks research_mode = web_research' );
	$runner->assert_same( 1, $web_e2e_res['source_count'], 'Web Research result returns source_count = 1' );

	$web_art_id      = (int) ( $web_e2e_res['article_id'] ?? 0 );
	$web_post_id     = (int) ( $web_e2e_res['post_id'] ?? 0 );
	$created_arts[]  = $web_art_id;
	$created_posts[] = $web_post_id;

	$web_wp_post = get_post( $web_post_id );
	$runner->assert_same( 'draft', $web_wp_post ? $web_wp_post->post_status : '', 'Web Research article saved strictly as WordPress Draft' );
	$runner->assert_same( 'web_research', ArticleRepository::get_research_mode( $web_post_id ), '_adab_research_mode metadata persisted on WP Draft' );
	$runner->assert( $web_wp_post && strpos( $web_wp_post->post_content, '<h2>References</h2>' ) !== false && strpos( $web_wp_post->post_content, 'hallucinated.example' ) === false, 'WP Draft appends deterministic References and strips hallucinated URLs' );

	$saved_sources = $sources_repo->find_by_article_id( $web_art_id );
	$runner->assert_same( 1, count( $saved_sources ), 'adab_research_sources persists validated source linked to article_id' );

	$kw_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$keywords_table} WHERE id = %d", $seeded_kw_id ), ARRAY_A ); // phpcs:ignore
	$art_row = $articles_table ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$articles_table} WHERE id = %d", $web_art_id ), ARRAY_A ) : null; // phpcs:ignore
	$runner->assert_same( (string) $seeded_kw_id, (string) ( $art_row['keyword_id'] ?? '' ), 'adab_articles.keyword_id links to upserted adab_keywords row' );
	$runner->assert_same( '1200', (string) ( $kw_row['volume'] ?? '' ), 'Keyword upsert preserves pre-existing volume metric' );
	$runner->assert_same( '35', (string) ( $kw_row['difficulty'] ?? '' ), 'Keyword upsert preserves pre-existing difficulty metric' );

	$tavily_usage_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$usage_table} WHERE provider = 'tavily' AND operation = 'web_research' AND article_id = %d", $web_art_id ), ARRAY_A ); // phpcs:ignore
	$runner->assert_same( 1, is_array( $tavily_usage_rows ) ? count( $tavily_usage_rows ) : 0, 'Exactly 1 Tavily web_research usage row recorded on success' );
	if ( ! empty( $tavily_usage_rows[0] ) ) {
		$created_usage[] = (int) $tavily_usage_rows[0]['id'];
		$runner->assert_same( null, $tavily_usage_rows[0]['model'], 'Tavily usage row stores model = NULL' );
		$runner->assert_same( '1.000000', (string) $tavily_usage_rows[0]['units'], 'Tavily usage row stores actual usage credits' );
		$runner->assert_same( null, $tavily_usage_rows[0]['cost_usd'], 'Tavily usage row keeps cost_usd = NULL' );
	}
	$web_llm_usage_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$usage_table} WHERE article_id = %d AND operation = 'article_generation' ORDER BY id DESC LIMIT 1", $web_art_id ) ); // phpcs:ignore
	if ( $web_llm_usage_id > 0 ) {
		$created_usage[] = $web_llm_usage_id;
	}

	// Deduplication on duplicate token submission triggers 0 Tavily & 0 LLM calls.
	$web_dedupe_res = $prem_svc->generate_and_save_draft( $web_req_e2e, $admin_id );
	$runner->assert( $web_dedupe_res['ok'] && $web_dedupe_res['deduplicated'], 'Duplicate token submission in Web Research mode deduplicates locally' );
	$runner->assert_same( 1, $tavily_calls - $tavily_calls_before, 'Deduplicated Web Research triggers 0 extra Tavily calls' );
	$runner->assert_same( 1, $llm_calls - $llm_calls_before, 'Deduplicated Web Research triggers 0 extra LLM calls' );

	// Tavily HTTP 429 failure => 0 LLM calls, 0 WP Drafts, 0 silent fallback, 1 usage row.
	$err_tavily_reg = new ResearchProviderRegistry(
		new HttpTransport(
			static function () {
				return array( 'response' => array( 'code' => 429 ), 'body' => 'Rate limited' );
			}
		)
	);
	$err_prem_svc = new GenerationService(
		$llm_registry,
		$llm_cfg_repo,
		$articles,
		new FeatureManager(
			EntitlementResolver::for_testing(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
					'server_issued' => true,
				)
			)
		),
		$test_secrets,
		$err_tavily_reg,
		$res_cfg_repo,
		$sources_repo
	);
	$tok_tav_fail    = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_tav_fail );
	$llm_before_fail = $llm_calls;
	$tav_fail_res    = $err_prem_svc->generate_and_save_draft(
		GenerationRequest::from_array(
			array(
				'keyword'          => 'tavily failure test',
				'topic'            => 'Tavily Failure Must Not Fall Back',
				'generation_mode'  => 'web_research',
				'generation_token' => $tok_tav_fail,
			)
		),
		$admin_id
	);
	$runner->assert( ! $tav_fail_res['ok'] && $tav_fail_res['error_code'] === 'rate_limited', 'Tavily 429 returns rate_limited cleanly' );
	$runner->assert_same( $llm_before_fail, $llm_calls, 'Tavily failure invokes 0 LLM calls (no silent ai_only fallback)' );
	$runner->assert_same( null, $articles->find_wp_draft_by_token( $tok_tav_fail ), 'Tavily failure leaves 0 WP Drafts' );
	$tav_fail_usage_id = (int) $wpdb->get_var( "SELECT id FROM {$usage_table} WHERE provider = 'tavily' AND operation = 'web_research' AND status = 'rate_limited' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
	if ( $tav_fail_usage_id > 0 ) {
		$created_usage[] = $tav_fail_usage_id;
	}

	// Zero valid sources after SSRF/URL filter => fails closed (no_valid_sources), 0 LLM calls.
	$zero_src_reg = new ResearchProviderRegistry(
		new HttpTransport(
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'results' => array(
								array( 'title' => 'Unsafe', 'url' => 'http://127.0.0.1/secret', 'content' => 'bad' ),
							),
							'usage'   => array( 'credits' => 1 ),
						)
					),
				);
			}
		)
	);
	$zero_src_svc = new GenerationService(
		$llm_registry,
		$llm_cfg_repo,
		$articles,
		new FeatureManager(
			EntitlementResolver::for_testing(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
					'server_issued' => true,
				)
			)
		),
		$test_secrets,
		$zero_src_reg,
		$res_cfg_repo,
		$sources_repo
	);
	$tok_zero_src    = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_zero_src );
	$llm_before_zero = $llm_calls;
	$zero_src_res    = $zero_src_svc->generate_and_save_draft(
		GenerationRequest::from_array(
			array(
				'keyword'          => 'zero valid sources test',
				'topic'            => 'Zero Safe Sources Fail Closed',
				'generation_mode'  => 'web_research',
				'generation_token' => $tok_zero_src,
			)
		),
		$admin_id
	);
	$runner->assert_same( 'no_valid_sources', $zero_src_res['error_code'], 'All-unsafe sources fail closed with no_valid_sources' );
	$runner->assert_same( $llm_before_zero, $llm_calls, 'no_valid_sources invokes 0 LLM calls' );
	$zero_usage_id = (int) $wpdb->get_var( "SELECT id FROM {$usage_table} WHERE provider = 'tavily' AND operation = 'web_research' AND status = 'no_valid_sources' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
	if ( $zero_usage_id > 0 ) {
		$created_usage[] = $zero_usage_id;
	}

	// Regression Test 1: Tavily succeeds (2 credits), Gemini HTTP 503 UNAVAILABLE.
	// Expects: ok=false, error_code='server_error', 0 Drafts, Tavily usage status='success' (units=2),
	// Gemini usage status='server_error', Logger records safe metadata with zero key/header leakage.
	$t1_tavily_calls = 0;
	$t1_llm_calls    = 0;
	$t1_res_reg      = new ResearchProviderRegistry(
		new HttpTransport(
			static function () use ( &$t1_tavily_calls ) {
				$t1_tavily_calls++;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'results' => array(
								array(
									'title'   => 'MDN HTTP 503 Status Reference',
									'url'     => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/503',
									'content' => 'HTTP 503 Service Unavailable indicates temporary server overload.',
									'score'   => 0.92,
								),
							),
							'usage'   => array( 'credits' => 2 ),
						)
					),
				);
			}
		)
	);
	$t1_llm_reg = new ProviderRegistry(
		new HttpTransport(
			static function () use ( &$t1_llm_calls, $fake_gem_key ) {
				$t1_llm_calls++;
				return array(
					'response' => array( 'code' => 503 ),
					'body'     => wp_json_encode(
						array(
							'error' => array(
								'code'    => 503,
								'message' => 'This model is currently experiencing high demand. x-goog-api-key: ' . $fake_gem_key,
								'status'  => 'UNAVAILABLE',
							),
						)
					),
				);
			}
		)
	);
	$t1_svc = new GenerationService(
		$t1_llm_reg,
		$llm_cfg_repo,
		$articles,
		new FeatureManager(
			EntitlementResolver::for_testing(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
					'server_issued' => true,
				)
			)
		),
		$test_secrets,
		$t1_res_reg,
		$res_cfg_repo,
		$sources_repo
	);
	$tok_t1          = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_t1 );
	$t1_max_usage_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$usage_table}" ); // phpcs:ignore
	$t1_logs         = array();
	Logger::set_sink(
		static function ( array $entry ) use ( &$t1_logs ) {
			$t1_logs[] = $entry;
		}
	);
	try {
		$t1_res = $t1_svc->generate_and_save_draft(
			GenerationRequest::from_array(
				array(
					'keyword'          => 'http 503 handling wordpress',
					'topic'            => 'Tavily Success With Gemini 503',
					'language'         => 'en',
					'generation_mode'  => 'web_research',
					'generation_token' => $tok_t1,
				)
			),
			$admin_id
		);
	} finally {
		Logger::set_sink( null );
	}
	$runner->assert( ! $t1_res['ok'] && $t1_res['error_code'] === 'server_error', 'Tavily 200 + Gemini 503 returns server_error' );
	$runner->assert_same( 1, $t1_tavily_calls, 'Tavily called once before Gemini 503' );
	$runner->assert_same( 1, $t1_llm_calls, 'Gemini HTTP 503 triggers 0 automatic retries' );
	$runner->assert_same( null, $articles->find_wp_draft_by_token( $tok_t1 ), 'Gemini 503 leaves 0 WordPress Drafts' );

	$t1_usage_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$usage_table} WHERE id > %d ORDER BY id ASC", $t1_max_usage_id ), ARRAY_A ); // phpcs:ignore
	$t1_tav_row    = null;
	$t1_gem_row    = null;
	if ( is_array( $t1_usage_rows ) ) {
		foreach ( $t1_usage_rows as $u_row ) {
			$created_usage[] = (int) $u_row['id'];
			if ( (string) $u_row['provider'] === 'tavily' && (string) $u_row['operation'] === 'web_research' ) {
				$t1_tav_row = $u_row;
			} elseif ( (string) $u_row['provider'] === 'gemini' && (string) $u_row['operation'] === 'article_generation' ) {
				$t1_gem_row = $u_row;
			}
		}
	}
	$runner->assert( is_array( $t1_tav_row ), 'Tavily web_research usage row recorded on Gemini 503' );
	if ( is_array( $t1_tav_row ) ) {
		$runner->assert_same( 'success', (string) $t1_tav_row['status'], 'Tavily usage row records status = success when Gemini fails HTTP 503' );
		$runner->assert_same( '2.000000', (string) $t1_tav_row['units'], 'Tavily usage row preserves actual credits_used = 2 on Gemini 503' );
		$runner->assert_same( null, $t1_tav_row['article_id'], 'Tavily usage row keeps article_id = NULL on Gemini 503' );
	}
	$runner->assert( is_array( $t1_gem_row ), 'Gemini article_generation usage row recorded on HTTP 503' );
	if ( is_array( $t1_gem_row ) ) {
		$runner->assert_same( 'server_error', (string) $t1_gem_row['status'], 'Gemini usage row keeps status = server_error on HTTP 503' );
	}
	$t1_gen_warn = null;
	foreach ( $t1_logs as $log_entry ) {
		if ( (string) ( $log_entry['context'] ?? '' ) === 'generation' && (string) ( $log_entry['level'] ?? '' ) === 'warning' ) {
			$t1_gen_warn = $log_entry;
		}
	}
	$runner->assert( is_array( $t1_gen_warn ), 'Logger captures warning entry for Gemini HTTP 503' );
	if ( is_array( $t1_gen_warn ) ) {
		$ctx_data = $t1_gen_warn['context_data'] ?? array();
		$runner->assert_same( 'gemini', (string) ( $ctx_data['provider'] ?? '' ), 'Logger records provider = gemini' );
		$runner->assert_same( 'gemini-3.8-flash', (string) ( $ctx_data['model'] ?? '' ), 'Logger records Gemini model' );
		$runner->assert_same( 503, (int) ( $ctx_data['http_status'] ?? 0 ), 'Logger records http_status = 503' );
		$runner->assert_same( 'server_error', (string) ( $ctx_data['error_code'] ?? '' ), 'Logger records error_code = server_error' );
		$runner->assert_same( 'UNAVAILABLE', (string) ( $ctx_data['upstream_status'] ?? '' ), 'Logger records upstream_status = UNAVAILABLE' );
		$runner->assert( array_key_exists( 'duration_ms', $ctx_data ), 'Logger includes duration_ms' );
	}
	$t1_logs_json = (string) wp_json_encode( $t1_logs );
	$runner->assert(
		strpos( $t1_logs_json, $fake_gem_key ) === false
		&& strpos( $t1_logs_json, $fake_tavily_key ) === false
		&& strpos( $t1_logs_json, 'x-goog-api-key' ) === false
		&& strpos( $t1_logs_json, 'Authorization' ) === false,
		'Logger context contains zero API keys or secret headers'
	);
	$runner->assert(
		strpos( (string) $t1_res['message'], $fake_gem_key ) === false
		&& strpos( (string) $t1_res['message'], 'x-goog-api-key' ) === false
		&& strpos( (string) $t1_res['message'], 'Authorization' ) === false,
		'UI result message leaks zero API keys or secret headers'
	);

	// Regression Test 2: Tavily succeeds, ArticleValidator fails => Tavily usage stays 'success', Gemini logs 'invalid_output'.
	$t2_llm_reg = new ProviderRegistry(
		new HttpTransport(
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'candidates'    => array(
								array(
									'finishReason' => 'STOP',
									'content'      => array( 'parts' => array( array( 'text' => '{"title":"Incomplete Output"}' ) ) ),
								),
							),
							'usageMetadata' => array( 'promptTokenCount' => 300, 'candidatesTokenCount' => 15 ),
						)
					),
				);
			}
		)
	);
	$t2_svc = new GenerationService(
		$t2_llm_reg,
		$llm_cfg_repo,
		$articles,
		new FeatureManager(
			EntitlementResolver::for_testing(
				array(
					'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
					'status'        => LicenseStatus::ACTIVE,
					'license_type'  => LicenseStatus::TYPE_ANNUAL,
					'plan'          => 'pro_annual',
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
					'server_issued' => true,
				)
			)
		),
		$test_secrets,
		$res_reg,
		$res_cfg_repo,
		$sources_repo
	);
	$tok_t2          = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_t2 );
	$t2_max_usage_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$usage_table}" ); // phpcs:ignore
	Logger::set_sink( static function () {} );
	try {
		$t2_res = $t2_svc->generate_and_save_draft(
			GenerationRequest::from_array(
				array(
					'keyword'          => 'validator failure test',
					'topic'            => 'Tavily Success With Validator Failure',
					'language'         => 'en',
					'generation_mode'  => 'web_research',
					'generation_token' => $tok_t2,
				)
			),
			$admin_id
		);
	} finally {
		Logger::set_sink( null );
	}
	$runner->assert( ! $t2_res['ok'] && $t2_res['error_code'] === 'invalid_output', 'Tavily 200 + invalid ArticleValidator returns invalid_output' );
	$runner->assert_same( null, $articles->find_wp_draft_by_token( $tok_t2 ), 'invalid_output leaves 0 WordPress Drafts' );
	$t2_usage_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$usage_table} WHERE id > %d ORDER BY id ASC", $t2_max_usage_id ), ARRAY_A ); // phpcs:ignore
	$t2_tav_row    = null;
	$t2_gem_row    = null;
	if ( is_array( $t2_usage_rows ) ) {
		foreach ( $t2_usage_rows as $u_row ) {
			$created_usage[] = (int) $u_row['id'];
			if ( (string) $u_row['provider'] === 'tavily' && (string) $u_row['operation'] === 'web_research' ) {
				$t2_tav_row = $u_row;
			} elseif ( (string) $u_row['provider'] === 'gemini' && (string) $u_row['operation'] === 'article_generation' ) {
				$t2_gem_row = $u_row;
			}
		}
	}
	$runner->assert( is_array( $t2_tav_row ) && (string) $t2_tav_row['status'] === 'success', 'Tavily usage row stays status = success when ArticleValidator fails' );
	$runner->assert( is_array( $t2_gem_row ) && (string) $t2_gem_row['status'] === 'invalid_output', 'Gemini usage row records status = invalid_output when ArticleValidator fails' );

	// Regression Test 3: Tavily succeeds, Draft persistence fails => Tavily usage stays 'success', Gemini logs 'persist_failed'.
	$tok_t3          = GenerationService::issue_token( $admin_id );
	$created_trans[] = GenerationService::token_transient_key( $admin_id, $tok_t3 );
	$t3_max_usage_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$usage_table}" ); // phpcs:ignore
	Logger::set_sink( static function () {} );
	add_filter( 'wp_insert_post_empty_content', '__return_true' );
	try {
		$t3_res = $prem_svc->generate_and_save_draft(
			GenerationRequest::from_array(
				array(
					'keyword'          => 'persist failure test',
					'topic'            => 'Tavily Success With Draft Persistence Failure',
					'language'         => 'en',
					'generation_mode'  => 'web_research',
					'generation_token' => $tok_t3,
				)
			),
			$admin_id
		);
	} finally {
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		Logger::set_sink( null );
	}
	$runner->assert( ! $t3_res['ok'] && $t3_res['error_code'] === 'persist_failed', 'Tavily 200 + Draft insert failure returns persist_failed' );
	$runner->assert_same( null, $articles->find_wp_draft_by_token( $tok_t3 ), 'persist_failed leaves 0 WordPress Drafts' );
	$runner->assert_same( 0, count( $sources_repo->find_by_research_token( $tok_t3 ) ), 'persist_failed leaves 0 research_sources rows' );
	$t3_usage_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$usage_table} WHERE id > %d ORDER BY id ASC", $t3_max_usage_id ), ARRAY_A ); // phpcs:ignore
	$t3_tav_row    = null;
	$t3_gem_row    = null;
	if ( is_array( $t3_usage_rows ) ) {
		foreach ( $t3_usage_rows as $u_row ) {
			$created_usage[] = (int) $u_row['id'];
			if ( (string) $u_row['provider'] === 'tavily' && (string) $u_row['operation'] === 'web_research' ) {
				$t3_tav_row = $u_row;
			} elseif ( (string) $u_row['provider'] === 'gemini' && (string) $u_row['operation'] === 'article_generation' ) {
				$t3_gem_row = $u_row;
			}
		}
	}
	$runner->assert( is_array( $t3_tav_row ) && (string) $t3_tav_row['status'] === 'success', 'Tavily usage row stays status = success when Draft persistence fails' );
	$runner->assert( is_array( $t3_gem_row ) && (string) $t3_gem_row['status'] === 'persist_failed', 'Gemini usage row records status = persist_failed when Draft persistence fails' );

	// Dual-NULL guard on ResearchSourceRepository & orphan cleanup scope.
	try {
		$sources_repo->save_sources( null, null, $ctx->sources );
		$runner->assert( false, 'ResearchSourceRepository rejects NULL article_id + NULL research_token' );
	} catch ( \InvalidArgumentException $e ) {
		$runner->assert( true, 'ResearchSourceRepository rejects NULL article_id + NULL research_token' );
	}

	// Transaction rollback removes WP Draft AND leaves 0 research_sources rows.
	$tok_rb = bin2hex( random_bytes( 32 ) );
	try {
		$articles->save_with_wp_draft(
			$val_web + array( 'keyword' => $kw_test_phrase ),
			$tok_rb,
			$admin_id,
			static function () {
				throw new \RuntimeException( 'Simulated Stage 4 rollback' );
			},
			$ctx,
			GenerationRequest::MODE_WEB_RESEARCH
		);
		$runner->assert( false, 'Stage 4 save_with_wp_draft throws on mid-tx failure' );
	} catch ( ProviderException $e ) {
		$runner->assert_same( 'persist_failed', $e->error_code(), 'Stage 4 rollback throws persist_failed' );
	}
	$runner->assert_same( 0, count( $sources_repo->find_by_research_token( $ctx->research_token ) ), 'Stage 4 rollback leaves 0 orphan research_sources rows for new session' );
	$runner->assert_same( null, $articles->find_wp_draft_by_token( $tok_rb ), 'Stage 4 rollback removes WP Draft' );

	// --- 9. Admin HTML rendering, Meta Box, & capability/nonce probes -------
	if ( $admin_id > 0 ) {
		wp_set_current_user( $admin_id );
		ob_start();
		ProvidersPage::render();
		$prov_html = ob_get_clean();
		$runner->assert( strpos( $prov_html, 'Web Research Providers (BYOK' ) !== false, 'ProvidersPage renders Web Research Providers section' );
		$runner->assert( strpos( $prov_html, $fake_tavily_key ) === false, 'ProvidersPage never exposes Tavily plaintext key' );

		$prev_get           = $_GET;
		$_GET['article_id'] = (string) $web_art_id;
		ob_start();
		GeneratePage::render();
		$gen_html = ob_get_clean();
		$_GET     = $prev_get;
		$runner->assert( strpos( $gen_html, 'name="generation_mode"' ) !== false && strpos( $gen_html, 'Research Sources Used' ) !== false, 'GeneratePage renders generation_mode selector and Research Sources Used' );
		$runner->assert( strpos( $gen_html, $fake_tavily_key ) === false, 'GeneratePage never exposes Tavily API key' );

		ob_start();
		Admin::render_draft_meta_box( get_post( $web_post_id ) );
		$mbox_html = ob_get_clean();
		$runner->assert( strpos( $mbox_html, 'Web Research' ) !== false && strpos( $mbox_html, 'Research Sources Used' ) !== false, 'Draft meta box renders Generation Mode and Research Sources Used' );
	}

	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';
	foreach ( array( 'research-save-cap-denied', 'research-test-cap-denied', 'research-clear-cap-denied' ) as $cap_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $cap_probe ) . ' 2>&1' );
		$runner->assert( strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false, "{$cap_probe} denies unauthorized user with 403" );
	}
	foreach ( array( 'research-save-nonce-invalid', 'research-test-nonce-invalid', 'research-clear-nonce-invalid' ) as $nonce_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $nonce_probe ) . ' 2>&1' );
		$runner->assert( strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false, "{$nonce_probe} rejects invalid nonce" );
	}
} finally {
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
	foreach ( array_unique( $created_keywords ) as $kid ) {
		if ( $kid > 0 ) {
			$wpdb->delete( $keywords_table, array( 'id' => $kid ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_usage ) as $uid ) {
		if ( $uid > 0 ) {
			$wpdb->delete( $usage_table, array( 'id' => $uid ) ); // phpcs:ignore
		}
	}
	foreach ( $created_trans as $tkey ) {
		delete_transient( $tkey );
	}
	$wpdb->query( "DELETE FROM {$cfg_table} WHERE name IN ('default', 'research')" ); // phpcs:ignore
	foreach ( array( $existing_default_cfgs, $existing_research_cfgs ) as $snapshot ) {
		if ( is_array( $snapshot ) ) {
			foreach ( $snapshot as $row ) {
				unset( $row['id'] );
				$wpdb->insert( $cfg_table, $row ); // phpcs:ignore
			}
		}
	}
	if ( $need_temp_env ) {
		putenv( 'ADAB_MASTER_KEY' );
	}
	wp_set_current_user( 0 );
}
