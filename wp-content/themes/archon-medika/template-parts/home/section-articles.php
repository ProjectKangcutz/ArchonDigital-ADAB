<?php
/**
 * Homepage Health Articles section template part.
 * Queries native WordPress posts when available, falling back cleanly to starter health guides.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$article_query = new WP_Query(
	array(
		'post_type'           => 'post',
		'posts_per_page'      => 3,
		'ignore_sticky_posts' => true,
		'post_status'         => 'publish',
	)
);
?>
<section id="artikel" class="am-section am-bg-section am-border-y" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header-row">
			<div class="am-section-header">
				<h2 class="am-headline-lg"><?php esc_html_e( 'Informasi dan Edukasi Kesehatan', 'archon-medika' ); ?></h2>
				<p class="am-body-lg am-muted"><?php esc_html_e( 'Kenali lebih jauh berbagai informasi kesehatan untuk keluarga.', 'archon-medika' ); ?></p>
			</div>
			<span class="am-body-sm am-muted"><?php esc_html_e( 'Materi edukasi demo — perlu tinjauan tenaga kesehatan sebelum publikasi.', 'archon-medika' ); ?></span>
		</div>

		<?php if ( $article_query->have_posts() ) : ?>
			<div class="am-grid-3">
				<?php
				while ( $article_query->have_posts() ) :
					$article_query->the_post();
					get_template_part( 'template-parts/content/content-card' );
				endwhile;
				wp_reset_postdata();
				?>
			</div>
		<?php else : ?>
			<?php
			$demo_articles = array(
				array(
					'category' => __( 'Edukasi Obat', 'archon-medika' ),
					'title'    => __( 'Cara Menyimpan Obat dengan Benar di Rumah', 'archon-medika' ),
					'excerpt'  => __( 'Panduan praktis menjaga kualitas obat tetap aman dari kelembapan dan paparan sinar matahari.', 'archon-medika' ),
				),
				array(
					'category' => __( 'Vitamin & Nutrisi', 'archon-medika' ),
					'title'    => __( 'Mengenal Vitamin dan Suplemen untuk Kebutuhan Harian', 'archon-medika' ),
					'excerpt'  => __( 'Memahami fungsi dasar vitamin C, D, dan mineral pendamping untuk menunjang aktivitas keluarga.', 'archon-medika' ),
				),
				array(
					'category' => __( 'Alat Kesehatan', 'archon-medika' ),
					'title'    => __( 'Tips Memilih Termometer Digital untuk Keluarga', 'archon-medika' ),
					'excerpt'  => __( 'Hal-hal penting saat memilih alat pengukur suhu tubuh yang nyaman dan mudah dibaca di rumah.', 'archon-medika' ),
				),
			);
			?>
			<div class="am-grid-3">
				<?php foreach ( $demo_articles as $art ) : ?>
					<article class="am-card am-article-card">
						<div class="am-article-artwork">
							<?php archon_medika_icon( 'info', 36 ); ?>
						</div>
						<div class="am-article-body">
							<div class="am-article-meta">
								<span class="am-pill-sm"><?php echo esc_html( $art['category'] ); ?></span>
								<span class="am-body-sm am-muted"><?php esc_html_e( 'Artikel Demo', 'archon-medika' ); ?></span>
							</div>
							<h3 class="am-title-lg"><?php echo esc_html( $art['title'] ); ?></h3>
							<p class="am-body-md am-muted"><?php echo esc_html( $art['excerpt'] ); ?></p>
							<a href="<?php echo esc_url( home_url( '/?s=' . rawurlencode( $art['title'] ) ) ); ?>" class="am-card-link">
								<span><?php esc_html_e( 'Baca Selengkapnya', 'archon-medika' ); ?></span>
								<?php archon_medika_icon( 'arrow_right', 16 ); ?>
							</a>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
</section>
