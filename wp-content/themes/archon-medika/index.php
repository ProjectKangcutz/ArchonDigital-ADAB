<?php
/**
 * Main fallback template.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main am-section">
	<div class="am-container am-layout-with-sidebar">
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
</main>
<?php
get_footer();
