<?php
/**
 * WordPress native post-status transition listener (Stage 6).
 *
 * Keeps `adab_articles.status` synchronized and records audit rows in
 * `adab_publication_events` when WordPress core publishes a `future` post via
 * WP-Cron (`publish_future_post`) or when an editor changes an AutoBlog-managed
 * post status directly in the WordPress editor.
 *
 * Registered unconditionally in Plugin::boot() (outside `is_admin()`) so cron
 * execution (`wp-cron.php` / `DOING_CRON`) triggers synchronization cleanly.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class PublishingHooks {

	/** @var bool */
	private static $registered = false;

	/** @var array<int,bool> Post IDs currently inside an in-process PublishingService transition. */
	private static $internal_transitions = array();

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		if ( function_exists( 'add_action' ) ) {
			add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 20, 3 );
		}
	}

	public static function begin_internal_transition( int $post_id ): void {
		if ( $post_id > 0 ) {
			self::$internal_transitions[ $post_id ] = true;
		}
	}

	public static function end_internal_transition( int $post_id ): void {
		unset( self::$internal_transitions[ $post_id ] );
	}

	/**
	 * Handle external WordPress status transitions (WP-Cron future->publish or manual editor actions).
	 *
	 * @param string         $new_status
	 * @param string         $old_status
	 * @param \WP_Post|mixed $post
	 */
	public static function on_transition_post_status( string $new_status, string $old_status, $post ): void {
		global $wpdb;

		if ( ! is_object( $post ) || empty( $post->ID ) || ( (string) ( $post->post_type ?? '' ) ) !== 'post' ) {
			return;
		}
		if ( $new_status === $old_status ) {
			return;
		}

		$post_id = (int) $post->ID;
		if ( ! empty( self::$internal_transitions[ $post_id ] ) ) {
			return;
		}
		if ( ! isset( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return;
		}

		$articles_table = Database::table_name( 'articles' );
		$article        = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, job_id, status FROM {$articles_table} WHERE public_post_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			),
			ARRAY_A
		);

		if ( ! is_array( $article ) || empty( $article['id'] ) ) {
			return;
		}

		$article_id = (int) $article['id'];
		$batch_id   = null;
		if ( ! empty( $article['job_id'] ) && Database::table_exists( 'jobs' ) ) {
			$jobs_table = Database::table_name( 'jobs' );
			$raw_bid    = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT batch_id FROM {$jobs_table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $article['job_id']
				)
			);
			if ( is_numeric( $raw_bid ) && (int) $raw_bid > 0 ) {
				$batch_id = (int) $raw_bid;
			}
		}

		$now     = Database::now_utc();
		$events  = new PublicationEventRepository();
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$is_cron = defined( 'DOING_CRON' ) && DOING_CRON;

		if ( $new_status === 'publish' ) {
			$wpdb->update(
				$articles_table,
				array(
					'status'     => 'publish',
					'updated_at' => $now,
				),
				array( 'id' => $article_id ),
				array( '%s', '%s' ),
				array( '%d' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( function_exists( 'update_post_meta' ) ) {
				update_post_meta( $post_id, '_adab_published_at', $now );
			}

			$event_type = ( $old_status === 'future' || $is_cron ) ? 'wp_cron_published' : 'manual_published';
			$events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => $event_type,
					'previous_status' => $old_status,
					'new_status'      => 'publish',
					'scheduled_at'    => ! empty( $post->post_date_gmt ) && $post->post_date_gmt !== '0000-00-00 00:00:00' ? (string) $post->post_date_gmt : null,
					'result'          => PublicationEventRepository::RESULT_SUCCESS,
					'actor_user_id'   => $user_id > 0 ? $user_id : null,
					'created_at'      => $now,
				)
			);
			return;
		}

		if ( $new_status === 'future' ) {
			$gmt = ! empty( $post->post_date_gmt ) && $post->post_date_gmt !== '0000-00-00 00:00:00' ? (string) $post->post_date_gmt : null;
			$wpdb->update(
				$articles_table,
				array(
					'status'     => 'future',
					'updated_at' => $now,
				),
				array( 'id' => $article_id ),
				array( '%s', '%s' ),
				array( '%d' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => 'manual_scheduled',
					'previous_status' => $old_status,
					'new_status'      => 'future',
					'scheduled_at'    => $gmt,
					'result'          => PublicationEventRepository::RESULT_SUCCESS,
					'actor_user_id'   => $user_id > 0 ? $user_id : null,
					'created_at'      => $now,
				)
			);
			return;
		}

		if ( $new_status === 'draft' && $old_status === 'future' ) {
			$wpdb->update(
				$articles_table,
				array(
					'status'     => 'draft',
					'updated_at' => $now,
				),
				array( 'id' => $article_id ),
				array( '%s', '%s' ),
				array( '%d' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$events->record(
				array(
					'article_id'      => $article_id,
					'batch_id'        => $batch_id,
					'event_type'      => 'schedule_cancelled',
					'previous_status' => $old_status,
					'new_status'      => 'draft',
					'result'          => PublicationEventRepository::RESULT_SUCCESS,
					'actor_user_id'   => $user_id > 0 ? $user_id : null,
					'created_at'      => $now,
				)
			);
		}
	}
}
