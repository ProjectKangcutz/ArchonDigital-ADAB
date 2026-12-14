<?php
/**
 * Immutable DTO representing a single web research source item.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchSourceItem {

	public readonly string $url;
	public readonly string $title;
	public readonly string $snippet;
	public readonly string $domain;
	public readonly ?float $relevance_score;
	public readonly ?string $published_date;
	public readonly ?string $extracted_content;
	public readonly string $provider;
	public readonly string $url_hash;
	public readonly string $source_id;
	public readonly ?string $fetched_at;

	public function __construct(
		string $url,
		string $title = '',
		string $snippet = '',
		string $domain = '',
		?float $relevance_score = null,
		?string $published_date = null,
		?string $extracted_content = null,
		string $provider = 'tavily',
		string $url_hash = '',
		string $source_id = '',
		?string $fetched_at = null
	) {
		$this->url               = $url;
		$this->title             = $title;
		$this->snippet           = $snippet;
		$this->domain            = $domain;
		$this->relevance_score   = $relevance_score;
		$this->published_date    = $published_date;
		$this->extracted_content = $extracted_content;
		$this->provider          = $provider;
		$this->url_hash          = $url_hash;
		$this->source_id         = $source_id;
		$this->fetched_at        = $fetched_at;
	}
}
