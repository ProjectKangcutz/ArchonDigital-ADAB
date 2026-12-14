<?php
/**
 * Archive template for post categories, tags, and dates.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main am-section">
	<div class="am-container am-stack-lg">
		<header class="am-page-header">
			<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
			<?php the_archive_title( '<h1 class="am-headline-lg">', '</h1>' ); ?>
			<?php the_archive_description( '<div class="am-body-lg am-muted">', '</div>' ); ?>
		</header>

		<div class="am-layout-with-sidebar">
			<div class="am-content-area">
				<?php if ( have_posts() ) : ?>
					<div class="am-grid-2">
						<?php
						while ( have_posts() ) :
							the_post();
							get_template_part( 'template-parts/content/content-card' );
						endwhile;
						?>
					</div>
					<div class="am-pagination">
						<?php the_posts_pagination(); ?>
					</div>
				<?php else : ?>
					<?php get_template_part( 'template-parts/content/content-none' ); ?>
				<?php endif; ?>
			</div>
			<?php get_sidebar(); ?>
		</div>
	</div>
</main>
<?php
get_footer();
