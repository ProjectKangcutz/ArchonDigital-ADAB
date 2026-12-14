<?php
/**
 * WP-Cron scheduler and cleanup dispatcher for Stage 5 batches (K-06 & H-06).
 *
 * - Registers single-event `adab_batch_process` and `adab_batch_watchdog` hooks.
 * - Enforces K-06 `skipped_locked` backoff in [60, 180]s (`ceil(T_stale / 4)`).
 * - Watchdog executes pre-HTTP at `T_stale + 15s` (>= 375s).
 * - Clears all cron events for terminal/paused batches (`completed`,
 *   `completed_with_errors`, `cancelled`, `paused`) and on plugin deactivation.
 * - Detects `DISABLE_WP_CRON` cleanly for admin UI / AJAX manual step guidance.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

defined( 'ABSPATH' ) || exit;

final class BatchCronDispatcher {

	public const CRON_PROCESS_HOOK  = 'adab_batch_process';
	public const CRON_WATCHDOG_HOOK = 'adab_batch_watchdog';

	public static function register(): void {
		add_action( self::CRON_PROCESS_HOOK, array( self::class, 'handle_process_cron' ), 10, 1 );
		add_action( self::CRON_WATCHDOG_HOOK, array( self::class, 'handle_watchdog_cron' ), 10, 1 );
	}

	public static function is_wp_cron_disabled(): bool {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	public static function handle_process_cron( $batch_id ): void {
		$bid = (int) $batch_id;
		if ( $bid <= 0 ) {
			return;
		}
		( new BatchWorker() )->process_batch_step( $bid, 'cron' );
	}

	public static function handle_watchdog_cron( $batch_id ): void {
		$bid = (int) $batch_id;
		if ( $bid <= 0 ) {
			return;
		}
		( new BatchWorker() )->run_watchdog( $bid );
	}

	public static function schedule_process_step( int $batch_id, int $delay_seconds = 2 ): bool {
		if ( $batch_id <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		$args = array( $batch_id );
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_PROCESS_HOOK, $args ) !== false ) {
			return true;
		}
		$timestamp = time() + max( 0, $delay_seconds );
		return wp_schedule_single_event( $timestamp, self::CRON_PROCESS_HOOK, $args ) !== false;
	}

	public static function schedule_watchdog( int $batch_id, int $delay_seconds = 375 ): bool {
		if ( $batch_id <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		$min_delay = PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS;
		$args      = array( $batch_id );
		$timestamp = time() + max( $min_delay, $delay_seconds );
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_WATCHDOG_HOOK, $args ) !== false ) {
			return true;
		}
		return wp_schedule_single_event( $timestamp, self::CRON_WATCHDOG_HOOK, $args ) !== false;
	}

	/**
	 * Re-arm `adab_batch_process` after `skipped_locked` ONLY for active batches
	 * (`pending`, `running`, `cancelling`) with remaining work, bounded to [60, 180]s.
	 */
	public static function schedule_locked_backoff( int $batch_id, int $effective_stale_threshold = PreflightChecker::MIN_STALE_THRESHOLD ): int {
		$delay = max(
			PreflightChecker::LOCKED_BACKOFF_MIN_SECONDS,
			min( PreflightChecker::LOCKED_BACKOFF_MAX_SECONDS, (int) ceil( max( 1, $effective_stale_threshold ) / 4 ) )
		);
		self::schedule_process_step( $batch_id, $delay );
		return $delay;
	}

	public static function clear_batch_cron_events( int $batch_id ): void {
		if ( $batch_id <= 0 ) {
			return;
		}
		$args = array( $batch_id );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_PROCESS_HOOK, $args );
			wp_clear_scheduled_hook( self::CRON_WATCHDOG_HOOK, $args );
		}
	}

	public static function clear_all(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON_PROCESS_HOOK );
			wp_unschedule_hook( self::CRON_WATCHDOG_HOOK );
			return;
		}

		if ( function_exists( '_get_cron_array' ) && function_exists( 'wp_unschedule_event' ) ) {
			$crons = _get_cron_array();
			if ( is_array( $crons ) ) {
				foreach ( $crons as $timestamp => $hooks ) {
					if ( ! is_array( $hooks ) ) {
						continue;
					}
					foreach ( array( self::CRON_PROCESS_HOOK, self::CRON_WATCHDOG_HOOK ) as $hook ) {
						if ( isset( $hooks[ $hook ] ) && is_array( $hooks[ $hook ] ) ) {
							foreach ( $hooks[ $hook ] as $event ) {
								$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
								wp_unschedule_event( (int) $timestamp, $hook, $args );
							}
						}
					}
				}
			}
		}
	}

	public static function rearm_active_batches(): void {
		$repo = new BatchRepository();
		foreach ( $repo->active_batch_ids() as $batch_id ) {
			self::schedule_process_step( $batch_id, 2 );
			self::schedule_watchdog( $batch_id, PreflightChecker::MIN_STALE_THRESHOLD + PreflightChecker::WATCHDOG_EXTRA_SECONDS );
		}
	}
}
