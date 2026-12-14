<?php
/**
 * Homepage FAQ Accordion section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$faqs = array(
	array(
		'q' => __( 'Bagaimana cara memesan produk di Archon Medika?', 'archon-medika' ),
		'a' => __( 'Pilih produk yang Anda butuhkan dari katalog, periksa informasi produk, lalu konfirmasikan pesanan melalui tombol WhatsApp kami.', 'archon-medika' ),
	),
	array(
		'q' => __( 'Bagaimana cara mengetahui ketersediaan produk?', 'archon-medika' ),
		'a' => __( 'Status ketersediaan tertera pada masing-masing kartu produk dan dapat dikonfirmasi langsung kepada tim apotek melalui WhatsApp.', 'archon-medika' ),
	),
	array(
		'q' => __( 'Apakah tersedia layanan pengiriman?', 'archon-medika' ),
		'a' => __( 'Informasi opsi pengambilan di tempat maupun pengiriman untuk area sekitar Tangerang dapat dikonfirmasikan saat pemesanan melalui WhatsApp.', 'archon-medika' ),
	),
	array(
		'q' => __( 'Bagaimana prosedur pembelian obat resep?', 'archon-medika' ),
		'a' => __( 'Pembelian obat keras atau obat resep wajib melalui verifikasi resep dokter asli dan konsultasi kefarmasian sesuai peraturan yang berlaku.', 'archon-medika' ),
	),
	array(
		'q' => __( 'Apa jam operasional Archon Medika?', 'archon-medika' ),
		'a' => __( 'Jam operasional demonstrasi adalah Senin–Sabtu pukul 08:00–21:00 dan Minggu pukul 09:00–17:00.', 'archon-medika' ),
	),
	array(
		'q' => __( 'Bagaimana cara menghubungi apotek?', 'archon-medika' ),
		'a' => __( 'Anda dapat menekan tombol Hubungi Apotek atau ikon WhatsApp yang tersedia di navigasi maupun sudut kanan bawah halaman.', 'archon-medika' ),
	),
);
?>
<section id="faq" class="am-section am-bg-section am-border-y" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header">
			<h2 class="am-headline-lg"><?php esc_html_e( 'Pertanyaan yang Sering Diajukan', 'archon-medika' ); ?></h2>
		</div>

		<div class="am-faq-grid">
			<?php foreach ( $faqs as $idx => $faq ) : ?>
				<details data-faq-item class="am-faq-item" <?php echo 0 === $idx ? 'open' : ''; ?>>
					<summary class="am-faq-summary">
						<span class="am-title-md"><?php echo esc_html( $faq['q'] ); ?></span>
						<span class="faq-plus"><?php archon_medika_icon( 'plus', 20 ); ?></span>
					</summary>
					<div class="am-faq-answer">
						<p class="am-body-md am-muted"><?php echo esc_html( $faq['a'] ); ?></p>
					</div>
				</details>
			<?php endforeach; ?>
		</div>
	</div>
</section>
