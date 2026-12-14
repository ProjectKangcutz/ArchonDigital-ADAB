<?php
/**
 * Theme setup, menus, widget areas, and block editor support.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Configure theme supports and register navigation menus.
 */
function archon_medika_setup() {
	load_theme_textdomain( 'archon-medika', ARCHON_MEDIKA_DIR . '/languages' );

	add_theme_support( 'automatic-feed-links' );
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'align-wide' );
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'editor-styles' );

	add_theme_support(
		'html5',
		array(
			'search-form',
			'comment-form',
			'comment-list',
			'gallery',
			'caption',
			'style',
			'script',
		)
	);

	add_theme_support(
		'custom-logo',
		array(
			'height'      => 80,
			'width'       => 240,
			'flex-width'  => true,
			'flex-height' => true,
		)
	);

	add_theme_support(
		'editor-color-palette',
		array(
			array(
				'name'  => esc_html__( 'Primary Green', 'archon-medika' ),
				'slug'  => 'primary',
				'color' => '#16865B',
			),
			array(
				'name'  => esc_html__( 'Secondary Mint', 'archon-medika' ),
				'slug'  => 'secondary',
				'color' => '#DFF4E9',
			),
			array(
				'name'  => esc_html__( 'Accent Emerald', 'archon-medika' ),
				'slug'  => 'accent',
				'color' => '#34B77A',
			),
			array(
				'name'  => esc_html__( 'Deep Slate', 'archon-medika' ),
				'slug'  => 'dark',
				'color' => '#263746',
			),
			array(
				'name'  => esc_html__( 'Body Muted', 'archon-medika' ),
				'slug'  => 'muted',
				'color' => '#64748B',
			),
			array(
				'name'  => esc_html__( 'Soft Mint Surface', 'archon-medika' ),
				'slug'  => 'surface-section',
				'color' => '#F6FAF8',
			),
		)
	);

	register_nav_menus(
		array(
			'primary'           => esc_html__( 'Primary Navigation', 'archon-medika' ),
			'footer_navigation' => esc_html__( 'Footer Navigation', 'archon-medika' ),
			'footer_categories' => esc_html__( 'Footer Categories', 'archon-medika' ),
			'footer_legal'      => esc_html__( 'Footer Legal Links', 'archon-medika' ),
		)
	);

	add_image_size( 'archon-product-square', 600, 600, true );
	add_image_size( 'archon-article-card', 720, 420, true );
}
add_action( 'after_setup_theme', 'archon_medika_setup' );

/**
 * Set content width global.
 */
function archon_medika_content_width() {
	$GLOBALS['content_width'] = apply_filters( 'archon_medika_content_width', 1280 );
}
add_action( 'after_setup_theme', 'archon_medika_content_width', 0 );

/**
 * Register widget areas for blog and shop sidebars.
 */
function archon_medika_widgets_init() {
	register_sidebar(
		array(
			'name'          => esc_html__( 'Blog & Articles Sidebar', 'archon-medika' ),
			'id'            => 'sidebar-1',
			'description'   => esc_html__( 'Widget area displayed on blog archives and article pages.', 'archon-medika' ),
			'before_widget' => '<section id="%1$s" class="widget am-card %2$s">',
			'after_widget'  => '</section>',
			'before_title'  => '<h2 class="widget-title am-title-md">',
			'after_title'   => '</h2>',
		)
	);

	register_sidebar(
		array(
			'name'          => esc_html__( 'Pharmacy Shop Sidebar', 'archon-medika' ),
			'id'            => 'sidebar-shop',
			'description'   => esc_html__( 'Optional widget area displayed on WooCommerce catalog pages.', 'archon-medika' ),
			'before_widget' => '<section id="%1$s" class="widget am-card %2$s">',
			'after_widget'  => '</section>',
			'before_title'  => '<h2 class="widget-title am-title-md">',
			'after_title'   => '</h2>',
		)
	);
}
add_action( 'widgets_init', 'archon_medika_widgets_init' );
