<?php
/**
 * Multisite, theme, WooCommerce, and capability security guards.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AMDI_Guards {

	/**
	 * Collect current subsite environment checks before allowing import or reset.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_environment_checks() {
		$blog_id          = (int) get_current_blog_id();
		$is_multisite     = is_multisite();
		$is_main_site     = $is_multisite && is_main_site( $blog_id );
		$is_network_admin = is_network_admin();
		$stylesheet       = get_stylesheet();
		$template         = get_template();
		$theme_active     = ( 'archon-medika' === $stylesheet || 'archon-medika' === $template );
		$wc_active        = class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
		$can_manage       = current_user_can( 'manage_options' );

		$subsite_valid = ! $is_network_admin && ! $is_main_site && $blog_id > 0;

		return array(
			'blog_id'          => $blog_id,
			'is_multisite'     => $is_multisite,
			'is_main_site'     => $is_main_site,
			'is_network_admin' => $is_network_admin,
			'subsite_valid'    => $subsite_valid,
			'theme_slug'       => $stylesheet,
			'theme_active'     => $theme_active,
			'wc_active'        => $wc_active,
			'can_manage'       => $can_manage,
			'ready_core'       => ( $subsite_valid && $theme_active && $can_manage ),
			'ready_commerce'   => ( $subsite_valid && $theme_active && $wc_active && $can_manage ),
		);
	}

	/**
	 * Validate if an operation scope is permitted in the active subsite context.
	 *
	 * @param bool $requires_woocommerce Whether scope requires WooCommerce.
	 * @return true|WP_Error
	 */
	public static function assert_can_run( $requires_woocommerce = false ) {
		$checks = self::get_environment_checks();

		if ( ! $checks['can_manage'] ) {
			return new WP_Error(
				'amdi_forbidden',
				__( 'Akses ditolak. Hanya Administrator subsite yang dapat menjalankan importer demo.', 'archon-medika-demo-importer' )
			);
		}

		if ( $checks['is_network_admin'] ) {
			return new WP_Error(
				'amdi_network_admin_blocked',
				__( 'Importer tidak boleh dijalankan dari Network Admin. Masuk ke WP Admin subsite ARCHON MEDIKA.', 'archon-medika-demo-importer' )
			);
		}

		if ( $checks['is_main_site'] ) {
			return new WP_Error(
				'amdi_main_site_blocked',
				sprintf(
					/* translators: %d: current blog ID */
					__( 'Dibatalkan demi keamanan: Blog ID %d adalah website utama jaringan Multisite. Jalankan importer hanya di subsite khusus demo ARCHON MEDIKA.', 'archon-medika-demo-importer' ),
					$checks['blog_id']
				)
			);
		}

		if ( ! $checks['theme_active'] ) {
			return new WP_Error(
				'amdi_theme_inactive',
				__( 'Tema ARCHON MEDIKA (slug: archon-medika) belum aktif pada subsite ini. Aktifkan tema terlebih dahulu.', 'archon-medika-demo-importer' )
			);
		}

		if ( $requires_woocommerce && ! $checks['wc_active'] ) {
			return new WP_Error(
				'amdi_woocommerce_inactive',
				__( 'Plugin WooCommerce belum aktif pada subsite ini. Aktifkan WooCommerce terlebih dahulu untuk mengimpor produk dan kategori.', 'archon-medika-demo-importer' )
			);
		}

		return true;
	}
}
