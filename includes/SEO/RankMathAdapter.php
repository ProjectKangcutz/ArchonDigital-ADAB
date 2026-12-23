<?php
/**
 * Rank Math SEO metadata adapter (`rank_math_title`, `rank_math_description`,
 * `rank_math_focus_keyword`, `rank_math_canonical_url`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class RankMathAdapter implements SEOProviderInterface {

	public const ID             = 'rank_math';
	public const META_TITLE     = 'rank_math_title';
	public const META_DESC      = 'rank_math_description';
	public const META_FOCUS_KW  = 'rank_math_focus_keyword';
	public const META_CANONICAL = 'rank_math_canonical_url';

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
		return 'Rank Math SEO';
	}

	public function is_installed(): bool {
		if ( $this->detector !== null ) {
			return (bool) call_user_func( $this->detector );
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return true;
		}
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'seo-by-rank-math/rank-math.php' ) ) {
			return true;
		}
		return false;
	}

	public function read_metadata( int $post_id ): array {
		if ( $post_id <= 0 || ! $this->is_installed() || ! function_exists( 'get_post_meta' ) ) {
			return array(
				'seo_title'       => '',
				'seo_description' => '',
				'focus_keyword'   => '',
				'canonical_url'   => '',
				'source'          => 'none',
			);
		}

		return array(
			'seo_title'       => trim( (string) get_post_meta( $post_id, self::META_TITLE, true ) ),
			'seo_description' => trim( (string) get_post_meta( $post_id, self::META_DESC, true ) ),
			'focus_keyword'   => trim( (string) get_post_meta( $post_id, self::META_FOCUS_KW, true ) ),
			'canonical_url'   => trim( (string) get_post_meta( $post_id, self::META_CANONICAL, true ) ),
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
				'message'               => __( 'Rank Math SEO is not installed or active on this site.', 'archondigital-autoblog' ),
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
			'seo_title'       => array( 'meta' => self::META_TITLE, 'max' => 255 ),
			'seo_description' => array( 'meta' => self::META_DESC, 'max' => 512 ),
			'focus_keyword'   => array( 'meta' => self::META_FOCUS_KW, 'max' => 120 ),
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

			$existing = function_exists( 'get_post_meta' )
				? trim( (string) get_post_meta( $post_id, (string) $spec['meta'], true ) )
				: '';

			if ( $existing !== '' && $existing !== $clean && ! $overwrite_confirmed ) {
				$conflicts[] = $field;
				continue;
			}

			$to_write[ $field ] = array(
				'meta'  => (string) $spec['meta'],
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
				'message'               => __( 'Existing Rank Math SEO metadata already has values. Confirm overwrite explicitly before replacing existing fields.', 'archondigital-autoblog' ),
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
			if ( function_exists( 'update_post_meta' ) ) {
				$slashed = function_exists( 'wp_slash' ) ? wp_slash( (string) $entry['value'] ) : (string) $entry['value'];
				update_post_meta( $post_id, (string) $entry['meta'], $slashed );
			}
			$updated[] = $field;
		}

		return array(
			'ok'                    => true,
			'updated_fields'        => $updated,
			'skipped_existing'      => array(),
			'requires_confirmation' => false,
			'error_code'            => '',
			'message'               => __( 'Rank Math SEO metadata updated cleanly.', 'archondigital-autoblog' ),
		);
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
