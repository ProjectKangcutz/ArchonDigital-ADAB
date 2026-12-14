<?php
/**
 * 404 Not Found template.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="am-main am-section">
	<div class="am-container am-404-wrap">
		<div class="am-card am-404-card">
			<span class="am-pill"><?php esc_html_e( '404 • Halaman Tidak Ditemukan', 'archon-medika' ); ?></span>
			<h1 class="am-headline-lg"><?php esc_html_e( 'Halaman yang Anda Cari Tidak Tersedia', 'archon-medika' ); ?></h1>
			<p class="am-body-lg am-muted">
				<?php esc_html_e( 'Halaman mungkin telah dipindahkan atau alamat tautan tidak sesuai. Gunakan pencarian di bawah atau kembali ke beranda.', 'archon-medika' ); ?>
			</p>
			<div class="am-404-actions">
				<?php get_search_form(); ?>
				<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="am-btn am-btn-primary">
					<?php esc_html_e( 'Kembali ke Beranda', 'archon-medika' ); ?>
				</a>
			</div>
		</div>
	</div>
</main>
<?php
get_footer();
