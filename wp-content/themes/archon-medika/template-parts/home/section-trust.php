<?php
/**
 * Homepage Trust & Service Benefit Cards section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$benefits = array(
	array(
		'icon'  => 'shield',
		'title' => __( 'Pelayanan Profesional', 'archon-medika' ),
		'desc'  => __( 'Informasi dan pelayanan sesuai ketentuan kefarmasian.', 'archon-medika' ),
	),
	array(
		'icon'  => 'check',
		'title' => __( 'Produk Berkualitas', 'archon-medika' ),
		'desc'  => __( 'Informasi produk yang jelas dan dapat ditelusuri.', 'archon-medika' ),
	),
	array(
		'icon'  => 'chat',
		'title' => __( 'Mudah Dihubungi', 'archon-medika' ),
		'desc'  => __( 'Dukungan pelanggan melalui WhatsApp.', 'archon-medika' ),
	),
	array(
		'icon'  => 'location',
		'title' => __( 'Lokasi Strategis', 'archon-medika' ),
		'desc'  => __( 'Melayani kebutuhan masyarakat Tangerang.', 'archon-medika' ),
	),
);
?>
<section class="am-section-sm am-bg-section am-border-y">
	<div class="am-container am-grid-4">
		<?php foreach ( $benefits as $item ) : ?>
			<article class="am-card am-trust-card">
				<div class="am-icon-box">
					<?php archon_medika_icon( $item['icon'], 22 ); ?>
				</div>
				<h2 class="am-title-md"><?php echo esc_html( $item['title'] ); ?></h2>
				<p class="am-body-md am-muted"><?php echo esc_html( $item['desc'] ); ?></p>
			</article>
		<?php endforeach; ?>
	</div>
</section>
