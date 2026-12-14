<?php
/**
 * Homepage template rendering modular Archon Medika sections.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main">
	<?php
	$sections = array(
		'archon_show_hero'         => 'template-parts/home/section-hero',
		'archon_show_trust'        => 'template-parts/home/section-trust',
		'archon_show_categories'   => 'template-parts/home/section-categories',
		'archon_show_products'     => 'template-parts/home/section-featured-products',
		'archon_show_promo'        => 'template-parts/home/section-promo',
		'archon_show_about'        => 'template-parts/home/section-about',
		'archon_show_how_to_order' => 'template-parts/home/section-how-to-order',
		'archon_show_service_area' => 'template-parts/home/section-service-area',
		'archon_show_maps'         => 'template-parts/home/section-maps',
		'archon_show_articles'     => 'template-parts/home/section-articles',
		'archon_show_testimonials' => 'template-parts/home/section-testimonials',
		'archon_show_faq'          => 'template-parts/home/section-faq',
		'archon_show_final_cta'    => 'template-parts/home/section-final-cta',
	);

	foreach ( $sections as $option_key => $template_slug ) {
		if ( archon_medika_get_option( $option_key, true ) ) {
			get_template_part( $template_slug );
		}
	}
	?>
</main>
<?php
get_footer();
