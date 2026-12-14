<?php
/**
 * Template Name: Kontak & Lokasi — Archon Medika
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

$contact_status = isset( $_GET['contact_status'] ) ? sanitize_key( wp_unslash( $_GET['contact_status'] ) ) : '';
?>
<main id="primary" class="am-main">
	<section class="am-section-sm am-bg-section am-border-y">
		<div class="am-container am-stack-sm">
			<?php get_template_part( 'template-parts/components/breadcrumbs' ); ?>
			<h1 class="am-headline-lg"><?php the_title(); ?></h1>
		</div>
	</section>

	<?php get_template_part( 'template-parts/home/section-maps' ); ?>

	<section class="am-section am-bg-section am-border-y">
		<div class="am-container am-page-container am-stack-lg">
			<div class="am-section-header">
				<h2 class="am-headline-md"><?php esc_html_e( 'Kirim Pesan ke Tim Apotek', 'archon-medika' ); ?></h2>
				<p class="am-body-md am-muted">
					<?php esc_html_e( 'Sampaikan pertanyaan mengenai ketersediaan produk, layanan pengiriman area Tangerang, atau konsultasi umum.', 'archon-medika' ); ?>
				</p>
			</div>

			<?php if ( 'sent' === $contact_status || 'queued' === $contact_status ) : ?>
				<div class="am-pharmacy-notice" role="status">
					<span class="am-icon-primary"><?php archon_medika_icon( 'check', 20 ); ?></span>
					<p class="am-body-md am-text-on-secondary">
						<?php esc_html_e( 'Terima kasih. Pesan Anda telah diterima dan akan segera ditindaklanjuti oleh tim kami pada jam operasional.', 'archon-medika' ); ?>
					</p>
				</div>
			<?php elseif ( 'invalid' === $contact_status ) : ?>
				<div class="am-pharmacy-notice am-notice-error" role="alert">
					<span class="am-icon-primary"><?php archon_medika_icon( 'info', 20 ); ?></span>
					<p class="am-body-md">
						<?php esc_html_e( 'Mohon lengkapi nama, alamat email yang valid, dan isi pesan Anda.', 'archon-medika' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<div class="am-card am-contact-form-card">
				<?php
				$has_custom_content = false;
				while ( have_posts() ) :
					the_post();
					$raw_content = trim( wp_strip_all_tags( get_the_content() ) );
					if ( ! empty( $raw_content ) || has_shortcode( get_the_content(), 'contact-form-7' ) ) :
						$has_custom_content = true;
						?>
						<div class="am-prose"><?php the_content(); ?></div>
						<?php
					endif;
				endwhile;

				if ( ! $has_custom_content ) :
					?>
					<form method="post" action="" class="am-contact-form">
						<?php wp_nonce_field( 'archon_contact_action', 'archon_contact_nonce' ); ?>
						<p class="screen-reader-text" aria-hidden="true">
							<label for="archon_website_hp"><?php esc_html_e( 'Jangan isi bidang ini', 'archon-medika' ); ?></label>
							<input type="text" name="archon_website_hp" id="archon_website_hp" tabindex="-1" autocomplete="off" />
						</p>

						<div class="am-form-row-2">
							<div class="am-form-field">
								<label for="contact_name" class="am-label-md"><?php esc_html_e( 'Nama Lengkap *', 'archon-medika' ); ?></label>
								<input type="text" id="contact_name" name="contact_name" required class="am-input" />
							</div>
							<div class="am-form-field">
								<label for="contact_email" class="am-label-md"><?php esc_html_e( 'Alamat Email *', 'archon-medika' ); ?></label>
								<input type="email" id="contact_email" name="contact_email" required class="am-input" />
							</div>
						</div>

						<div class="am-form-row-2">
							<div class="am-form-field">
								<label for="contact_phone" class="am-label-md"><?php esc_html_e( 'Nomor WhatsApp / Telepon', 'archon-medika' ); ?></label>
								<input type="tel" id="contact_phone" name="contact_phone" class="am-input" />
							</div>
							<div class="am-form-field">
								<label for="contact_subject" class="am-label-md"><?php esc_html_e( 'Topik', 'archon-medika' ); ?></label>
								<input type="text" id="contact_subject" name="contact_subject" class="am-input" />
							</div>
						</div>

						<div class="am-form-field">
							<label for="contact_message" class="am-label-md"><?php esc_html_e( 'Pesan Anda *', 'archon-medika' ); ?></label>
							<textarea id="contact_message" name="contact_message" rows="5" required class="am-input"></textarea>
						</div>

						<button type="submit" name="archon_contact_submit" value="1" class="am-btn am-btn-primary am-btn-lg">
							<?php esc_html_e( 'Kirim Pesan', 'archon-medika' ); ?>
						</button>
					</form>
				<?php endif; ?>
			</div>
		</div>
	</section>
</main>
<?php
get_footer();
