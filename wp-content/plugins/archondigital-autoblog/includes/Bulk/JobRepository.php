<?php
/**
 * Persistence, canonical reconciliation (K-05), quarantine, 3-phase stale
 * recovery, and indeterminate state reconciliation for `adab_jobs` (Stage 5).
 *
 * Non-destructive rules:
 * - Never executes `wp_delete_post()` for lost leases, indeterminate TXs,
 *   extra late drafts, or ambiguous quarantine drafts.
 * - `check_canonical_article_in_tx()` and `check_all_token_posts_for_conflicts()`
 *   detect cross-job `public_post_id` / `post_author` / `_adab_job_id` /
 *   `_adab_generation_token` conflicts and trigger clean ROLLBACK (`article_ownership_conflict`).
 * - `reconcile_indeterminate_state()` runs strictly on a separate healthy DB
 *   connection and inspects all 10 persistent state items before resolving.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;

defined( 'ABSPATH' ) || exit;

final class JobRepository {

	public const STATUS_QUEUED      = 'queued';
	public const STATUS_PROCESSING  = 'processing';
	public const STATUS_COMPLETED   = 'completed';
	public const STATUS_FAILED      = 'failed';
	public const STATUS_CANCELLED   = 'cancelled';
	public const STATUS_QUARANTINED = 'quarantined';

	public const TERMINAL_STATUSES = array(
		self::STATUS_COMPLETED,
		self::STATUS_CANCELLED,
		self::STATUS_QUARANTINED,
	);

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_id( int $job_id, ?object $db = null ): ?array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $job_id <= 0 || ! is_object( $conn ) ) {
			return null;
		}

		$table = Database::table_name( 'jobs' );
		$row   = $conn->get_row(
			$conn->prepare(
				"SELECT * FROM {$table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$job_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch jobs for a batch with optional pagination and joined article info.
	 *
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int,counts:array<string,int>}
	 */
	public function list_for_batch( int $batch_id, int $page = 1, int $per_page = 50, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );

		if ( $batch_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'jobs' ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => 1,
				'per_page'    => $per_page,
				'total_pages' => 1,
				'counts'      => array(),
			);
		}

		$jobs_table     = Database::table_name( 'jobs' );
		$articles_table = Database::table_name( 'articles' );

		$total = (int) $conn->get_var(
			$conn->prepare(
				"SELECT COUNT(*) FROM {$jobs_table} WHERE batch_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id
			)
		);
		$offset = ( $page - 1 ) * $per_page;
		$items  = $conn->get_results(
			$conn->prepare(
				"SELECT j.*, a.title AS article_title, a.public_post_id AS article_post_id
				 FROM {$jobs_table} j
				 LEFT JOIN {$articles_table} a ON a.id = j.article_id
				 WHERE j.batch_id = %d
				 ORDER BY j.id ASC
				 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		$count_rows = $conn->get_results(
			$conn->prepare(
				"SELECT status, COUNT(*) AS cnt FROM {$jobs_table} WHERE batch_id = %d GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id
			),
			ARRAY_A
		);
		$counts = array(
			self::STATUS_QUEUED      => 0,
			self::STATUS_PROCESSING  => 0,
			self::STATUS_COMPLETED   => 0,
			self::STATUS_FAILED      => 0,
			self::STATUS_CANCELLED   => 0,
			self::STATUS_QUARANTINED => 0,
		);
		if ( is_array( $count_rows ) ) {
			foreach ( $count_rows as $cr ) {
				$st = isset( $cr['status'] ) ? (string) $cr['status'] : '';
				if ( array_key_exists( $st, $counts ) ) {
					$counts[ $st ] = (int) ( $cr['cnt'] ?? 0 );
				}
			}
		}

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		return array(
			'items'       => is_array( $items ) ? $items : array(),
			'total'       => $total,
			'page'        => min( $page, $total_pages ),
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
			'counts'      => $counts,
		);
	}

	/**
	 * Validate canonical `adab_articles` integrity and linked WP post ownership
	 * inside an active transaction.
	 *
	 * @param array<string,mixed> $job_row
	 * @return array{status:string,reason:string,article:?array<string,mixed>,post_id:?int}
	 */
	public function check_canonical_article_in_tx(
		object $conn,
		array $job_row,
		int $batch_user_id,
		?int $candidate_post_id = null
	): array {
		global $wpdb;

		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;
		$postmeta_table = isset( $conn->postmeta ) ? $conn->postmeta : $wpdb->postmeta;

		$job_id    = isset( $job_row['id'] ) ? (int) $job_row['id'] : 0;
		$job_token = isset( $job_row['idempotency_key'] ) ? (string) $job_row['idempotency_key'] : '';

		if ( $candidate_post_id !== null && $candidate_post_id > 0 ) {
			$conn->last_error = '';
			$refs             = $conn->get_results(
				$conn->prepare(
					"SELECT id, job_id, idempotency_key FROM {$articles_table} WHERE public_post_id = %d ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$candidate_post_id
				),
				ARRAY_A
			);
			BatchTxExecutor::assert_sql_ok( $conn, $refs, 'Failed checking public_post_id references' );
			if ( is_array( $refs ) ) {
				if ( count( $refs ) > 1 ) {
					return array(
						'status'  => 'conflict',
						'reason'  => 'article_ownership_conflict',
						'article' => null,
						'post_id' => null,
					);
				}
				foreach ( $refs as $ref ) {
					$ref_key = isset( $ref['idempotency_key'] ) ? (string) $ref['idempotency_key'] : '';
					$ref_jid = isset( $ref['job_id'] ) && $ref['job_id'] !== null ? (int) $ref['job_id'] : null;
					if ( $ref_key !== $job_token || ( $ref_jid !== null && $ref_jid !== $job_id ) ) {
						return array(
							'status'  => 'conflict',
							'reason'  => 'article_ownership_conflict',
							'article' => null,
							'post_id' => null,
						);
					}
				}
			}
		}

		$conn->last_error = '';
		$article          = $conn->get_row(
			$conn->prepare(
				"SELECT * FROM {$articles_table} WHERE idempotency_key = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$job_token
			),
			ARRAY_A
		);
		if ( isset( $conn->last_error ) && $conn->last_error !== '' ) {
			throw new \RuntimeException( 'Failed querying canonical article by idempotency_key.' );
		}

		if ( ! is_array( $article ) ) {
			return array(
				'status'  => 'none',
				'reason'  => '',
				'article' => null,
				'post_id' => null,
			);
		}

		$art_job_id = isset( $article['job_id'] ) && $article['job_id'] !== null ? (int) $article['job_id'] : null;
		if ( $art_job_id !== null && $art_job_id !== $job_id ) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => null,
			);
		}

		$pid = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
		if ( $pid <= 0 ) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => null,
			);
		}

		if ( $candidate_post_id !== null && $candidate_post_id > 0 && $pid !== $candidate_post_id ) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => $pid,
			);
		}

		// Verify public_post_id is referenced by exactly 1 adab_articles row.
		$conn->last_error = '';
		$pid_count_raw    = $conn->get_var(
			$conn->prepare(
				"SELECT COUNT(*) FROM {$articles_table} WHERE public_post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$pid
			)
		);
		BatchTxExecutor::assert_sql_ok( $conn, $pid_count_raw, 'Failed counting public_post_id references' );
		if ( (int) $pid_count_raw !== 1 ) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => $pid,
			);
		}

		// Verify linked WP Post exists, is non-trashed, and belongs to batch author.
		$conn->last_error = '';
		$wp_post          = $conn->get_row(
			$conn->prepare(
				"SELECT ID, post_author, post_status, post_type FROM {$posts_table} WHERE ID = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$pid
			),
			ARRAY_A
		);
		if ( isset( $conn->last_error ) && $conn->last_error !== '' ) {
			throw new \RuntimeException( 'Failed reading linked wp_posts row.' );
		}
		if (
			! is_array( $wp_post )
			|| (string) ( $wp_post['post_type'] ?? '' ) !== 'post'
			|| (string) ( $wp_post['post_status'] ?? '' ) === 'trash'
		) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => $pid,
			);
		}

		if ( $batch_user_id > 0 && (int) ( $wp_post['post_author'] ?? 0 ) !== $batch_user_id ) {
			return array(
				'status'  => 'conflict',
				'reason'  => 'article_ownership_conflict',
				'article' => $article,
				'post_id' => $pid,
			);
		}

		// Verify linked postmeta _adab_job_id and _adab_generation_token have no conflicting values.
		$conn->last_error = '';
		$meta_rows        = $conn->get_results(
			$conn->prepare(
				"SELECT meta_key, meta_value FROM {$postmeta_table} WHERE post_id = %d AND meta_key IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$pid,
				ArticleRepository::META_JOB_ID,
				ArticleRepository::META_TOKEN
			),
			ARRAY_A
		);
		BatchTxExecutor::assert_sql_ok( $conn, $meta_rows, 'Failed reading linked wp_postmeta' );
		if ( is_array( $meta_rows ) ) {
			foreach ( $meta_rows as $mr ) {
				$mk = (string) ( $mr['meta_key'] ?? '' );
				$mv = trim( (string) ( $mr['meta_value'] ?? '' ) );
				if ( $mv === '' ) {
					continue;
				}
				if ( $mk === ArticleRepository::META_JOB_ID && $mv !== (string) $job_id ) {
					return array(
						'status'  => 'conflict',
						'reason'  => 'article_ownership_conflict',
						'article' => $article,
						'post_id' => $pid,
					);
				}
				if ( $mk === ArticleRepository::META_TOKEN && $mv !== $job_token ) {
					return array(
						'status'  => 'conflict',
						'reason'  => 'article_ownership_conflict',
						'article' => $article,
						'post_id' => $pid,
					);
				}
			}
		}

		return array(
			'status'  => 'valid',
			'reason'  => '',
			'article' => $article,
			'post_id' => $pid,
		);
	}

	/**
	 * Verify EVERY WP post matching `_adab_generation_token` against `adab_articles`,
	 * `post_author`, `_adab_job_id`, and `_adab_generation_token` (K-05 Gate B & recovery).
	 *
	 * @param array<int,array<string,mixed>> $all_posts
	 * @param array<string,mixed>            $job_row
	 * @return array{ok:bool,reason:string}
	 */
	public function check_all_token_posts_for_conflicts(
		object $conn,
		array $all_posts,
		array $job_row,
		int $batch_user_id,
		ArticleRepository $articles
	): array {
		$job_id    = isset( $job_row['id'] ) ? (int) $job_row['id'] : 0;
		$job_token = isset( $job_row['idempotency_key'] ) ? (string) $job_row['idempotency_key'] : '';

		foreach ( $all_posts as $post ) {
			$pid = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
			if ( $pid <= 0 ) {
				continue;
			}

			if ( $batch_user_id > 0 && (int) ( $post['post_author'] ?? 0 ) !== $batch_user_id ) {
				return array( 'ok' => false, 'reason' => 'article_ownership_conflict' );
			}

			$meta = isset( $post['meta'] ) && is_array( $post['meta'] ) ? $post['meta'] : array();
			if ( isset( $meta[ ArticleRepository::META_JOB_ID ] ) && is_array( $meta[ ArticleRepository::META_JOB_ID ] ) ) {
				foreach ( $meta[ ArticleRepository::META_JOB_ID ] as $jid_val ) {
					$clean_jid = trim( (string) $jid_val );
					if ( $clean_jid !== '' && $clean_jid !== (string) $job_id ) {
						return array( 'ok' => false, 'reason' => 'article_ownership_conflict' );
					}
				}
			}

			if ( isset( $meta[ ArticleRepository::META_TOKEN ] ) && is_array( $meta[ ArticleRepository::META_TOKEN ] ) ) {
				foreach ( $meta[ ArticleRepository::META_TOKEN ] as $tok_val ) {
					$clean_tok = trim( (string) $tok_val );
					if ( $clean_tok !== '' && $clean_tok !== $job_token ) {
						return array( 'ok' => false, 'reason' => 'article_ownership_conflict' );
					}
				}
			}

			$refs = $articles->find_all_by_public_post_id( $pid, $conn );
			if ( count( $refs ) > 1 ) {
				return array( 'ok' => false, 'reason' => 'article_ownership_conflict' );
			}
			foreach ( $refs as $ref ) {
				$ref_key = isset( $ref['idempotency_key'] ) ? (string) $ref['idempotency_key'] : '';
				$ref_jid = isset( $ref['job_id'] ) && $ref['job_id'] !== null ? (int) $ref['job_id'] : null;
				if ( $ref_key !== $job_token || ( $ref_jid !== null && $ref_jid !== $job_id ) ) {
					return array( 'ok' => false, 'reason' => 'article_ownership_conflict' );
				}
			}
		}

		return array( 'ok' => true, 'reason' => '' );
	}

	/**
	 * Validate a single WP Post candidate for non-destructive draft adoption.
	 *
	 * @param array<string,mixed> $wp_post
	 * @param array<string,mixed> $job_row
	 */
	public function is_valid_draft_candidate( array $wp_post, array $job_row, int $batch_user_id ): bool {
		$pid     = isset( $wp_post['ID'] ) ? (int) $wp_post['ID'] : 0;
		$type    = (string) ( $wp_post['post_type'] ?? '' );
		$status  = (string) ( $wp_post['post_status'] ?? '' );
		$title   = trim( (string) ( $wp_post['post_title'] ?? '' ) );
		$content = trim( (string) ( $wp_post['post_content'] ?? '' ) );

		if ( $pid <= 0 || $type !== 'post' || $status !== 'draft' || $title === '' || $content === '' ) {
			return false;
		}

		if ( $batch_user_id > 0 && (int) ( $wp_post['post_author'] ?? 0 ) !== $batch_user_id ) {
			return false;
		}

		$job_id    = isset( $job_row['id'] ) ? (int) $job_row['id'] : 0;
		$job_token = isset( $job_row['idempotency_key'] ) ? (string) $job_row['idempotency_key'] : '';
		$meta      = isset( $wp_post['meta'] ) && is_array( $wp_post['meta'] ) ? $wp_post['meta'] : array();

		$token_values = isset( $meta[ ArticleRepository::META_TOKEN ] ) && is_array( $meta[ ArticleRepository::META_TOKEN ] )
			? $meta[ ArticleRepository::META_TOKEN ]
			: array();
		$has_matching_token = false;
		foreach ( $token_values as $tv ) {
			$clean = trim( (string) $tv );
			if ( $clean !== '' && $clean !== $job_token ) {
				return false;
			}
			if ( $clean === $job_token ) {
				$has_matching_token = true;
			}
		}
		if ( ! $has_matching_token ) {
			return false;
		}

		if ( isset( $meta[ ArticleRepository::META_JOB_ID ] ) && is_array( $meta[ ArticleRepository::META_JOB_ID ] ) ) {
			foreach ( $meta[ ArticleRepository::META_JOB_ID ] as $jv ) {
				$clean_j = trim( (string) $jv );
				if ( $clean_j !== '' && $clean_j !== (string) $job_id ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Reconcile a job that already has a valid canonical `adab_articles` record
	 * inside an active TX, verifying all token-matched WP posts for ownership
	 * conflicts and flagging any extra late drafts for post-commit logging.
	 *
	 * @param array<string,mixed>            $batch_row
	 * @param array<string,mixed>            $job_row
	 * @param array<string,mixed>            $canonical_check
	 * @param array<int,array<string,mixed>> $all_posts
	 * @return array<string,mixed>
	 */
	public function reconcile_canonical_article_and_check_extras_in_tx(
		object $conn,
		array $batch_row,
		array $job_row,
		array $canonical_check,
		array $all_posts,
		ArticleRepository $articles,
		string $now_utc,
		string $status_if_already_completed = 'completed'
	): array {
		$batch_id      = (int) $batch_row['id'];
		$batch_user_id = (int) ( $batch_row['user_id'] ?? 0 );
		$job_id        = (int) $job_row['id'];

		$conflict_check = $this->check_all_token_posts_for_conflicts( $conn, $all_posts, $job_row, $batch_user_id, $articles );
		if ( ! $conflict_check['ok'] ) {
			return array(
				'tx_action'  => 'ROLLBACK',
				'ok'         => false,
				'status'     => 'article_ownership_conflict',
				'error_code' => 'article_ownership_conflict',
			);
		}

		$canonical_article = $canonical_check['article'];
		$article_id        = (int) $canonical_article['id'];
		$post_id           = (int) $canonical_check['post_id'];

		$extra_draft_ids = array();
		foreach ( $all_posts as $p ) {
			$pid = isset( $p['ID'] ) ? (int) $p['ID'] : 0;
			if ( $pid > 0 && $pid !== $post_id ) {
				$extra_draft_ids[] = $pid;
			}
		}

		$jobs_table       = Database::table_name( 'jobs' );
		$finished_at      = ! empty( $job_row['finished_at'] ) ? (string) $job_row['finished_at'] : $now_utc;
		$conn->last_error = '';
		$updated          = $conn->update(
			$jobs_table,
			array(
				'status'      => self::STATUS_COMPLETED,
				'article_id'  => $article_id,
				'locked_by'   => null,
				'locked_at'   => null,
				'error_code'  => null,
				'last_error'  => null,
				'finished_at' => $finished_at,
				'updated_at'  => $now_utc,
			),
			array( 'id' => $job_id ),
			array( '%s', '%d', null, null, null, null, '%s', '%s' ),
			array( '%d' )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		BatchTxExecutor::assert_sql_ok( $conn, $updated, 'Failed marking canonical job completed' );

		$batch_sync = BatchRepository::recalculate_and_sync_batch_in_tx(
			$conn,
			$batch_id,
			(string) $batch_row['status'],
			$now_utc
		);

		$was_already_completed = (string) $job_row['status'] === self::STATUS_COMPLETED
			&& (int) ( $job_row['article_id'] ?? 0 ) === $article_id;

		return array(
			'tx_action'       => 'COMMIT',
			'ok'              => true,
			'status'          => $was_already_completed ? $status_if_already_completed : 'completed',
			'adopted'         => true,
			'article_id'      => $article_id,
			'post_id'         => $post_id,
			'extra_draft_ids' => $extra_draft_ids,
			'batch_status'    => $batch_sync['status'],
		);
	}

	/**
	 * Mark a non-terminal job `quarantined` inside caller's locked TX.
	 * Never overwrites terminal statuses (`completed`, `cancelled`, `quarantined`).
	 *
	 * @param array<string,mixed> $batch_row
	 * @param array<string,mixed> $job_row
	 * @return array<string,mixed>
	 */
	public function mark_job_quarantined_in_tx(
		object $conn,
		array $batch_row,
		array $job_row,
		string $error_code,
		string $message,
		string $now_utc
	): array {
		$current_status = (string) ( $job_row['status'] ?? '' );
		if ( in_array( $current_status, self::TERMINAL_STATUSES, true ) ) {
			return array(
				'tx_action'  => 'ROLLBACK',
				'ok'         => false,
				'status'     => 'already_terminal_' . $current_status,
				'error_code' => 'terminal_status_preserved',
			);
		}

		$batch_id   = (int) $batch_row['id'];
		$job_id     = (int) $job_row['id'];
		$jobs_table = Database::table_name( 'jobs' );

		$conn->last_error = '';
		$updated          = $conn->update(
			$jobs_table,
			array(
				'status'      => self::STATUS_QUARANTINED,
				'locked_by'   => null,
				'locked_at'   => null,
				'error_code'  => substr( $error_code, 0, 64 ),
				'last_error'  => substr( $message, 0, 500 ),
				'finished_at' => $now_utc,
				'updated_at'  => $now_utc,
			),
			array( 'id' => $job_id ),
			array( '%s', null, null, '%s', '%s', '%s', '%s' ),
			array( '%d' )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		BatchTxExecutor::assert_sql_ok( $conn, $updated, 'Failed marking job quarantined' );

		$batch_sync = BatchRepository::recalculate_and_sync_batch_in_tx(
			$conn,
			$batch_id,
			(string) $batch_row['status'],
			$now_utc
		);

		return array(
			'tx_action'    => 'COMMIT',
			'ok'           => false,
			'status'       => self::STATUS_QUARANTINED,
			'error_code'   => $error_code,
			'batch_status' => $batch_sync['status'],
		);
	}

	/**
	 * Reconcile persistent state after `TransactionIndeterminateException` on a
	 * SEPARATE healthy database connection before any retry or recovery.
	 *
	 * Inspects all 10 persistent items: adab_jobs, adab_articles by token,
	 * adab_articles by public_post_id, all matching wp_posts, postmeta,
	 * adab_batches, and K-05 canonical ownership conflicts.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When provided connection is unhealthy/poisoned.
	 */
	public function reconcile_indeterminate_state(
		int $batch_id,
		int $job_id,
		ArticleRepository $articles,
		?object $healthy_db = null
	): array {
		global $wpdb;
		$conn = $healthy_db ?? $wpdb;

		if ( ! BatchTxExecutor::is_connection_healthy( $conn ) ) {
			throw new \RuntimeException( 'Indeterminate state recovery requires a separate healthy database connection.' );
		}

		$lock_name = 'adab_bw_' . sha1( (string) $batch_id );
		$locked    = (int) $conn->get_var( $conn->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $locked !== 1 ) {
			return array(
				'ok'     => false,
				'status' => 'skipped_locked',
			);
		}

		$post_commit = null;
		try {
			$tx_res = BatchTxExecutor::run_job_scoped_tx(
				$batch_id,
				$job_id,
				function ( object $tx_conn, array $batch_row, array $job_row ) use ( $articles, &$post_commit ): array {
					$now           = Database::now_utc();
					$batch_user_id = (int) ( $batch_row['user_id'] ?? 0 );
					$job_token     = (string) $job_row['idempotency_key'];
					$payload       = json_decode( (string) ( $job_row['payload_json'] ?? '{}' ), true );
					$keyword       = is_array( $payload ) && isset( $payload['keyword'] ) ? (string) $payload['keyword'] : '';
					$mode          = is_array( $payload ) && isset( $payload['generation_mode'] ) ? (string) $payload['generation_mode'] : GenerationRequest::MODE_AI_ONLY;

					// 1. Canonical adab_articles inspection.
					$canonical_check = $this->check_canonical_article_in_tx( $tx_conn, $job_row, $batch_user_id, null );
					if ( $canonical_check['status'] === 'conflict' ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					// 2. Query ALL wp_posts + postmeta matching generation token.
					$all_posts = $articles->find_all_wp_posts_by_token( $job_token, $tx_conn );

					if ( $canonical_check['status'] === 'valid' ) {
						$res         = $this->reconcile_canonical_article_and_check_extras_in_tx(
							$tx_conn,
							$batch_row,
							$job_row,
							$canonical_check,
							$all_posts,
							$articles,
							$now,
							'already_committed_verified'
						);
						$post_commit = array(
							'type'            => 'completed',
							'post_id'         => (int) ( $res['post_id'] ?? 0 ),
							'article_id'      => (int) ( $res['article_id'] ?? 0 ),
							'job_id'          => (int) $job_row['id'],
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
						);
						return $res;
					}

					// 3. No canonical article yet: validate every token-matched post for ownership conflicts.
					$conflict_check = $this->check_all_token_posts_for_conflicts( $tx_conn, $all_posts, $job_row, $batch_user_id, $articles );
					if ( ! $conflict_check['ok'] ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					$post_count = count( $all_posts );
					if ( $post_count === 1 && $this->is_valid_draft_candidate( $all_posts[0], $job_row, $batch_user_id ) ) {
						$adopted_pid        = (int) $all_posts[0]['ID'];
						$adopted_article_id = $articles->adopt_draft_into_caller_tx(
							$all_posts[0],
							$job_token,
							$batch_user_id,
							$keyword,
							(int) $job_row['id'],
							isset( $job_row['keyword_id'] ) && $job_row['keyword_id'] !== null ? (int) $job_row['keyword_id'] : null,
							null,
							$tx_conn
						);

						$jobs_table           = Database::table_name( 'jobs' );
						$tx_conn->last_error  = '';
						$upd                  = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => self::STATUS_COMPLETED,
								'article_id'  => $adopted_article_id,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => null,
								'last_error'  => null,
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $job_row['id'] ),
							array( '%s', '%d', null, null, null, null, '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed updating recovered job completed' );

						$batch_sync = BatchRepository::recalculate_and_sync_batch_in_tx(
							$tx_conn,
							(int) $batch_row['id'],
							(string) $batch_row['status'],
							$now
						);

						$post_commit = array(
							'type'            => 'completed',
							'post_id'         => $adopted_pid,
							'article_id'      => $adopted_article_id,
							'job_id'          => (int) $job_row['id'],
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => array(),
						);

						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => true,
							'status'       => 'recovered_orphan_adopted',
							'article_id'   => $adopted_article_id,
							'post_id'      => $adopted_pid,
							'batch_status' => $batch_sync['status'],
						);
					}

					if ( $post_count >= 1 ) {
						// Either >1 WP drafts or 1 invalid/non-draft post -> quarantine non-destructively.
						$q_res = $this->mark_job_quarantined_in_tx(
							$tx_conn,
							$batch_row,
							$job_row,
							'recovery_ambiguous_draft',
							__( 'Indeterminate transaction recovery detected ambiguous or duplicate WordPress posts.', 'archondigital-autoblog' ),
							$now
						);
						if ( $q_res['tx_action'] === 'COMMIT' ) {
							$q_ids = array();
							foreach ( $all_posts as $ap ) {
								if ( ! empty( $ap['ID'] ) ) {
									$q_ids[] = (int) $ap['ID'];
								}
							}
							$post_commit = array(
								'type'   => 'quarantined',
								'reason' => 'recovery_ambiguous_draft',
								'ids'    => $q_ids,
							);
						}
						return $q_res;
					}

					// 0 WP drafts and 0 adab_articles -> safe rollback state.
					$jobs_table = Database::table_name( 'jobs' );
					$cur_status = (string) $job_row['status'];
					if ( $cur_status === self::STATUS_PROCESSING ) {
						if ( in_array( (string) $batch_row['status'], array( BatchRepository::STATUS_CANCELLING, BatchRepository::STATUS_CANCELLED ), true ) ) {
							$target_status = self::STATUS_CANCELLED;
							$err_code      = null;
							$err_msg       = null;
							$fin           = $now;
						} elseif ( (int) $job_row['attempts'] < (int) $job_row['max_attempts'] ) {
							$target_status = self::STATUS_QUEUED;
							$err_code      = 'indeterminate_recovered';
							$err_msg       = __( 'Recovered from indeterminate transaction without draft; re-queued safely.', 'archondigital-autoblog' );
							$fin           = null;
						} else {
							$target_status = self::STATUS_FAILED;
							$err_code      = 'indeterminate_max_attempts';
							$err_msg       = __( 'Indeterminate transaction recovery found no draft and job reached max attempts.', 'archondigital-autoblog' );
							$fin           = $now;
						}

						$tx_conn->last_error = '';
						$upd                 = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => $target_status,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => $err_code,
								'last_error'  => $err_msg,
								'finished_at' => $fin,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $job_row['id'] ),
							array( '%s', null, null, $err_code !== null ? '%s' : null, $err_msg !== null ? '%s' : null, $fin !== null ? '%s' : null, '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed resetting indeterminate processing job' );
					}

					$batch_sync = BatchRepository::recalculate_and_sync_batch_in_tx(
						$tx_conn,
						(int) $batch_row['id'],
						(string) $batch_row['status'],
						$now
					);

					return array(
						'tx_action'    => 'COMMIT',
						'ok'           => true,
						'status'       => 'verified_rolled_back',
						'job_status'   => $target_status ?? $cur_status,
						'batch_status' => $batch_sync['status'],
					);
				},
				$conn
			);

			if ( ! empty( $tx_res['committed'] ) && is_array( $post_commit ) ) {
				if ( $post_commit['type'] === 'completed' ) {
					$articles->apply_post_commit_draft_metadata_and_taxonomies(
						(int) $post_commit['post_id'],
						(int) $post_commit['article_id'],
						array(),
						(int) $post_commit['job_id'],
						(string) $post_commit['keyword'],
						(string) $post_commit['mode']
					);
					if ( ! empty( $post_commit['extra_draft_ids'] ) ) {
						self::log_duplicate_late_draft_warning(
							$batch_id,
							(int) $post_commit['job_id'],
							(int) $post_commit['post_id'],
							$post_commit['extra_draft_ids']
						);
					}
				} elseif ( $post_commit['type'] === 'quarantined' ) {
					self::apply_quarantine_reason_meta_post_commit( $post_commit['ids'], (string) $post_commit['reason'] );
				}
			}

			return $tx_res;
		} finally {
			$conn->query( $conn->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Run 3-phase non-blocking stale job recovery for a batch (K-05).
	 *
	 * @return array{recovered:int,completed:int,quarantined:int,conflicts:int,cancelled:int}
	 */
	public function recover_stale_jobs_for_batch(
		int $batch_id,
		int $stale_threshold_seconds,
		string $recovery_worker_id,
		ArticleRepository $articles,
		?object $db = null
	): array {
		$stats = array(
			'recovered'   => 0,
			'completed'   => 0,
			'quarantined' => 0,
			'conflicts'   => 0,
			'cancelled'   => 0,
		);

		$cutoff_utc = gmdate( 'Y-m-d H:i:s', time() - max( PreflightChecker::MIN_STALE_THRESHOLD, $stale_threshold_seconds ) );

		// Phase 1: Short Parent-First TX to identify and claim stale processing jobs.
		$phase1 = BatchTxExecutor::run_parent_first_tx(
			$batch_id,
			static function ( object $conn, array $batch_row ) use ( $batch_id, $cutoff_utc, $recovery_worker_id ): array {
				$jobs_table       = Database::table_name( 'jobs' );
				$now              = Database::now_utc();
				$conn->last_error = '';
				$stale_rows       = $conn->get_results(
					$conn->prepare(
						"SELECT id, idempotency_key, keyword_id, attempts, max_attempts, payload_json
						 FROM {$jobs_table}
						 WHERE batch_id = %d
						   AND status = %s
						   AND locked_at IS NOT NULL
						   AND locked_at <= %s
						 ORDER BY priority DESC, id ASC
						 FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$batch_id,
						self::STATUS_PROCESSING,
						$cutoff_utc
					),
					ARRAY_A
				);
				BatchTxExecutor::assert_sql_ok( $conn, $stale_rows, 'Failed querying stale processing jobs' );

				if ( ! is_array( $stale_rows ) || empty( $stale_rows ) ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => true,
						'candidates' => array(),
					);
				}

				$candidates = array();
				foreach ( $stale_rows as $sr ) {
					$jid              = (int) $sr['id'];
					$conn->last_error = '';
					$upd              = $conn->update(
						$jobs_table,
						array(
							'locked_by'  => substr( $recovery_worker_id, 0, 64 ),
							'locked_at'  => $now,
							'updated_at' => $now,
						),
						array( 'id' => $jid ),
						array( '%s', '%s', '%s' ),
						array( '%d' )
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed leasing stale job for recovery' );
					$candidates[] = $sr;
				}

				return array(
					'tx_action'  => 'COMMIT',
					'ok'         => true,
					'candidates' => $candidates,
					'batch_user' => (int) ( $batch_row['user_id'] ?? 0 ),
				);
			},
			$db
		);

		$candidates = isset( $phase1['candidates'] ) && is_array( $phase1['candidates'] ) ? $phase1['candidates'] : array();
		if ( empty( $candidates ) ) {
			return $stats;
		}

		// Phase 2 (outside TX) + Phase 3 (per-job Parent-First TX re-verification).
		foreach ( $candidates as $cand ) {
			$job_id    = (int) $cand['id'];
			$job_token = (string) $cand['idempotency_key'];

			// Phase 2: Pre-check outside TX (read-only snapshot; Phase 3 re-queries authoritatively).
			$pre_posts = $articles->find_all_wp_posts_by_token( $job_token, $db );
			unset( $pre_posts );

			$post_commit = null;
			$phase3      = BatchTxExecutor::run_job_scoped_tx(
				$batch_id,
				$job_id,
				function ( object $conn, array $batch_row, array $job_row ) use ( $recovery_worker_id, $articles, &$post_commit ): array {
					if (
						(string) $job_row['status'] !== self::STATUS_PROCESSING
						|| (string) ( $job_row['locked_by'] ?? '' ) !== substr( $recovery_worker_id, 0, 64 )
					) {
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'recovery_lease_lost',
						);
					}

					$now           = Database::now_utc();
					$batch_user_id = (int) ( $batch_row['user_id'] ?? 0 );
					$job_token     = (string) $job_row['idempotency_key'];
					$payload       = json_decode( (string) ( $job_row['payload_json'] ?? '{}' ), true );
					$keyword       = is_array( $payload ) && isset( $payload['keyword'] ) ? (string) $payload['keyword'] : '';
					$mode          = is_array( $payload ) && isset( $payload['generation_mode'] ) ? (string) $payload['generation_mode'] : GenerationRequest::MODE_AI_ONLY;

					// Authoritative re-check inside TX (catches late WP Drafts created during Phase 2!).
					$canonical_check = $this->check_canonical_article_in_tx( $conn, $job_row, $batch_user_id, null );
					if ( $canonical_check['status'] === 'conflict' ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					$all_posts      = $articles->find_all_wp_posts_by_token( $job_token, $conn );
					$conflict_check = $this->check_all_token_posts_for_conflicts( $conn, $all_posts, $job_row, $batch_user_id, $articles );
					if ( ! $conflict_check['ok'] ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					if ( $canonical_check['status'] === 'valid' ) {
						$res         = $this->reconcile_canonical_article_and_check_extras_in_tx(
							$conn,
							$batch_row,
							$job_row,
							$canonical_check,
							$all_posts,
							$articles,
							$now
						);
						$post_commit = array(
							'type'            => 'completed',
							'post_id'         => (int) ( $res['post_id'] ?? 0 ),
							'article_id'      => (int) ( $res['article_id'] ?? 0 ),
							'job_id'          => (int) $job_row['id'],
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
						);
						return $res;
					}

					$post_count = count( $all_posts );
					if ( $post_count === 1 && $this->is_valid_draft_candidate( $all_posts[0], $job_row, $batch_user_id ) ) {
						$adopted_pid        = (int) $all_posts[0]['ID'];
						$adopted_article_id = $articles->adopt_draft_into_caller_tx(
							$all_posts[0],
							$job_token,
							$batch_user_id,
							$keyword,
							(int) $job_row['id'],
							isset( $job_row['keyword_id'] ) && $job_row['keyword_id'] !== null ? (int) $job_row['keyword_id'] : null,
							null,
							$conn
						);

						$jobs_table       = Database::table_name( 'jobs' );
						$conn->last_error = '';
						$upd              = $conn->update(
							$jobs_table,
							array(
								'status'      => self::STATUS_COMPLETED,
								'article_id'  => $adopted_article_id,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => null,
								'last_error'  => null,
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $job_row['id'] ),
							array( '%s', '%d', null, null, null, null, '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed marking stale draft recovery completed' );

						BatchRepository::recalculate_and_sync_batch_in_tx(
							$conn,
							(int) $batch_row['id'],
							(string) $batch_row['status'],
							$now
						);

						$post_commit = array(
							'type'            => 'completed',
							'post_id'         => $adopted_pid,
							'article_id'      => $adopted_article_id,
							'job_id'          => (int) $job_row['id'],
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => array(),
						);

						return array(
							'tx_action'  => 'COMMIT',
							'ok'         => true,
							'status'     => 'completed_adopted',
							'article_id' => $adopted_article_id,
							'post_id'    => $adopted_pid,
						);
					}

					if ( $post_count >= 1 ) {
						$q_res = $this->mark_job_quarantined_in_tx(
							$conn,
							$batch_row,
							$job_row,
							'recovery_ambiguous_draft',
							__( 'Stale job recovery detected duplicate or ambiguous WordPress posts; quarantined safely.', 'archondigital-autoblog' ),
							$now
						);
						if ( $q_res['tx_action'] === 'COMMIT' ) {
							$q_ids = array();
							foreach ( $all_posts as $ap ) {
								if ( ! empty( $ap['ID'] ) ) {
									$q_ids[] = (int) $ap['ID'];
								}
							}
							$post_commit = array(
								'type'   => 'quarantined',
								'reason' => 'recovery_ambiguous_draft',
								'ids'    => $q_ids,
							);
						}
						return $q_res;
					}

					// 0 drafts found: cancel if batch cancelling/cancelled, else re-queue or fail on max_attempts.
					$jobs_table = Database::table_name( 'jobs' );
					if ( in_array( (string) $batch_row['status'], array( BatchRepository::STATUS_CANCELLING, BatchRepository::STATUS_CANCELLED ), true ) ) {
						$conn->last_error = '';
						$upd              = $conn->update(
							$jobs_table,
							array(
								'status'      => self::STATUS_CANCELLED,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => null,
								'last_error'  => null,
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $job_row['id'] ),
							array( '%s', null, null, null, null, '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed cancelling stale job' );
						BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $batch_row['id'], (string) $batch_row['status'], $now );
						return array(
							'tx_action' => 'COMMIT',
							'ok'        => true,
							'status'    => 'cancelled',
						);
					}

					$can_requeue      = (int) $job_row['attempts'] < (int) $job_row['max_attempts'];
					$new_status       = $can_requeue ? self::STATUS_QUEUED : self::STATUS_FAILED;
					$err_code         = $can_requeue ? 'stale_lock_recovered' : 'stale_max_attempts';
					$err_msg          = $can_requeue
						? __( 'Recovered from stale worker lease; queued for retry.', 'archondigital-autoblog' )
						: __( 'Stale worker lease timed out at maximum attempts.', 'archondigital-autoblog' );
					$finished         = $can_requeue ? null : $now;
					$conn->last_error = '';
					$upd              = $conn->update(
						$jobs_table,
						array(
							'status'      => $new_status,
							'locked_by'   => null,
							'locked_at'   => null,
							'error_code'  => $err_code,
							'last_error'  => $err_msg,
							'finished_at' => $finished,
							'updated_at'  => $now,
						),
						array( 'id' => (int) $job_row['id'] ),
						array( '%s', null, null, '%s', '%s', $finished !== null ? '%s' : null, '%s' ),
						array( '%d' )
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed resetting stale job' );
					BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $batch_row['id'], (string) $batch_row['status'], $now );

					return array(
						'tx_action' => 'COMMIT',
						'ok'        => true,
						'status'    => $can_requeue ? 'requeued' : 'failed_max_attempts',
					);
				},
				$db
			);

			if ( ! empty( $phase3['committed'] ) && is_array( $post_commit ) ) {
				if ( $post_commit['type'] === 'completed' ) {
					$articles->apply_post_commit_draft_metadata_and_taxonomies(
						(int) $post_commit['post_id'],
						(int) $post_commit['article_id'],
						array(),
						(int) $post_commit['job_id'],
						(string) $post_commit['keyword'],
						(string) $post_commit['mode']
					);
					if ( ! empty( $post_commit['extra_draft_ids'] ) ) {
						self::log_duplicate_late_draft_warning(
							$batch_id,
							(int) $post_commit['job_id'],
							(int) $post_commit['post_id'],
							$post_commit['extra_draft_ids']
						);
					}
				} elseif ( $post_commit['type'] === 'quarantined' ) {
					self::apply_quarantine_reason_meta_post_commit( $post_commit['ids'], (string) $post_commit['reason'] );
				}
			}

			$st = (string) ( $phase3['status'] ?? '' );
			if ( $st === 'completed' || $st === 'completed_adopted' ) {
				$stats['completed']++;
			} elseif ( $st === self::STATUS_QUARANTINED ) {
				$stats['quarantined']++;
			} elseif ( $st === 'article_ownership_conflict' ) {
				$stats['conflicts']++;
			} elseif ( $st === 'cancelled' ) {
				$stats['cancelled']++;
			} elseif ( $st === 'requeued' || $st === 'failed_max_attempts' ) {
				$stats['recovered']++;
			}
		}

		return $stats;
	}

	/**
	 * Post-commit helper: mark `_adab_quarantine_reason` meta on ambiguous drafts without deleting.
	 *
	 * @param int[] $post_ids
	 */
	public static function apply_quarantine_reason_meta_post_commit( array $post_ids, string $reason ): void {
		if ( ! function_exists( 'update_post_meta' ) ) {
			return;
		}
		foreach ( $post_ids as $pid ) {
			$pid = (int) $pid;
			if ( $pid > 0 ) {
				update_post_meta( $pid, ArticleRepository::META_QUARANTINE_REASON, sanitize_key( $reason ) );
			}
		}
	}

	/**
	 * Post-commit warning logger for extra late WP drafts preserved alongside canonical draft.
	 *
	 * @param int[] $extra_draft_ids
	 */
	public static function log_duplicate_late_draft_warning(
		int $batch_id,
		int $job_id,
		int $canonical_post_id,
		array $extra_draft_ids
	): void {
		$ids = array_values( array_filter( array_map( 'intval', $extra_draft_ids ), static function ( int $v ): bool { return $v > 0; } ) );
		if ( empty( $ids ) ) {
			return;
		}
		try {
			\ArchonDigital\AutoBlog\Logging\Logger::warning(
				'bulk',
				'duplicate_late_wp_draft',
				array(
					'batch_id'          => $batch_id,
					'job_id'            => $job_id,
					'canonical_post_id' => $canonical_post_id,
					'extra_post_ids'    => $ids,
				)
			);
		} catch ( \Throwable $e ) {
			error_log(
				sprintf(
					'[adab:bulk:duplicate_late_wp_draft] batch_id=%d job_id=%d canonical_post_id=%d extra=%s',
					$batch_id,
					$job_id,
					$canonical_post_id,
					implode( ',', $ids )
				)
			); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
