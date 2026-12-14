<?php
/**
 * Optional WooCommerce integration and pharmacy prescription safeguard.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Display clear admin notice when WooCommerce is not installed/activated.
 */
function archon_medika_woocommerce_missing_notice() {
	if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && ! in_array( $screen->id, array( 'dashboard', 'themes', 'plugins' ), true ) ) {
		return;
	}
	?>
	<div class="notice notice-info is-dismissible">
		<p>
			<strong><?php esc_html_e( 'Archon Medika:', 'archon-medika' ); ?></strong>
			<?php
			esc_html_e(
				'Plugin WooCommerce belum aktif. Tema tetap berfungsi penuh untuk halaman profil dan edukasi, namun fitur katalog produk, keranjang belanja, dan checkout memerlukan plugin resmi gratis WooCommerce.',
				'archon-medika'
			);
			?>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', 'archon_medika_woocommerce_missing_notice' );

if ( ! class_exists( 'WooCommerce' ) ) {
	return;
}

/**
 * Declare WooCommerce support and gallery features.
 */
function archon_medika_woocommerce_setup() {
	add_theme_support(
		'woocommerce',
		array(
			'thumbnail_image_width' => 600,
			'single_image_width'    => 800,
			'product_grid'          => array(
				'default_rows'    => 3,
				'min_rows'        => 1,
				'default_columns' => 4,
				'min_columns'     => 2,
				'max_columns'     => 4,
			),
		)
	);
	add_theme_support( 'wc-product-gallery-zoom' );
	add_theme_support( 'wc-product-gallery-lightbox' );
	add_theme_support( 'wc-product-gallery-slider' );
}
add_action( 'after_setup_theme', 'archon_medika_woocommerce_setup' );

/**
 * Remove default WooCommerce wrappers and use Archon Medika container.
 */
remove_action( 'woocommerce_before_main_content', 'woocommerce_output_content_wrapper', 10 );
remove_action( 'woocommerce_after_main_content', 'woocommerce_output_content_wrapper_end', 10 );

function archon_medika_wc_wrapper_start() {
	echo '<main id="primary" class="am-main am-wc-main"><div class="am-container am-wc-container">';
}
add_action( 'woocommerce_before_main_content', 'archon_medika_wc_wrapper_start', 10 );

function archon_medika_wc_wrapper_end() {
	echo '</div></main>';
}
add_action( 'woocommerce_after_main_content', 'archon_medika_wc_wrapper_end', 10 );

/**
 * Update header cart count fragment during AJAX add-to-cart.
 *
 * @param array $fragments Cart fragments.
 * @return array
 */
function archon_medika_cart_link_fragment( $fragments ) {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return $fragments;
	}

	ob_start();
	?>
	<span id="am-cart-badge" class="am-cart-badge tabular-nums"><?php echo esc_html( WC()->cart->get_cart_contents_count() ); ?></span>
	<?php
	$fragments['#am-cart-badge'] = ob_get_clean();

	return $fragments;
}
add_filter( 'woocommerce_add_to_cart_fragments', 'archon_medika_cart_link_fragment' );

/**
 * Add pharmacy restriction field (Prescription Required) to WooCommerce product General tab.
 */
function archon_medika_add_prescription_product_field() {
	global $post;
	if ( ! $post ) {
		return;
	}

	wp_nonce_field( 'archon_save_prescription_meta', 'archon_prescription_meta_nonce' );

	echo '<div class="options_group">';
	woocommerce_wp_checkbox(
		array(
			'id'          => '_archon_requires_prescription',
			'label'       => esc_html__( 'Memerlukan Resep Dokter', 'archon-medika' ),
			'description' => esc_html__( 'Centang untuk menonaktifkan pembelian langsung dan menampilkan alur verifikasi resep apoteker sesuai regulasi Indonesia.', 'archon-medika' ),
			'value'       => get_post_meta( $post->ID, '_archon_requires_prescription', true ),
		)
	);
	echo '</div>';
}
add_action( 'woocommerce_product_options_general_product_data', 'archon_medika_add_prescription_product_field' );

/**
 * Save prescription verification meta safely.
 *
 * @param int $post_id Product post ID.
 */
function archon_medika_save_prescription_product_field( $post_id ) {
	if (
		! isset( $_POST['archon_prescription_meta_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['archon_prescription_meta_nonce'] ) ), 'archon_save_prescription_meta' )
	) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$requires_rx = isset( $_POST['_archon_requires_prescription'] ) ? 'yes' : 'no';
	update_post_meta( $post_id, '_archon_requires_prescription', $requires_rx );
}
add_action( 'woocommerce_process_product_meta', 'archon_medika_save_prescription_product_field' );

/**
 * Prevent direct online checkout for prescription-restricted medicine.
 *
 * @param bool       $purchasable Whether product can be purchased.
 * @param WC_Product $product     Product object.
 * @return bool
 */
function archon_medika_restrict_prescription_purchase( $purchasable, $product ) {
	if ( $product && 'yes' === get_post_meta( $product->get_id(), '_archon_requires_prescription', true ) ) {
		return false;
	}
	return $purchasable;
}
add_filter( 'woocommerce_is_purchasable', 'archon_medika_restrict_prescription_purchase', 10, 2 );

/**
 * Display pharmacy prescription verification notice on single product page.
 */
function archon_medika_display_prescription_notice() {
	global $product;
	if ( ! $product || 'yes' !== get_post_meta( $product->get_id(), '_archon_requires_prescription', true ) ) {
		return;
	}
	$wa_url = archon_medika_get_whatsapp_url(
		sprintf(
			/* translators: %s: product title */
			__( 'Halo Archon Medika, saya ingin konsultasi verifikasi resep untuk produk: %s', 'archon-medika' ),
			$product->get_name()
		)
	);
	?>
	<div class="am-pharmacy-notice am-rx-notice" role="note">
		<p>
			<strong><?php esc_html_e( 'Perlu Verifikasi Resep Dokter:', 'archon-medika' ); ?></strong>
			<?php esc_html_e( 'Produk ini termasuk obat yang memerlukan verifikasi resep asli dan konsultasi apoteker sesuai peraturan kefarmasian yang berlaku di Indonesia. Pembelian otomatis tidak tersedia.', 'archon-medika' ); ?>
		</p>
		<a class="am-btn am-btn-primary" href="<?php echo esc_url( $wa_url ); ?>">
			<?php esc_html_e( 'Konsultasi & Verifikasi via WhatsApp', 'archon-medika' ); ?>
		</a>
	</div>
	<?php
}
add_action( 'woocommerce_single_product_summary', 'archon_medika_display_prescription_notice', 31 );
