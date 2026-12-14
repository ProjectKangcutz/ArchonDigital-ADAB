<?php
/**
 * Demo product cards displayed when WooCommerce is inactive or catalog has no products yet.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$demo_products = array(
	array(
		'name'     => 'Vitamin C 500 mg',
		'brand'    => 'Demo Vita',
		'category' => 'Vitamin & Suplemen',
		'price'    => 'Rp35.000',
		'image'    => ARCHON_MEDIKA_URI . '/assets/images/prod-vitamin-c.jpg',
		'alt'      => __( 'Vitamin C 500 mg merek Demo Vita', 'archon-medika' ),
	),
	array(
		'name'     => 'Digital Thermometer',
		'brand'    => 'Demo Care',
		'category' => 'Alat Kesehatan',
		'price'    => 'Rp45.000',
		'image'    => ARCHON_MEDIKA_URI . '/assets/images/prod-thermometer.jpg',
		'alt'      => __( 'Digital Thermometer merek Demo Care', 'archon-medika' ),
	),
	array(
		'name'     => 'Hand Sanitizer 100 ml',
		'brand'    => 'Demo Hygiene',
		'category' => 'Perawatan Tubuh',
		'price'    => 'Rp18.000',
		'image'    => ARCHON_MEDIKA_URI . '/assets/images/prod-hand-sanitizer.jpg',
		'alt'      => __( 'Hand Sanitizer 100 ml merek Demo Hygiene', 'archon-medika' ),
	),
	array(
		'name'     => 'Medical Face Mask',
		'brand'    => 'Demo Health',
		'category' => 'Alat Kesehatan',
		'price'    => 'Rp25.000',
		'image'    => ARCHON_MEDIKA_URI . '/assets/images/prod-face-mask.jpg',
		'alt'      => __( 'Medical Face Mask merek Demo Health', 'archon-medika' ),
	),
);
?>
<div id="am-product-grid" class="am-grid-4">
	<?php foreach ( $demo_products as $item ) : ?>
		<article
			data-product-card
			data-name="<?php echo esc_attr( $item['name'] ); ?>"
			data-category="<?php echo esc_attr( $item['category'] ); ?>"
			class="am-card am-product-card"
		>
			<div class="am-product-top">
				<div class="am-product-thumb">
					<img src="<?php echo esc_url( $item['image'] ); ?>" alt="<?php echo esc_attr( $item['alt'] ); ?>" loading="lazy" />
				</div>
				<div class="am-product-meta">
					<span class="am-label-md am-text-primary"><?php echo esc_html( $item['category'] ); ?></span>
					<h3 class="am-title-md"><?php echo esc_html( $item['name'] ); ?></h3>
					<p class="am-body-sm am-muted"><?php echo esc_html( $item['brand'] ); ?></p>
				</div>
				<div class="am-product-price-row">
					<span class="am-title-lg tabular-nums"><?php echo esc_html( $item['price'] ); ?></span>
					<span class="am-pill-sm"><?php esc_html_e( 'Tersedia', 'archon-medika' ); ?></span>
				</div>
			</div>
			<footer class="am-product-actions">
				<button
					type="button"
					class="am-btn am-btn-outline am-btn-sm"
					data-am-product-info="<?php echo esc_attr( $item['name'] . ' (' . $item['brand'] . ') — ' . $item['price'] ); ?>"
				>
					<?php esc_html_e( 'Detail', 'archon-medika' ); ?>
				</button>
				<button
					type="button"
					class="am-btn am-btn-primary am-btn-sm"
					data-am-demo-add="<?php echo esc_attr( $item['name'] ); ?>"
				>
					<?php esc_html_e( 'Tambah', 'archon-medika' ); ?>
				</button>
			</footer>
		</article>
	<?php endforeach; ?>
</div>
