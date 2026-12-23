<?php
/**
 * Validated, immutable request DTO for Stage 9.10 Prompt Studio.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\PromptStudio;

use ArchonDigital\AutoBlog\Generation\GenerationRequest;

defined( 'ABSPATH' ) || exit;

final class PromptStudioRequest {

	public const SCOPE_SINGLE = 'single';
	public const SCOPE_BULK   = 'bulk';
	public const SCOPES       = array( self::SCOPE_SINGLE, self::SCOPE_BULK );

	public const METHOD_DETERMINISTIC = 'deterministic';
	public const METHOD_AI            = 'ai';
	public const METHODS              = array( self::METHOD_DETERMINISTIC, self::METHOD_AI );

	public const INTENTS = array(
		'informational',
		'commercial',
		'transactional',
		'navigational',
		'tutorial',
		'comparison',
	);

	public const MAX_TITLE_LEN = 191;
	public const MAX_NOTES_LEN = 1500;

	public readonly string $workflow_scope;
	public readonly string $title;
	public readonly string $topic;
	public readonly string $keyword;
	public readonly string $language;
	public readonly string $style;
	public readonly string $audience;
	public readonly string $search_intent;
	public readonly string $generation_mode;
	public readonly string $length_preset;
	public readonly int $min_words;
	public readonly int $max_words;
	public readonly ?int $min_chars;
	public readonly ?int $max_chars;
	/** @var array<string,mixed> */
	public readonly array $requirements;
	public readonly string $generation_method;

	/**
	 * @param array<string,mixed> $requirements
	 */
	public function __construct(
		string $workflow_scope,
		string $title,
		string $topic,
		string $keyword,
		string $language,
		string $style,
		string $audience,
		string $search_intent,
		string $generation_mode,
		string $length_preset,
		int $min_words,
		int $max_words,
		?int $min_chars,
		?int $max_chars,
		array $requirements,
		string $generation_method = self::METHOD_DETERMINISTIC
	) {
		$this->workflow_scope    = $workflow_scope;
		$this->title             = $title;
		$this->topic             = $topic;
		$this->keyword           = $keyword;
		$this->language          = $language;
		$this->style             = $style;
		$this->audience          = $audience;
		$this->search_intent     = $search_intent;
		$this->generation_mode   = $generation_mode;
		$this->length_preset     = $length_preset;
		$this->min_words         = $min_words;
		$this->max_words         = $max_words;
		$this->min_chars         = $min_chars;
		$this->max_chars         = $max_chars;
		$this->requirements      = $requirements;
		$this->generation_method = $generation_method;
	}

	/**
	 * @param array<string,mixed> $input
	 * @throws \InvalidArgumentException On invalid scope, enums, bounds, or required fields.
	 */
	public static function from_array( array $input ): self {
		$scope = isset( $input['workflow_scope'] ) ? strtolower( trim( (string) $input['workflow_scope'] ) ) : self::SCOPE_SINGLE;
		if ( ! in_array( $scope, self::SCOPES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported workflow scope selected.', 'archondigital-autoblog' ) );
		}

		$keyword = self::clean_single_line( isset( $input['keyword'] ) ? (string) $input['keyword'] : '' );
		$topic   = self::clean_single_line( isset( $input['topic'] ) ? (string) $input['topic'] : '' );

		if ( $scope === self::SCOPE_SINGLE ) {
			$kw_len = self::utf8_len( $keyword );
			if ( $kw_len < GenerationRequest::MIN_KEYWORD_LEN || $kw_len > GenerationRequest::MAX_KEYWORD_LEN ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: min chars, 2: max chars */
						__( 'Primary keyword is required for single-article prompts (%1$d–%2$d characters).', 'archondigital-autoblog' ),
						GenerationRequest::MIN_KEYWORD_LEN,
						GenerationRequest::MAX_KEYWORD_LEN
					)
				);
			}
			$t_len = self::utf8_len( $topic );
			if ( $t_len < GenerationRequest::MIN_TOPIC_LEN || $t_len > GenerationRequest::MAX_TOPIC_LEN ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: min chars, 2: max chars */
						__( 'Topic is required for single-article prompts (%1$d–%2$d characters).', 'archondigital-autoblog' ),
						GenerationRequest::MIN_TOPIC_LEN,
						GenerationRequest::MAX_TOPIC_LEN
					)
				);
			}
		} else {
			if ( $keyword === '' ) {
				$keyword = '{{keyword}}';
			}
			if ( $topic === '' ) {
				$topic = '{{topic}}';
			}
			if ( self::utf8_len( $keyword ) > GenerationRequest::MAX_KEYWORD_LEN ) {
				throw new \InvalidArgumentException( __( 'Primary keyword template exceeds maximum length.', 'archondigital-autoblog' ) );
			}
			if ( self::utf8_len( $topic ) > GenerationRequest::MAX_TOPIC_LEN ) {
				throw new \InvalidArgumentException( __( 'Topic template exceeds maximum length.', 'archondigital-autoblog' ) );
			}
		}

		$raw_title = self::clean_single_line( isset( $input['title'] ) ? (string) $input['title'] : '' );
		$title     = $raw_title !== ''
			? self::utf8_truncate( $raw_title, self::MAX_TITLE_LEN )
			: self::utf8_truncate(
				$scope === self::SCOPE_BULK ? 'Bulk Prompt: ' . ( $topic !== '{{topic}}' ? $topic : 'Shared Editorial Brief' ) : $topic,
				self::MAX_TITLE_LEN
			);

		$language = isset( $input['language'] ) && trim( (string) $input['language'] ) !== ''
			? strtolower( trim( (string) $input['language'] ) )
			: 'id';
		if ( ! in_array( $language, GenerationRequest::LANGUAGES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported article language selected.', 'archondigital-autoblog' ) );
		}

		$style = isset( $input['style'] ) && trim( (string) $input['style'] ) !== ''
			? strtolower( trim( (string) $input['style'] ) )
			: 'informative';
		if ( ! in_array( $style, GenerationRequest::STYLES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported writing style selected.', 'archondigital-autoblog' ) );
		}

		$audience = self::utf8_truncate(
			self::clean_single_line( isset( $input['audience'] ) ? (string) $input['audience'] : '' ),
			GenerationRequest::MAX_AUDIENCE_LEN
		);

		$intent = isset( $input['search_intent'] ) && trim( (string) $input['search_intent'] ) !== ''
			? strtolower( trim( (string) $input['search_intent'] ) )
			: 'informational';
		if ( ! in_array( $intent, self::INTENTS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported search intent selected.', 'archondigital-autoblog' ) );
		}

		$generation_mode = isset( $input['generation_mode'] ) && trim( (string) $input['generation_mode'] ) !== ''
			? strtolower( trim( (string) $input['generation_mode'] ) )
			: GenerationRequest::MODE_AI_ONLY;
		if ( ! in_array( $generation_mode, GenerationRequest::MODES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported generation mode selected.', 'archondigital-autoblog' ) );
		}

		$length_preset = isset( $input['length_preset'] ) && trim( (string) $input['length_preset'] ) !== ''
			? strtolower( trim( (string) $input['length_preset'] ) )
			: LengthController::PRESET_MEDIUM;

		$min_words = self::parse_nullable_int( $input['min_words'] ?? null );
		$max_words = self::parse_nullable_int( $input['max_words'] ?? null );
		$min_chars = self::parse_nullable_int( $input['min_chars'] ?? null );
		$max_chars = self::parse_nullable_int( $input['max_chars'] ?? null );

		$targets = LengthController::normalize_targets(
			$length_preset,
			$min_words,
			$max_words,
			$min_chars,
			$max_chars
		);

		$method = isset( $input['generation_method'] ) && trim( (string) $input['generation_method'] ) !== ''
			? strtolower( trim( (string) $input['generation_method'] ) )
			: self::METHOD_DETERMINISTIC;
		if ( ! in_array( $method, self::METHODS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported prompt generation method selected.', 'archondigital-autoblog' ) );
		}

		$requirements = array(
			'include_faq'            => ! empty( $input['include_faq'] ),
			'include_image_briefs'   => ! empty( $input['include_image_briefs'] ),
			'seo_strict'             => ! isset( $input['seo_strict'] ) || ! empty( $input['seo_strict'] ),
			'readability_focus'      => ! isset( $input['readability_focus'] ) || ! empty( $input['readability_focus'] ),
			'internal_linking_notes' => self::utf8_truncate( self::clean_multiline( isset( $input['internal_linking_notes'] ) ? (string) $input['internal_linking_notes'] : '' ), 600 ),
			'brand_constraints'      => self::utf8_truncate( self::clean_multiline( isset( $input['brand_constraints'] ) ? (string) $input['brand_constraints'] : '' ), 800 ),
			'forbidden_claims'       => self::utf8_truncate( self::clean_multiline( isset( $input['forbidden_claims'] ) ? (string) $input['forbidden_claims'] : '' ), 800 ),
			'custom_notes'           => self::utf8_truncate( self::clean_multiline( isset( $input['custom_notes'] ) ? (string) $input['custom_notes'] : '' ), self::MAX_NOTES_LEN ),
			'auto_expand_once'       => ! empty( $input['auto_expand_once'] ),
		);

		return new self(
			$scope,
			$title,
			$topic,
			$keyword,
			$language,
			$style,
			$audience,
			$intent,
			$generation_mode,
			$targets['preset'],
			$targets['min_words'],
			$targets['max_words'],
			$targets['min_chars'],
			$targets['max_chars'],
			$requirements,
			$method
		);
	}

	/**
	 * @return array{preset:string,min_words:int,max_words:int,min_chars:?int,max_chars:?int}
	 */
	public function length_targets(): array {
		return array(
			'preset'    => $this->length_preset,
			'min_words' => $this->min_words,
			'max_words' => $this->max_words,
			'min_chars' => $this->min_chars,
			'max_chars' => $this->max_chars,
		);
	}

	/**
	 * @param mixed $value
	 */
	private static function parse_nullable_int( $value ): ?int {
		if ( $value === null || $value === '' ) {
			return null;
		}
		if ( ! is_numeric( $value ) ) {
			throw new \InvalidArgumentException( __( 'Length targets must be valid positive integers.', 'archondigital-autoblog' ) );
		}
		$int = (int) $value;
		return $int > 0 ? $int : null;
	}

	private static function clean_single_line( string $value ): string {
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $value );
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}

	private static function clean_multiline( string $value ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$value = wp_strip_all_tags( $value, false );
		} else {
			$value = strip_tags( $value );
		}
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		$value = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $value );
		return trim( $value );
	}

	private static function utf8_len( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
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
