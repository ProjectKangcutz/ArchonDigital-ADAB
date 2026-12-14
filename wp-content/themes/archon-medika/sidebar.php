<?php
/**
 * Sidebar widget area template.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sidebar_id = ( class_exists( 'WooCommerce' ) && ( is_shop() || is_product_category() || is_product_tag() ) )
	? 'sidebar-shop'
	: 'sidebar-1';

if ( ! is_active_sidebar( $sidebar_id ) ) {
	return;
}
?>
<aside id="secondary" class="am-sidebar widget-area" aria-label="<?php esc_attr_e( 'Sidebar', 'archon-medika' ); ?>">
	<?php dynamic_sidebar( $sidebar_id ); ?>
</aside>
