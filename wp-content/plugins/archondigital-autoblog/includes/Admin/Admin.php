<?php
/**
 * Admin wiring: menu registration, asset enqueue (own screens only), and
 * the single Stage 1 state-changing endpoint — a diagnostics re-check
 * guarded by capability + nonce. No other admin-post handlers exist.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public const MENU_SLUG = 'archondigital-autoblog';
	public const NONCE_ACTION = 'adab_diagnostics';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_post_adab_run_diagnostics', array( self::class, 'handle_diagnostics' ) );
		add_action( 'admin_notices', array( self::class, 'show_diagnostics_notice' ) );
	}

	public static function register_menu(): void {
		add_menu_page(
			__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'AutoBlog', 'archondigital-autoblog' ),
			Capabilities::MANAGE_SETTINGS,
			self::MENU_SLUG,
			array( Dashboard::class, 'render' ),
			'dashicons-edit-page',
			58
		);
	}

	/**
	 * Load assets only on this plugin's own screen.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( strpos( $hook_suffix, self::MENU_SLUG ) === false ) {
			return;
		}
		wp_enqueue_style(
			'adab-admin',
			plugins_url( 'assets/css/admin.css', ADAB_PLUGIN_FILE ),
			array(),
			ADAB_VERSION
		);
		wp_enqueue_script(
			'adab-admin',
			plugins_url( 'assets/js/admin.js', ADAB_PLUGIN_FILE ),
			array(),
			ADAB_VERSION,
			true
		);
	}

	/**
	 * Diagnostics re-check: verifies schema + secret manager status and
	 * records the outcome in the log. Capability AND nonce are both
	 * mandatory; failures die with a generic 403 (no internal detail).
	 */
	public static function handle_diagnostics(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'archondigital-autoblog' ),
				esc_html__( 'Forbidden', 'archondigital-autoblog' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::NONCE_ACTION );

		$tables_ok   = Database::all_tables_exist();
		$schema_ok   = ! MigrationManager::needs_migration();
		$secrets     = SecretManager::from_config();
		$secrets_ok  = $secrets->is_available();

		if ( ! $schema_ok ) {
			MigrationManager::run_pending();
			$tables_ok = Database::all_tables_exist();
			$schema_ok = ! MigrationManager::needs_migration();
		}

		Logger::info(
			'admin',
			'Diagnostics re-check executed.',
			array(
				'tables_ok'  => $tables_ok,
				'schema_ok'  => $schema_ok,
				'secrets_ok' => $secrets_ok,
			)
		);

		wp_safe_redirect(
			add_query_arg(
				array( 'adab_diag' => $schema_ok && $tables_ok ? 'ok' : 'warn' ),
				admin_url( 'admin.php?page=' . self::MENU_SLUG )
			)
		);
		exit;
	}

	/**
	 * Whether the current admin request is rendering this plugin's screen.
	 */
	public static function is_plugin_screen(): bool {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( is_object( $screen ) && isset( $screen->id ) ) {
				return $screen->id === 'toplevel_page_' . self::MENU_SLUG
					|| strpos( (string) $screen->id, self::MENU_SLUG ) !== false;
			}
		}

		if ( isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return sanitize_key( wp_unslash( $_GET['page'] ) ) === self::MENU_SLUG; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		return false;
	}

	/**
	 * Whitelisted one-shot notice after the diagnostics redirect.
	 */
	public static function show_diagnostics_notice(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		if ( ! self::is_plugin_screen() ) {
			return;
		}
		if ( ! isset( $_GET['adab_diag'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$result = sanitize_key( wp_unslash( $_GET['adab_diag'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $result === 'ok' ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Diagnostics complete: plugin foundation checks passed.', 'archondigital-autoblog' )
				. '</p></div>';
		} elseif ( $result === 'warn' ) {
			echo '<div class="notice notice-warning is-dismissible"><p>'
				. esc_html__( 'Diagnostics complete with warnings. Review the status cards below.', 'archondigital-autoblog' )
				. '</p></div>';
		}
	}
}
