<?php
/**
 * Immutable DTO holding the consolidated Stage 7 SEO, Readability, Scoring,
 * Recommendation, and Internal Linking output for a WordPress post.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class SEOAnalysisResult {

	public const ANALYSIS_VERSION = '1.0';
	public const DISCLAIMER       = 'Internal content intelligence score and classification based on on-page technical SEO and readability signals. High scores do not guarantee search engine rankings or organic traffic.';

	public readonly ?int $analysis_id;
	public readonly int $post_id;
	public readonly string $post_title;
	public readonly string $post_type;
	public readonly string $post_status;
	public readonly string $analysis_version;
	public readonly string $content_hash;
	public readonly string $language;
	public readonly string $target_keyword;
	public readonly ?float $overall_score;
	public readonly string $classification;
	public readonly string $disclaimer;

	/** @var array<string,array<string,mixed>> */
	public readonly array $category_scores;

	/** @var SEOCheckResult[] */
	public readonly array $checks;

	/** @var array<int,array<string,mixed>> */
	public readonly array $critical_failures;

	/** @var array<string,mixed> */
	public readonly array $readability;

	/** @var array<int,array<string,mixed>> */
	public readonly array $recommendations;

	/** @var InternalLinkCandidate[] */
	public readonly array $internal_links;

	/** @var array<string,mixed> */
	public readonly array $metadata_snapshot;

	public readonly bool $is_stale;
	public readonly string $created_at;

	/** @var array<int,string> */
	public readonly array $notices;

	/**
	 * @param array<string,array<string,mixed>> $category_scores
	 * @param SEOCheckResult[]                  $checks
	 * @param array<int,array<string,mixed>>    $critical_failures
	 * @param array<string,mixed>               $readability
	 * @param array<int,array<string,mixed>>    $recommendations
	 * @param InternalLinkCandidate[]           $internal_links
	 * @param array<string,mixed>               $metadata_snapshot
	 * @param string[]                          $notices
	 */
	public function __construct(
		?int $analysis_id,
		int $post_id,
		string $post_title,
		string $post_type,
		string $post_status,
		string $content_hash,
		string $language,
		string $target_keyword,
		?float $overall_score,
		string $classification,
		array $category_scores,
		array $checks,
		array $critical_failures,
		array $readability,
		array $recommendations,
		array $internal_links,
		array $metadata_snapshot = array(),
		bool $is_stale = false,
		string $created_at = '',
		array $notices = array(),
		string $analysis_version = self::ANALYSIS_VERSION
	) {
		$this->analysis_id       = $analysis_id;
		$this->post_id           = $post_id;
		$this->post_title        = $post_title;
		$this->post_type         = $post_type;
		$this->post_status       = $post_status;
		$this->analysis_version  = $analysis_version !== '' ? $analysis_version : self::ANALYSIS_VERSION;
		$this->content_hash      = $content_hash;
		$this->language          = $language;
		$this->target_keyword    = $target_keyword;
		$this->overall_score     = $overall_score !== null ? round( max( 0.0, min( 100.0, $overall_score ) ), 2 ) : null;
		$this->classification    = $classification;
		$this->disclaimer        = self::DISCLAIMER;
		$this->category_scores   = $category_scores;
		$this->checks            = $checks;
		$this->critical_failures = $critical_failures;
		$this->readability       = $readability;
		$this->recommendations   = $recommendations;
		$this->internal_links    = $internal_links;
		$this->metadata_snapshot = $metadata_snapshot;
		$this->is_stale          = $is_stale;
		$this->created_at        = $created_at;
		$this->notices           = $notices;
	}

	/**
	 * Serialize core analysis payload for `adab_seo_analyses.results_json`.
	 *
	 * @return array<string,mixed>
	 */
	public function to_results_payload(): array {
		return array(
			'analysis_version'  => $this->analysis_version,
			'post_id'           => $this->post_id,
			'post_title'        => $this->post_title,
			'post_type'         => $this->post_type,
			'post_status'       => $this->post_status,
			'language'          => $this->language,
			'target_keyword'    => $this->target_keyword,
			'overall_score'     => $this->overall_score,
			'classification'    => $this->classification,
			'disclaimer'        => $this->disclaimer,
			'category_scores'   => $this->category_scores,
			'checks'            => array_map(
				static function ( SEOCheckResult $c ): array {
					return $c->to_array();
				},
				$this->checks
			),
			'critical_failures' => $this->critical_failures,
			'readability'       => $this->readability,
			'internal_links'    => array_map(
				static function ( InternalLinkCandidate $link ): array {
					return $link->to_array();
				},
				$this->internal_links
			),
			'metadata_snapshot' => $this->metadata_snapshot,
			'notices'           => $this->notices,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$payload                     = $this->to_results_payload();
		$payload['analysis_id']      = $this->analysis_id;
		$payload['content_hash']     = $this->content_hash;
		$payload['recommendations']  = $this->recommendations;
		$payload['is_stale']         = $this->is_stale;
		$payload['created_at']       = $this->created_at;
		return $payload;
	}
}
