<?php
/**
 * Helper functions and custom form handling for Archon Medika.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retrieve theme option with default fallback.
 *
 * @param string $key     Theme mod key.
 * @param mixed  $default Default fallback value.
 * @return mixed
 */
function archon_medika_get_option( $key, $default = '' ) {
	$value = get_theme_mod( $key, $default );
	if ( is_string( $value ) && '' === trim( $value ) && '' !== $default ) {
		return $default;
	}
	return $value;
}

/**
 * Build WhatsApp contact link or fallback anchor.
 *
 * @param string $prefill Optional prefilled message.
 * @return string
 */
function archon_medika_get_whatsapp_url( $prefill = '' ) {
	$raw_link = trim( (string) archon_medika_get_option( 'archon_whatsapp_url', '#kontak' ) );

	if ( empty( $raw_link ) || '#' === $raw_link[0] ) {
		return '#kontak';
	}

	if ( ! empty( $prefill ) && false !== strpos( $raw_link, 'wa.me' ) ) {
		return add_query_arg( 'text', rawurlencode( $prefill ), $raw_link );
	}

	return $raw_link;
}

/**
 * Add custom body classes based on active features.
 *
 * @param array $classes Existing body classes.
 * @return array
 */
function archon_medika_body_classes( $classes ) {
	$classes[] = 'archon-medika-theme';
	if ( class_exists( 'WooCommerce' ) ) {
		$classes[] = 'has-woocommerce';
	} else {
		$classes[] = 'no-woocommerce';
	}
	return $classes;
}
add_filter( 'body_class', 'archon_medika_body_classes' );

/**
 * Handle native contact form submission safely with nonce and sanitization.
 */
function archon_medika_handle_contact_form() {
	if ( ! isset( $_POST['archon_contact_submit'] ) ) {
		return;
	}

	if (
		! isset( $_POST['archon_contact_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['archon_contact_nonce'] ) ), 'archon_contact_action' )
	) {
		wp_die( esc_html__( 'Verifikasi keamanan gagal. Silakan muat ulang halaman dan coba lagi.', 'archon-medika' ) );
	}

	// Honeypot check against automated spam bots.
	$honeypot = isset( $_POST['archon_website_hp'] ) ? sanitize_text_field( wp_unslash( $_POST['archon_website_hp'] ) ) : '';
	if ( ! empty( $honeypot ) ) {
		return;
	}

	$name    = isset( $_POST['contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_name'] ) ) : '';
	$email   = isset( $_POST['contact_email'] ) ? sanitize_email( wp_unslash( $_POST['contact_email'] ) ) : '';
	$phone   = isset( $_POST['contact_phone'] ) ? archon_medika_sanitize_phone( wp_unslash( $_POST['contact_phone'] ) ) : '';
	$subject = isset( $_POST['contact_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_subject'] ) ) : '';
	$message = isset( $_POST['contact_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['contact_message'] ) ) : '';

	$referer = wp_get_referer() ? wp_get_referer() : home_url( '/' );

	if ( empty( $name ) || ! is_email( $email ) || empty( $message ) ) {
		wp_safe_redirect( add_query_arg( 'contact_status', 'invalid', $referer ) );
		exit;
	}

	$admin_email = sanitize_email( archon_medika_get_option( 'archon_email', get_option( 'admin_email' ) ) );
	if ( ! is_email( $admin_email ) ) {
		$admin_email = get_option( 'admin_email' );
	}

	$mail_subject = sprintf(
		/* translators: 1: site name, 2: subject */
		__( '[%1$s] Pesan Kontak: %2$s', 'archon-medika' ),
		get_bloginfo( 'name' ),
		$subject ? $subject : __( 'Pertanyaan Pelanggan', 'archon-medika' )
	);

	$mail_body = sprintf(
		"Nama: %s\nEmail: %s\nWhatsApp/Telp: %s\n\nPesan:\n%s",
		$name,
		$email,
		$phone,
		$message
	);

	$headers = array(
		'Content-Type: text/plain; charset=UTF-8',
		sprintf( 'Reply-To: %s <%s>', $name, $email ),
	);

	$sent = wp_mail( $admin_email, $mail_subject, $mail_body, $headers );

	wp_safe_redirect( add_query_arg( 'contact_status', $sent ? 'sent' : 'queued', $referer ) );
	exit;
}
add_action( 'template_redirect', 'archon_medika_handle_contact_form' );
