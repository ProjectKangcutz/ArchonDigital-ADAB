<?php
/**
 * Deterministic local Keyword Analyzer (Stage 4).
 *
 * Performs zero external HTTP calls, zero LLM calls, and never fabricates
 * search volume, keyword difficulty, CPC, traffic, or ranking estimates.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class KeywordAnalyzer {

	private const NEWS_PATTERNS = array(
		'/\b(terbaru|hari ini|minggu ini|bulan ini|berita|rilis|pembaruan|tren terkini)\b/iu',
		'/\b(latest|today|breaking|news|recent|this week|this month|release notes|changelog|announcement)\b/iu',
	);

	private const RECENCY_YEAR_PATTERNS = array(
		'/\b202[4-9]\b/u',
		'/\b203[0-5]\b/u',
		'/\b(tahun ini|this year)\b/iu',
	);

	private const TRANSACTIONAL_PATTERNS = array(
		'/\b(beli|harga|jual|promo|diskon|order|pesan|daftar|unduh|download|langganan|sewa|bayar|paket harga)\b/iu',
		'/\b(buy|price|pricing|discount|coupon|deal|deals|subscribe|sign up|signup|hire|book now|purchase)\b/iu',
	);

	private const COMMERCIAL_PATTERNS = array(
		'/\b(terbaik|rekomendasi|perbandingan|bandingkan|ulasan|review|vs|alternatif|kelebihan|kekurangan)\b/iu',
		'/\b(best|top|compare|comparison|alternative|alternatives|worth it|pros and cons|benchmark|versus)\b/iu',
	);

	private const NAVIGATIONAL_PATTERNS = array(
		'/\b(login|masuk|dashboard|portal|resmi|official|docs|documentation|dokumentasi|website|situs|kontak|contact|support|bantuan)\b/iu',
	);

	public static function normalize( string $keyword ): string {
		$plain = function_exists( 'wp_strip_all_tags' )
			? wp_strip_all_tags( $keyword, true )
			: strip_tags( $keyword );
		if ( function_exists( 'sanitize_text_field' ) ) {
			$plain = sanitize_text_field( $plain );
		}
		$plain = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $plain );
		$plain = (string) preg_replace( '/\s+/u', ' ', $plain );
		$plain = trim( $plain );

		return function_exists( 'mb_strtolower' )
			? mb_strtolower( $plain, 'UTF-8' )
			: strtolower( $plain );
	}

	public static function analyze( string $keyword, string $language = 'id' ): KeywordAnalysisResult {
		$normalized = self::normalize( $keyword );
		if ( $normalized === '' ) {
			throw new \InvalidArgumentException( __( 'Keyword cannot be empty for analysis.', 'archondigital-autoblog' ) );
		}

		$hash              = hash( 'sha256', $normalized );
		$has_explicit_news = self::matches_any( $normalized, self::NEWS_PATTERNS );
		$has_recency_year  = self::matches_any( $normalized, self::RECENCY_YEAR_PATTERNS );
		$is_time_sensitive = $has_explicit_news || $has_recency_year;

		if ( self::matches_any( $normalized, self::TRANSACTIONAL_PATTERNS ) ) {
			$intent = KeywordAnalysisResult::INTENT_TRANSACTIONAL;
		} elseif ( self::matches_any( $normalized, self::COMMERCIAL_PATTERNS ) ) {
			$intent = KeywordAnalysisResult::INTENT_COMMERCIAL;
		} elseif ( $has_explicit_news ) {
			$intent = KeywordAnalysisResult::INTENT_NEWS_TIME_SENSITIVE;
		} elseif ( self::matches_any( $normalized, self::NAVIGATIONAL_PATTERNS ) ) {
			$intent = KeywordAnalysisResult::INTENT_NAVIGATIONAL;
		} else {
			$intent = KeywordAnalysisResult::INTENT_INFORMATIONAL;
		}

		$clean_lang  = strtolower( trim( $language ) ) === 'en' ? 'en' : 'id';
		$topic_scope = ( $intent === KeywordAnalysisResult::INTENT_NEWS_TIME_SENSITIVE ) ? 'news' : 'general';

		return new KeywordAnalysisResult(
			trim( $keyword ),
			$normalized,
			$hash,
			$intent,
			$is_time_sensitive,
			$clean_lang,
			$topic_scope
		);
	}

	/**
	 * @param string[] $patterns
	 */
	private static function matches_any( string $text, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) === 1 ) {
				return true;
			}
		}
		return false;
	}
}
