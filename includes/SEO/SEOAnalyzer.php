<?php
/**
 * Deterministic On-Page SEO Analyzer (0 external HTTP requests).
 *
 * Evaluates 12 on-page, structural, completeness, and linking signals cleanly:
 * - Never marks missing or unavailable inputs as "pass".
 * - Never rewards keyword stuffing (high density triggers warning/fail).
 * - Never requires exact keyword repetition in every heading.
 * - Keeps Drafts and Published posts equally inspectable without altering data.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class SEOAnalyzer {

	public const CAT_ON_PAGE_SEO          = 'on_page_seo';
	public const CAT_CONTENT_STRUCTURE    = 'content_structure';
	public const CAT_READABILITY          = 'readability';
	public const CAT_CONTENT_COMPLETENESS = 'content_completeness';
	public const CAT_INTERNAL_LINKING     = 'internal_linking';

	/**
	 * Run the 12 deterministic on-page & link checks against a normalized post snapshot.
	 *
	 * @param array{
	 *   post_id:int,
	 *   post_title:string,
	 *   post_content:string,
	 *   post_excerpt?:string,
	 *   post_name?:string,
	 *   post_status?:string,
	 *   post_type?:string,
	 *   seo_title?:string,
	 *   seo_description?:string,
	 *   target_keyword?:string,
	 *   site_host?:string,
	 *   permalink?:string
	 * } $context
	 * @return SEOCheckResult[]
	 */
	public function analyze( array $context ): array {
		$post_title   = trim( (string) ( $context['post_title'] ?? '' ) );
		$content_html = (string) ( $context['post_content'] ?? '' );
		$excerpt      = trim( (string) ( $context['post_excerpt'] ?? '' ) );
		$slug         = trim( (string) ( $context['post_name'] ?? '' ) );
		$post_status  = strtolower( trim( (string) ( $context['post_status'] ?? 'draft' ) ) );
		$seo_title    = trim( (string) ( $context['seo_title'] ?? '' ) );
		$seo_desc     = trim( (string) ( $context['seo_description'] ?? '' ) );
		$keyword      = trim( (string) ( $context['target_keyword'] ?? '' ) );
		$site_host    = self::normalize_host( (string) ( $context['site_host'] ?? self::detect_site_host() ) );
		$permalink    = trim( (string) ( $context['permalink'] ?? '' ) );

		$plain_text   = self::extract_plain_text( $content_html );
		$words        = self::split_words( $plain_text );
		$word_count   = count( $words );

		$checks   = array();
		$checks[] = $this->check_seo_title( $seo_title, $post_title );
		$checks[] = $this->check_meta_description( $seo_desc, $excerpt );
		$checks[] = $this->check_primary_keyword( $keyword, $plain_text, $word_count );
		$checks[] = $this->check_h1_structure( $content_html, $post_title );
		$checks[] = $this->check_heading_hierarchy( $content_html, $word_count );
		$checks[] = $this->check_keyword_in_title( $keyword, $seo_title, $post_title );
		$checks[] = $this->check_keyword_in_intro( $keyword, $words );
		$checks[] = $this->check_url_slug( $slug, $post_title, $post_status, $keyword, $permalink );
		$checks[] = $this->check_image_alt_attributes( $content_html );
		$checks[] = $this->check_content_length( $word_count, $keyword, $plain_text );

		$link_stats = $this->extract_link_stats( $content_html, $site_host );
		$checks[]   = $this->check_internal_links( $link_stats );
		$checks[]   = $this->check_external_links( $link_stats );

		return $checks;
	}

	private function check_seo_title( string $seo_title, string $post_title ): SEOCheckResult {
		$effective = $seo_title !== '' ? $seo_title : $post_title;
		$has_meta  = $seo_title !== '';

		if ( $effective === '' ) {
			return new SEOCheckResult(
				'seo_title',
				__( 'SEO Title Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				15.0,
				true,
				__( 'Both SEO title and post title are empty.', 'archondigital-autoblog' ),
				__( 'Set a clear post title and concise SEO title between 30 and 60 characters.', 'archondigital-autoblog' ),
				array( 'length' => 0, 'source' => 'missing' )
			);
		}

		$len    = self::utf8_len( $effective );
		$source = $has_meta ? 'seo_meta' : 'post_title_fallback';

		if ( ! $has_meta ) {
			$score = ( $len >= 30 && $len <= 60 ) ? 10.0 : 7.0;
			return new SEOCheckResult(
				'seo_title',
				__( 'SEO Title Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				$score,
				15.0,
				false,
				sprintf(
					/* translators: %d: post title length */
					__( 'No explicit SEO title metadata found; using WordPress post title (%d characters).', 'archondigital-autoblog' ),
					$len
				),
				__( 'Set an explicit SEO title (30–60 characters) or sync with your SEO plugin metadata.', 'archondigital-autoblog' ),
				array( 'length' => $len, 'source' => $source )
			);
		}

		if ( $len >= 30 && $len <= 60 ) {
			return new SEOCheckResult(
				'seo_title',
				__( 'SEO Title Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_PASS,
				15.0,
				15.0,
				false,
				sprintf( __( 'SEO title length is optimal (%d characters).', 'archondigital-autoblog' ), $len ),
				'',
				array( 'length' => $len, 'source' => $source )
			);
		}

		if ( $len >= 15 && $len <= 70 ) {
			return new SEOCheckResult(
				'seo_title',
				__( 'SEO Title Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				10.0,
				15.0,
				false,
				sprintf( __( 'SEO title length is %d characters (recommended 30–60 characters).', 'archondigital-autoblog' ), $len ),
				__( 'Adjust the SEO title toward 30–60 characters to avoid search snippet truncation.', 'archondigital-autoblog' ),
				array( 'length' => $len, 'source' => $source )
			);
		}

		return new SEOCheckResult(
			'seo_title',
			__( 'SEO Title Presence & Length', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_FAIL,
			4.0,
			15.0,
			false,
			sprintf( __( 'SEO title length (%d characters) is outside recommended search display limits.', 'archondigital-autoblog' ), $len ),
			__( 'Rewrite the SEO title to fall cleanly within 30–60 characters.', 'archondigital-autoblog' ),
			array( 'length' => $len, 'source' => $source )
		);
	}

	private function check_meta_description( string $seo_desc, string $excerpt ): SEOCheckResult {
		if ( $seo_desc === '' && $excerpt === '' ) {
			return new SEOCheckResult(
				'meta_description',
				__( 'Meta Description Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				15.0,
				true,
				__( 'Meta description is missing and no post excerpt fallback exists.', 'archondigital-autoblog' ),
				__( 'Add a compelling meta description between 110 and 160 characters summarizing the page value.', 'archondigital-autoblog' ),
				array( 'length' => 0, 'source' => 'missing' )
			);
		}

		if ( $seo_desc === '' ) {
			$ex_len = self::utf8_len( $excerpt );
			return new SEOCheckResult(
				'meta_description',
				__( 'Meta Description Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				7.5,
				15.0,
				false,
				sprintf( __( 'Dedicated meta description metadata is empty (excerpt has %d characters).', 'archondigital-autoblog' ), $ex_len ),
				__( 'Populate a dedicated SEO meta description (110–160 characters).', 'archondigital-autoblog' ),
				array( 'length' => $ex_len, 'source' => 'excerpt_only' )
			);
		}

		$len = self::utf8_len( $seo_desc );
		if ( $len >= 110 && $len <= 160 ) {
			return new SEOCheckResult(
				'meta_description',
				__( 'Meta Description Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_PASS,
				15.0,
				15.0,
				false,
				sprintf( __( 'Meta description length is optimal (%d characters).', 'archondigital-autoblog' ), $len ),
				'',
				array( 'length' => $len, 'source' => 'seo_meta' )
			);
		}

		if ( $len >= 70 && $len <= 175 ) {
			return new SEOCheckResult(
				'meta_description',
				__( 'Meta Description Presence & Length', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				10.0,
				15.0,
				false,
				sprintf( __( 'Meta description is %d characters (recommended 110–160 characters).', 'archondigital-autoblog' ), $len ),
				__( 'Refine meta description length to 110–160 characters.', 'archondigital-autoblog' ),
				array( 'length' => $len, 'source' => 'seo_meta' )
			);
		}

		return new SEOCheckResult(
			'meta_description',
			__( 'Meta Description Presence & Length', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_FAIL,
			4.0,
			15.0,
			false,
			sprintf( __( 'Meta description (%d characters) is too short or exceeds display limits.', 'archondigital-autoblog' ), $len ),
			__( 'Rewrite the meta description cleanly to 110–160 characters.', 'archondigital-autoblog' ),
			array( 'length' => $len, 'source' => 'seo_meta' )
		);
	}

	private function check_primary_keyword( string $keyword, string $plain_text, int $word_count ): SEOCheckResult {
		if ( $keyword === '' ) {
			return new SEOCheckResult(
				'primary_keyword',
				__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				15.0,
				false,
				__( 'No target keyword was supplied or saved on this post.', 'archondigital-autoblog' ),
				__( 'Provide a primary target keyword to evaluate keyword relevance.', 'archondigital-autoblog' ),
				array( 'keyword' => '' )
			);
		}

		if ( $word_count === 0 ) {
			return new SEOCheckResult(
				'primary_keyword',
				__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				15.0,
				false,
				__( 'Content is empty so primary keyword coverage cannot be verified.', 'archondigital-autoblog' ),
				__( 'Add article content that addresses the target topic naturally.', 'archondigital-autoblog' ),
				array( 'keyword' => $keyword, 'occurrences' => 0 )
			);
		}

		$stats = self::keyword_density_stats( $keyword, $plain_text, $word_count );
		$occ   = $stats['occurrences'];
		$dens  = $stats['density_pct'];

		if ( $occ === 0 ) {
			return new SEOCheckResult(
				'primary_keyword',
				__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				2.0,
				15.0,
				false,
				sprintf( __( 'Target keyword "%s" does not appear naturally in the body text.', 'archondigital-autoblog' ), $keyword ),
				__( 'Weave the focus keyword naturally into key explanatory paragraphs without forcing exact repetition.', 'archondigital-autoblog' ),
				$stats
			);
		}

		if ( $dens > 3.5 ) {
			return new SEOCheckResult(
				'primary_keyword',
				__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				3.0,
				15.0,
				false,
				sprintf( __( 'Potential keyword stuffing detected (%1$d occurrences, %2$.2f%% density).', 'archondigital-autoblog' ), $occ, $dens ),
				__( 'Reduce repetitive exact keyword usage and rely on natural synonyms and clear explanations.', 'archondigital-autoblog' ),
				$stats
			);
		}

		if ( $dens > 2.5 || $dens < 0.25 ) {
			return new SEOCheckResult(
				'primary_keyword',
				__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				10.5,
				15.0,
				false,
				sprintf( __( 'Keyword density is %.2f%% (%d occurrences); natural range is typically 0.3%%–2.5%%.', 'archondigital-autoblog' ), $dens, $occ ),
				__( 'Balance keyword mentions naturally across the article.', 'archondigital-autoblog' ),
				$stats
			);
		}

		return new SEOCheckResult(
			'primary_keyword',
			__( 'Primary Focus Keyword Coverage', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_PASS,
			15.0,
			15.0,
			false,
			sprintf( __( 'Primary keyword appears naturally (%1$d times, %2$.2f%% density).', 'archondigital-autoblog' ), $occ, $dens ),
			'',
			$stats
		);
	}

	private function check_h1_structure( string $content_html, string $post_title ): SEOCheckResult {
		$h1_count = preg_match_all( '/<h1\b[^>]*>.*?<\/h1>/is', $content_html );
		$h1_count = is_int( $h1_count ) ? $h1_count : 0;

		if ( $post_title === '' && $h1_count === 0 ) {
			return new SEOCheckResult(
				'h1_structure',
				__( 'H1 Heading Uniqueness', 'archondigital-autoblog' ),
				self::CAT_CONTENT_STRUCTURE,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				10.0,
				true,
				__( 'Post title is missing and no H1 heading exists in the content.', 'archondigital-autoblog' ),
				__( 'Provide a single clear post title (rendered as the page H1 by WordPress).', 'archondigital-autoblog' ),
				array( 'body_h1_count' => $h1_count, 'has_post_title' => false )
			);
		}

		if ( $h1_count >= 2 || ( $post_title !== '' && $h1_count >= 1 ) ) {
			$is_multi = $h1_count >= 2;
			return new SEOCheckResult(
				'h1_structure',
				__( 'H1 Heading Uniqueness', 'archondigital-autoblog' ),
				self::CAT_CONTENT_STRUCTURE,
				$is_multi ? SEOCheckResult::STATUS_FAIL : SEOCheckResult::STATUS_WARNING,
				$is_multi ? 2.0 : 6.0,
				10.0,
				$is_multi,
				sprintf(
					__( 'Detected %d inline <h1> tag(s) inside body content alongside the WordPress post title.', 'archondigital-autoblog' ),
					$h1_count
				),
				__( 'Keep the post title as the single page H1 and demote body headings to <h2>/<h3>.', 'archondigital-autoblog' ),
				array( 'body_h1_count' => $h1_count, 'has_post_title' => ( $post_title !== '' ) )
			);
		}

		return new SEOCheckResult(
			'h1_structure',
			__( 'H1 Heading Uniqueness', 'archondigital-autoblog' ),
			self::CAT_CONTENT_STRUCTURE,
			SEOCheckResult::STATUS_PASS,
			10.0,
			10.0,
			false,
			__( 'Clean single-H1 document structure (post title serves as H1; zero competing inline H1s).', 'archondigital-autoblog' ),
			'',
			array( 'body_h1_count' => 0, 'has_post_title' => true )
		);
	}

	private function check_heading_hierarchy( string $content_html, int $word_count ): SEOCheckResult {
		preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $content_html, $matches );
		$levels = isset( $matches[1] ) && is_array( $matches[1] ) ? array_map( 'intval', $matches[1] ) : array();

		$h2_plus = array_values(
			array_filter(
				$levels,
				static function ( int $lvl ): bool {
					return $lvl >= 2;
				}
			)
		);

		$skips = 0;
		$prev  = 2;
		foreach ( $h2_plus as $lvl ) {
			if ( $lvl > $prev + 1 ) {
				$skips++;
			}
			$prev = $lvl;
		}

		$h2_count = count(
			array_filter(
				$levels,
				static function ( int $lvl ): bool {
					return $lvl === 2;
				}
			)
		);

		if ( $word_count >= 300 && $h2_count === 0 ) {
			return new SEOCheckResult(
				'heading_hierarchy',
				__( 'Heading Hierarchy (H2/H3)', 'archondigital-autoblog' ),
				self::CAT_CONTENT_STRUCTURE,
				SEOCheckResult::STATUS_FAIL,
				2.0,
				15.0,
				false,
				__( 'Long article has no <h2> section headings to organize content.', 'archondigital-autoblog' ),
				__( 'Divide major topics using descriptive <h2> headings and nested <h3> subheadings.', 'archondigital-autoblog' ),
				array( 'total_headings' => count( $h2_plus ), 'h2_count' => $h2_count, 'level_skips' => $skips )
			);
		}

		if ( count( $h2_plus ) === 0 || $skips > 0 ) {
			$reason = count( $h2_plus ) === 0
				? __( 'No <h2>/<h3> subheadings found in the article body.', 'archondigital-autoblog' )
				: sprintf( __( 'Detected %d heading level jump(s) (e.g., H2 directly to H4).', 'archondigital-autoblog' ), $skips );
			return new SEOCheckResult(
				'heading_hierarchy',
				__( 'Heading Hierarchy (H2/H3)', 'archondigital-autoblog' ),
				self::CAT_CONTENT_STRUCTURE,
				SEOCheckResult::STATUS_WARNING,
				9.0,
				15.0,
				false,
				$reason,
				__( 'Maintain sequential heading nesting (H2 → H3 → H4) without skipping heading levels.', 'archondigital-autoblog' ),
				array( 'total_headings' => count( $h2_plus ), 'h2_count' => $h2_count, 'level_skips' => $skips )
			);
		}

		return new SEOCheckResult(
			'heading_hierarchy',
			__( 'Heading Hierarchy (H2/H3)', 'archondigital-autoblog' ),
			self::CAT_CONTENT_STRUCTURE,
			SEOCheckResult::STATUS_PASS,
			15.0,
			15.0,
			false,
			sprintf( __( 'Well-structured heading hierarchy (%d H2 section(s), 0 skipped levels).', 'archondigital-autoblog' ), $h2_count ),
			'',
			array( 'total_headings' => count( $h2_plus ), 'h2_count' => $h2_count, 'level_skips' => 0 )
		);
	}

	private function check_keyword_in_title( string $keyword, string $seo_title, string $post_title ): SEOCheckResult {
		if ( $keyword === '' ) {
			return new SEOCheckResult(
				'keyword_in_title',
				__( 'Keyword in Title', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'Skipped because no target keyword was set.', 'archondigital-autoblog' ),
				'',
				array()
			);
		}

		$target = $seo_title !== '' ? $seo_title : $post_title;
		if ( $target === '' ) {
			return new SEOCheckResult(
				'keyword_in_title',
				__( 'Keyword in Title', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				10.0,
				false,
				__( 'Title is missing.', 'archondigital-autoblog' ),
				__( 'Write a descriptive title containing the primary keyword.', 'archondigital-autoblog' ),
				array()
			);
		}

		$match = self::phrase_or_term_match( $keyword, $target );
		if ( $match === 'exact' ) {
			return new SEOCheckResult(
				'keyword_in_title',
				__( 'Keyword in Title', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				__( 'Target keyword appears naturally in the title.', 'archondigital-autoblog' ),
				'',
				array( 'match' => 'exact' )
			);
		}

		if ( $match === 'partial' ) {
			return new SEOCheckResult(
				'keyword_in_title',
				__( 'Keyword in Title', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				__( 'Most target keyword terms appear in the title in varied order.', 'archondigital-autoblog' ),
				__( 'Consider aligning the core keyword phrase naturally near the start of the title.', 'archondigital-autoblog' ),
				array( 'match' => 'partial' )
			);
		}

		return new SEOCheckResult(
			'keyword_in_title',
			__( 'Keyword in Title', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_FAIL,
			2.0,
			10.0,
			false,
			__( 'Target keyword is absent from the title.', 'archondigital-autoblog' ),
			__( 'Include the focus topic naturally in the post or SEO title.', 'archondigital-autoblog' ),
			array( 'match' => 'none' )
		);
	}

	/**
	 * @param string[] $words
	 */
	private function check_keyword_in_intro( string $keyword, array $words ): SEOCheckResult {
		if ( $keyword === '' || count( $words ) < 10 ) {
			return new SEOCheckResult(
				'keyword_in_intro',
				__( 'Keyword in Introduction', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'Skipped because target keyword is unset or body is shorter than 10 words.', 'archondigital-autoblog' ),
				'',
				array()
			);
		}

		$intro = implode( ' ', array_slice( $words, 0, 150 ) );
		$match = self::phrase_or_term_match( $keyword, $intro );

		if ( $match === 'exact' ) {
			return new SEOCheckResult(
				'keyword_in_intro',
				__( 'Keyword in Introduction', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				__( 'Primary keyword is introduced naturally within the opening 150 words.', 'archondigital-autoblog' ),
				'',
				array( 'match' => 'exact' )
			);
		}

		if ( $match === 'partial' ) {
			return new SEOCheckResult(
				'keyword_in_intro',
				__( 'Keyword in Introduction', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				6.5,
				10.0,
				false,
				__( 'Core terms of the target keyword appear in the opening 150 words.', 'archondigital-autoblog' ),
				__( 'Introduce the focus topic clearly in the opening paragraph.', 'archondigital-autoblog' ),
				array( 'match' => 'partial' )
			);
		}

		return new SEOCheckResult(
			'keyword_in_intro',
			__( 'Keyword in Introduction', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_FAIL,
			2.0,
			10.0,
			false,
			__( 'Target keyword does not appear in the opening 150 words.', 'archondigital-autoblog' ),
			__( 'Clarify the topic with your focus keyword in the first one or two paragraphs.', 'archondigital-autoblog' ),
			array( 'match' => 'none' )
		);
	}

	private function check_url_slug(
		string $slug,
		string $post_title,
		string $post_status,
		string $keyword,
		string $permalink
	): SEOCheckResult {
		$effective_slug = $slug;
		$slug_source    = 'post_name';

		if ( $effective_slug === '' && $permalink !== '' ) {
			$path = (string) wp_parse_url( $permalink, PHP_URL_PATH );
			$path = trim( $path, '/' );
			if ( $path !== '' ) {
				$parts          = explode( '/', $path );
				$effective_slug = trim( (string) end( $parts ) );
				$slug_source    = 'permalink';
			}
		}

		if ( $effective_slug === '' && $post_status === 'draft' && $post_title !== '' ) {
			$effective_slug = function_exists( 'sanitize_title' )
				? sanitize_title( $post_title )
				: strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9-]+/', '-', $post_title ), '-' ) );
			$slug_source    = 'draft_title_preview';
		}

		if ( $effective_slug === '' ) {
			return new SEOCheckResult(
				'url_slug',
				__( 'URL / Slug Quality', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				10.0,
				false,
				__( 'Post slug is empty.', 'archondigital-autoblog' ),
				__( 'Assign a short, readable hyphenated URL slug.', 'archondigital-autoblog' ),
				array( 'slug' => '', 'source' => 'missing' )
			);
		}

		$is_junk   = preg_match( '/^(?:untitled|auto-draft|hello-world|\d+)$/i', $effective_slug ) === 1;
		$len       = strlen( $effective_slug );
		$segments  = array_filter( explode( '-', $effective_slug ) );
		$kw_match  = $keyword === '' ? 'na' : self::phrase_or_term_match( $keyword, str_replace( '-', ' ', $effective_slug ) );

		if ( $is_junk || $len > 90 || count( $segments ) > 10 ) {
			return new SEOCheckResult(
				'url_slug',
				__( 'URL / Slug Quality', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_FAIL,
				3.0,
				10.0,
				false,
				sprintf( __( 'Slug "%s" is overly long, numeric-only, or generic.', 'archondigital-autoblog' ), $effective_slug ),
				__( 'Use a concise, human-readable slug under 75 characters focusing on core topic terms.', 'archondigital-autoblog' ),
				array( 'slug' => $effective_slug, 'length' => $len, 'source' => $slug_source )
			);
		}

		if ( $len > 75 || ( $keyword !== '' && $kw_match === 'none' ) ) {
			return new SEOCheckResult(
				'url_slug',
				__( 'URL / Slug Quality', 'archondigital-autoblog' ),
				self::CAT_ON_PAGE_SEO,
				SEOCheckResult::STATUS_WARNING,
				7.0,
				10.0,
				false,
				sprintf( __( 'Slug "%s" could be shortened or better aligned with the focus topic.', 'archondigital-autoblog' ), $effective_slug ),
				__( 'Keep the slug concise (3–6 words) and reflect the main topic.', 'archondigital-autoblog' ),
				array( 'slug' => $effective_slug, 'length' => $len, 'source' => $slug_source )
			);
		}

		return new SEOCheckResult(
			'url_slug',
			__( 'URL / Slug Quality', 'archondigital-autoblog' ),
			self::CAT_ON_PAGE_SEO,
			SEOCheckResult::STATUS_PASS,
			10.0,
			10.0,
			false,
			sprintf( __( 'URL slug "%s" is clean and concise (%d chars).', 'archondigital-autoblog' ), $effective_slug, $len ),
			'',
			array( 'slug' => $effective_slug, 'length' => $len, 'source' => $slug_source )
		);
	}

	private function check_image_alt_attributes( string $content_html ): SEOCheckResult {
		preg_match_all( '/<img\b[^>]*>/is', $content_html, $img_matches );
		$imgs = isset( $img_matches[0] ) && is_array( $img_matches[0] ) ? $img_matches[0] : array();

		if ( empty( $imgs ) ) {
			return new SEOCheckResult(
				'image_alt_attributes',
				__( 'Image Alt Attributes', 'archondigital-autoblog' ),
				self::CAT_CONTENT_COMPLETENESS,
				SEOCheckResult::STATUS_NOT_APPLICABLE,
				0.0,
				10.0,
				false,
				__( 'No <img> elements detected in content; image alt attribute check is not applicable.', 'archondigital-autoblog' ),
				'',
				array( 'image_count' => 0 )
			);
		}

		$missing_alt = 0;
		foreach ( $imgs as $img_tag ) {
			if ( ! preg_match( '/\balt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $img_tag, $alt_m ) ) {
				$missing_alt++;
				continue;
			}
			$alt_val = trim( (string) ( $alt_m[1] !== '' ? $alt_m[1] : ( $alt_m[2] ?? '' ) ) );
			if ( $alt_val === '' ) {
				$missing_alt++;
			}
		}

		$total = count( $imgs );
		if ( $missing_alt === 0 ) {
			return new SEOCheckResult(
				'image_alt_attributes',
				__( 'Image Alt Attributes', 'archondigital-autoblog' ),
				self::CAT_CONTENT_COMPLETENESS,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'All %d image(s) include descriptive alt attributes.', 'archondigital-autoblog' ), $total ),
				'',
				array( 'image_count' => $total, 'missing_alt_count' => 0 )
			);
		}

		if ( $missing_alt < $total ) {
			return new SEOCheckResult(
				'image_alt_attributes',
				__( 'Image Alt Attributes', 'archondigital-autoblog' ),
				self::CAT_CONTENT_COMPLETENESS,
				SEOCheckResult::STATUS_WARNING,
				5.0,
				10.0,
				false,
				sprintf( __( '%1$d of %2$d image(s) are missing non-empty alt text.', 'archondigital-autoblog' ), $missing_alt, $total ),
				__( 'Add descriptive alt attributes to the remaining images for accessibility and image SEO.', 'archondigital-autoblog' ),
				array( 'image_count' => $total, 'missing_alt_count' => $missing_alt )
			);
		}

		return new SEOCheckResult(
			'image_alt_attributes',
			__( 'Image Alt Attributes', 'archondigital-autoblog' ),
			self::CAT_CONTENT_COMPLETENESS,
			SEOCheckResult::STATUS_FAIL,
			0.0,
			10.0,
			false,
			sprintf( __( 'All %d image(s) are missing descriptive alt attributes.', 'archondigital-autoblog' ), $total ),
			__( 'Add descriptive alt text explaining what each image depicts.', 'archondigital-autoblog' ),
			array( 'image_count' => $total, 'missing_alt_count' => $missing_alt )
		);
	}

	private function check_content_length( int $word_count, string $keyword, string $plain_text ): SEOCheckResult {
		if ( $word_count < 100 ) {
			return new SEOCheckResult(
				'content_length',
				__( 'Content Length & Depth', 'archondigital-autoblog' ),
				self::CAT_CONTENT_COMPLETENESS,
				SEOCheckResult::STATUS_FAIL,
				0.0,
				15.0,
				true,
				sprintf( __( 'Article body has only %d word(s) (minimum recommended: 300 words).', 'archondigital-autoblog' ), $word_count ),
				__( 'Expand the article with thorough explanations, concrete examples, and actionable steps.', 'archondigital-autoblog' ),
				array( 'word_count' => $word_count )
			);
		}

		if ( $keyword !== '' ) {
			$kw_stats = self::keyword_density_stats( $keyword, $plain_text, $word_count );
			if ( $kw_stats['density_pct'] > 3.5 ) {
				return new SEOCheckResult(
					'content_length',
					__( 'Content Length & Depth', 'archondigital-autoblog' ),
					self::CAT_CONTENT_COMPLETENESS,
					SEOCheckResult::STATUS_FAIL,
					4.0,
					15.0,
					false,
					sprintf( __( 'Word count is %1$d words, but excessive keyword repetition (%.2f%%) degrades quality.', 'archondigital-autoblog' ), $word_count, $kw_stats['density_pct'] ),
					__( 'Replace repetitive keyword mentions with substantive information and varied phrasing.', 'archondigital-autoblog' ),
					array( 'word_count' => $word_count, 'density_pct' => $kw_stats['density_pct'] )
				);
			}
		}

		if ( $word_count < 300 ) {
			return new SEOCheckResult(
				'content_length',
				__( 'Content Length & Depth', 'archondigital-autoblog' ),
				self::CAT_CONTENT_COMPLETENESS,
				SEOCheckResult::STATUS_WARNING,
				8.0,
				15.0,
				false,
				sprintf( __( 'Content has %d words; 300+ words is recommended for comprehensive topic coverage.', 'archondigital-autoblog' ), $word_count ),
				__( 'Add supporting details or sub-sections to deepen topic coverage.', 'archondigital-autoblog' ),
				array( 'word_count' => $word_count )
			);
		}

		return new SEOCheckResult(
			'content_length',
			__( 'Content Length & Depth', 'archondigital-autoblog' ),
			self::CAT_CONTENT_COMPLETENESS,
			SEOCheckResult::STATUS_PASS,
			15.0,
			15.0,
			false,
			sprintf( __( 'Substantive content length (%d words).', 'archondigital-autoblog' ), $word_count ),
			'',
			array( 'word_count' => $word_count )
		);
	}

	/**
	 * @param array{internal:int,external:int} $link_stats
	 */
	private function check_internal_links( array $link_stats ): SEOCheckResult {
		$count = (int) ( $link_stats['internal'] ?? 0 );
		if ( $count >= 2 ) {
			return new SEOCheckResult(
				'internal_links',
				__( 'Internal Links Present', 'archondigital-autoblog' ),
				self::CAT_INTERNAL_LINKING,
				SEOCheckResult::STATUS_PASS,
				15.0,
				15.0,
				false,
				sprintf( __( 'Found %d internal link(s) to site pages.', 'archondigital-autoblog' ), $count ),
				'',
				array( 'internal_link_count' => $count )
			);
		}

		if ( $count === 1 ) {
			return new SEOCheckResult(
				'internal_links',
				__( 'Internal Links Present', 'archondigital-autoblog' ),
				self::CAT_INTERNAL_LINKING,
				SEOCheckResult::STATUS_WARNING,
				9.0,
				15.0,
				false,
				__( 'Found only 1 internal link in the article.', 'archondigital-autoblog' ),
				__( 'Add 1–2 more contextual internal links to related published articles.', 'archondigital-autoblog' ),
				array( 'internal_link_count' => $count )
			);
		}

		return new SEOCheckResult(
			'internal_links',
			__( 'Internal Links Present', 'archondigital-autoblog' ),
			self::CAT_INTERNAL_LINKING,
			SEOCheckResult::STATUS_FAIL,
			0.0,
			15.0,
			false,
			__( 'No internal links detected in the article content.', 'archondigital-autoblog' ),
			__( 'Link naturally to related published articles on your site using descriptive anchor text.', 'archondigital-autoblog' ),
			array( 'internal_link_count' => 0 )
		);
	}

	/**
	 * @param array{internal:int,external:int} $link_stats
	 */
	private function check_external_links( array $link_stats ): SEOCheckResult {
		$count = (int) ( $link_stats['external'] ?? 0 );
		if ( $count >= 1 ) {
			return new SEOCheckResult(
				'external_links',
				__( 'External Reference Links', 'archondigital-autoblog' ),
				self::CAT_INTERNAL_LINKING,
				SEOCheckResult::STATUS_PASS,
				10.0,
				10.0,
				false,
				sprintf( __( 'Found %d outbound external link(s).', 'archondigital-autoblog' ), $count ),
				'',
				array( 'external_link_count' => $count )
			);
		}

		return new SEOCheckResult(
			'external_links',
			__( 'External Reference Links', 'archondigital-autoblog' ),
			self::CAT_INTERNAL_LINKING,
			SEOCheckResult::STATUS_WARNING,
			5.0,
			10.0,
			false,
			__( 'No outbound reference links detected.', 'archondigital-autoblog' ),
			__( 'Where helpful, cite authoritative external references to support key claims.', 'archondigital-autoblog' ),
			array( 'external_link_count' => 0 )
		);
	}

	/**
	 * Extract clean plain text from HTML / Gutenberg comments without scripts/styles.
	 */
	public static function extract_plain_text( string $html ): string {
		$stripped = (string) preg_replace( '/<!--.*?-->/s', ' ', $html );
		$stripped = (string) preg_replace( '/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', ' ', $stripped );
		$stripped = function_exists( 'wp_strip_all_tags' )
			? wp_strip_all_tags( $stripped, true )
			: strip_tags( $stripped );
		$stripped = html_entity_decode( $stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$stripped = (string) preg_replace( '/\s+/u', ' ', trim( $stripped ) );
		return $stripped;
	}

	/**
	 * @return string[]
	 */
	public static function split_words( string $plain_text ): array {
		if ( trim( $plain_text ) === '' ) {
			return array();
		}
		preg_match_all( '/[\p{L}\p{N}]+(?:[\'\-][\p{L}\p{N}]+)*/u', $plain_text, $matches );
		return isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : array();
	}

	/**
	 * @return array{occurrences:int,density_pct:float,keyword_words:int}
	 */
	public static function keyword_density_stats( string $keyword, string $plain_text, int $word_count ): array {
		$clean_kw   = trim( $keyword );
		$kw_words   = max( 1, count( self::split_words( $clean_kw ) ) );
		$pattern    = '/(?<![\p{L}\p{N}])' . preg_quote( $clean_kw, '/' ) . '(?![\p{L}\p{N}])/iu';
		$occ        = preg_match_all( $pattern, $plain_text );
		$occ        = is_int( $occ ) ? $occ : 0;
		$density    = $word_count > 0 ? round( ( ( $occ * $kw_words ) / $word_count ) * 100.0, 2 ) : 0.0;

		return array(
			'occurrences'   => $occ,
			'density_pct'   => $density,
			'keyword_words' => $kw_words,
		);
	}

	public static function phrase_or_term_match( string $keyword, string $haystack ): string {
		$kw_lower  = self::lower( trim( $keyword ) );
		$hay_lower = self::lower( $haystack );

		if ( $kw_lower === '' || $hay_lower === '' ) {
			return 'none';
		}

		$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $kw_lower, '/' ) . '(?![\p{L}\p{N}])/u';
		if ( preg_match( $pattern, $hay_lower ) === 1 ) {
			return 'exact';
		}

		$terms = array_values(
			array_filter(
				self::split_words( $kw_lower ),
				static function ( string $t ): bool {
					return self::utf8_len( $t ) >= 3;
				}
			)
		);
		if ( empty( $terms ) ) {
			$terms = self::split_words( $kw_lower );
		}
		if ( empty( $terms ) ) {
			return 'none';
		}

		$matched = 0;
		foreach ( $terms as $term ) {
			$t_pat = '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/u';
			if ( preg_match( $t_pat, $hay_lower ) === 1 ) {
				$matched++;
			}
		}

		if ( $matched === count( $terms ) ) {
			return 'exact';
		}
		if ( $matched >= max( 1, (int) ceil( count( $terms ) * 0.6 ) ) ) {
			return 'partial';
		}
		return 'none';
	}

	/**
	 * @return array{internal:int,external:int,internal_urls:string[]}
	 */
	public function extract_link_stats( string $content_html, string $site_host ): array {
		preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/is', $content_html, $matches );
		$internal      = 0;
		$external      = 0;
		$internal_urls = array();

		$hrefs = array();
		if ( isset( $matches[1] ) && is_array( $matches[1] ) ) {
			foreach ( $matches[1] as $idx => $val ) {
				$href = $val !== '' ? $val : ( (string) ( $matches[2][ $idx ] ?? '' ) );
				if ( $href !== '' ) {
					$hrefs[] = trim( $href );
				}
			}
		}

		foreach ( $hrefs as $href ) {
			if ( $href === '' || $href[0] === '#' || stripos( $href, 'javascript:' ) === 0 || stripos( $href, 'mailto:' ) === 0 || stripos( $href, 'tel:' ) === 0 ) {
				continue;
			}
			if ( $href[0] === '/' && ( ! isset( $href[1] ) || $href[1] !== '/' ) ) {
				$internal++;
				$internal_urls[] = $href;
				continue;
			}
			$parsed = wp_parse_url( $href );
			if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
				continue;
			}
			$scheme = strtolower( (string) $parsed['scheme'] );
			if ( $scheme !== 'http' && $scheme !== 'https' ) {
				continue;
			}
			$host = self::normalize_host( (string) $parsed['host'] );
			if ( $site_host !== '' && $host === $site_host ) {
				$internal++;
				$internal_urls[] = $href;
			} else {
				$external++;
			}
		}

		return array(
			'internal'      => $internal,
			'external'      => $external,
			'internal_urls' => $internal_urls,
		);
	}

	public static function detect_site_host(): string {
		if ( function_exists( 'home_url' ) ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			return self::normalize_host( $host );
		}
		return '';
	}

	public static function normalize_host( string $host ): string {
		$clean = strtolower( trim( $host ) );
		if ( strpos( $clean, 'www.' ) === 0 ) {
			$clean = substr( $clean, 4 );
		}
		return $clean;
	}

	private static function utf8_len( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}
}
