<?php
/**
 * Homepage Google Maps Integration section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$maps_embed_url = archon_medika_get_option(
	'archon_maps_embed_url',
	'https://www.google.com/maps?q=Cikokol%2C%20Kota%20Tangerang%2C%20Banten%2015117&output=embed'
);
$maps_dir_url   = archon_medika_get_option(
	'archon_maps_directions_url',
	'https://www.google.com/maps/search/?api=1&query=Cikokol%2C+Kota+Tangerang%2C+Banten'
);
$address        = archon_medika_get_option( 'archon_address', __( 'Area Cikokol, Kota Tangerang, Banten 15117', 'archon-medika' ) );
$hours_weekday  = archon_medika_get_option( 'archon_hours_weekday', 'Senin–Sabtu: 08:00–21:00' );
$hours_sunday   = archon_medika_get_option( 'archon_hours_sunday', 'Minggu: 09:00–17:00' );
$wa_display     = archon_medika_get_option( 'archon_whatsapp_display', '+62 800-0000-0000 (Demo)' );
$email          = archon_medika_get_option( 'archon_email', 'halo@archonmedika.example' );
$disclaimer     = archon_medika_get_option(
	'archon_maps_disclaimer',
	__( 'Catatan: Peta menampilkan area umum Cikokol untuk keperluan prototipe, bukan alamat gerai terverifikasi.', 'archon-medika' )
);
?>
<section id="kontak" class="am-section am-bg-surface" data-reveal>
	<div class="am-container am-stack-lg">
		<div class="am-section-header">
			<h2 class="am-headline-lg"><?php esc_html_e( 'Temukan Archon Medika', 'archon-medika' ); ?></h2>
			<p class="am-body-lg am-muted"><?php esc_html_e( 'Lokasi konsep Archon Medika di kawasan Cikokol, Kota Tangerang.', 'archon-medika' ); ?></p>
		</div>

		<div class="am-maps-grid">
			<div class="am-maps-frame">
				<?php if ( ! empty( $maps_embed_url ) ) : ?>
					<iframe
						title="<?php esc_attr_e( 'Peta kawasan Cikokol, Kota Tangerang', 'archon-medika' ); ?>"
						src="<?php echo esc_url( $maps_embed_url ); ?>"
						class="am-maps-iframe"
						loading="lazy"
						referrerpolicy="no-referrer-when-downgrade"
					></iframe>
				<?php endif; ?>
			</div>

			<div class="am-maps-info-card">
				<div class="am-stack-md">
					<div>
						<h3 class="am-headline-sm"><?php echo esc_html( strtoupper( get_bloginfo( 'name' ) ) ); ?></h3>
						<p class="am-body-md am-muted"><?php echo esc_html( $address ); ?></p>
					</div>

					<div class="am-maps-divider-block">
						<span class="am-label-md am-text-primary-hover"><?php esc_html_e( 'Jam Operasional (Demo)', 'archon-medika' ); ?></span>
						<p class="am-body-md tabular-nums"><?php echo esc_html( $hours_weekday ); ?></p>
						<p class="am-body-md tabular-nums"><?php echo esc_html( $hours_sunday ); ?></p>
					</div>

					<div class="am-maps-divider-block">
						<span class="am-label-md am-text-primary-hover"><?php esc_html_e( 'Kontak Informasi', 'archon-medika' ); ?></span>
						<p class="am-body-md tabular-nums"><?php echo esc_html( 'WhatsApp: ' . $wa_display ); ?></p>
						<p class="am-body-md"><?php echo esc_html( 'Email: ' . $email ); ?></p>
					</div>

					<p class="am-body-sm am-muted"><?php echo esc_html( $disclaimer ); ?></p>
				</div>

				<a
					href="<?php echo esc_url( $maps_dir_url ); ?>"
					target="_blank"
					rel="noopener noreferrer"
					class="am-btn am-btn-primary am-btn-lg am-btn-block"
				>
					<?php archon_medika_icon( 'location', 18 ); ?>
					<span><?php esc_html_e( 'Buka Petunjuk Lokasi', 'archon-medika' ); ?></span>
				</a>
			</div>
		</div>
	</div>
</section>
