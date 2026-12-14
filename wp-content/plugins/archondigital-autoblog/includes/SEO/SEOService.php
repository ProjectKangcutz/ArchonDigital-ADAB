<?php
/**
 * Main Stage 7 Orchestrator: SEO Optimization & Content Intelligence Service.
 *
 * Guarantees:
 * - Preserves all Stage 1–6 generation, bulk, and publishing workflows untouched.
 * - Never auto-publishes or auto-rewrites post content.
 * - Enforces FeatureManager edition boundaries (Free vs Premium), capability checks,
 *   post ownership checks, 1 MiB content ceiling, and content-hash staleness checks.
 * - Detects active SEO plugins explicitly; refuses to silently overwrite metadata or
 *   guess between Yoast SEO and Rank Math when both are installed.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class SEOService {

	public const OPTION_SETTINGS = 'adab_seo_settings';
	public const VALID_TARGETS   = array( 'auto', 'none', 'yoast', 'rank_math' );

	/** @var FeatureManager */
	private $features;

	/** @var SEOAnalyzer */
	private $seo_analyzer;

	/** @var ReadabilityAnalyzer */
	private $readability_analyzer;

	/** @var ContentScorer */
	private $scorer;

	/** @var RecommendationEngine */
	private $recommendation_engine;

	/** @var InternalLinkAnalyzer */
	private $link_analyzer;

	/** @var SEOAnalysisRepository */
	private $analysis_repo;

	/** @var SEOHistoryRepository */
	private $history_repo;

	/** @var YoastSEOAdapter */
	private $yoast_adapter;

	/** @var RankMathAdapter */
	private $rank_math_adapter;

	/** @var ArticleRepository */
	private $articles;

	public function __construct(
		?FeatureManager $features = null,
		?SEOAnalyzer $seo_analyzer = null,
		?ReadabilityAnalyzer $readability_analyzer = null,
		?ContentScorer $scorer = null,
		?RecommendationEngine $recommendation_engine = null,
		?InternalLinkAnalyzer $link_analyzer = null,
		?SEOAnalysisRepository $analysis_repo = null,
		?SEOHistoryRepository $history_repo = null,
		?YoastSEOAdapter $yoast_adapter = null,
		?RankMathAdapter $rank_math_adapter = null,
		?ArticleRepository $articles = null
	) {
		$this->features              = $features ?? new FeatureManager();
		$this->seo_analyzer          = $seo_analyzer ?? new SEOAnalyzer();
		$this->readability_analyzer  = $readability_analyzer ?? new ReadabilityAnalyzer();
		$this->scorer                = $scorer ?? new ContentScorer();
		$this->recommendation_engine = $recommendation_engine ?? new RecommendationEngine();
		$this->link_analyzer         = $link_analyzer ?? new InternalLinkAnalyzer();
		$this->analysis_repo         = $analysis_repo ?? new SEOAnalysisRepository();
		$this->history_repo          = $history_repo ?? new SEOHistoryRepository();
		$this->yoast_adapter         = $yoast_adapter ?? new YoastSEOAdapter();
		$this->rank_math_adapter     = $rank_math_adapter ?? new RankMathAdapter();
		$this->articles              = $articles ?? new ArticleRepository();
	}

	/**
	 * @return array{target_plugin:string}
	 */
	public static function get_settings(): array {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION_SETTINGS, array() ) : array();
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$target = isset( $raw['target_plugin'] ) ? strtolower( trim( (string) $raw['target_plugin'] ) ) : 'auto';
		if ( ! in_array( $target, self::VALID_TARGETS, true ) ) {
			$target = 'auto';
		}
		return array( 'target_plugin' => $target );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{target_plugin:string}
	 */
	public static function save_settings( array $input ): array {
		$target = isset( $input['target_plugin'] ) ? strtolower( trim( (string) $input['target_plugin'] ) ) : 'auto';
		if ( ! in_array( $target, self::VALID_TARGETS, true ) ) {
			$target = 'auto';
		}
		$clean = array( 'target_plugin' => $target );
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_SETTINGS, $clean, false );
		}
		return $clean;
	}

	/**
	 * Inspect installed SEO plugins and resolve whether a single unambiguous target is selected.
	 *
	 * @return array{
	 *   yoast_installed:bool,
	 *   rank_math_installed:bool,
	 *   both_installed:bool,
	 *   configured_target:string,
	 *   resolved_target:string,
	 *   requires_explicit_selection:bool,
	 *   active_adapter:?SEOProviderInterface
	 * }
	 */
	public function get_plugin_integration_status(): array {
		$yoast     = $this->yoast_adapter->is_installed();
		$rank_math = $this->rank_math_adapter->is_installed();
		$both      = $yoast && $rank_math;
		$cfg       = self::get_settings()['target_plugin'];

		$resolved = 'none';
		$adapter  = null;
		$needs_explicit = false;

		if ( $cfg === 'none' ) {
			$resolved = 'none';
		} elseif ( $cfg === 'yoast' && $yoast ) {
			$resolved = 'yoast';
			$adapter  = $this->yoast_adapter;
		} elseif ( $cfg === 'rank_math' && $rank_math ) {
			$resolved = 'rank_math';
			$adapter  = $this->rank_math_adapter;
		} elseif ( $both ) {
			// Never guess or write to both plugins when both are active.
			$resolved       = 'ambiguous';
			$needs_explicit = true;
		} elseif ( $yoast ) {
			$resolved = 'yoast';
			$adapter  = $this->yoast_adapter;
		} elseif ( $rank_math ) {
			$resolved = 'rank_math';
			$adapter  = $this->rank_math_adapter;
		}

		return array(
			'yoast_installed'             => $yoast,
			'rank_math_installed'         => $rank_math,
			'both_installed'              => $both,
			'configured_target'           => $cfg,
			'resolved_target'             => $resolved,
			'requires_explicit_selection' => $needs_explicit,
			'active_adapter'              => $adapter,
		);
	}

	/**
	 * Verify current user capability, post existence, supported post type, and ownership.
	 *
	 * @param string[] $allowed_post_types
	 * @return array<string,mixed>|null Null when authorized; structured error array otherwise.
	 */
	public function authorize_post_access(
		int $post_id,
		int $user_id,
		string $action = 'read',
		array $allowed_post_types = SEOAnalysisRequest::DEFAULT_POST_TYPES
	): ?array {
		$has_cap = Capabilities::can( Capabilities::MANAGE_CONTENT )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) );
		if ( ! $has_cap ) {
			return $this->error_result( 'forbidden', __( 'You do not have permission to access AutoBlog SEO tools.', 'archondigital-autoblog' ) );
		}

		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) || (int) ( $post->ID ?? 0 ) !== $post_id ) {
			return $this->error_result( 'post_not_found', __( 'WordPress post was not found.', 'archondigital-autoblog' ) );
		}

		$post_type   = (string) ( $post->post_type ?? '' );
		$post_status = (string) ( $post->post_status ?? '' );
		if ( ! in_array( $post_type, $allowed_post_types, true ) ) {
			return $this->error_result( 'unsupported_post_type', __( 'SEO analysis is only supported for WordPress posts and pages.', 'archondigital-autoblog' ) );
		}
		if ( $post_status === 'trash' ) {
			return $this->error_result( 'post_trashed', __( 'Trashed posts cannot be analyzed or modified.', 'archondigital-autoblog' ) );
		}

		$can_others = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );

		$author_id = isset( $post->post_author ) ? (int) $post->post_author : 0;
		if ( ! $can_others && $author_id !== $user_id ) {
			return $this->error_result( 'forbidden', __( 'You do not own or have edit permission for this WordPress post.', 'archondigital-autoblog' ) );
		}

		if ( $action === 'write_meta' && function_exists( 'user_can' ) && $user_id > 0 && ! user_can( $user_id, 'edit_post', $post_id ) && ! $can_others ) {
			return $this->error_result( 'forbidden', __( 'You are not allowed to edit metadata for this post.', 'archondigital-autoblog' ) );
		}

		return null;
	}

	/**
	 * Build an up-to-date snapshot of post content + merged SEO metadata (read-only).
	 *
	 * @return array<string,mixed>|null
	 */
	public function build_post_snapshot( int $post_id, string $override_keyword = '', string $language = 'en' ): ?array {
		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) || (int) ( $post->ID ?? 0 ) !== $post_id ) {
			return null;
		}

		$article = $this->find_linked_article_for_post( $post_id );
		$status  = $this->get_plugin_integration_status();
		$adapter = $status['active_adapter'];

		$plugin_meta = array(
			'seo_title'       => '',
			'seo_description' => '',
			'focus_keyword'   => '',
			'canonical_url'   => '',
			'source'          => 'none',
		);
		if ( $adapter instanceof SEOProviderInterface ) {
			$plugin_meta = $adapter->read_metadata( $post_id );
		}

		$seo_title = $plugin_meta['seo_title'] !== ''
			? $plugin_meta['seo_title']
			: trim( (string) ( $article['seo_title'] ?? '' ) );
		$seo_desc = $plugin_meta['seo_description'] !== ''
			? $plugin_meta['seo_description']
			: trim( (string) ( $article['seo_description'] ?? '' ) );

		$keyword = trim( $override_keyword );
		if ( $keyword === '' ) {
			$keyword = $plugin_meta['focus_keyword'] !== ''
				? $plugin_meta['focus_keyword']
				: ArticleRepository::get_primary_keyword( $post_id );
		}

		$categories = array();
		$tags       = array();
		if ( function_exists( 'wp_get_post_terms' ) ) {
			$cat_terms = wp_get_post_terms( $post_id, 'category', array( 'fields' => 'names' ) );
			if ( is_array( $cat_terms ) ) {
				$categories = $cat_terms;
			}
			$tag_terms = wp_get_post_terms( $post_id, 'post_tag', array( 'fields' => 'names' ) );
			if ( is_array( $tag_terms ) ) {
				$tags = $tag_terms;
			}
		}

		$permalink = function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';

		return array(
			'post_id'          => $post_id,
			'post_title'       => (string) ( $post->post_title ?? '' ),
			'post_content'     => (string) ( $post->post_content ?? '' ),
			'post_excerpt'     => (string) ( $post->post_excerpt ?? '' ),
			'post_name'        => (string) ( $post->post_name ?? '' ),
			'post_status'      => (string) ( $post->post_status ?? 'draft' ),
			'post_type'        => (string) ( $post->post_type ?? 'post' ),
			'seo_title'        => $seo_title,
			'seo_description'  => $seo_desc,
			'target_keyword'   => $keyword,
			'language'         => $language,
			'categories'       => $categories,
			'tags'             => $tags,
			'permalink'        => $permalink,
			'site_host'        => SEOAnalyzer::detect_site_host(),
			'metadata_source'  => $plugin_meta['source'] !== 'none' ? $plugin_meta['source'] : ( $article !== null ? 'autoblog_article' : 'wp_post' ),
			'plugin_meta'      => $plugin_meta,
		);
	}

	/**
	 * Execute SEO analysis cleanly with Free/Premium gating, execution-token deduplication,
	 * external-AI-before-DB ordering, and zero side effects on post content or publish status.
	 *
	 * @return array<string,mixed>
	 */
	public function analyze_post( SEOAnalysisRequest $request, int $user_id ): array {
		if (
			! $this->features->is_available( 'basic_seo_analysis' )
			|| ! $this->features->is_available( 'readability_analysis' )
			|| ! $this->features->is_available( 'content_quality_score' )
		) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Core SEO analysis features are disabled in the active FeatureManager configuration.', 'archondigital-autoblog' )
			);
		}

		// 1. Execution-token duplicate submission protection (separate from content_hash).
		if ( $request->execution_token !== '' && $this->features->is_available( 'seo_analysis_history' ) ) {
			$deduped = $this->analysis_repo->find_deduped_by_token( $user_id, $request->post_id, $request->execution_token );
			if ( $deduped !== null ) {
				return array(
					'ok'               => true,
					'deduplicated'     => true,
					'saved_to_history' => true,
					'analysis_id'      => (int) $deduped['id'],
					'record'           => $deduped,
					'message'          => __( 'Duplicate analysis submission detected; returning existing snapshot.', 'archondigital-autoblog' ),
				);
			}
		}

		// 2. Authorization & post validity.
		$auth_err = $this->authorize_post_access( $request->post_id, $user_id, 'analyze', $request->allowed_post_types );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$snapshot = $this->build_post_snapshot( $request->post_id, $request->target_keyword, $request->language );
		if ( $snapshot === null ) {
			return $this->error_result( 'post_not_found', __( 'WordPress post could not be loaded.', 'archondigital-autoblog' ) );
		}

		// 3. Enforce max 1 MiB content limit cleanly without truncation.
		$content_bytes = strlen( (string) $snapshot['post_content'] );
		if ( $content_bytes > SEOAnalysisRequest::MAX_CONTENT_BYTES ) {
			return $this->error_result(
				'content_too_large',
				__( 'Post content exceeds the 1 MiB analysis size limit.', 'archondigital-autoblog' )
			);
		}

		// 4. Deterministic core checks (0 external HTTP requests).
		$seo_checks  = $this->seo_analyzer->analyze( $snapshot );
		$readability = $this->readability_analyzer->analyze( (string) $snapshot['post_content'], $request->language );
		$all_checks  = array_merge( $seo_checks, $readability['checks'] );
		$scored      = $this->scorer->score( $all_checks );
		$local_recs  = $this->recommendation_engine->build_local_recommendations( $all_checks );

		$notices = array();

		// 5. Internal Link Suggestions (Premium `advanced_internal_linking` gated).
		$internal_links = array();
		if ( $request->include_internal_links ) {
			if ( $this->features->is_available( 'advanced_internal_linking' ) ) {
				$internal_links = $this->link_analyzer->analyze( $snapshot );
			} else {
				$notices[] = __( 'Advanced Internal Linking requires the Premium edition; skipped.', 'archondigital-autoblog' );
			}
		}

		// 6. Optional AI SEO Recommendations (Premium `ai_seo_recommendations`, outside any DB TX).
		$recommendations = $local_recs;
		if ( $request->include_ai_recommendations ) {
			if ( $this->features->is_available( 'ai_seo_recommendations' ) ) {
				$ai_out = $this->recommendation_engine->generate_ai_recommendations( $snapshot, $local_recs );
				if ( $ai_out['ok'] && ! empty( $ai_out['items'] ) ) {
					$recommendations = array_merge( $local_recs, $ai_out['items'] );
				} elseif ( $ai_out['notice'] !== '' ) {
					$notices[] = $ai_out['notice'];
				}
			} else {
				$notices[] = __( 'AI SEO Recommendations require the Premium edition; displaying deterministic recommendations only.', 'archondigital-autoblog' );
			}
		}

		$content_hash = SEOAnalysisRepository::compute_content_hash( $snapshot );
		$created_at   = Database::now_utc();

		$result_dto = new SEOAnalysisResult(
			null,
			(int) $snapshot['post_id'],
			(string) $snapshot['post_title'],
			(string) $snapshot['post_type'],
			(string) $snapshot['post_status'],
			$content_hash,
			$request->language,
			(string) $snapshot['target_keyword'],
			$scored['overall_score'],
			$scored['classification'],
			$scored['category_scores'],
			$all_checks,
			$scored['critical_failures'],
			$readability['summary'],
			$recommendations,
			$internal_links,
			array(
				'seo_title'       => (string) $snapshot['seo_title'],
				'seo_description' => (string) $snapshot['seo_description'],
				'target_keyword'  => (string) $snapshot['target_keyword'],
				'metadata_source' => (string) $snapshot['metadata_source'],
			),
			false,
			$created_at,
			$notices
		);

		$analysis_id      = null;
		$saved_to_history = false;

		if ( $this->features->is_available( 'seo_analysis_history' ) ) {
			try {
				$analysis_id      = $this->analysis_repo->insert_completed( $result_dto, $user_id );
				$saved_to_history = true;
				if ( $request->execution_token !== '' ) {
					$this->analysis_repo->mark_token_completed( $user_id, $request->post_id, $request->execution_token, $analysis_id );
				}
			} catch ( \Throwable $e ) {
				Logger::warning(
					'seo',
					'Unable to persist SEO analysis history snapshot; returning live analysis result.',
					array( 'post_id' => $request->post_id )
				);
				$notices[] = __( 'Analysis completed, but saving to history database encountered an issue.', 'archondigital-autoblog' );
			}
		} else {
			$notices[] = __( 'SEO Analysis History persistence is a Premium feature; live analysis completed without storing history.', 'archondigital-autoblog' );
		}

		if ( $analysis_id !== null || count( $notices ) !== count( $result_dto->notices ) ) {
			$result_dto = new SEOAnalysisResult(
				$analysis_id,
				$result_dto->post_id,
				$result_dto->post_title,
				$result_dto->post_type,
				$result_dto->post_status,
				$result_dto->content_hash,
				$result_dto->language,
				$result_dto->target_keyword,
				$result_dto->overall_score,
				$result_dto->classification,
				$result_dto->category_scores,
				$result_dto->checks,
				$result_dto->critical_failures,
				$result_dto->readability,
				$result_dto->recommendations,
				$result_dto->internal_links,
				$result_dto->metadata_snapshot,
				false,
				$created_at,
				$notices
			);
		}

		Logger::info(
			'seo',
			'SEO analysis completed.',
			array(
				'post_id'          => $request->post_id,
				'overall_score'    => $result_dto->overall_score,
				'classification'   => $result_dto->classification,
				'saved_to_history' => $saved_to_history,
			)
		);

		return array(
			'ok'               => true,
			'deduplicated'     => false,
			'saved_to_history' => $saved_to_history,
			'analysis_id'      => $analysis_id,
			'result'           => $result_dto,
			'message'          => __( 'SEO & Readability analysis completed.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Apply SEO metadata suggestions explicitly after confirming hash freshness and overwrite policy.
	 *
	 * @param array{seo_title?:string,seo_description?:string,focus_keyword?:string} $metadata
	 * @return array<string,mixed>
	 */
	public function apply_recommended_metadata(
		int $post_id,
		array $metadata,
		string $expected_content_hash,
		bool $confirm_overwrite,
		int $user_id,
		string $language = 'en',
		string $target_keyword = ''
	): array {
		if ( ! $this->features->is_available( 'seo_metadata_integration' ) ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'SEO metadata integration is unavailable.', 'archondigital-autoblog' )
			);
		}

		$auth_err = $this->authorize_post_access( $post_id, $user_id, 'write_meta' );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$snapshot = $this->build_post_snapshot( $post_id, $target_keyword, $language );
		if ( $snapshot === null ) {
			return $this->error_result( 'post_not_found', __( 'WordPress post not found.', 'archondigital-autoblog' ) );
		}

		if ( $expected_content_hash !== '' ) {
			$current_hash = SEOAnalysisRepository::compute_content_hash( $snapshot );
			if ( $current_hash !== $expected_content_hash ) {
				return $this->error_result(
					'stale_analysis',
					__( 'Post content or SEO metadata changed since the analysis was generated. Re-run SEO analysis before applying suggestions.', 'archondigital-autoblog' )
				);
			}
		}

		$integration = $this->get_plugin_integration_status();
		if ( ! empty( $integration['requires_explicit_selection'] ) ) {
			return $this->error_result(
				'ambiguous_seo_plugin',
				__( 'Both Yoast SEO and Rank Math are active. Select one target SEO plugin on SEO Integration Settings before applying metadata.', 'archondigital-autoblog' )
			);
		}

		$adapter = $integration['active_adapter'];
		if ( ! ( $adapter instanceof SEOProviderInterface ) ) {
			return $this->error_result(
				'no_seo_plugin_active',
				__( 'No supported external SEO plugin (Yoast SEO or Rank Math) is active or selected.', 'archondigital-autoblog' )
			);
		}

		$res = $adapter->apply_metadata( $post_id, $metadata, $confirm_overwrite );
		if ( ! empty( $res['ok'] ) ) {
			Logger::info(
				'seo',
				'Applied SEO metadata to external SEO plugin.',
				array(
					'post_id'        => $post_id,
					'adapter'        => $adapter->id(),
					'updated_fields' => $res['updated_fields'] ?? array(),
				)
			);
		}

		return $res;
	}

	/**
	 * Fetch paginated analysis history (Premium `seo_analysis_history`).
	 * Never deletes stored data on Free downgrade; cleanly enforces access check.
	 *
	 * @return array<string,mixed>
	 */
	public function get_history( int $user_id, int $page = 1, ?int $filter_post_id = null ): array {
		$has_cap = Capabilities::can( Capabilities::MANAGE_CONTENT )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) );
		if ( ! $has_cap ) {
			return $this->error_result( 'forbidden', __( 'You do not have permission to view SEO analysis history.', 'archondigital-autoblog' ) );
		}
		if ( ! $this->features->is_available( 'seo_analysis_history' ) ) {
			return $this->error_result( 'feature_unavailable', __( 'SEO Analysis History requires the Premium edition.', 'archondigital-autoblog' ) );
		}

		$can_others = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );
		$scope_uid  = $can_others ? null : max( 1, $user_id );

		return array(
			'ok'   => true,
			'data' => $this->history_repo->paginate( $scope_uid, $page, SEOHistoryRepository::DEFAULT_PER_PAGE, $filter_post_id ),
		);
	}

	/**
	 * Read latest stored SEO analysis summary for a post (for PublishingPage / Dashboard).
	 *
	 * @return array<string,mixed>|null
	 */
	public function get_latest_summary_for_post( int $post_id ): ?array {
		$record = $this->analysis_repo->find_latest_for_post( $post_id );
		if ( $record === null ) {
			return null;
		}
		$lang     = (string) ( $record['results']['language'] ?? 'en' );
		$kw       = (string) ( $record['results']['target_keyword'] ?? '' );
		$snapshot = $this->build_post_snapshot( $post_id, $kw, $lang );
		$stale    = $snapshot !== null ? SEOAnalysisRepository::is_record_stale( $record, $snapshot ) : false;

		return array(
			'analysis_id'    => (int) $record['id'],
			'overall_score'  => $record['overall_score'],
			'classification' => (string) ( $record['results']['classification'] ?? 'Unavailable' ),
			'critical_count' => isset( $record['results']['critical_failures'] ) && is_array( $record['results']['critical_failures'] )
				? count( $record['results']['critical_failures'] )
				: 0,
			'is_stale'       => $stale,
			'created_at'     => (string) $record['created_at'],
		);
	}

	/**
	 * List manageable WordPress posts/pages (`draft`, `future`, `publish`) for UI selector.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_analyzable_posts( int $user_id, int $limit = 40 ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) ) {
			return array();
		}

		$can_others  = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );
		$posts_table = $wpdb->posts;
		$limit       = max( 1, min( 100, $limit ) );

		if ( $can_others ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_status, post_type, post_author, post_modified_gmt
					 FROM {$posts_table}
					 WHERE post_type IN ('post', 'page')
					   AND post_status IN ('draft', 'future', 'publish')
					 ORDER BY ID DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_status, post_type, post_author, post_modified_gmt
					 FROM {$posts_table}
					 WHERE post_type IN ('post', 'page')
					   AND post_status IN ('draft', 'future', 'publish')
					   AND post_author = %d
					 ORDER BY ID DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$user_id,
					$limit
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function find_linked_article_for_post( int $post_id ): ?array {
		global $wpdb;
		if ( $post_id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return null;
		}
		$table = Database::table_name( 'articles' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, title, seo_title, seo_description, keyword_id, status
				 FROM {$table}
				 WHERE public_post_id = %d
				 ORDER BY id DESC
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function error_result( string $error_code, string $message ): array {
		return array(
			'ok'         => false,
			'error_code' => $error_code,
			'message'    => $message,
		);
	}
}
