<?php
/**
 * Homepage Hero section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$kicker       = archon_medika_get_option( 'archon_hero_kicker', __( 'APOTEK MODERN • TANGERANG', 'archon-medika' ) );
$title        = archon_medika_get_option( 'archon_hero_title', __( 'Solusi Kesehatan Keluarga Anda, Lebih Mudah dan Dekat.', 'archon-medika' ) );
$description  = archon_medika_get_option( 'archon_hero_description', __( 'Jelajahi berbagai kebutuhan kesehatan, vitamin, suplemen, dan perlengkapan medis dalam satu tempat bersama Archon Medika.', 'archon-medika' ) );
$cta_label    = archon_medika_get_option( 'archon_hero_cta_label', __( 'Jelajahi Produk', 'archon-medika' ) );
$cta_url      = archon_medika_get_option( 'archon_hero_cta_url', '#produk' );
$cta2_label   = archon_medika_get_option( 'archon_hero_cta2_label', __( 'Hubungi Apotek', 'archon-medika' ) );
$cta2_url     = archon_medika_get_option( 'archon_hero_cta2_url', '#kontak' );
$hero_img     = archon_medika_get_option( 'archon_hero_image', ARCHON_MEDIKA_URI . '/assets/images/hero-pharmacist.jpg' );
?>
<section id="beranda" class="am-section am-hero">
	<div class="am-container am-hero-grid">
		<div class="am-hero-content">
			<span class="am-pill am-hero-enter"><?php echo esc_html( $kicker ); ?></span>
			<h1 class="am-display-lg am-hero-enter am-hero-delay-1"><?php echo esc_html( $title ); ?></h1>
			<p class="am-body-lg am-muted am-hero-enter am-hero-delay-2"><?php echo esc_html( $description ); ?></p>

			<div class="am-hero-actions am-hero-enter am-hero-delay-3">
				<a href="<?php echo esc_url( $cta_url ); ?>" class="am-btn am-btn-primary am-btn-lg">
					<span><?php echo esc_html( $cta_label ); ?></span>
				</a>
				<a href="<?php echo esc_url( $cta2_url ); ?>" class="am-btn am-btn-secondary am-btn-lg">
					<span><?php echo esc_html( $cta2_label ); ?></span>
				</a>
			</div>

			<div class="am-hero-trust am-hero-enter am-hero-delay-4">
				<div class="am-hero-trust-item">
					<span class="am-icon-primary"><?php archon_medika_icon( 'check', 20 ); ?></span>
					<span class="am-body-sm"><?php esc_html_e( 'Informasi Produk yang Jelas', 'archon-medika' ); ?></span>
				</div>
				<div class="am-hero-trust-item">
					<span class="am-icon-primary"><?php archon_medika_icon( 'chat', 20 ); ?></span>
					<span class="am-body-sm"><?php esc_html_e( 'Pelayanan Ramah', 'archon-medika' ); ?></span>
				</div>
				<div class="am-hero-trust-item">
					<span class="am-icon-primary"><?php archon_medika_icon( 'location', 20 ); ?></span>
					<span class="am-body-sm"><?php esc_html_e( 'Lokasi Strategis di Tangerang', 'archon-medika' ); ?></span>
				</div>
			</div>
		</div>

		<div class="am-hero-media am-hero-enter am-hero-delay-2">
			<div aria-hidden="true" class="am-float-circle am-float-circle-top float-slower"></div>
			<div aria-hidden="true" class="am-float-circle am-float-circle-bottom float-slow"></div>

			<div class="am-hero-image-frame">
				<img
					src="<?php echo esc_url( $hero_img ); ?>"
					alt="<?php esc_attr_e( 'Apoteker profesional Archon Medika di apotek modern Tangerang dengan rak produk kesehatan yang rapi', 'archon-medika' ); ?>"
					class="am-hero-img"
					loading="eager"
					fetchpriority="high"
				/>
			</div>

			<div aria-hidden="true" class="am-floating-badge am-badge-top float-slow">
				<span class="am-icon-primary"><?php archon_medika_icon( 'shield', 18 ); ?></span>
				<span class="am-label-md"><?php esc_html_e( 'Kefarmasian Modern', 'archon-medika' ); ?></span>
			</div>

			<div aria-hidden="true" class="am-floating-badge am-badge-bottom float-slower">
				<span class="am-icon-accent"><?php archon_medika_icon( 'location', 18 ); ?></span>
				<span class="am-label-md"><?php esc_html_e( 'Cikokol, Tangerang', 'archon-medika' ); ?></span>
			</div>
		</div>
	</div>
</section>
