<?php
/**
 * Persistence and aggregate synchronization for `adab_batches` (Stage 5).
 *
 * Invariants:
 * - Batch creation validates Premium capability/token upstream and atomically
 *   inserts `adab_batches` + 1 `adab_jobs` row per unique keyword with unified
 *   `idempotency_key = hash('sha256', 'adab_job_v5|' . $batch_id . '|' . $keyword_hash)`.
 * - Aggregate counter and state transitions (`recalculate_and_sync_batch_in_tx()`)
 *   execute strictly inside an active Parent-First InnoDB transaction (`FOR UPDATE`).
 * - H-06 Cancel integrity: `cancelling` transitions to `cancelled` ONLY when
 *   `processing_jobs === 0 && queued_jobs === 0`, even if the final active job
 *   ended as `failed` or `quarantined`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class BatchRepository {

	public const STATUS_PENDING               = 'pending';
	public const STATUS_RUNNING               = 'running';
	public const STATUS_PAUSED                = 'paused';
	public const STATUS_CANCELLING            = 'cancelling';
	public const STATUS_CANCELLED             = 'cancelled';
	public const STATUS_COMPLETED             = 'completed';
	public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

	public const ALL_STATUSES = array(
		self::STATUS_PENDING,
		self::STATUS_RUNNING,
		self::STATUS_PAUSED,
		self::STATUS_CANCELLING,
		self::STATUS_CANCELLED,
		self::STATUS_COMPLETED,
		self::STATUS_COMPLETED_WITH_ERRORS,
	);

	public const ACTIVE_STATUSES = array(
		self::STATUS_PENDING,
		self::STATUS_RUNNING,
		self::STATUS_CANCELLING,
	);

	public const TERMINAL_STATUSES = array(
		self::STATUS_COMPLETED,
		self::STATUS_COMPLETED_WITH_ERRORS,
		self::STATUS_CANCELLED,
	);

	public static function job_idempotency_key( int $batch_id, string $keyword_hash ): string {
		return hash( 'sha256', 'adab_job_v5|' . $batch_id . '|' . strtolower( trim( $keyword_hash ) ) );
	}

	/**
	 * Create a batch and its queued child jobs inside an atomic InnoDB transaction.
	 *
	 * @return array<string,mixed> Created batch row.
	 * @throws \RuntimeException On SQL error.
	 */
	public function create_with_jobs( BulkRequest $request, int $user_id, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( ! is_object( $conn ) ) {
			throw new \RuntimeException( 'Database connection unavailable.' );
		}
		if ( BatchTxExecutor::current_depth() > 0 ) {
			throw new \LogicException( 'Cannot create batch inside an open transaction.' );
		}

		$batches_table = Database::table_name( 'batches' );
		$jobs_table    = Database::table_name( 'jobs' );
		$now           = Database::now_utc();
		$settings_json = wp_json_encode( $request->batch_settings() );
		$total_jobs    = count( $request->items );

		$conn->last_error = '';
		$started          = $conn->query( 'START TRANSACTION' );
		if ( $started === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
			throw new \RuntimeException( 'Failed starting batch creation transaction.' );
		}

		try {
			$conn->last_error = '';
			$ok_batch         = $conn->insert(
				$batches_table,
				array(
					'user_id'        => max( 0, $user_id ),
					'name'           => $request->batch_name,
					'status'         => self::STATUS_PENDING,
					'total_jobs'     => $total_jobs,
					'completed_jobs' => 0,
					'failed_jobs'    => 0,
					'cancelled_jobs' => 0,
					'settings_json'  => is_string( $settings_json ) ? $settings_json : '{}',
					'created_at'     => $now,
					'updated_at'     => $now,
				),
				array( '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			BatchTxExecutor::assert_sql_ok( $conn, $ok_batch, 'Failed inserting batch row' );

			$batch_id = (int) $conn->insert_id;
			if ( $batch_id <= 0 ) {
				throw new \RuntimeException( 'Batch insert did not yield an auto-increment ID.' );
			}

			foreach ( $request->items as $item ) {
				$idem_key = self::job_idempotency_key( $batch_id, $item['keyword_hash'] );
				$job_payload_arr = array(
					'keyword'         => $item['keyword'],
					'keyword_hash'    => $item['keyword_hash'],
					'topic'           => $item['topic'],
					'language'        => $request->language,
					'length'          => $request->length,
					'style'           => $request->style,
					'audience'        => $request->audience,
					'generation_mode' => $request->generation_mode,
					'search_depth'    => $request->search_depth,
					'max_results'     => $request->max_results,
					'time_range'      => $request->time_range,
				);
				if ( $request->approved_prompt_id !== null && is_array( $request->approved_prompt_snapshot ) ) {
					$job_payload_arr['approved_prompt_id']       = $request->approved_prompt_id;
					$job_payload_arr['approved_snapshot_hash']   = $request->approved_snapshot_hash;
					$job_payload_arr['approved_prompt_snapshot'] = $request->approved_prompt_snapshot;
				}
				$payload = wp_json_encode( $job_payload_arr );

				$conn->last_error = '';
				$ok_job           = $conn->insert(
					$jobs_table,
					array(
						'batch_id'        => $batch_id,
						'keyword_id'      => null,
						'article_id'      => null,
						'idempotency_key' => $idem_key,
						'status'          => JobRepository::STATUS_QUEUED,
						'priority'        => 0,
						'attempts'        => 0,
						'max_attempts'    => 3,
						'locked_by'       => null,
						'locked_at'       => null,
						'error_code'      => null,
						'last_error'      => null,
						'payload_json'    => is_string( $payload ) ? $payload : '{}',
						'created_at'      => $now,
						'updated_at'      => $now,
					),
					array( '%d', null, null, '%s', '%s', '%d', '%d', '%d', null, null, null, null, '%s', '%s', '%s' )
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				BatchTxExecutor::assert_sql_ok( $conn, $ok_job, 'Failed inserting bulk job row' );
				if ( (int) $conn->insert_id <= 0 ) {
					throw new \RuntimeException( 'Bulk job insert did not yield an ID.' );
				}
			}

			$conn->last_error = '';
			$committed        = $conn->query( 'COMMIT' );
			if ( $committed === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
				throw new \RuntimeException( 'Failed committing batch creation transaction.' );
			}
		} catch ( \Throwable $e ) {
			$conn->last_error = '';
			$conn->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$conn->last_error = '';
			throw $e;
		}

		$created = $this->find_by_id( $batch_id, $conn );
		if ( $created === null ) {
			throw new \RuntimeException( 'Newly created batch could not be reloaded.' );
		}
		return $created;
	}

	/**
	 * Recalculate `adab_batches` aggregate counts and resolve target status
	 * inside an ALREADY-LOCKED Parent-First InnoDB transaction.
	 *
	 * @return array{
	 *   status:string,
	 *   total_jobs:int,
	 *   completed_jobs:int,
	 *   failed_jobs:int,
	 *   cancelled_jobs:int,
	 *   queued_jobs:int,
	 *   processing_jobs:int,
	 *   quarantined_jobs:int
	 * }
	 */
	public static function recalculate_and_sync_batch_in_tx(
		object $conn,
		int $batch_id,
		string $current_batch_status,
		?string $now_utc = null
	): array {
		$jobs_table    = Database::table_name( 'jobs' );
		$batches_table = Database::table_name( 'batches' );
		$now           = $now_utc ?? Database::now_utc();

		$conn->last_error = '';
		$rows             = $conn->get_results(
			$conn->prepare(
				"SELECT status, COUNT(*) AS cnt
				 FROM {$jobs_table}
				 WHERE batch_id = %d
				 GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id
			),
			ARRAY_A
		);
		BatchTxExecutor::assert_sql_ok( $conn, $rows, 'Failed reading batch job aggregate counts' );

		$counts = array(
			JobRepository::STATUS_QUEUED      => 0,
			JobRepository::STATUS_PROCESSING  => 0,
			JobRepository::STATUS_COMPLETED   => 0,
			JobRepository::STATUS_FAILED      => 0,
			JobRepository::STATUS_CANCELLED   => 0,
			JobRepository::STATUS_QUARANTINED => 0,
		);

		$total_jobs = 0;
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$st  = isset( $row['status'] ) ? (string) $row['status'] : '';
				$cnt = isset( $row['cnt'] ) ? max( 0, (int) $row['cnt'] ) : 0;
				$total_jobs += $cnt;
				if ( array_key_exists( $st, $counts ) ) {
					$counts[ $st ] = $cnt;
				}
			}
		}

		$queued_jobs      = $counts[ JobRepository::STATUS_QUEUED ];
		$processing_jobs  = $counts[ JobRepository::STATUS_PROCESSING ];
		$completed_jobs   = $counts[ JobRepository::STATUS_COMPLETED ];
		$failed_only      = $counts[ JobRepository::STATUS_FAILED ];
		$quarantined_jobs = $counts[ JobRepository::STATUS_QUARANTINED ];
		$failed_jobs      = $failed_only + $quarantined_jobs;
		$cancelled_jobs   = $counts[ JobRepository::STATUS_CANCELLED ];

		$new_status = $current_batch_status;
		if ( $queued_jobs === 0 && $processing_jobs === 0 ) {
			if ( in_array( $current_batch_status, array( self::STATUS_CANCELLING, self::STATUS_CANCELLED ), true ) ) {
				// H-06: cancelling -> cancelled once processing==0 && queued==0,
				// even when the last processing job ended failed or quarantined.
				$new_status = self::STATUS_CANCELLED;
			} elseif ( $total_jobs > 0 && $cancelled_jobs === $total_jobs ) {
				$new_status = self::STATUS_CANCELLED;
			} elseif ( $failed_jobs > 0 ) {
				$new_status = self::STATUS_COMPLETED_WITH_ERRORS;
			} else {
				$new_status = self::STATUS_COMPLETED;
			}
		} else {
			if ( $current_batch_status === self::STATUS_CANCELLING ) {
				$new_status = self::STATUS_CANCELLING;
			} elseif ( $current_batch_status === self::STATUS_PAUSED ) {
				$new_status = self::STATUS_PAUSED;
			} elseif ( $current_batch_status === self::STATUS_CANCELLED ) {
				$new_status = self::STATUS_CANCELLED;
			} elseif ( in_array( $current_batch_status, array( self::STATUS_COMPLETED, self::STATUS_COMPLETED_WITH_ERRORS ), true ) ) {
				$new_status = $current_batch_status;
			} elseif ( $current_batch_status === self::STATUS_RUNNING ) {
				$new_status = self::STATUS_RUNNING;
			} elseif ( $processing_jobs > 0 || $completed_jobs > 0 || $failed_jobs > 0 || $cancelled_jobs > 0 ) {
				$new_status = self::STATUS_RUNNING;
			} else {
				$new_status = self::STATUS_PENDING;
			}
		}

		$conn->last_error = '';
		$updated          = $conn->update(
			$batches_table,
			array(
				'status'         => $new_status,
				'total_jobs'     => $total_jobs,
				'completed_jobs' => $completed_jobs,
				'failed_jobs'    => $failed_jobs,
				'cancelled_jobs' => $cancelled_jobs,
				'updated_at'     => $now,
			),
			array( 'id' => $batch_id ),
			array( '%s', '%d', '%d', '%d', '%d', '%s' ),
			array( '%d' )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		BatchTxExecutor::assert_sql_ok( $conn, $updated, 'Failed updating batch aggregates' );

		return array(
			'status'           => $new_status,
			'total_jobs'       => $total_jobs,
			'completed_jobs'   => $completed_jobs,
			'failed_jobs'      => $failed_jobs,
			'cancelled_jobs'   => $cancelled_jobs,
			'queued_jobs'      => $queued_jobs,
			'processing_jobs'  => $processing_jobs,
			'quarantined_jobs' => $quarantined_jobs,
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_id( int $batch_id, ?object $db = null ): ?array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $batch_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'batches' ) ) {
			return null;
		}

		$table = Database::table_name( 'batches' );
		$row   = $conn->get_row(
			$conn->prepare(
				"SELECT id, user_id, name, status, total_jobs, completed_jobs, failed_jobs, cancelled_jobs, settings_json, created_at, updated_at
				 FROM {$table}
				 WHERE id = %d
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * List batches scoped by user (or all for manage_adab_settings) with pagination.
	 *
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int}
	 */
	public function paginate( ?int $user_id = null, int $page = 1, int $per_page = 20, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( 50, $per_page ) );

		if ( ! is_object( $conn ) || ! Database::table_exists( 'batches' ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		$table = Database::table_name( 'batches' );
		if ( $user_id !== null && $user_id > 0 ) {
			$total = (int) $conn->get_var(
				$conn->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$user_id
				)
			);
			$offset = ( $page - 1 ) * $per_page;
			$items  = $conn->get_results(
				$conn->prepare(
					"SELECT id, user_id, name, status, total_jobs, completed_jobs, failed_jobs, cancelled_jobs, settings_json, created_at, updated_at
					 FROM {$table}
					 WHERE user_id = %d
					 ORDER BY id DESC
					 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$user_id,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			$total  = (int) $conn->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$offset = ( $page - 1 ) * $per_page;
			$items  = $conn->get_results(
				$conn->prepare(
					"SELECT id, user_id, name, status, total_jobs, completed_jobs, failed_jobs, cancelled_jobs, settings_json, created_at, updated_at
					 FROM {$table}
					 ORDER BY id DESC
					 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$per_page,
					$offset
				),
				ARRAY_A
			);
		}

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		return array(
			'items'       => is_array( $items ) ? $items : array(),
			'total'       => $total,
			'page'        => min( $page, $total_pages ),
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Fetch active batch IDs (`pending`, `running`, `cancelling`) for cron re-arming.
	 *
	 * @return int[]
	 */
	public function active_batch_ids( ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( ! is_object( $conn ) || ! Database::table_exists( 'batches' ) ) {
			return array();
		}

		$table = Database::table_name( 'batches' );
		$ids   = $conn->get_col(
			"SELECT id FROM {$table} WHERE status IN ('pending', 'running', 'cancelling') ORDER BY id ASC" // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'intval', $ids ), static function ( int $v ): bool { return $v > 0; } ) );
	}
}
