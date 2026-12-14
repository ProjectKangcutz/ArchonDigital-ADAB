<?php
/**
 * Template Name: FAQ — Archon Medika
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main">
	<section class="am-section-sm am-bg-surface">
		<div class="am-container am-stack-sm">
			<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
			<h1 class="am-headline-lg"><?php the_title(); ?></h1>
		</div>
	</section>

	<?php get_template_part( 'template-parts/home/section-faq' ); ?>
	<?php get_template_part( 'template-parts/home/section-final-cta' ); ?>
</main>
<?php
get_footer();
