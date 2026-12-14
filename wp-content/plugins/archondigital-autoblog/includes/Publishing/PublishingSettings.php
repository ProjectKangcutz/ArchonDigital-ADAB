<?php
/**
 * Stage 6 Publishing & Quality Gate settings repository.
 *
 * Security & policy invariants:
 * - `auto_publish_enabled` defaults strictly to `false` (OFF).
 * - Never stores API keys, passwords, or secrets.
 * - Normalizes and bounds every numeric/boolean configuration option.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

defined( 'ABSPATH' ) || exit;

final class PublishingSettings {

	public const OPTION_KEY     = 'adab_publishing_settings';
	public const POLICY_VERSION = '1.0';

	public const MIN_TITLE_BOUND   = 3;
	public const MAX_TITLE_BOUND   = 255;
	public const MIN_WORDS_BOUND   = 0;
	public const MAX_WORDS_BOUND   = 2000;
	public const MIN_INTERVAL_MINS = 5;
	public const MAX_INTERVAL_MINS = 10080;

	/**
	 * @return array{
	 *   auto_publish_enabled:bool,
	 *   require_excerpt:bool,
	 *   require_seo_meta:bool,
	 *   require_category:bool,
	 *   require_research_sources:bool,
	 *   min_title_length:int,
	 *   max_title_length:int,
	 *   min_content_words:int,
	 *   max_tag_count:int,
	 *   default_bulk_interval_minutes:int,
	 *   policy_version:string
	 * }
	 */
	public static function defaults(): array {
		return array(
			'auto_publish_enabled'          => false,
			'require_excerpt'               => true,
			'require_seo_meta'              => true,
			'require_category'              => false,
			'require_research_sources'      => true,
			'min_title_length'              => 10,
			'max_title_length'              => 255,
			'min_content_words'             => 100,
			'max_tag_count'                 => 15,
			'default_bulk_interval_minutes' => 60,
			'policy_version'                => self::POLICY_VERSION,
		);
	}

	/**
	 * Read persisted settings merged safely over strict defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$defaults = self::defaults();
		if ( ! function_exists( 'get_option' ) ) {
			return $defaults;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		return self::sanitize( $stored );
	}

	public static function is_auto_publish_enabled(): bool {
		$cfg = self::get();
		return ! empty( $cfg['auto_publish_enabled'] );
	}

	/**
	 * Persist sanitized publishing & quality gate settings.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed> Sanitized saved settings.
	 */
	public static function update( array $raw ): array {
		$clean = self::sanitize( $raw );
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_KEY, $clean, false );
		}
		return $clean;
	}

	public static function reset(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::OPTION_KEY );
		}
	}

	/**
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $raw ): array {
		$defaults = self::defaults();

		$min_title = isset( $raw['min_title_length'] ) && is_numeric( $raw['min_title_length'] )
			? (int) $raw['min_title_length']
			: $defaults['min_title_length'];
		$min_title = max( self::MIN_TITLE_BOUND, min( 150, $min_title ) );

		$max_title = isset( $raw['max_title_length'] ) && is_numeric( $raw['max_title_length'] )
			? (int) $raw['max_title_length']
			: $defaults['max_title_length'];
		$max_title = max( max( 60, $min_title ), min( self::MAX_TITLE_BOUND, $max_title ) );

		$min_words = isset( $raw['min_content_words'] ) && is_numeric( $raw['min_content_words'] )
			? (int) $raw['min_content_words']
			: $defaults['min_content_words'];
		$min_words = max( self::MIN_WORDS_BOUND, min( self::MAX_WORDS_BOUND, $min_words ) );

		$max_tags = isset( $raw['max_tag_count'] ) && is_numeric( $raw['max_tag_count'] )
			? (int) $raw['max_tag_count']
			: $defaults['max_tag_count'];
		$max_tags = max( 1, min( 50, $max_tags ) );

		$interval = isset( $raw['default_bulk_interval_minutes'] ) && is_numeric( $raw['default_bulk_interval_minutes'] )
			? (int) $raw['default_bulk_interval_minutes']
			: $defaults['default_bulk_interval_minutes'];
		$interval = max( self::MIN_INTERVAL_MINS, min( self::MAX_INTERVAL_MINS, $interval ) );

		return array(
			'auto_publish_enabled'          => ! empty( $raw['auto_publish_enabled'] ),
			'require_excerpt'               => array_key_exists( 'require_excerpt', $raw ) ? ! empty( $raw['require_excerpt'] ) : $defaults['require_excerpt'],
			'require_seo_meta'              => array_key_exists( 'require_seo_meta', $raw ) ? ! empty( $raw['require_seo_meta'] ) : $defaults['require_seo_meta'],
			'require_category'              => array_key_exists( 'require_category', $raw ) ? ! empty( $raw['require_category'] ) : $defaults['require_category'],
			'require_research_sources'      => array_key_exists( 'require_research_sources', $raw ) ? ! empty( $raw['require_research_sources'] ) : $defaults['require_research_sources'],
			'min_title_length'              => $min_title,
			'max_title_length'              => $max_title,
			'min_content_words'             => $min_words,
			'max_tag_count'                 => $max_tags,
			'default_bulk_interval_minutes' => $interval,
			'policy_version'                => self::POLICY_VERSION,
		);
	}
}
