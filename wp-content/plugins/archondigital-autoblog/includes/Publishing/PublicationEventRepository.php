<?php
/**
 * Audit repository for `adab_publication_events` (Schema v6).
 *
 * Security invariants:
 * - Never persists API keys, Authorization headers, or credentials.
 * - Uses `$wpdb->prepare()` and `Database::table_name()` dynamically.
 * - Records UTC timestamps via `Database::now_utc()`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class PublicationEventRepository {

	public const RESULT_SUCCESS = 'success';
	public const RESULT_FAILED  = 'failed';
	public const RESULT_BLOCKED = 'blocked';
	public const RESULT_SKIPPED = 'skipped';
	public const RESULT_NOOP    = 'noop';

	/**
	 * Insert one publication audit event row. Fails soft if table is absent.
	 *
	 * @param array{
	 *   article_id:int,
	 *   batch_id?:?int,
	 *   event_type:string,
	 *   previous_status:string,
	 *   new_status:string,
	 *   scheduled_at?:?string,
	 *   result:string,
	 *   error_code?:?string,
	 *   error_message?:?string,
	 *   actor_user_id?:?int,
	 *   created_at?:string
	 * } $event
	 * @return int Inserted event ID, or 0 on soft failure.
	 */
	public function record( array $event, ?object $db = null ): int {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( ! is_object( $conn ) || ! Database::table_exists( 'publication_events' ) ) {
			return 0;
		}

		$article_id = isset( $event['article_id'] ) ? (int) $event['article_id'] : 0;
		if ( $article_id <= 0 ) {
			return 0;
		}

		$batch_id      = isset( $event['batch_id'] ) && (int) $event['batch_id'] > 0 ? (int) $event['batch_id'] : null;
		$actor_user_id = isset( $event['actor_user_id'] ) && (int) $event['actor_user_id'] > 0 ? (int) $event['actor_user_id'] : null;
		$scheduled_at  = isset( $event['scheduled_at'] ) && is_string( $event['scheduled_at'] ) && trim( $event['scheduled_at'] ) !== ''
			? trim( $event['scheduled_at'] )
			: null;
		$error_code    = isset( $event['error_code'] ) && is_string( $event['error_code'] ) && trim( $event['error_code'] ) !== ''
			? substr( trim( $event['error_code'] ), 0, 64 )
			: null;
		$error_message = isset( $event['error_message'] ) && is_string( $event['error_message'] ) && trim( $event['error_message'] ) !== ''
			? self::sanitize_safe_message( $event['error_message'] )
			: null;
		$created_at    = isset( $event['created_at'] ) && is_string( $event['created_at'] ) && trim( $event['created_at'] ) !== ''
			? trim( $event['created_at'] )
			: Database::now_utc();

		$row = array(
			'article_id'      => $article_id,
			'event_type'      => substr( sanitize_key( (string) ( $event['event_type'] ?? 'unknown' ) ), 0, 64 ),
			'previous_status' => substr( sanitize_key( (string) ( $event['previous_status'] ?? 'unknown' ) ), 0, 32 ),
			'new_status'      => substr( sanitize_key( (string) ( $event['new_status'] ?? 'unknown' ) ), 0, 32 ),
			'result'          => substr( sanitize_key( (string) ( $event['result'] ?? self::RESULT_SUCCESS ) ), 0, 32 ),
			'created_at'      => $created_at,
		);
		$fmt = array( '%d', '%s', '%s', '%s', '%s', '%s' );

		if ( $batch_id !== null ) {
			$row['batch_id'] = $batch_id;
			$fmt[]           = '%d';
		}
		if ( $scheduled_at !== null ) {
			$row['scheduled_at'] = $scheduled_at;
			$fmt[]               = '%s';
		}
		if ( $error_code !== null ) {
			$row['error_code'] = $error_code;
			$fmt[]             = '%s';
		}
		if ( $error_message !== null ) {
			$row['error_message'] = $error_message;
			$fmt[]                = '%s';
		}
		if ( $actor_user_id !== null ) {
			$row['actor_user_id'] = $actor_user_id;
			$fmt[]                = '%d';
		}

		$table            = Database::table_name( 'publication_events' );
		$conn->last_error = '';
		$ok               = $conn->insert( $table, $row, $fmt ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) ) {
			$conn->last_error = '';
			return 0;
		}

		return (int) $conn->insert_id;
	}

	/**
	 * Fetch recent publication events for an article.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_for_article( int $article_id, int $limit = 25, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $article_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'publication_events' ) ) {
			return array();
		}

		$limit = max( 1, min( 100, $limit ) );
		$table = Database::table_name( 'publication_events' );
		$rows  = $conn->get_results(
			$conn->prepare(
				"SELECT * FROM {$table} WHERE article_id = %d ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$article_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch recent publication events for a bulk batch.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_for_batch( int $batch_id, int $limit = 100, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $batch_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'publication_events' ) ) {
			return array();
		}

		$limit = max( 1, min( 200, $limit ) );
		$table = Database::table_name( 'publication_events' );
		$rows  = $conn->get_results(
			$conn->prepare(
				"SELECT * FROM {$table} WHERE batch_id = %d ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether an article already has a successful publication event recorded.
	 */
	public function has_successful_publish_event( int $article_id, ?object $db = null ): bool {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( $article_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'publication_events' ) ) {
			return false;
		}

		$table = Database::table_name( 'publication_events' );
		$count = (int) $conn->get_var(
			$conn->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE article_id = %d
				   AND result = %s
				   AND event_type IN ('published_now', 'auto_published', 'wp_cron_published', 'manual_published')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$article_id,
				self::RESULT_SUCCESS
			)
		);

		return $count > 0;
	}

	/**
	 * Paginate global or user-scoped recent publication events.
	 *
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int}
	 */
	public function paginate( ?int $actor_or_owner_user_id = null, int $page = 1, int $per_page = 25, ?object $db = null ): array {
		global $wpdb;
		$conn     = $db ?? $wpdb;
		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );

		if ( ! is_object( $conn ) || ! Database::table_exists( 'publication_events' ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => 1,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		$events_table   = Database::table_name( 'publication_events' );
		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;

		if ( $actor_or_owner_user_id !== null && $actor_or_owner_user_id > 0 ) {
			$total = (int) $conn->get_var(
				$conn->prepare(
					"SELECT COUNT(*)
					 FROM {$events_table} e
					 INNER JOIN {$articles_table} a ON a.id = e.article_id
					 LEFT JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE e.actor_user_id = %d OR p.post_author = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$actor_or_owner_user_id,
					$actor_or_owner_user_id
				)
			);
			$offset = ( $page - 1 ) * $per_page;
			$items  = $conn->get_results(
				$conn->prepare(
					"SELECT e.*, a.title AS article_title, a.public_post_id
					 FROM {$events_table} e
					 LEFT JOIN {$articles_table} a ON a.id = e.article_id
					 LEFT JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE e.actor_user_id = %d OR p.post_author = %d
					 ORDER BY e.id DESC
					 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$actor_or_owner_user_id,
					$actor_or_owner_user_id,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			$total  = (int) $conn->get_var( "SELECT COUNT(*) FROM {$events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$offset = ( $page - 1 ) * $per_page;
			$items  = $conn->get_results(
				$conn->prepare(
					"SELECT e.*, a.title AS article_title, a.public_post_id
					 FROM {$events_table} e
					 LEFT JOIN {$articles_table} a ON a.id = e.article_id
					 ORDER BY e.id DESC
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
	 * Strip potential API keys, bearer tokens, and control characters before audit persistence.
	 */
	public static function sanitize_safe_message( string $message ): string {
		$clean = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $message );
		$clean = (string) preg_replace( '/\b(?:AIza[0-9A-Za-z\-_]{10,}|sk-[A-Za-z0-9\-_]{10,}|tvly-[A-Za-z0-9\-_]{10,})\b/', '[redacted-key]', $clean );
		$clean = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9\-_\.=]+/i', 'Bearer [redacted]', $clean );
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
		if ( strlen( $clean ) > 1000 ) {
			$clean = substr( $clean, 0, 997 ) . '...';
		}
		return $clean;
	}
}
