<?php
/**
 * Homepage Final CTA section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wa_url = archon_medika_get_whatsapp_url();
?>
<section class="am-section am-bg-surface" data-reveal>
	<div class="am-container">
		<div class="am-final-cta">
			<div class="am-final-cta-copy">
				<h2 class="am-headline-lg am-text-white"><?php esc_html_e( 'Masih Memiliki Pertanyaan Seputar Kebutuhan Kesehatan?', 'archon-medika' ); ?></h2>
				<p class="am-body-lg am-text-white"><?php esc_html_e( 'Tim Archon Medika siap membantu memberikan informasi mengenai produk dan layanan apotek.', 'archon-medika' ); ?></p>
			</div>
			<a href="<?php echo esc_url( $wa_url ); ?>" class="am-btn am-btn-surface am-btn-lg">
				<?php archon_medika_icon( 'chat', 20 ); ?>
				<span><?php esc_html_e( 'Hubungi Archon Medika', 'archon-medika' ); ?></span>
			</a>
		</div>
	</div>
</section>
