<?php
/**
 * Word & Character Length Controller for Stage 9.10 Prompt Studio.
 *
 * Strictly distinguishes requested length targets from actual measured output.
 * Never reports a requested word/character target as achieved without
 * measuring the generated plain text.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\PromptStudio;

defined( 'ABSPATH' ) || exit;

final class LengthController {

	public const PRESET_SHORT  = 'short';
	public const PRESET_MEDIUM = 'medium';
	public const PRESET_LONG   = 'long';
	public const PRESET_CUSTOM = 'custom';
	public const PRESETS       = array(
		self::PRESET_SHORT,
		self::PRESET_MEDIUM,
		self::PRESET_LONG,
		self::PRESET_CUSTOM,
	);

	public const PRESET_WORD_RANGES = array(
		self::PRESET_SHORT  => array( 'min' => 500, 'max' => 700 ),
		self::PRESET_MEDIUM => array( 'min' => 900, 'max' => 1200 ),
		self::PRESET_LONG   => array( 'min' => 1400, 'max' => 1800 ),
	);

	public const MIN_WORDS_BOUND = 150;
	public const MAX_WORDS_BOUND = 6000;
	public const MIN_CHARS_BOUND = 800;
	public const MAX_CHARS_BOUND = 50000;

	/**
	 * Hard cap on automatic expansion calls per generation request to prevent
	 * infinite loops and runaway provider token cost.
	 */
	public const MAX_EXPANSION_ATTEMPTS = 1;

	public const STATUS_BELOW_MIN    = 'below_min';
	public const STATUS_WITHIN       = 'within_target';
	public const STATUS_ABOVE_MAX    = 'above_max';
	public const STATUS_NOT_SET      = 'not_set';

	/**
	 * Validate and normalize requested word/character targets.
	 *
	 * @return array{
	 *   preset:string,
	 *   min_words:int,
	 *   max_words:int,
	 *   min_chars:?int,
	 *   max_chars:?int
	 * }
	 * @throws \InvalidArgumentException On invalid bounds or min > max.
	 */
	public static function normalize_targets(
		string $preset,
		?int $min_words = null,
		?int $max_words = null,
		?int $min_chars = null,
		?int $max_chars = null
	): array {
		$preset = strtolower( trim( $preset ) );
		if ( ! in_array( $preset, self::PRESETS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported length preset selected.', 'archondigital-autoblog' ) );
		}

		if ( $preset !== self::PRESET_CUSTOM ) {
			$defaults = self::PRESET_WORD_RANGES[ $preset ];
			$min_w    = $min_words !== null && $min_words > 0 ? $min_words : $defaults['min'];
			$max_w    = $max_words !== null && $max_words > 0 ? $max_words : $defaults['max'];
		} else {
			$min_w = $min_words ?? 0;
			$max_w = $max_words ?? 0;
		}

		if ( $min_w < self::MIN_WORDS_BOUND || $min_w > self::MAX_WORDS_BOUND ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min word bound, 2: max word bound */
					__( 'Minimum word target must be between %1$d and %2$d words.', 'archondigital-autoblog' ),
					self::MIN_WORDS_BOUND,
					self::MAX_WORDS_BOUND
				)
			);
		}
		if ( $max_w < self::MIN_WORDS_BOUND || $max_w > self::MAX_WORDS_BOUND ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min word bound, 2: max word bound */
					__( 'Maximum word target must be between %1$d and %2$d words.', 'archondigital-autoblog' ),
					self::MIN_WORDS_BOUND,
					self::MAX_WORDS_BOUND
				)
			);
		}
		if ( $min_w > $max_w ) {
			throw new \InvalidArgumentException( __( 'Minimum word target cannot exceed maximum word target.', 'archondigital-autoblog' ) );
		}

		$norm_min_c = ( $min_chars !== null && $min_chars > 0 ) ? $min_chars : null;
		$norm_max_c = ( $max_chars !== null && $max_chars > 0 ) ? $max_chars : null;

		if ( $norm_min_c !== null && ( $norm_min_c < self::MIN_CHARS_BOUND || $norm_min_c > self::MAX_CHARS_BOUND ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min char bound, 2: max char bound */
					__( 'Minimum character target must be between %1$d and %2$d characters.', 'archondigital-autoblog' ),
					self::MIN_CHARS_BOUND,
					self::MAX_CHARS_BOUND
				)
			);
		}
		if ( $norm_max_c !== null && ( $norm_max_c < self::MIN_CHARS_BOUND || $norm_max_c > self::MAX_CHARS_BOUND ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: min char bound, 2: max char bound */
					__( 'Maximum character target must be between %1$d and %2$d characters.', 'archondigital-autoblog' ),
					self::MIN_CHARS_BOUND,
					self::MAX_CHARS_BOUND
				)
			);
		}
		if ( $norm_min_c !== null && $norm_max_c !== null && $norm_min_c > $norm_max_c ) {
			throw new \InvalidArgumentException( __( 'Minimum character target cannot exceed maximum character target.', 'archondigital-autoblog' ) );
		}

		return array(
			'preset'    => $preset,
			'min_words' => $min_w,
			'max_words' => $max_w,
			'min_chars' => $norm_min_c,
			'max_chars' => $norm_max_c,
		);
	}

	/**
	 * Map a custom or preset word target to a safe output token ceiling.
	 * Token budgets act purely as upper ceilings, never length guarantees.
	 */
	public static function recommended_max_tokens( int $max_words ): int {
		$estimated = (int) ceil( max( 300, $max_words ) * 2.4 ) + 600;
		return max( 2000, min( 8192, $estimated ) );
	}

	/**
	 * Render explicit length target instructions for embedding into prompts.
	 *
	 * @param array{preset?:string,min_words:int,max_words:int,min_chars?:?int,max_chars?:?int} $targets
	 */
	public static function format_instruction( array $targets ): string {
		$min_w = (int) ( $targets['min_words'] ?? 900 );
		$max_w = (int) ( $targets['max_words'] ?? 1200 );
		$parts = array(
			sprintf( 'Target word count: %d-%d words (strictly aim to meet at least %d substantive words without filler or repetition).', $min_w, $max_w, $min_w ),
		);

		$min_c = isset( $targets['min_chars'] ) && is_numeric( $targets['min_chars'] ) && (int) $targets['min_chars'] > 0
			? (int) $targets['min_chars']
			: null;
		$max_c = isset( $targets['max_chars'] ) && is_numeric( $targets['max_chars'] ) && (int) $targets['max_chars'] > 0
			? (int) $targets['max_chars']
			: null;

		if ( $min_c !== null && $max_c !== null ) {
			$parts[] = sprintf( 'Target plain-text character count: %d-%d characters (excluding HTML tags).', $min_c, $max_c );
		} elseif ( $min_c !== null ) {
			$parts[] = sprintf( 'Minimum plain-text character count: %d characters (excluding HTML tags).', $min_c );
		} elseif ( $max_c !== null ) {
			$parts[] = sprintf( 'Maximum plain-text character count: %d characters (excluding HTML tags).', $max_c );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Measure actual plain-text word and character counts from article HTML.
	 *
	 * @return array{words:int,chars:int}
	 */
	public static function measure( string $html ): array {
		$cleaned = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html );
		$plain   = function_exists( 'wp_strip_all_tags' )
			? wp_strip_all_tags( $cleaned, true )
			: strip_tags( $cleaned );
		$plain   = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain   = (string) preg_replace( '/\s+/u', ' ', $plain );
		$plain   = trim( $plain );

		if ( $plain === '' ) {
			return array(
				'words' => 0,
				'chars' => 0,
			);
		}

		$words_arr = preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );
		$words     = is_array( $words_arr ) ? count( $words_arr ) : 0;
		$chars     = function_exists( 'mb_strlen' ) ? mb_strlen( $plain, 'UTF-8' ) : strlen( $plain );

		return array(
			'words' => $words,
			'chars' => $chars,
		);
	}

	/**
	 * Evaluate generated HTML strictly against requested targets.
	 *
	 * @param array{preset?:string,min_words:int,max_words:int,min_chars?:?int,max_chars?:?int} $targets
	 * @return array{
	 *   requested_preset:string,
	 *   requested_min_words:int,
	 *   requested_max_words:int,
	 *   requested_min_chars:?int,
	 *   requested_max_chars:?int,
	 *   actual_words:int,
	 *   actual_chars:int,
	 *   words_status:string,
	 *   chars_status:string,
	 *   within_target:bool,
	 *   expansion_attempts:int,
	 *   summary:string
	 * }
	 */
	public static function evaluate( string $html, array $targets, int $expansion_attempts = 0 ): array {
		$measured = self::measure( $html );
		$actual_w = $measured['words'];
		$actual_c = $measured['chars'];

		$preset = isset( $targets['preset'] ) && is_string( $targets['preset'] ) ? $targets['preset'] : self::PRESET_MEDIUM;
		$min_w  = max( 0, (int) ( $targets['min_words'] ?? 0 ) );
		$max_w  = max( $min_w, (int) ( $targets['max_words'] ?? 0 ) );
		$min_c  = isset( $targets['min_chars'] ) && is_numeric( $targets['min_chars'] ) && (int) $targets['min_chars'] > 0
			? (int) $targets['min_chars']
			: null;
		$max_c  = isset( $targets['max_chars'] ) && is_numeric( $targets['max_chars'] ) && (int) $targets['max_chars'] > 0
			? (int) $targets['max_chars']
			: null;

		$words_status = self::STATUS_WITHIN;
		if ( $min_w > 0 && $actual_w < $min_w ) {
			$words_status = self::STATUS_BELOW_MIN;
		} elseif ( $max_w > 0 && $actual_w > $max_w ) {
			$words_status = self::STATUS_ABOVE_MAX;
		}

		$chars_status = self::STATUS_NOT_SET;
		if ( $min_c !== null || $max_c !== null ) {
			$chars_status = self::STATUS_WITHIN;
			if ( $min_c !== null && $actual_c < $min_c ) {
				$chars_status = self::STATUS_BELOW_MIN;
			} elseif ( $max_c !== null && $actual_c > $max_c ) {
				$chars_status = self::STATUS_ABOVE_MAX;
			}
		}

		$within = ( $words_status === self::STATUS_WITHIN )
			&& ( $chars_status === self::STATUS_NOT_SET || $chars_status === self::STATUS_WITHIN );

		$summary_parts = array(
			sprintf(
				'Actual: %d words / %d chars (requested: %d-%d words%s).',
				$actual_w,
				$actual_c,
				$min_w,
				$max_w,
				( $min_c !== null || $max_c !== null )
					? sprintf(
						', %s-%s chars',
						$min_c !== null ? (string) $min_c : 'any',
						$max_c !== null ? (string) $max_c : 'any'
					)
					: ''
			),
		);

		if ( $words_status === self::STATUS_BELOW_MIN ) {
			$summary_parts[] = sprintf( 'Shortfall: %d words below minimum.', $min_w - $actual_w );
		} elseif ( $words_status === self::STATUS_ABOVE_MAX ) {
			$summary_parts[] = sprintf( 'Overage: %d words above maximum.', $actual_w - $max_w );
		}

		if ( $chars_status === self::STATUS_BELOW_MIN && $min_c !== null ) {
			$summary_parts[] = sprintf( 'Character shortfall: %d chars below minimum.', $min_c - $actual_c );
		} elseif ( $chars_status === self::STATUS_ABOVE_MAX && $max_c !== null ) {
			$summary_parts[] = sprintf( 'Character overage: %d chars above maximum.', $actual_c - $max_c );
		}

		if ( $within ) {
			$summary_parts[] = 'Within requested target.';
		}

		return array(
			'requested_preset'    => $preset,
			'requested_min_words' => $min_w,
			'requested_max_words' => $max_w,
			'requested_min_chars' => $min_c,
			'requested_max_chars' => $max_c,
			'actual_words'        => $actual_w,
			'actual_chars'        => $actual_c,
			'words_status'        => $words_status,
			'chars_status'        => $chars_status,
			'within_target'       => $within,
			'expansion_attempts'  => max( 0, $expansion_attempts ),
			'summary'             => implode( ' ', $summary_parts ),
		);
	}

	/**
	 * Determine whether a single bounded expansion pass is permitted.
	 *
	 * @param array{words_status?:string,actual_words?:int} $report
	 */
	public static function should_attempt_expansion( array $report, int $attempts_used ): bool {
		if ( $attempts_used >= self::MAX_EXPANSION_ATTEMPTS ) {
			return false;
		}
		return ( $report['words_status'] ?? '' ) === self::STATUS_BELOW_MIN
			&& (int) ( $report['actual_words'] ?? 0 ) > 0;
	}

	/**
	 * Build targets array matching a legacy GenerationRequest length preset.
	 *
	 * @return array{preset:string,min_words:int,max_words:int,min_chars:?int,max_chars:?int}
	 */
	public static function targets_for_preset( string $preset ): array {
		$range = self::PRESET_WORD_RANGES[ $preset ] ?? self::PRESET_WORD_RANGES[ self::PRESET_MEDIUM ];
		return array(
			'preset'    => isset( self::PRESET_WORD_RANGES[ $preset ] ) ? $preset : self::PRESET_MEDIUM,
			'min_words' => $range['min'],
			'max_words' => $range['max'],
			'min_chars' => null,
			'max_chars' => null,
		);
	}
}
