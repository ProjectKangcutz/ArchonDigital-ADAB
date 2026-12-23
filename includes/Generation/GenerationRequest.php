<?php
/**
 * Validated, immutable input DTO for Stage 3 single-article generation.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Research\ResearchRequest;

defined( 'ABSPATH' ) || exit;

final class GenerationRequest {

	public const MODE_AI_ONLY      = 'ai_only';
	public const MODE_WEB_RESEARCH = 'web_research';
	public const MODES             = array( self::MODE_AI_ONLY, self::MODE_WEB_RESEARCH );

	public const LANGUAGES = array( 'id', 'en' );
	public const LENGTHS   = array( 'short', 'medium', 'long' );
	public const STYLES    = array( 'informative', 'editorial', 'conversational', 'technical' );

	public const MIN_KEYWORD_LEN  = 2;
	public const MAX_KEYWORD_LEN  = 120;
	public const MIN_TOPIC_LEN    = 3;
	public const MAX_TOPIC_LEN    = 200;
	public const MAX_AUDIENCE_LEN = 120;

	public readonly string $topic;
	public readonly string $language;
	public readonly string $length;
	public readonly string $style;
	public readonly string $audience;
	public readonly string $idempotency_key;
	public readonly string $keyword;
	public readonly string $generation_mode;
	public readonly string $search_depth;
	public readonly int $max_results;
	public readonly ?string $time_range;
	public readonly ?int $approved_prompt_id;
	public readonly string $approved_snapshot_hash;
	public readonly bool $require_approved_prompt;
	/** @var array<string,mixed>|null */
	public readonly ?array $approved_prompt_snapshot;

	/**
	 * @param array<string,mixed>|null $approved_prompt_snapshot
	 */
	public function __construct(
		string $topic,
		string $language,
		string $length,
		string $style,
		string $audience,
		string $idempotency_key,
		string $keyword = '',
		string $generation_mode = self::MODE_AI_ONLY,
		string $search_depth = ResearchRequest::DEFAULT_SEARCH_DEPTH,
		int $max_results = ResearchRequest::DEFAULT_MAX_RESULTS,
		?string $time_range = null,
		?int $approved_prompt_id = null,
		string $approved_snapshot_hash = '',
		bool $require_approved_prompt = false,
		?array $approved_prompt_snapshot = null
	) {
		$this->topic                    = $topic;
		$this->language                 = $language;
		$this->length                   = $length;
		$this->style                    = $style;
		$this->audience                 = $audience;
		$this->idempotency_key          = $idempotency_key;
		$this->keyword                  = $keyword;
		$this->generation_mode          = in_array( $generation_mode, self::MODES, true ) ? $generation_mode : self::MODE_AI_ONLY;
		$this->search_depth             = in_array( $search_depth, ResearchRequest::DEPTHS, true ) ? $search_depth : ResearchRequest::DEFAULT_SEARCH_DEPTH;
		$this->max_results              = max( ResearchRequest::MIN_RESULTS, min( ResearchRequest::MAX_RESULTS, $max_results ) );
		$this->time_range               = ( $time_range !== null && in_array( $time_range, ResearchRequest::TIME_RANGES, true ) ) ? $time_range : null;
		$this->approved_prompt_id       = ( $approved_prompt_id !== null && $approved_prompt_id > 0 ) ? $approved_prompt_id : null;
		$clean_hash                     = strtolower( trim( $approved_snapshot_hash ) );
		$this->approved_snapshot_hash   = preg_match( '/^[a-f0-9]{64}$/', $clean_hash ) === 1 ? $clean_hash : '';
		$this->require_approved_prompt  = $require_approved_prompt;
		$this->approved_prompt_snapshot = $approved_prompt_snapshot;
	}

	/**
	 * Validate and sanitize raw request input into a GenerationRequest.
	 *
	 * @param array<string,mixed> $input
	 * @throws \InvalidArgumentException On missing/invalid keyword, topic, enum, mode, research bounds, or idempotency token.
	 */
	public static function from_array( array $input ): self {
		$keyword     = self::clean_single_line( isset( $input['keyword'] ) ? (string) $input['keyword'] : '' );
		$keyword_len = function_exists( 'mb_strlen' ) ? mb_strlen( $keyword, 'UTF-8' ) : strlen( $keyword );
		if ( $keyword_len < self::MIN_KEYWORD_LEN || $keyword_len > self::MAX_KEYWORD_LEN ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min keyword chars, 2: max keyword chars */
					__( 'Primary keyword is required and must be between %1$d and %2$d characters.', 'archondigital-autoblog' ),
					self::MIN_KEYWORD_LEN,
					self::MAX_KEYWORD_LEN
				)
			);
		}

		$topic = self::clean_single_line( isset( $input['topic'] ) ? (string) $input['topic'] : '' );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $topic, 'UTF-8' ) : strlen( $topic );
		if ( $len < self::MIN_TOPIC_LEN || $len > self::MAX_TOPIC_LEN ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min topic chars, 2: max topic chars */
					__( 'Topic must be between %1$d and %2$d characters.', 'archondigital-autoblog' ),
					self::MIN_TOPIC_LEN,
					self::MAX_TOPIC_LEN
				)
			);
		}

		$language = isset( $input['language'] ) && trim( (string) $input['language'] ) !== ''
			? strtolower( trim( (string) $input['language'] ) )
			: 'id';
		if ( ! in_array( $language, self::LANGUAGES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported article language selected.', 'archondigital-autoblog' ) );
		}

		$length = isset( $input['length'] ) && trim( (string) $input['length'] ) !== ''
			? strtolower( trim( (string) $input['length'] ) )
			: 'medium';
		if ( ! in_array( $length, self::LENGTHS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported article length preset selected.', 'archondigital-autoblog' ) );
		}

		$style = isset( $input['style'] ) && trim( (string) $input['style'] ) !== ''
			? strtolower( trim( (string) $input['style'] ) )
			: 'informative';
		if ( ! in_array( $style, self::STYLES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported writing style selected.', 'archondigital-autoblog' ) );
		}

		$audience     = self::clean_single_line( isset( $input['audience'] ) ? (string) $input['audience'] : '' );
		$audience_len = function_exists( 'mb_strlen' ) ? mb_strlen( $audience, 'UTF-8' ) : strlen( $audience );
		if ( $audience_len > self::MAX_AUDIENCE_LEN ) {
			$audience = function_exists( 'mb_substr' )
				? mb_substr( $audience, 0, self::MAX_AUDIENCE_LEN, 'UTF-8' )
				: substr( $audience, 0, self::MAX_AUDIENCE_LEN );
		}

		$generation_mode = isset( $input['generation_mode'] ) && trim( (string) $input['generation_mode'] ) !== ''
			? strtolower( trim( (string) $input['generation_mode'] ) )
			: self::MODE_AI_ONLY;
		if ( ! in_array( $generation_mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported generation mode selected.', 'archondigital-autoblog' ) );
		}

		$search_depth = isset( $input['search_depth'] ) && trim( (string) $input['search_depth'] ) !== ''
			? strtolower( trim( (string) $input['search_depth'] ) )
			: ResearchRequest::DEFAULT_SEARCH_DEPTH;
		if ( ! in_array( $search_depth, ResearchRequest::DEPTHS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported research search depth selected.', 'archondigital-autoblog' ) );
		}

		$max_results = isset( $input['max_results'] ) && is_numeric( $input['max_results'] )
			? max( ResearchRequest::MIN_RESULTS, min( ResearchRequest::MAX_RESULTS, (int) $input['max_results'] ) )
			: ResearchRequest::DEFAULT_MAX_RESULTS;

		$raw_time_range = isset( $input['time_range'] ) ? strtolower( trim( (string) $input['time_range'] ) ) : '';
		if ( $raw_time_range === '' || $raw_time_range === 'any' ) {
			$time_range = null;
		} elseif ( in_array( $raw_time_range, ResearchRequest::TIME_RANGES, true ) ) {
			$time_range = $raw_time_range;
		} else {
			throw new \InvalidArgumentException( __( 'Unsupported research time range selected.', 'archondigital-autoblog' ) );
		}

		$token = isset( $input['generation_token'] ) ? strtolower( trim( (string) $input['generation_token'] ) ) : '';
		if ( ! (bool) preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new \InvalidArgumentException( __( 'Missing or invalid generation submission token. Reload the form and try again.', 'archondigital-autoblog' ) );
		}

		$approved_prompt_id = isset( $input['approved_prompt_id'] ) && is_numeric( $input['approved_prompt_id'] ) && (int) $input['approved_prompt_id'] > 0
			? (int) $input['approved_prompt_id']
			: null;
		$approved_hash      = isset( $input['approved_snapshot_hash'] ) ? strtolower( trim( (string) $input['approved_snapshot_hash'] ) ) : '';
		$require_approved   = ! empty( $input['require_approved_prompt'] );

		if ( $require_approved && $approved_prompt_id === null ) {
			throw new \InvalidArgumentException( __( 'An approved Prompt Studio snapshot is required to generate this article.', 'archondigital-autoblog' ) );
		}
		if ( $approved_hash !== '' && preg_match( '/^[a-f0-9]{64}$/', $approved_hash ) !== 1 ) {
			throw new \InvalidArgumentException( __( 'Invalid approved prompt snapshot hash.', 'archondigital-autoblog' ) );
		}

		return new self(
			$topic,
			$language,
			$length,
			$style,
			$audience,
			$token,
			$keyword,
			$generation_mode,
			$search_depth,
			$max_results,
			$time_range,
			$approved_prompt_id,
			$approved_hash,
			$require_approved
		);
	}

	private static function clean_single_line( string $value ): string {
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $value );
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}
}
