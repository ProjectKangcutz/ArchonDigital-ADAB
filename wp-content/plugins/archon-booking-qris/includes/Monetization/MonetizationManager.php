<?php
/**
 * Automatic AdSense monetization manager for free release v1.2.
 *
 * @package ArchonDigital\BookingQris\Monetization
 */

namespace ArchonDigital\BookingQris\Monetization;

use ArchonDigital\BookingQris\Admin\MenuPage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates automatic AdSense script loading and whitelisted non-transactional placements.
 */
final class MonetizationManager {

	/**
	 * Google AdSense publisher client ID.
	 *
	 * @var string
	 */
	public const ADSENSE_CLIENT_ID = 'ca-pub-3342037923873560';

	/**
	 * Google AdSense ad unit slot ID.
	 *
	 * @var string
	 */
	public const ADSENSE_SLOT_ID = '4785903602';

	/**
	 * WordPress script handle for AdSense library.
	 *
	 * @var string
	 */
	public const ADSENSE_SCRIPT_HANDLE = 'abq-adsense';

	/**
	 * Google AdSense script source URL.
	 *
	 * @var string
	 */
	public const ADSENSE_SCRIPT_URL = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-3342037923873560';

	/**
	 * Strictly whitelisted non-transactional placement identifiers.
	 *
	 * @var string[]
	 */
	public const ALLOWED_PLACEMENTS = array(
		'admin_dashboard_bottom',
		'frontend_header',
		'frontend_content_bottom',
		'frontend_footer',
		'booking_page_header',
		'booking_page_info',
	);

	/**
	 * Guards against loading the AdSense script more than once per request.
	 *
	 * @var bool
	 */
	private static bool $script_enqueued = false;

	/**
	 * Register automatic non-transactional ad placement and conditional script hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'abq_render_monetization_slot', array( $this, 'handle_render_action' ), 10, 1 );
		add_filter( 'script_loader_tag', array( $this, 'filter_adsense_script_tag' ), 10, 3 );

		if ( is_admin() ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			return;
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_filter( 'the_content', array( $this, 'inject_frontend_content_slots' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_frontend_footer_slot' ), 20 );
	}

	/**
	 * Automatic ads are enabled by default for the free release without any admin settings UI.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		if ( defined( 'ABQ_DISABLE_ADS' ) && ABQ_DISABLE_ADS ) {
			return false;
		}

		return (bool) apply_filters( 'abq_enable_auto_ads', true );
	}

	/**
	 * Check whether a placement identifier belongs to the strictly allowed non-transactional list.
	 *
	 * @param string $placement Placement identifier.
	 * @return bool
	 */
	public static function is_valid_placement( string $placement ): bool {
		return in_array( sanitize_key( $placement ), self::ALLOWED_PLACEMENTS, true );
	}

	/**
	 * Enqueue the Google AdSense script at most once per page when a valid ad unit is present.
	 *
	 * @return void
	 */
	public static function enqueue_adsense_script(): void {
		if ( self::$script_enqueued || ! self::is_enabled() ) {
			return;
		}

		if ( wp_script_is( self::ADSENSE_SCRIPT_HANDLE, 'enqueued' ) || wp_script_is( self::ADSENSE_SCRIPT_HANDLE, 'done' ) ) {
			self::$script_enqueued = true;
			return;
		}

		wp_register_script(
			self::ADSENSE_SCRIPT_HANDLE,
			self::ADSENSE_SCRIPT_URL,
			array(),
			null,
			false
		);

		wp_enqueue_script( self::ADSENSE_SCRIPT_HANDLE );
		self::$script_enqueued = true;
	}

	/**
	 * Conditionally enqueue AdSense script on the main Services dashboard screen only.
	 *
	 * @param string $hook_suffix Current WP Admin screen hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( ! self::is_enabled() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( 'toplevel_page_' . MenuPage::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		self::enqueue_adsense_script();
	}

	/**
	 * Conditionally enqueue AdSense script in the frontend head on singular shortcode pages.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets(): void {
		if ( ! self::is_enabled() || ! is_singular() || ! $this->current_post_has_plugin_shortcode() ) {
			return;
		}

		self::enqueue_adsense_script();
	}

	/**
	 * Add async and crossorigin="anonymous" attributes to the registered AdSense script tag.
	 *
	 * @param string $tag    Rendered script HTML tag.
	 * @param string $handle Registered script handle.
	 * @param string $src    Script source URL.
	 * @return string
	 */
	public function filter_adsense_script_tag( string $tag, string $handle, string $src ): string {
		if ( self::ADSENSE_SCRIPT_HANDLE !== $handle ) {
			return $tag;
		}

		if ( false === stripos( $tag, ' async' ) ) {
			$tag = str_replace( '<script ', '<script async ', $tag );
		}

		if ( false === stripos( $tag, 'crossorigin' ) ) {
			$tag = str_replace( '<script ', '<script crossorigin="anonymous" ', $tag );
		}

		return $tag;
	}

	/**
	 * Action callback to render a whitelisted non-transactional placement.
	 *
	 * @param string $placement Placement identifier.
	 * @return void
	 */
	public function handle_render_action( string $placement ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside SlotRenderer.
		echo SlotRenderer::render( $placement );
	}

	/**
	 * Inject frontend_header and frontend_content_bottom strictly outside plugin shortcode widgets.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function inject_frontend_content_slots( string $content ): string {
		if ( ! self::is_enabled() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		if ( is_feed() || is_embed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $content;
		}

		if ( ! $this->current_post_has_plugin_shortcode() ) {
			return $content;
		}

		$header_html = SlotRenderer::render( 'frontend_header' );
		$bottom_html = SlotRenderer::render( 'frontend_content_bottom' );

		return $header_html . $content . $bottom_html;
	}

	/**
	 * Render frontend_footer slot on singular pages containing plugin shortcodes.
	 *
	 * @return void
	 */
	public function render_frontend_footer_slot(): void {
		if ( ! self::is_enabled() || ! is_singular() || ! $this->current_post_has_plugin_shortcode() ) {
			return;
		}

		if ( is_feed() || is_embed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$html = SlotRenderer::render( 'frontend_footer' );
		if ( '' !== $html ) {
			echo '<div class="abq-monetization-footer-wrap">';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside SlotRenderer.
			echo $html;
			echo '</div>';
		}
	}

	/**
	 * Check whether the active singular post contains any plugin shortcode.
	 *
	 * @return bool
	 */
	private function current_post_has_plugin_shortcode(): bool {
		global $post;
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return false;
		}

		return has_shortcode( $post->post_content, 'archon_booking_form' )
			|| has_shortcode( $post->post_content, 'archon_queue_display' );
	}
}
