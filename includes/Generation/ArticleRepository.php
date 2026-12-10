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

	public const META_TOKEN         = '_adab_generation_token';
	public const META_ARTICLE_ID    = '_adab_article_id';
	public const META_KEYWORD       = '_adab_primary_keyword';
	public const META_RESEARCH_MODE = '_adab_research_mode';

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
	private function upsert_keyword_tx( KeywordAnalysisResult $analysis, string $now_utc ): int {
		global $wpdb;

		$table = Database::table_name( 'keywords' );
		$kw    = self::utf8_truncate( $analysis->raw_keyword, 255 );
		$lang  = substr( trim( $analysis->language !== '' ? $analysis->language : 'id' ), 0, 16 );
		$hash  = $analysis->keyword_hash;

		$wpdb->last_error = '';
		$ok               = $wpdb->query(
			$wpdb->prepare(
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

		if ( $ok === false || (int) $wpdb->insert_id <= 0 ) {
			throw new \RuntimeException( 'Keyword upsert failed.' );
		}

		return (int) $wpdb->insert_id;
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
