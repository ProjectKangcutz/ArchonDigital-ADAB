<?php
/**
 * Enqueue scripts, styles, and dynamic theme custom properties.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build Google Fonts URL according to Customizer heading typography setting.
 *
 * @return string
 */
function archon_medika_fonts_url() {
	$heading_font = get_theme_mod( 'archon_heading_font', 'plus-jakarta-sans' );
	$families     = array( 'Inter:wght@400;500;600;700' );

	if ( 'poppins' === $heading_font ) {
		$families[] = 'Poppins:wght@600;700';
	} else {
		$families[] = 'Plus+Jakarta+Sans:wght@600;700;800';
	}

	return add_query_arg(
		array(
			'family'  => implode( '&family=', $families ),
			'display' => 'swap',
		),
		'https://fonts.googleapis.com/css2'
	);
}

/**
 * Enqueue frontend stylesheets and vanilla JavaScript files.
 */
function archon_medika_scripts() {
	wp_enqueue_style(
		'archon-medika-fonts',
		esc_url_raw( archon_medika_fonts_url() ),
		array(),
		null
	);

	wp_enqueue_style(
		'archon-medika-style',
		get_stylesheet_uri(),
		array(),
		ARCHON_MEDIKA_VERSION
	);

	wp_enqueue_style(
		'archon-medika-main',
		ARCHON_MEDIKA_URI . '/assets/css/main.css',
		array( 'archon-medika-fonts' ),
		ARCHON_MEDIKA_VERSION
	);

	wp_enqueue_style(
		'archon-medika-animations',
		ARCHON_MEDIKA_URI . '/assets/css/animations.css',
		array( 'archon-medika-main' ),
		ARCHON_MEDIKA_VERSION
	);

	wp_enqueue_style(
		'archon-medika-responsive',
		ARCHON_MEDIKA_URI . '/assets/css/responsive.css',
		array( 'archon-medika-main' ),
		ARCHON_MEDIKA_VERSION
	);

	// Inject Customizer CSS variables safely.
	$primary_color   = sanitize_hex_color( get_theme_mod( 'archon_primary_color', '#16865B' ) );
	$secondary_color = sanitize_hex_color( get_theme_mod( 'archon_secondary_color', '#DFF4E9' ) );
	$accent_color    = sanitize_hex_color( get_theme_mod( 'archon_accent_color', '#34B77A' ) );
	$heading_font    = get_theme_mod( 'archon_heading_font', 'plus-jakarta-sans' );

	$primary_color   = $primary_color ? $primary_color : '#16865B';
	$secondary_color = $secondary_color ? $secondary_color : '#DFF4E9';
	$accent_color    = $accent_color ? $accent_color : '#34B77A';
	$font_stack      = ( 'poppins' === $heading_font )
		? '"Poppins", "Plus Jakarta Sans", system-ui, sans-serif'
		: '"Plus Jakarta Sans", system-ui, sans-serif';

	$dynamic_css = sprintf(
		':root { --am-primary: %1$s; --am-secondary: %2$s; --am-accent: %3$s; --am-font-display: %4$s; }',
		esc_attr( $primary_color ),
		esc_attr( $secondary_color ),
		esc_attr( $accent_color ),
		$font_stack
	);

	wp_add_inline_style( 'archon-medika-main', $dynamic_css );

	wp_enqueue_script(
		'archon-medika-navigation',
		ARCHON_MEDIKA_URI . '/assets/js/navigation.js',
		array(),
		ARCHON_MEDIKA_VERSION,
		true
	);

	wp_enqueue_script(
		'archon-medika-animations',
		ARCHON_MEDIKA_URI . '/assets/js/animations.js',
		array(),
		ARCHON_MEDIKA_VERSION,
		true
	);

	wp_enqueue_script(
		'archon-medika-main',
		ARCHON_MEDIKA_URI . '/assets/js/main.js',
		array(),
		ARCHON_MEDIKA_VERSION,
		true
	);

	wp_enqueue_script(
		'archon-medika-ecommerce',
		ARCHON_MEDIKA_URI . '/assets/js/ecommerce.js',
		array( 'archon-medika-main' ),
		ARCHON_MEDIKA_VERSION,
		true
	);

	wp_localize_script(
		'archon-medika-main',
		'archonMedikaData',
		array(
			'ajaxUrl'         => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'woocommerceActive' => class_exists( 'WooCommerce' ),
			'i18n'            => array(
				'addedToCart' => esc_html__( 'Produk ditambahkan ke keranjang.', 'archon-medika' ),
				'emptyCart'   => esc_html__( 'Keranjang belanja masih kosong.', 'archon-medika' ),
				'copied'      => esc_html__( 'Informasi disalin.', 'archon-medika' ),
			),
		)
	);

	if ( is_singular() && comments_open() && get_option( 'thread_comments' ) ) {
		wp_enqueue_script( 'comment-reply' );
	}
}
add_action( 'wp_enqueue_scripts', 'archon_medika_scripts' );
