<?php
/**
 * Bounded Internal Link Analyzer (Premium `advanced_internal_linking`).
 *
 * Contract:
 * - Queries ONLY same-site WordPress `post` and `page` items with `post_status = 'publish'`.
 * - Bounded candidate fetch (max 150 raw candidates queried in DB, scored and capped at 20).
 * - Excludes current post, unpublished posts, invalid URLs, self-links, already-linked
 *   URLs in the source content, and low-relevance matches below MIN_SCORE_THRESHOLD.
 * - Produces suggestions ONLY — never modifies article content automatically.
 *
 * Weights (total 100):
 * - Topic / keyword similarity: 40
 * - Category similarity:        25
 * - Tag similarity:             15
 * - Title term similarity:      20
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class InternalLinkAnalyzer {

	public const MAX_CANDIDATES         = 20;
	public const MAX_DB_SCAN            = 150;
	public const MIN_SCORE_THRESHOLD    = 15.0;
	public const WEIGHT_TOPIC_KEYWORD   = 40.0;
	public const WEIGHT_CATEGORY        = 25.0;
	public const WEIGHT_TAG             = 15.0;
	public const WEIGHT_TITLE           = 20.0;

	/** @var callable|null */
	private $candidate_fetcher;

	/**
	 * @param callable|null $candidate_fetcher Optional custom fetcher for unit testing.
	 */
	public function __construct( ?callable $candidate_fetcher = null ) {
		$this->candidate_fetcher = $candidate_fetcher;
	}

	/**
	 * @param array{
	 *   post_id:int,
	 *   post_title:string,
	 *   post_content:string,
	 *   target_keyword?:string,
	 *   categories?:string[],
	 *   tags?:string[],
	 *   permalink?:string,
	 *   site_host?:string
	 * } $source
	 * @return InternalLinkCandidate[]
	 */
	public function analyze( array $source ): array {
		$current_post_id = (int) ( $source['post_id'] ?? 0 );
		$source_title    = trim( (string) ( $source['post_title'] ?? '' ) );
		$source_html     = (string) ( $source['post_content'] ?? '' );
		$source_keyword  = trim( (string) ( $source['target_keyword'] ?? '' ) );
		$source_cats     = self::normalize_term_list( isset( $source['categories'] ) && is_array( $source['categories'] ) ? $source['categories'] : array() );
		$source_tags     = self::normalize_term_list( isset( $source['tags'] ) && is_array( $source['tags'] ) ? $source['tags'] : array() );
		$site_host       = SEOAnalyzer::normalize_host( (string) ( $source['site_host'] ?? SEOAnalyzer::detect_site_host() ) );
		$current_url_key = self::canonical_url_key( (string) ( $source['permalink'] ?? '' ), $site_host );

		$existing_links = $this->extract_existing_link_keys( $source_html, $site_host );
		$topic_terms    = self::extract_significant_terms( $source_keyword . ' ' . $source_title );
		$title_terms    = self::extract_significant_terms( $source_title );

		$raw_candidates = $this->fetch_candidates( $current_post_id );
		$scored         = array();

		foreach ( $raw_candidates as $cand ) {
			if ( ! is_array( $cand ) ) {
				continue;
			}
			$cid     = isset( $cand['post_id'] ) ? (int) $cand['post_id'] : 0;
			$cstatus = strtolower( trim( (string) ( $cand['post_status'] ?? '' ) ) );
			$ctype   = strtolower( trim( (string) ( $cand['post_type'] ?? '' ) ) );
			$ctitle  = trim( (string) ( $cand['title'] ?? '' ) );
			$curl    = trim( (string) ( $cand['url'] ?? '' ) );

			if ( $cid <= 0 || $cid === $current_post_id ) {
				continue;
			}
			if ( $cstatus !== 'publish' || ! in_array( $ctype, SEOAnalysisRequest::DEFAULT_POST_TYPES, true ) ) {
				continue;
			}
			if ( $ctitle === '' || ! self::is_valid_same_site_url( $curl, $site_host ) ) {
				continue;
			}

			$url_key = self::canonical_url_key( $curl, $site_host );
			if ( $url_key === '' || ( $current_url_key !== '' && $url_key === $current_url_key ) || isset( $existing_links[ $url_key ] ) ) {
				continue;
			}

			$cand_cats = self::normalize_term_list( isset( $cand['categories'] ) && is_array( $cand['categories'] ) ? $cand['categories'] : array() );
			$cand_tags = self::normalize_term_list( isset( $cand['tags'] ) && is_array( $cand['tags'] ) ? $cand['tags'] : array() );
			$cand_kw   = trim( (string) ( $cand['target_keyword'] ?? '' ) );
			$cand_text = $ctitle . ' ' . $cand_kw . ' ' . trim( (string) ( $cand['excerpt'] ?? '' ) );

			$topic_terms_c = self::extract_significant_terms( $cand_text );
			$title_terms_c = self::extract_significant_terms( $ctitle );

			$topic_ratio = self::jaccard_like_overlap( $topic_terms, $topic_terms_c );
			$cat_ratio   = self::exact_overlap_ratio( $source_cats, $cand_cats );
			$tag_ratio   = self::exact_overlap_ratio( $source_tags, $cand_tags );
			$title_ratio = self::jaccard_like_overlap( $title_terms, $title_terms_c );

			// Also boost topic match when exact phrase/keyword occurs in candidate text.
			if ( $source_keyword !== '' && SEOAnalyzer::phrase_or_term_match( $source_keyword, $cand_text ) === 'exact' ) {
				$topic_ratio = max( $topic_ratio, 0.9 );
			}

			$score = ( $topic_ratio * self::WEIGHT_TOPIC_KEYWORD )
				+ ( $cat_ratio * self::WEIGHT_CATEGORY )
				+ ( $tag_ratio * self::WEIGHT_TAG )
				+ ( $title_ratio * self::WEIGHT_TITLE );

			if ( $score < self::MIN_SCORE_THRESHOLD ) {
				continue;
			}

			$reasons = array();
			if ( $topic_ratio > 0.0 ) {
				$reasons[] = __( 'Topic & keyword relevance', 'archondigital-autoblog' );
			}
			if ( $cat_ratio > 0.0 ) {
				$reasons[] = __( 'Shared category', 'archondigital-autoblog' );
			}
			if ( $tag_ratio > 0.0 ) {
				$reasons[] = __( 'Shared tags', 'archondigital-autoblog' );
			}
			if ( $title_ratio > 0.0 ) {
				$reasons[] = __( 'Related title focus', 'archondigital-autoblog' );
			}

			$primary_cat = ! empty( $cand['categories'][0] ) ? trim( (string) $cand['categories'][0] ) : __( 'Uncategorized', 'archondigital-autoblog' );
			$anchor      = $this->build_anchor_suggestion( $ctitle, $source_keyword );

			$scored[] = new InternalLinkCandidate(
				$cid,
				$ctitle,
				$curl,
				$primary_cat,
				implode( ' + ', $reasons ),
				$score,
				$anchor
			);
		}

		usort(
			$scored,
			static function ( InternalLinkCandidate $a, InternalLinkCandidate $b ): int {
				$cmp = $b->internal_score <=> $a->internal_score;
				return $cmp !== 0 ? $cmp : ( $a->post_id <=> $b->post_id );
			}
		);

		return array_slice( $scored, 0, self::MAX_CANDIDATES );
	}

	/**
	 * Bounded query against published `post`/`page` rows via `$wpdb`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_candidates( int $exclude_post_id ): array {
		if ( $this->candidate_fetcher !== null ) {
			$custom = call_user_func( $this->candidate_fetcher, $exclude_post_id );
			return is_array( $custom ) ? $custom : array();
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) ) {
			return array();
		}

		$posts_table = $wpdb->posts;
		$limit       = self::MAX_DB_SCAN;
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_excerpt, post_status, post_type
				 FROM {$posts_table}
				 WHERE ID != %d
				   AND post_status = 'publish'
				   AND post_type IN ('post', 'page')
				 ORDER BY post_modified_gmt DESC, ID DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$exclude_post_id,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$pid = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			if ( $pid <= 0 ) {
				continue;
			}
			$url = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : '';
			if ( $url === '' ) {
				continue;
			}

			$cats = array();
			if ( function_exists( 'wp_get_post_terms' ) ) {
				$cat_terms = wp_get_post_terms( $pid, 'category', array( 'fields' => 'names' ) );
				if ( is_array( $cat_terms ) ) {
					$cats = $cat_terms;
				}
				$tag_terms = wp_get_post_terms( $pid, 'post_tag', array( 'fields' => 'names' ) );
				$tags      = is_array( $tag_terms ) ? $tag_terms : array();
			} else {
				$tags = array();
			}

			$kw = function_exists( 'get_post_meta' ) ? trim( (string) get_post_meta( $pid, '_adab_primary_keyword', true ) ) : '';

			$out[] = array(
				'post_id'        => $pid,
				'title'          => (string) ( $row['post_title'] ?? '' ),
				'excerpt'        => (string) ( $row['post_excerpt'] ?? '' ),
				'post_status'    => (string) ( $row['post_status'] ?? '' ),
				'post_type'      => (string) ( $row['post_type'] ?? 'post' ),
				'url'            => $url,
				'categories'     => $cats,
				'tags'           => $tags,
				'target_keyword' => $kw,
			);
		}

		return $out;
	}

	/**
	 * @return array<string,bool>
	 */
	private function extract_existing_link_keys( string $html, string $site_host ): array {
		$stats = ( new SEOAnalyzer() )->extract_link_stats( $html, $site_host );
		$keys  = array();
		foreach ( $stats['internal_urls'] as $url ) {
			$k = self::canonical_url_key( $url, $site_host );
			if ( $k !== '' ) {
				$keys[ $k ] = true;
			}
		}
		return $keys;
	}

	public static function is_valid_same_site_url( string $url, string $site_host ): bool {
		$url = trim( $url );
		if ( $url === '' || preg_match( '/[\s<>"\']/', $url ) === 1 ) {
			return false;
		}
		if ( $url[0] === '/' && ( ! isset( $url[1] ) || $url[1] !== '/' ) ) {
			return true;
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( $scheme !== 'http' && $scheme !== 'https' ) {
			return false;
		}
		if ( $site_host === '' ) {
			return true;
		}
		return SEOAnalyzer::normalize_host( (string) $parsed['host'] ) === $site_host;
	}

	public static function canonical_url_key( string $url, string $site_host ): string {
		$url = trim( $url );
		if ( $url === '' ) {
			return '';
		}
		if ( $url[0] === '/' ) {
			$path = (string) wp_parse_url( 'http://example.invalid' . $url, PHP_URL_PATH );
			return rtrim( strtolower( $path ), '/' ) ?: '/';
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}
		$host = SEOAnalyzer::normalize_host( (string) $parsed['host'] );
		if ( $site_host !== '' && $host !== $site_host ) {
			return '';
		}
		$path = isset( $parsed['path'] ) ? rtrim( strtolower( (string) $parsed['path'] ), '/' ) : '';
		return $path !== '' ? $path : '/';
	}

	private function build_anchor_suggestion( string $candidate_title, string $source_keyword ): string {
		$clean = trim( wp_strip_all_tags( $candidate_title ) );
		if ( strlen( $clean ) > 80 ) {
			$clean = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 77, 'UTF-8' ) . '...' : substr( $clean, 0, 77 ) . '...';
		}
		if ( $clean !== '' ) {
			return $clean;
		}
		return $source_keyword !== '' ? $source_keyword : __( 'Related guide', 'archondigital-autoblog' );
	}

	/**
	 * @param string[] $terms
	 * @return string[]
	 */
	private static function normalize_term_list( array $terms ): array {
		$out = array();
		foreach ( $terms as $term ) {
			$val = trim( (string) $term );
			$val = function_exists( 'mb_strtolower' ) ? mb_strtolower( $val, 'UTF-8' ) : strtolower( $val );
			if ( $val !== '' && ! in_array( $val, $out, true ) ) {
				$out[] = $val;
			}
		}
		return $out;
	}

	/**
	 * @return string[]
	 */
	private static function extract_significant_terms( string $text ): array {
		$stop  = array( 'the', 'and', 'for', 'with', 'from', 'that', 'this', 'into', 'your', 'how', 'what', 'dan', 'yang', 'untuk', 'dengan', 'dari', 'pada', 'cara', 'atau', 'adalah', 'sebagai' );
		$words = SEOAnalyzer::split_words( $text );
		$terms = array();
		foreach ( $words as $w ) {
			$lw = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w, 'UTF-8' ) : strtolower( $w );
			if ( strlen( $lw ) < 3 || in_array( $lw, $stop, true ) ) {
				continue;
			}
			if ( ! in_array( $lw, $terms, true ) ) {
				$terms[] = $lw;
			}
		}
		return $terms;
	}

	/**
	 * @param string[] $a
	 * @param string[] $b
	 */
	private static function jaccard_like_overlap( array $a, array $b ): float {
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$common = count( array_intersect( $a, $b ) );
		if ( $common === 0 ) {
			return 0.0;
		}
		$denom = max( 1, min( count( $a ), count( $b ) ) );
		return min( 1.0, $common / $denom );
	}

	/**
	 * @param string[] $a
	 * @param string[] $b
	 */
	private static function exact_overlap_ratio( array $a, array $b ): float {
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$common = count( array_intersect( $a, $b ) );
		if ( $common === 0 ) {
			return 0.0;
		}
		return min( 1.0, $common / max( 1, min( count( $a ), count( $b ) ) ) );
	}
}
