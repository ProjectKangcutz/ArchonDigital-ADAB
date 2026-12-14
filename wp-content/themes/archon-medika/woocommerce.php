<?php
/**
 * WooCommerce wrapper template for shop, category, and single product pages.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main am-section am-wc-main">
	<div class="am-container am-stack-lg">
		<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
		<?php
		if ( function_exists( 'woocommerce_content' ) ) {
			woocommerce_content();
		}
		?>
	</div>
</main>
<?php
get_footer();
