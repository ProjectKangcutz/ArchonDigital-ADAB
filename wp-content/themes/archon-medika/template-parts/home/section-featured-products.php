<?php
/**
 * Homepage Featured Products section template part.
 * Uses WooCommerce products when active, or graceful illustrative fallback otherwise.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$has_wc   = class_exists( 'WooCommerce' );
$wc_query = null;

if ( $has_wc ) {
	$wc_query = new WP_Query(
		array(
			'post_type'      => 'product',
			'posts_per_page' => 4,
			'post_status'    => 'publish',
		)
	);
}
?>
<section id="produk" class="am-section am-bg-section am-border-y" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header-row">
			<div class="am-section-header">
				<h2 class="am-headline-lg"><?php esc_html_e( 'Produk Pilihan Archon Medika', 'archon-medika' ); ?></h2>
				<p class="am-body-lg am-muted"><?php esc_html_e( 'Pilihan kebutuhan kesehatan untuk menunjang aktivitas sehari-hari.', 'archon-medika' ); ?></p>
			</div>

			<span id="am-product-filter-status" class="am-status-pill">
				<?php
				if ( $has_wc && $wc_query && $wc_query->have_posts() ) {
					esc_html_e( 'Katalog Produk WooCommerce', 'archon-medika' );
				} else {
					esc_html_e( 'Produk & merek demonstrasi (prototipe)', 'archon-medika' );
				}
				?>
			</span>
		</div>

		<?php if ( $has_wc && $wc_query && $wc_query->have_posts() ) : ?>
			<div class="am-grid-4">
				<?php
				while ( $wc_query->have_posts() ) :
					$wc_query->the_post();
					global $product;
					$requires_rx = 'yes' === get_post_meta( get_the_ID(), '_archon_requires_prescription', true );
					$cats        = wc_get_product_category_list( get_the_ID(), ', ' );
					?>
					<article class="am-card am-product-card">
						<div class="am-product-top">
							<a href="<?php the_permalink(); ?>" class="am-product-thumb">
								<?php
								if ( has_post_thumbnail() ) {
									the_post_thumbnail( 'archon-product-square', array( 'loading' => 'lazy' ) );
								} else {
									echo '<img src="' . esc_url( wc_placeholder_img_src() ) . '" alt="' . esc_attr( get_the_title() ) . '" loading="lazy" />';
								}
								?>
							</a>
							<div class="am-product-meta">
								<?php if ( $cats ) : ?>
									<span class="am-label-md am-text-primary"><?php echo wp_kses_post( wp_strip_all_tags( $cats ) ); ?></span>
								<?php endif; ?>
								<h3 class="am-title-md">
									<a href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
								</h3>
							</div>
							<div class="am-product-price-row">
								<span class="am-title-lg tabular-nums"><?php echo $product ? wp_kses_post( $product->get_price_html() ) : ''; ?></span>
								<span class="am-pill-sm">
									<?php echo $requires_rx ? esc_html__( 'Wajib Resep', 'archon-medika' ) : esc_html__( 'Tersedia', 'archon-medika' ); ?>
								</span>
							</div>
						</div>
						<footer class="am-product-actions">
							<a href="<?php the_permalink(); ?>" class="am-btn am-btn-outline am-btn-sm"><?php esc_html_e( 'Detail', 'archon-medika' ); ?></a>
							<?php if ( $requires_rx ) : ?>
								<a href="<?php echo esc_url( archon_medika_get_whatsapp_url( get_the_title() ) ); ?>" class="am-btn am-btn-primary am-btn-sm"><?php esc_html_e( 'Verifikasi', 'archon-medika' ); ?></a>
							<?php elseif ( $product && $product->is_purchasable() && $product->is_in_stock() ) : ?>
								<a href="<?php echo esc_url( $product->add_to_cart_url() ); ?>" data-quantity="1" data-product_id="<?php echo esc_attr( $product->get_id() ); ?>" class="am-btn am-btn-primary am-btn-sm add_to_cart_button ajax_add_to_cart">
									<?php esc_html_e( 'Tambah', 'archon-medika' ); ?>
								</a>
							<?php else : ?>
								<a href="<?php the_permalink(); ?>" class="am-btn am-btn-secondary am-btn-sm"><?php esc_html_e( 'Lihat', 'archon-medika' ); ?></a>
							<?php endif; ?>
						</footer>
					</article>
					<?php
				endwhile;
				wp_reset_postdata();
				?>
			</div>
		<?php else : ?>
			<?php get_template_part( 'template-parts/products/product-card-demo' ); ?>
		<?php endif; ?>
	</div>
</section>
