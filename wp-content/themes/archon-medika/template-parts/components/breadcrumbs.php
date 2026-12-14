<?php
/**
 * Accessible breadcrumb navigation compatible with Yoast SEO / The SEO Framework or native fallback.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( function_exists( 'yoast_breadcrumb' ) ) {
	yoast_breadcrumb( '<nav class="am-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'archon-medika' ) . '">', '</nav>' );
	return;
}

if ( function_exists( 'woocommerce_breadcrumb' ) && ( is_woocommerce() || is_cart() || is_checkout() || is_account_page() ) ) {
	woocommerce_breadcrumb();
	return;
}
?>
<nav class="am-breadcrumbs" aria-label="<?php esc_attr_e( 'Breadcrumb', 'archon-medika' ); ?>">
	<ol class="am-breadcrumb-list">
		<li><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Beranda', 'archon-medika' ); ?></a></li>
		<?php if ( is_category() || is_single() ) : ?>
			<?php
			$categories = get_the_category();
			if ( ! empty( $categories ) ) :
				?>
				<li aria-hidden="true">/</li>
				<li><a href="<?php echo esc_url( get_category_link( $categories[0]->term_id ) ); ?>"><?php echo esc_html( $categories[0]->name ); ?></a></li>
			<?php endif; ?>
			<?php if ( is_single() ) : ?>
				<li aria-hidden="true">/</li>
				<li aria-current="page"><?php the_title(); ?></li>
			<?php endif; ?>
		<?php elseif ( is_page() ) : ?>
			<li aria-hidden="true">/</li>
			<li aria-current="page"><?php the_title(); ?></li>
		<?php elseif ( is_search() ) : ?>
			<li aria-hidden="true">/</li>
			<li aria-current="page"><?php esc_html_e( 'Hasil Pencarian', 'archon-medika' ); ?></li>
		<?php elseif ( is_archive() ) : ?>
			<li aria-hidden="true">/</li>
			<li aria-current="page"><?php the_archive_title(); ?></li>
		<?php endif; ?>
	</ol>
</nav>
