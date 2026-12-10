<?php
/**
 * Validated, immutable input DTO for Stage 3 single-article generation.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

defined( 'ABSPATH' ) || exit;

final class GenerationRequest {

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

	public function __construct(
		string $topic,
		string $language,
		string $length,
		string $style,
		string $audience,
		string $idempotency_key,
		string $keyword = ''
	) {
		$this->topic           = $topic;
		$this->language        = $language;
		$this->length          = $length;
		$this->style           = $style;
		$this->audience        = $audience;
		$this->idempotency_key = $idempotency_key;
		$this->keyword         = $keyword;
	}

	/**
	 * Validate and sanitize raw request input into a GenerationRequest.
	 *
	 * @param array<string,mixed> $input
	 * @throws \InvalidArgumentException On missing/invalid keyword, topic, enum, or idempotency token.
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

		$token = isset( $input['generation_token'] ) ? strtolower( trim( (string) $input['generation_token'] ) ) : '';
		if ( ! (bool) preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			throw new \InvalidArgumentException( __( 'Missing or invalid generation submission token. Reload the form and try again.', 'archondigital-autoblog' ) );
		}

		return new self( $topic, $language, $length, $style, $audience, $token, $keyword );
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
