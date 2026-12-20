<?php
/**
 * Single-job-per-tick Batch Worker and Watchdog executor (Stage 5).
 *
 * Implements K-05 (Gate A, Gate B, Gate C, Quarantine Gate C, non-destructive
 * lost-lease draft preservation), K-06 (advisory lock, 60..180s locked backoff,
 * pre-HTTP watchdog), K-07 (execution budget preflight), H-06 (cancel-safe
 * claims & completion), and Final Closure worker shutdown on indeterminate TX.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Publishing\PublishingService;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;

defined( 'ABSPATH' ) || exit;

final class BatchWorker {

	/** @var BatchRepository */
	private $batches;

	/** @var JobRepository */
	private $jobs;

	/** @var ArticleRepository */
	private $articles;

	/** @var GenerationService */
	private $generation;

	/** @var ProviderConfigRepository */
	private $provider_cfg;

	/** @var ResearchConfigRepository */
	private $research_cfg;

	/** @var FeatureManager */
	private $features;

	/** @var object|null */
	private $db;

	/** @var callable|null */
	private $before_gate_b_hook;

	/** @var callable|null */
	private $before_gate_c_hook;

	public function __construct(
		?BatchRepository $batches = null,
		?JobRepository $jobs = null,
		?ArticleRepository $articles = null,
		?GenerationService $generation = null,
		?ProviderConfigRepository $provider_cfg = null,
		?ResearchConfigRepository $research_cfg = null,
		?FeatureManager $features = null,
		?object $db = null,
		?callable $before_gate_b_hook = null,
		?callable $before_gate_c_hook = null
	) {
		$this->articles           = $articles ?? new ArticleRepository();
		$this->batches            = $batches ?? new BatchRepository();
		$this->jobs               = $jobs ?? new JobRepository();
		$this->generation         = $generation ?? new GenerationService( null, null, $this->articles );
		$this->provider_cfg       = $provider_cfg ?? new ProviderConfigRepository();
		$this->research_cfg       = $research_cfg ?? new ResearchConfigRepository();
		$this->features           = $features ?? new FeatureManager();
		$this->db                 = $db;
		$this->before_gate_b_hook = $before_gate_b_hook;
		$this->before_gate_c_hook = $before_gate_c_hook;
	}

	/**
	 * Process at most ONE queued job for a batch (plus stale recovery first).
	 *
	 * @param array<string,mixed> $preflight_context Optional overrides for K-07 tests.
	 * @return array<string,mixed>
	 */
	public function process_batch_step( int $batch_id, string $trigger = 'cron', array $preflight_context = array() ): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( $batch_id <= 0 || ! is_object( $conn ) ) {
			return array( 'ok' => false, 'status' => 'invalid_batch' );
		}

		if ( ! $this->features->is_available( 'bulk_generation' ) || ! $this->features->is_available( 'batch_processing' ) ) {
			return array(
				'ok'     => false,
				'status' => 'feature_unavailable',
			);
		}

		if ( BatchTxExecutor::is_connection_poisoned( $conn ) ) {
			return array(
				'ok'              => false,
				'status'          => 'tx_state_indeterminate',
				'shutdown_worker' => true,
			);
		}

		$batch_snapshot = $this->batches->find_by_id( $batch_id, $conn );
		if ( $batch_snapshot === null ) {
			return array( 'ok' => false, 'status' => 'batch_not_found' );
		}

		$preflight = $this->evaluate_batch_preflight( $batch_snapshot, $preflight_context );

		$lock_name = 'adab_bw_' . sha1( (string) $batch_id );
		$conn->last_error = '';
		$locked    = (int) $conn->get_var( $conn->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $locked !== 1 ) {
			if ( in_array( (string) $batch_snapshot['status'], BatchRepository::ACTIVE_STATUSES, true ) ) {
				$counts = $this->jobs->list_for_batch( $batch_id, 1, 1, $conn )['counts'] ?? array();
				$pending_work = ( (int) ( $counts[ JobRepository::STATUS_QUEUED ] ?? 0 ) )
					+ ( (int) ( $counts[ JobRepository::STATUS_PROCESSING ] ?? 0 ) );
				if ( $pending_work > 0 && $trigger === 'cron' ) {
					BatchCronDispatcher::schedule_locked_backoff( $batch_id, $preflight['effective_stale_threshold'] );
				}
			}
			return array(
				'ok'     => false,
				'status' => 'skipped_locked',
			);
		}

		try {
			$batch = $this->batches->find_by_id( $batch_id, $conn );
			if ( $batch === null ) {
				return array( 'ok' => false, 'status' => 'batch_not_found' );
			}

			$batch_status = (string) $batch['status'];
			if ( $batch_status === BatchRepository::STATUS_PAUSED || in_array( $batch_status, BatchRepository::TERMINAL_STATUSES, true ) ) {
				BatchCronDispatcher::clear_batch_cron_events( $batch_id );
				return array(
					'ok'           => true,
					'status'       => 'batch_' . $batch_status,
					'batch_status' => $batch_status,
				);
			}

			// 1. Always recover stale processing jobs before claiming any new queued job.
			$recovery_id = 'rec_' . bin2hex( random_bytes( 8 ) );
			$this->jobs->recover_stale_jobs_for_batch(
				$batch_id,
				$preflight['effective_stale_threshold'],
				$recovery_id,
				$this->articles,
				$conn
			);

			$batch = $this->batches->find_by_id( $batch_id, $conn );
			if ( $batch === null ) {
				return array( 'ok' => false, 'status' => 'batch_not_found' );
			}

			$batch_status = (string) $batch['status'];
			if ( $batch_status === BatchRepository::STATUS_PAUSED || in_array( $batch_status, BatchRepository::TERMINAL_STATUSES, true ) ) {
				BatchCronDispatcher::clear_batch_cron_events( $batch_id );
				return array(
					'ok'           => true,
					'status'       => 'batch_' . $batch_status,
					'batch_status' => $batch_status,
				);
			}

			// H-06: cancelling batch never claims new queued jobs; if queued remain, cancel them now.
			if ( $batch_status === BatchRepository::STATUS_CANCELLING ) {
				$cancel_sync = BatchTxExecutor::run_parent_first_tx(
					$batch_id,
					static function ( object $tx_conn, array $b_row ): array {
						$now        = Database::now_utc();
						$jobs_table = Database::table_name( 'jobs' );
						$tx_conn->last_error = '';
						$upd = $tx_conn->query(
							$tx_conn->prepare(
								"UPDATE {$jobs_table}
								 SET status = %s, locked_by = NULL, locked_at = NULL, finished_at = %s, updated_at = %s
								 WHERE batch_id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								JobRepository::STATUS_CANCELLED,
								$now,
								$now,
								(int) $b_row['id'],
								JobRepository::STATUS_QUEUED
							)
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed cancelling queued jobs during cancelling state' );
						$sync = BatchRepository::recalculate_and_sync_batch_in_tx(
							$tx_conn,
							(int) $b_row['id'],
							BatchRepository::STATUS_CANCELLING,
							$now
						);
						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => true,
							'status'       => $sync['status'],
							'batch_status' => $sync['status'],
						);
					},
					$conn
				);
				if ( ( $cancel_sync['batch_status'] ?? '' ) === BatchRepository::STATUS_CANCELLED ) {
					BatchCronDispatcher::clear_batch_cron_events( $batch_id );
				}
				return array(
					'ok'           => true,
					'status'       => (string) ( $cancel_sync['batch_status'] ?? BatchRepository::STATUS_CANCELLING ),
					'batch_status' => (string) ( $cancel_sync['batch_status'] ?? BatchRepository::STATUS_CANCELLING ),
				);
			}

			// 2. K-07 PHP execution budget preflight BEFORE claiming a job.
			if ( ! $preflight['ok'] ) {
				if ( $trigger === 'cron' ) {
					BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
				}
				return array(
					'ok'        => false,
					'status'    => $preflight['verdict'],
					'reason'    => $preflight['reason'],
					'preflight' => $preflight,
				);
			}

			// 3. Gate A: Claim 1 queued job inside Parent-First TX (or reconcile pre-existing canonical/draft).
			$worker_id           = 'w_' . bin2hex( random_bytes( 12 ) );
			$gate_a_post_commit  = null;
			$gate_a              = BatchTxExecutor::run_parent_first_tx(
				$batch_id,
				function ( object $tx_conn, array $b_row, ?int $cid ) use ( $batch_id, $worker_id, &$gate_a_post_commit ): array {
					$b_status = (string) $b_row['status'];
					if ( ! in_array( $b_status, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true ) ) {
						return array(
							'tx_action'    => 'ROLLBACK',
							'ok'           => false,
							'status'       => 'batch_' . $b_status,
							'batch_status' => $b_status,
						);
					}

					$now        = Database::now_utc();
					$jobs_table = Database::table_name( 'jobs' );
					$tx_conn->last_error = '';
					$job_row    = $tx_conn->get_row(
						$tx_conn->prepare(
							"SELECT * FROM {$jobs_table}
							 WHERE batch_id = %d AND status = %s
							 ORDER BY priority DESC, id ASC
							 LIMIT 1
							 FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$batch_id,
							JobRepository::STATUS_QUEUED
						),
						ARRAY_A
					);
					if ( isset( $tx_conn->last_error ) && $tx_conn->last_error !== '' ) {
						throw new \RuntimeException( 'Failed locking next queued job.' );
					}

					if ( ! is_array( $job_row ) ) {
						$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, $batch_id, $b_status, $now );
						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => true,
							'status'       => 'no_queued_jobs',
							'batch_status' => $sync['status'],
						);
					}

					$batch_user_id = (int) ( $b_row['user_id'] ?? 0 );
					$job_id        = (int) $job_row['id'];
					$job_token     = (string) $job_row['idempotency_key'];
					$payload       = json_decode( (string) ( $job_row['payload_json'] ?? '{}' ), true );
					$keyword       = is_array( $payload ) && isset( $payload['keyword'] ) ? (string) $payload['keyword'] : '';
					$mode          = is_array( $payload ) && isset( $payload['generation_mode'] ) ? (string) $payload['generation_mode'] : GenerationRequest::MODE_AI_ONLY;

					// Canonical check before touching AI APIs.
					$canonical = $this->jobs->check_canonical_article_in_tx( $tx_conn, $job_row, $batch_user_id, null );
					if ( $canonical['status'] === 'conflict' ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					$all_posts      = $this->articles->find_all_wp_posts_by_token( $job_token, $tx_conn );
					$conflict_check = $this->jobs->check_all_token_posts_for_conflicts( $tx_conn, $all_posts, $job_row, $batch_user_id, $this->articles );
					if ( ! $conflict_check['ok'] ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					if ( $canonical['status'] === 'valid' ) {
						$res                = $this->jobs->reconcile_canonical_article_and_check_extras_in_tx(
							$tx_conn,
							$b_row,
							$job_row,
							$canonical,
							$all_posts,
							$this->articles,
							$now
						);
						$gate_a_post_commit = array(
							'type'            => 'completed',
							'post_id'         => (int) ( $res['post_id'] ?? 0 ),
							'article_id'      => (int) ( $res['article_id'] ?? 0 ),
							'job_id'          => $job_id,
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
						);
						return $res;
					}

					$post_count = count( $all_posts );
					if ( $post_count === 1 && $this->jobs->is_valid_draft_candidate( $all_posts[0], $job_row, $batch_user_id ) ) {
						$adopted_pid        = (int) $all_posts[0]['ID'];
						$adopted_article_id = $this->articles->adopt_draft_into_caller_tx(
							$all_posts[0],
							$job_token,
							$batch_user_id,
							$keyword,
							$job_id,
							isset( $job_row['keyword_id'] ) && $job_row['keyword_id'] !== null ? (int) $job_row['keyword_id'] : null,
							null,
							$tx_conn
						);

						$tx_conn->last_error = '';
						$upd                 = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => JobRepository::STATUS_COMPLETED,
								'article_id'  => $adopted_article_id,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => null,
								'last_error'  => null,
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => $job_id ),
							array( '%s', '%d', null, null, null, null, '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed adopting pre-existing WP draft in Gate A' );

						$sync               = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, $batch_id, $b_status, $now );
						$gate_a_post_commit = array(
							'type'            => 'completed',
							'post_id'         => $adopted_pid,
							'article_id'      => $adopted_article_id,
							'job_id'          => $job_id,
							'keyword'         => $keyword,
							'mode'            => $mode,
							'extra_draft_ids' => array(),
						);
						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => true,
							'status'       => 'completed_adopted_gate_a',
							'article_id'   => $adopted_article_id,
							'post_id'      => $adopted_pid,
							'batch_status' => $sync['status'],
						);
					}

					if ( $post_count >= 1 ) {
						$q_res = $this->jobs->mark_job_quarantined_in_tx(
							$tx_conn,
							$b_row,
							$job_row,
							'recovery_ambiguous_draft',
							__( 'Existing duplicate or ambiguous WordPress draft found before generation.', 'archondigital-autoblog' ),
							$now
						);
						if ( $q_res['tx_action'] === 'COMMIT' ) {
							$q_ids = array();
							foreach ( $all_posts as $ap ) {
								if ( ! empty( $ap['ID'] ) ) {
									$q_ids[] = (int) $ap['ID'];
								}
							}
							$gate_a_post_commit = array(
								'type'   => 'quarantined',
								'reason' => 'recovery_ambiguous_draft',
								'ids'    => $q_ids,
							);
						}
						return $q_res;
					}

					// Claim job for external HTTP execution.
					$new_attempts        = (int) $job_row['attempts'] + 1;
					$started_at          = ! empty( $job_row['started_at'] ) ? (string) $job_row['started_at'] : $now;
					$tx_conn->last_error = '';
					$claimed_upd         = $tx_conn->update(
						$jobs_table,
						array(
							'status'     => JobRepository::STATUS_PROCESSING,
							'attempts'   => $new_attempts,
							'locked_by'  => $worker_id,
							'locked_at'  => $now,
							'error_code' => null,
							'last_error' => null,
							'started_at' => $started_at,
							'updated_at' => $now,
						),
						array( 'id' => $job_id ),
						array( '%s', '%d', '%s', '%s', null, null, '%s', '%s' ),
						array( '%d' )
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					BatchTxExecutor::assert_sql_ok( $tx_conn, $claimed_upd, 'Failed claiming queued job in Gate A' );

					$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, $batch_id, $b_status, $now );

					$job_row['attempts']   = $new_attempts;
					$job_row['status']     = JobRepository::STATUS_PROCESSING;
					$job_row['locked_by']  = $worker_id;
					$job_row['locked_at']  = $now;
					$job_row['started_at'] = $started_at;

					return array(
						'tx_action'     => 'COMMIT',
						'ok'            => true,
						'status'        => 'claimed',
						'job'           => $job_row,
						'batch'         => $b_row,
						'batch_status'  => $sync['status'],
						'connection_id' => $cid,
					);
				},
				$conn
			);

			if ( ! empty( $gate_a['committed'] ) && is_array( $gate_a_post_commit ) ) {
				$this->run_post_commit_side_effects( $batch_id, $gate_a_post_commit );
			}

			if ( ( $gate_a['status'] ?? '' ) !== 'claimed' ) {
				$this->sync_cron_after_step( $batch_id, (string) ( $gate_a['batch_status'] ?? '' ), $trigger, $conn );
				return $gate_a;
			}

			$claimed_job   = $gate_a['job'];
			$claimed_batch = $gate_a['batch'];
			$claim_cid     = isset( $gate_a['connection_id'] ) ? (int) $gate_a['connection_id'] : null;
			$job_id        = (int) $claimed_job['id'];
			$job_token     = (string) $claimed_job['idempotency_key'];
			$batch_user_id = (int) ( $claimed_batch['user_id'] ?? 0 );

			// Arm watchdog pre-HTTP (at effective_stale_threshold + 15s >= 375s).
			BatchCronDispatcher::schedule_watchdog( $batch_id, $preflight['watchdog_delay_seconds'] );

			// 4. Execute Tavily + LLM OUTSIDE any DB transaction (0 retries, 0 fallback).
			$gen_request = $this->build_generation_request( $claimed_job );
			$gen_res     = $this->generation->generate_payload_for_job( $gen_request, $job_id );

			if ( ! $gen_res['ok'] ) {
				$fail_tx = BatchTxExecutor::run_job_scoped_tx(
					$batch_id,
					$job_id,
					static function ( object $tx_conn, array $b_row, array $j_row, ?int $cid ) use ( $worker_id, $claim_cid, $gen_res ): array {
						if ( ! self::worker_owns_lease( $j_row, $worker_id, $claim_cid, $cid ) ) {
							return array(
								'tx_action' => 'ROLLBACK',
								'ok'        => false,
								'status'    => 'lease_lost',
							);
						}

						$now        = Database::now_utc();
						$jobs_table = Database::table_name( 'jobs' );
						$tx_conn->last_error = '';
						$upd = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => JobRepository::STATUS_FAILED,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => substr( (string) $gen_res['error_code'], 0, 64 ),
								'last_error'  => substr( (string) $gen_res['message'], 0, 500 ),
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $j_row['id'] ),
							array( '%s', null, null, '%s', '%s', '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed marking failed generation job' );

						$sync = BatchRepository::recalculate_and_sync_batch_in_tx(
							$tx_conn,
							(int) $b_row['id'],
							(string) $b_row['status'],
							$now
						);

						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => false,
							'status'       => 'failed',
							'error_code'   => (string) $gen_res['error_code'],
							'message'      => (string) $gen_res['message'],
							'batch_status' => $sync['status'],
						);
					},
					$conn
				);

				if ( ! empty( $fail_tx['committed'] ) ) {
					$this->generation->record_job_usage_post_commit( $gen_res, $job_id, null );
					$this->sync_cron_after_step( $batch_id, (string) ( $fail_tx['batch_status'] ?? '' ), $trigger, $conn );
				}
				return $fail_tx;
			}

			if ( $this->before_gate_b_hook !== null ) {
				call_user_func( $this->before_gate_b_hook, $batch_id, $job_id, $worker_id );
			}

			// 5. Gate B: Post-LLM / Pre-wp_insert_post() verification & late-draft adoption.
			$gate_b_post_commit = null;
			$gate_b             = BatchTxExecutor::run_job_scoped_tx(
				$batch_id,
				$job_id,
				function ( object $tx_conn, array $b_row, array $j_row, ?int $cid ) use ( $worker_id, $claim_cid, $batch_user_id, $gen_request, $gen_res, &$gate_b_post_commit ): array {
					if ( ! self::worker_owns_lease( $j_row, $worker_id, $claim_cid, $cid ) ) {
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'lease_lost',
						);
					}

					$b_status = (string) $b_row['status'];
					if ( ! in_array( $b_status, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING, BatchRepository::STATUS_PAUSED, BatchRepository::STATUS_CANCELLING ), true ) ) {
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'batch_' . $b_status,
						);
					}

					$now       = Database::now_utc();
					$job_id    = (int) $j_row['id'];
					$job_token = (string) $j_row['idempotency_key'];

					$canonical = $this->jobs->check_canonical_article_in_tx( $tx_conn, $j_row, $batch_user_id, null );
					if ( $canonical['status'] === 'conflict' ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					$all_posts      = $this->articles->find_all_wp_posts_by_token( $job_token, $tx_conn );
					$conflict_check = $this->jobs->check_all_token_posts_for_conflicts( $tx_conn, $all_posts, $j_row, $batch_user_id, $this->articles );
					if ( ! $conflict_check['ok'] ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					if ( $canonical['status'] === 'valid' ) {
						$res                = $this->jobs->reconcile_canonical_article_and_check_extras_in_tx(
							$tx_conn,
							$b_row,
							$j_row,
							$canonical,
							$all_posts,
							$this->articles,
							$now
						);
						$gate_b_post_commit = array(
							'type'            => 'completed',
							'post_id'         => (int) ( $res['post_id'] ?? 0 ),
							'article_id'      => (int) ( $res['article_id'] ?? 0 ),
							'job_id'          => $job_id,
							'keyword'         => $gen_request->keyword,
							'mode'            => $gen_request->generation_mode,
							'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
						);
						return $res;
					}

					$post_count = count( $all_posts );
					if ( $post_count === 1 && $this->jobs->is_valid_draft_candidate( $all_posts[0], $j_row, $batch_user_id ) ) {
						$adopted_pid        = (int) $all_posts[0]['ID'];
						$adopted_article_id = $this->articles->adopt_draft_into_caller_tx(
							$all_posts[0],
							$job_token,
							$batch_user_id,
							$gen_request->keyword,
							$job_id,
							isset( $j_row['keyword_id'] ) && $j_row['keyword_id'] !== null ? (int) $j_row['keyword_id'] : null,
							$gen_res['research_context'] ?? null,
							$tx_conn
						);

						$jobs_table           = Database::table_name( 'jobs' );
						$tx_conn->last_error  = '';
						$upd                  = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => JobRepository::STATUS_COMPLETED,
								'article_id'  => $adopted_article_id,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => null,
								'last_error'  => null,
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => $job_id ),
							array( '%s', '%d', null, null, null, null, '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed adopting late WP draft at Gate B' );

						$sync               = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, (int) $b_row['id'], $b_status, $now );
						$gate_b_post_commit = array(
							'type'            => 'completed',
							'post_id'         => $adopted_pid,
							'article_id'      => $adopted_article_id,
							'job_id'          => $job_id,
							'keyword'         => $gen_request->keyword,
							'mode'            => $gen_request->generation_mode,
							'extra_draft_ids' => array(),
						);
						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => true,
							'status'       => 'completed_adopted_gate_b',
							'article_id'   => $adopted_article_id,
							'post_id'      => $adopted_pid,
							'batch_status' => $sync['status'],
						);
					}

					if ( $post_count >= 1 ) {
						$q_res = $this->jobs->mark_job_quarantined_in_tx(
							$tx_conn,
							$b_row,
							$j_row,
							'quarantine_duplicate_draft',
							__( 'Duplicate or ambiguous WordPress draft detected at Gate B; quarantined safely.', 'archondigital-autoblog' ),
							$now
						);
						if ( $q_res['tx_action'] === 'COMMIT' ) {
							$q_ids = array();
							foreach ( $all_posts as $ap ) {
								if ( ! empty( $ap['ID'] ) ) {
									$q_ids[] = (int) $ap['ID'];
								}
							}
							$gate_b_post_commit = array(
								'type'   => 'quarantined',
								'reason' => 'quarantine_duplicate_draft',
								'ids'    => $q_ids,
							);
						}
						return $q_res;
					}

					// All clear: 0 articles and 0 WP drafts -> proceed outside TX to wp_insert_post().
					return array(
						'tx_action' => 'ROLLBACK',
						'ok'        => true,
						'status'    => 'proceed_to_insert',
					);
				},
				$conn
			);

			if ( ! empty( $gate_b['committed'] ) && is_array( $gate_b_post_commit ) ) {
				$this->run_post_commit_side_effects( $batch_id, $gate_b_post_commit );
				if ( $gate_b_post_commit['type'] === 'completed' ) {
					$this->generation->record_job_usage_post_commit( $gen_res, $job_id, (int) $gate_b_post_commit['article_id'] );
				}
				$this->sync_cron_after_step( $batch_id, (string) ( $gate_b['batch_status'] ?? '' ), $trigger, $conn );
				return $gate_b;
			}

			if ( ( $gate_b['status'] ?? '' ) !== 'proceed_to_insert' ) {
				return $gate_b;
			}

			// 6. Create WordPress Draft OUTSIDE any DB transaction (never calls wp_delete_post()).
			$validated = $gen_res['validated'];
			try {
				$post_id = $this->articles->create_wp_draft_only(
					$validated + array( 'keyword' => $gen_request->keyword ),
					$job_token,
					$batch_user_id,
					$gen_request->generation_mode,
					$job_id,
					$worker_id
				);
			} catch ( ProviderException $e ) {
				$draft_err_tx = BatchTxExecutor::run_job_scoped_tx(
					$batch_id,
					$job_id,
					static function ( object $tx_conn, array $b_row, array $j_row, ?int $cid ) use ( $worker_id, $claim_cid, $e ): array {
						if ( ! self::worker_owns_lease( $j_row, $worker_id, $claim_cid, $cid ) ) {
							return array( 'tx_action' => 'ROLLBACK', 'ok' => false, 'status' => 'lease_lost' );
						}
						$now        = Database::now_utc();
						$jobs_table = Database::table_name( 'jobs' );
						$tx_conn->last_error = '';
						$upd = $tx_conn->update(
							$jobs_table,
							array(
								'status'      => JobRepository::STATUS_FAILED,
								'locked_by'   => null,
								'locked_at'   => null,
								'error_code'  => substr( $e->error_code(), 0, 64 ),
								'last_error'  => substr( $e->getMessage(), 0, 500 ),
								'finished_at' => $now,
								'updated_at'  => $now,
							),
							array( 'id' => (int) $j_row['id'] ),
							array( '%s', null, null, '%s', '%s', '%s', '%s' ),
							array( '%d' )
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed marking draft_insert_failed' );
						$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, (int) $b_row['id'], (string) $b_row['status'], $now );
						return array(
							'tx_action'    => 'COMMIT',
							'ok'           => false,
							'status'       => 'failed',
							'error_code'   => $e->error_code(),
							'batch_status' => $sync['status'],
						);
					},
					$conn
				);
				if ( ! empty( $draft_err_tx['committed'] ) ) {
					$this->generation->record_job_usage_post_commit( $gen_res, $job_id, null, 'persist_failed' );
					$this->sync_cron_after_step( $batch_id, (string) ( $draft_err_tx['batch_status'] ?? '' ), $trigger, $conn );
				}
				return $draft_err_tx;
			}

			if ( $this->before_gate_c_hook !== null ) {
				call_user_func( $this->before_gate_c_hook, $batch_id, $job_id, $worker_id, $post_id );
			}

			// 7. Gate C: Post-wp_insert_post() finalization inside Parent-First TX.
			$gate_c_post_commit = null;
			$gate_c             = BatchTxExecutor::run_job_scoped_tx(
				$batch_id,
				$job_id,
				function ( object $tx_conn, array $b_row, array $j_row, ?int $cid ) use ( $worker_id, $claim_cid, $batch_user_id, $post_id, $gen_request, $gen_res, $validated, &$gate_c_post_commit ): array {
					if ( ! self::worker_owns_lease( $j_row, $worker_id, $claim_cid, $cid ) ) {
						// K-05: NEVER delete the draft after losing lease; preserve metadata for Stale Recovery.
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'lease_lost_draft_preserved',
							'post_id'   => $post_id,
						);
					}

					$b_status = (string) $b_row['status'];
					if ( ! in_array( $b_status, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING, BatchRepository::STATUS_PAUSED, BatchRepository::STATUS_CANCELLING ), true ) ) {
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'batch_' . $b_status,
						);
					}

					$now       = Database::now_utc();
					$job_id    = (int) $j_row['id'];
					$job_token = (string) $j_row['idempotency_key'];

					$canonical = $this->jobs->check_canonical_article_in_tx( $tx_conn, $j_row, $batch_user_id, $post_id );
					if ( $canonical['status'] === 'conflict' ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					$all_posts      = $this->articles->find_all_wp_posts_by_token( $job_token, $tx_conn );
					$conflict_check = $this->jobs->check_all_token_posts_for_conflicts( $tx_conn, $all_posts, $j_row, $batch_user_id, $this->articles );
					if ( ! $conflict_check['ok'] ) {
						return array(
							'tx_action'  => 'ROLLBACK',
							'ok'         => false,
							'status'     => 'article_ownership_conflict',
							'error_code' => 'article_ownership_conflict',
						);
					}

					if ( $canonical['status'] === 'valid' ) {
						$res                = $this->jobs->reconcile_canonical_article_and_check_extras_in_tx(
							$tx_conn,
							$b_row,
							$j_row,
							$canonical,
							$all_posts,
							$this->articles,
							$now
						);
						$gate_c_post_commit = array(
							'type'            => 'completed',
							'post_id'         => (int) ( $res['post_id'] ?? 0 ),
							'article_id'      => (int) ( $res['article_id'] ?? 0 ),
							'job_id'          => $job_id,
							'user_id'         => $batch_user_id,
							'keyword'         => $gen_request->keyword,
							'mode'            => $gen_request->generation_mode,
							'validated'       => array(),
							'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
						);
						return $res;
					}

					if (
						count( $all_posts ) !== 1
						|| (int) $all_posts[0]['ID'] !== $post_id
						|| ! $this->jobs->is_valid_draft_candidate( $all_posts[0], $j_row, $batch_user_id )
					) {
						return array(
							'tx_action' => 'ROLLBACK',
							'ok'        => false,
							'status'    => 'need_quarantine',
						);
					}

					$change_note = isset( $gen_res['research_context'] ) && $gen_res['research_context'] !== null
						? 'Stage 5 Bulk Web Research generation'
						: 'Stage 5 Bulk AI generation';

					$article_id = $this->articles->insert_article_records_in_caller_tx(
						array(
							'idempotency_key' => $job_token,
							'title'           => (string) $validated['title'],
							'content'         => (string) $validated['content_html'],
							'excerpt'         => (string) $validated['excerpt'],
							'seo_title'       => (string) $validated['seo_title'],
							'seo_description' => (string) $validated['seo_description'],
						),
						$post_id,
						$batch_user_id,
						$change_note,
						$gen_res['research_context'] ?? null,
						$job_id,
						isset( $j_row['keyword_id'] ) && $j_row['keyword_id'] !== null ? (int) $j_row['keyword_id'] : null,
						$tx_conn
					);

					$jobs_table          = Database::table_name( 'jobs' );
					$tx_conn->last_error = '';
					$upd                 = $tx_conn->update(
						$jobs_table,
						array(
							'status'      => JobRepository::STATUS_COMPLETED,
							'article_id'  => $article_id,
							'locked_by'   => null,
							'locked_at'   => null,
							'error_code'  => null,
							'last_error'  => null,
							'finished_at' => $now,
							'updated_at'  => $now,
						),
						array( 'id' => $job_id ),
						array( '%s', '%d', null, null, null, null, '%s', '%s' ),
						array( '%d' )
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed marking completed bulk job at Gate C' );

					$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, (int) $b_row['id'], $b_status, $now );

					$gate_c_post_commit = array(
						'type'            => 'completed',
						'post_id'         => $post_id,
						'article_id'      => $article_id,
						'job_id'          => $job_id,
						'user_id'         => $batch_user_id,
						'keyword'         => $gen_request->keyword,
						'mode'            => $gen_request->generation_mode,
						'validated'       => $validated,
						'extra_draft_ids' => array(),
					);

					return array(
						'tx_action'    => 'COMMIT',
						'ok'           => true,
						'status'       => 'completed',
						'article_id'   => $article_id,
						'post_id'      => $post_id,
						'batch_status' => $sync['status'],
					);
				},
				$conn
			);

			// 8. Quarantine Gate C runs ONLY after rollback_verified + need_quarantine (NEVER on indeterminate TX).
			if (
				( $gate_c['tx_state'] ?? '' ) === BatchTxExecutor::STATE_ROLLBACK_VERIFIED
				&& ( $gate_c['status'] ?? '' ) === 'need_quarantine'
			) {
				$q_post_commit = null;
				$quarantine_tx = BatchTxExecutor::run_job_scoped_tx(
					$batch_id,
					$job_id,
					function ( object $tx_conn, array $b_row, array $j_row ) use ( $batch_user_id, $gen_request, $gen_res, &$q_post_commit ): array {
						if ( in_array( (string) $j_row['status'], JobRepository::TERMINAL_STATUSES, true ) ) {
							return array(
								'tx_action' => 'ROLLBACK',
								'ok'        => false,
								'status'    => 'already_terminal_' . $j_row['status'],
							);
						}

						$now       = Database::now_utc();
						$job_id    = (int) $j_row['id'];
						$job_token = (string) $j_row['idempotency_key'];

						$canonical = $this->jobs->check_canonical_article_in_tx( $tx_conn, $j_row, $batch_user_id, null );
						if ( $canonical['status'] === 'conflict' ) {
							return array(
								'tx_action'  => 'ROLLBACK',
								'ok'         => false,
								'status'     => 'article_ownership_conflict',
								'error_code' => 'article_ownership_conflict',
							);
						}

						$all_posts      = $this->articles->find_all_wp_posts_by_token( $job_token, $tx_conn );
						$conflict_check = $this->jobs->check_all_token_posts_for_conflicts( $tx_conn, $all_posts, $j_row, $batch_user_id, $this->articles );
						if ( ! $conflict_check['ok'] ) {
							return array(
								'tx_action'  => 'ROLLBACK',
								'ok'         => false,
								'status'     => 'article_ownership_conflict',
								'error_code' => 'article_ownership_conflict',
							);
						}

						if ( $canonical['status'] === 'valid' ) {
							$res           = $this->jobs->reconcile_canonical_article_and_check_extras_in_tx(
								$tx_conn,
								$b_row,
								$j_row,
								$canonical,
								$all_posts,
								$this->articles,
								$now
							);
							$q_post_commit = array(
								'type'            => 'completed',
								'post_id'         => (int) ( $res['post_id'] ?? 0 ),
								'article_id'      => (int) ( $res['article_id'] ?? 0 ),
								'job_id'          => $job_id,
								'user_id'         => $batch_user_id,
								'keyword'         => $gen_request->keyword,
								'mode'            => $gen_request->generation_mode,
								'validated'       => array(),
								'extra_draft_ids' => $res['extra_draft_ids'] ?? array(),
							);
							return $res;
						}

						$post_count = count( $all_posts );
						if ( $post_count === 0 ) {
							return $this->jobs->mark_job_quarantined_in_tx(
								$tx_conn,
								$b_row,
								$j_row,
								'draft_revalidation_missing',
								__( 'Created WordPress draft could not be re-located during Quarantine Gate C.', 'archondigital-autoblog' ),
								$now
							);
						}

						if ( $post_count === 1 && $this->jobs->is_valid_draft_candidate( $all_posts[0], $j_row, $batch_user_id ) ) {
							$adopted_pid        = (int) $all_posts[0]['ID'];
							$adopted_article_id = $this->articles->adopt_draft_into_caller_tx(
								$all_posts[0],
								$job_token,
								$batch_user_id,
								$gen_request->keyword,
								$job_id,
								isset( $j_row['keyword_id'] ) && $j_row['keyword_id'] !== null ? (int) $j_row['keyword_id'] : null,
								$gen_res['research_context'] ?? null,
								$tx_conn
							);
							$jobs_table          = Database::table_name( 'jobs' );
							$tx_conn->last_error = '';
							$upd                 = $tx_conn->update(
								$jobs_table,
								array(
									'status'      => JobRepository::STATUS_COMPLETED,
									'article_id'  => $adopted_article_id,
									'locked_by'   => null,
									'locked_at'   => null,
									'error_code'  => null,
									'last_error'  => null,
									'finished_at' => $now,
									'updated_at'  => $now,
								),
								array( 'id' => $job_id ),
								array( '%s', '%d', null, null, null, null, '%s', '%s' ),
								array( '%d' )
							); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
							BatchTxExecutor::assert_sql_ok( $tx_conn, $upd, 'Failed adopting draft in Quarantine Gate C' );
							$sync          = BatchRepository::recalculate_and_sync_batch_in_tx( $tx_conn, (int) $b_row['id'], (string) $b_row['status'], $now );
							$q_post_commit = array(
								'type'            => 'completed',
								'post_id'         => $adopted_pid,
								'article_id'      => $adopted_article_id,
								'job_id'          => $job_id,
								'user_id'         => $batch_user_id,
								'keyword'         => $gen_request->keyword,
								'mode'            => $gen_request->generation_mode,
								'validated'       => array(),
								'extra_draft_ids' => array(),
							);
							return array(
								'tx_action'    => 'COMMIT',
								'ok'           => true,
								'status'       => 'completed_adopted_quarantine_recheck',
								'article_id'   => $adopted_article_id,
								'post_id'      => $adopted_pid,
								'batch_status' => $sync['status'],
							);
						}

						$q_res = $this->jobs->mark_job_quarantined_in_tx(
							$tx_conn,
							$b_row,
							$j_row,
							'quarantine_duplicate_draft',
							__( 'Multiple or ambiguous WordPress drafts detected at Gate C; quarantined safely.', 'archondigital-autoblog' ),
							$now
						);
						if ( $q_res['tx_action'] === 'COMMIT' ) {
							$q_ids = array();
							foreach ( $all_posts as $ap ) {
								if ( ! empty( $ap['ID'] ) ) {
									$q_ids[] = (int) $ap['ID'];
								}
							}
							$q_post_commit = array(
								'type'   => 'quarantined',
								'reason' => 'quarantine_duplicate_draft',
								'ids'    => $q_ids,
							);
						}
						return $q_res;
					},
					$conn
				);

				if ( ! empty( $quarantine_tx['committed'] ) && is_array( $q_post_commit ) ) {
					$this->run_post_commit_side_effects( $batch_id, $q_post_commit );
					if ( $q_post_commit['type'] === 'completed' ) {
						$this->generation->record_job_usage_post_commit( $gen_res, $job_id, (int) $q_post_commit['article_id'] );
					}
				}
				$this->sync_cron_after_step( $batch_id, (string) ( $quarantine_tx['batch_status'] ?? '' ), $trigger, $conn );
				return $quarantine_tx;
			}

			// 9. Normal Gate C post-commit effects ONLY when committed === true.
			if ( ! empty( $gate_c['committed'] ) && is_array( $gate_c_post_commit ) ) {
				$this->run_post_commit_side_effects( $batch_id, $gate_c_post_commit );
				if ( $gate_c_post_commit['type'] === 'completed' ) {
					$this->generation->record_job_usage_post_commit( $gen_res, $job_id, (int) $gate_c_post_commit['article_id'] );
				}
				$this->sync_cron_after_step( $batch_id, (string) ( $gate_c['batch_status'] ?? '' ), $trigger, $conn );
			}

			return $gate_c;
		} catch ( TransactionIndeterminateException $e ) {
			// Final Closure: shutdown worker cleanly, zero +2s cron, zero post-commit effects.
			BatchTxExecutor::safe_log_tx_diagnostic( 'worker_shutdown_indeterminate', $batch_id, null, $e->getMessage() );
			return array(
				'ok'              => false,
				'status'          => 'tx_state_indeterminate',
				'error_code'      => 'tx_state_indeterminate',
				'shutdown_worker' => true,
				'message'         => $e->getMessage(),
			);
		} finally {
			try {
				$conn->last_error = '';
				$conn->query( $conn->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} catch ( \Throwable $e ) {
				$conn->last_error = '';
			}
		}
	}

	/**
	 * Watchdog handler: non-blocking lock, runs 3-phase stale recovery and
	 * re-arms process/watchdog cron only while active/cancelling work exists.
	 *
	 * @return array<string,mixed>
	 */
	public function run_watchdog( int $batch_id, array $preflight_context = array() ): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( $batch_id <= 0 || ! is_object( $conn ) || BatchTxExecutor::is_connection_poisoned( $conn ) ) {
			return array( 'ok' => false, 'status' => 'unavailable' );
		}

		$batch = $this->batches->find_by_id( $batch_id, $conn );
		if ( $batch === null ) {
			return array( 'ok' => false, 'status' => 'batch_not_found' );
		}

		$preflight = $this->evaluate_batch_preflight( $batch, $preflight_context );
		$lock_name = 'adab_bw_' . sha1( (string) $batch_id );
		$locked    = (int) $conn->get_var( $conn->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $locked !== 1 ) {
			if ( in_array( (string) $batch['status'], BatchRepository::ACTIVE_STATUSES, true ) ) {
				BatchCronDispatcher::schedule_watchdog( $batch_id, $preflight['watchdog_delay_seconds'] );
			}
			return array( 'ok' => false, 'status' => 'skipped_locked' );
		}

		try {
			$recovery = $this->jobs->recover_stale_jobs_for_batch(
				$batch_id,
				$preflight['effective_stale_threshold'],
				'wd_' . bin2hex( random_bytes( 8 ) ),
				$this->articles,
				$conn
			);

			$updated_batch = $this->batches->find_by_id( $batch_id, $conn );
			$status        = $updated_batch !== null ? (string) $updated_batch['status'] : '';

			if ( in_array( $status, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true ) ) {
				$counts = $this->jobs->list_for_batch( $batch_id, 1, 1, $conn )['counts'] ?? array();
				if ( (int) ( $counts[ JobRepository::STATUS_QUEUED ] ?? 0 ) > 0 ) {
					BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
				}
				if ( ( (int) ( $counts[ JobRepository::STATUS_QUEUED ] ?? 0 ) + (int) ( $counts[ JobRepository::STATUS_PROCESSING ] ?? 0 ) ) > 0 ) {
					BatchCronDispatcher::schedule_watchdog( $batch_id, $preflight['watchdog_delay_seconds'] );
				}
			} elseif ( $status === BatchRepository::STATUS_CANCELLING ) {
				BatchCronDispatcher::schedule_watchdog( $batch_id, $preflight['watchdog_delay_seconds'] );
			} else {
				BatchCronDispatcher::clear_batch_cron_events( $batch_id );
			}

			return array(
				'ok'           => true,
				'status'       => 'watchdog_checked',
				'batch_status' => $status,
				'recovery'     => $recovery,
			);
		} catch ( TransactionIndeterminateException $e ) {
			BatchTxExecutor::safe_log_tx_diagnostic( 'watchdog_shutdown_indeterminate', $batch_id, null, $e->getMessage() );
			return array(
				'ok'              => false,
				'status'          => 'tx_state_indeterminate',
				'shutdown_worker' => true,
			);
		} finally {
			try {
				$conn->last_error = '';
				$conn->query( $conn->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} catch ( \Throwable $e ) {
				$conn->last_error = '';
			}
		}
	}

	/**
	 * @param array<string,mixed> $batch_row
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	public function evaluate_batch_preflight( array $batch_row, array $overrides = array() ): array {
		$settings = json_decode( (string) ( $batch_row['settings_json'] ?? '{}' ), true );
		$mode     = is_array( $settings ) && isset( $settings['generation_mode'] )
			? (string) $settings['generation_mode']
			: GenerationRequest::MODE_AI_ONLY;

		$active_llm = $this->provider_cfg->get_active_provider();
		$llm_cfg    = $active_llm !== null ? $this->provider_cfg->get( $active_llm ) : array();
		$llm_to     = isset( $llm_cfg['timeout_seconds'] )
			? (int) $llm_cfg['timeout_seconds']
			: ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS;

		$active_res = $this->research_cfg->get_active_provider();
		$res_cfg    = $active_res !== null ? $this->research_cfg->get( $active_res ) : array();
		$res_to     = isset( $res_cfg['timeout_seconds'] )
			? (int) $res_cfg['timeout_seconds']
			: ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;

		return PreflightChecker::evaluate_preflight(
			$overrides + array(
				'generation_mode'  => $mode,
				'llm_timeout'      => $llm_to,
				'research_timeout' => $res_to,
			)
		);
	}

	/**
	 * @param array<string,mixed> $job_row
	 */
	private function build_generation_request( array $job_row ): GenerationRequest {
		$payload = json_decode( (string) ( $job_row['payload_json'] ?? '{}' ), true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		return new GenerationRequest(
			(string) ( $payload['topic'] ?? 'Guide: article' ),
			(string) ( $payload['language'] ?? 'id' ),
			(string) ( $payload['length'] ?? 'medium' ),
			(string) ( $payload['style'] ?? 'informative' ),
			(string) ( $payload['audience'] ?? '' ),
			(string) $job_row['idempotency_key'],
			(string) ( $payload['keyword'] ?? '' ),
			(string) ( $payload['generation_mode'] ?? GenerationRequest::MODE_AI_ONLY ),
			(string) ( $payload['search_depth'] ?? 'basic' ),
			isset( $payload['max_results'] ) ? (int) $payload['max_results'] : 5,
			isset( $payload['time_range'] ) && $payload['time_range'] !== '' ? (string) $payload['time_range'] : null,
			isset( $payload['approved_prompt_id'] ) && is_numeric( $payload['approved_prompt_id'] ) && (int) $payload['approved_prompt_id'] > 0 ? (int) $payload['approved_prompt_id'] : null,
			isset( $payload['approved_snapshot_hash'] ) && is_string( $payload['approved_snapshot_hash'] ) ? $payload['approved_snapshot_hash'] : '',
			false,
			isset( $payload['approved_prompt_snapshot'] ) && is_array( $payload['approved_prompt_snapshot'] ) ? $payload['approved_prompt_snapshot'] : null
		);
	}

	/**
	 * @param array<string,mixed> $job_row
	 */
	private static function worker_owns_lease( array $job_row, string $worker_id, ?int $claim_cid, ?int $current_cid ): bool {
		if ( (string) ( $job_row['status'] ?? '' ) !== JobRepository::STATUS_PROCESSING ) {
			return false;
		}
		if ( (string) ( $job_row['locked_by'] ?? '' ) !== $worker_id ) {
			return false;
		}
		if ( $claim_cid !== null && $current_cid !== null && $claim_cid !== $current_cid ) {
			return false;
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $effect
	 */
	private function run_post_commit_side_effects( int $batch_id, array $effect ): void {
		$type = isset( $effect['type'] ) ? (string) $effect['type'] : '';
		if ( $type === 'completed' ) {
			$this->articles->apply_post_commit_draft_metadata_and_taxonomies(
				(int) ( $effect['post_id'] ?? 0 ),
				(int) ( $effect['article_id'] ?? 0 ),
				isset( $effect['validated'] ) && is_array( $effect['validated'] ) ? $effect['validated'] : array(),
				(int) ( $effect['job_id'] ?? 0 ),
				(string) ( $effect['keyword'] ?? '' ),
				(string) ( $effect['mode'] ?? GenerationRequest::MODE_AI_ONLY )
			);
			if ( ! empty( $effect['extra_draft_ids'] ) && is_array( $effect['extra_draft_ids'] ) ) {
				JobRepository::log_duplicate_late_draft_warning(
					$batch_id,
					(int) ( $effect['job_id'] ?? 0 ),
					(int) ( $effect['post_id'] ?? 0 ),
					$effect['extra_draft_ids']
				);
			}
			$effect_article_id = (int) ( $effect['article_id'] ?? 0 );
			if ( $effect_article_id > 0 && PublishingSettings::is_auto_publish_enabled() ) {
				( new PublishingService( $this->articles, null, null, $this->features, $this->db ) )
					->try_auto_publish( $effect_article_id, (int) ( $effect['user_id'] ?? 0 ), $batch_id );
			}
		} elseif ( $type === 'quarantined' ) {
			JobRepository::apply_quarantine_reason_meta_post_commit(
				isset( $effect['ids'] ) && is_array( $effect['ids'] ) ? $effect['ids'] : array(),
				(string) ( $effect['reason'] ?? 'quarantine_duplicate_draft' )
			);
		}
	}

	private function sync_cron_after_step( int $batch_id, string $batch_status, string $trigger, object $conn ): void {
		if ( $batch_status === BatchRepository::STATUS_PAUSED || in_array( $batch_status, BatchRepository::TERMINAL_STATUSES, true ) ) {
			BatchCronDispatcher::clear_batch_cron_events( $batch_id );
			return;
		}
		if ( in_array( $batch_status, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true ) && $trigger === 'cron' ) {
			$counts = $this->jobs->list_for_batch( $batch_id, 1, 1, $conn )['counts'] ?? array();
			if ( (int) ( $counts[ JobRepository::STATUS_QUEUED ] ?? 0 ) > 0 ) {
				BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
			}
		}
	}
}
