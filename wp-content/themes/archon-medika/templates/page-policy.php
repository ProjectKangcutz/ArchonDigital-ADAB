<?php
/**
 * Template Name: Halaman Kebijakan & Informasi — Archon Medika
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main am-section">
	<div class="am-container am-page-container">
		<?php
		while ( have_posts() ) :
			the_post();
			?>
			<article id="post-<?php the_ID(); ?>" <?php post_class( 'am-card am-policy-card' ); ?>>
				<header class="am-page-header">
					<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
					<h1 class="am-headline-lg"><?php the_title(); ?></h1>
					<p class="am-body-sm am-muted">
						<?php
						printf(
							/* translators: %s: last modified date */
							esc_html__( 'Terakhir diperbarui: %s', 'archon-medika' ),
							esc_html( get_the_modified_date() )
						);
						?>
					</p>
				</header>

				<div class="am-prose entry-content">
					<?php the_content(); ?>
				</div>
			</article>
			<?php
		endwhile;
		?>
	</div>
</main>
<?php
get_footer();
