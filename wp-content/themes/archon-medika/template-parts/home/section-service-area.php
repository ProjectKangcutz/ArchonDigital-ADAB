<?php
/**
 * Homepage Local Service Area section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$areas = array(
	'Cikokol',
	'Karawaci',
	'Cipondoh',
	'Tangerang Kota',
	'Modernland',
	'Alam Sutera',
);
?>
<section class="am-section am-bg-section am-border-y" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header">
			<h2 class="am-headline-lg"><?php esc_html_e( 'Melayani Kebutuhan Kesehatan Masyarakat Tangerang', 'archon-medika' ); ?></h2>
			<p class="am-body-lg am-muted"><?php esc_html_e( 'Archon Medika dirancang untuk melayani pelanggan di kawasan Cikokol dan wilayah sekitar Kota Tangerang.', 'archon-medika' ); ?></p>
		</div>

		<div class="am-grid-6">
			<?php foreach ( $areas as $area ) : ?>
				<div class="am-card am-area-card">
					<span class="am-icon-primary"><?php archon_medika_icon( 'location', 20 ); ?></span>
					<span class="am-title-md"><?php echo esc_html( $area ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
</section>
