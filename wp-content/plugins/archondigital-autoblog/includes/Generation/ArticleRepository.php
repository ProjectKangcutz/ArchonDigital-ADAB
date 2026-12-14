<?php
/**
 * Persistence boundary for `adab_articles`, `adab_article_versions`, and
 * synchronized WordPress Draft posts (`wp_posts` + `_adab_generation_token`).
 *
 * Integrity & compensation design:
 * - Cross-table atomicity between WordPress `wp_posts` and plugin tables is NOT
 *   claimed; instead, `wp_insert_post()` executes outside any InnoDB plugin
 *   transaction (avoiding third-party `save_post` hook lock/implicit-commit
 *   hazards) with `_adab_generation_token` embedded at creation time.
 * - Plugin table writes (`adab_articles` + `adab_article_versions` v1) execute
 *   inside an InnoDB transaction; any failure triggers `ROLLBACK` and
 *   compensating `wp_delete_post( $post_id, true )`.
 * - Orphan WordPress drafts tagged with `_adab_generation_token` (e.g. from a
 *   process crash right after `wp_insert_post()`) can be inspected and
 *   recovered without re-invoking the AI provider.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Research\KeywordAnalysisResult;
use ArchonDigital\AutoBlog\Research\ResearchContext;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;

defined( 'ABSPATH' ) || exit;

final class ArticleRepository {

	public const META_TOKEN             = '_adab_generation_token';
	public const META_ARTICLE_ID        = '_adab_article_id';
	public const META_KEYWORD           = '_adab_primary_keyword';
	public const META_RESEARCH_MODE     = '_adab_research_mode';
	public const META_JOB_ID            = '_adab_job_id';
	public const META_WORKER_ID         = '_adab_worker_id';
	public const META_QUARANTINE_REASON = '_adab_quarantine_reason';

	/** @var callable|null */
	private $taxonomy_applier;

	/** @var ResearchSourceRepository */
	private $research_sources;

	public function __construct(
		?callable $taxonomy_applier = null,
		?ResearchSourceRepository $research_sources = null
	) {
		$this->taxonomy_applier = $taxonomy_applier;
		$this->research_sources = $research_sources ?? new ResearchSourceRepository();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_idempotency_key( string $idempotency_key ): ?array {
		global $wpdb;

		if ( $idempotency_key === '' ) {
			return null;
		}

		$table = Database::table_name( 'articles' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, job_id, keyword_id, idempotency_key, title, slug, content, excerpt, status, public_post_id, seo_title, seo_description, created_at, updated_at
				 FROM {$table}
				 WHERE idempotency_key = %s
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$idempotency_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_id( int $article_id ): ?array {
		global $wpdb;

		if ( $article_id <= 0 ) {
			return null;
		}

		$table = Database::table_name( 'articles' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, job_id, keyword_id, idempotency_key, title, slug, content, excerpt, status, public_post_id, seo_title, seo_description, created_at, updated_at
				 FROM {$table}
				 WHERE id = %d
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$article_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch recent generated articles for preview listing.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function recent( int $limit = 10 ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );
		$table = Database::table_name( 'articles' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, title, slug, status, public_post_id, seo_title, created_at, updated_at
				 FROM {$table}
				 ORDER BY id DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Locate an existing WordPress Draft tagged with `_adab_generation_token`.
	 */
	public function find_wp_draft_by_token( string $token ): ?int {
		global $wpdb;

		if ( $token === '' || ! isset( $wpdb ) ) {
			return null;
		}

		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				 WHERE pm.meta_key = %s
				   AND pm.meta_value = %s
				   AND p.post_type = 'post'
				   AND p.post_status = 'draft'
				 ORDER BY p.ID DESC
				 LIMIT 1",
				self::META_TOKEN,
				$token
			)
		);

		return is_numeric( $post_id ) && (int) $post_id > 0 ? (int) $post_id : null;
	}

	/**
	 * Fetch all `adab_articles` rows linked to a given WordPress `public_post_id`.
	 * Used by Stage 5 Gate B / Gate C / indeterminate reconciliation inside TX.
	 *
	 * @param object|null $db Optional DB adapter/wpdb instance.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException On SQL failure.
	 */
	public function find_all_by_public_post_id( int $post_id, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $post_id <= 0 || ! is_object( $conn ) ) {
			return array();
		}

		$table            = Database::table_name( 'articles' );
		$conn->last_error = '';
		$rows             = $conn->get_results(
			$conn->prepare(
				"SELECT id, job_id, keyword_id, idempotency_key, title, slug, content, excerpt, status, public_post_id, seo_title, seo_description, created_at, updated_at
				 FROM {$table}
				 WHERE public_post_id = %d
				 ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			),
			ARRAY_A
		);

		if ( $rows === null || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
			throw new \RuntimeException( 'Failed querying adab_articles by public_post_id.' );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Locate ALL non-trashed WordPress posts (`post_type = 'post'`) tagged with
	 * `_adab_generation_token`, together with their `_adab_*` postmeta values.
	 * Queries `$wpdb->posts` & `$wpdb->postmeta` directly so reads inside InnoDB
	 * transactions stay immune to WP object-cache staleness.
	 *
	 * @param object|null $db Optional DB adapter/wpdb instance.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException On SQL failure.
	 */
	public function find_all_wp_posts_by_token( string $token, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $token === '' || ! is_object( $conn ) ) {
			return array();
		}

		$posts_table    = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;
		$postmeta_table = isset( $conn->postmeta ) ? $conn->postmeta : $wpdb->postmeta;

		$conn->last_error = '';
		$rows             = $conn->get_results(
			$conn->prepare(
				"SELECT DISTINCT p.ID, p.post_author, p.post_status, p.post_type, p.post_title, p.post_content, p.post_excerpt
				 FROM {$posts_table} p
				 INNER JOIN {$postmeta_table} pm ON pm.post_id = p.ID
				 WHERE pm.meta_key = %s
				   AND pm.meta_value = %s
				   AND p.post_type = 'post'
				   AND p.post_status != 'trash'
				 ORDER BY p.ID ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::META_TOKEN,
				$token
			),
			ARRAY_A
		);

		if ( $rows === null || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
			throw new \RuntimeException( 'Failed querying wp_posts by generation token.' );
		}

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		$post_ids = array();
		foreach ( $rows as $row ) {
			$pid = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			if ( $pid > 0 ) {
				$post_ids[] = $pid;
			}
		}

		$meta_map = $this->load_adab_post_meta_map( $post_ids, $conn );
		foreach ( $rows as &$row ) {
			$pid          = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			$row['ID']    = $pid;
			$row['meta']  = $meta_map[ $pid ] ?? array();
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Load all `_adab_*` meta key values for a set of post IDs directly via SQL.
	 *
	 * @param int[] $post_ids
	 * @param object $conn
	 * @return array<int,array<string,string[]>>
	 * @throws \RuntimeException On SQL failure.
	 */
	private function load_adab_post_meta_map( array $post_ids, object $conn ): array {
		global $wpdb;
		if ( empty( $post_ids ) ) {
			return array();
		}

		$post_ids       = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static function ( int $v ): bool { return $v > 0; } ) ) );
		if ( empty( $post_ids ) ) {
			return array();
		}

		$postmeta_table = isset( $conn->postmeta ) ? $conn->postmeta : $wpdb->postmeta;
		$id_placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$keys           = array(
			self::META_TOKEN,
			self::META_ARTICLE_ID,
			self::META_KEYWORD,
			self::META_RESEARCH_MODE,
			self::META_JOB_ID,
			self::META_WORKER_ID,
		);
		$key_placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$params           = array_merge( $post_ids, $keys );

		$conn->last_error = '';
		$rows             = $conn->get_results(
			$conn->prepare(
				"SELECT post_id, meta_key, meta_value
				 FROM {$postmeta_table}
				 WHERE post_id IN ({$id_placeholders})
				   AND meta_key IN ({$key_placeholders})
				 ORDER BY meta_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$params
			),
			ARRAY_A
		);

		if ( $rows === null || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
			throw new \RuntimeException( 'Failed querying wp_postmeta for token posts.' );
		}

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$pid = isset( $r['post_id'] ) ? (int) $r['post_id'] : 0;
				$mk  = isset( $r['meta_key'] ) ? (string) $r['meta_key'] : '';
				$mv  = isset( $r['meta_value'] ) ? (string) $r['meta_value'] : '';
				if ( $pid > 0 && $mk !== '' ) {
					if ( ! isset( $map[ $pid ][ $mk ] ) ) {
						$map[ $pid ][ $mk ] = array();
					}
					$map[ $pid ][ $mk ][] = $mv;
				}
			}
		}

		return $map;
	}

	/**
	 * Detect and recover an orphan WordPress Draft tagged with the given
	 * generation token when no matching `adab_articles` row exists yet.
	 * Preserves `_adab_primary_keyword` already stored on the draft (or sets
	 * the fallback keyword when absent). Deletes malformed orphan drafts so no
	 * orphan state persists.
	 *
	 * @return array<string,mixed>|null Recovered article row, or null if no valid orphan existed.
	 */
	public function recover_orphan_draft_by_token( string $token, int $user_id = 0, string $fallback_keyword = '' ): ?array {
		$existing = $this->find_by_idempotency_key( $token );
		if ( $existing !== null ) {
			return $existing;
		}

		$orphan_post_id = $this->find_wp_draft_by_token( $token );
		if ( $orphan_post_id === null ) {
			return null;
		}

		$post = function_exists( 'get_post' ) ? get_post( $orphan_post_id ) : null;
		if ( ! is_object( $post ) || (string) ( $post->post_status ?? '' ) !== 'draft' ) {
			return null;
		}

		$title   = trim( (string) ( $post->post_title ?? '' ) );
		$content = trim( (string) ( $post->post_content ?? '' ) );
		if ( $title === '' || $content === '' ) {
			if ( function_exists( 'wp_delete_post' ) ) {
				wp_delete_post( $orphan_post_id, true );
			}
			return null;
		}

		$excerpt  = trim( (string) ( $post->post_excerpt ?? '' ) );
		$slug     = $this->build_slug( $title );
		$author   = $user_id > 0 ? $user_id : (int) ( $post->post_author ?? 0 );
		$seo_desc = $excerpt !== '' ? self::utf8_truncate( $excerpt, 512 ) : '';

		try {
			$article_id = $this->insert_plugin_records_tx(
				array(
					'idempotency_key' => $token,
					'title'           => self::utf8_truncate( $title, 255 ),
					'slug'            => $slug,
					'content'         => $content,
					'excerpt'         => $excerpt,
					'seo_title'       => self::utf8_truncate( $title, 255 ),
					'seo_description' => $seo_desc,
				),
				$orphan_post_id,
				$author,
				'Recovered orphan WordPress draft'
			);
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wp_delete_post' ) ) {
				wp_delete_post( $orphan_post_id, true );
			}
			return null;
		}

		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $orphan_post_id, self::META_ARTICLE_ID, $article_id );

			$existing_keyword = self::get_primary_keyword( $orphan_post_id );
			$clean_fallback   = self::sanitize_keyword( $fallback_keyword );
			if ( $existing_keyword === '' && $clean_fallback !== '' ) {
				update_post_meta( $orphan_post_id, self::META_KEYWORD, self::slash_for_wp( $clean_fallback ) );
			}
		}

		$attached_sources = $this->research_sources->attach_to_article( $token, $article_id );
		if ( $attached_sources > 0 && function_exists( 'update_post_meta' ) ) {
			if ( self::get_research_mode( $orphan_post_id ) !== GenerationRequest::MODE_WEB_RESEARCH ) {
				update_post_meta( $orphan_post_id, self::META_RESEARCH_MODE, GenerationRequest::MODE_WEB_RESEARCH );
			}
		}

		return $this->find_by_id( $article_id );
	}

	/**
	 * Read persisted `_adab_primary_keyword` metadata from a WordPress post.
	 */
	public static function get_primary_keyword( int $post_id ): string {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		return trim( (string) get_post_meta( $post_id, self::META_KEYWORD, true ) );
	}

	/**
	 * Read persisted `_adab_research_mode` metadata from a WordPress post.
	 */
	public static function get_research_mode( int $post_id ): string {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return GenerationRequest::MODE_AI_ONLY;
		}
		$mode = strtolower( trim( (string) get_post_meta( $post_id, self::META_RESEARCH_MODE, true ) ) );
		return in_array( $mode, GenerationRequest::MODES, true )
			? $mode
			: GenerationRequest::MODE_AI_ONLY;
	}

	/**
	 * Persist a validated article into WordPress (`post_status = 'draft'`)
	 * with `_adab_generation_token` attached at creation time, followed by an
	 * InnoDB transaction for `adab_articles` + `adab_article_versions` v1.
	 *
	 * On any plugin-table failure, rolls back the DB transaction and deletes
	 * the WordPress draft (`wp_delete_post(..., true)`) so no orphan remains.
	 *
	 * @param array{
	 *   title:string,
	 *   excerpt:string,
	 *   content_html:string,
	 *   seo_title:string,
	 *   seo_description:string,
	 *   keyword?:string,
	 *   category_id?:?int,
	 *   tags?:string[]
	 * } $article
	 * @param callable|null $before_commit_hook Optional test hook executed inside transaction before COMMIT.
	 * @return array<string,mixed>
	 * @throws ProviderException On WordPress Draft creation failure or DB rollback.
	 */
	public function save_with_wp_draft(
		array $article,
		string $idempotency_key,
		int $user_id,
		?callable $before_commit_hook = null,
		?ResearchContext $research_context = null,
		string $research_mode = GenerationRequest::MODE_AI_ONLY
	): array {
		$slug       = $this->build_slug( $article['title'] );
		$clean_mode = in_array( $research_mode, GenerationRequest::MODES, true )
			? $research_mode
			: GenerationRequest::MODE_AI_ONLY;
		$keyword    = isset( $article['keyword'] ) && is_string( $article['keyword'] )
			? self::sanitize_keyword( $article['keyword'] )
			: '';

		$meta_input = array(
			self::META_TOKEN         => $idempotency_key,
			self::META_RESEARCH_MODE => $clean_mode,
		);
		if ( $keyword !== '' ) {
			$meta_input[ self::META_KEYWORD ] = $keyword;
		}

		$post_data = array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => self::slash_for_wp( $article['title'] ),
			'post_content' => self::slash_for_wp( $article['content_html'] ),
			'post_excerpt' => self::slash_for_wp( $article['excerpt'] ),
			'post_name'    => self::slash_for_wp( $slug ),
			'post_author'  => $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ),
			'meta_input'   => self::slash_for_wp( $meta_input ),
		);

		$post_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $post_id ) || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			throw new ProviderException(
				'draft_insert_failed',
				__( 'Unable to create WordPress draft post.', 'archondigital-autoblog' )
			);
		}
		$post_id = (int) $post_id;

		// Ensure third-party hooks did not alter post_status away from 'draft'.
		if ( function_exists( 'get_post_status' ) && get_post_status( $post_id ) !== 'draft' ) {
			wp_delete_post( $post_id, true );
			throw new ProviderException(
				'draft_status_invalid',
				__( 'Created WordPress post did not retain draft status and was rolled back.', 'archondigital-autoblog' )
			);
		}

		$change_note = $research_context !== null
			? 'Initial Stage 4 Web Research generation'
			: 'Initial Stage 3 AI generation';

		try {
			$article_id = $this->insert_plugin_records_tx(
				array(
					'idempotency_key' => $idempotency_key,
					'title'           => $article['title'],
					'slug'            => $slug,
					'content'         => $article['content_html'],
					'excerpt'         => $article['excerpt'],
					'seo_title'       => $article['seo_title'],
					'seo_description' => $article['seo_description'],
				),
				$post_id,
				$post_data['post_author'],
				$change_note,
				$before_commit_hook,
				$research_context
			);
		} catch ( \Throwable $e ) {
			// Compensate by hard-deleting the WordPress draft so zero orphan remains.
			wp_delete_post( $post_id, true );
			throw new ProviderException(
				'persist_failed',
				__( 'Failed to save article metadata; WordPress draft was rolled back cleanly.', 'archondigital-autoblog' )
			);
		}

		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $post_id, self::META_ARTICLE_ID, $article_id );
		}

		$saved = $this->find_by_id( $article_id );
		if ( $saved === null ) {
			wp_delete_post( $post_id, true );
			throw new ProviderException(
				'persist_failed',
				__( 'Saved article record could not be reloaded.', 'archondigital-autoblog' )
			);
		}

		// Apply category & tags strictly to the newly created WP Draft after
		// DB commit; taxonomy failures log a warning without breaking the draft.
		$this->apply_taxonomies( $post_id, $article, $article_id );

		return $saved;
	}

	/**
	 * Create a WordPress Draft for a Stage 5 bulk job OUTSIDE any InnoDB
	 * transaction, embedding `_adab_generation_token`, `_adab_job_id`, and
	 * `_adab_worker_id` at creation time. Never executes `wp_delete_post()`.
	 *
	 * @param array<string,mixed> $article
	 * @throws ProviderException On wp_insert_post failure.
	 */
	public function create_wp_draft_only(
		array $article,
		string $idempotency_key,
		int $user_id,
		string $research_mode,
		int $job_id,
		string $worker_id
	): int {
		$slug       = $this->build_slug( (string) ( $article['title'] ?? '' ) );
		$clean_mode = in_array( $research_mode, GenerationRequest::MODES, true )
			? $research_mode
			: GenerationRequest::MODE_AI_ONLY;
		$keyword    = isset( $article['keyword'] ) && is_string( $article['keyword'] )
			? self::sanitize_keyword( $article['keyword'] )
			: '';

		$meta_input = array(
			self::META_TOKEN         => $idempotency_key,
			self::META_JOB_ID        => (string) $job_id,
			self::META_WORKER_ID     => substr( trim( $worker_id ), 0, 64 ),
			self::META_RESEARCH_MODE => $clean_mode,
		);
		if ( $keyword !== '' ) {
			$meta_input[ self::META_KEYWORD ] = $keyword;
		}

		$post_data = array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => self::slash_for_wp( (string) ( $article['title'] ?? '' ) ),
			'post_content' => self::slash_for_wp( (string) ( $article['content_html'] ?? '' ) ),
			'post_excerpt' => self::slash_for_wp( (string) ( $article['excerpt'] ?? '' ) ),
			'post_name'    => self::slash_for_wp( $slug ),
			'post_author'  => $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ),
			'meta_input'   => self::slash_for_wp( $meta_input ),
		);

		$post_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $post_id ) || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			throw new ProviderException(
				'draft_insert_failed',
				__( 'Unable to create WordPress draft post.', 'archondigital-autoblog' )
			);
		}

		return (int) $post_id;
	}

	/**
	 * Insert `adab_articles`, `adab_article_versions` v1, optional `adab_keywords`,
	 * and `adab_research_sources` inside an ALREADY-ACTIVE InnoDB transaction.
	 * Never calls START TRANSACTION, COMMIT, or ROLLBACK.
	 *
	 * @param array{
	 *   idempotency_key:string,
	 *   title:string,
	 *   slug?:string,
	 *   content:string,
	 *   excerpt:string,
	 *   seo_title:string,
	 *   seo_description:string
	 * } $data
	 * @throws \RuntimeException On SQL write failure.
	 */
	public function insert_article_records_in_caller_tx(
		array $data,
		int $public_post_id,
		int $user_id,
		string $change_note,
		?ResearchContext $research_context = null,
		?int $job_id = null,
		?int $keyword_id = null,
		?object $db = null
	): int {
		global $wpdb;
		$conn = $db ?? $wpdb;

		$articles_table = Database::table_name( 'articles' );
		$versions_table = Database::table_name( 'article_versions' );
		$now            = Database::now_utc();
		$slug           = isset( $data['slug'] ) && is_string( $data['slug'] ) && $data['slug'] !== ''
			? $data['slug']
			: $this->build_slug( (string) $data['title'] );

		$resolved_keyword_id = ( $keyword_id !== null && $keyword_id > 0 ) ? $keyword_id : null;
		if ( $research_context !== null ) {
			$resolved_keyword_id = $this->upsert_keyword_tx( $research_context->keyword_analysis, $now, $conn );
		}

		$article_row = array(
			'idempotency_key' => $data['idempotency_key'],
			'title'           => self::utf8_truncate( (string) $data['title'], 255 ),
			'slug'            => $slug,
			'content'         => (string) $data['content'],
			'excerpt'         => (string) $data['excerpt'],
			'status'          => 'draft',
			'public_post_id'  => $public_post_id,
			'seo_title'       => self::utf8_truncate( (string) $data['seo_title'], 255 ),
			'seo_description' => self::utf8_truncate( (string) $data['seo_description'], 512 ),
			'created_at'      => $now,
			'updated_at'      => $now,
		);
		$article_fmt = array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' );

		if ( $job_id !== null && $job_id > 0 ) {
			$article_row['job_id'] = $job_id;
			$article_fmt[]         = '%d';
		}
		if ( $resolved_keyword_id !== null && $resolved_keyword_id > 0 ) {
			$article_row['keyword_id'] = $resolved_keyword_id;
			$article_fmt[]             = '%d';
		}

		$conn->last_error = '';
		$ok_article       = $conn->insert( $articles_table, $article_row, $article_fmt ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok_article === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) || (int) $conn->insert_id <= 0 ) {
			throw new \RuntimeException( 'Article insert failed.' );
		}
		$article_id = (int) $conn->insert_id;

		$version_row = array(
			'article_id'     => $article_id,
			'version_number' => 1,
			'title'          => $article_row['title'],
			'content'        => $article_row['content'],
			'change_note'    => substr( $change_note, 0, 255 ),
			'created_at'     => $now,
		);
		$version_fmt = array( '%d', '%d', '%s', '%s', '%s', '%s' );
		if ( $user_id > 0 ) {
			$version_row['created_by'] = $user_id;
			$version_fmt[]             = '%d';
		}

		$conn->last_error = '';
		$ok_version       = $conn->insert( $versions_table, $version_row, $version_fmt ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok_version === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) || (int) $conn->insert_id <= 0 ) {
			throw new \RuntimeException( 'Article version insert failed.' );
		}

		if ( $research_context !== null && $research_context->has_sources() ) {
			$this->research_sources->save_for_article(
				$article_id,
				$research_context->research_token,
				$research_context->sources,
				$job_id,
				$conn
			);
		}

		return $article_id;
	}

	/**
	 * Adopt an existing valid WordPress Draft (late or orphan) inside caller's TX.
	 * Never deletes any WP Draft.
	 *
	 * @param array<string,mixed> $wp_post_row
	 * @throws \RuntimeException When post is invalid for adoption or SQL fails.
	 */
	public function adopt_draft_into_caller_tx(
		array $wp_post_row,
		string $token,
		int $author_user_id,
		string $fallback_keyword,
		int $job_id,
		?int $keyword_id = null,
		?ResearchContext $research_context = null,
		?object $db = null
	): int {
		$post_id = isset( $wp_post_row['ID'] ) ? (int) $wp_post_row['ID'] : 0;
		$status  = isset( $wp_post_row['post_status'] ) ? (string) $wp_post_row['post_status'] : '';
		$title   = trim( (string) ( $wp_post_row['post_title'] ?? '' ) );
		$content = trim( (string) ( $wp_post_row['post_content'] ?? '' ) );

		if ( $post_id <= 0 || $status !== 'draft' || $title === '' || $content === '' ) {
			throw new \RuntimeException( 'Existing post is invalid for non-destructive draft adoption.' );
		}

		$excerpt  = trim( (string) ( $wp_post_row['post_excerpt'] ?? '' ) );
		$slug     = $this->build_slug( $title );
		$seo_desc = $excerpt !== '' ? self::utf8_truncate( $excerpt, 512 ) : '';
		$author   = $author_user_id > 0 ? $author_user_id : (int) ( $wp_post_row['post_author'] ?? 0 );

		return $this->insert_article_records_in_caller_tx(
			array(
				'idempotency_key' => $token,
				'title'           => self::utf8_truncate( $title, 255 ),
				'slug'            => $slug,
				'content'         => $content,
				'excerpt'         => $excerpt,
				'seo_title'       => self::utf8_truncate( $title, 255 ),
				'seo_description' => $seo_desc,
			),
			$post_id,
			$author,
			'Adopted existing WordPress draft (Stage 5 recovery)',
			$research_context,
			$job_id,
			$keyword_id,
			$db
		);
	}

	/**
	 * Execute post-commit WordPress postmeta linking and taxonomy assignment.
	 * Never throws and never rolls back committed database rows.
	 *
	 * @param array<string,mixed> $article
	 */
	public function apply_post_commit_draft_metadata_and_taxonomies(
		int $post_id,
		int $article_id,
		array $article = array(),
		?int $job_id = null,
		string $fallback_keyword = '',
		string $research_mode = GenerationRequest::MODE_AI_ONLY
	): void {
		if ( $post_id <= 0 || $article_id <= 0 ) {
			return;
		}

		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $post_id, self::META_ARTICLE_ID, $article_id );
			if ( $job_id !== null && $job_id > 0 ) {
				$existing_job = trim( (string) get_post_meta( $post_id, self::META_JOB_ID, true ) );
				if ( $existing_job === '' ) {
					update_post_meta( $post_id, self::META_JOB_ID, (string) $job_id );
				}
			}
			$existing_kw   = self::get_primary_keyword( $post_id );
			$clean_kw_meta = self::sanitize_keyword( $fallback_keyword );
			if ( $existing_kw === '' && $clean_kw_meta !== '' ) {
				update_post_meta( $post_id, self::META_KEYWORD, self::slash_for_wp( $clean_kw_meta ) );
			}
			if ( $research_mode === GenerationRequest::MODE_WEB_RESEARCH && self::get_research_mode( $post_id ) !== GenerationRequest::MODE_WEB_RESEARCH ) {
				update_post_meta( $post_id, self::META_RESEARCH_MODE, GenerationRequest::MODE_WEB_RESEARCH );
			}
		}

		if ( isset( $article['category_id'] ) || ! empty( $article['tags'] ) ) {
			$this->apply_taxonomies( $post_id, $article, $article_id );
		}
	}

	/**
	 * Apply validated WordPress category and tags onto the target WordPress Draft.
	 * Never creates new categories and never fails or rolls back a saved draft.
	 *
	 * @param array<string,mixed> $article
	 */
	private function apply_taxonomies( int $post_id, array $article, int $article_id ): void {
		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) || (int) ( $post->ID ?? 0 ) !== $post_id || (string) ( $post->post_status ?? '' ) !== 'draft' ) {
			Logger::warning(
				'generation',
				'Skipped taxonomy assignment: target post is not a valid WordPress draft.',
				array(
					'article_id' => $article_id,
					'post_id'    => $post_id,
				)
			);
			return;
		}

		$category_id = isset( $article['category_id'] ) && is_numeric( $article['category_id'] ) && (int) $article['category_id'] > 0
			? (int) $article['category_id']
			: null;

		$tags = array();
		if ( isset( $article['tags'] ) && is_array( $article['tags'] ) ) {
			foreach ( $article['tags'] as $tag ) {
				if ( is_string( $tag ) && trim( $tag ) !== '' ) {
					$tags[] = trim( $tag );
				}
			}
		}

		if ( $this->taxonomy_applier !== null ) {
			try {
				$custom_res = call_user_func( $this->taxonomy_applier, $post_id, $category_id, $tags );
				if ( $custom_res === false || ( function_exists( 'is_wp_error' ) && is_wp_error( $custom_res ) ) ) {
					Logger::warning(
						'generation',
						'Failed to apply draft taxonomy assignment.',
						array(
							'article_id'  => $article_id,
							'post_id'     => $post_id,
							'category_id' => $category_id,
							'tag_count'   => count( $tags ),
						)
					);
				}
			} catch ( \Throwable $e ) {
				Logger::warning(
					'generation',
					'Draft taxonomy assignment threw an error without rolling back article.',
					array(
						'article_id' => $article_id,
						'post_id'    => $post_id,
					)
				);
			}
			return;
		}

		if ( $category_id !== null && function_exists( 'wp_set_post_categories' ) ) {
			try {
				$cat_exists = ! function_exists( 'term_exists' ) || (bool) term_exists( $category_id, 'category' );
				if ( ! $cat_exists ) {
					Logger::warning(
						'generation',
						'Skipped category assignment because category ID does not exist.',
						array(
							'article_id'  => $article_id,
							'post_id'     => $post_id,
							'category_id' => $category_id,
						)
					);
				} else {
					$cat_res = wp_set_post_categories( $post_id, array( $category_id ), false );
					if ( $cat_res === false || empty( $cat_res ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $cat_res ) ) ) {
						Logger::warning(
							'generation',
							'Failed to assign category to WordPress draft.',
							array(
								'article_id'  => $article_id,
								'post_id'     => $post_id,
								'category_id' => $category_id,
							)
						);
					}
				}
			} catch ( \Throwable $e ) {
				Logger::warning(
					'generation',
					'Category assignment threw an error without rolling back article.',
					array(
						'article_id'  => $article_id,
						'post_id'     => $post_id,
						'category_id' => $category_id,
					)
				);
			}
		}

		if ( ! empty( $tags ) && function_exists( 'wp_set_post_tags' ) ) {
			try {
				$tag_res = wp_set_post_tags( $post_id, $tags, false );
				if ( $tag_res === false || empty( $tag_res ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $tag_res ) ) ) {
					Logger::warning(
						'generation',
						'Failed to assign tags to WordPress draft.',
						array(
							'article_id' => $article_id,
							'post_id'    => $post_id,
							'tag_count'  => count( $tags ),
						)
					);
				}
			} catch ( \Throwable $e ) {
				Logger::warning(
					'generation',
					'Tag assignment threw an error without rolling back article.',
					array(
						'article_id' => $article_id,
						'post_id'    => $post_id,
						'tag_count'  => count( $tags ),
					)
				);
			}
		}
	}

	/**
	 * Execute atomic InnoDB inserts into `adab_keywords` (when researching),
	 * `adab_articles`, `adab_article_versions`, and `adab_research_sources`.
	 *
	 * @param array{
	 *   idempotency_key:string,
	 *   title:string,
	 *   slug:string,
	 *   content:string,
	 *   excerpt:string,
	 *   seo_title:string,
	 *   seo_description:string
	 * } $data
	 */
	private function insert_plugin_records_tx(
		array $data,
		int $public_post_id,
		int $user_id,
		string $change_note,
		?callable $before_commit_hook = null,
		?ResearchContext $research_context = null
	): int {
		global $wpdb;

		$articles_table = Database::table_name( 'articles' );
		$versions_table = Database::table_name( 'article_versions' );
		$now            = Database::now_utc();

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			$keyword_id = null;
			if ( $research_context !== null ) {
				$keyword_id = $this->upsert_keyword_tx( $research_context->keyword_analysis, $now );
			}

			$article_row = array(
				'idempotency_key' => $data['idempotency_key'],
				'title'           => $data['title'],
				'slug'            => $data['slug'],
				'content'         => $data['content'],
				'excerpt'         => $data['excerpt'],
				'status'          => 'draft',
				'public_post_id'  => $public_post_id,
				'seo_title'       => $data['seo_title'],
				'seo_description' => $data['seo_description'],
				'created_at'      => $now,
				'updated_at'      => $now,
			);
			$article_fmt = array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' );
			if ( $keyword_id !== null && $keyword_id > 0 ) {
				$article_row['keyword_id'] = $keyword_id;
				$article_fmt[]             = '%d';
			}

			$wpdb->last_error = '';
			$ok_article       = $wpdb->insert(
				$articles_table,
				$article_row,
				$article_fmt
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( $ok_article === false || (int) $wpdb->insert_id <= 0 ) {
				throw new \RuntimeException( 'Article insert failed.' );
			}
			$article_id = (int) $wpdb->insert_id;

			$version_row = array(
				'article_id'     => $article_id,
				'version_number' => 1,
				'title'          => $data['title'],
				'content'        => $data['content'],
				'change_note'    => substr( $change_note, 0, 255 ),
				'created_at'     => $now,
			);
			$version_fmt = array( '%d', '%d', '%s', '%s', '%s', '%s' );
			if ( $user_id > 0 ) {
				$version_row['created_by'] = $user_id;
				$version_fmt[]             = '%d';
			}

			$ok_version = $wpdb->insert( $versions_table, $version_row, $version_fmt ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok_version === false || (int) $wpdb->insert_id <= 0 ) {
				throw new \RuntimeException( 'Article version insert failed.' );
			}

			if ( $research_context !== null && $research_context->has_sources() ) {
				$this->research_sources->save_for_article(
					$article_id,
					$research_context->research_token,
					$research_context->sources
				);
			}

			if ( $before_commit_hook !== null ) {
				call_user_func( $before_commit_hook, $article_id, $public_post_id );
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $article_id;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->last_error = '';
			throw $e;
		}
	}

	/**
	 * Upsert `adab_keywords` inside the caller's InnoDB transaction without
	 * inventing or overwriting external SEO metrics (`volume`, `difficulty`).
	 */
	private function upsert_keyword_tx( KeywordAnalysisResult $analysis, string $now_utc, ?object $db = null ): int {
		global $wpdb;
		$conn = $db ?? $wpdb;

		$table = Database::table_name( 'keywords' );
		$kw    = self::utf8_truncate( $analysis->raw_keyword, 255 );
		$lang  = substr( trim( $analysis->language !== '' ? $analysis->language : 'id' ), 0, 16 );
		$hash  = $analysis->keyword_hash;

		$conn->last_error = '';
		$ok               = $conn->query(
			$conn->prepare(
				"INSERT INTO {$table} (keyword, keyword_hash, language, status, intent, volume, difficulty, created_at, updated_at)
				 VALUES (%s, %s, %s, %s, %s, NULL, NULL, %s, %s)
				 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), keyword = %s, language = %s, intent = %s, updated_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$kw,
				$hash,
				$lang,
				'used',
				$analysis->intent,
				$now_utc,
				$now_utc,
				$kw,
				$lang,
				$analysis->intent,
				$now_utc
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $ok === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) || (int) $conn->insert_id <= 0 ) {
			throw new \RuntimeException( 'Keyword upsert failed.' );
		}

		return (int) $conn->insert_id;
	}

	private static function sanitize_keyword( string $keyword ): string {
		if ( function_exists( 'sanitize_text_field' ) ) {
			$keyword = sanitize_text_field( $keyword );
		}
		$keyword = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $keyword );
		$keyword = (string) preg_replace( '/\s+/u', ' ', $keyword );
		$keyword = trim( $keyword );
		return self::utf8_truncate( $keyword, GenerationRequest::MAX_KEYWORD_LEN );
	}

	/**
	 * Truncate a UTF-8 string safely by character count (PHP 8.2+ compatible),
	 * with PCRE `/u` fallback when mbstring is absent.
	 */
	public static function utf8_truncate( string $text, int $max_chars ): string {
		if ( $max_chars <= 0 || $text === '' ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max_chars, 'UTF-8' );
		}
		if ( preg_match( '/^.{0,' . $max_chars . '}/us', $text, $matches ) === 1 ) {
			return $matches[0];
		}
		return substr( $text, 0, $max_chars );
	}

	/**
	 * Apply WordPress wp_slash() once to strings/arrays passed to wp_insert_post()
	 * or update_post_meta() so WordPress's internal wp_unslash() preserves literal backslashes.
	 *
	 * @template T of string|array<string,mixed>
	 * @param T $value
	 * @return T
	 */
	private static function slash_for_wp( $value ) {
		return function_exists( 'wp_slash' ) ? wp_slash( $value ) : $value;
	}

	private function build_slug( string $title ): string {
		$slug = function_exists( 'sanitize_title' ) ? sanitize_title( $title ) : strtolower( preg_replace( '/[^a-zA-Z0-9-]+/', '-', $title ) );
		return substr( trim( (string) $slug, '-' ), 0, 191 );
	}
}
