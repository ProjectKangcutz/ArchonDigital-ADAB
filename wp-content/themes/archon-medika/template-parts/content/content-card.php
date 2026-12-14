<?php
/**
 * Article card template part for blog archives and homepage queries.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$categories = get_the_category();
$cat_name   = ! empty( $categories ) ? $categories[0]->name : __( 'Edukasi Kesehatan', 'archon-medika' );
?>
<article id="post-<?php the_ID(); ?>" <?php post_class( 'am-card am-article-card' ); ?>>
	<a href="<?php the_permalink(); ?>" class="am-article-thumb">
		<?php if ( has_post_thumbnail() ) : ?>
			<?php the_post_thumbnail( 'archon-article-card', array( 'loading' => 'lazy' ) ); ?>
		<?php else : ?>
			<div class="am-article-artwork">
				<?php archon_medika_icon( 'info', 36 ); ?>
			</div>
		<?php endif; ?>
	</a>
	<div class="am-article-body">
		<div class="am-article-meta">
			<span class="am-pill-sm"><?php echo esc_html( $cat_name ); ?></span>
			<span class="am-body-sm am-muted"><?php echo esc_html( archon_medika_reading_time() ); ?></span>
		</div>
		<h3 class="am-title-lg">
			<a href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
		</h3>
		<p class="am-body-md am-muted"><?php echo esc_html( wp_trim_words( get_the_excerpt(), 22 ) ); ?></p>
		<a href="<?php the_permalink(); ?>" class="am-card-link">
			<span><?php esc_html_e( 'Baca Selengkapnya', 'archon-medika' ); ?></span>
			<?php archon_medika_icon( 'arrow_right', 16 ); ?>
		</a>
	</div>
</article>
