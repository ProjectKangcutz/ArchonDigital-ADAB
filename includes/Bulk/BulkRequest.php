<?php
/**
 * Validated, immutable DTO for Stage 5 Premium Bulk Batch creation.
 *
 * Parses newline-delimited keywords, normalizes/deduplicates via SHA-256
 * (keeping first occurrence order), enforces 2..120 char bounds across ALL
 * lines (fail-all on any invalid line), caps unique keywords at 50, and
 * derives deterministic GenerationRequest-compatible topics.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Research\KeywordAnalyzer;
use ArchonDigital\AutoBlog\Research\ResearchRequest;

defined( 'ABSPATH' ) || exit;

final class BulkRequest {

	public const MAX_BATCH_NAME_LEN  = 191;
	public const MAX_UNIQUE_KEYWORDS = 50;

	public readonly string $batch_name;
	public readonly string $language;
	public readonly string $length;
	public readonly string $style;
	public readonly string $audience;
	public readonly string $generation_mode;
	public readonly string $search_depth;
	public readonly int $max_results;
	public readonly ?string $time_range;
	public readonly string $batch_token;
	public readonly int $deduplicated_count;
	public readonly ?int $approved_prompt_id;
	public readonly string $approved_snapshot_hash;
	/** @var array<string,mixed>|null */
	public readonly ?array $approved_prompt_snapshot;

	/**
	 * @var array<int,array{keyword:string,normalized:string,keyword_hash:string,topic:string}>
	 */
	public readonly array $items;

	/**
	 * @param array<int,array{keyword:string,normalized:string,keyword_hash:string,topic:string}> $items
	 * @param array<string,mixed>|null                                                            $approved_prompt_snapshot
	 */
	public function __construct(
		string $batch_name,
		array $items,
		string $language,
		string $length,
		string $style,
		string $audience,
		string $generation_mode,
		string $search_depth,
		int $max_results,
		?string $time_range,
		string $batch_token,
		int $deduplicated_count = 0,
		?int $approved_prompt_id = null,
		string $approved_snapshot_hash = '',
		?array $approved_prompt_snapshot = null
	) {
		$this->batch_name               = $batch_name;
		$this->items                    = $items;
		$this->language                 = $language;
		$this->length                   = $length;
		$this->style                    = $style;
		$this->audience                 = $audience;
		$this->generation_mode          = $generation_mode;
		$this->search_depth             = $search_depth;
		$this->max_results              = $max_results;
		$this->time_range               = $time_range;
		$this->batch_token              = $batch_token;
		$this->deduplicated_count       = max( 0, $deduplicated_count );
		$this->approved_prompt_id       = ( $approved_prompt_id !== null && $approved_prompt_id > 0 ) ? $approved_prompt_id : null;
		$clean_hash                     = strtolower( trim( $approved_snapshot_hash ) );
		$this->approved_snapshot_hash   = preg_match( '/^[a-f0-9]{64}$/', $clean_hash ) === 1 ? $clean_hash : '';
		$this->approved_prompt_snapshot = $approved_prompt_snapshot;
	}

	/**
	 * Return a copy carrying a verified, immutable approved Prompt Studio snapshot.
	 *
	 * @param array<string,mixed> $snapshot
	 */
	public function with_approved_snapshot( int $prompt_id, string $snapshot_hash, array $snapshot ): self {
		return new self(
			$this->batch_name,
			$this->items,
			$this->language,
			$this->length,
			$this->style,
			$this->audience,
			$this->generation_mode,
			$this->search_depth,
			$this->max_results,
			$this->time_range,
			$this->batch_token,
			$this->deduplicated_count,
			$prompt_id,
			$snapshot_hash,
			$snapshot
		);
	}

	/**
	 * Parse and validate bulk submission input.
	 *
	 * @param array<string,mixed> $input
	 * @throws \InvalidArgumentException On empty list, invalid line length, >50 unique keywords, invalid enum, or bad token.
	 */
	public static function from_array( array $input ): self {
		$raw_name   = self::clean_single_line( isset( $input['batch_name'] ) ? (string) $input['batch_name'] : '' );
		$batch_name = $raw_name !== ''
			? self::utf8_truncate( $raw_name, self::MAX_BATCH_NAME_LEN )
			: 'Bulk Batch ' . gmdate( 'Y-m-d H:i' ) . ' UTC';

		$language = isset( $input['language'] ) && trim( (string) $input['language'] ) !== ''
			? strtolower( trim( (string) $input['language'] ) )
			: 'id';
		if ( ! in_array( $language, GenerationRequest::LANGUAGES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported article language selected.', 'archondigital-autoblog' ) );
		}

		$length = isset( $input['length'] ) && trim( (string) $input['length'] ) !== ''
			? strtolower( trim( (string) $input['length'] ) )
			: 'medium';
		if ( ! in_array( $length, GenerationRequest::LENGTHS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported article length preset selected.', 'archondigital-autoblog' ) );
		}

		$style = isset( $input['style'] ) && trim( (string) $input['style'] ) !== ''
			? strtolower( trim( (string) $input['style'] ) )
			: 'informative';
		if ( ! in_array( $style, GenerationRequest::STYLES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported writing style selected.', 'archondigital-autoblog' ) );
		}

		$audience = self::clean_single_line( isset( $input['audience'] ) ? (string) $input['audience'] : '' );
		$audience = self::utf8_truncate( $audience, GenerationRequest::MAX_AUDIENCE_LEN );

		$generation_mode = isset( $input['generation_mode'] ) && trim( (string) $input['generation_mode'] ) !== ''
			? strtolower( trim( (string) $input['generation_mode'] ) )
			: GenerationRequest::MODE_AI_ONLY;
		if ( ! in_array( $generation_mode, GenerationRequest::MODES, true ) ) {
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

		$batch_token = isset( $input['batch_token'] ) ? strtolower( trim( (string) $input['batch_token'] ) ) : '';
		if ( preg_match( '/^[a-f0-9]{64}$/', $batch_token ) !== 1 ) {
			throw new \InvalidArgumentException( __( 'Missing or invalid batch submission token. Reload the page and try again.', 'archondigital-autoblog' ) );
		}

		$raw_keywords = isset( $input['keywords'] ) ? (string) $input['keywords'] : '';
		$lines        = preg_split( '/\r\n|\r|\n/', $raw_keywords );
		if ( ! is_array( $lines ) ) {
			$lines = array();
		}

		$seen_hashes        = array();
		$items              = array();
		$deduplicated_count = 0;
		$line_number        = 0;

		foreach ( $lines as $raw_line ) {
			$line_number++;
			$trimmed = trim( $raw_line );
			if ( $trimmed === '' ) {
				continue;
			}

			$display    = self::clean_single_line( $trimmed );
			$normalized = KeywordAnalyzer::normalize( $display );
			$char_len   = function_exists( 'mb_strlen' )
				? mb_strlen( $display, 'UTF-8' )
				: strlen( $display );

			if (
				$normalized === ''
				|| $char_len < GenerationRequest::MIN_KEYWORD_LEN
				|| $char_len > GenerationRequest::MAX_KEYWORD_LEN
			) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: line number, 2: min chars, 3: max chars */
						__( 'Keyword on line %1$d must be between %2$d and %3$d characters.', 'archondigital-autoblog' ),
						$line_number,
						GenerationRequest::MIN_KEYWORD_LEN,
						GenerationRequest::MAX_KEYWORD_LEN
					)
				);
			}

			$hash = hash( 'sha256', $normalized );
			if ( isset( $seen_hashes[ $hash ] ) ) {
				$deduplicated_count++;
				continue;
			}
			$seen_hashes[ $hash ] = true;

			$prefix = $language === 'id' ? 'Artikel: ' : 'Guide: ';
			$topic  = self::utf8_truncate( $prefix . $display, GenerationRequest::MAX_TOPIC_LEN );

			$items[] = array(
				'keyword'      => $display,
				'normalized'   => $normalized,
				'keyword_hash' => $hash,
				'topic'        => $topic,
			);
		}

		if ( empty( $items ) ) {
			throw new \InvalidArgumentException( __( 'Enter at least one valid primary keyword.', 'archondigital-autoblog' ) );
		}

		if ( count( $items ) > self::MAX_UNIQUE_KEYWORDS ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %d: maximum unique keywords per batch */
					__( 'A batch may contain at most %d unique keywords.', 'archondigital-autoblog' ),
					self::MAX_UNIQUE_KEYWORDS
				)
			);
		}

		$approved_prompt_id = isset( $input['approved_prompt_id'] ) && is_numeric( $input['approved_prompt_id'] ) && (int) $input['approved_prompt_id'] > 0
			? (int) $input['approved_prompt_id']
			: null;
		$approved_hash      = isset( $input['approved_snapshot_hash'] ) ? strtolower( trim( (string) $input['approved_snapshot_hash'] ) ) : '';
		if ( $approved_hash !== '' && preg_match( '/^[a-f0-9]{64}$/', $approved_hash ) !== 1 ) {
			throw new \InvalidArgumentException( __( 'Invalid approved prompt snapshot hash.', 'archondigital-autoblog' ) );
		}

		return new self(
			$batch_name,
			$items,
			$language,
			$length,
			$style,
			$audience,
			$generation_mode,
			$search_depth,
			$max_results,
			$time_range,
			$batch_token,
			$deduplicated_count,
			$approved_prompt_id,
			$approved_hash
		);
	}

	/**
	 * Return shared batch settings JSON payload (non-secret configuration only).
	 *
	 * @return array<string,mixed>
	 */
	public function batch_settings(): array {
		$settings = array(
			'batch_token'        => $this->batch_token,
			'language'           => $this->language,
			'length'             => $this->length,
			'style'              => $this->style,
			'audience'           => $this->audience,
			'generation_mode'    => $this->generation_mode,
			'search_depth'       => $this->search_depth,
			'max_results'        => $this->max_results,
			'time_range'         => $this->time_range,
			'deduplicated_count' => $this->deduplicated_count,
		);
		if ( $this->approved_prompt_id !== null && is_array( $this->approved_prompt_snapshot ) ) {
			$settings['approved_prompt_id']       = $this->approved_prompt_id;
			$settings['approved_snapshot_hash']   = $this->approved_snapshot_hash;
			$settings['approved_prompt_snapshot'] = $this->approved_prompt_snapshot;
		}
		return $settings;
	}

	private static function clean_single_line( string $value ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$value = wp_strip_all_tags( $value, true );
		} else {
			$value = strip_tags( $value );
		}
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $value );
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}

	private static function utf8_truncate( string $text, int $max_chars ): string {
		if ( $max_chars <= 0 || $text === '' ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max_chars, 'UTF-8' );
		}
		if ( preg_match( '/^.{0,' . $max_chars . '}/us', $text, $matches ) === 1 ) {
			return $matches[0];
		}
		return substr( $text, 0, $max_chars );
	}
}
