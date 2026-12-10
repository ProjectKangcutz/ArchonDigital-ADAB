<?php
/**
 * Immutable DTO for deterministic local keyword intent analysis (Stage 4).
 *
 * SEO metrics that require external data (volume, difficulty, CPC) are
 * deliberately omitted/never fabricated.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class KeywordAnalysisResult {

	public const INTENT_INFORMATIONAL       = 'informational';
	public const INTENT_COMMERCIAL          = 'commercial';
	public const INTENT_TRANSACTIONAL       = 'transactional';
	public const INTENT_NAVIGATIONAL        = 'navigational';
	public const INTENT_NEWS_TIME_SENSITIVE = 'news_time_sensitive';

	public const INTENTS = array(
		self::INTENT_INFORMATIONAL,
		self::INTENT_COMMERCIAL,
		self::INTENT_TRANSACTIONAL,
		self::INTENT_NAVIGATIONAL,
		self::INTENT_NEWS_TIME_SENSITIVE,
	);

	public readonly string $raw_keyword;
	public readonly string $normalized_keyword;
	public readonly string $keyword_hash;
	public readonly string $intent;
	public readonly bool $is_time_sensitive;
	public readonly string $language;
	public readonly string $suggested_topic_scope;

	public function __construct(
		string $raw_keyword,
		string $normalized_keyword,
		string $keyword_hash,
		string $intent,
		bool $is_time_sensitive,
		string $language = 'id',
		string $suggested_topic_scope = 'general'
	) {
		$this->raw_keyword           = $raw_keyword;
		$this->normalized_keyword    = $normalized_keyword;
		$this->keyword_hash          = $keyword_hash;
		$this->intent                = in_array( $intent, self::INTENTS, true ) ? $intent : self::INTENT_INFORMATIONAL;
		$this->is_time_sensitive     = $is_time_sensitive;
		$this->language              = $language;
		$this->suggested_topic_scope = $suggested_topic_scope;
	}
}
