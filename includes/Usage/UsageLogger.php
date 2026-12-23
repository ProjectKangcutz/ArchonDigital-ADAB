<?php
/**
 * Structured provider usage & connection-test logger writing to `adab_usage_logs`.
 *
 * Rules:
 * - Never writes API keys, headers, or upstream response payloads.
 * - Optional nullable metrics (`tokens_in`, `tokens_out`, `units`, `cost_usd`,
 *   `job_id`, `article_id`, `model`, `duration_ms`) are omitted when null so
 *   MySQL stores SQL NULL (never fabricated 0s or $0.00 placeholders).
 * - Never throws into the caller.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Usage;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class UsageLogger {

	/** @var callable|null Optional sink for unit tests: fn(array $row): void */
	private static $sink;

	public static function set_sink( ?callable $sink ): void {
		self::$sink = $sink;
	}

	/**
	 * Record a provider operation in `adab_usage_logs`.
	 *
	 * @param array{
	 *   provider:string,
	 *   model?:?string,
	 *   operation?:string,
	 *   status?:string,
	 *   duration_ms?:?int,
	 *   tokens_in?:?int,
	 *   tokens_out?:?int,
	 *   units?:?float,
	 *   cost_usd?:?float,
	 *   job_id?:?int,
	 *   article_id?:?int
	 * } $entry
	 */
	public static function record( array $entry ): bool {
		$provider = isset( $entry['provider'] ) ? substr( trim( (string) $entry['provider'] ), 0, 64 ) : '';
		if ( $provider === '' ) {
			return false;
		}

		$operation = isset( $entry['operation'] ) && trim( (string) $entry['operation'] ) !== ''
			? substr( trim( (string) $entry['operation'] ), 0, 64 )
			: 'connection_test';

		$raw_status = isset( $entry['status'] ) ? (string) $entry['status'] : 'error';
		$status     = substr( preg_replace( '/[^a-zA-Z0-9_-]/', '', $raw_status ) ?: 'error', 0, 32 );

		$created_at = function_exists( 'current_time' )
			? Database::now_utc()
			: gmdate( 'Y-m-d H:i:s' );

		$data   = array(
			'provider'   => $provider,
			'operation'  => $operation,
			'status'     => $status,
			'created_at' => $created_at,
		);
		$format = array( '%s', '%s', '%s', '%s' );

		$full_row = array(
			'provider'    => $provider,
			'model'       => null,
			'job_id'      => null,
			'article_id'  => null,
			'operation'   => $operation,
			'tokens_in'   => null,
			'tokens_out'  => null,
			'units'       => null,
			'cost_usd'    => null,
			'duration_ms' => null,
			'status'      => $status,
			'created_at'  => $created_at,
		);

		if ( isset( $entry['model'] ) && is_string( $entry['model'] ) && trim( $entry['model'] ) !== '' ) {
			$model              = substr( trim( $entry['model'] ), 0, 128 );
			$data['model']      = $model;
			$format[]           = '%s';
			$full_row['model']  = $model;
		}

		if ( isset( $entry['job_id'] ) && is_numeric( $entry['job_id'] ) && (int) $entry['job_id'] > 0 ) {
			$job_id             = (int) $entry['job_id'];
			$data['job_id']     = $job_id;
			$format[]           = '%d';
			$full_row['job_id'] = $job_id;
		}

		if ( isset( $entry['article_id'] ) && is_numeric( $entry['article_id'] ) && (int) $entry['article_id'] > 0 ) {
			$article_id             = (int) $entry['article_id'];
			$data['article_id']     = $article_id;
			$format[]               = '%d';
			$full_row['article_id'] = $article_id;
		}

		if ( isset( $entry['tokens_in'] ) && is_numeric( $entry['tokens_in'] ) ) {
			$tokens_in             = max( 0, (int) $entry['tokens_in'] );
			$data['tokens_in']     = $tokens_in;
			$format[]              = '%d';
			$full_row['tokens_in'] = $tokens_in;
		}

		if ( isset( $entry['tokens_out'] ) && is_numeric( $entry['tokens_out'] ) ) {
			$tokens_out             = max( 0, (int) $entry['tokens_out'] );
			$data['tokens_out']     = $tokens_out;
			$format[]               = '%d';
			$full_row['tokens_out'] = $tokens_out;
		}

		if ( isset( $entry['units'] ) && is_numeric( $entry['units'] ) ) {
			$units             = (float) $entry['units'];
			$data['units']     = $units;
			$format[]          = '%f';
			$full_row['units'] = $units;
		}

		if ( isset( $entry['cost_usd'] ) && is_numeric( $entry['cost_usd'] ) ) {
			$cost_usd             = (float) $entry['cost_usd'];
			$data['cost_usd']     = $cost_usd;
			$format[]             = '%f';
			$full_row['cost_usd'] = $cost_usd;
		}

		if ( isset( $entry['duration_ms'] ) && is_numeric( $entry['duration_ms'] ) ) {
			$duration_ms             = max( 0, (int) $entry['duration_ms'] );
			$data['duration_ms']     = $duration_ms;
			$format[]                = '%d';
			$full_row['duration_ms'] = $duration_ms;
		}

		try {
			if ( self::$sink !== null ) {
				call_user_func( self::$sink, $full_row );
				return true;
			}

			global $wpdb;
			if ( ! isset( $wpdb ) ) {
				return false;
			}

			$inserted = $wpdb->insert( Database::table_name( 'usage_logs' ), $data, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $inserted === false ) {
				$wpdb->last_error = '';
				return false;
			}

			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Fetch recent usage/connection-test rows safely for admin display.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( int $limit = 10 ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! Database::table_exists( 'usage_logs' ) ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );
		$table = Database::table_name( 'usage_logs' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, provider, model, operation, duration_ms, status, created_at
				 FROM {$table}
				 ORDER BY id DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
