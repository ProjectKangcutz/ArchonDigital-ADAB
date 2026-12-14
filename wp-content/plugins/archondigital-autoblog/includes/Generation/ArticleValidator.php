<?php
/**
 * Validates and sanitizes AI-generated JSON payloads before persistence.
 *
 * Separates structural/safety validation from factual verification:
 * - Rejects malformed JSON, missing core fields, insufficient word/heading
 *   structure, or excessively short/empty output.
 * - Sanitizes HTML via wp_kses_post() and demotes accidental <h1> tags to <h2>.
 * - Validates AI-selected `category_id` against truly available WordPress
 *   categories and sanitizes/deduplicates `tags` (max 5), falling back safely
 *   when taxonomy fields are invalid or missing so article saving never fails.
 * - Does NOT verify external factual truth (human editorial review required).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Research\ResearchContextBuilder;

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
	public const MIN_TAG_LEN         = 2;
	public const MAX_TAG_LEN         = 60;
	public const MAX_TAGS            = 5;

	/**
	 * Parse, validate, and sanitize a raw JSON string from a provider adapter.
	 *
	 * @param array<int,array{id:int,name?:string}|int>|null $available_categories Optional category list override.
	 * @param string[]|null                                  $allowed_source_urls  Optional allowlist of validated research URLs.
	 * @return array{
	 *   title:string,
	 *   excerpt:string,
	 *   content_html:string,
	 *   seo_title:string,
	 *   seo_description:string,
	 *   word_count:int,
	 *   category_id:?int,
	 *   tags:string[]
	 * }
	 * @throws ProviderException On invalid JSON, missing core fields, or inadequate structure/length.
	 */
	public static function validate(
		string $raw_text,
		?array $available_categories = null,
		?array $allowed_source_urls = null
	): array {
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
			: trim( strip_tags( $raw_html, '<h2><h3><h4><p><ul><ol><li><strong><em><blockquote><code><pre><br><a>' ) );

		if ( $allowed_source_urls !== null ) {
			$content_html = self::strip_disallowed_links( $content_html, $allowed_source_urls );
		}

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

		$categories  = $available_categories ?? PromptBuilder::available_categories();
		$category_id = self::validate_category_id( $decoded['category_id'] ?? null, $categories );
		$tags        = self::validate_tags( $decoded['tags'] ?? null );

		return array(
			'title'           => $title,
			'excerpt'         => $excerpt,
			'content_html'    => $content_html,
			'seo_title'       => $seo_title,
			'seo_description' => $seo_desc,
			'word_count'      => $word_count,
			'category_id'     => $category_id,
			'tags'            => $tags,
		);
	}

	/**
	 * Validate AI-selected category_id against truly available categories,
	 * falling back safely to WordPress default_category (or first available).
	 *
	 * @param mixed                                    $raw_category_id
	 * @param array<int,array{id:int,name?:string}|int> $available_categories
	 */
	private static function validate_category_id( $raw_category_id, array $available_categories ): ?int {
		$available_ids = array();
		foreach ( $available_categories as $entry ) {
			if ( is_int( $entry ) && $entry > 0 ) {
				$available_ids[] = $entry;
			} elseif ( is_array( $entry ) && isset( $entry['id'] ) && (int) $entry['id'] > 0 ) {
				$available_ids[] = (int) $entry['id'];
			}
		}
		$available_ids = array_values( array_unique( $available_ids ) );

		if ( empty( $available_ids ) ) {
			return null;
		}

		$candidate = null;
		if ( is_int( $raw_category_id ) ) {
			$candidate = $raw_category_id;
		} elseif ( is_string( $raw_category_id ) && (bool) preg_match( '/^\s*\d+\s*$/', $raw_category_id ) ) {
			$candidate = (int) trim( $raw_category_id );
		}

		if ( $candidate !== null && $candidate > 0 && in_array( $candidate, $available_ids, true ) ) {
			return $candidate;
		}

		if ( function_exists( 'get_option' ) ) {
			$default_id = (int) get_option( 'default_category', 0 );
			if ( $default_id > 0 && in_array( $default_id, $available_ids, true ) ) {
				return $default_id;
			}
		}

		return $available_ids[0];
	}

	/**
	 * Sanitize, trim, case-insensitively deduplicate, and cap tags to MAX_TAGS.
	 * Invalid or empty tag inputs fall back safely to an empty array.
	 *
	 * @param mixed $raw_tags
	 * @return string[]
	 */
	private static function validate_tags( $raw_tags ): array {
		if ( ! is_array( $raw_tags ) ) {
			return array();
		}

		$clean_tags = array();
		$seen       = array();

		foreach ( $raw_tags as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) && ! is_float( $item ) ) {
				continue;
			}

			$raw = (string) $item;
			if ( function_exists( 'sanitize_text_field' ) ) {
				$raw = sanitize_text_field( $raw );
			}
			$tag = self::clean_plain_text( $raw );
			$tag = trim( ltrim( $tag, "# \t" ) );

			if ( self::str_len( $tag ) < self::MIN_TAG_LEN ) {
				continue;
			}

			$tag = self::truncate_clean( $tag, self::MAX_TAG_LEN );
			if ( self::str_len( $tag ) < self::MIN_TAG_LEN ) {
				continue;
			}

			$norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tag, 'UTF-8' ) : strtolower( $tag );
			if ( isset( $seen[ $norm ] ) ) {
				continue;
			}

			$seen[ $norm ] = true;
			$clean_tags[]  = $tag;

			if ( count( $clean_tags ) >= self::MAX_TAGS ) {
				break;
			}
		}

		return $clean_tags;
	}

	/**
	 * In Web Research mode, strip any `<a href="...">text</a>` whose URL does
	 * not match the validated research source allowlist down to plain text.
	 *
	 * @param string[] $allowed_source_urls
	 */
	private static function strip_disallowed_links( string $html, array $allowed_source_urls ): string {
		$allow_map = array();
		foreach ( $allowed_source_urls as $url ) {
			if ( ! is_string( $url ) ) {
				continue;
			}
			$norm = ResearchContextBuilder::normalize_and_validate_url( $url );
			if ( $norm !== null ) {
				$allow_map[ $norm ] = true;
			}
		}

		$result = preg_replace_callback(
			'/<a\b([^>]*)>(.*?)<\/a>/is',
			static function ( array $matches ) use ( $allow_map ): string {
				$attrs      = $matches[1];
				$inner_html = $matches[2];
				$plain_text = self::clean_plain_text( $inner_html );

				if ( preg_match( '/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $href_m ) !== 1 ) {
					return $plain_text;
				}
				$raw_href = $href_m[1] !== '' ? $href_m[1] : ( $href_m[2] !== '' ? $href_m[2] : ( $href_m[3] ?? '' ) );
				$decoded  = html_entity_decode( $raw_href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$norm     = ResearchContextBuilder::normalize_and_validate_url( $decoded );

				if ( $norm === null || ! isset( $allow_map[ $norm ] ) ) {
					return $plain_text;
				}

				$safe_url = function_exists( 'esc_url' ) ? esc_url( $norm, array( 'http', 'https' ) ) : htmlspecialchars( $norm, ENT_QUOTES, 'UTF-8' );
				return '<a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . $inner_html . '</a>';
			},
			$html
		);

		return is_string( $result ) ? $result : $html;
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
