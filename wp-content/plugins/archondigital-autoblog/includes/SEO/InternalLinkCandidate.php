<?php
/**
 * Immutable DTO representing a verified same-site published internal link candidate.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class InternalLinkCandidate {

	public readonly int $post_id;
	public readonly string $title;
	public readonly string $url;
	public readonly string $category;
	public readonly string $relevance_reason;
	public readonly float $internal_score;
	public readonly string $suggested_anchor_text;

	public function __construct(
		int $post_id,
		string $title,
		string $url,
		string $category,
		string $relevance_reason,
		float $internal_score,
		string $suggested_anchor_text
	) {
		$this->post_id               = $post_id;
		$this->title                 = $title;
		$this->url                   = $url;
		$this->category              = $category;
		$this->relevance_reason      = $relevance_reason;
		$this->internal_score        = round( max( 0.0, min( 100.0, $internal_score ) ), 2 );
		$this->suggested_anchor_text = $suggested_anchor_text;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'post_id'               => $this->post_id,
			'title'                 => $this->title,
			'url'                   => $this->url,
			'category'              => $this->category,
			'relevance_reason'      => $this->relevance_reason,
			'internal_score'        => $this->internal_score,
			'suggested_anchor_text' => $this->suggested_anchor_text,
		);
	}
}
