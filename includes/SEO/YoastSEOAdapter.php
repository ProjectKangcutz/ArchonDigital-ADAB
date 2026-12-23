<?php
/**
 * Yoast SEO metadata adapter (`_yoast_wpseo_title`, `_yoast_wpseo_metadesc`,
 * `_yoast_wpseo_focuskw`, `_yoast_wpseo_canonical`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class YoastSEOAdapter implements SEOProviderInterface {

	public const ID             = 'yoast';
	public const META_TITLE     = '_yoast_wpseo_title';
	public const META_DESC      = '_yoast_wpseo_metadesc';
	public const META_FOCUS_KW  = '_yoast_wpseo_focuskw';
	public const META_CANONICAL = '_yoast_wpseo_canonical';

	/** @var callable|null */
	private $detector;

	/**
	 * @param callable|null $detector Optional installation detector callback for testing.
	 */
	public function __construct( ?callable $detector = null ) {
		$this->detector = $detector;
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Yoast SEO';
	}

	public function is_installed(): bool {
		if ( $this->detector !== null ) {
			return (bool) call_user_func( $this->detector );
		}
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta' ) || function_exists( 'YoastSEO' ) ) {
			return true;
		}
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'wordpress-seo/wp-seo.php' ) ) {
			return true;
		}
		return false;
	}

	public function read_metadata( int $post_id ): array {
		if ( $post_id <= 0 || ! $this->is_installed() ) {
			return array(
				'seo_title'       => '',
				'seo_description' => '',
				'focus_keyword'   => '',
				'canonical_url'   => '',
				'source'          => 'none',
			);
		}

		return array(
			'seo_title'       => $this->read_meta_key( $post_id, self::META_TITLE, 'title' ),
			'seo_description' => $this->read_meta_key( $post_id, self::META_DESC, 'metadesc' ),
			'focus_keyword'   => $this->read_meta_key( $post_id, self::META_FOCUS_KW, 'focuskw' ),
			'canonical_url'   => $this->read_meta_key( $post_id, self::META_CANONICAL, 'canonical' ),
			'source'          => self::ID,
		);
	}

	public function apply_metadata( int $post_id, array $metadata, bool $overwrite_confirmed = false ): array {
		if ( ! $this->is_installed() ) {
			return array(
				'ok'                    => false,
				'updated_fields'        => array(),
				'skipped_existing'      => array(),
				'requires_confirmation' => false,
				'error_code'            => 'plugin_not_installed',
				'message'               => __( 'Yoast SEO is not installed or active on this site.', 'archondigital-autoblog' ),
			);
		}

		if ( $post_id <= 0 ) {
			return array(
				'ok'                    => false,
				'updated_fields'        => array(),
				'skipped_existing'      => array(),
				'requires_confirmation' => false,
				'error_code'            => 'invalid_post_id',
				'message'               => __( 'Invalid WordPress post ID.', 'archondigital-autoblog' ),
			);
		}

		$field_map = array(
			'seo_title'       => array( 'meta' => self::META_TITLE, 'yoast_key' => 'title', 'max' => 255 ),
			'seo_description' => array( 'meta' => self::META_DESC, 'yoast_key' => 'metadesc', 'max' => 512 ),
			'focus_keyword'   => array( 'meta' => self::META_FOCUS_KW, 'yoast_key' => 'focuskw', 'max' => 120 ),
		);

		$to_write  = array();
		$conflicts = array();

		foreach ( $field_map as $field => $spec ) {
			if ( ! isset( $metadata[ $field ] ) || ! is_string( $metadata[ $field ] ) ) {
				continue;
			}
			$clean = self::sanitize_meta_text( $metadata[ $field ], (int) $spec['max'] );
			if ( $clean === '' ) {
				continue;
			}

			$existing = $this->read_meta_key( $post_id, (string) $spec['meta'], (string) $spec['yoast_key'] );
			if ( $existing !== '' && $existing !== $clean && ! $overwrite_confirmed ) {
				$conflicts[] = $field;
				continue;
			}
			$to_write[ $field ] = array(
				'spec'  => $spec,
				'value' => $clean,
			);
		}

		if ( ! empty( $conflicts ) ) {
			return array(
				'ok'                    => false,
				'updated_fields'        => array(),
				'skipped_existing'      => $conflicts,
				'requires_confirmation' => true,
				'error_code'            => 'overwrite_confirmation_required',
				'message'               => __( 'Existing Yoast SEO metadata already has values. Confirm overwrite explicitly before replacing existing fields.', 'archondigital-autoblog' ),
			);
		}

		if ( empty( $to_write ) ) {
			return array(
				'ok'                    => false,
				'updated_fields'        => array(),
				'skipped_existing'      => array(),
				'requires_confirmation' => false,
				'error_code'            => 'no_metadata_changes',
				'message'               => __( 'No valid SEO metadata fields were supplied to apply.', 'archondigital-autoblog' ),
			);
		}

		$updated = array();
		foreach ( $to_write as $field => $entry ) {
			$this->write_meta_key(
				$post_id,
				(string) $entry['spec']['meta'],
				(string) $entry['spec']['yoast_key'],
				(string) $entry['value']
			);
			$updated[] = $field;
		}

		return array(
			'ok'                    => true,
			'updated_fields'        => $updated,
			'skipped_existing'      => array(),
			'requires_confirmation' => false,
			'error_code'            => '',
			'message'               => __( 'Yoast SEO metadata updated cleanly.', 'archondigital-autoblog' ),
		);
	}

	private function read_meta_key( int $post_id, string $meta_key, string $yoast_key ): string {
		if ( class_exists( 'WPSEO_Meta' ) && method_exists( 'WPSEO_Meta', 'get_value' ) ) {
			$val = \WPSEO_Meta::get_value( $yoast_key, $post_id );
			if ( is_string( $val ) && trim( $val ) !== '' ) {
				return trim( $val );
			}
		}
		if ( function_exists( 'get_post_meta' ) ) {
			return trim( (string) get_post_meta( $post_id, $meta_key, true ) );
		}
		return '';
	}

	private function write_meta_key( int $post_id, string $meta_key, string $yoast_key, string $value ): void {
		if ( class_exists( 'WPSEO_Meta' ) && method_exists( 'WPSEO_Meta', 'set_value' ) ) {
			\WPSEO_Meta::set_value( $yoast_key, $value, $post_id );
			return;
		}
		if ( function_exists( 'update_post_meta' ) ) {
			$slashed = function_exists( 'wp_slash' ) ? wp_slash( $value ) : $value;
			update_post_meta( $post_id, $meta_key, $slashed );
		}
	}

	private static function sanitize_meta_text( string $text, int $max_chars ): string {
		$clean = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $text ) : strip_tags( $text );
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
		if ( $clean === '' ) {
			return '';
		}
		return function_exists( 'mb_substr' )
			? mb_substr( $clean, 0, $max_chars, 'UTF-8' )
			: substr( $clean, 0, $max_chars );
	}
}
