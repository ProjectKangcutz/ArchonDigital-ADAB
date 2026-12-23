<?php
/**
 * Immutable DTO holding validated, deduplicated research context for prompting
 * and transactional persistence (Stage 4).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchContext {

	public readonly string $query;
	public readonly string $provider;
	public readonly string $research_token;
	/** @var ResearchSourceItem[] */
	public readonly array $sources;
	/** @var string[] */
	public readonly array $allowed_urls;
	public readonly KeywordAnalysisResult $keyword_analysis;
	public readonly int $rejected_count;
	public readonly int $duplicate_count;

	/**
	 * @param ResearchSourceItem[] $sources
	 * @param string[]             $allowed_urls
	 */
	public function __construct(
		string $query,
		string $provider,
		string $research_token,
		array $sources,
		array $allowed_urls,
		KeywordAnalysisResult $keyword_analysis,
		int $rejected_count = 0,
		int $duplicate_count = 0
	) {
		$this->query            = $query;
		$this->provider         = $provider;
		$this->research_token   = $research_token;
		$this->sources          = $sources;
		$this->allowed_urls     = $allowed_urls;
		$this->keyword_analysis = $keyword_analysis;
		$this->rejected_count   = max( 0, $rejected_count );
		$this->duplicate_count  = max( 0, $duplicate_count );
	}

	public function has_sources(): bool {
		return ! empty( $this->sources );
	}

	public function source_count(): int {
		return count( $this->sources );
	}
}
