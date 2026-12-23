<?php
/**
 * Deterministic Reference section builder for Web Research drafts (Stage 4).
 *
 * Security & attribution guarantees:
 * - Uses ONLY validated ResearchSourceItem entries from ResearchContext.
 * - Never generates or accepts reference URLs from LLM text output.
 * - Deduplicates by url_hash / normalized URL.
 * - Escapes every URL (`esc_url`) and text label (`esc_html`) and enforces
 *   `rel="noopener noreferrer"`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchReferenceFormatter {

	/**
	 * Append a deterministic References / Referensi section to sanitized HTML.
	 *
	 * @param ResearchSourceItem[] $sources
	 */
	public static function append_references( string $content_html, array $sources, string $language = 'id' ): string {
		$items_html = self::build_list_items( $sources );
		if ( $items_html === '' ) {
			return $content_html;
		}

		$heading = strtolower( trim( $language ) ) === 'en'
			? 'References'
			: 'Referensi';

		$section = "\n<h2>" . self::escape_html( $heading ) . "</h2>\n"
			. "<ul>\n" . $items_html . "\n</ul>";

		return rtrim( $content_html ) . $section;
	}

	/**
	 * @param ResearchSourceItem[] $sources
	 */
	private static function build_list_items( array $sources ): string {
		$lines = array();
		$seen  = array();

		foreach ( $sources as $source ) {
			if ( ! ( $source instanceof ResearchSourceItem ) ) {
				continue;
			}

			$normalized_url = ResearchContextBuilder::normalize_and_validate_url( $source->url );
			if ( $normalized_url === null ) {
				continue;
			}

			$hash = $source->url_hash !== '' ? $source->url_hash : hash( 'sha256', $normalized_url );
			if ( isset( $seen[ $hash ] ) ) {
				continue;
			}
			$seen[ $hash ] = true;

			$label = trim( $source->title ) !== '' ? $source->title : $source->domain;
			if ( $label === '' ) {
				$label = $normalized_url;
			}

			$safe_url   = function_exists( 'esc_url' ) ? esc_url( $normalized_url, array( 'http', 'https' ) ) : htmlspecialchars( $normalized_url, ENT_QUOTES, 'UTF-8' );
			$safe_label = self::escape_html( $label );
			if ( $safe_url === '' || $safe_label === '' ) {
				continue;
			}

			$meta_parts = array();
			if ( $source->domain !== '' ) {
				$meta_parts[] = self::escape_html( $source->domain );
			}
			if ( $source->published_date !== null && $source->published_date !== '' ) {
				$meta_parts[] = self::escape_html( $source->published_date );
			}

			$meta_suffix = ! empty( $meta_parts )
				? ' &mdash; ' . implode( ' · ', $meta_parts )
				: '';

			$lines[] = '<li><a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . $safe_label . '</a>' . $meta_suffix . '</li>';
		}

		return implode( "\n", $lines );
	}

	private static function escape_html( string $text ): string {
		return function_exists( 'esc_html' )
			? esc_html( $text )
			: htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}
