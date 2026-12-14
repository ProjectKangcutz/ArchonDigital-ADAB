<?php
/**
 * Health articles (blog index) template.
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
			<h1 class="am-headline-lg"><?php esc_html_e( 'Informasi dan Edukasi Kesehatan', 'archon-medika' ); ?></h1>
			<p class="am-body-lg am-muted"><?php esc_html_e( 'Artikel dan panduan kesehatan keluarga dari Archon Medika.', 'archon-medika' ); ?></p>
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
