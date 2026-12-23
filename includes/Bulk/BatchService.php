<?php
/**
 * Public Bulk Generation & Batch control service (Stage 5).
 *
 * Orchestrates:
 * - Batch submission tokens (anti-double-submit), Premium entitlements, and
 *   provider/research preflight checks BEFORE consuming tokens.
 * - Batch creation (`create_batch()`), Pause (`pause_batch()`), Resume
 *   (`resume_batch()`), Cancel (`cancel_batch()` per H-06), and explicit
 *   Manual Retry (`manual_retry_job()`, `max_attempts = 3`, 0 automatic retries).
 * - User authorization checks (`manage_adab_settings` global or owner with
 *   `manage_adab_content`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\PromptStudio\PromptRepository;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioService;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Providers\TextGenerationInterface;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderInterface;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;

defined( 'ABSPATH' ) || exit;

final class BatchService {

	private const TOKEN_TTL_SECONDS = 3600;

	/** @var BatchRepository */
	private $batches;

	/** @var JobRepository */
	private $jobs;

	/** @var ArticleRepository */
	private $articles;

	/** @var FeatureManager */
	private $features;

	/** @var ProviderRegistry */
	private $provider_reg;

	/** @var ProviderConfigRepository */
	private $provider_cfg;

	/** @var ResearchProviderRegistry */
	private $research_reg;

	/** @var ResearchConfigRepository */
	private $research_cfg;

	/** @var SecretManager|null */
	private $secrets;

	/** @var object|null */
	private $db;

	public function __construct(
		?BatchRepository $batches = null,
		?JobRepository $jobs = null,
		?ArticleRepository $articles = null,
		?FeatureManager $features = null,
		?ProviderRegistry $provider_reg = null,
		?ProviderConfigRepository $provider_cfg = null,
		?ResearchProviderRegistry $research_reg = null,
		?ResearchConfigRepository $research_cfg = null,
		?SecretManager $secrets = null,
		?object $db = null
	) {
		$this->batches      = $batches ?? new BatchRepository();
		$this->jobs         = $jobs ?? new JobRepository();
		$this->articles     = $articles ?? new ArticleRepository();
		$this->features     = $features ?? new FeatureManager();
		$this->provider_reg = $provider_reg ?? new ProviderRegistry();
		$this->provider_cfg = $provider_cfg ?? new ProviderConfigRepository( $this->provider_reg );
		$this->research_reg = $research_reg ?? new ResearchProviderRegistry();
		$this->research_cfg = $research_cfg ?? new ResearchConfigRepository( $this->research_reg );
		$this->secrets      = $secrets;
		$this->db           = $db;
	}

	public static function issue_batch_token( int $user_id ): string {
		$token = bin2hex( random_bytes( 32 ) );
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::token_transient_key( $user_id, $token ),
				array(
					'status'    => 'pending',
					'issued_at' => time(),
				),
				self::TOKEN_TTL_SECONDS
			);
		}
		return $token;
	}

	public static function token_transient_key( int $user_id, string $token ): string {
		return 'adab_bulk_tok_' . $user_id . '_' . substr( $token, 0, 32 );
	}

	/**
	 * Create a bulk batch + queued child jobs after Premium and provider preflight.
	 *
	 * @return array<string,mixed>
	 */
	public function create_batch( BulkRequest $request, int $user_id ): array {
		if ( ! $this->features->is_available( 'bulk_generation' ) || ! $this->features->is_available( 'batch_processing' ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Bulk generation requires the Premium edition.', 'archondigital-autoblog' ),
			);
		}

		if ( $request->generation_mode === GenerationRequest::MODE_WEB_RESEARCH ) {
			if ( ! $this->features->is_available( 'source_research' ) || ! $this->features->is_available( 'keyword_research' ) ) {
				return array(
					'ok'         => false,
					'error_code' => 'feature_unavailable',
					'message'    => __( 'Web Research bulk mode requires the Premium edition.', 'archondigital-autoblog' ),
				);
			}
		}

		// Verify anti-double-submit token BEFORE creating batch.
		$tok_key   = self::token_transient_key( $user_id, $request->batch_token );
		$tok_state = function_exists( 'get_transient' ) ? get_transient( $tok_key ) : false;
		if ( ! is_array( $tok_state ) || ( $tok_state['status'] ?? '' ) !== 'pending' ) {
			return array(
				'ok'         => false,
				'error_code' => 'duplicate_or_invalid_token',
				'message'    => __( 'This batch submission token has already been used or expired. Reload the page and try again.', 'archondigital-autoblog' ),
			);
		}

		// Stage 9.10: verify & freeze shared approved Prompt Studio snapshot BEFORE consuming token.
		if ( $request->approved_prompt_id !== null ) {
			$ps_service = new PromptStudioService( null, $this->features );
			$resolved   = $ps_service->resolve_approved_snapshot_for_execution(
				$request->approved_prompt_id,
				$request->approved_snapshot_hash !== '' ? $request->approved_snapshot_hash : null,
				PromptStudioRequest::SCOPE_BULK,
				$user_id
			);
			if ( ! $resolved['ok'] || ! is_array( $resolved['snapshot'] ) ) {
				return array(
					'ok'         => false,
					'error_code' => $resolved['error_code'],
					'message'    => $resolved['message'],
				);
			}
			$request = $request->with_approved_snapshot(
				$request->approved_prompt_id,
				$resolved['snapshot_hash'],
				$resolved['snapshot']
			);
		}

		// Preflight active LLM & Research credentials BEFORE consuming the token.
		$preflight_err = $this->preflight_providers( $request->generation_mode );
		if ( $preflight_err !== null ) {
			return $preflight_err;
		}

		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				$tok_key,
				array(
					'status'     => 'processing',
					'started_at' => time(),
				),
				self::TOKEN_TTL_SECONDS
			);
		}

		try {
			$batch = $this->batches->create_with_jobs( $request, $user_id, $this->db );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient(
					$tok_key,
					array(
						'status'    => 'pending',
						'issued_at' => time(),
					),
					self::TOKEN_TTL_SECONDS
				);
			}
			return array(
				'ok'         => false,
				'error_code' => 'batch_create_failed',
				'message'    => __( 'Failed creating batch and queued jobs.', 'archondigital-autoblog' ),
			);
		}

		$batch_id = (int) $batch['id'];
		if ( $request->approved_prompt_id !== null ) {
			( new PromptRepository() )->mark_used( $request->approved_prompt_id );
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				$tok_key,
				array(
					'status'   => 'completed',
					'batch_id' => $batch_id,
				),
				self::TOKEN_TTL_SECONDS
			);
		}

		if ( ! BatchCronDispatcher::is_wp_cron_disabled() ) {
			BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
			BatchCronDispatcher::schedule_watchdog(
				$batch_id,
				PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS
			);
		}

		Logger::info(
			'bulk',
			'Bulk generation batch created.',
			array(
				'batch_id'           => $batch_id,
				'total_jobs'         => (int) $batch['total_jobs'],
				'deduplicated_count' => $request->deduplicated_count,
				'generation_mode'    => $request->generation_mode,
			)
		);

		return array(
			'ok'                 => true,
			'batch'              => $batch,
			'batch_id'           => $batch_id,
			'deduplicated_count' => $request->deduplicated_count,
			'message'            => sprintf(
				/* translators: 1: batch ID, 2: job count */
				__( 'Batch #%1$d created with %2$d queued jobs.', 'archondigital-autoblog' ),
				$batch_id,
				(int) $batch['total_jobs']
			),
		);
	}

	/**
	 * Pause an active batch (`pending` | `running` -> `paused`).
	 *
	 * @return array<string,mixed>
	 */
	public function pause_batch( int $batch_id, int $user_id ): array {
		$auth_err = $this->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$res = BatchTxExecutor::run_parent_first_tx(
			$batch_id,
			static function ( object $conn, array $batch_row ): array {
				$status = (string) $batch_row['status'];
				if ( in_array( $status, BatchRepository::TERMINAL_STATUSES, true ) || $status === BatchRepository::STATUS_CANCELLING ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'cannot_pause_status',
						'message'    => __( 'Completed, cancelling, or cancelled batches cannot be paused.', 'archondigital-autoblog' ),
					);
				}
				if ( $status === BatchRepository::STATUS_PAUSED ) {
					return array(
						'tx_action'    => 'COMMIT',
						'ok'           => true,
						'status'       => BatchRepository::STATUS_PAUSED,
						'batch_status' => BatchRepository::STATUS_PAUSED,
						'message'      => __( 'Batch is already paused.', 'archondigital-autoblog' ),
					);
				}

				$now  = Database::now_utc();
				$sync = BatchRepository::recalculate_and_sync_batch_in_tx(
					$conn,
					(int) $batch_row['id'],
					BatchRepository::STATUS_PAUSED,
					$now
				);
				return array(
					'tx_action'    => 'COMMIT',
					'ok'           => true,
					'status'       => $sync['status'],
					'batch_status' => $sync['status'],
					'message'      => __( 'Batch paused.', 'archondigital-autoblog' ),
				);
			},
			$this->db
		);

		if ( ! empty( $res['committed'] ) ) {
			BatchCronDispatcher::clear_batch_cron_events( $batch_id );
		}
		return $res;
	}

	/**
	 * Resume a paused batch (`paused` -> `running`).
	 *
	 * @return array<string,mixed>
	 */
	public function resume_batch( int $batch_id, int $user_id ): array {
		$auth_err = $this->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$res = BatchTxExecutor::run_parent_first_tx(
			$batch_id,
			static function ( object $conn, array $batch_row ): array {
				$status = (string) $batch_row['status'];
				if ( $status !== BatchRepository::STATUS_PAUSED ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'cannot_resume_status',
						'message'    => __( 'Only paused batches can be resumed.', 'archondigital-autoblog' ),
					);
				}

				$now  = Database::now_utc();
				$sync = BatchRepository::recalculate_and_sync_batch_in_tx(
					$conn,
					(int) $batch_row['id'],
					BatchRepository::STATUS_RUNNING,
					$now
				);
				return array(
					'tx_action'    => 'COMMIT',
					'ok'           => true,
					'status'       => $sync['status'],
					'batch_status' => $sync['status'],
					'message'      => __( 'Batch resumed.', 'archondigital-autoblog' ),
				);
			},
			$this->db
		);

		if ( ! empty( $res['committed'] ) && in_array( (string) ( $res['batch_status'] ?? '' ), array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true ) ) {
			if ( ! BatchCronDispatcher::is_wp_cron_disabled() ) {
				BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
				BatchCronDispatcher::schedule_watchdog( $batch_id, PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS );
			}
		}
		return $res;
	}

	/**
	 * Cancel a batch (H-06):
	 * - Marks all `queued` jobs `cancelled`.
	 * - Preserves `processing` jobs untouched.
	 * - Transitions batch to `cancelling` when `processing > 0`, or directly
	 *   `cancelled` when `processing === 0`.
	 *
	 * @return array<string,mixed>
	 */
	public function cancel_batch( int $batch_id, int $user_id ): array {
		$auth_err = $this->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$res = BatchTxExecutor::run_parent_first_tx(
			$batch_id,
			static function ( object $conn, array $batch_row ): array {
				$status = (string) $batch_row['status'];
				if ( in_array( $status, BatchRepository::TERMINAL_STATUSES, true ) ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'batch_already_terminal',
						'message'    => __( 'This batch has already finished or been cancelled.', 'archondigital-autoblog' ),
					);
				}

				$now        = Database::now_utc();
				$jobs_table = Database::table_name( 'jobs' );
				$conn->last_error = '';
				$upd = $conn->query(
					$conn->prepare(
						"UPDATE {$jobs_table}
						 SET status = %s, locked_by = NULL, locked_at = NULL, finished_at = %s, updated_at = %s
						 WHERE batch_id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						JobRepository::STATUS_CANCELLED,
						$now,
						$now,
						(int) $batch_row['id'],
						JobRepository::STATUS_QUEUED
					)
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed cancelling queued jobs' );

				$sync = BatchRepository::recalculate_and_sync_batch_in_tx(
					$conn,
					(int) $batch_row['id'],
					BatchRepository::STATUS_CANCELLING,
					$now
				);

				return array(
					'tx_action'    => 'COMMIT',
					'ok'           => true,
					'status'       => $sync['status'],
					'batch_status' => $sync['status'],
					'message'      => $sync['status'] === BatchRepository::STATUS_CANCELLED
						? __( 'Batch cancelled.', 'archondigital-autoblog' )
						: __( 'Remaining queued jobs cancelled; waiting for active job to finish.', 'archondigital-autoblog' ),
				);
			},
			$this->db
		);

		if ( ! empty( $res['committed'] ) ) {
			if ( ( $res['batch_status'] ?? '' ) === BatchRepository::STATUS_CANCELLED ) {
				BatchCronDispatcher::clear_batch_cron_events( $batch_id );
			} elseif ( ( $res['batch_status'] ?? '' ) === BatchRepository::STATUS_CANCELLING && ! BatchCronDispatcher::is_wp_cron_disabled() ) {
				BatchCronDispatcher::schedule_watchdog( $batch_id, PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS );
			}
		}

		return $res;
	}

	/**
	 * Explicit human-triggered retry for a single `failed` job (`attempts < max_attempts`).
	 * Enforces K-05 Pre-Retry reconciliation (never duplicates WP drafts, rejects
	 * `cancelling`/`cancelled` batches, preserves `quarantined`).
	 *
	 * @return array<string,mixed>
	 */
	public function manual_retry_job( int $batch_id, int $job_id, int $user_id ): array {
		$auth_err = $this->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$post_commit = null;
		$res         = BatchTxExecutor::run_job_scoped_tx(
			$batch_id,
			$job_id,
			function ( object $conn, array $batch_row, array $job_row ) use ( &$post_commit ): array {
				$b_status = (string) $batch_row['status'];
				if ( in_array( $b_status, array( BatchRepository::STATUS_CANCELLING, BatchRepository::STATUS_CANCELLED ), true ) ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'retry_blocked_cancelling',
						'message'    => __( 'Jobs in cancelling or cancelled batches cannot be retried.', 'archondigital-autoblog' ),
					);
				}

				$j_status = (string) $job_row['status'];
				if ( $j_status !== JobRepository::STATUS_FAILED ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'job_not_retryable',
						'message'    => __( 'Only failed jobs can be manually retried.', 'archondigital-autoblog' ),
					);
				}

				$attempts     = (int) $job_row['attempts'];
				$max_attempts = (int) $job_row['max_attempts'];
				if ( $attempts >= $max_attempts ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'max_attempts_reached',
						'message'    => __( 'This job has already reached the maximum number of manual retry attempts (3).', 'archondigital-autoblog' ),
					);
				}

				$now           = Database::now_utc();
				$batch_user_id = (int) ( $batch_row['user_id'] ?? 0 );
				$job_id        = (int) $job_row['id'];
				$job_token     = (string) $job_row['idempotency_key'];
				$payload       = json_decode( (string) ( $job_row['payload_json'] ?? '{}' ), true );
				$keyword       = is_array( $payload ) && isset( $payload['keyword'] ) ? (string) $payload['keyword'] : '';
				$mode          = is_array( $payload ) && isset( $payload['generation_mode'] ) ? (string) $payload['generation_mode'] : GenerationRequest::MODE_AI_ONLY;

				// K-05 Pre-Retry reconciliation inside Parent-First TX.
				$canonical = $this->jobs->check_canonical_article_in_tx( $conn, $job_row, $batch_user_id, null );
				if ( $canonical['status'] === 'conflict' ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'article_ownership_conflict',
						'message'    => __( 'Retry aborted due to article ownership conflict.', 'archondigital-autoblog' ),
					);
				}

				$all_posts      = $this->articles->find_all_wp_posts_by_token( $job_token, $conn );
				$conflict_check = $this->jobs->check_all_token_posts_for_conflicts( $conn, $all_posts, $job_row, $batch_user_id, $this->articles );
				if ( ! $conflict_check['ok'] ) {
					return array(
						'tx_action'  => 'ROLLBACK',
						'ok'         => false,
						'error_code' => 'article_ownership_conflict',
						'message'    => __( 'Retry aborted due to WordPress post ownership conflict.', 'archondigital-autoblog' ),
					);
				}

				$target_batch_status = self::resolve_manual_retry_target_batch_status( $b_status );

				if ( $canonical['status'] === 'valid' ) {
					$sync_batch_row           = $batch_row;
					$sync_batch_row['status'] = $target_batch_status;
					$rec         = $this->jobs->reconcile_canonical_article_and_check_extras_in_tx(
						$conn,
						$sync_batch_row,
						$job_row,
						$canonical,
						$all_posts,
						$this->articles,
						$now
					);
					$post_commit = array(
						'type'            => 'completed',
						'post_id'         => (int) ( $rec['post_id'] ?? 0 ),
						'article_id'      => (int) ( $rec['article_id'] ?? 0 ),
						'job_id'          => $job_id,
						'keyword'         => $keyword,
						'mode'            => $mode,
						'extra_draft_ids' => $rec['extra_draft_ids'] ?? array(),
					);
					$rec['message'] = __( 'Existing generated article found and linked without re-calling AI.', 'archondigital-autoblog' );
					return $rec;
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
						$conn
					);
					$jobs_table          = Database::table_name( 'jobs' );
					$conn->last_error    = '';
					$upd                 = $conn->update(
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
					BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed adopting existing draft during manual retry' );
					$sync        = BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $batch_row['id'], $target_batch_status, $now );
					$post_commit = array(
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
						'status'       => 'completed_adopted_on_retry',
						'article_id'   => $adopted_article_id,
						'post_id'      => $adopted_pid,
						'batch_status' => $sync['status'],
						'message'      => __( 'Existing WordPress draft found and adopted without re-calling AI.', 'archondigital-autoblog' ),
					);
				}

				if ( $post_count >= 1 ) {
					$q_res = $this->jobs->mark_job_quarantined_in_tx(
						$conn,
						$batch_row,
						$job_row,
						'recovery_ambiguous_draft',
						__( 'Duplicate or ambiguous WordPress drafts detected before retry; job quarantined safely.', 'archondigital-autoblog' ),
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
					$q_res['message'] = __( 'Ambiguous existing WordPress drafts found; job moved to quarantine instead of duplicating.', 'archondigital-autoblog' );
					return $q_res;
				}

				// Safe to re-queue (`0` articles, `0` drafts).
				$jobs_table       = Database::table_name( 'jobs' );
				$conn->last_error = '';
				$upd              = $conn->update(
					$jobs_table,
					array(
						'status'      => JobRepository::STATUS_QUEUED,
						'locked_by'   => null,
						'locked_at'   => null,
						'error_code'  => null,
						'last_error'  => null,
						'finished_at' => null,
						'updated_at'  => $now,
					),
					array( 'id' => $job_id ),
					array( '%s', null, null, null, null, null, '%s' ),
					array( '%d' )
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				BatchTxExecutor::assert_sql_ok( $conn, $upd, 'Failed re-queuing job on manual retry' );

				$sync = BatchRepository::recalculate_and_sync_batch_in_tx( $conn, (int) $batch_row['id'], $target_batch_status, $now );

				return array(
					'tx_action'    => 'COMMIT',
					'ok'           => true,
					'status'       => JobRepository::STATUS_QUEUED,
					'batch_status' => $sync['status'],
					'message'      => __( 'Job re-queued for manual retry.', 'archondigital-autoblog' ),
				);
			},
			$this->db
		);

		if ( ! empty( $res['committed'] ) ) {
			if ( is_array( $post_commit ) ) {
				if ( $post_commit['type'] === 'completed' ) {
					$this->articles->apply_post_commit_draft_metadata_and_taxonomies(
						(int) $post_commit['post_id'],
						(int) $post_commit['article_id'],
						array(),
						(int) $post_commit['job_id'],
						(string) $post_commit['keyword'],
						(string) $post_commit['mode']
					);
					if ( ! empty( $post_commit['extra_draft_ids'] ) ) {
						JobRepository::log_duplicate_late_draft_warning(
							$batch_id,
							(int) $post_commit['job_id'],
							(int) $post_commit['post_id'],
							$post_commit['extra_draft_ids']
						);
					}
				} elseif ( $post_commit['type'] === 'quarantined' ) {
					JobRepository::apply_quarantine_reason_meta_post_commit( $post_commit['ids'], (string) $post_commit['reason'] );
				}
			}

			if ( in_array( (string) ( $res['batch_status'] ?? '' ), array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true ) ) {
				if ( ! BatchCronDispatcher::is_wp_cron_disabled() ) {
					BatchCronDispatcher::schedule_process_step( $batch_id, 2 );
					BatchCronDispatcher::schedule_watchdog( $batch_id, PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS );
				}
			}
		}

		return $res;
	}

	private static function resolve_manual_retry_target_batch_status( string $current_batch_status ): string {
		return $current_batch_status === BatchRepository::STATUS_COMPLETED_WITH_ERRORS
			? BatchRepository::STATUS_RUNNING
			: $current_batch_status;
	}

	/**
	 * Verify Premium feature gate and batch ownership (`manage_adab_settings`
	 * OR batch creator holding `manage_adab_content`).
	 *
	 * @return array<string,mixed>|null
	 */
	public function authorize_batch_access( int $batch_id, int $user_id ): ?array {
		if ( ! $this->features->is_available( 'bulk_generation' ) || ! $this->features->is_available( 'batch_processing' ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Bulk generation requires the Premium edition.', 'archondigital-autoblog' ),
			);
		}

		$batch = $this->batches->find_by_id( $batch_id, $this->db );
		if ( $batch === null ) {
			return array(
				'ok'         => false,
				'error_code' => 'batch_not_found',
				'message'    => __( 'Batch not found.', 'archondigital-autoblog' ),
			);
		}

		$can_manage_settings = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_SETTINGS ) );
		if ( $can_manage_settings ) {
			return null;
		}

		$can_manage_content = Capabilities::can( Capabilities::MANAGE_CONTENT )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) );
		if ( $can_manage_content && $user_id > 0 && (int) ( $batch['user_id'] ?? 0 ) === $user_id ) {
			return null;
		}

		return array(
			'ok'         => false,
			'error_code' => 'forbidden',
			'message'    => __( 'You do not have permission to manage this batch.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function preflight_providers( string $generation_mode ): ?array {
		$active_id = $this->provider_cfg->get_active_provider();
		if ( $active_id === null ) {
			return array(
				'ok'         => false,
				'error_code' => 'no_active_provider',
				'message'    => __( 'No active AI provider is configured. Configure Gemini or OpenAI in Providers first.', 'archondigital-autoblog' ),
			);
		}

		$adapter = $this->provider_reg->get( $active_id );
		if ( ! ( $adapter instanceof TextGenerationInterface ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'unsupported_provider',
				'message'    => __( 'The active AI provider does not support article generation.', 'archondigital-autoblog' ),
			);
		}

		$plain_key     = null;
		$has_valid_key = false;
		try {
			$plain_key     = $this->provider_cfg->decrypt_key( $active_id, $this->secrets );
			$has_valid_key = is_string( $plain_key ) && trim( $plain_key ) !== '';
		} catch ( SecretUnavailableException $e ) {
			return array(
				'ok'         => false,
				'error_code' => 'secret_unavailable',
				'message'    => __( 'Master key encryption (ADAB_MASTER_KEY) is unavailable.', 'archondigital-autoblog' ),
			);
		} catch ( SecretDecryptionException $e ) {
			return array(
				'ok'         => false,
				'error_code' => 'secret_decryption_failed',
				'message'    => __( 'Stored API key could not be decrypted. Re-save your API key on Providers.', 'archondigital-autoblog' ),
			);
		} finally {
			if ( is_string( $plain_key ) && $plain_key !== '' && function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $plain_key );
			}
		}

		if ( ! $has_valid_key ) {
			return array(
				'ok'         => false,
				'error_code' => 'missing_key',
				'message'    => __( 'No encrypted API key is stored for the active provider.', 'archondigital-autoblog' ),
			);
		}

		if ( $generation_mode === GenerationRequest::MODE_WEB_RESEARCH ) {
			$res_id = $this->research_cfg->get_active_provider();
			if ( $res_id === null ) {
				return array(
					'ok'         => false,
					'error_code' => 'no_active_research_provider',
					'message'    => __( 'No active Web Research provider is configured. Activate Tavily on Providers first.', 'archondigital-autoblog' ),
				);
			}
			$res_adapter = $this->research_reg->get( $res_id );
			if ( ! ( $res_adapter instanceof ResearchProviderInterface ) ) {
				return array(
					'ok'         => false,
					'error_code' => 'unsupported_research_provider',
					'message'    => __( 'The active research provider is unsupported.', 'archondigital-autoblog' ),
				);
			}

			$res_key           = null;
			$has_valid_res_key = false;
			try {
				$res_key           = $this->research_cfg->decrypt_key( $res_id, $this->secrets );
				$has_valid_res_key = is_string( $res_key ) && trim( $res_key ) !== '';
			} catch ( SecretUnavailableException $e ) {
				return array(
					'ok'         => false,
					'error_code' => 'secret_unavailable',
					'message'    => __( 'Master key encryption (ADAB_MASTER_KEY) is unavailable.', 'archondigital-autoblog' ),
				);
			} catch ( SecretDecryptionException $e ) {
				return array(
					'ok'         => false,
					'error_code' => 'secret_decryption_failed',
					'message'    => __( 'Stored Tavily API key could not be decrypted.', 'archondigital-autoblog' ),
				);
			} finally {
				if ( is_string( $res_key ) && $res_key !== '' && function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $res_key );
				}
			}

			if ( ! $has_valid_res_key ) {
				return array(
					'ok'         => false,
					'error_code' => 'research_missing_key',
					'message'    => __( 'No encrypted API key is stored for Tavily.', 'archondigital-autoblog' ),
				);
			}
		}

		return null;
	}
}
