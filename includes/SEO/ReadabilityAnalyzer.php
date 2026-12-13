<?php
/**
 * Deterministic Readability Analyzer for English ('en') and Indonesian ('id').
 *
 * Strictly separates language models:
 * - English Flesch Reading Ease is computed ONLY when language === 'en'.
 * - Indonesian readability uses structural metrics appropriate to Indonesian
 *   (sentence length, paragraph brevity, heading scannability, list usage, and
 *   opening/closing structural signals) and explicitly marks English Flesch as
 *   not applicable (`not_applicable`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class ReadabilityAnalyzer {

	private const EN_CONCLUSION_CUES = array(
		'conclusion', 'summary', 'final thoughts', 'takeaway', 'key takeaways', 'wrap up', 'in summary',
	);
	private const ID_CONCLUSION_CUES = array(
		'kesimpulan', 'ringkasan', 'penutup', 'rangkuman', 'intinya', 'poin penting',
	);

	/**
	 * @return array{summary:array<string,mixed>,checks:SEOCheckResult[]}
	 */
	public function analyze( string $content_html, string $language = 'en' ): array {
		$lang       = in_array( strtolower( trim( $language ) ), SEOAnalysisRequest::LANGUAGES, true )
			? strtolower( trim( $language ) )
			: 'en';
		$plain_text = SEOAnalyzer::extract_plain_text( $content_html );
		$words      = SEOAnalyzer::split_words( $plain_text );
		$word_count = count( $words );

		$sentences      = $this->split_sentences( $plain_text );
		$sentence_count = count( $sentences );

		$paragraphs           = $this->extract_paragraphs( $content_html, $plain_text );
		$paragraph_count      = count( $paragraphs );
		$long_paragraph_count = 0;
		$max_para_words       = 0;
		foreach ( $paragraphs as $para ) {
			$p_words = count( SEOAnalyzer::split_words( $para ) );
			if ( $p_words > $max_para_words ) {
				$max_para_words = $p_words;
			}
			if ( $p_words > 120 ) {
				$long_paragraph_count++;
			}
		}

		$long_sentence_limit = $lang === 'id' ? 24 : 22;
		$long_sentence_count = 0;
		foreach ( $sentences as $sentence ) {
			if ( count( SEOAnalyzer::split_words( $sentence ) ) > $long_sentence_limit ) {
				$long_sentence_count++;
			}
		}

		$avg_sentence_length = $sentence_count > 0 ? round( $word_count / $sentence_count, 2 ) : 0.0;
		$long_sentence_ratio = $sentence_count > 0 ? round( $long_sentence_count / $sentence_count, 4 ) : 0.0;

		$heading_count = preg_match_all( '/<h[2-6]\b[^>]*>/i', $content_html );
		$heading_count = is_int( $heading_count ) ? $heading_count : 0;

		$list_count = preg_match_all( '/<(ul|ol)\b[^>]*>/i', $content_html );
		$list_count = is_int( $list_count ) ? $list_count : 0;

		$words_per_heading = $heading_count > 0 ? round( $word_count / $heading_count, 1 ) : (float) $word_count;

		$has_intro      = $paragraph_count >= 1 && count( SEOAnalyzer::split_words( $paragraphs[0] ?? '' ) ) >= 12;
		$has_conclusion = $this->detect_conclusion( $content_html, $paragraphs, $lang );

		$english_flesch = null;
		if ( $lang === 'en' && $word_count >= 20 && $sentence_count > 0 ) {
			$english_flesch = $this->compute_english_flesch( $words, $word_count, $sentence_count );
		}

		$checks = array();
		if ( $word_count < 10 || $sentence_count === 0 ) {
			$checks[] = new SEOCheckResult(
				'readability_sentence_length',
				__( 'Sentence Length & Flow', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'Insufficient prose (< 10 words) to calculate sentence readability reliably.', 'archondigital-autoblog' ),
				'',
				array( 'word_count' => $word_count, 'sentence_count' => $sentence_count )
			);
			$checks[] = new SEOCheckResult(
				'readability_paragraph_structure',
				__( 'Paragraph Density', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'Insufficient content to evaluate paragraph structure.', 'archondigital-autoblog' ),
				'',
				array( 'paragraph_count' => $paragraph_count )
			);
		} else {
			$checks[] = $this->build_sentence_check( $avg_sentence_length, $long_sentence_ratio, $long_sentence_count, $lang );
			$checks[] = $this->build_paragraph_check( $paragraph_count, $long_paragraph_count, $max_para_words );
		}

		$checks[] = $this->build_scannability_check( $word_count, $heading_count, $list_count, $words_per_heading, $has_intro, $has_conclusion );
		$checks[] = $this->build_english_flesch_check( $lang, $english_flesch, $word_count );

		$summary = array(
			'language'              => $lang,
			'metric_model'          => $lang === 'en' ? 'en_flesch_structural' : 'id_structural',
			'word_count'            => $word_count,
			'sentence_count'        => $sentence_count,
			'paragraph_count'       => $paragraph_count,
			'avg_sentence_length'   => $avg_sentence_length,
			'long_sentence_count'   => $long_sentence_count,
			'long_sentence_ratio'   => $long_sentence_ratio,
			'long_paragraph_count'  => $long_paragraph_count,
			'max_paragraph_words'   => $max_para_words,
			'heading_count'         => $heading_count,
			'words_per_heading'     => $words_per_heading,
			'list_count'            => $list_count,
			'has_intro_structure'   => $has_intro,
			'has_conclusion_signal' => $has_conclusion,
			'flesch_applicable'     => $lang === 'en' && $english_flesch !== null,
			'english_flesch_ease'   => $english_flesch,
		);

		return array(
			'summary' => $summary,
			'checks'  => $checks,
		);
	}

	private function build_sentence_check(
		float $avg_len,
		float $long_ratio,
		int $long_count,
		string $lang
	): SEOCheckResult {
		$ideal_max = $lang === 'id' ? 22.0 : 20.0;
		$warn_max  = $lang === 'id' ? 28.0 : 25.0;

		if ( $avg_len <= $ideal_max && $long_ratio <= 0.30 ) {
			return new SEOCheckResult(
				'readability_sentence_length',
				__( 'Sentence Length & Clarity', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'Average sentence length is %.1f words with %.0f%% long sentences.', 'archondigital-autoblog' ), $avg_len, $long_ratio * 100.0 ),
				'',
				array( 'avg_sentence_length' => $avg_len, 'long_sentence_ratio' => $long_ratio, 'long_sentence_count' => $long_count )
			);
		}

		if ( $avg_len <= $warn_max && $long_ratio <= 0.50 ) {
			return new SEOCheckResult(
				'readability_sentence_length',
				__( 'Sentence Length & Clarity', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				sprintf( __( 'Average sentence length is %.1f words (%d long sentence(s)).', 'archondigital-autoblog' ), $avg_len, $long_count ),
				__( 'Split multi-clause sentences into shorter statements so readers can scan quickly.', 'archondigital-autoblog' ),
				array( 'avg_sentence_length' => $avg_len, 'long_sentence_ratio' => $long_ratio, 'long_sentence_count' => $long_count )
			);
		}

		return new SEOCheckResult(
			'readability_sentence_length',
			__( 'Sentence Length & Clarity', 'archondigital-autoblog' ),
			SEOAnalyzer::CAT_READABILITY,
			SEOCheckResult::STATUS_FAIL,
			2.5,
			10.0,
			false,
			sprintf( __( 'Sentences are overly dense (avg %.1f words, %.0f%% long sentences).', 'archondigital-autoblog' ), $avg_len, $long_ratio * 100.0 ),
			__( 'Shorten complex sentences toward 14–20 words per sentence.', 'archondigital-autoblog' ),
			array( 'avg_sentence_length' => $avg_len, 'long_sentence_ratio' => $long_ratio, 'long_sentence_count' => $long_count )
		);
	}

	private function build_paragraph_check( int $paragraph_count, int $long_para_count, int $max_para_words ): SEOCheckResult {
		if ( $long_para_count === 0 && $paragraph_count >= 2 ) {
			return new SEOCheckResult(
				'readability_paragraph_structure',
				__( 'Paragraph Brevity & Pacing', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'All %d paragraph(s) stay concise (max %d words).', 'archondigital-autoblog' ), $paragraph_count, $max_para_words ),
				'',
				array( 'paragraph_count' => $paragraph_count, 'long_paragraph_count' => 0, 'max_paragraph_words' => $max_para_words )
			);
		}

		if ( $long_para_count <= 1 ) {
			return new SEOCheckResult(
				'readability_paragraph_structure',
				__( 'Paragraph Brevity & Pacing', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				sprintf( __( 'Found %d long paragraph (> 120 words) or single-block layout.', 'archondigital-autoblog' ), $long_para_count ),
				__( 'Break dense paragraphs into 2–4 sentence blocks to improve mobile readability.', 'archondigital-autoblog' ),
				array( 'paragraph_count' => $paragraph_count, 'long_paragraph_count' => $long_para_count, 'max_paragraph_words' => $max_para_words )
			);
		}

		return new SEOCheckResult(
			'readability_paragraph_structure',
			__( 'Paragraph Brevity & Pacing', 'archondigital-autoblog' ),
			SEOAnalyzer::CAT_READABILITY,
			SEOCheckResult::STATUS_FAIL,
			2.5,
			10.0,
			false,
			sprintf( __( 'Detected %d walls of text exceeding 120 words per paragraph.', 'archondigital-autoblog' ), $long_para_count ),
			__( 'Split long paragraphs into focused blocks under 100 words each.', 'archondigital-autoblog' ),
			array( 'paragraph_count' => $paragraph_count, 'long_paragraph_count' => $long_para_count, 'max_paragraph_words' => $max_para_words )
		);
	}

	private function build_scannability_check(
		int $word_count,
		int $heading_count,
		int $list_count,
		float $words_per_heading,
		bool $has_intro,
		bool $has_conclusion
	): SEOCheckResult {
		if ( $word_count < 30 ) {
			return new SEOCheckResult(
				'readability_scannability',
				__( 'Scannability & Structural Flow', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'Article too short (< 30 words) to evaluate structural scannability.', 'archondigital-autoblog' ),
				'',
				array( 'word_count' => $word_count )
			);
		}

		$signals = 0;
		if ( $has_intro ) {
			$signals++;
		}
		if ( $has_conclusion ) {
			$signals++;
		}
		if ( $heading_count > 0 && $words_per_heading <= 350.0 ) {
			$signals++;
		}
		if ( $list_count > 0 ) {
			$signals++;
		}

		if ( $signals >= 3 ) {
			return new SEOCheckResult(
				'readability_scannability',
				__( 'Scannability & Structural Flow', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'Strong scannability (%d heading(s), %d list(s), clear intro/closing signals).', 'archondigital-autoblog' ), $heading_count, $list_count ),
				'',
				array( 'heading_count' => $heading_count, 'list_count' => $list_count, 'has_intro' => $has_intro, 'has_conclusion' => $has_conclusion )
			);
		}

		if ( $signals >= 1 ) {
			return new SEOCheckResult(
				'readability_scannability',
				__( 'Scannability & Structural Flow', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				__( 'Article scannability can be improved with subheadings, bulleted lists, or a clear closing summary.', 'archondigital-autoblog' ),
				__( 'Use subheadings every 250–350 words and bulleted lists for multi-step points.', 'archondigital-autoblog' ),
				array( 'heading_count' => $heading_count, 'list_count' => $list_count, 'has_intro' => $has_intro, 'has_conclusion' => $has_conclusion )
			);
		}

		return new SEOCheckResult(
			'readability_scannability',
			__( 'Scannability & Structural Flow', 'archondigital-autoblog' ),
			SEOAnalyzer::CAT_READABILITY,
			SEOCheckResult::STATUS_FAIL,
			2.0,
			10.0,
			false,
			__( 'Plain continuous prose with no subheadings, lists, or clear structural framing.', 'archondigital-autoblog' ),
			__( 'Add H2/H3 subheadings, bulleted lists, and an introductory and concluding section.', 'archondigital-autoblog' ),
			array( 'heading_count' => $heading_count, 'list_count' => $list_count, 'has_intro' => $has_intro, 'has_conclusion' => $has_conclusion )
		);
	}

	private function build_english_flesch_check( string $lang, ?float $flesch, int $word_count ): SEOCheckResult {
		if ( $lang !== 'en' || $flesch === null ) {
			return new SEOCheckResult(
				'readability_english_ease',
				__( 'English Flesch Reading Ease', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				$lang === 'id'
					? __( 'English Flesch Reading Ease is not applied to Indonesian content; Indonesian structural metrics are used instead.', 'archondigital-autoblog' )
					: __( 'Minimum 20 English words required to compute Flesch Reading Ease.', 'archondigital-autoblog' ),
				'',
				array( 'language' => $lang, 'word_count' => $word_count )
			);
		}

		if ( $flesch >= 55.0 ) {
			return new SEOCheckResult(
				'readability_english_ease',
				__( 'English Flesch Reading Ease', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'English Flesch Reading Ease score is %.1f (accessible web reading level).', 'archondigital-autoblog' ), $flesch ),
				'',
				array( 'flesch_score' => $flesch )
			);
		}

		if ( $flesch >= 35.0 ) {
			return new SEOCheckResult(
				'readability_english_ease',
				__( 'English Flesch Reading Ease', 'archondigital-autoblog' ),
				SEOAnalyzer::CAT_READABILITY,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				sprintf( __( 'English Flesch Reading Ease score is %.1f (moderately difficult).', 'archondigital-autoblog' ), $flesch ),
				__( 'Prefer simpler phrasing and shorter words where technical precision permits.', 'archondigital-autoblog' ),
				array( 'flesch_score' => $flesch )
			);
		}

		return new SEOCheckResult(
			'readability_english_ease',
			__( 'English Flesch Reading Ease', 'archondigital-autoblog' ),
			SEOAnalyzer::CAT_READABILITY,
			SEOCheckResult::STATUS_FAIL,
			3.0,
			10.0,
			false,
			sprintf( __( 'English Flesch Reading Ease score is %.1f (very complex prose).', 'archondigital-autoblog' ), $flesch ),
			__( 'Simplify overly academic sentence structures and shorten multi-syllable phrasing.', 'archondigital-autoblog' ),
			array( 'flesch_score' => $flesch )
		);
	}

	/**
	 * @return string[]
	 */
	private function split_sentences( string $plain_text ): array {
		if ( trim( $plain_text ) === '' ) {
			return array();
		}
		$parts = preg_split( '/(?<=[.!?])\s+/u', trim( $plain_text ) );
		if ( ! is_array( $parts ) ) {
			return array();
		}
		$out = array();
		foreach ( $parts as $p ) {
			$clean = trim( (string) $p );
			if ( $clean !== '' && count( SEOAnalyzer::split_words( $clean ) ) > 0 ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * @return string[]
	 */
	private function extract_paragraphs( string $html, string $plain_text ): array {
		$paragraphs = array();
		if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $html, $matches ) && ! empty( $matches[1] ) ) {
			foreach ( $matches[1] as $raw ) {
				$clean = SEOAnalyzer::extract_plain_text( (string) $raw );
				if ( $clean !== '' ) {
					$paragraphs[] = $clean;
				}
			}
		}

		if ( empty( $paragraphs ) && $plain_text !== '' ) {
			$chunks = preg_split( '/\R{2,}/u', trim( str_replace( array( '</p>', '<br>', '<br/>', '<br />' ), "\n\n", $html ) ) );
			if ( is_array( $chunks ) ) {
				foreach ( $chunks as $chunk ) {
					$clean = SEOAnalyzer::extract_plain_text( (string) $chunk );
					if ( $clean !== '' ) {
						$paragraphs[] = $clean;
					}
				}
			}
		}

		if ( empty( $paragraphs ) && $plain_text !== '' ) {
			$paragraphs[] = $plain_text;
		}

		return $paragraphs;
	}

	/**
	 * @param string[] $paragraphs
	 */
	private function detect_conclusion( string $html, array $paragraphs, string $lang ): bool {
		$cues = $lang === 'id' ? self::ID_CONCLUSION_CUES : self::EN_CONCLUSION_CUES;
		$tail = '';

		if ( preg_match_all( '/<h[2-6]\b[^>]*>(.*?)<\/h[2-6]>/is', $html, $hm ) && ! empty( $hm[1] ) ) {
			$last_h = SEOAnalyzer::extract_plain_text( (string) end( $hm[1] ) );
			$tail  .= ' ' . $last_h;
		}
		if ( ! empty( $paragraphs ) ) {
			$tail .= ' ' . (string) end( $paragraphs );
		}

		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tail, 'UTF-8' ) : strtolower( $tail );
		foreach ( $cues as $cue ) {
			if ( strpos( $lower, $cue ) !== false ) {
				return true;
			}
		}
		return count( $paragraphs ) >= 3;
	}

	/**
	 * @param string[] $words
	 */
	private function compute_english_flesch( array $words, int $word_count, int $sentence_count ): float {
		$syllables = 0;
		foreach ( $words as $word ) {
			$syllables += $this->count_english_syllables( $word );
		}
		$score = 206.835
			- ( 1.015 * ( $word_count / max( 1, $sentence_count ) ) )
			- ( 84.6 * ( $syllables / max( 1, $word_count ) ) );
		return round( max( 0.0, min( 100.0, $score ) ), 1 );
	}

	private function count_english_syllables( string $word ): int {
		$clean = strtolower( (string) preg_replace( '/[^a-z]/i', '', $word ) );
		if ( strlen( $clean ) <= 3 ) {
			return 1;
		}
		$clean = (string) preg_replace( '/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $clean );
		$clean = (string) preg_replace( '/^y/', '', $clean );
		preg_match_all( '/[aeiouy]{1,2}/', $clean, $m );
		$count = isset( $m[0] ) && is_array( $m[0] ) ? count( $m[0] ) : 0;
		return max( 1, $count );
	}
}
