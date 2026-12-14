<?php
/**
 * Site footer template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$footer_desc      = archon_medika_get_option(
	'archon_footer_description',
	__( 'Apotek modern berbasis konsep layanan keluarga di kawasan Cikokol, Kota Tangerang. Konten demonstrasi prototipe.', 'archon-medika' )
);
$copyright_text   = archon_medika_get_option(
	'archon_copyright_text',
	__( 'Copyright © 2026 Archon Medika. Kebijakan Privasi | Syarat dan Ketentuan | Disclaimer.', 'archon-medika' )
);
$footer_disclaimer = archon_medika_get_option(
	'archon_footer_disclaimer',
	__( 'Prototipe fiktif — data dan izin usaha memerlukan verifikasi sebelum produksi.', 'archon-medika' )
);
$address          = archon_medika_get_option( 'archon_address', __( 'Area Cikokol, Tangerang', 'archon-medika' ) );
$wa_display       = archon_medika_get_option( 'archon_whatsapp_display', '+62 800-0000-0000 (Demo)' );
$email            = archon_medika_get_option( 'archon_email', 'halo@archonmedika.example' );
$hours_weekday    = archon_medika_get_option( 'archon_hours_weekday', 'Senin–Sabtu 08:00–21:00' );
$hours_sunday     = archon_medika_get_option( 'archon_hours_sunday', 'Minggu 09:00–17:00' );
$instagram_url    = archon_medika_get_option( 'archon_instagram_url', '#kontak' );
$whatsapp_url     = archon_medika_get_whatsapp_url();
?>
<footer class="am-site-footer" data-reveal>
	<div class="am-container am-footer-grid">
		<div class="am-footer-col">
			<div class="am-footer-brand">
				<span class="am-brand-icon am-brand-icon-sm">
					<?php archon_medika_brand_mark( 20 ); ?>
				</span>
				<span class="am-title-md"><?php bloginfo( 'name' ); ?></span>
			</div>
			<p class="am-body-sm am-muted"><?php echo esc_html( $footer_desc ); ?></p>
			<div class="am-footer-socials">
				<a href="<?php echo esc_url( $instagram_url ); ?>" aria-label="<?php esc_attr_e( 'Instagram Archon Medika', 'archon-medika' ); ?>" class="am-social-icon">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
						<rect x="3" y="3" width="18" height="18" rx="5" stroke="currentColor" stroke-width="2" />
						<circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="2" />
						<circle cx="17.5" cy="6.5" r="1" fill="currentColor" />
					</svg>
				</a>
				<a href="<?php echo esc_url( $whatsapp_url ); ?>" aria-label="<?php esc_attr_e( 'WhatsApp Archon Medika', 'archon-medika' ); ?>" class="am-social-icon">
					<?php archon_medika_icon( 'chat', 18 ); ?>
				</a>
			</div>
		</div>

		<div class="am-footer-col">
			<h3 class="am-title-md"><?php esc_html_e( 'Navigasi', 'archon-medika' ); ?></h3>
			<?php
			if ( has_nav_menu( 'footer_navigation' ) ) {
				wp_nav_menu(
					array(
						'theme_location' => 'footer_navigation',
						'menu_class'     => 'am-footer-links',
						'container'      => false,
						'depth'          => 1,
					)
				);
			} else {
				?>
				<ul class="am-footer-links">
					<li><a href="<?php echo esc_url( home_url( '/#beranda' ) ); ?>"><?php esc_html_e( 'Beranda', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#tentang-kami' ) ); ?>"><?php esc_html_e( 'Tentang Kami', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Produk', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#artikel' ) ); ?>"><?php esc_html_e( 'Artikel', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#kontak' ) ); ?>"><?php esc_html_e( 'Kontak', 'archon-medika' ); ?></a></li>
				</ul>
				<?php
			}
			?>
		</div>

		<div class="am-footer-col">
			<h3 class="am-title-md"><?php esc_html_e( 'Kategori', 'archon-medika' ); ?></h3>
			<?php
			if ( has_nav_menu( 'footer_categories' ) ) {
				wp_nav_menu(
					array(
						'theme_location' => 'footer_categories',
						'menu_class'     => 'am-footer-links',
						'container'      => false,
						'depth'          => 1,
					)
				);
			} else {
				?>
				<ul class="am-footer-links">
					<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Vitamin & Suplemen', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Alat Kesehatan', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Perawatan Tubuh', 'archon-medika' ); ?></a></li>
					<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Kesehatan Keluarga', 'archon-medika' ); ?></a></li>
				</ul>
				<?php
			}
			?>
		</div>

		<div class="am-footer-col">
			<h3 class="am-title-md"><?php esc_html_e( 'Informasi Kontak', 'archon-medika' ); ?></h3>
			<p class="am-body-sm am-muted"><?php echo esc_html( $address ); ?></p>
			<p class="am-body-sm am-muted tabular-nums"><?php echo esc_html( 'WhatsApp: ' . $wa_display ); ?></p>
			<p class="am-body-sm am-muted"><?php echo esc_html( 'Email: ' . $email ); ?></p>
			<p class="am-body-sm am-muted tabular-nums"><?php echo esc_html( $hours_weekday . ' | ' . $hours_sunday ); ?></p>
		</div>
	</div>

	<div class="am-footer-bottom">
		<div class="am-container am-footer-bottom-inner">
			<div class="am-footer-legal-group">
				<p class="am-body-sm am-muted"><?php echo esc_html( $copyright_text ); ?></p>
				<?php
				if ( has_nav_menu( 'footer_legal' ) ) {
					wp_nav_menu(
						array(
							'theme_location' => 'footer_legal',
							'menu_class'     => 'am-footer-legal-links',
							'container'      => false,
							'depth'          => 1,
						)
					);
				}
				?>
				<p class="am-body-sm am-muted"><?php echo esc_html( $footer_disclaimer ); ?></p>
			</div>

			<?php if ( archon_medika_get_option( 'archon_show_developer_credit', true ) ) : ?>
				<p class="am-body-sm am-muted am-footer-credit">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: Archon Digital link */
							__( 'Website dikembangkan oleh %s', 'archon-medika' ),
							'<a href="' . esc_url( 'https://archondigital.web.id/' ) . '" target="_blank" rel="noopener noreferrer" class="am-footer-credit-link">Archon Digital</a>'
						),
						array(
							'a' => array(
								'href'   => array(),
								'target' => array(),
								'rel'    => array(),
								'class'  => array(),
							),
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
	</div>
</footer>
