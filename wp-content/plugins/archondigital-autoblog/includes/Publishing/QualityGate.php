<?php
/**
 * Centralized Quality Gate validator executed prior to scheduling, Publish Now,
 * or Auto-Publish (Stage 6).
 *
 * Scope disclaimer:
 * QualityGate validates technical integrity and configured publishing policies
 * ONLY. It does NOT perform external factual verification.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;

defined( 'ABSPATH' ) || exit;

final class QualityGate {

	/** @var ArticleRepository */
	private $articles;

	/** @var ResearchSourceRepository */
	private $research_sources;

	/** @var PublicationEventRepository */
	private $events;

	public function __construct(
		?ArticleRepository $articles = null,
		?ResearchSourceRepository $research_sources = null,
		?PublicationEventRepository $events = null
	) {
		$this->articles         = $articles ?? new ArticleRepository();
		$this->research_sources = $research_sources ?? new ResearchSourceRepository();
		$this->events           = $events ?? new PublicationEventRepository();
	}

	/**
	 * Evaluate all 12 mandatory technical & policy checks against an article.
	 *
	 * @param int                       $article_id
	 * @param array<string,mixed>|null  $policy_override Optional settings override (tests/CLI).
	 * @param bool                      $allow_future_status True when validating an already-'future' post for rescheduling.
	 */
	public function evaluate(
		int $article_id,
		?array $policy_override = null,
		bool $allow_future_status = false
	): QualityGateResult {
		$policy = is_array( $policy_override )
			? PublishingSettings::sanitize( $policy_override )
			: PublishingSettings::get();

		$checked_at     = Database::now_utc();
		$policy_version = (string) ( $policy['policy_version'] ?? PublishingSettings::POLICY_VERSION );
		$failed         = array();
		$warnings       = array();

		$article = $this->articles->find_by_id( $article_id );
		$post_id = is_array( $article ) && isset( $article['public_post_id'] ) ? (int) $article['public_post_id'] : 0;
		$post    = ( $post_id > 0 && function_exists( 'get_post' ) ) ? get_post( $post_id ) : null;

		// Check 1: Article record & WP post exist and retain draft status (or future when rescheduling).
		$allowed_wp_statuses = $allow_future_status ? array( 'draft', 'future' ) : array( 'draft' );
		if ( ! is_array( $article ) ) {
			$failed[] = array(
				'code'    => 'article_not_found',
				'message' => __( 'Article record was not found in AutoBlog database.', 'archondigital-autoblog' ),
			);
			return new QualityGateResult( false, $failed, $warnings, $checked_at, $policy_version );
		}

		if ( ! is_object( $post ) || (int) ( $post->ID ?? 0 ) !== $post_id || (string) ( $post->post_type ?? '' ) !== 'post' ) {
			$failed[] = array(
				'code'    => 'wp_post_missing',
				'message' => __( 'Linked WordPress post is missing or invalid.', 'archondigital-autoblog' ),
			);
			return new QualityGateResult( false, $failed, $warnings, $checked_at, $policy_version );
		}

		$wp_status  = (string) ( $post->post_status ?? '' );
		$art_status = strtolower( trim( (string) ( $article['status'] ?? '' ) ) );

		if ( ! in_array( $wp_status, $allowed_wp_statuses, true ) ) {
			$failed[] = array(
				'code'    => 'invalid_post_status',
				'message' => sprintf(
					/* translators: %s: current post status */
					__( 'WordPress post status "%s" is not eligible for publishing.', 'archondigital-autoblog' ),
					$wp_status
				),
			);
		}

		// Check 2: Title non-empty and within configured length bounds.
		$title     = trim( (string) ( $post->post_title ?? $article['title'] ?? '' ) );
		$title_len = self::utf8_len( $title );
		$min_title = (int) $policy['min_title_length'];
		$max_title = (int) $policy['max_title_length'];
		if ( $title === '' || $title_len < $min_title || $title_len > $max_title ) {
			$failed[] = array(
				'code'    => 'invalid_title',
				'message' => sprintf(
					/* translators: 1: min title length, 2: max title length */
					__( 'Title must be between %1$d and %2$d characters.', 'archondigital-autoblog' ),
					$min_title,
					$max_title
				),
			);
		}

		// Check 3: Content non-empty and meets minimum word count.
		$content_html = (string) ( $post->post_content ?? $article['content'] ?? '' );
		$plain_text   = trim( wp_strip_all_tags( $content_html ) );
		$word_count   = self::count_words( $plain_text );
		$min_words    = (int) $policy['min_content_words'];
		if ( trim( $content_html ) === '' || $plain_text === '' || $word_count < $min_words ) {
			$failed[] = array(
				'code'    => 'insufficient_content',
				'message' => sprintf(
					/* translators: 1: actual words, 2: required minimum words */
					__( 'Article content has %1$d words; at least %2$d words are required.', 'archondigital-autoblog' ),
					$word_count,
					$min_words
				),
			);
		}

		// Check 4: HTML safety and WordPress sanitization compliance.
		if ( trim( $content_html ) !== '' ) {
			if (
				preg_match( '/<\s*(script|iframe|object|embed|applet|form|input|textarea|button)\b/i', $content_html )
				|| preg_match( '/\son[a-z]+\s*=/i', $content_html )
				|| preg_match( '/\b(?:javascript|vbscript|data)\s*:/i', $content_html )
			) {
				$failed[] = array(
					'code'    => 'unsafe_html',
					'message' => __( 'Article content contains unsafe HTML tags, event handlers, or script URLs.', 'archondigital-autoblog' ),
				);
			} else {
				$sanitized_html = function_exists( 'wp_kses_post' ) ? wp_kses_post( $content_html ) : $content_html;
				if ( trim( wp_strip_all_tags( (string) $sanitized_html ) ) === '' ) {
					$failed[] = array(
						'code'    => 'sanitization_empty',
						'message' => __( 'Article content became empty after WordPress HTML sanitization.', 'archondigital-autoblog' ),
					);
				}
			}
		}

		// Check 5: Excerpt policy.
		$excerpt = trim( (string) ( $post->post_excerpt ?? $article['excerpt'] ?? '' ) );
		if ( $excerpt === '' ) {
			if ( ! empty( $policy['require_excerpt'] ) ) {
				$failed[] = array(
					'code'    => 'missing_excerpt',
					'message' => __( 'Article excerpt is required by the active Quality Gate policy.', 'archondigital-autoblog' ),
				);
			} else {
				$warnings[] = array(
					'code'    => 'empty_excerpt',
					'message' => __( 'Article excerpt is empty.', 'archondigital-autoblog' ),
				);
			}
		}

		// Check 6: SEO title and SEO description policy.
		$seo_title = trim( (string) ( $article['seo_title'] ?? '' ) );
		$seo_desc  = trim( (string) ( $article['seo_description'] ?? '' ) );
		if ( $seo_title === '' || $seo_desc === '' ) {
			if ( ! empty( $policy['require_seo_meta'] ) ) {
				$failed[] = array(
					'code'    => 'missing_seo_meta',
					'message' => __( 'Both SEO title and SEO description are required by the active Quality Gate policy.', 'archondigital-autoblog' ),
				);
			} else {
				$warnings[] = array(
					'code'    => 'incomplete_seo_meta',
					'message' => __( 'SEO title or SEO description is empty.', 'archondigital-autoblog' ),
				);
			}
		}

		// Check 7: Primary keyword availability.
		$primary_kw = ArticleRepository::get_primary_keyword( $post_id );
		$keyword_id = isset( $article['keyword_id'] ) ? (int) $article['keyword_id'] : 0;
		if ( $primary_kw === '' && $keyword_id <= 0 ) {
			$failed[] = array(
				'code'    => 'missing_primary_keyword',
				'message' => __( 'Primary focus keyword metadata is missing.', 'archondigital-autoblog' ),
			);
		}

		// Check 8: Valid categories when required by policy.
		$cat_ids = function_exists( 'wp_get_post_categories' ) ? wp_get_post_categories( $post_id ) : array();
		if ( ! is_array( $cat_ids ) ) {
			$cat_ids = array();
		}
		$valid_cats = array();
		foreach ( $cat_ids as $cid ) {
			$cid_int = (int) $cid;
			if ( $cid_int > 0 && ( ! function_exists( 'term_exists' ) || term_exists( $cid_int, 'category' ) ) ) {
				$valid_cats[] = $cid_int;
			}
		}
		if ( empty( $valid_cats ) ) {
			if ( ! empty( $policy['require_category'] ) ) {
				$failed[] = array(
					'code'    => 'missing_category',
					'message' => __( 'At least one valid WordPress category is required before publishing.', 'archondigital-autoblog' ),
				);
			} else {
				$warnings[] = array(
					'code'    => 'no_category',
					'message' => __( 'No WordPress category is assigned yet.', 'archondigital-autoblog' ),
				);
			}
		}

		// Check 9: Tags valid and non-duplicate.
		$post_tags = function_exists( 'wp_get_post_tags' ) ? wp_get_post_tags( $post_id ) : array();
		if ( is_array( $post_tags ) && ! empty( $post_tags ) ) {
			$seen_tags = array();
			$dup_found = false;
			$bad_tag   = false;
			foreach ( $post_tags as $tag_obj ) {
				$tag_name = is_object( $tag_obj ) && isset( $tag_obj->name ) ? trim( (string) $tag_obj->name ) : '';
				if ( $tag_name === '' ) {
					$bad_tag = true;
					continue;
				}
				$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tag_name, 'UTF-8' ) : strtolower( $tag_name );
				if ( isset( $seen_tags[ $lower ] ) ) {
					$dup_found = true;
				}
				$seen_tags[ $lower ] = true;
			}
			if ( $bad_tag || $dup_found || count( $post_tags ) > (int) $policy['max_tag_count'] ) {
				$failed[] = array(
					'code'    => 'invalid_tags',
					'message' => __( 'Assigned tags contain empty, duplicate, or excess entries.', 'archondigital-autoblog' ),
				);
			}
		}

		// Check 10: No prior publication marker or published audit state.
		$already_pub_meta = function_exists( 'get_post_meta' ) ? trim( (string) get_post_meta( $post_id, '_adab_published_at', true ) ) : '';
		if (
			$art_status === 'publish'
			|| $wp_status === 'publish'
			|| $already_pub_meta !== ''
			|| $this->events->has_successful_publish_event( $article_id )
		) {
			$failed[] = array(
				'code'    => 'already_published',
				'message' => __( 'Article already has a published status or completed publication record.', 'archondigital-autoblog' ),
			);
		}

		// Check 11: No idempotency or status synchronization conflict.
		$idem_key    = trim( (string) ( $article['idempotency_key'] ?? '' ) );
		$linked_rows = $this->articles->find_all_by_public_post_id( $post_id );
		if ( $idem_key === '' || count( $linked_rows ) !== 1 || (int) $linked_rows[0]['id'] !== $article_id ) {
			$failed[] = array(
				'code'    => 'idempotency_conflict',
				'message' => __( 'Article idempotency key or WordPress post mapping has a conflict.', 'archondigital-autoblog' ),
			);
		} elseif ( ! $allow_future_status && ( $art_status === 'future' || $wp_status === 'future' ) ) {
			$failed[] = array(
				'code'    => 'already_scheduled',
				'message' => __( 'Article already has an active scheduled publication.', 'archondigital-autoblog' ),
			);
		} elseif ( $art_status !== $wp_status && ! ( $allow_future_status && $wp_status === 'future' && $art_status === 'draft' ) ) {
			$failed[] = array(
				'code'    => 'status_conflict',
				'message' => sprintf(
					/* translators: 1: article table status, 2: WP post status */
					__( 'Article status (%1$s) conflicts with WordPress post status (%2$s).', 'archondigital-autoblog' ),
					$art_status,
					$wp_status
				),
			);
		}

		// Check 12: Web Research mode requires linked research sources when configured.
		$mode = ArticleRepository::get_research_mode( $post_id );
		if ( $mode === GenerationRequest::MODE_WEB_RESEARCH && ! empty( $policy['require_research_sources'] ) ) {
			$sources = $this->research_sources->find_by_article_id( $article_id );
			if ( empty( $sources ) ) {
				$failed[] = array(
					'code'    => 'missing_research_sources',
					'message' => __( 'Web Research article has no linked verified research sources.', 'archondigital-autoblog' ),
				);
			}
		}

		return new QualityGateResult(
			empty( $failed ),
			$failed,
			$warnings,
			$checked_at,
			$policy_version
		);
	}

	private static function utf8_len( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}
		return strlen( $text );
	}

	private static function count_words( string $plain_text ): int {
		if ( $plain_text === '' ) {
			return 0;
		}
		if ( preg_match_all( '/[\p{L}\p{N}]+/u', $plain_text, $matches ) !== false ) {
			return count( $matches[0] );
		}
		return str_word_count( $plain_text );
	}
}
