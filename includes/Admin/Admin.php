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
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public const MENU_SLUG             = 'archondigital-autoblog';
	public const PROVIDERS_SLUG        = 'archondigital-autoblog-providers';
	public const GENERATE_SLUG         = 'archondigital-autoblog-generate';
	public const NONCE_ACTION          = 'adab_diagnostics';
	public const PROVIDERS_SAVE_NONCE  = 'adab_save_providers';
	public const PROVIDERS_TEST_NONCE  = 'adab_test_provider';
	public const PROVIDERS_CLEAR_NONCE = 'adab_clear_provider_key';
	public const GENERATE_NONCE        = 'adab_generate_article';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_post_adab_run_diagnostics', array( self::class, 'handle_diagnostics' ) );
		add_action( 'admin_post_adab_save_providers', array( self::class, 'handle_save_providers' ) );
		add_action( 'admin_post_adab_test_provider', array( self::class, 'handle_test_provider' ) );
		add_action( 'admin_post_adab_clear_provider_key', array( self::class, 'handle_clear_provider_key' ) );
		add_action( 'admin_post_adab_generate_article', array( self::class, 'handle_generate_article' ) );
		add_action( 'add_meta_boxes_post', array( self::class, 'register_draft_meta_box' ) );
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

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Dashboard — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Dashboard', 'archondigital-autoblog' ),
			Capabilities::MANAGE_SETTINGS,
			self::MENU_SLUG,
			array( Dashboard::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'AI Providers — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Providers', 'archondigital-autoblog' ),
			Capabilities::MANAGE_SETTINGS,
			self::PROVIDERS_SLUG,
			array( ProvidersPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Generate Article — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Generate Article', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::GENERATE_SLUG,
			array( GeneratePage::class, 'render' )
		);
	}

	/**
	 * Load assets only on this plugin's own screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if (
			strpos( $hook_suffix, self::MENU_SLUG ) === false
			&& strpos( $hook_suffix, self::PROVIDERS_SLUG ) === false
			&& strpos( $hook_suffix, self::GENERATE_SLUG ) === false
		) {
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
		self::require_settings_capability();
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
	 * Persist provider configurations and optional encrypted API keys.
	 */
	public static function handle_save_providers(): void {
		self::require_settings_capability();
		check_admin_referer( self::PROVIDERS_SAVE_NONCE );

		$registry = new ProviderRegistry();
		$repo     = new ProviderConfigRepository( $registry );

		$raw_active = isset( $_POST['active_provider'] )
			? sanitize_key( wp_unslash( $_POST['active_provider'] ) )
			: 'none';
		$active_target = ( $raw_active !== '' && $raw_active !== 'none' ) ? $raw_active : null;

		$raw_providers = isset( $_POST['providers'] ) && is_array( $_POST['providers'] )
			? wp_unslash( $_POST['providers'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();

		$configs = array();
		foreach ( $registry->all() as $id => $adapter ) {
			$entry = isset( $raw_providers[ $id ] ) && is_array( $raw_providers[ $id ] )
				? $raw_providers[ $id ]
				: array();

			$preset = isset( $entry['model_preset'] ) ? sanitize_text_field( (string) $entry['model_preset'] ) : '';
			$custom = isset( $entry['model_custom'] ) ? sanitize_text_field( (string) $entry['model_custom'] ) : '';
			$direct = isset( $entry['model'] ) ? sanitize_text_field( (string) $entry['model'] ) : '';

			if ( $preset === '__custom__' ) {
				$model = $custom;
			} elseif ( $preset !== '' ) {
				$model = $preset;
			} elseif ( $direct !== '' ) {
				$model = $direct;
			} else {
				$model = $custom !== '' ? $custom : $adapter->default_model();
			}

			$timeout = isset( $entry['timeout_seconds'] )
				? (int) $entry['timeout_seconds']
				: ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS;

			$api_key = isset( $entry['api_key'] ) && is_string( $entry['api_key'] )
				? trim( $entry['api_key'] )
				: '';

			$configs[ $id ] = array(
				'model'           => $model,
				'timeout_seconds' => $timeout,
				'api_key'         => $api_key,
			);
		}

		try {
			$repo->save_all( $active_target, $configs );
			Logger::info(
				'providers',
				'Provider settings saved.',
				array( 'active_provider' => $active_target ?? 'none' )
			);
			self::store_providers_notice(
				'success',
				__( 'Provider settings saved.', 'archondigital-autoblog' )
			);
		} catch ( SecretUnavailableException $e ) {
			Logger::warning( 'providers', 'Provider save blocked: master key unavailable.' );
			self::store_providers_notice(
				'error',
				__( 'Cannot save API key: master key encryption is unavailable. Configure ADAB_MASTER_KEY first.', 'archondigital-autoblog' )
			);
		} catch ( ProviderException $e ) {
			Logger::warning(
				'providers',
				'Provider save validation failed.',
				array( 'error_code' => $e->error_code() )
			);
			self::store_providers_notice( 'error', $e->getMessage() );
		} catch ( \Throwable $e ) {
			Logger::error( 'providers', 'Unexpected failure saving provider settings.' );
			self::store_providers_notice(
				'error',
				__( 'Failed to save provider settings.', 'archondigital-autoblog' )
			);
		} finally {
			foreach ( $configs as $id => $entry ) {
				if ( isset( $configs[ $id ]['api_key'] ) && is_string( $configs[ $id ]['api_key'] ) && $configs[ $id ]['api_key'] !== '' && function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $configs[ $id ]['api_key'] );
				}
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
		exit;
	}

	/**
	 * Execute a bounded server-side connection test for a configured provider.
	 */
	public static function handle_test_provider(): void {
		self::require_settings_capability();
		check_admin_referer( self::PROVIDERS_TEST_NONCE );

		$provider_id = isset( $_POST['provider'] )
			? sanitize_key( wp_unslash( $_POST['provider'] ) )
			: '';

		$registry = new ProviderRegistry();
		$adapter  = $registry->get( $provider_id );
		if ( $adapter === null ) {
			self::store_providers_notice(
				'error',
				__( 'Unsupported provider selected for connection test.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		$repo      = new ProviderConfigRepository( $registry );
		$config    = $repo->get( $provider_id );
		$model     = isset( $config['model'] ) ? (string) $config['model'] : $adapter->default_model();
		$timeout   = ProviderConfigRepository::connection_test_timeout(
			isset( $config['timeout_seconds'] ) ? (int) $config['timeout_seconds'] : ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS
		);
		$plain_key = null;

		try {
			$plain_key = $repo->decrypt_key( $provider_id );
		} catch ( SecretUnavailableException $e ) {
			Logger::warning( 'providers', 'Provider test aborted: master key unavailable.', array( 'provider' => $provider_id ) );
			self::store_providers_notice(
				'error',
				__( 'Cannot decrypt stored API key: master key encryption is unavailable.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		} catch ( SecretDecryptionException $e ) {
			Logger::error( 'providers', 'Provider test aborted: stored key decryption failed.', array( 'provider' => $provider_id ) );
			self::store_providers_notice(
				'error',
				__( 'Stored API key could not be decrypted. Clear the stored key and save a new one.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		if ( ! is_string( $plain_key ) || $plain_key === '' ) {
			self::store_providers_notice(
				'warning',
				__( 'No encrypted API key is stored for this provider yet. Save an API key before testing.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		try {
			$result = $adapter->test_connection( $plain_key, $model, $timeout );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $plain_key );
			}
		}

		$status = $result->ok
			? 'success'
			: ( $result->error_code !== '' ? $result->error_code : 'error' );

		UsageLogger::record(
			array(
				'provider'    => $result->provider,
				'model'       => $result->model,
				'operation'   => 'connection_test',
				'duration_ms' => $result->duration_ms,
				'status'      => $status,
				'tokens_in'   => null,
				'tokens_out'  => null,
				'cost_usd'    => null,
				'job_id'      => null,
				'article_id'  => null,
			)
		);

		Logger::info(
			'providers',
			'Provider connection test executed.',
			array(
				'provider'    => $result->provider,
				'model'       => $result->model,
				'ok'          => $result->ok,
				'http_status' => $result->http_status,
				'duration_ms' => $result->duration_ms,
				'error_code'  => $result->error_code,
			)
		);

		self::store_providers_notice(
			$result->ok ? 'success' : 'error',
			sprintf( '%s (%d ms)', $result->message, $result->duration_ms )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
		exit;
	}

	/**
	 * Explicitly clear a stored encrypted provider API key.
	 */
	public static function handle_clear_provider_key(): void {
		self::require_settings_capability();
		check_admin_referer( self::PROVIDERS_CLEAR_NONCE );

		$provider_id = isset( $_POST['provider'] )
			? sanitize_key( wp_unslash( $_POST['provider'] ) )
			: '';

		$registry = new ProviderRegistry();
		if ( ! $registry->has( $provider_id ) ) {
			self::store_providers_notice(
				'error',
				__( 'Unsupported provider selected.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		$repo = new ProviderConfigRepository( $registry );
		$ok   = $repo->clear_key( $provider_id );

		Logger::info(
			'providers',
			'Stored provider API key cleared.',
			array(
				'provider' => $provider_id,
				'cleared'  => $ok,
			)
		);

		self::store_providers_notice(
			$ok ? 'success' : 'error',
			$ok
				? __( 'Stored API key cleared and provider deactivated.', 'archondigital-autoblog' )
				: __( 'Unable to clear stored API key.', 'archondigital-autoblog' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
		exit;
	}

	/**
	 * Generate a single article and persist as a WordPress Draft (Stage 3).
	 */
	public static function handle_generate_article(): void {
		self::require_content_capability();
		check_admin_referer( self::GENERATE_NONCE );

		$raw_post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		try {
			$request = GenerationRequest::from_array( is_array( $raw_post ) ? $raw_post : array() );
		} catch ( \InvalidArgumentException | ProviderException $e ) {
			self::store_generate_notice( 'error', $e->getMessage() );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::GENERATE_SLUG ) );
			exit;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$result  = ( new GenerationService() )->generate_and_save_draft( $request, $user_id );

		$message = $result['message'];
		if ( $result['ok'] ) {
			if ( ! empty( $result['keyword'] ) ) {
				$message .= ' ' . sprintf(
					/* translators: %s: primary focus keyword */
					__( 'Primary Keyword: %s', 'archondigital-autoblog' ),
					$result['keyword']
				);
			}
			if ( ! $result['deduplicated'] && $result['duration_ms'] > 0 ) {
				$message = sprintf( '%s (%d ms)', $message, $result['duration_ms'] );
			}
		}

		self::store_generate_notice( $result['ok'] ? 'success' : 'error', $message );

		$redirect_args = array( 'page' => self::GENERATE_SLUG );
		if ( ! empty( $result['article_id'] ) ) {
			$redirect_args['article_id'] = (int) $result['article_id'];
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Display stored Primary Keyword in WordPress Edit Draft screen.
	 *
	 * @param \WP_Post|mixed $post Current post object.
	 */
	public static function register_draft_meta_box( $post ): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) || ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		if ( ArticleRepository::get_primary_keyword( (int) $post->ID ) === '' ) {
			return;
		}
		if ( function_exists( 'add_meta_box' ) ) {
			add_meta_box(
				'adab-generation-metadata',
				__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ),
				array( self::class, 'render_draft_meta_box' ),
				'post',
				'side',
				'default'
			);
		}
	}

	/**
	 * Render read-only Primary Keyword metadata box on Edit Draft.
	 *
	 * @param \WP_Post|mixed $post Current post object.
	 */
	public static function render_draft_meta_box( $post ): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) || ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		$keyword = ArticleRepository::get_primary_keyword( (int) $post->ID );
		if ( $keyword === '' ) {
			return;
		}
		echo '<p><strong>' . esc_html__( 'Primary Keyword:', 'archondigital-autoblog' ) . '</strong><br />'
			. '<code>' . esc_html( $keyword ) . '</code></p>';
	}

	/**
	 * Per-user one-shot transient key for Providers page feedback.
	 */
	public static function providers_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_prov_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Generate Article feedback.
	 */
	public static function generate_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_gen_notice_' . $user_id;
	}

	private static function store_providers_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::providers_notice_key(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);
		}
	}

	private static function store_generate_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::generate_notice_key(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);
		}
	}

	private static function require_settings_capability(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'archondigital-autoblog' ),
				esc_html__( 'Forbidden', 'archondigital-autoblog' ),
				array( 'response' => 403 )
			);
		}
	}

	private static function require_content_capability(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'archondigital-autoblog' ),
				esc_html__( 'Forbidden', 'archondigital-autoblog' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Whether the current admin request is rendering this plugin's screen.
	 */
	public static function is_plugin_screen(): bool {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( is_object( $screen ) && isset( $screen->id ) ) {
				return $screen->id === 'toplevel_page_' . self::MENU_SLUG
					|| strpos( (string) $screen->id, self::MENU_SLUG ) !== false
					|| strpos( (string) $screen->id, self::PROVIDERS_SLUG ) !== false
					|| strpos( (string) $screen->id, self::GENERATE_SLUG ) !== false;
			}
		}

		if ( isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $page === self::MENU_SLUG
				|| $page === self::PROVIDERS_SLUG
				|| $page === self::GENERATE_SLUG;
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
