<?php
/**
 * Validates and sanitizes AI-generated JSON payloads before persistence.
 *
 * Separates structural/safety validation from factual verification:
 * - Rejects malformed JSON, missing fields, insufficient word/heading
 *   structure, or excessively short/empty output.
 * - Sanitizes HTML via wp_kses_post() and demotes accidental <h1> tags to <h2>.
 * - Does NOT verify external factual truth (human editorial review required).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Providers\ProviderException;

defined( 'ABSPATH' ) || exit;

final class ArticleValidator {

	public const MIN_TITLE_LEN       = 10;
	public const MAX_TITLE_LEN       = 255;
	public const MIN_EXCERPT_LEN     = 30;
	public const MAX_EXCERPT_LEN     = 500;
	public const MIN_CONTENT_WORDS   = 150;
	public const MIN_CONTENT_CHARS   = 800;
	public const MAX_CONTENT_CHARS   = 30000;
	public const MAX_SEO_TITLE_LEN   = 255;
	public const MAX_SEO_DESC_LEN    = 512;

	/**
	 * Parse, validate, and sanitize a raw JSON string from a provider adapter.
	 *
	 * @return array{
	 *   title:string,
	 *   excerpt:string,
	 *   content_html:string,
	 *   seo_title:string,
	 *   seo_description:string,
	 *   word_count:int
	 * }
	 * @throws ProviderException On invalid JSON, missing fields, or inadequate structure/length.
	 */
	public static function validate( string $raw_text ): array {
		$clean_json = self::strip_bom_and_fence( $raw_text );
		$decoded    = json_decode( $clean_json, true );

		if ( ! is_array( $decoded ) ) {
			throw new ProviderException(
				'invalid_output',
				__( 'Generated output was not valid JSON.', 'archondigital-autoblog' )
			);
		}

		$required = array( 'title', 'excerpt', 'content_html', 'seo_title', 'seo_description' );
		foreach ( $required as $key ) {
			if ( ! isset( $decoded[ $key ] ) || ! is_string( $decoded[ $key ] ) ) {
				throw new ProviderException(
					'invalid_output',
					sprintf(
						/* translators: %s: missing JSON field name */
						__( 'Generated article is missing required field "%s".', 'archondigital-autoblog' ),
						$key
					)
				);
			}
		}

		$title = self::clean_plain_text( $decoded['title'] );
		$title = self::truncate_clean( $title, self::MAX_TITLE_LEN );
		if ( self::str_len( $title ) < self::MIN_TITLE_LEN ) {
			throw new ProviderException(
				'invalid_output',
				__( 'Generated article title is missing or too short.', 'archondigital-autoblog' )
			);
		}

		$raw_html = trim( $decoded['content_html'] );
		// Demote accidental <h1> headings inside body so the post title owns <h1>.
		$raw_html = (string) preg_replace( '/<\s*h1(\b[^>]*)>/i', '<h2$1>', $raw_html );
		$raw_html = (string) preg_replace( '/<\s*\/\s*h1\s*>/i', '</h2>', $raw_html );

		$content_html = function_exists( 'wp_kses_post' )
			? trim( wp_kses_post( $raw_html ) )
			: trim( strip_tags( $raw_html, '<h2><h3><h4><p><ul><ol><li><strong><em><blockquote><code><pre><br>' ) );

		if ( $content_html === '' || self::str_len( $content_html ) > self::MAX_CONTENT_CHARS ) {
			throw new ProviderException(
				'invalid_output',
				__( 'Generated article body is empty or exceeds safe length limits.', 'archondigital-autoblog' )
			);
		}

		$p_count       = (int) preg_match_all( '/<p\b/i', $content_html );
		$heading_count = (int) preg_match_all( '/<h[23]\b/i', $content_html );
		if ( $p_count < 2 || $heading_count < 1 ) {
			throw new ProviderException(
				'invalid_output',
				__( 'Generated article lacks required heading or paragraph structure.', 'archondigital-autoblog' )
			);
		}

		$plain_body = self::clean_plain_text( $content_html );
		$words      = preg_split( '/\s+/u', $plain_body, -1, PREG_SPLIT_NO_EMPTY );
		$word_count = is_array( $words ) ? count( $words ) : 0;

		if ( self::str_len( $plain_body ) < self::MIN_CONTENT_CHARS || $word_count < self::MIN_CONTENT_WORDS ) {
			throw new ProviderException(
				'invalid_output',
				__( 'Generated article content is too short to publish as a draft.', 'archondigital-autoblog' )
			);
		}

		$excerpt = self::clean_plain_text( $decoded['excerpt'] );
		$excerpt = self::truncate_clean( $excerpt, self::MAX_EXCERPT_LEN );
		if ( self::str_len( $excerpt ) < self::MIN_EXCERPT_LEN ) {
			$excerpt = self::truncate_clean( $plain_body, self::MAX_EXCERPT_LEN );
		}

		$seo_title = self::clean_plain_text( $decoded['seo_title'] );
		if ( self::str_len( $seo_title ) < self::MIN_TITLE_LEN ) {
			$seo_title = $title;
		}
		$seo_title = self::truncate_clean( $seo_title, self::MAX_SEO_TITLE_LEN );

		$seo_desc = self::clean_plain_text( $decoded['seo_description'] );
		if ( self::str_len( $seo_desc ) < self::MIN_EXCERPT_LEN ) {
			$seo_desc = $excerpt;
		}
		$seo_desc = self::truncate_clean( $seo_desc, self::MAX_SEO_DESC_LEN );

		return array(
			'title'           => $title,
			'excerpt'         => $excerpt,
			'content_html'    => $content_html,
			'seo_title'       => $seo_title,
			'seo_description' => $seo_desc,
			'word_count'      => $word_count,
		);
	}

	private static function strip_bom_and_fence( string $text ): string {
		$clean = trim( $text );
		if ( substr( $clean, 0, 3 ) === "\xEF\xBB\xBF" ) {
			$clean = substr( $clean, 3 );
		}
		if ( preg_match( '/^```(?:json)?\s*\R(.*?)\R```$/is', $clean, $matches ) ) {
			$clean = trim( $matches[1] );
		}
		return $clean;
	}

	private static function clean_plain_text( string $text ): string {
		$stripped = function_exists( 'wp_strip_all_tags' )
			? wp_strip_all_tags( $text, true )
			: strip_tags( $text );
		$collapsed = (string) preg_replace( '/\s+/u', ' ', $stripped );
		return trim( $collapsed );
	}

	private static function str_len( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	private static function truncate_clean( string $text, int $max_len ): string {
		if ( self::str_len( $text ) <= $max_len ) {
			return $text;
		}
		$slice = function_exists( 'mb_substr' )
			? mb_substr( $text, 0, $max_len, 'UTF-8' )
			: substr( $text, 0, $max_len );
		$last_space = function_exists( 'mb_strrpos' )
			? mb_strrpos( $slice, ' ', 0, 'UTF-8' )
			: strrpos( $slice, ' ' );
		if ( is_int( $last_space ) && $last_space > (int) ( $max_len * 0.6 ) ) {
			$slice = function_exists( 'mb_substr' )
				? mb_substr( $slice, 0, $last_space, 'UTF-8' )
				: substr( $slice, 0, $last_space );
		}
		return trim( $slice );
	}
}
