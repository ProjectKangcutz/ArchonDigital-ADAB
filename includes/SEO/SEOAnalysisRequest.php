<?php
/**
 * Validated immutable request DTO for Stage 7 SEO & Readability analysis.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class SEOAnalysisRequest {

	public const MAX_CONTENT_BYTES  = 1048576; // 1 MiB.
	public const MAX_KEYWORD_LEN    = 120;
	public const LANGUAGES          = array( 'id', 'en' );
	public const DEFAULT_POST_TYPES = array( 'post', 'page' );

	public readonly int $post_id;
	public readonly string $target_keyword;
	public readonly string $language;
	public readonly bool $include_ai_recommendations;
	public readonly bool $include_internal_links;
	public readonly string $execution_token;

	/** @var string[] */
	public readonly array $allowed_post_types;

	/**
	 * @param string[] $allowed_post_types
	 */
	public function __construct(
		int $post_id,
		string $target_keyword = '',
		string $language = 'en',
		bool $include_ai_recommendations = false,
		bool $include_internal_links = false,
		string $execution_token = '',
		array $allowed_post_types = self::DEFAULT_POST_TYPES
	) {
		if ( $post_id <= 0 ) {
			throw new \InvalidArgumentException( __( 'A valid WordPress post ID is required for SEO analysis.', 'archondigital-autoblog' ) );
		}

		$clean_lang = strtolower( trim( $language ) );
		if ( ! in_array( $clean_lang, self::LANGUAGES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unsupported SEO analysis language. Choose Indonesian (id) or English (en).', 'archondigital-autoblog' ) );
		}

		$clean_keyword = self::sanitize_keyword( $target_keyword );
		if ( $clean_keyword !== '' ) {
			$kw_len = function_exists( 'mb_strlen' ) ? mb_strlen( $clean_keyword, 'UTF-8' ) : strlen( $clean_keyword );
			if ( $kw_len < 2 || $kw_len > self::MAX_KEYWORD_LEN ) {
				throw new \InvalidArgumentException( __( 'Target keyword must be between 2 and 120 characters when provided.', 'archondigital-autoblog' ) );
			}
		}

		$clean_token = '';
		if ( trim( $execution_token ) !== '' ) {
			$raw_tok = strtolower( trim( $execution_token ) );
			if ( preg_match( '/^[a-f0-9]{16,128}$/', $raw_tok ) === 1 ) {
				$clean_token = $raw_tok;
			}
		}

		$types = array();
		foreach ( $allowed_post_types as $pt ) {
			$sanitized = sanitize_key( (string) $pt );
			if ( $sanitized !== '' && ! in_array( $sanitized, $types, true ) ) {
				$types[] = $sanitized;
			}
		}
		if ( empty( $types ) ) {
			$types = self::DEFAULT_POST_TYPES;
		}

		$this->post_id                    = $post_id;
		$this->target_keyword             = $clean_keyword;
		$this->language                   = $clean_lang;
		$this->include_ai_recommendations = $include_ai_recommendations;
		$this->include_internal_links     = $include_internal_links;
		$this->execution_token            = $clean_token;
		$this->allowed_post_types         = $types;
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function from_array( array $input ): self {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$keyword = isset( $input['target_keyword'] ) && is_string( $input['target_keyword'] )
			? $input['target_keyword']
			: '';
		$lang = isset( $input['language'] ) && is_string( $input['language'] )
			? $input['language']
			: self::default_site_language();
		$include_ai    = ! empty( $input['include_ai_recommendations'] );
		$include_links = ! empty( $input['include_internal_links'] );
		$token         = isset( $input['execution_token'] ) && is_string( $input['execution_token'] )
			? $input['execution_token']
			: '';

		return new self(
			$post_id,
			$keyword,
			$lang,
			$include_ai,
			$include_links,
			$token
		);
	}

	public static function default_site_language(): string {
		if ( function_exists( 'get_locale' ) ) {
			$locale = strtolower( (string) get_locale() );
			if ( strpos( $locale, 'id' ) === 0 ) {
				return 'id';
			}
		}
		return 'en';
	}

	private static function sanitize_keyword( string $keyword ): string {
		$clean = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $keyword ) : strip_tags( $keyword );
		$clean = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $clean );
		$clean = (string) preg_replace( '/\s+/u', ' ', trim( $clean ) );
		if ( $clean === '' ) {
			return '';
		}
		return function_exists( 'mb_substr' )
			? mb_substr( $clean, 0, self::MAX_KEYWORD_LEN, 'UTF-8' )
			: substr( $clean, 0, self::MAX_KEYWORD_LEN );
	}
}
