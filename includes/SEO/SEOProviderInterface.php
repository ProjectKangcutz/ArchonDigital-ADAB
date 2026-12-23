<?php
/**
 * Contract for external WordPress SEO plugin adapters (Yoast SEO, Rank Math SEO).
 *
 * Adapters MUST detect real plugin installation before assuming active support
 * and MUST NEVER overwrite existing SEO metadata without explicit confirmation.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

interface SEOProviderInterface {

	public function id(): string;

	public function label(): string;

	public function is_installed(): bool;

	/**
	 * Read existing SEO metadata from the target WordPress post.
	 *
	 * @return array{
	 *   seo_title:string,
	 *   seo_description:string,
	 *   focus_keyword:string,
	 *   canonical_url:string,
	 *   source:string
	 * }
	 */
	public function read_metadata( int $post_id ): array;

	/**
	 * Apply validated SEO metadata fields onto a WordPress post.
	 *
	 * @param array{seo_title?:string,seo_description?:string,focus_keyword?:string} $metadata
	 * @return array{
	 *   ok:bool,
	 *   updated_fields:string[],
	 *   skipped_existing:string[],
	 *   requires_confirmation:bool,
	 *   error_code:string,
	 *   message:string
	 * }
	 */
	public function apply_metadata( int $post_id, array $metadata, bool $overwrite_confirmed = false ): array;
}
