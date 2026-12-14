<?php
/**
 * Homepage Product Categories section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$default_categories = array(
	array(
		'slug'  => 'obat-bebas',
		'title' => __( 'Obat Bebas', 'archon-medika' ),
		'desc'  => __( 'Penanganan keluhan ringan sehari-hari untuk keluarga.', 'archon-medika' ),
		'icon'  => 'default',
	),
	array(
		'slug'  => 'vitamin-suplemen',
		'title' => __( 'Vitamin & Suplemen', 'archon-medika' ),
		'desc'  => __( 'Asupan nutrisi harian untuk menjaga daya tahan tubuh.', 'archon-medika' ),
		'icon'  => 'shield',
	),
	array(
		'slug'  => 'alat-kesehatan',
		'title' => __( 'Alat Kesehatan', 'archon-medika' ),
		'desc'  => __( 'Perlengkapan pemantauan dan pemeriksaan mandiri di rumah.', 'archon-medika' ),
		'icon'  => 'check',
	),
	array(
		'slug'  => 'perawatan-kulit',
		'title' => __( 'Perawatan Kulit', 'archon-medika' ),
		'desc'  => __( 'Produk perawatan kulit yang lembut dan aman digunakan.', 'archon-medika' ),
		'icon'  => 'shield',
	),
	array(
		'slug'  => 'perawatan-tubuh',
		'title' => __( 'Perawatan Tubuh', 'archon-medika' ),
		'desc'  => __( 'Kebersihan tubuh, antiseptik, dan perlindungan harian.', 'archon-medika' ),
		'icon'  => 'check',
	),
	array(
		'slug'  => 'ibu-anak',
		'title' => __( 'Ibu & Anak', 'archon-medika' ),
		'desc'  => __( 'Kebutuhan khusus ibu hamil, menyusui, dan buah hati.', 'archon-medika' ),
		'icon'  => 'shield',
	),
	array(
		'slug'  => 'kesehatan-keluarga',
		'title' => __( 'Kesehatan Keluarga', 'archon-medika' ),
		'desc'  => __( 'Perlengkapan P3K dan kebutuhan dasar di rumah.', 'archon-medika' ),
		'icon'  => 'default',
	),
	array(
		'slug'  => 'all',
		'title' => __( 'Produk Kesehatan Lainnya', 'archon-medika' ),
		'desc'  => __( 'Ragam kebutuhan penunjang kesehatan dan kebugaran.', 'archon-medika' ),
		'icon'  => 'bag',
	),
);

$wc_active = class_exists( 'WooCommerce' );
?>
<section id="kategori" class="am-section am-bg-surface" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header">
			<h2 class="am-headline-lg"><?php esc_html_e( 'Temukan Produk Berdasarkan Kebutuhan', 'archon-medika' ); ?></h2>
			<p class="am-body-lg am-muted"><?php esc_html_e( 'Jelajahi berbagai kategori kebutuhan kesehatan Anda.', 'archon-medika' ); ?></p>
		</div>

		<div class="am-grid-4">
			<?php foreach ( $default_categories as $cat ) : ?>
				<?php
				$target_url = '#produk';
				if ( $wc_active && 'all' !== $cat['slug'] ) {
					$term = get_term_by( 'slug', $cat['slug'], 'product_cat' );
					if ( $term && ! is_wp_error( $term ) ) {
						$term_link = get_term_link( $term );
						if ( ! is_wp_error( $term_link ) ) {
							$target_url = $term_link;
						}
					} else {
						$target_url = get_permalink( wc_get_page_id( 'shop' ) );
					}
				} elseif ( $wc_active ) {
					$target_url = get_permalink( wc_get_page_id( 'shop' ) );
				}
				?>
				<a
					href="<?php echo esc_url( $target_url ); ?>"
					data-am-category-filter="<?php echo esc_attr( $cat['title'] ); ?>"
					class="am-card am-category-card"
				>
					<div class="am-icon-box am-icon-box-lg">
						<?php archon_medika_icon( $cat['icon'], 24 ); ?>
					</div>
					<h3 class="am-title-md"><?php echo esc_html( $cat['title'] ); ?></h3>
					<p class="am-body-sm am-muted"><?php echo esc_html( $cat['desc'] ); ?></p>
					<div class="am-card-link">
						<span><?php esc_html_e( 'Jelajahi', 'archon-medika' ); ?></span>
						<?php archon_medika_icon( 'arrow_right', 16 ); ?>
					</div>
				</a>
			<?php endforeach; ?>
		</div>
	</div>
</section>
