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
use ArchonDigital\AutoBlog\Providers\ProviderException;

defined( 'ABSPATH' ) || exit;

final class ArticleRepository {

	public const META_TOKEN      = '_adab_generation_token';
	public const META_ARTICLE_ID = '_adab_article_id';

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
	 * Deletes malformed orphan drafts so no orphan state persists.
	 *
	 * @return array<string,mixed>|null Recovered article row, or null if no valid orphan existed.
	 */
	public function recover_orphan_draft_by_token( string $token, int $user_id = 0 ): ?array {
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
		$seo_desc = $excerpt !== '' ? substr( $excerpt, 0, 512 ) : '';

		try {
			$article_id = $this->insert_plugin_records_tx(
				array(
					'idempotency_key' => $token,
					'title'           => substr( $title, 0, 255 ),
					'slug'            => $slug,
					'content'         => $content,
					'excerpt'         => $excerpt,
					'seo_title'       => substr( $title, 0, 255 ),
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
		}

		return $this->find_by_id( $article_id );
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
	 *   seo_description:string
	 * } $article
	 * @param callable|null $before_commit_hook Optional test hook executed inside transaction before COMMIT.
	 * @return array<string,mixed>
	 * @throws ProviderException On WordPress Draft creation failure or DB rollback.
	 */
	public function save_with_wp_draft(
		array $article,
		string $idempotency_key,
		int $user_id,
		?callable $before_commit_hook = null
	): array {
		$slug = $this->build_slug( $article['title'] );

		$post_data = array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => $article['title'],
			'post_content' => $article['content_html'],
			'post_excerpt' => $article['excerpt'],
			'post_name'    => $slug,
			'post_author'  => $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ),
			'meta_input'   => array(
				self::META_TOKEN => $idempotency_key,
			),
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
				'Initial Stage 3 AI generation',
				$before_commit_hook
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

		return $saved;
	}

	/**
	 * Execute atomic InnoDB inserts into `adab_articles` and `adab_article_versions`.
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
		?callable $before_commit_hook = null
	): int {
		global $wpdb;

		$articles_table = Database::table_name( 'articles' );
		$versions_table = Database::table_name( 'article_versions' );
		$now            = Database::now_utc();

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			$wpdb->last_error = '';
			$ok_article       = $wpdb->insert(
				$articles_table,
				array(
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
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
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

	private function build_slug( string $title ): string {
		$slug = function_exists( 'sanitize_title' ) ? sanitize_title( $title ) : strtolower( preg_replace( '/[^a-zA-Z0-9-]+/', '-', $title ) );
		return substr( trim( (string) $slug, '-' ), 0, 191 );
	}
}
