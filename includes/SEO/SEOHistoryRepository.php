<?php
/**
 * Paginated History Repository for `adab_seo_analyses` (Premium `seo_analysis_history`).
 *
 * Handles deleted WordPress posts gracefully via LEFT JOIN fallback and
 * enforces strict pagination bounds (`20` records per page by default).
 * Never deletes historical rows if the active edition changes.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class SEOHistoryRepository {

	public const DEFAULT_PER_PAGE = 20;
	public const MAX_PER_PAGE     = 50;

	/** @var object|null */
	private $db;

	public function __construct( ?object $db = null ) {
		$this->db = $db;
	}

	/**
	 * @return array{
	 *   items:array<int,array<string,mixed>>,
	 *   total:int,
	 *   page:int,
	 *   per_page:int,
	 *   total_pages:int
	 * }
	 */
	public function paginate(
		?int $scope_user_id = null,
		int $page = 1,
		int $per_page = self::DEFAULT_PER_PAGE,
		?int $filter_post_id = null
	): array {
		global $wpdb;
		$conn = $this->db ?? $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );

		if ( ! is_object( $conn ) || ! Database::table_exists( 'seo_analyses' ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		$table       = Database::table_name( 'seo_analyses' );
		$posts_table = isset( $conn->posts ) ? $conn->posts : $wpdb->posts;

		$where_clauses = array( '1=1' );
		$params        = array();

		if ( $scope_user_id !== null && $scope_user_id > 0 ) {
			$where_clauses[] = 's.user_id = %d';
			$params[]        = $scope_user_id;
		}
		if ( $filter_post_id !== null && $filter_post_id > 0 ) {
			$where_clauses[] = 's.post_id = %d';
			$params[]        = $filter_post_id;
		}

		$where_sql = implode( ' AND ', $where_clauses );

		$count_sql = "SELECT COUNT(*) FROM {$table} s WHERE {$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total     = empty( $params )
			? (int) $conn->get_var( $count_sql )
			: (int) $conn->get_var( $conn->prepare( $count_sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}
		$offset = ( $page - 1 ) * $per_page;

		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$rows        = $conn->get_results(
			$conn->prepare(
				"SELECT s.id, s.post_id, s.user_id, s.analysis_version, s.content_hash, s.overall_score, s.status, s.results_json, s.created_at,
				        p.post_title AS wp_post_title, p.post_status AS wp_post_status, p.post_type AS wp_post_type
				 FROM {$table} s
				 LEFT JOIN {$posts_table} p ON p.ID = s.post_id
				 WHERE {$where_sql}
				 ORDER BY s.id DESC
				 LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$list_params
			),
			ARRAY_A
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$decoded     = json_decode( (string) ( $row['results_json'] ?? '{}' ), true );
				$decoded     = is_array( $decoded ) ? $decoded : array();
				$post_exists = ! empty( $row['wp_post_status'] ) && (string) $row['wp_post_status'] !== 'trash';
				$title       = $post_exists && ! empty( $row['wp_post_title'] )
					? (string) $row['wp_post_title']
					: (string) ( $decoded['post_title'] ?? '' );

				if ( $title === '' ) {
					$title = sprintf( __( '(Deleted Post #%d)', 'archondigital-autoblog' ), (int) $row['post_id'] );
				}

				$items[] = array(
					'id'               => (int) $row['id'],
					'post_id'          => (int) $row['post_id'],
					'user_id'          => (int) $row['user_id'],
					'analysis_version' => (string) $row['analysis_version'],
					'content_hash'     => (string) $row['content_hash'],
					'overall_score'    => $row['overall_score'] !== null ? (float) $row['overall_score'] : null,
					'classification'   => (string) ( $decoded['classification'] ?? ContentScorer::classify( $row['overall_score'] !== null ? (float) $row['overall_score'] : null ) ),
					'status'           => (string) $row['status'],
					'post_exists'      => $post_exists,
					'post_title'       => $title,
					'wp_post_status'   => $post_exists ? (string) $row['wp_post_status'] : 'deleted',
					'target_keyword'   => (string) ( $decoded['target_keyword'] ?? '' ),
					'language'         => (string) ( $decoded['language'] ?? 'en' ),
					'created_at'       => (string) $row['created_at'],
				);
			}
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}
}
