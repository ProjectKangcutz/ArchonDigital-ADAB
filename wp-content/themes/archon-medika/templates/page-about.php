<?php
/**
 * Template Name: Tentang Kami — Archon Medika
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

	<?php get_template_part( 'template-parts/home/section-about' ); ?>
	<?php get_template_part( 'template-parts/home/section-trust' ); ?>

	<?php if ( have_posts() ) : ?>
		<section class="am-section am-bg-surface">
			<div class="am-container am-page-container am-prose">
				<?php
				while ( have_posts() ) :
					the_post();
					the_content();
				endwhile;
				?>
			</div>
		</section>
	<?php endif; ?>

	<?php get_template_part( 'template-parts/home/section-final-cta' ); ?>
</main>
<?php
get_footer();
