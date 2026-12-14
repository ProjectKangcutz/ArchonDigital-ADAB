<?php
/**
 * Standard WordPress page template (supports Privacy Policy, Terms, Shipping, Refund pages).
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
			<article id="post-<?php the_ID(); ?>" <?php post_class( 'am-single-page' ); ?>>
				<header class="am-page-header">
					<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
					<h1 class="am-headline-lg"><?php the_title(); ?></h1>
				</header>

				<div class="am-prose entry-content">
					<?php
					the_content();
					wp_link_pages(
						array(
							'before' => '<div class="page-links">' . esc_html__( 'Halaman:', 'archon-medika' ),
							'after'  => '</div>',
						)
					);
					?>
				</div>
			</article>
			<?php
		endwhile;
		?>
	</div>
</main>
<?php
get_footer();
