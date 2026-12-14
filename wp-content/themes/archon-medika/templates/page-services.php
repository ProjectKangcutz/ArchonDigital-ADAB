<?php
/**
 * Template Name: Layanan Apotek — Archon Medika
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main">
	<section class="am-section-sm am-bg-section am-border-y">
		<div class="am-container am-stack-sm">
			<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
			<h1 class="am-headline-lg"><?php the_title(); ?></h1>
		</div>
	</section>

	<?php get_template_part( 'template-parts/home/section-trust' ); ?>
	<?php get_template_part( 'template-parts/home/section-how-to-order' ); ?>
	<?php get_template_part( 'template-parts/home/section-service-area' ); ?>
	<?php get_template_part( 'template-parts/home/section-final-cta' ); ?>
</main>
<?php
get_footer();
