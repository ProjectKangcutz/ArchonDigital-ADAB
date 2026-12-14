<?php
/**
 * Sanitization and validation callbacks for Archon Medika.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitize checkbox value to boolean.
 *
 * @param mixed $checked Input value.
 * @return bool
 */
function archon_medika_sanitize_checkbox( $checked ) {
	return ( isset( $checked ) && true === (bool) $checked );
}

/**
 * Sanitize a select control against allowed choices.
 *
 * @param string               $input   Input value.
 * @param WP_Customize_Setting $setting Setting instance.
 * @return string
 */
function archon_medika_sanitize_select( $input, $setting ) {
	$input   = sanitize_key( $input );
	$choices = $setting->manager->get_control( $setting->id )->choices;

	if ( is_array( $choices ) && array_key_exists( $input, $choices ) ) {
		return $input;
	}

	return $setting->default;
}

/**
 * Sanitize Google Maps embed URL safely.
 *
 * @param string $url Raw URL input.
 * @return string
 */
function archon_medika_sanitize_maps_embed_url( $url ) {
	$clean_url = esc_url_raw( trim( (string) $url ), array( 'https' ) );
	if ( empty( $clean_url ) ) {
		return '';
	}

	$parsed = wp_parse_url( $clean_url );
	if ( empty( $parsed['host'] ) ) {
		return '';
	}

	$host          = strtolower( $parsed['host'] );
	$allowed_hosts = array( 'www.google.com', 'maps.google.com', 'google.com' );

	if ( ! in_array( $host, $allowed_hosts, true ) ) {
		return '';
	}

	return $clean_url;
}

/**
 * Sanitize phone / WhatsApp display string.
 *
 * @param string $phone Raw phone string.
 * @return string
 */
function archon_medika_sanitize_phone( $phone ) {
	return preg_replace( '/[^0-9+\-\s()]/', '', sanitize_text_field( (string) $phone ) );
}

/**
 * Sanitize WhatsApp URL or numeric phone to safe wa.me or anchor URL.
 *
 * @param string $value Raw URL or number.
 * @return string
 */
function archon_medika_sanitize_whatsapp_link( $value ) {
	$value = trim( (string) $value );
	if ( empty( $value ) ) {
		return '';
	}

	if ( 0 === strpos( $value, '#' ) ) {
		return sanitize_text_field( $value );
	}

	return esc_url_raw( $value, array( 'https', 'http' ) );
}
