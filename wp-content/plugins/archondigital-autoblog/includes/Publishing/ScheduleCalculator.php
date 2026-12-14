<?php
/**
 * WordPress-timezone-aware Schedule Calculator & Conflict Preventer (Stage 6).
 *
 * Rules:
 * - Always resolves timezone from WordPress configuration (`wp_timezone()`,
 *   `timezone_string`, or `gmt_offset`) unless an explicit valid IANA timezone
 *   is provided and validated. Never uses raw server timezone defaults.
 * - Rejects malformed dates (e.g. Feb 31) and past timestamps.
 * - Converts local times accurately to UTC (`Y-m-d H:i:s` + Unix timestamp).
 * - Allocates sequential bulk slots without colliding with existing `future`
 *   WordPress post timestamps or earlier slots in the same schedule batch.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

defined( 'ABSPATH' ) || exit;

final class ScheduleCalculator {

	/**
	 * Resolve authoritative WordPress DateTimeZone (never server PHP default).
	 */
	public static function wp_timezone(): \DateTimeZone {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		$tz_string = function_exists( 'get_option' ) ? (string) get_option( 'timezone_string', '' ) : '';
		if ( $tz_string !== '' ) {
			try {
				return new \DateTimeZone( $tz_string );
			} catch ( \Throwable $e ) {
				// Fall through to gmt_offset.
			}
		}

		$offset  = function_exists( 'get_option' ) ? (float) get_option( 'gmt_offset', 0 ) : 0.0;
		$hours   = (int) $offset;
		$minutes = (int) round( abs( $offset - $hours ) * 60 );
		$sign    = $offset < 0 ? '-' : '+';
		return new \DateTimeZone( sprintf( '%s%02d:%02d', $sign, abs( $hours ), $minutes ) );
	}

	/**
	 * Resolve a user-supplied timezone or fall back to WordPress timezone.
	 *
	 * @throws \InvalidArgumentException When an explicit non-empty timezone is invalid.
	 */
	public static function resolve_timezone( ?string $timezone_id = null ): \DateTimeZone {
		$trimmed = is_string( $timezone_id ) ? trim( $timezone_id ) : '';
		if ( $trimmed === '' ) {
			return self::wp_timezone();
		}

		// Support valid IANA identifiers or explicit UTC offsets (+07:00 / -05:00).
		if ( in_array( $trimmed, \DateTimeZone::listIdentifiers(), true ) || $trimmed === 'UTC' ) {
			return new \DateTimeZone( $trimmed );
		}

		if ( preg_match( '/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $trimmed ) === 1 ) {
			try {
				return new \DateTimeZone( $trimmed );
			} catch ( \Throwable $e ) {
				throw new \InvalidArgumentException( __( 'Invalid timezone specified.', 'archondigital-autoblog' ) );
			}
		}

		throw new \InvalidArgumentException( __( 'Invalid timezone specified.', 'archondigital-autoblog' ) );
	}

	/**
	 * Parse a local date/time string in the resolved WordPress timezone and return
	 * validated local/UTC formats, rejecting past timestamps.
	 *
	 * @return array{
	 *   timezone:string,
	 *   local_mysql:string,
	 *   utc_mysql:string,
	 *   utc_timestamp:int
	 * }
	 * @throws \InvalidArgumentException On invalid syntax, impossible calendar date, or past timestamp.
	 */
	public static function parse_future_datetime(
		string $local_datetime,
		?string $timezone_id = null,
		?int $now_utc_timestamp = null
	): array {
		$tz  = self::resolve_timezone( $timezone_id );
		$raw = trim( $local_datetime );
		if ( $raw === '' ) {
			throw new \InvalidArgumentException( __( 'Scheduled date and time are required.', 'archondigital-autoblog' ) );
		}

		$formats = array(
			'Y-m-d\TH:i:s',
			'Y-m-d\TH:i',
			'Y-m-d H:i:s',
			'Y-m-d H:i',
		);

		$dt = null;
		foreach ( $formats as $fmt ) {
			$candidate = \DateTimeImmutable::createFromFormat( '!' . $fmt, $raw, $tz );
			$errors    = \DateTimeImmutable::getLastErrors();
			if (
				$candidate instanceof \DateTimeImmutable
				&& ( ! is_array( $errors ) || ( (int) ( $errors['warning_count'] ?? 0 ) === 0 && (int) ( $errors['error_count'] ?? 0 ) === 0 ) )
			) {
				$dt = $candidate;
				break;
			}
		}

		if ( ! ( $dt instanceof \DateTimeImmutable ) ) {
			throw new \InvalidArgumentException( __( 'Invalid schedule date/time format. Use YYYY-MM-DD HH:MM.', 'archondigital-autoblog' ) );
		}

		$utc_dt  = $dt->setTimezone( new \DateTimeZone( 'UTC' ) );
		$utc_ts  = $utc_dt->getTimestamp();
		$now_ts  = $now_utc_timestamp !== null ? $now_utc_timestamp : time();

		if ( $utc_ts <= $now_ts ) {
			throw new \InvalidArgumentException(
				__( 'Scheduled publication time must be in the future. Use "Publish Now" for immediate publication.', 'archondigital-autoblog' )
			);
		}

		return array(
			'timezone'      => $tz->getName(),
			'local_mysql'   => $dt->format( 'Y-m-d H:i:s' ),
			'utc_mysql'     => $utc_dt->format( 'Y-m-d H:i:s' ),
			'utc_timestamp' => $utc_ts,
		);
	}

	/**
	 * Fetch existing scheduled (`post_status = 'future'`) UTC timestamps from wp_posts
	 * so bulk & individual scheduling can avoid colliding publication slots.
	 *
	 * @param int $exclude_post_id Optional post ID to ignore (when rescheduling self).
	 * @return array<int,bool> Map of UTC unix timestamp => true
	 */
	public static function get_occupied_future_timestamps( int $exclude_post_id = 0, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;
		if ( ! is_object( $conn ) || empty( $conn->posts ) ) {
			return array();
		}

		$posts_table = $conn->posts;
		$rows        = $conn->get_col(
			$conn->prepare(
				"SELECT post_date_gmt FROM {$posts_table}
				 WHERE post_type = 'post'
				   AND post_status = 'future'
				   AND ID != %d
				   AND post_date_gmt != '0000-00-00 00:00:00'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$exclude_post_id
			)
		);

		$occupied = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $gmt ) {
				if ( is_string( $gmt ) && $gmt !== '' ) {
					$ts = strtotime( $gmt . ' UTC' );
					if ( $ts !== false && $ts > 0 ) {
						// Normalize to minute precision as well as exact second so WordPress cron slots never collide.
						$occupied[ $ts ]                        = true;
						$occupied[ (int) ( floor( $ts / 60 ) * 60 ) ] = true;
					}
				}
			}
		}

		return $occupied;
	}

	/**
	 * Check whether a target UTC timestamp collides with any occupied `future` slot.
	 *
	 * @param array<int,bool> $occupied
	 */
	public static function has_slot_collision( int $utc_timestamp, array $occupied ): bool {
		$minute_bucket = (int) ( floor( $utc_timestamp / 60 ) * 60 );
		return isset( $occupied[ $utc_timestamp ] ) || isset( $occupied[ $minute_bucket ] );
	}

	/**
	 * Find the next non-colliding slot starting at `$base_utc_ts` stepping by `$interval_seconds`.
	 *
	 * @param array<int,bool> $occupied Passed by reference so caller accumulates reserved slots.
	 * @return array{
	 *   timezone:string,
	 *   local_mysql:string,
	 *   utc_mysql:string,
	 *   utc_timestamp:int
	 * }
	 */
	public static function allocate_next_unique_slot(
		int $base_utc_ts,
		int $interval_seconds,
		\DateTimeZone $tz,
		array &$occupied
	): array {
		$step_secs = max( 60, $interval_seconds );
		$candidate = $base_utc_ts;
		$guard     = 0;

		while ( self::has_slot_collision( $candidate, $occupied ) && $guard < 5000 ) {
			$candidate += $step_secs;
			$guard++;
		}

		$occupied[ $candidate ]                              = true;
		$occupied[ (int) ( floor( $candidate / 60 ) * 60 ) ] = true;

		$utc_dt   = ( new \DateTimeImmutable( '@' . $candidate ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$local_dt = $utc_dt->setTimezone( $tz );

		return array(
			'timezone'      => $tz->getName(),
			'local_mysql'   => $local_dt->format( 'Y-m-d H:i:s' ),
			'utc_mysql'     => $utc_dt->format( 'Y-m-d H:i:s' ),
			'utc_timestamp' => $candidate,
		);
	}
}
