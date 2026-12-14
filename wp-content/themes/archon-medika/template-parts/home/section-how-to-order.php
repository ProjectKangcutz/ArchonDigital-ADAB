<?php
/**
 * Homepage How to Order section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$steps = array(
	array(
		'num'   => '1',
		'title' => __( 'Pilih Produk', 'archon-medika' ),
		'desc'  => __( 'Temukan produk yang sesuai kebutuhan.', 'archon-medika' ),
	),
	array(
		'num'   => '2',
		'title' => __( 'Periksa Informasi', 'archon-medika' ),
		'desc'  => __( 'Baca informasi produk dan ketersediaan.', 'archon-medika' ),
	),
	array(
		'num'   => '3',
		'title' => __( 'Hubungi Apotek', 'archon-medika' ),
		'desc'  => __( 'Konfirmasikan pesanan melalui WhatsApp.', 'archon-medika' ),
	),
	array(
		'num'   => '4',
		'title' => __( 'Konfirmasi Layanan', 'archon-medika' ),
		'desc'  => __( 'Dapatkan informasi proses pemesanan dan pengiriman.', 'archon-medika' ),
	),
);
?>
<section class="am-section am-bg-surface" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header">
			<h2 class="am-headline-lg"><?php esc_html_e( 'Belanja Kebutuhan Kesehatan Lebih Mudah', 'archon-medika' ); ?></h2>
		</div>

		<div class="am-steps-grid">
			<div aria-hidden="true" class="am-steps-connector"></div>
			<?php foreach ( $steps as $step ) : ?>
				<div class="am-card am-step-card">
					<div class="am-step-number tabular-nums"><?php echo esc_html( $step['num'] ); ?></div>
					<h3 class="am-title-md"><?php echo esc_html( $step['title'] ); ?></h3>
					<p class="am-body-md am-muted"><?php echo esc_html( $step['desc'] ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>

		<div class="am-pharmacy-notice" role="note">
			<span class="am-icon-primary"><?php archon_medika_icon( 'info', 20 ); ?></span>
			<p class="am-body-sm am-text-on-secondary">
				<?php esc_html_e( 'Catatan Kefarmasian: Pembelian obat keras atau obat dengan resep dokter memerlukan verifikasi resep resmi dan konsultasi sesuai prosedur kefarmasian yang berlaku.', 'archon-medika' ); ?>
			</p>
		</div>
	</div>
</section>
