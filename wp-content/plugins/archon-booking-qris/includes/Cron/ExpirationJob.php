<?php
/**
 * WP-Cron cleanup job for expiring unpaid QRIS bookings.
 *
 * @package ArchonDigital\BookingQris\Cron
 */

namespace ArchonDigital\BookingQris\Cron;

use ArchonDigital\BookingQris\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and runs the scheduled expiration job for pending_payment bookings.
 */
final class ExpirationJob {

	/**
	 * WP-Cron action hook name.
	 *
	 * @var string
	 */
	public const HOOK_NAME = 'abq_cleanup_expired_bookings';

	/**
	 * Custom WP-Cron recurrence interval key.
	 *
	 * @var string
	 */
	public const INTERVAL_NAME = 'abq_every_minute';

	/**
	 * Register cron schedule interval and execution hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'register_interval' ) );
		add_action( self::HOOK_NAME, array( $this, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Register a 1-minute WP-Cron schedule interval.
	 *
	 * @param array<string, array<string, int|string>> $schedules Existing WP-Cron schedules.
	 * @return array<string, array<string, int|string>>
	 */
	public function register_interval( array $schedules ): array {
		if ( ! isset( $schedules[ self::INTERVAL_NAME ] ) ) {
			$schedules[ self::INTERVAL_NAME ] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => __( 'Setiap 1 Menit (Archon Booking)', 'archon-booking-qris' ),
			);
		}

		return $schedules;
	}

	/**
	 * Ensure the expiration cron event is scheduled.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK_NAME ) ) {
			wp_schedule_event( time(), self::INTERVAL_NAME, self::HOOK_NAME );
		}
	}

	/**
	 * Unschedule all expiration cron events.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::HOOK_NAME );
		}
	}

	/**
	 * Mark expired pending_payment bookings as expired.
	 *
	 * @return int Number of expired bookings updated.
	 */
	public function run(): int {
		global $wpdb;

		$tables         = Schema::get_table_names();
		$bookings_table = $tables['bookings'];
		$now            = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$bookings_table}`
				SET status = 'expired', updated_at = %s
				WHERE status = 'pending_payment'
				AND expires_at IS NOT NULL
				AND expires_at <= %s",
				$now,
				$now
			)
		);

		return false === $updated ? 0 : (int) $updated;
	}
}
