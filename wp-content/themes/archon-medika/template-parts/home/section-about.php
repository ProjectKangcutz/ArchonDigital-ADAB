<?php
/**
 * Homepage About Archon Medika section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$about_title = archon_medika_get_option(
	'archon_about_title',
	__( 'Lebih dari Sekadar Tempat Memenuhi Kebutuhan Kesehatan.', 'archon-medika' )
);
$about_p1    = archon_medika_get_option(
	'archon_about_p1',
	__( 'Archon Medika hadir dengan konsep apotek modern yang mengutamakan kemudahan akses informasi produk, kenyamanan pelanggan, serta pelayanan yang bertanggung jawab.', 'archon-medika' )
);
$about_p2    = archon_medika_get_option(
	'archon_about_p2',
	__( 'Berbasis di kawasan Cikokol, Kota Tangerang, Archon Medika dirancang untuk mendekatkan kebutuhan kesehatan kepada masyarakat sekitar.', 'archon-medika' )
);
$about_img   = archon_medika_get_option( 'archon_about_image', ARCHON_MEDIKA_URI . '/assets/images/about-pharmacy-interior.jpg' );
?>
<section id="tentang-kami" class="am-section am-bg-section am-border-y" data-reveal>
	<div class="am-container am-about-grid">
		<div class="am-about-media">
			<div class="am-about-image-frame">
				<img
					src="<?php echo esc_url( $about_img ); ?>"
					alt="<?php esc_attr_e( 'Interior apotek modern Archon Medika dengan rak obat yang teratur', 'archon-medika' ); ?>"
					loading="lazy"
				/>
			</div>
		</div>
		<div class="am-about-copy">
			<span class="am-pill"><?php esc_html_e( 'TENTANG ARCHON MEDIKA', 'archon-medika' ); ?></span>
			<h2 class="am-headline-lg"><?php echo esc_html( $about_title ); ?></h2>
			<p class="am-body-lg am-muted"><?php echo esc_html( $about_p1 ); ?></p>
			<p class="am-body-md am-muted"><?php echo esc_html( $about_p2 ); ?></p>
			<a href="#kontak" class="am-btn am-btn-primary am-btn-lg">
				<?php esc_html_e( 'Kenali Archon Medika', 'archon-medika' ); ?>
			</a>
		</div>
	</div>
</section>
