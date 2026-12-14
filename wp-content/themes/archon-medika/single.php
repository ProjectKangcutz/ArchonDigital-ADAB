<?php
/**
 * Single article detail template.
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
			<?php
			while ( have_posts() ) :
				the_post();
				?>
				<article id="post-<?php the_ID(); ?>" <?php post_class( 'am-single-article' ); ?>>
					<header class="am-single-header">
						<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
						<div class="am-article-meta">
							<?php
							$categories = get_the_category();
							if ( ! empty( $categories ) ) :
								?>
								<span class="am-pill-sm"><?php echo esc_html( $categories[0]->name ); ?></span>
							<?php endif; ?>
							<?php archon_medika_posted_on(); ?>
							<span aria-hidden="true">·</span>
							<span class="am-body-sm am-muted"><?php echo esc_html( archon_medika_reading_time() ); ?></span>
						</div>
						<h1 class="am-headline-lg"><?php the_title(); ?></h1>
					</header>

					<?php if ( has_post_thumbnail() ) : ?>
						<div class="am-single-featured-image">
							<?php the_post_thumbnail( 'large' ); ?>
						</div>
					<?php endif; ?>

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

					<div class="am-pharmacy-notice" role="note">
						<span class="am-icon-primary"><?php archon_medika_icon( 'info', 20 ); ?></span>
						<p class="am-body-sm am-text-on-secondary">
							<?php esc_html_e( 'Informasi kesehatan ini bersifat edukatif dan tidak menggantikan konsultasi langsung dengan dokter atau apoteker.', 'archon-medika' ); ?>
						</p>
					</div>

					<footer class="am-single-footer">
						<?php
						the_post_navigation(
							array(
								'prev_text' => '<span class="am-label-md">' . esc_html__( 'Sebelumnya', 'archon-medika' ) . '</span><strong>%title</strong>',
								'next_text' => '<span class="am-label-md">' . esc_html__( 'Berikutnya', 'archon-medika' ) . '</span><strong>%title</strong>',
							)
						);
						?>
					</footer>
				</article>
				<?php
				if ( comments_open() || get_comments_number() ) {
					comments_template();
				}
			endwhile;
			?>
		</div>
		<?php get_sidebar(); ?>
	</div>
</main>
<?php
get_footer();
