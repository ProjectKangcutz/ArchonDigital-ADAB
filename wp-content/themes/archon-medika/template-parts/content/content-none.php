<?php
/**
 * Empty state template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="am-card am-empty-state">
	<h2 class="am-headline-sm"><?php esc_html_e( 'Konten Tidak Ditemukan', 'archon-medika' ); ?></h2>
	<p class="am-body-md am-muted"><?php esc_html_e( 'Maaf, tidak ada hasil yang sesuai dengan pencarian atau arsip ini. Silakan coba kata kunci lain.', 'archon-medika' ); ?></p>
	<div class="am-empty-search">
		<?php get_search_form(); ?>
	</div>
</section>
