<?php
/**
 * Repository for Stage 7 `adab_seo_analyses` snapshot persistence.
 *
 * Guarantees:
 * - Completed analysis snapshots are immutable historical records (never updated in place).
 * - Content hash (`SHA-256`) lets callers detect whether a post changed since its analysis.
 * - Execution-token dedupe prevents double-click / replay duplicate inserts while
 *   still allowing intentional re-analysis of unchanged or updated content.
 * - Scrubs potential secret tokens before serializing JSON payloads and validates JSON bounds.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Logging\Logger;

defined( 'ABSPATH' ) || exit;

final class SEOAnalysisRepository {

	public const STATUS_COMPLETED  = 'completed';
	public const STATUS_FAILED     = 'failed';
	public const MAX_JSON_BYTES    = 524288; // 512 KiB.
	public const TOKEN_TTL_SECONDS = 3600;

	/** @var object|null */
	private $db;

	public function __construct( ?object $db = null ) {
		$this->db = $db;
	}

	/**
	 * Issue a short-lived single-submission execution token bound to user + post.
	 */
	public static function issue_execution_token( int $user_id, int $post_id ): string {
		$token = bin2hex( random_bytes( 16 ) );
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::token_transient_key( $user_id, $post_id, $token ),
				array(
					'status'      => 'pending',
					'analysis_id' => 0,
				),
				self::TOKEN_TTL_SECONDS
			);
		}
		return $token;
	}

	public static function token_transient_key( int $user_id, int $post_id, string $token ): string {
		return 'adab_seo_tok_' . hash( 'sha256', $user_id . '|' . $post_id . '|' . $token );
	}

	public function find_deduped_by_token( int $user_id, int $post_id, string $token ): ?array {
		if ( $token === '' || ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$state = get_transient( self::token_transient_key( $user_id, $post_id, $token ) );
		if ( ! is_array( $state ) || ( $state['status'] ?? '' ) !== 'completed' ) {
			return null;
		}
		$aid = isset( $state['analysis_id'] ) ? (int) $state['analysis_id'] : 0;
		return $aid > 0 ? $this->find_by_id( $aid ) : null;
	}

	public function mark_token_completed( int $user_id, int $post_id, string $token, int $analysis_id ): void {
		if ( $token === '' || ! function_exists( 'set_transient' ) ) {
			return;
		}
		set_transient(
			self::token_transient_key( $user_id, $post_id, $token ),
			array(
				'status'      => 'completed',
				'analysis_id' => $analysis_id,
			),
			self::TOKEN_TTL_SECONDS
		);
	}

	/**
	 * Compute deterministic SHA-256 fingerprint over analyzed content & SEO inputs.
	 *
	 * @param array<string,mixed> $snapshot
	 */
	public static function compute_content_hash( array $snapshot ): string {
		$canonical = array(
			'post_title'      => (string) ( $snapshot['post_title'] ?? '' ),
			'post_content'    => (string) ( $snapshot['post_content'] ?? '' ),
			'post_excerpt'    => (string) ( $snapshot['post_excerpt'] ?? '' ),
			'post_name'       => (string) ( $snapshot['post_name'] ?? '' ),
			'seo_title'       => (string) ( $snapshot['seo_title'] ?? '' ),
			'seo_description' => (string) ( $snapshot['seo_description'] ?? '' ),
			'target_keyword'  => (string) ( $snapshot['target_keyword'] ?? '' ),
			'language'        => (string) ( $snapshot['language'] ?? 'en' ),
		);
		return hash( 'sha256', (string) wp_json_encode( $canonical ) );
	}

	/**
	 * @param array<string,mixed> $record
	 * @param array<string,mixed> $current_snapshot
	 */
	public static function is_record_stale( array $record, array $current_snapshot ): bool {
		$stored_hash = isset( $record['content_hash'] ) ? (string) $record['content_hash'] : '';
		if ( $stored_hash === '' ) {
			return true;
		}
		return $stored_hash !== self::compute_content_hash( $current_snapshot );
	}

	/**
	 * Insert a new immutable completed analysis record into `adab_seo_analyses`.
	 *
	 * @throws \RuntimeException On JSON validation failure or SQL insert error.
	 */
	public function insert_completed( SEOAnalysisResult $result, int $user_id ): int {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( ! is_object( $conn ) || ! Database::table_exists( 'seo_analyses' ) ) {
			throw new \RuntimeException( 'SEO analyses table is unavailable.' );
		}

		$scrubbed_results = Logger::scrub( $result->to_results_payload() );
		$results_json     = wp_json_encode( $scrubbed_results );
		if ( ! is_string( $results_json ) || $results_json === '' || strlen( $results_json ) > self::MAX_JSON_BYTES ) {
			throw new \RuntimeException( 'SEO analysis results JSON encoding failed or exceeded maximum size.' );
		}

		$scrubbed_recs = Logger::scrub( $result->recommendations );
		$recs_json     = wp_json_encode( $scrubbed_recs );
		if ( ! is_string( $recs_json ) || strlen( $recs_json ) > self::MAX_JSON_BYTES ) {
			throw new \RuntimeException( 'SEO recommendations JSON encoding failed or exceeded maximum size.' );
		}

		$table = Database::table_name( 'seo_analyses' );
		$now   = $result->created_at !== '' ? $result->created_at : Database::now_utc();
		$score = $result->overall_score !== null ? number_format( $result->overall_score, 2, '.', '' ) : null;

		$conn->last_error = '';
		if ( $score === null ) {
			$ok = $conn->query(
				$conn->prepare(
					"INSERT INTO {$table}
					 (post_id, user_id, analysis_version, content_hash, overall_score, status, results_json, recommendations_json, created_at)
					 VALUES (%d, %d, %s, %s, NULL, %s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$result->post_id,
					max( 0, $user_id ),
					substr( $result->analysis_version, 0, 32 ),
					$result->content_hash,
					self::STATUS_COMPLETED,
					$results_json,
					$recs_json,
					$now
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$ok = $conn->query(
				$conn->prepare(
					"INSERT INTO {$table}
					 (post_id, user_id, analysis_version, content_hash, overall_score, status, results_json, recommendations_json, created_at)
					 VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$result->post_id,
					max( 0, $user_id ),
					substr( $result->analysis_version, 0, 32 ),
					$result->content_hash,
					$score,
					self::STATUS_COMPLETED,
					$results_json,
					$recs_json,
					$now
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		if ( $ok === false || ( isset( $conn->last_error ) && $conn->last_error !== '' ) || (int) $conn->insert_id <= 0 ) {
			$err              = isset( $conn->last_error ) ? (string) $conn->last_error : '';
			$conn->last_error = '';
			throw new \RuntimeException( 'Failed inserting SEO analysis record' . ( $err !== '' ? ': ' . $err : '.' ) );
		}

		return (int) $conn->insert_id;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_id( int $analysis_id ): ?array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( $analysis_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'seo_analyses' ) ) {
			return null;
		}

		$table = Database::table_name( 'seo_analyses' );
		$row   = $conn->get_row(
			$conn->prepare(
				"SELECT id, post_id, user_id, analysis_version, content_hash, overall_score, status, results_json, recommendations_json, created_at
				 FROM {$table}
				 WHERE id = %d
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$analysis_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_row( $row ) : null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_latest_for_post( int $post_id ): ?array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( $post_id <= 0 || ! is_object( $conn ) || ! Database::table_exists( 'seo_analyses' ) ) {
			return null;
		}

		$table = Database::table_name( 'seo_analyses' );
		$row   = $conn->get_row(
			$conn->prepare(
				"SELECT id, post_id, user_id, analysis_version, content_hash, overall_score, status, results_json, recommendations_json, created_at
				 FROM {$table}
				 WHERE post_id = %d AND status = %s
				 ORDER BY id DESC
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id,
				self::STATUS_COMPLETED
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_row( $row ) : null;
	}

	public function count_all( ?int $scope_user_id = null ): int {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		if ( ! is_object( $conn ) || ! Database::table_exists( 'seo_analyses' ) ) {
			return 0;
		}

		$table = Database::table_name( 'seo_analyses' );
		if ( $scope_user_id !== null && $scope_user_id > 0 ) {
			return (int) $conn->get_var(
				$conn->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$scope_user_id
				)
			);
		}
		return (int) $conn->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function hydrate_row( array $row ): array {
		$results = json_decode( (string) ( $row['results_json'] ?? '{}' ), true );
		$recs    = json_decode( (string) ( $row['recommendations_json'] ?? '[]' ), true );

		$row['id']              = (int) $row['id'];
		$row['post_id']         = (int) $row['post_id'];
		$row['user_id']         = (int) $row['user_id'];
		$row['overall_score']   = $row['overall_score'] !== null ? (float) $row['overall_score'] : null;
		$row['results']         = is_array( $results ) ? $results : array();
		$row['recommendations'] = is_array( $recs ) ? $recs : array();
		return $row;
	}
}
