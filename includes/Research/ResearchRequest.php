<?php
/**
 * Validated, immutable input DTO for Stage 4 Web Research queries.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchRequest {

	public const DEPTHS      = array( 'basic', 'advanced' );
	public const TOPICS      = array( 'general', 'news' );
	public const TIME_RANGES = array( 'day', 'week', 'month', 'year' );

	public const DEFAULT_SEARCH_DEPTH  = 'basic';
	public const DEFAULT_TOPIC         = 'general';
	public const DEFAULT_MAX_RESULTS   = 5;
	public const MIN_RESULTS           = 1;
	public const MAX_RESULTS           = 8;
	public const MIN_CHUNKS_PER_SOURCE = 1;
	public const MAX_CHUNKS_PER_SOURCE = 3;
	public const MAX_DOMAINS           = 10;
	public const MAX_QUERY_LEN         = 400;

	public readonly string $query;
	public readonly string $search_depth;
	public readonly string $topic;
	public readonly int $max_results;
	public readonly ?string $time_range;
	public readonly ?int $chunks_per_source;
	/** @var string[] */
	public readonly array $include_domains;
	/** @var string[] */
	public readonly array $exclude_domains;

	/**
	 * @param string[] $include_domains
	 * @param string[] $exclude_domains
	 */
	public function __construct(
		string $query,
		string $search_depth = self::DEFAULT_SEARCH_DEPTH,
		string $topic = self::DEFAULT_TOPIC,
		int $max_results = self::DEFAULT_MAX_RESULTS,
		?string $time_range = null,
		?int $chunks_per_source = null,
		array $include_domains = array(),
		array $exclude_domains = array()
	) {
		$clean_query = self::clean_query( $query );
		if ( $clean_query === '' ) {
			throw new \InvalidArgumentException( __( 'Research query cannot be empty.', 'archondigital-autoblog' ) );
		}

		$depth = strtolower( trim( $search_depth ) );
		if ( ! in_array( $depth, self::DEPTHS, true ) ) {
			$depth = self::DEFAULT_SEARCH_DEPTH;
		}

		$clean_topic = strtolower( trim( $topic ) );
		if ( ! in_array( $clean_topic, self::TOPICS, true ) ) {
			$clean_topic = self::DEFAULT_TOPIC;
		}

		$clamped_results = max( self::MIN_RESULTS, min( self::MAX_RESULTS, $max_results ) );

		$clean_time_range = null;
		if ( $time_range !== null && trim( $time_range ) !== '' ) {
			$candidate_tr = strtolower( trim( $time_range ) );
			if ( in_array( $candidate_tr, self::TIME_RANGES, true ) ) {
				$clean_time_range = $candidate_tr;
			}
		}

		$clean_chunks = null;
		if ( $depth === 'advanced' && $chunks_per_source !== null ) {
			$clean_chunks = max( self::MIN_CHUNKS_PER_SOURCE, min( self::MAX_CHUNKS_PER_SOURCE, $chunks_per_source ) );
		}

		$this->query             = $clean_query;
		$this->search_depth      = $depth;
		$this->topic             = $clean_topic;
		$this->max_results       = $clamped_results;
		$this->time_range        = $clean_time_range;
		$this->chunks_per_source = $clean_chunks;
		$this->include_domains   = self::sanitize_domains( $include_domains );
		$this->exclude_domains   = self::sanitize_domains( $exclude_domains );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function from_array( array $input ): self {
		$query        = isset( $input['query'] ) ? (string) $input['query'] : '';
		$search_depth = isset( $input['search_depth'] ) ? (string) $input['search_depth'] : self::DEFAULT_SEARCH_DEPTH;
		$topic        = isset( $input['topic'] ) ? (string) $input['topic'] : self::DEFAULT_TOPIC;
		$max_results  = isset( $input['max_results'] ) && is_numeric( $input['max_results'] )
			? (int) $input['max_results']
			: self::DEFAULT_MAX_RESULTS;
		$time_range   = isset( $input['time_range'] ) && is_string( $input['time_range'] )
			? $input['time_range']
			: null;
		$chunks       = isset( $input['chunks_per_source'] ) && is_numeric( $input['chunks_per_source'] )
			? (int) $input['chunks_per_source']
			: null;
		$inc_domains  = isset( $input['include_domains'] ) && is_array( $input['include_domains'] )
			? $input['include_domains']
			: array();
		$exc_domains  = isset( $input['exclude_domains'] ) && is_array( $input['exclude_domains'] )
			? $input['exclude_domains']
			: array();

		return new self(
			$query,
			$search_depth,
			$topic,
			$max_results,
			$time_range,
			$chunks,
			$inc_domains,
			$exc_domains
		);
	}

	/**
	 * @param array<int,mixed> $raw_domains
	 * @return string[]
	 */
	public static function sanitize_domains( array $raw_domains ): array {
		$out  = array();
		$seen = array();

		foreach ( $raw_domains as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			$host = strtolower( trim( $entry ) );
			$host = preg_replace( '#^https?://#i', '', $host );
			$host = trim( (string) strtok( (string) $host, '/' ), '.' );
			if ( $host === '' || strlen( $host ) > 253 ) {
				continue;
			}
			if ( $host === 'localhost' || substr( $host, -10 ) === '.localhost' || substr( $host, -6 ) === '.local' || substr( $host, -9 ) === '.internal' ) {
				continue;
			}
			if ( filter_var( $host, FILTER_VALIDATE_IP ) !== false ) {
				continue;
			}
			if ( ! (bool) preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host ) ) {
				continue;
			}
			if ( isset( $seen[ $host ] ) ) {
				continue;
			}
			$seen[ $host ] = true;
			$out[]         = $host;
			if ( count( $out ) >= self::MAX_DOMAINS ) {
				break;
			}
		}

		return $out;
	}

	private static function clean_query( string $query ): string {
		if ( function_exists( 'sanitize_text_field' ) ) {
			$query = sanitize_text_field( $query );
		}
		$query = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $query );
		$query = (string) preg_replace( '/\s+/u', ' ', $query );
		$query = trim( $query );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $query, 0, self::MAX_QUERY_LEN, 'UTF-8' );
		}
		return substr( $query, 0, self::MAX_QUERY_LEN );
	}
}
