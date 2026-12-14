<?php
/**
 * Search results template.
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
			<h1 class="am-headline-lg">
				<?php
				printf(
					/* translators: %s: search query */
					esc_html__( 'Hasil Pencarian: %s', 'archon-medika' ),
					'<span>' . esc_html( get_search_query() ) . '</span>'
				);
				?>
			</h1>
		</header>

		<?php if ( have_posts() ) : ?>
			<div class="am-grid-3">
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
</main>
<?php
get_footer();
