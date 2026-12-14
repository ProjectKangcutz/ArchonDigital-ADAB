<?php
/**
 * Homepage Testimonials Carousel section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$testimonials = array(
	array(
		'quote'  => __( 'Informasi produk vitamin dan cara pemesanan melalui WhatsApp tersusun jelas sehingga mudah dipahami sebelum berkunjung.', 'archon-medika' ),
		'author' => __( 'Contoh Pelanggan 1', 'archon-medika' ),
		'tag'    => __( 'Sampel Prototipe', 'archon-medika' ),
	),
	array(
		'quote'  => __( 'Tampilan katalog yang bersih membantu keluarga mencari kebutuhan alat kesehatan rumah tangga dengan lebih nyaman.', 'archon-medika' ),
		'author' => __( 'Contoh Pelanggan 2', 'archon-medika' ),
		'tag'    => __( 'Sampel Prototipe', 'archon-medika' ),
	),
	array(
		'quote'  => __( 'Panduan lokasi di area Cikokol dan jam operasional mudah dilihat saat membutuhkan perlengkapan kesehatan.', 'archon-medika' ),
		'author' => __( 'Contoh Pelanggan 3', 'archon-medika' ),
		'tag'    => __( 'Sampel Prototipe', 'archon-medika' ),
	),
);
?>
<section class="am-section am-bg-surface" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header-row">
			<div class="am-testimonial-heading">
				<h2 class="am-headline-lg"><?php esc_html_e( 'Pengalaman Pelanggan', 'archon-medika' ); ?></h2>
				<span class="am-status-pill"><?php esc_html_e( 'Contoh Konten Prototipe (Bukan Ulasan Asli)', 'archon-medika' ); ?></span>
			</div>
			<div class="am-carousel-controls">
				<button type="button" data-am-carousel-prev aria-label="<?php esc_attr_e( 'Testimoni sebelumnya', 'archon-medika' ); ?>" class="am-circle-btn">
					<?php archon_medika_icon( 'chevron_left', 20 ); ?>
				</button>
				<button type="button" data-am-carousel-next aria-label="<?php esc_attr_e( 'Testimoni berikutnya', 'archon-medika' ); ?>" class="am-circle-btn">
					<?php archon_medika_icon( 'chevron_right', 20 ); ?>
				</button>
			</div>
		</div>

		<div class="am-grid-3">
			<?php foreach ( $testimonials as $idx => $item ) : ?>
				<article data-testimonial-card class="am-card am-testimonial-card <?php echo 0 === $idx ? 'is-active' : ''; ?>">
					<p class="am-body-md">&ldquo;<?php echo esc_html( $item['quote'] ); ?>&rdquo;</p>
					<div class="am-testimonial-footer">
						<span class="am-title-md"><?php echo esc_html( $item['author'] ); ?></span>
						<span class="am-label-md am-muted"><?php echo esc_html( $item['tag'] ); ?></span>
					</div>
				</article>
			<?php endforeach; ?>
		</div>

		<div class="am-carousel-dots" role="tablist" aria-label="<?php esc_attr_e( 'Indikator testimoni', 'archon-medika' ); ?>">
			<?php foreach ( $testimonials as $idx => $item ) : ?>
				<button
					type="button"
					role="tab"
					aria-selected="<?php echo 0 === $idx ? 'true' : 'false'; ?>"
					aria-label="<?php echo esc_attr( sprintf( __( 'Slide %d', 'archon-medika' ), $idx + 1 ) ); ?>"
					data-am-carousel-dot="<?php echo esc_attr( $idx ); ?>"
					class="am-carousel-dot <?php echo 0 === $idx ? 'is-active' : ''; ?>"
				></button>
			<?php endforeach; ?>
		</div>
	</div>
</section>
