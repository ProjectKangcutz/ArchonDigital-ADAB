<?php
/**
 * Persistence boundary for `adab_research_sources` (Stage 4).
 *
 * Integrity invariants:
 * - Refuses to insert a row when BOTH `article_id` and `research_token` are
 *   empty/null (because MySQL/MariaDB UNIQUE indexes permit unlimited NULLs).
 * - Deduplicates by `(article_id, url_hash)` and `(research_token, url_hash)`.
 * - Cleanup (`prune_unlinked_older_than`) strictly targets `article_id IS NULL`
 *   rows and never deletes sources attached to an article.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class ResearchSourceRepository {

	/**
	 * Persist validated research sources for an article (and/or research session token).
	 * Can execute inside the caller's InnoDB transaction.
	 *
	 * @param ResearchSourceItem[] $sources
	 * @throws \InvalidArgumentException When both article_id and research_token are missing/empty.
	 * @throws \RuntimeException On database write failure.
	 */
	public function save_sources( ?int $article_id, ?string $research_token, array $sources, ?int $job_id = null, ?object $db = null ): int {
		if ( $article_id !== null && $article_id <= 0 ) {
			throw new \InvalidArgumentException(
				__( 'Article ID must be positive when provided.', 'archondigital-autoblog' )
			);
		}
		$clean_article_id = $article_id;
		$clean_job_id     = ( $job_id !== null && $job_id > 0 ) ? $job_id : null;
		$clean_token      = ( $research_token !== null && trim( $research_token ) !== '' )
			? substr( trim( $research_token ), 0, 64 )
			: null;

		if ( $clean_article_id === null && $clean_token === null ) {
			throw new \InvalidArgumentException(
				__( 'Cannot save research sources without an article_id or research_token.', 'archondigital-autoblog' )
			);
		}

		if ( empty( $sources ) ) {
			return 0;
		}

		global $wpdb;
		$conn  = $db ?? $wpdb;
		$table = Database::table_name( 'research_sources' );
		$now   = function_exists( 'current_time' ) ? Database::now_utc() : gmdate( 'Y-m-d H:i:s' );
		$saved = 0;

		foreach ( $sources as $item ) {
			if ( ! ( $item instanceof ResearchSourceItem ) ) {
				continue;
			}

			$normalized_url = ResearchContextBuilder::normalize_and_validate_url( $item->url );
			if ( $normalized_url === null ) {
				continue;
			}

			$url_hash = preg_match( '/^[a-f0-9]{64}$/', $item->url_hash ) === 1
				? $item->url_hash
				: hash( 'sha256', $normalized_url );

			$provider  = substr( trim( $item->provider !== '' ? $item->provider : 'tavily' ), 0, 64 );
			$title     = ResearchContextBuilder::sanitize_text( $item->title, ResearchContextBuilder::MAX_TITLE_CHARS );
			$snippet   = ResearchContextBuilder::sanitize_text( $item->snippet, ResearchContextBuilder::MAX_SNIPPET_CHARS );
			$domain    = substr( strtolower( trim( $item->domain ) ), 0, 191 );
			$score     = $item->relevance_score !== null ? round( max( 0.0, min( 1.0, $item->relevance_score ) ), 4 ) : null;
			$published = ResearchContextBuilder::sanitize_published_date( $item->published_date );
			$fetched   = $item->fetched_at !== null && trim( $item->fetched_at ) !== ''
				? trim( $item->fetched_at )
				: $now;
			$extracted = $item->extracted_content !== null && trim( $item->extracted_content ) !== ''
				? $item->extracted_content
				: null;

			$columns      = array( 'provider', 'url_hash', 'source_url', 'title', 'snippet', 'domain', 'created_at', 'fetched_at' );
			$placeholders = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );
			$params       = array( $provider, $url_hash, $normalized_url, $title, $snippet, $domain, $now, $fetched );

			if ( $clean_article_id !== null ) {
				$columns[]      = 'article_id';
				$placeholders[] = '%d';
				$params[]       = $clean_article_id;
			} else {
				$columns[]      = 'article_id';
				$placeholders[] = 'NULL';
			}
			if ( $clean_job_id !== null ) {
				$columns[]      = 'job_id';
				$placeholders[] = '%d';
				$params[]       = $clean_job_id;
			}
			if ( $clean_token !== null ) {
				$columns[]      = 'research_token';
				$placeholders[] = '%s';
				$params[]       = $clean_token;
			}
			if ( $score !== null ) {
				$columns[]      = 'relevance_score';
				$placeholders[] = '%f';
				$params[]       = $score;
			}
			if ( $published !== null ) {
				$columns[]      = 'published_date';
				$placeholders[] = '%s';
				$params[]       = $published;
			}
			if ( $extracted !== null ) {
				$columns[]      = 'extracted_content';
				$placeholders[] = '%s';
				$params[]       = $extracted;
			}

			$col_sql = implode( ', ', $columns );
			$val_sql = implode( ', ', $placeholders );

			if ( $clean_article_id !== null && $clean_job_id !== null ) {
				$sql = "INSERT INTO {$table} ({$col_sql}) VALUES ({$val_sql})
					ON DUPLICATE KEY UPDATE article_id = COALESCE(article_id, %d), job_id = COALESCE(job_id, %d), title = %s, snippet = %s, fetched_at = %s";
				$params[] = $clean_article_id;
				$params[] = $clean_job_id;
				$params[] = $title;
				$params[] = $snippet;
				$params[] = $fetched;
			} elseif ( $clean_article_id !== null ) {
				$sql = "INSERT INTO {$table} ({$col_sql}) VALUES ({$val_sql})
					ON DUPLICATE KEY UPDATE article_id = COALESCE(article_id, %d), title = %s, snippet = %s, fetched_at = %s";
				$params[] = $clean_article_id;
				$params[] = $title;
				$params[] = $snippet;
				$params[] = $fetched;
			} elseif ( $clean_job_id !== null ) {
				$sql = "INSERT INTO {$table} ({$col_sql}) VALUES ({$val_sql})
					ON DUPLICATE KEY UPDATE job_id = COALESCE(job_id, %d), title = %s, snippet = %s, fetched_at = %s";
				$params[] = $clean_job_id;
				$params[] = $title;
				$params[] = $snippet;
				$params[] = $fetched;
			} else {
				$sql = "INSERT INTO {$table} ({$col_sql}) VALUES ({$val_sql})
					ON DUPLICATE KEY UPDATE title = %s, snippet = %s, fetched_at = %s";
				$params[] = $title;
				$params[] = $snippet;
				$params[] = $fetched;
			}

			$conn->last_error = '';
			$ok = $conn->query( $conn->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( $ok === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
				throw new \RuntimeException( 'Failed to persist research source.' );
			}
			$saved++;
		}

		return $saved;
	}

	/**
	 * Convenience wrapper requiring a valid article_id.
	 *
	 * @param ResearchSourceItem[] $sources
	 */
	public function save_for_article( int $article_id, ?string $research_token, array $sources, ?int $job_id = null, ?object $db = null ): int {
		if ( $article_id <= 0 ) {
			throw new \InvalidArgumentException( __( 'Article ID must be positive.', 'archondigital-autoblog' ) );
		}
		return $this->save_sources( $article_id, $research_token, $sources, $job_id, $db );
	}

	/**
	 * Fetch all saved research sources linked to an article ID.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function find_by_article_id( int $article_id ): array {
		global $wpdb;

		if ( $article_id <= 0 || ! isset( $wpdb ) || ! Database::table_exists( 'research_sources' ) ) {
			return array();
		}

		$table = Database::table_name( 'research_sources' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, article_id, job_id, provider, research_token, url_hash, source_url, title, snippet, domain, relevance_score, published_date, fetched_at, created_at
				 FROM {$table}
				 WHERE article_id = %d
				 ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$article_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch all saved research sources matching a session research_token.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function find_by_research_token( string $research_token ): array {
		global $wpdb;

		$clean_token = trim( $research_token );
		if ( $clean_token === '' || ! isset( $wpdb ) || ! Database::table_exists( 'research_sources' ) ) {
			return array();
		}

		$table = Database::table_name( 'research_sources' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, article_id, job_id, provider, research_token, url_hash, source_url, title, snippet, domain, relevance_score, published_date, fetched_at, created_at
				 FROM {$table}
				 WHERE research_token = %s
				 ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$clean_token
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Attach any unlinked staged sources (`article_id IS NULL`) matching a
	 * `research_token` onto a persisted `article_id`.
	 */
	public function attach_to_article( string $research_token, int $article_id, ?int $job_id = null ): int {
		global $wpdb;

		$clean_token = trim( $research_token );
		if ( $clean_token === '' || $article_id <= 0 || ! isset( $wpdb ) ) {
			return 0;
		}

		$table = Database::table_name( 'research_sources' );
		if ( $job_id !== null && $job_id > 0 ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
					 SET article_id = %d, job_id = COALESCE(job_id, %d)
					 WHERE research_token = %s AND article_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$article_id,
					$job_id,
					$clean_token
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
					 SET article_id = %d
					 WHERE research_token = %s AND article_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$article_id,
					$clean_token
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Remove stale unlinked staged sources older than `$seconds`.
	 * Strictly preserves any row that has a non-null `article_id`.
	 */
	public function prune_unlinked_older_than( int $seconds = 86400 ): int {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! Database::table_exists( 'research_sources' ) ) {
			return 0;
		}

		$ttl    = max( 60, $seconds );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $ttl );
		$table  = Database::table_name( 'research_sources' );

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table}
				 WHERE article_id IS NULL AND created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}
}
