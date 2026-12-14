<?php
/**
 * Idempotent Media Library uploader for bundled WebP demo images.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AMDI_Media {

	/**
	 * Upload or reuse a bundled image attachment inside the active subsite Media Library.
	 *
	 * @param string $filename File basename inside assets/images/.
	 * @param string $demo_id  Deterministic demo content identifier.
	 * @param string $title    Attachment title.
	 * @param string $alt_text Image alt text.
	 * @return array{id:int,created:bool,error:string}
	 */
	public static function ensure_attachment( $filename, $demo_id, $title, $alt_text ) {
		$existing_id = self::find_existing_attachment( $demo_id );
		if ( $existing_id > 0 ) {
			if ( ! empty( $alt_text ) ) {
				update_post_meta( $existing_id, '_wp_attachment_image_alt', sanitize_text_field( $alt_text ) );
			}
			return array(
				'id'      => $existing_id,
				'created' => false,
				'error'   => '',
			);
		}

		$base_dir = realpath( AMDI_DIR . 'assets/images' );
		$safe_fn  = basename( (string) $filename );
		$src_path = $base_dir ? realpath( $base_dir . DIRECTORY_SEPARATOR . $safe_fn ) : false;

		if (
			! $base_dir ||
			! $src_path ||
			0 !== strpos( $src_path, $base_dir . DIRECTORY_SEPARATOR ) ||
			! is_file( $src_path ) ||
			! is_readable( $src_path )
		) {
			return array(
				'id'      => 0,
				'created' => false,
				'error'   => sprintf( 'File gambar demo tidak ditemukan: %s', $safe_fn ),
			);
		}

		$contents = file_get_contents( $src_path );
		if ( false === $contents ) {
			return array(
				'id'      => 0,
				'created' => false,
				'error'   => sprintf( 'Gagal membaca file gambar: %s', $safe_fn ),
			);
		}

		$upload = wp_upload_bits( $safe_fn, null, $contents );
		if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return array(
				'id'      => 0,
				'created' => false,
				'error'   => (string) ( $upload['error'] ?? 'Gagal menyalin file ke Media Library.' ),
			);
		}

		$filetype = wp_check_filetype( basename( $upload['file'] ), null );
		$mime     = ! empty( $filetype['type'] ) ? $filetype['type'] : 'image/webp';

		$attachment = array(
			'guid'           => $upload['url'],
			'post_mime_type' => $mime,
			'post_title'     => sanitize_text_field( $title ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attach_id = wp_insert_attachment( $attachment, $upload['file'] );
		if ( is_wp_error( $attach_id ) || ! $attach_id ) {
			return array(
				'id'      => 0,
				'created' => false,
				'error'   => is_wp_error( $attach_id ) ? $attach_id->get_error_message() : 'wp_insert_attachment gagal.',
			);
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $attach_id, $upload['file'] );
		if ( is_array( $metadata ) && ! empty( $metadata ) ) {
			wp_update_attachment_metadata( $attach_id, $metadata );
		}

		update_post_meta( $attach_id, AMDI_META_KEY, sanitize_text_field( $demo_id ) );
		update_post_meta( $attach_id, '_wp_attachment_image_alt', sanitize_text_field( $alt_text ) );

		return array(
			'id'      => (int) $attach_id,
			'created' => true,
			'error'   => '',
		);
	}

	/**
	 * Locate an already imported attachment in the active subsite by demo meta key.
	 *
	 * @param string $demo_id Deterministic demo identifier.
	 * @return int Attachment ID or 0.
	 */
	public static function find_existing_attachment( $demo_id ) {
		$posts = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => AMDI_META_KEY,
						'value' => sanitize_text_field( $demo_id ),
					),
				),
			)
		);

		if ( empty( $posts ) ) {
			return 0;
		}

		$attach_id = (int) $posts[0];
		$file_path = get_attached_file( $attach_id );
		if ( $file_path && file_exists( $file_path ) ) {
			return $attach_id;
		}

		return 0;
	}
}
