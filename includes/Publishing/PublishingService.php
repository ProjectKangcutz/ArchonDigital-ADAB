<?php
/**
 * Stage 6 Publishing & Scheduling Service.
 *
 * Guarantees:
 * - Preserves Manual Draft publishing as default; `auto_publish_enabled` is OFF unless explicitly enabled.
 * - Uses native WordPress post statuses (`draft`, `future`, `publish`) and WordPress scheduling (`publish_future_post`).
 * - Enforces Quality Gate before any schedule, Publish Now, Bulk Schedule, or Auto-Publish transition.
 * - Uses per-article MySQL advisory locks + conditional DB updates for idempotency & race safety.
 * - Never deletes articles when publishing/scheduling fails and never mutates Stage 5 `adab_jobs.status`.
 * - Records every transition/failure in `adab_publication_events` without leaking credentials.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class PublishingService {

	/** @var ArticleRepository */
	private $articles;

	/** @var QualityGate */
	private $quality_gate;

	/** @var PublicationEventRepository */
	private $events;

	/** @var FeatureManager */
	private $features;

	/** @var object|null */
	private $db;

	public function __construct(
		?ArticleRepository $articles = null,
		?QualityGate $quality_gate = null,
		?PublicationEventRepository $events = null,
		?FeatureManager $features = null,
		?object $db = null
	) {
		$this->articles     = $articles ?? new ArticleRepository();
		$this->quality_gate = $quality_gate ?? new QualityGate( $this->articles, null, $events );
		$this->events       = $events ?? new PublicationEventRepository();
		$this->features     = $features ?? new FeatureManager();
		$this->db           = $db;
	}

	/**
	 * Evaluate Quality Gate read-only for an article after capability & ownership verification.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect_quality_gate( int $article_id, int $user_id ): array {
		$auth_err = $this->authorize_article_access( $article_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		$article   = $this->articles->find_by_id( $article_id );
		$post_id   = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
		$post      = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$allow_fut = is_object( $post ) && (string) ( $post->post_status ?? '' ) === 'future';
		$qg        = $this->quality_gate->evaluate( $article_id, null, $allow_fut );

		return array(
			'ok'           => true,
			'article_id'   => $article_id,
			'post_id'      => $post_id,
			'quality_gate' => $qg->to_array(),
		);
	}

	/**
	 * Schedule a single Draft article as WordPress `future` at a future local timestamp.
	 *
	 * @return array<string,mixed>
	 */
	public function schedule_article(
		int $article_id,
		string $local_datetime,
		?string $timezone_id,
		int $user_id,
		?int $batch_id = null,
		?int $now_utc_override = null
	): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Publishing & Scheduling features require the Premium edition.', 'archondigital-autoblog' )
			);
		}

		$auth_err = $this->authorize_article_access( $article_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		try {
			$slot = ScheduleCalculator::parse_future_datetime( $local_datetime, $timezone_id, $now_utc_override );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_result( 'invalid_schedule_time', $e->getMessage() );
		}

		return $this->with_article_lock(
			$article_id,
			function () use ( $article_id, $slot, $user_id, $batch_id ): array {
				$article = $this->articles->find_by_id( $article_id );
				if ( $article === null ) {
					return $this->error_result( 'article_not_found', __( 'Article not found.', 'archondigital-autoblog' ) );
				}

				$post_id = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
				$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $post ) ) {
					return $this->error_result( 'wp_post_missing', __( 'Linked WordPress post is missing.', 'archondigital-autoblog' ) );
				}

				$resolved_batch_id = $batch_id ?? $this->resolve_article_batch_id( $article );
				$prev_status       = (string) ( $post->post_status ?? 'draft' );

				// Idempotency: if already scheduled for the exact same UTC timestamp, treat as safe no-op.
				if ( $prev_status === 'future' && (string) ( $post->post_date_gmt ?? '' ) === $slot['utc_mysql'] ) {
					$this->sync_article_status( $article_id, 'future', array( 'draft', 'future' ) );
					return array(
						'ok'            => true,
						'noop'          => true,
						'idempotent'    => true,
						'article_id'    => $article_id,
						'post_id'       => $post_id,
						'post_status'   => 'future',
						'scheduled_utc' => $slot['utc_mysql'],
						'scheduled_loc' => $slot['local_mysql'],
						'timezone'      => $slot['timezone'],
						'message'       => __( 'Article is already scheduled for that exact publication time.', 'archondigital-autoblog' ),
					);
				}

				if ( $prev_status === 'publish' ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'schedule_blocked',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'scheduled_at'    => $slot['utc_mysql'],
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => 'already_published',
							'error_message'   => __( 'Article is already published.', 'archondigital-autoblog' ),
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return $this->error_result( 'already_published', __( 'Published articles cannot be scheduled.', 'archondigital-autoblog' ) );
				}

				if ( $prev_status === 'future' ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'schedule_conflict',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'scheduled_at'    => $slot['utc_mysql'],
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => 'already_scheduled',
							'error_message'   => __( 'Article already has an active schedule; use Reschedule instead.', 'archondigital-autoblog' ),
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return $this->error_result( 'already_scheduled', __( 'Article already has an active schedule. Use Reschedule to modify it.', 'archondigital-autoblog' ) );
				}

				// Prevent slot collision with another scheduled WordPress post.
				$occupied = ScheduleCalculator::get_occupied_future_timestamps( $post_id, $this->db );
				if ( ScheduleCalculator::has_slot_collision( $slot['utc_timestamp'], $occupied ) ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'schedule_conflict',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'scheduled_at'    => $slot['utc_mysql'],
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => 'schedule_time_collision',
							'error_message'   => __( 'Another post is already scheduled for that publication slot.', 'archondigital-autoblog' ),
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return $this->error_result(
						'schedule_time_collision',
						__( 'Another WordPress post is already scheduled at that time. Choose a non-overlapping minute.', 'archondigital-autoblog' )
					);
				}

				// Quality Gate mandatory before scheduling.
				$qg = $this->quality_gate->evaluate( $article_id, null, false );
				if ( ! $qg->passed ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'quality_gate_failed',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'scheduled_at'    => $slot['utc_mysql'],
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => $qg->first_error_code(),
							'error_message'   => $qg->summary_message(),
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return array(
						'ok'           => false,
						'error_code'   => $qg->first_error_code(),
						'message'      => $qg->summary_message(),
						'quality_gate' => $qg->to_array(),
					);
				}

				return $this->apply_wp_schedule(
					$article_id,
					$post_id,
					$prev_status,
					$slot,
					'scheduled',
					$user_id,
					$resolved_batch_id,
					$qg
				);
			}
		);
	}

	/**
	 * Reschedule an already-scheduled (`future`) WordPress post to a new future time.
	 *
	 * @return array<string,mixed>
	 */
	public function reschedule_article(
		int $article_id,
		string $local_datetime,
		?string $timezone_id,
		int $user_id,
		?int $now_utc_override = null
	): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Publishing & Scheduling features require the Premium edition.', 'archondigital-autoblog' )
			);
		}

		$auth_err = $this->authorize_article_access( $article_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		try {
			$slot = ScheduleCalculator::parse_future_datetime( $local_datetime, $timezone_id, $now_utc_override );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_result( 'invalid_schedule_time', $e->getMessage() );
		}

		return $this->with_article_lock(
			$article_id,
			function () use ( $article_id, $slot, $user_id ): array {
				$article = $this->articles->find_by_id( $article_id );
				if ( $article === null ) {
					return $this->error_result( 'article_not_found', __( 'Article not found.', 'archondigital-autoblog' ) );
				}

				$post_id = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
				$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $post ) ) {
					return $this->error_result( 'wp_post_missing', __( 'Linked WordPress post is missing.', 'archondigital-autoblog' ) );
				}

				$resolved_batch_id = $this->resolve_article_batch_id( $article );
				$prev_status       = (string) ( $post->post_status ?? '' );

				if ( $prev_status === 'future' && (string) ( $post->post_date_gmt ?? '' ) === $slot['utc_mysql'] ) {
					return array(
						'ok'            => true,
						'noop'          => true,
						'idempotent'    => true,
						'article_id'    => $article_id,
						'post_id'       => $post_id,
						'post_status'   => 'future',
						'scheduled_utc' => $slot['utc_mysql'],
						'scheduled_loc' => $slot['local_mysql'],
						'timezone'      => $slot['timezone'],
						'message'       => __( 'Article is already scheduled for that exact publication time.', 'archondigital-autoblog' ),
					);
				}

				if ( $prev_status !== 'future' ) {
					return $this->error_result(
						'not_scheduled',
						__( 'Only scheduled posts can be rescheduled.', 'archondigital-autoblog' )
					);
				}

				$occupied = ScheduleCalculator::get_occupied_future_timestamps( $post_id, $this->db );
				if ( ScheduleCalculator::has_slot_collision( $slot['utc_timestamp'], $occupied ) ) {
					return $this->error_result(
						'schedule_time_collision',
						__( 'Another WordPress post is already scheduled at that time.', 'archondigital-autoblog' )
					);
				}

				$qg = $this->quality_gate->evaluate( $article_id, null, true );
				if ( ! $qg->passed ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'quality_gate_failed',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'scheduled_at'    => $slot['utc_mysql'],
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => $qg->first_error_code(),
							'error_message'   => $qg->summary_message(),
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return array(
						'ok'           => false,
						'error_code'   => $qg->first_error_code(),
						'message'      => $qg->summary_message(),
						'quality_gate' => $qg->to_array(),
					);
				}

				return $this->apply_wp_schedule(
					$article_id,
					$post_id,
					$prev_status,
					$slot,
					'rescheduled',
					$user_id,
					$resolved_batch_id,
					$qg
				);
			}
		);
	}

	/**
	 * Cancel an active WordPress `future` schedule and revert post to `draft`.
	 * Idempotent when post is already `draft`. Never deletes the article or alters job status.
	 *
	 * @return array<string,mixed>
	 */
	public function cancel_schedule( int $article_id, int $user_id ): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Publishing & Scheduling features require the Premium edition.', 'archondigital-autoblog' )
			);
		}

		$auth_err = $this->authorize_article_access( $article_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		return $this->with_article_lock(
			$article_id,
			function () use ( $article_id, $user_id ): array {
				$article = $this->articles->find_by_id( $article_id );
				if ( $article === null ) {
					return $this->error_result( 'article_not_found', __( 'Article not found.', 'archondigital-autoblog' ) );
				}

				$post_id = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
				$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $post ) ) {
					return $this->error_result( 'wp_post_missing', __( 'Linked WordPress post is missing.', 'archondigital-autoblog' ) );
				}

				$resolved_batch_id = $this->resolve_article_batch_id( $article );
				$prev_status       = (string) ( $post->post_status ?? '' );

				if ( $prev_status === 'draft' ) {
					$this->sync_article_status( $article_id, 'draft', array( 'draft', 'future' ) );
					return array(
						'ok'          => true,
						'noop'        => true,
						'idempotent'  => true,
						'article_id'  => $article_id,
						'post_id'     => $post_id,
						'post_status' => 'draft',
						'message'     => __( 'Article schedule is already cancelled (Draft).', 'archondigital-autoblog' ),
					);
				}

				if ( $prev_status !== 'future' ) {
					return $this->error_result(
						'cannot_cancel_status',
						__( 'Only scheduled posts can have their schedule cancelled.', 'archondigital-autoblog' )
					);
				}

				PublishingHooks::begin_internal_transition( $post_id );
				try {
					if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
						wp_clear_scheduled_hook( 'publish_future_post', array( $post_id ) );
					}
					$updated = wp_update_post(
						array(
							'ID'            => $post_id,
							'post_status'   => 'draft',
							'post_date_gmt' => '0000-00-00 00:00:00',
							'edit_date'     => true,
						),
						true
					);
				} finally {
					PublishingHooks::end_internal_transition( $post_id );
				}

				if ( is_wp_error( $updated ) ) {
					$msg = $updated->get_error_message();
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'schedule_cancel_failed',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'result'          => PublicationEventRepository::RESULT_FAILED,
							'error_code'      => 'wp_update_failed',
							'error_message'   => $msg,
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
					return $this->error_result( 'wp_update_failed', __( 'Failed to cancel scheduled publication in WordPress.', 'archondigital-autoblog' ) );
				}

				$reloaded = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $reloaded ) || (string) ( $reloaded->post_status ?? '' ) !== 'draft' ) {
					return $this->error_result( 'status_verify_failed', __( 'WordPress post did not revert to Draft cleanly.', 'archondigital-autoblog' ) );
				}

				$this->sync_article_status( $article_id, 'draft', array( 'draft', 'future' ) );
				if ( function_exists( 'delete_post_meta' ) ) {
					delete_post_meta( $post_id, '_adab_scheduled_at_utc' );
					delete_post_meta( $post_id, '_adab_scheduled_tz' );
				}

				$this->events->record(
					array(
						'article_id'      => $article_id,
						'batch_id'        => $resolved_batch_id,
						'event_type'      => 'schedule_cancelled',
						'previous_status' => $prev_status,
						'new_status'      => 'draft',
						'result'          => PublicationEventRepository::RESULT_SUCCESS,
						'actor_user_id'   => $user_id > 0 ? $user_id : null,
					)
				);

				return array(
					'ok'          => true,
					'noop'        => false,
					'article_id'  => $article_id,
					'post_id'     => $post_id,
					'post_status' => 'draft',
					'message'     => __( 'Scheduled publication cancelled; article returned to Draft.', 'archondigital-autoblog' ),
				);
			}
		);
	}

	/**
	 * Immediately publish a Draft/Scheduled article after Quality Gate & explicit confirmation.
	 *
	 * @return array<string,mixed>
	 */
	public function publish_now( int $article_id, int $user_id, bool $confirmed = false ): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Publishing & Scheduling features require the Premium edition.', 'archondigital-autoblog' )
			);
		}

		if ( ! $confirmed ) {
			return $this->error_result(
				'confirmation_required',
				__( 'Explicit confirmation is required before publishing immediately.', 'archondigital-autoblog' )
			);
		}

		$auth_err = $this->authorize_article_access( $article_id, $user_id );
		if ( $auth_err !== null ) {
			return $auth_err;
		}

		return $this->execute_publish( $article_id, $user_id, null, 'published_now' );
	}

	/**
	 * Attempt optional automatic publication right after Draft generation completes.
	 * Never throws; returns structured skip/blocked/success result.
	 *
	 * @return array<string,mixed>
	 */
	public function try_auto_publish( int $article_id, int $actor_user_id = 0, ?int $batch_id = null ): array {
		if ( ! PublishingSettings::is_auto_publish_enabled() ) {
			return array(
				'ok'         => false,
				'skipped'    => true,
				'error_code' => 'auto_publish_disabled',
				'message'    => __( 'Auto-publish is disabled; article kept as Draft.', 'archondigital-autoblog' ),
			);
		}

		if ( ! $this->is_engine_available() ) {
			return array(
				'ok'         => false,
				'skipped'    => true,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Auto-publish requires Premium edition.', 'archondigital-autoblog' ),
			);
		}

		if ( $actor_user_id > 0 && function_exists( 'user_can' ) && ! user_can( $actor_user_id, Capabilities::MANAGE_CONTENT ) ) {
			$this->events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => 'auto_publish_blocked',
					'previous_status' => 'draft',
					'new_status'      => 'draft',
					'result'          => PublicationEventRepository::RESULT_BLOCKED,
					'error_code'      => 'capability_denied',
					'error_message'   => __( 'Actor lacks publish capability; article remained Draft.', 'archondigital-autoblog' ),
					'actor_user_id'   => $actor_user_id,
				)
			);
			return $this->error_result( 'capability_denied', __( 'Actor lacks publish capability.', 'archondigital-autoblog' ) );
		}

		return $this->execute_publish( $article_id, $actor_user_id, $batch_id, 'auto_published' );
	}

	/**
	 * Build a non-mutating sequential schedule preview for completed Stage 5 jobs.
	 *
	 * @param int[] $job_ids
	 * @return array<string,mixed>
	 */
	public function preview_bulk_schedule(
		array $job_ids,
		string $start_local_datetime,
		int $interval_minutes,
		?string $timezone_id,
		int $user_id,
		?int $now_utc_override = null
	): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Bulk scheduled publishing requires the Premium edition.', 'archondigital-autoblog' )
			);
		}

		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) && ! ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) ) ) {
			return $this->error_result( 'forbidden', __( 'You do not have permission to schedule articles.', 'archondigital-autoblog' ) );
		}

		$clean_ids = $this->sanitize_positive_ids( $job_ids );
		if ( empty( $clean_ids ) ) {
			return $this->error_result( 'no_jobs_selected', __( 'Select at least one completed bulk article to schedule.', 'archondigital-autoblog' ) );
		}

		try {
			$start_slot = ScheduleCalculator::parse_future_datetime( $start_local_datetime, $timezone_id, $now_utc_override );
			$tz         = ScheduleCalculator::resolve_timezone( $timezone_id );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_result( 'invalid_schedule_time', $e->getMessage() );
		}

		$interval_mins = max( PublishingSettings::MIN_INTERVAL_MINS, min( PublishingSettings::MAX_INTERVAL_MINS, $interval_minutes ) );
		$interval_secs = $interval_mins * 60;
		$occupied      = ScheduleCalculator::get_occupied_future_timestamps( 0, $this->db );
		$next_base_ts  = $start_slot['utc_timestamp'];

		$items       = array();
		$ready_count = 0;
		$fail_count  = 0;

		foreach ( $clean_ids as $job_id ) {
			$resolved = $this->resolve_completed_job_article( $job_id, $user_id );
			if ( ! $resolved['ok'] ) {
				$fail_count++;
				$items[] = array(
					'job_id'        => $job_id,
					'article_id'    => $resolved['article_id'] ?? 0,
					'title'         => $resolved['title'] ?? '',
					'eligible'      => false,
					'error_code'    => (string) $resolved['error_code'],
					'message'       => (string) $resolved['message'],
					'scheduled_loc' => '',
					'scheduled_utc' => '',
					'quality_gate'  => null,
				);
				continue;
			}

			$article_id = (int) $resolved['article_id'];
			$qg         = $this->quality_gate->evaluate( $article_id, null, false );
			if ( ! $qg->passed ) {
				$fail_count++;
				$items[] = array(
					'job_id'        => $job_id,
					'article_id'    => $article_id,
					'title'         => (string) $resolved['title'],
					'eligible'      => false,
					'error_code'    => $qg->first_error_code(),
					'message'       => $qg->summary_message(),
					'scheduled_loc' => '',
					'scheduled_utc' => '',
					'quality_gate'  => $qg->to_array(),
				);
				continue;
			}

			$slot         = ScheduleCalculator::allocate_next_unique_slot( $next_base_ts, $interval_secs, $tz, $occupied );
			$next_base_ts = $slot['utc_timestamp'] + $interval_secs;
			$ready_count++;

			$items[] = array(
				'job_id'        => $job_id,
				'article_id'    => $article_id,
				'title'         => (string) $resolved['title'],
				'eligible'      => true,
				'error_code'    => '',
				'message'       => __( 'Ready to schedule', 'archondigital-autoblog' ),
				'scheduled_loc' => $slot['local_mysql'],
				'scheduled_utc' => $slot['utc_mysql'],
				'timezone'      => $slot['timezone'],
				'quality_gate'  => $qg->to_array(),
			);
		}

		return array(
			'ok'               => true,
			'timezone'         => $tz->getName(),
			'interval_minutes' => $interval_mins,
			'ready_count'      => $ready_count,
			'blocked_count'    => $fail_count,
			'items'            => $items,
		);
	}

	/**
	 * Schedule selected completed bulk jobs sequentially.
	 * Each article is processed independently; a failed article never blocks valid siblings
	 * and never modifies Stage 5 `adab_jobs.status`.
	 *
	 * @param int[] $job_ids
	 * @return array<string,mixed>
	 */
	public function schedule_bulk_articles(
		array $job_ids,
		string $start_local_datetime,
		int $interval_minutes,
		?string $timezone_id,
		int $user_id,
		?int $now_utc_override = null
	): array {
		if ( ! $this->is_engine_available() ) {
			return $this->error_result(
				'feature_unavailable',
				__( 'Bulk scheduled publishing requires the Premium edition.', 'archondigital-autoblog' )
			);
		}

		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) && ! ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) ) ) {
			return $this->error_result( 'forbidden', __( 'You do not have permission to schedule articles.', 'archondigital-autoblog' ) );
		}

		$clean_ids = $this->sanitize_positive_ids( $job_ids );
		if ( empty( $clean_ids ) ) {
			return $this->error_result( 'no_jobs_selected', __( 'Select at least one completed bulk article to schedule.', 'archondigital-autoblog' ) );
		}

		try {
			$start_slot = ScheduleCalculator::parse_future_datetime( $start_local_datetime, $timezone_id, $now_utc_override );
			$tz         = ScheduleCalculator::resolve_timezone( $timezone_id );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_result( 'invalid_schedule_time', $e->getMessage() );
		}

		$interval_mins = max( PublishingSettings::MIN_INTERVAL_MINS, min( PublishingSettings::MAX_INTERVAL_MINS, $interval_minutes ) );
		$interval_secs = $interval_mins * 60;
		$occupied      = ScheduleCalculator::get_occupied_future_timestamps( 0, $this->db );
		$next_base_ts  = $start_slot['utc_timestamp'];

		$results         = array();
		$scheduled_count = 0;
		$failed_count    = 0;

		foreach ( $clean_ids as $job_id ) {
			$resolved = $this->resolve_completed_job_article( $job_id, $user_id );
			if ( ! $resolved['ok'] ) {
				$failed_count++;
				$aid = isset( $resolved['article_id'] ) ? (int) $resolved['article_id'] : 0;
				$bid = isset( $resolved['batch_id'] ) ? (int) $resolved['batch_id'] : null;
				if ( $aid > 0 ) {
					$this->events->record(
						array(
							'article_id'      => $aid,
							'batch_id'        => $bid,
							'event_type'      => 'bulk_schedule_failed',
							'previous_status' => (string) ( $resolved['wp_status'] ?? 'unknown' ),
							'new_status'      => (string) ( $resolved['wp_status'] ?? 'unknown' ),
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => (string) $resolved['error_code'],
							'error_message'   => (string) $resolved['message'],
							'actor_user_id'   => $user_id > 0 ? $user_id : null,
						)
					);
				}
				$results[] = array(
					'job_id'     => $job_id,
					'article_id' => $aid,
					'title'      => (string) ( $resolved['title'] ?? '' ),
					'ok'         => false,
					'error_code' => (string) $resolved['error_code'],
					'message'    => (string) $resolved['message'],
				);
				continue;
			}

			$article_id = (int) $resolved['article_id'];
			$batch_id   = (int) $resolved['batch_id'];

			$res = $this->with_article_lock(
				$article_id,
				function () use ( $article_id, $batch_id, $next_base_ts, $user_id, $tz, $interval_secs, &$occupied ): array {
					$article = $this->articles->find_by_id( $article_id );
					if ( $article === null ) {
						return $this->error_result( 'article_not_found', __( 'Article record missing.', 'archondigital-autoblog' ) );
					}

					$post_id     = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
					$post        = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
					$prev_status = is_object( $post ) ? (string) ( $post->post_status ?? 'draft' ) : 'missing';

					if ( ! is_object( $post ) || $prev_status !== 'draft' ) {
						$err_code = $prev_status === 'future' ? 'already_scheduled' : ( $prev_status === 'publish' ? 'already_published' : 'invalid_post_status' );
						$err_msg  = __( 'Article is not in Draft status and cannot be scheduled.', 'archondigital-autoblog' );
						$this->events->record(
							array(
								'article_id'      => $article_id,
								'batch_id'        => $batch_id > 0 ? $batch_id : null,
								'event_type'      => 'bulk_schedule_blocked',
								'previous_status' => $prev_status,
								'new_status'      => $prev_status,
								'result'          => PublicationEventRepository::RESULT_BLOCKED,
								'error_code'      => $err_code,
								'error_message'   => $err_msg,
								'actor_user_id'   => $user_id > 0 ? $user_id : null,
							)
						);
						return $this->error_result( $err_code, $err_msg );
					}

					$qg = $this->quality_gate->evaluate( $article_id, null, false );
					if ( ! $qg->passed ) {
						$this->events->record(
							array(
								'article_id'      => $article_id,
								'batch_id'        => $batch_id > 0 ? $batch_id : null,
								'event_type'      => 'quality_gate_failed',
								'previous_status' => $prev_status,
								'new_status'      => $prev_status,
								'result'          => PublicationEventRepository::RESULT_BLOCKED,
								'error_code'      => $qg->first_error_code(),
								'error_message'   => $qg->summary_message(),
								'actor_user_id'   => $user_id > 0 ? $user_id : null,
							)
						);
						return array(
							'ok'           => false,
							'error_code'   => $qg->first_error_code(),
							'message'      => $qg->summary_message(),
							'quality_gate' => $qg->to_array(),
						);
					}

					// Allocate slot only after post eligibility & Quality Gate pass, verifying live DB occupied slots
					// inside the lock without polluting shared $occupied before apply_wp_schedule() succeeds.
					$live_occupied    = ScheduleCalculator::get_occupied_future_timestamps( $post_id, $this->db );
					$working_occupied = $occupied;
					foreach ( $live_occupied as $ts => $flag ) {
						$working_occupied[ $ts ] = true;
					}
					$final_slot = ScheduleCalculator::allocate_next_unique_slot(
						$next_base_ts,
						$interval_secs,
						$tz,
						$working_occupied
					);

					$applied = $this->apply_wp_schedule(
						$article_id,
						$post_id,
						$prev_status,
						$final_slot,
						'bulk_scheduled',
						$user_id,
						$batch_id > 0 ? $batch_id : null,
						$qg
					);
					if ( ! empty( $applied['ok'] ) ) {
						$used_ts = isset( $applied['utc_timestamp'] ) ? (int) $applied['utc_timestamp'] : $final_slot['utc_timestamp'];
						$occupied[ $used_ts ]                              = true;
						$occupied[ (int) ( floor( $used_ts / 60 ) * 60 ) ] = true;
					}

					return $applied;
				}
			);

			if ( ! empty( $res['ok'] ) ) {
				$scheduled_count++;
				$used_ts      = isset( $res['utc_timestamp'] ) ? (int) $res['utc_timestamp'] : (int) strtotime( (string) ( $res['scheduled_utc'] ?? '' ) . ' UTC' );
				$next_base_ts = $used_ts + $interval_secs;
			} else {
				$failed_count++;
			}

			$results[] = array(
				'job_id'        => $job_id,
				'article_id'    => $article_id,
				'title'         => (string) $resolved['title'],
				'ok'            => ! empty( $res['ok'] ),
				'error_code'    => (string) ( $res['error_code'] ?? '' ),
				'message'       => (string) ( $res['message'] ?? '' ),
				'scheduled_loc' => (string) ( $res['scheduled_loc'] ?? '' ),
				'scheduled_utc' => (string) ( $res['scheduled_utc'] ?? '' ),
			);
		}

		return array(
			'ok'              => $scheduled_count > 0 || $failed_count === 0,
			'scheduled_count' => $scheduled_count,
			'failed_count'    => $failed_count,
			'timezone'        => $tz->getName(),
			'interval_minutes'=> $interval_mins,
			'results'         => $results,
			'message'         => sprintf(
				/* translators: 1: scheduled count, 2: blocked/failed count */
				__( 'Bulk scheduling finished: %1$d scheduled, %2$d blocked/skipped.', 'archondigital-autoblog' ),
				$scheduled_count,
				$failed_count
			),
		);
	}

	/**
	 * Fetch articles owned by user (or all for MANAGE_SETTINGS) for single-article management.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_manageable_articles( int $user_id, int $limit = 40 ): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;
		if ( ! is_object( $conn ) || ! Database::table_exists( 'articles' ) ) {
			return array();
		}

		$limit          = max( 1, min( 100, $limit ) );
		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;
		$can_all        = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );

		if ( $can_all ) {
			$rows = $conn->get_results(
				$conn->prepare(
					"SELECT a.id, a.job_id, a.title, a.status, a.public_post_id, a.created_at, a.updated_at,
					        p.post_status AS wp_status, p.post_date AS wp_post_date, p.post_date_gmt AS wp_post_date_gmt, p.post_author
					 FROM {$articles_table} a
					 LEFT JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE (p.post_status IS NULL OR p.post_status != 'trash')
					 ORDER BY a.id DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $conn->get_results(
				$conn->prepare(
					"SELECT a.id, a.job_id, a.title, a.status, a.public_post_id, a.created_at, a.updated_at,
					        p.post_status AS wp_status, p.post_date AS wp_post_date, p.post_date_gmt AS wp_post_date_gmt, p.post_author
					 FROM {$articles_table} a
					 INNER JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE p.post_author = %d AND p.post_status != 'trash'
					 ORDER BY a.id DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					max( 1, $user_id ),
					$limit
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch completed Stage 5 bulk jobs eligible for Bulk Scheduled Publishing UI.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_completed_bulk_jobs_for_scheduling( int $user_id, int $limit = 60 ): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;
		if ( ! is_object( $conn ) || ! Database::table_exists( 'jobs' ) || ! Database::table_exists( 'articles' ) ) {
			return array();
		}

		$limit          = max( 1, min( 150, $limit ) );
		$jobs_table     = Database::table_name( 'jobs' );
		$batches_table  = Database::table_name( 'batches' );
		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;
		$can_all        = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );

		if ( $can_all ) {
			$rows = $conn->get_results(
				$conn->prepare(
					"SELECT j.id AS job_id, j.batch_id, j.article_id, b.name AS batch_name,
					        a.title AS article_title, a.public_post_id, a.status AS article_status,
					        p.post_status AS wp_status, p.post_date AS wp_post_date, p.post_date_gmt AS wp_post_date_gmt
					 FROM {$jobs_table} j
					 INNER JOIN {$batches_table} b ON b.id = j.batch_id
					 INNER JOIN {$articles_table} a ON a.id = j.article_id
					 INNER JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE j.status = 'completed'
					   AND p.post_status IN ('draft', 'future')
					 ORDER BY j.id DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $conn->get_results(
				$conn->prepare(
					"SELECT j.id AS job_id, j.batch_id, j.article_id, b.name AS batch_name,
					        a.title AS article_title, a.public_post_id, a.status AS article_status,
					        p.post_status AS wp_status, p.post_date AS wp_post_date, p.post_date_gmt AS wp_post_date_gmt
					 FROM {$jobs_table} j
					 INNER JOIN {$batches_table} b ON b.id = j.batch_id
					 INNER JOIN {$articles_table} a ON a.id = j.article_id
					 INNER JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE j.status = 'completed'
					   AND b.user_id = %d
					   AND p.post_status IN ('draft', 'future')
					 ORDER BY j.id DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					max( 1, $user_id ),
					$limit
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Report WP-Cron readiness and overdue `future` posts for Admin warning banner.
	 *
	 * @return array{wp_cron_disabled:bool,overdue_future_count:int,timezone:string}
	 */
	public function get_cron_diagnostics(): array {
		global $wpdb;
		$conn     = $this->db ?? $wpdb;
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$overdue  = 0;

		if ( is_object( $conn ) && ! empty( $conn->posts ) ) {
			$now_utc = Database::now_utc();
			$overdue = (int) $conn->get_var(
				$conn->prepare(
					"SELECT COUNT(*) FROM {$conn->posts}
					 WHERE post_type = 'post'
					   AND post_status = 'future'
					   AND post_date_gmt != '0000-00-00 00:00:00'
					   AND post_date_gmt <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$now_utc
				)
			);
		}

		return array(
			'wp_cron_disabled'     => $disabled,
			'overdue_future_count' => $overdue,
			'timezone'             => ScheduleCalculator::wp_timezone()->getName(),
		);
	}

	/**
	 * Authorize user access to a specific article (`manage_adab_content` + post ownership unless global override).
	 *
	 * @return array<string,mixed>|null Null when authorized, error result otherwise.
	 */
	public function authorize_article_access( int $article_id, int $user_id ): ?array {
		$has_cap = Capabilities::can( Capabilities::MANAGE_CONTENT )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, Capabilities::MANAGE_CONTENT ) );
		if ( ! $has_cap ) {
			return $this->error_result( 'forbidden', __( 'You do not have permission to publish or schedule articles.', 'archondigital-autoblog' ) );
		}

		$article = $this->articles->find_by_id( $article_id );
		if ( $article === null ) {
			return $this->error_result( 'article_not_found', __( 'Article not found.', 'archondigital-autoblog' ) );
		}

		$can_others = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );
		if ( $can_others ) {
			return null;
		}

		$post_id = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
		$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$author  = is_object( $post ) ? (int) ( $post->post_author ?? 0 ) : 0;
		if ( $user_id <= 0 || $author !== $user_id ) {
			return $this->error_result( 'forbidden', __( 'You do not own this article.', 'archondigital-autoblog' ) );
		}

		return null;
	}

	public function is_engine_available(): bool {
		return $this->features->is_available( 'publishing_workflow' )
			&& $this->features->is_available( 'scheduling_automation' );
	}

	/**
	 * Shared locked execution path for `publish_now` and `auto_published`.
	 *
	 * @return array<string,mixed>
	 */
	private function execute_publish(
		int $article_id,
		int $actor_user_id,
		?int $explicit_batch_id,
		string $event_type
	): array {
		return $this->with_article_lock(
			$article_id,
			function () use ( $article_id, $actor_user_id, $explicit_batch_id, $event_type ): array {
				$article = $this->articles->find_by_id( $article_id );
				if ( $article === null ) {
					return $this->error_result( 'article_not_found', __( 'Article not found.', 'archondigital-autoblog' ) );
				}

				$post_id = isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
				$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $post ) ) {
					return $this->error_result( 'wp_post_missing', __( 'Linked WordPress post is missing.', 'archondigital-autoblog' ) );
				}

				$resolved_batch_id = $explicit_batch_id ?? $this->resolve_article_batch_id( $article );
				$prev_status       = (string) ( $post->post_status ?? 'draft' );

				// Idempotency: if already published in WP, sync article table and return cleanly.
				if ( $prev_status === 'publish' ) {
					$this->sync_article_status( $article_id, 'publish', array( 'draft', 'future', 'publish' ) );
					return array(
						'ok'          => true,
						'noop'        => true,
						'idempotent'  => true,
						'article_id'  => $article_id,
						'post_id'     => $post_id,
						'post_status' => 'publish',
						'message'     => __( 'Article is already published.', 'archondigital-autoblog' ),
					);
				}

				// Quality Gate mandatory for BOTH Publish Now and Auto-Publish.
				$allow_future = ( $event_type === 'published_now' && $prev_status === 'future' );
				$qg           = $this->quality_gate->evaluate( $article_id, null, $allow_future );
				if ( ! $qg->passed ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'quality_gate_failed',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'result'          => PublicationEventRepository::RESULT_BLOCKED,
							'error_code'      => $qg->first_error_code(),
							'error_message'   => $qg->summary_message(),
							'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
						)
					);
					return array(
						'ok'           => false,
						'error_code'   => $qg->first_error_code(),
						'message'      => $qg->summary_message(),
						'quality_gate' => $qg->to_array(),
					);
				}

				$now_utc   = Database::now_utc();
				$now_local = function_exists( 'get_date_from_gmt' ) ? get_date_from_gmt( $now_utc, 'Y-m-d H:i:s' ) : $now_utc;

				PublishingHooks::begin_internal_transition( $post_id );
				try {
					if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
						wp_clear_scheduled_hook( 'publish_future_post', array( $post_id ) );
					}
					$updated = wp_update_post(
						array(
							'ID'            => $post_id,
							'post_status'   => 'publish',
							'post_date'     => $now_local,
							'post_date_gmt' => $now_utc,
							'edit_date'     => true,
						),
						true
					);
				} finally {
					PublishingHooks::end_internal_transition( $post_id );
				}

				if ( is_wp_error( $updated ) ) {
					$msg = $updated->get_error_message();
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'publish_failed',
							'previous_status' => $prev_status,
							'new_status'      => $prev_status,
							'result'          => PublicationEventRepository::RESULT_FAILED,
							'error_code'      => 'wp_publish_failed',
							'error_message'   => $msg,
							'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
						)
					);
					return $this->error_result( 'wp_publish_failed', __( 'Failed to publish WordPress post.', 'archondigital-autoblog' ) );
				}

				$reloaded = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
				if ( ! is_object( $reloaded ) || (string) ( $reloaded->post_status ?? '' ) !== 'publish' ) {
					$this->events->record(
						array(
							'article_id'      => $article_id,
							'batch_id'        => $resolved_batch_id,
							'event_type'      => 'publish_failed',
							'previous_status' => $prev_status,
							'new_status'      => is_object( $reloaded ) ? (string) $reloaded->post_status : 'unknown',
							'result'          => PublicationEventRepository::RESULT_FAILED,
							'error_code'      => 'status_verify_failed',
							'error_message'   => __( 'Post did not retain publish status after update.', 'archondigital-autoblog' ),
							'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
						)
					);
					return $this->error_result( 'status_verify_failed', __( 'Post did not retain published status.', 'archondigital-autoblog' ) );
				}

				$this->sync_article_status( $article_id, 'publish', array( 'draft', 'future', 'publish' ) );
				if ( function_exists( 'update_post_meta' ) ) {
					update_post_meta( $post_id, '_adab_published_at', $now_utc );
					delete_post_meta( $post_id, '_adab_scheduled_at_utc' );
					delete_post_meta( $post_id, '_adab_scheduled_tz' );
				}

				$this->events->record(
					array(
						'article_id'      => $article_id,
						'batch_id'        => $resolved_batch_id,
						'event_type'      => $event_type,
						'previous_status' => $prev_status,
						'new_status'      => 'publish',
						'result'          => PublicationEventRepository::RESULT_SUCCESS,
						'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
					)
				);

				Logger::info(
					'publishing',
					'Article published after Quality Gate.',
					array(
						'article_id' => $article_id,
						'post_id'    => $post_id,
						'event_type' => $event_type,
					)
				);

				return array(
					'ok'           => true,
					'noop'         => false,
					'article_id'   => $article_id,
					'post_id'      => $post_id,
					'post_status'  => 'publish',
					'quality_gate' => $qg->to_array(),
					'message'      => $event_type === 'auto_published'
						? __( 'Article passed Quality Gate and was auto-published.', 'archondigital-autoblog' )
						: __( 'Article passed Quality Gate and is now published.', 'archondigital-autoblog' ),
				);
			}
		);
	}

	/**
	 * Apply WordPress native `future` scheduling and verify post state & cron event.
	 *
	 * @param array{timezone:string,local_mysql:string,utc_mysql:string,utc_timestamp:int} $slot
	 * @return array<string,mixed>
	 */
	private function apply_wp_schedule(
		int $article_id,
		int $post_id,
		string $prev_status,
		array $slot,
		string $event_type,
		int $actor_user_id,
		?int $batch_id,
		QualityGateResult $qg
	): array {
		PublishingHooks::begin_internal_transition( $post_id );
		try {
			$updated = wp_update_post(
				array(
					'ID'            => $post_id,
					'post_status'   => 'future',
					'post_date'     => $slot['local_mysql'],
					'post_date_gmt' => $slot['utc_mysql'],
					'edit_date'     => true,
				),
				true
			);
		} finally {
			PublishingHooks::end_internal_transition( $post_id );
		}

		if ( is_wp_error( $updated ) ) {
			$msg = $updated->get_error_message();
			$this->events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => $event_type . '_failed',
					'previous_status' => $prev_status,
					'new_status'      => $prev_status,
					'scheduled_at'    => $slot['utc_mysql'],
					'result'          => PublicationEventRepository::RESULT_FAILED,
					'error_code'      => 'wp_schedule_failed',
					'error_message'   => $msg,
					'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
				)
			);
			return $this->error_result( 'wp_schedule_failed', __( 'WordPress could not schedule the article.', 'archondigital-autoblog' ) );
		}

		$reloaded = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if (
			! is_object( $reloaded )
			|| (string) ( $reloaded->post_status ?? '' ) !== 'future'
			|| (string) ( $reloaded->post_date_gmt ?? '' ) !== $slot['utc_mysql']
		) {
			$actual_status = is_object( $reloaded ) ? (string) ( $reloaded->post_status ?? 'unknown' ) : 'missing';
			$this->events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => $event_type . '_failed',
					'previous_status' => $prev_status,
					'new_status'      => $actual_status,
					'scheduled_at'    => $slot['utc_mysql'],
					'result'          => PublicationEventRepository::RESULT_FAILED,
					'error_code'      => 'schedule_verify_failed',
					'error_message'   => __( 'Post status or scheduled GMT timestamp did not match after update.', 'archondigital-autoblog' ),
					'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
				)
			);
			return $this->error_result( 'schedule_verify_failed', __( 'Scheduled time verification failed after WordPress update.', 'archondigital-autoblog' ) );
		}

		// Ensure WordPress native `publish_future_post` event is scheduled (never create a parallel custom cron hook).
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			$next = wp_next_scheduled( 'publish_future_post', array( $post_id ) );
			if ( $next === false || (int) $next !== $slot['utc_timestamp'] ) {
				if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
					wp_clear_scheduled_hook( 'publish_future_post', array( $post_id ) );
				}
				wp_schedule_single_event( $slot['utc_timestamp'], 'publish_future_post', array( $post_id ) );
			}
		}

		$this->sync_article_status( $article_id, 'future', array( 'draft', 'future' ) );
		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $post_id, '_adab_scheduled_at_utc', $slot['utc_mysql'] );
			update_post_meta( $post_id, '_adab_scheduled_tz', $slot['timezone'] );
		}

		$this->events->record(
			array(
				'article_id'      => $article_id,
				'batch_id'        => $batch_id,
				'event_type'      => $event_type,
				'previous_status' => $prev_status,
				'new_status'      => 'future',
				'scheduled_at'    => $slot['utc_mysql'],
				'result'          => PublicationEventRepository::RESULT_SUCCESS,
				'actor_user_id'   => $actor_user_id > 0 ? $actor_user_id : null,
			)
		);

		Logger::info(
			'publishing',
			'Article scheduled via native WordPress future status.',
			array(
				'article_id'   => $article_id,
				'post_id'      => $post_id,
				'event_type'   => $event_type,
				'scheduled_at' => $slot['utc_mysql'],
				'timezone'     => $slot['timezone'],
			)
		);

		return array(
			'ok'            => true,
			'noop'          => false,
			'article_id'    => $article_id,
			'post_id'       => $post_id,
			'post_status'   => 'future',
			'scheduled_utc' => $slot['utc_mysql'],
			'scheduled_loc' => $slot['local_mysql'],
			'utc_timestamp' => $slot['utc_timestamp'],
			'timezone'      => $slot['timezone'],
			'quality_gate'  => $qg->to_array(),
			'message'       => sprintf(
				/* translators: 1: local date time, 2: timezone name */
				__( 'Article scheduled for %1$s (%2$s).', 'archondigital-autoblog' ),
				$slot['local_mysql'],
				$slot['timezone']
			),
		);
	}

	/**
	 * Resolve and authorize a completed Stage 5 job + its linked article for bulk scheduling.
	 *
	 * @return array<string,mixed>
	 */
	private function resolve_completed_job_article( int $job_id, int $user_id ): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;
		if ( ! is_object( $conn ) || ! Database::table_exists( 'jobs' ) ) {
			return $this->error_result( 'db_unavailable', __( 'Database unavailable.', 'archondigital-autoblog' ) );
		}

		$jobs_table     = Database::table_name( 'jobs' );
		$batches_table  = Database::table_name( 'batches' );
		$articles_table = Database::table_name( 'articles' );

		$row = $conn->get_row(
			$conn->prepare(
				"SELECT j.id AS job_id, j.batch_id, j.status AS job_status, j.article_id,
				        b.user_id AS batch_owner_id,
				        a.id AS resolved_article_id, a.job_id AS article_job_id, a.title, a.public_post_id, a.status AS article_status
				 FROM {$jobs_table} j
				 LEFT JOIN {$batches_table} b ON b.id = j.batch_id
				 LEFT JOIN {$articles_table} a ON a.id = j.article_id
				 WHERE j.id = %d
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$job_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return $this->error_result( 'job_not_found', __( 'Bulk job not found.', 'archondigital-autoblog' ) );
		}

		if ( (string) ( $row['job_status'] ?? '' ) !== 'completed' ) {
			return $this->error_result(
				'job_not_completed',
				__( 'Only completed Stage 5 jobs can be scheduled.', 'archondigital-autoblog' )
			);
		}

		$article_id = isset( $row['resolved_article_id'] ) ? (int) $row['resolved_article_id'] : 0;
		$art_job_id = isset( $row['article_job_id'] ) ? (int) $row['article_job_id'] : 0;
		$batch_id   = isset( $row['batch_id'] ) ? (int) $row['batch_id'] : 0;
		$post_id    = isset( $row['public_post_id'] ) ? (int) $row['public_post_id'] : 0;

		if ( $article_id <= 0 || $art_job_id !== $job_id || $post_id <= 0 ) {
			return array(
				'ok'         => false,
				'article_id' => $article_id,
				'batch_id'   => $batch_id,
				'title'      => (string) ( $row['title'] ?? '' ),
				'error_code' => 'article_relation_invalid',
				'message'    => __( 'Job does not point to a valid generated article relation.', 'archondigital-autoblog' ),
			);
		}

		$can_others = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && ( user_can( $user_id, Capabilities::MANAGE_SETTINGS ) || user_can( $user_id, 'edit_others_posts' ) ) );
		if ( ! $can_others && (int) ( $row['batch_owner_id'] ?? 0 ) !== $user_id ) {
			return array(
				'ok'         => false,
				'article_id' => $article_id,
				'batch_id'   => $batch_id,
				'title'      => (string) ( $row['title'] ?? '' ),
				'error_code' => 'forbidden',
				'message'    => __( 'You do not own this bulk job.', 'archondigital-autoblog' ),
			);
		}

		$post      = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$wp_status = is_object( $post ) ? (string) ( $post->post_status ?? '' ) : 'missing';

		if ( $wp_status === 'future' ) {
			return array(
				'ok'         => false,
				'article_id' => $article_id,
				'batch_id'   => $batch_id,
				'title'      => (string) ( $row['title'] ?? '' ),
				'wp_status'  => $wp_status,
				'error_code' => 'already_scheduled',
				'message'    => __( 'Article already has an active schedule.', 'archondigital-autoblog' ),
			);
		}

		if ( $wp_status === 'publish' ) {
			return array(
				'ok'         => false,
				'article_id' => $article_id,
				'batch_id'   => $batch_id,
				'title'      => (string) ( $row['title'] ?? '' ),
				'wp_status'  => $wp_status,
				'error_code' => 'already_published',
				'message'    => __( 'Article is already published.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'         => true,
			'job_id'     => $job_id,
			'batch_id'   => $batch_id,
			'article_id' => $article_id,
			'post_id'    => $post_id,
			'title'      => (string) ( $row['title'] ?? '' ),
			'wp_status'  => $wp_status,
		);
	}

	/**
	 * @param array<string,mixed> $article
	 */
	private function resolve_article_batch_id( array $article ): ?int {
		global $wpdb;
		$conn   = $this->db ?? $wpdb;
		$job_id = isset( $article['job_id'] ) ? (int) $article['job_id'] : 0;
		if ( $job_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'jobs' ) ) {
			return null;
		}
		$jobs_table = Database::table_name( 'jobs' );
		$bid        = $conn->get_var(
			$conn->prepare(
				"SELECT batch_id FROM {$jobs_table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$job_id
			)
		);
		return is_numeric( $bid ) && (int) $bid > 0 ? (int) $bid : null;
	}

	/**
	 * Conditionally synchronize `adab_articles.status` without modifying `adab_jobs`.
	 *
	 * @param string[] $allowed_from
	 */
	private function sync_article_status( int $article_id, string $new_status, array $allowed_from ): void {
		global $wpdb;
		$conn = $this->db ?? $wpdb;
		if ( $article_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'articles' ) || empty( $allowed_from ) ) {
			return;
		}

		$table        = Database::table_name( 'articles' );
		$placeholders = implode( ',', array_fill( 0, count( $allowed_from ), '%s' ) );
		$params       = array_merge( array( $new_status, Database::now_utc(), $article_id ), $allowed_from );

		$conn->query(
			$conn->prepare(
				"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$params
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Execute a callback while holding a non-blocking per-article MySQL advisory lock.
	 *
	 * @param callable():array<string,mixed> $callback
	 * @return array<string,mixed>
	 */
	private function with_article_lock( int $article_id, callable $callback ): array {
		global $wpdb;
		$conn      = $this->db ?? $wpdb;
		$lock_name = 'adab_pub_' . $article_id;
		$locked    = is_object( $conn )
			? (int) $conn->get_var( $conn->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: 1;

		if ( $locked !== 1 ) {
			return $this->error_result(
				'in_progress',
				__( 'Another publishing or scheduling operation is currently running for this article.', 'archondigital-autoblog' )
			);
		}

		try {
			return $callback();
		} finally {
			if ( is_object( $conn ) ) {
				$conn->query( $conn->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * @param mixed[] $raw_ids
	 * @return int[]
	 */
	private function sanitize_positive_ids( array $raw_ids ): array {
		$out = array();
		foreach ( $raw_ids as $id ) {
			$int_id = is_numeric( $id ) ? (int) $id : 0;
			if ( $int_id > 0 && ! in_array( $int_id, $out, true ) ) {
				$out[] = $int_id;
			}
		}
		return $out;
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
