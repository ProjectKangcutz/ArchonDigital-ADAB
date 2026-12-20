<?php
/**
 * Admin wiring: menu registration, asset enqueue (own screens only), and
 * the single Stage 1 state-changing endpoint — a diagnostics re-check
 * guarded by capability + nonce. No other admin-post handlers exist.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Bulk\BatchCronDispatcher;
use ArchonDigital\AutoBlog\Bulk\BatchRepository;
use ArchonDigital\AutoBlog\Bulk\BatchService;
use ArchonDigital\AutoBlog\Bulk\BatchWorker;
use ArchonDigital\AutoBlog\Bulk\BulkRequest;
use ArchonDigital\AutoBlog\Bulk\JobRepository;
use ArchonDigital\AutoBlog\Bulk\PreflightChecker;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioService;
use ArchonDigital\AutoBlog\Publishing\PublishingService;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRequest;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisResult;
use ArchonDigital\AutoBlog\SEO\SEOService;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public const MENU_SLUG             = 'archondigital-autoblog';
	public const PROVIDERS_SLUG        = 'archondigital-autoblog-providers';
	public const PROMPT_STUDIO_SLUG    = 'archondigital-autoblog-prompt-studio';
	public const GENERATE_SLUG         = 'archondigital-autoblog-generate';
	public const BULK_SLUG             = 'archondigital-autoblog-bulk';
	public const ARTICLES_SLUG         = 'archondigital-autoblog-articles';
	public const PUBLISHING_SLUG       = 'archondigital-autoblog-publishing';
	public const SEO_SLUG              = 'archondigital-autoblog-seo';
	public const LICENSE_SLUG          = 'archondigital-autoblog-license';
	public const NONCE_ACTION          = 'adab_diagnostics';
	public const PROVIDERS_SAVE_NONCE  = 'adab_save_providers';
	public const PROVIDERS_TEST_NONCE  = 'adab_test_provider';
	public const PROVIDERS_CLEAR_NONCE = 'adab_clear_provider_key';
	public const RESEARCH_SAVE_NONCE   = 'adab_save_research_provider';
	public const RESEARCH_TEST_NONCE   = 'adab_test_research_provider';
	public const RESEARCH_CLEAR_NONCE  = 'adab_clear_research_key';
	public const PROMPT_STUDIO_CREATE_NONCE  = 'adab_prompt_create';
	public const PROMPT_STUDIO_EDIT_NONCE    = 'adab_prompt_edit';
	public const PROMPT_STUDIO_REGEN_NONCE   = 'adab_prompt_regenerate';
	public const PROMPT_STUDIO_APPROVE_NONCE = 'adab_prompt_approve';
	public const PROMPT_STUDIO_ARCHIVE_NONCE = 'adab_prompt_archive';
	public const GENERATE_NONCE        = 'adab_generate_article';
	public const BULK_CREATE_NONCE     = 'adab_create_batch';
	public const BULK_ACTION_NONCE     = 'adab_batch_action';
	public const BULK_AJAX_NONCE       = 'adab_bulk_ajax';
	public const PUBLISHING_SINGLE_NONCE   = 'adab_publish_single';
	public const PUBLISHING_BULK_NONCE     = 'adab_publish_bulk';
	public const PUBLISHING_SETTINGS_NONCE = 'adab_save_publishing_settings';
	public const SEO_ANALYZE_NONCE         = 'adab_seo_analyze';
	public const SEO_APPLY_META_NONCE      = 'adab_seo_apply_meta';
	public const SEO_SETTINGS_NONCE        = 'adab_save_seo_settings';
	public const LICENSE_ACTIVATE_NONCE    = 'adab_activate_license';
	public const LICENSE_DEACTIVATE_NONCE  = 'adab_deactivate_license';
	public const LICENSE_REFRESH_NONCE     = 'adab_refresh_license';
	public const LICENSE_START_TRIAL_NONCE = 'adab_start_trial';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_post_adab_run_diagnostics', array( self::class, 'handle_diagnostics' ) );
		add_action( 'admin_post_adab_save_providers', array( self::class, 'handle_save_providers' ) );
		add_action( 'admin_post_adab_test_provider', array( self::class, 'handle_test_provider' ) );
		add_action( 'admin_post_adab_clear_provider_key', array( self::class, 'handle_clear_provider_key' ) );
		add_action( 'admin_post_adab_save_research_provider', array( self::class, 'handle_save_research_provider' ) );
		add_action( 'admin_post_adab_test_research_provider', array( self::class, 'handle_test_research_provider' ) );
		add_action( 'admin_post_adab_clear_research_key', array( self::class, 'handle_clear_research_key' ) );
		add_action( 'admin_post_adab_prompt_create', array( self::class, 'handle_prompt_create' ) );
		add_action( 'admin_post_adab_prompt_edit', array( self::class, 'handle_prompt_edit' ) );
		add_action( 'admin_post_adab_prompt_regenerate', array( self::class, 'handle_prompt_regenerate' ) );
		add_action( 'admin_post_adab_prompt_approve', array( self::class, 'handle_prompt_approve' ) );
		add_action( 'admin_post_adab_prompt_archive', array( self::class, 'handle_prompt_archive' ) );
		add_action( 'admin_post_adab_generate_article', array( self::class, 'handle_generate_article' ) );
		add_action( 'admin_post_adab_create_batch', array( self::class, 'handle_create_batch' ) );
		add_action( 'admin_post_adab_batch_action', array( self::class, 'handle_batch_action' ) );
		add_action( 'admin_post_adab_publish_single', array( self::class, 'handle_publish_single' ) );
		add_action( 'admin_post_adab_publish_bulk', array( self::class, 'handle_publish_bulk' ) );
		add_action( 'admin_post_adab_save_publishing_settings', array( self::class, 'handle_save_publishing_settings' ) );
		add_action( 'admin_post_adab_seo_analyze', array( self::class, 'handle_seo_analyze' ) );
		add_action( 'admin_post_adab_seo_apply_meta', array( self::class, 'handle_seo_apply_metadata' ) );
		add_action( 'admin_post_adab_save_seo_settings', array( self::class, 'handle_save_seo_settings' ) );
		add_action( 'admin_post_adab_activate_license', array( self::class, 'handle_activate_license' ) );
		add_action( 'admin_post_adab_deactivate_license', array( self::class, 'handle_deactivate_license' ) );
		add_action( 'admin_post_adab_refresh_license', array( self::class, 'handle_refresh_license' ) );
		add_action( 'admin_post_adab_start_trial', array( self::class, 'handle_start_trial' ) );
		add_action( 'wp_ajax_adab_bulk_batch_status', array( self::class, 'ajax_bulk_batch_status' ) );
		add_action( 'wp_ajax_adab_bulk_process_step', array( self::class, 'ajax_bulk_process_step' ) );
		add_action( 'add_meta_boxes_post', array( self::class, 'register_draft_meta_box' ) );
		add_action( 'admin_notices', array( self::class, 'show_diagnostics_notice' ) );

		if ( defined( 'ADAB_PLUGIN_FILE' ) && function_exists( 'plugin_basename' ) ) {
			$basename = plugin_basename( ADAB_PLUGIN_FILE );
			add_filter( 'plugin_action_links_' . $basename, array( self::class, 'filter_plugin_action_links' ) );
			add_filter( 'plugin_row_meta', array( self::class, 'filter_plugin_row_meta' ), 10, 2 );
		}
		add_action( 'admin_head', array( self::class, 'render_menu_icon_style' ) );
	}

	public static function render_menu_icon_style(): void {
		echo '<style>#adminmenu .toplevel_page_' . esc_attr( self::MENU_SLUG ) . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0;border-radius:4px;opacity:.92;}</style>';
	}

	public static function website_url(): string {
		return defined( 'ADAB_WEBSITE_URL' ) && is_string( ADAB_WEBSITE_URL ) && ADAB_WEBSITE_URL !== ''
			? ADAB_WEBSITE_URL
			: 'https://archondigital.web.id/';
	}

	public static function support_url(): string {
		return defined( 'ADAB_SUPPORT_URL' ) && is_string( ADAB_SUPPORT_URL ) && ADAB_SUPPORT_URL !== ''
			? ADAB_SUPPORT_URL
			: self::website_url();
	}

	public static function documentation_url(): string {
		return defined( 'ADAB_DOCUMENTATION_URL' ) && is_string( ADAB_DOCUMENTATION_URL ) && ADAB_DOCUMENTATION_URL !== ''
			? ADAB_DOCUMENTATION_URL
			: self::website_url();
	}

	public static function icon_url( int $size = 128 ): string {
		if ( ! function_exists( 'plugins_url' ) || ! defined( 'ADAB_PLUGIN_FILE' ) ) {
			return '';
		}
		$filename = $size >= 256 ? 'assets/icon-256x256.png' : 'assets/icon-128x128.png';
		return (string) plugins_url( $filename, ADAB_PLUGIN_FILE );
	}

	public static function render_hero( string $title, string $subtitle, string $active_slug = '' ): void {
		$icon_url = self::icon_url( 128 );
		$site_url = self::website_url();
		if ( $active_slug === '' && isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$active_slug = sanitize_key( (string) wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		?>
		<header class="adab-hero">
			<div class="adab-hero-brand">
				<?php if ( $icon_url !== '' ) : ?>
					<img
						src="<?php echo esc_url( $icon_url ); ?>"
						alt="<?php echo esc_attr__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ); ?>"
						class="adab-hero-icon"
						width="48"
						height="48"
					/>
				<?php endif; ?>
				<div class="adab-hero-copy">
					<h1><?php echo esc_html( $title ); ?></h1>
					<p class="adab-hero-sub"><?php echo esc_html( $subtitle ); ?></p>
				</div>
			</div>
			<div class="adab-hero-meta">
				<a href="<?php echo esc_url( $site_url ); ?>" class="adab-hero-link" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html__( 'ArchonDigital Website', 'archondigital-autoblog' ); ?> &nearr;
				</a>
			</div>
		</header>
		<?php self::render_subnav( $active_slug ); ?>
		<?php
	}

	/**
	 * Render capability-scoped navigation tabs linking all 8 AutoBlog admin pages.
	 */
	public static function render_subnav( string $active_slug = '' ): void {
		$can_settings = Capabilities::can( Capabilities::MANAGE_SETTINGS );
		$can_content  = Capabilities::can( Capabilities::MANAGE_CONTENT );
		if ( ! $can_settings && ! $can_content ) {
			return;
		}

		$items = array();
		if ( $can_settings ) {
			$items[] = array( 'slug' => self::MENU_SLUG, 'label' => __( 'Dashboard', 'archondigital-autoblog' ), 'icon' => 'dashboard' );
		}
		if ( $can_content ) {
			$items[] = array( 'slug' => self::PROMPT_STUDIO_SLUG, 'label' => __( 'Prompt Studio', 'archondigital-autoblog' ), 'icon' => 'file' );
			$items[] = array( 'slug' => self::GENERATE_SLUG, 'label' => __( 'Generate', 'archondigital-autoblog' ), 'icon' => 'sparkles' );
			$items[] = array( 'slug' => self::BULK_SLUG, 'label' => __( 'Bulk', 'archondigital-autoblog' ), 'icon' => 'layers' );
			$items[] = array( 'slug' => self::ARTICLES_SLUG, 'label' => __( 'Articles', 'archondigital-autoblog' ), 'icon' => 'file' );
			$items[] = array( 'slug' => self::PUBLISHING_SLUG, 'label' => __( 'Publishing', 'archondigital-autoblog' ), 'icon' => 'calendar' );
			$items[] = array( 'slug' => self::SEO_SLUG, 'label' => __( 'SEO', 'archondigital-autoblog' ), 'icon' => 'search' );
		}
		if ( $can_settings ) {
			$items[] = array( 'slug' => self::PROVIDERS_SLUG, 'label' => __( 'Providers', 'archondigital-autoblog' ), 'icon' => 'key' );
			$items[] = array( 'slug' => self::LICENSE_SLUG, 'label' => __( 'License', 'archondigital-autoblog' ), 'icon' => 'shield' );
		}
		if ( empty( $items ) ) {
			return;
		}
		?>
		<nav class="adab-subnav" aria-label="<?php echo esc_attr__( 'ArchonDigital AutoBlog Navigation', 'archondigital-autoblog' ); ?>">
			<?php foreach ( $items as $item ) : ?>
				<?php
				$is_active = ( $active_slug === $item['slug'] );
				$url       = admin_url( 'admin.php?page=' . $item['slug'] );
				?>
				<a
					href="<?php echo esc_url( $url ); ?>"
					class="adab-subnav-link<?php echo $is_active ? ' is-active' : ''; ?>"
					<?php echo $is_active ? 'aria-current="page"' : ''; ?>
				>
					<?php echo self::svg_icon( $item['icon'], 'adab-subnav-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span><?php echo esc_html( $item['label'] ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Return a safe static inline SVG icon (no external CDN dependencies).
	 */
	public static function svg_icon( string $name, string $class = '' ): string {
		$paths = array(
			'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
			'sparkles'  => '<path d="M12 3l1.9 5.8L20 10.7l-6.1 1.9L12 18.5l-1.9-5.9L4 10.7l6.1-1.9L12 3z"/><path d="M19 3v4M21 5h-4"/>',
			'layers'    => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
			'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="14" y2="17"/>',
			'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
			'search'    => '<circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
			'key'       => '<path d="M21 2l-2 2m-7.6 7.6a5.5 5.5 0 1 1-7.8 7.8 5.5 5.5 0 0 1 7.8-7.8zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
			'shield'    => '<path d="M12 2l7 4v6c0 5-3.5 9.5-7 10-3.5-.5-7-5-7-10V6l7-4z"/><polyline points="9 12 11 14 15 10"/>',
			'check'     => '<polyline points="20 6 9 17 4 12"/>',
			'arrow'     => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
		);
		$inner = $paths[ $name ] ?? $paths['file'];
		$cls   = $class !== '' ? ' class="' . esc_attr( $class ) . '"' : '';
		return '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"' . $cls . '>' . $inner . '</svg>';
	}

	/**
	 * @param mixed $links
	 * @return array<int|string,string>
	 */
	public static function filter_plugin_action_links( $links ): array {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			return $links;
		}
		$dashboard_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
			esc_html__( 'Dashboard', 'archondigital-autoblog' )
		);
		array_unshift( $links, $dashboard_link );
		return $links;
	}

	/**
	 * @param mixed $links
	 * @param mixed $plugin_file
	 * @return array<int|string,string>
	 */
	public static function filter_plugin_row_meta( $links, $plugin_file = '' ): array {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		if ( ! is_string( $plugin_file ) || ! defined( 'ADAB_PLUGIN_FILE' ) || ! function_exists( 'plugin_basename' ) ) {
			return $links;
		}
		if ( $plugin_file !== plugin_basename( ADAB_PLUGIN_FILE ) ) {
			return $links;
		}
		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::documentation_url() ),
			esc_html__( 'Documentation', 'archondigital-autoblog' )
		);
		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::support_url() ),
			esc_html__( 'Support', 'archondigital-autoblog' )
		);
		return $links;
	}

	public static function register_menu(): void {
		$menu_icon = self::icon_url( 128 );
		add_menu_page(
			__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'AutoBlog', 'archondigital-autoblog' ),
			Capabilities::MANAGE_SETTINGS,
			self::MENU_SLUG,
			array( Dashboard::class, 'render' ),
			$menu_icon !== '' ? $menu_icon : 'dashicons-edit-page',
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
			__( 'Prompt Studio — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Prompt Studio', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::PROMPT_STUDIO_SLUG,
			array( PromptStudioPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Generate Article — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Generate Article', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::GENERATE_SLUG,
			array( GeneratePage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Bulk Generate — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Bulk Generate', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::BULK_SLUG,
			array( BulkPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Article Library — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Article Library', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::ARTICLES_SLUG,
			array( ArticlesPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Publishing & Scheduling — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'Publishing & Scheduling', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::PUBLISHING_SLUG,
			array( PublishingPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'SEO Intelligence — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'SEO Intelligence', 'archondigital-autoblog' ),
			Capabilities::MANAGE_CONTENT,
			self::SEO_SLUG,
			array( SEOPage::class, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'License & Edition — ArchonDigital AutoBlog', 'archondigital-autoblog' ),
			__( 'License', 'archondigital-autoblog' ),
			Capabilities::MANAGE_SETTINGS,
			self::LICENSE_SLUG,
			array( LicensePage::class, 'render' )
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
			&& strpos( $hook_suffix, self::PROMPT_STUDIO_SLUG ) === false
			&& strpos( $hook_suffix, self::GENERATE_SLUG ) === false
			&& strpos( $hook_suffix, self::BULK_SLUG ) === false
			&& strpos( $hook_suffix, self::ARTICLES_SLUG ) === false
			&& strpos( $hook_suffix, self::PUBLISHING_SLUG ) === false
			&& strpos( $hook_suffix, self::SEO_SLUG ) === false
			&& strpos( $hook_suffix, self::LICENSE_SLUG ) === false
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
	 * Persist isolated Research provider configuration (Tavily BYOK, depth, max_results).
	 */
	public static function handle_save_research_provider(): void {
		self::require_settings_capability();
		check_admin_referer( self::RESEARCH_SAVE_NONCE );

		$registry    = new ResearchProviderRegistry();
		$repo        = new ResearchConfigRepository( $registry );
		$provider_id = isset( $_POST['research_provider'] )
			? sanitize_key( wp_unslash( $_POST['research_provider'] ) )
			: 'tavily';

		if ( ! $registry->has( $provider_id ) ) {
			self::store_providers_notice(
				'error',
				__( 'Unsupported research provider selected.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		$is_active   = ! empty( $_POST['research_is_active'] );
		$depth       = isset( $_POST['default_search_depth'] )
			? sanitize_key( wp_unslash( $_POST['default_search_depth'] ) )
			: 'basic';
		$max_results = isset( $_POST['default_max_results'] )
			? (int) $_POST['default_max_results']
			: 5;
		$timeout     = isset( $_POST['research_timeout_seconds'] )
			? (int) $_POST['research_timeout_seconds']
			: ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;
		$api_key     = isset( $_POST['research_api_key'] ) && is_string( $_POST['research_api_key'] )
			? trim( (string) wp_unslash( $_POST['research_api_key'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: '';

		try {
			$repo->save(
				$provider_id,
				array(
					'timeout_seconds'      => $timeout,
					'default_search_depth' => $depth,
					'default_max_results'  => $max_results,
					'api_key'              => $api_key,
					'is_active'            => $is_active,
				)
			);

			Logger::info(
				'research',
				'Research provider settings saved.',
				array(
					'provider'  => $provider_id,
					'is_active' => $is_active,
				)
			);
			self::store_providers_notice(
				'success',
				__( 'Research provider settings saved.', 'archondigital-autoblog' )
			);
		} catch ( SecretUnavailableException $e ) {
			Logger::warning( 'research', 'Research provider save blocked: master key unavailable.' );
			self::store_providers_notice(
				'error',
				__( 'Cannot save Tavily API key: master key encryption is unavailable. Configure ADAB_MASTER_KEY first.', 'archondigital-autoblog' )
			);
		} catch ( ProviderException $e ) {
			Logger::warning(
				'research',
				'Research provider save validation failed.',
				array( 'error_code' => $e->error_code() )
			);
			self::store_providers_notice( 'error', $e->getMessage() );
		} catch ( \Throwable $e ) {
			Logger::error( 'research', 'Unexpected failure saving research provider settings.' );
			self::store_providers_notice(
				'error',
				__( 'Failed to save research provider settings.', 'archondigital-autoblog' )
			);
		} finally {
			if ( $api_key !== '' && function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $api_key );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
		exit;
	}

	/**
	 * Execute a bounded server-side connection test for the stored Research provider (Tavily GET /usage).
	 */
	public static function handle_test_research_provider(): void {
		self::require_settings_capability();
		check_admin_referer( self::RESEARCH_TEST_NONCE );

		$provider_id = isset( $_POST['research_provider'] )
			? sanitize_key( wp_unslash( $_POST['research_provider'] ) )
			: 'tavily';

		$registry = new ResearchProviderRegistry();
		$adapter  = $registry->get( $provider_id );
		if ( $adapter === null ) {
			self::store_providers_notice(
				'error',
				__( 'Unsupported research provider selected for connection test.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		$repo      = new ResearchConfigRepository( $registry );
		$config    = $repo->get( $provider_id );
		$timeout   = ResearchConfigRepository::connection_test_timeout(
			isset( $config['timeout_seconds'] ) ? (int) $config['timeout_seconds'] : ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS
		);
		$plain_key = null;

		try {
			$plain_key = $repo->decrypt_key( $provider_id );
		} catch ( SecretUnavailableException $e ) {
			Logger::warning( 'research', 'Research provider test aborted: master key unavailable.', array( 'provider' => $provider_id ) );
			self::store_providers_notice(
				'error',
				__( 'Cannot decrypt stored research API key: master key encryption is unavailable.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		} catch ( SecretDecryptionException $e ) {
			Logger::error( 'research', 'Research provider test aborted: stored key decryption failed.', array( 'provider' => $provider_id ) );
			self::store_providers_notice(
				'error',
				__( 'Stored research API key could not be decrypted. Clear the stored key and save a new one.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		if ( ! is_string( $plain_key ) || $plain_key === '' ) {
			self::store_providers_notice(
				'warning',
				__( 'No encrypted API key is stored for this research provider yet. Save a Tavily API key before testing.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		try {
			$result = $adapter->test_connection( $plain_key, $timeout );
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
				'model'       => null,
				'operation'   => 'research_connection_test',
				'duration_ms' => $result->duration_ms,
				'status'      => $status,
				'tokens_in'   => null,
				'tokens_out'  => null,
				'units'       => null,
				'cost_usd'    => null,
				'job_id'      => null,
				'article_id'  => null,
			)
		);

		Logger::info(
			'research',
			'Research provider connection test executed.',
			array(
				'provider'    => $result->provider,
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
	 * Explicitly clear stored encrypted Research provider API key (name='research' only).
	 */
	public static function handle_clear_research_key(): void {
		self::require_settings_capability();
		check_admin_referer( self::RESEARCH_CLEAR_NONCE );

		$provider_id = isset( $_POST['research_provider'] )
			? sanitize_key( wp_unslash( $_POST['research_provider'] ) )
			: 'tavily';

		$registry = new ResearchProviderRegistry();
		if ( ! $registry->has( $provider_id ) ) {
			self::store_providers_notice(
				'error',
				__( 'Unsupported research provider selected.', 'archondigital-autoblog' )
			);
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
			exit;
		}

		$repo = new ResearchConfigRepository( $registry );
		$ok   = $repo->clear_key( $provider_id );

		Logger::info(
			'research',
			'Stored research provider API key cleared.',
			array(
				'provider' => $provider_id,
				'cleared'  => $ok,
			)
		);

		self::store_providers_notice(
			$ok ? 'success' : 'error',
			$ok
				? __( 'Stored research API key cleared and research provider deactivated.', 'archondigital-autoblog' )
				: __( 'Unable to clear stored research API key.', 'archondigital-autoblog' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROVIDERS_SLUG ) );
		exit;
	}

	/**
	 * Generate a single article and persist as a WordPress Draft (Stage 3/4).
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
			if ( isset( $result['research_mode'] ) && $result['research_mode'] === GenerationRequest::MODE_WEB_RESEARCH && ! empty( $result['source_count'] ) ) {
				$message .= ' ' . sprintf(
					/* translators: %d: validated research source count */
					__( 'Web Research sources: %d', 'archondigital-autoblog' ),
					(int) $result['source_count']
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
	 * Stage 9.10 Prompt Studio: create a new draft prompt (deterministic or AI-assisted).
	 */
	public static function handle_prompt_create(): void {
		self::require_content_capability();
		check_admin_referer( self::PROMPT_STUDIO_CREATE_NONCE );

		$raw_post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		try {
			$request = PromptStudioRequest::from_array( is_array( $raw_post ) ? $raw_post : array() );
		} catch ( \InvalidArgumentException $e ) {
			self::store_prompt_studio_notice( 'error', $e->getMessage() );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROMPT_STUDIO_SLUG ) );
			exit;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$result  = ( new PromptStudioService() )->create_prompt( $request, $user_id );
		self::store_prompt_studio_notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) ( $result['message'] ?? '' ) );

		$args = array( 'page' => self::PROMPT_STUDIO_SLUG );
		if ( ! empty( $result['prompt_id'] ) ) {
			$args['prompt_id'] = (int) $result['prompt_id'];
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Stage 9.10 Prompt Studio: edit prompt text (saves new version and invalidates approval).
	 */
	public static function handle_prompt_edit(): void {
		self::require_content_capability();
		check_admin_referer( self::PROMPT_STUDIO_EDIT_NONCE );

		$prompt_id     = isset( $_POST['prompt_id'] ) ? absint( $_POST['prompt_id'] ) : 0;
		$system_prompt = isset( $_POST['system_prompt'] ) ? (string) wp_unslash( $_POST['system_prompt'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$user_prompt   = isset( $_POST['user_prompt'] ) ? (string) wp_unslash( $_POST['user_prompt'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$change_note   = isset( $_POST['change_note'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['change_note'] ) ) : '';
		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		$result = ( new PromptStudioService() )->edit_prompt( $prompt_id, $system_prompt, $user_prompt, $change_note, $user_id );
		self::store_prompt_studio_notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) ( $result['message'] ?? '' ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::PROMPT_STUDIO_SLUG,
					'prompt_id' => $prompt_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Stage 9.10 Prompt Studio: regenerate prompt version (invalidates approval).
	 */
	public static function handle_prompt_regenerate(): void {
		self::require_content_capability();
		check_admin_referer( self::PROMPT_STUDIO_REGEN_NONCE );

		$prompt_id = isset( $_POST['prompt_id'] ) ? absint( $_POST['prompt_id'] ) : 0;
		$method    = isset( $_POST['generation_method'] ) ? sanitize_key( (string) wp_unslash( $_POST['generation_method'] ) ) : PromptStudioRequest::METHOD_DETERMINISTIC;
		$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		$result = ( new PromptStudioService() )->regenerate_prompt( $prompt_id, $method, $user_id );
		self::store_prompt_studio_notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) ( $result['message'] ?? '' ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::PROMPT_STUDIO_SLUG,
					'prompt_id' => $prompt_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Stage 9.10 Prompt Studio: explicit approval creating an immutable snapshot.
	 */
	public static function handle_prompt_approve(): void {
		self::require_content_capability();
		check_admin_referer( self::PROMPT_STUDIO_APPROVE_NONCE );

		$prompt_id = isset( $_POST['prompt_id'] ) ? absint( $_POST['prompt_id'] ) : 0;
		$version   = isset( $_POST['version_number'] ) ? absint( $_POST['version_number'] ) : 0;
		$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		$result = ( new PromptStudioService() )->approve_prompt( $prompt_id, $version, $user_id );
		self::store_prompt_studio_notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) ( $result['message'] ?? '' ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::PROMPT_STUDIO_SLUG,
					'prompt_id' => $prompt_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Stage 9.10 Prompt Studio: archive prompt record.
	 */
	public static function handle_prompt_archive(): void {
		self::require_content_capability();
		check_admin_referer( self::PROMPT_STUDIO_ARCHIVE_NONCE );

		$prompt_id = isset( $_POST['prompt_id'] ) ? absint( $_POST['prompt_id'] ) : 0;
		$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		$result = ( new PromptStudioService() )->archive_prompt( $prompt_id, $user_id );
		self::store_prompt_studio_notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) ( $result['message'] ?? '' ) );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PROMPT_STUDIO_SLUG ) );
		exit;
	}

	/**
	 * Create a Stage 5 bulk generation batch and queue child jobs.
	 */
	public static function handle_create_batch(): void {
		self::require_content_capability();
		check_admin_referer( self::BULK_CREATE_NONCE );

		$raw_post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		try {
			$request = BulkRequest::from_array( is_array( $raw_post ) ? $raw_post : array() );
		} catch ( \InvalidArgumentException | ProviderException $e ) {
			self::store_bulk_notice( 'error', $e->getMessage() );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::BULK_SLUG ) );
			exit;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$result  = ( new BatchService() )->create_batch( $request, $user_id );

		$message = (string) ( $result['message'] ?? '' );
		if ( ! empty( $result['ok'] ) && ! empty( $result['deduplicated_count'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: count of duplicate keyword lines skipped */
				__( '(%d duplicate keyword lines skipped)', 'archondigital-autoblog' ),
				(int) $result['deduplicated_count']
			);
		}

		self::store_bulk_notice( ! empty( $result['ok'] ) ? 'success' : 'error', $message );

		$redirect_args = array( 'page' => self::BULK_SLUG );
		if ( ! empty( $result['batch_id'] ) ) {
			$redirect_args['batch_id'] = (int) $result['batch_id'];
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Execute Pause, Resume, Cancel, Manual Job Retry, or Step Now on a batch.
	 */
	public static function handle_batch_action(): void {
		self::require_content_capability();
		check_admin_referer( self::BULK_ACTION_NONCE );

		$batch_id     = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		$job_id       = isset( $_POST['job_id'] ) ? absint( $_POST['job_id'] ) : 0;
		$batch_action = isset( $_POST['batch_action'] ) ? sanitize_key( wp_unslash( $_POST['batch_action'] ) ) : '';
		$user_id      = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$service      = new BatchService();

		if ( $batch_id <= 0 ) {
			self::store_bulk_notice( 'error', __( 'Invalid batch selected.', 'archondigital-autoblog' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::BULK_SLUG ) );
			exit;
		}

		$result = array(
			'ok'      => false,
			'message' => __( 'Unsupported batch action.', 'archondigital-autoblog' ),
		);

		switch ( $batch_action ) {
			case 'pause':
				$result = $service->pause_batch( $batch_id, $user_id );
				break;
			case 'resume':
				$result = $service->resume_batch( $batch_id, $user_id );
				break;
			case 'cancel':
				$result = $service->cancel_batch( $batch_id, $user_id );
				break;
			case 'retry_job':
				$result = $service->manual_retry_job( $batch_id, $job_id, $user_id );
				break;
			case 'step_now':
				$auth_err = $service->authorize_batch_access( $batch_id, $user_id );
				if ( $auth_err !== null ) {
					$result = $auth_err;
				} else {
					$step   = ( new BatchWorker() )->process_batch_step( $batch_id, 'manual' );
					$result = array(
						'ok'      => ! empty( $step['ok'] ),
						'message' => sprintf(
							/* translators: %s: step execution status */
							__( 'Step executed: %s', 'archondigital-autoblog' ),
							(string) ( $step['status'] ?? 'done' )
						),
					);
				}
				break;
		}

		self::store_bulk_notice(
			! empty( $result['ok'] ) ? 'success' : 'error',
			(string) ( $result['message'] ?? __( 'Batch action completed.', 'archondigital-autoblog' ) )
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => self::BULK_SLUG,
					'batch_id' => $batch_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Read-only GET AJAX endpoint returning current batch progress and job summary.
	 * Strictly mutates ZERO database or cron state.
	 */
	public static function ajax_bulk_batch_status(): void {
		if ( ! check_ajax_referer( self::BULK_AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'archondigital-autoblog' ) ), 403 );
			return;
		}
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'archondigital-autoblog' ) ), 403 );
			return;
		}

		$batch_id = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$service  = new BatchService();
		$auth_err = $service->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			$code = ( $auth_err['error_code'] ?? '' ) === 'batch_not_found' ? 404 : 403;
			wp_send_json_error( array( 'message' => (string) ( $auth_err['message'] ?? __( 'Forbidden.', 'archondigital-autoblog' ) ) ), $code );
			return;
		}

		$batch_repo = new BatchRepository();
		$job_repo   = new JobRepository();
		$batch      = $batch_repo->find_by_id( $batch_id );
		if ( $batch === null ) {
			wp_send_json_error( array( 'message' => __( 'Batch not found.', 'archondigital-autoblog' ) ), 404 );
			return;
		}

		$jobs_page = isset( $_GET['jpage'] ) ? max( 1, absint( $_GET['jpage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$jobs_data = $job_repo->list_for_batch( $batch_id, $jobs_page, 25 );
		$preflight = ( new BatchWorker() )->evaluate_batch_preflight( $batch );

		$items = array();
		foreach ( $jobs_data['items'] as $job ) {
			$payload  = json_decode( (string) ( $job['payload_json'] ?? '{}' ), true );
			$post_id  = isset( $job['article_post_id'] ) ? (int) $job['article_post_id'] : 0;
			$edit_url = ( $post_id > 0 && function_exists( 'get_edit_post_link' ) ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '';
			$items[]  = array(
				'id'           => (int) $job['id'],
				'keyword'      => is_array( $payload ) && isset( $payload['keyword'] ) ? (string) $payload['keyword'] : '',
				'status'       => (string) $job['status'],
				'attempts'     => (int) $job['attempts'],
				'max_attempts' => (int) $job['max_attempts'],
				'article_title'=> isset( $job['article_title'] ) ? (string) $job['article_title'] : '',
				'edit_url'     => $edit_url,
				'error_code'   => isset( $job['error_code'] ) ? (string) $job['error_code'] : '',
				'last_error'   => isset( $job['last_error'] ) ? (string) $job['last_error'] : '',
			);
		}

		wp_send_json_success(
			array(
				'batch' => array(
					'id'             => (int) $batch['id'],
					'name'           => (string) $batch['name'],
					'status'         => (string) $batch['status'],
					'total_jobs'     => (int) $batch['total_jobs'],
					'completed_jobs' => (int) $batch['completed_jobs'],
					'failed_jobs'    => (int) $batch['failed_jobs'],
					'cancelled_jobs' => (int) $batch['cancelled_jobs'],
					'updated_at'     => (string) $batch['updated_at'],
				),
				'counts'           => $jobs_data['counts'],
				'jobs'             => $items,
				'wp_cron_disabled' => BatchCronDispatcher::is_wp_cron_disabled(),
				'preflight_ok'     => ! empty( $preflight['ok'] ),
				'preflight_verdict'=> (string) ( $preflight['verdict'] ?? 'ok' ),
			)
		);
	}

	/**
	 * POST-only AJAX endpoint executing at most ONE batch job tick.
	 */
	public static function ajax_bulk_process_step(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( $method !== 'POST' ) {
			wp_send_json_error( array( 'message' => __( 'Method not allowed. Use POST.', 'archondigital-autoblog' ) ), 405 );
			return;
		}
		if ( ! check_ajax_referer( self::BULK_AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'archondigital-autoblog' ) ), 403 );
			return;
		}
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'archondigital-autoblog' ) ), 403 );
			return;
		}

		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		$user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$service  = new BatchService();
		$auth_err = $service->authorize_batch_access( $batch_id, $user_id );
		if ( $auth_err !== null ) {
			$code = ( $auth_err['error_code'] ?? '' ) === 'batch_not_found' ? 404 : 403;
			wp_send_json_error( array( 'message' => (string) ( $auth_err['message'] ?? __( 'Forbidden.', 'archondigital-autoblog' ) ) ), $code );
			return;
		}

		$step   = ( new BatchWorker() )->process_batch_step( $batch_id, 'ajax' );
		$batch  = ( new BatchRepository() )->find_by_id( $batch_id );
		$counts = ( new JobRepository() )->list_for_batch( $batch_id, 1, 1 )['counts'] ?? array();

		wp_send_json_success(
			array(
				'step' => array(
					'ok'              => ! empty( $step['ok'] ),
					'status'          => (string) ( $step['status'] ?? '' ),
					'error_code'      => (string) ( $step['error_code'] ?? '' ),
					'shutdown_worker' => ! empty( $step['shutdown_worker'] ),
				),
				'batch' => $batch !== null ? array(
					'id'             => (int) $batch['id'],
					'status'         => (string) $batch['status'],
					'total_jobs'     => (int) $batch['total_jobs'],
					'completed_jobs' => (int) $batch['completed_jobs'],
					'failed_jobs'    => (int) $batch['failed_jobs'],
					'cancelled_jobs' => (int) $batch['cancelled_jobs'],
				) : null,
				'counts' => $counts,
			)
		);
	}

	/**
	 * Execute Single Article Schedule, Reschedule, Cancel Schedule, or Publish Now (Stage 6).
	 */
	public static function handle_publish_single(): void {
		self::require_content_capability();
		check_admin_referer( self::PUBLISHING_SINGLE_NONCE );

		$article_id   = isset( $_POST['article_id'] ) ? absint( $_POST['article_id'] ) : 0;
		$pub_action   = isset( $_POST['pub_action'] ) ? sanitize_key( wp_unslash( $_POST['pub_action'] ) ) : '';
		$scheduled_at = isset( $_POST['scheduled_at'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['scheduled_at'] ) ) : '';
		$confirmed    = ! empty( $_POST['confirm_publish_now'] );
		$user_id      = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$service      = new PublishingService();

		if ( $article_id <= 0 ) {
			self::store_publishing_notice( 'error', __( 'Invalid article selected.', 'archondigital-autoblog' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PUBLISHING_SLUG ) );
			exit;
		}

		$result = array(
			'ok'      => false,
			'message' => __( 'Unsupported publishing action.', 'archondigital-autoblog' ),
		);

		switch ( $pub_action ) {
			case 'schedule':
				$result = $service->schedule_article( $article_id, $scheduled_at, null, $user_id );
				break;
			case 'reschedule':
				$result = $service->reschedule_article( $article_id, $scheduled_at, null, $user_id );
				break;
			case 'cancel_schedule':
				$result = $service->cancel_schedule( $article_id, $user_id );
				break;
			case 'publish_now':
				$result = $service->publish_now( $article_id, $user_id, $confirmed );
				break;
		}

		self::store_publishing_notice(
			! empty( $result['ok'] ) ? 'success' : 'error',
			(string) ( $result['message'] ?? __( 'Publishing action completed.', 'archondigital-autoblog' ) )
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PUBLISHING_SLUG,
					'article_id' => $article_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Preview or execute sequential Bulk Scheduled Publishing on completed Stage 5 jobs.
	 */
	public static function handle_publish_bulk(): void {
		self::require_content_capability();
		check_admin_referer( self::PUBLISHING_BULK_NONCE );

		$raw_job_ids = isset( $_POST['job_ids'] ) && is_array( $_POST['job_ids'] )
			? wp_unslash( $_POST['job_ids'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();
		$job_ids     = array_map( 'absint', $raw_job_ids );
		$start_at    = isset( $_POST['start_at'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['start_at'] ) ) : '';
		$interval    = isset( $_POST['interval_minutes'] ) ? (int) $_POST['interval_minutes'] : PublishingSettings::DEFAULT_INTERVAL_MINS;
		$bulk_mode   = isset( $_POST['bulk_mode'] ) ? sanitize_key( wp_unslash( $_POST['bulk_mode'] ) ) : 'preview';
		$user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$service     = new PublishingService();

		if ( $bulk_mode === 'schedule' ) {
			$result = $service->schedule_bulk_articles( $job_ids, $start_at, $interval, null, $user_id );
			if ( function_exists( 'set_transient' ) ) {
				set_transient( self::publishing_bulk_results_key(), $result, 120 );
			}
			self::store_publishing_notice(
				! empty( $result['ok'] ) ? 'success' : 'error',
				(string) ( $result['message'] ?? __( 'Bulk scheduling finished.', 'archondigital-autoblog' ) )
			);
		} else {
			$preview = $service->preview_bulk_schedule( $job_ids, $start_at, $interval, null, $user_id );
			if ( ! empty( $preview['ok'] ) ) {
				if ( function_exists( 'set_transient' ) ) {
					set_transient( self::publishing_preview_key(), $preview, 120 );
				}
				self::store_publishing_notice(
					'info',
					sprintf(
						/* translators: 1: ready count, 2: blocked count */
						__( 'Schedule preview ready: %1$d passed Quality Gate, %2$d blocked/skipped.', 'archondigital-autoblog' ),
						(int) ( $preview['ready_count'] ?? 0 ),
						(int) ( $preview['blocked_count'] ?? 0 )
					)
				);
			} else {
				self::store_publishing_notice(
					'error',
					(string) ( $preview['message'] ?? __( 'Unable to build schedule preview.', 'archondigital-autoblog' ) )
				);
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PUBLISHING_SLUG ) );
		exit;
	}

	/**
	 * Persist global Stage 6 Publishing & Quality Gate settings (requires manage_adab_settings).
	 */
	public static function handle_save_publishing_settings(): void {
		self::require_settings_capability();
		check_admin_referer( self::PUBLISHING_SETTINGS_NONCE );

		$raw_post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$saved    = PublishingSettings::update(
			array(
				'auto_publish_enabled'          => ! empty( $raw_post['auto_publish_enabled'] ),
				'require_excerpt'               => ! empty( $raw_post['require_excerpt'] ),
				'require_seo_meta'              => ! empty( $raw_post['require_seo_meta'] ),
				'require_category'              => ! empty( $raw_post['require_category'] ),
				'require_research_sources'      => ! empty( $raw_post['require_research_sources'] ),
				'min_content_words'             => isset( $raw_post['min_content_words'] ) ? (int) $raw_post['min_content_words'] : PublishingSettings::DEFAULT_MIN_WORDS,
				'min_title_length'              => isset( $raw_post['min_title_length'] ) ? (int) $raw_post['min_title_length'] : PublishingSettings::DEFAULT_MIN_TITLE_LEN,
				'default_bulk_interval_minutes' => isset( $raw_post['default_bulk_interval_minutes'] ) ? (int) $raw_post['default_bulk_interval_minutes'] : PublishingSettings::DEFAULT_INTERVAL_MINS,
			)
		);

		Logger::info(
			'publishing',
			'Publishing and Quality Gate settings updated.',
			array(
				'auto_publish_enabled' => ! empty( $saved['auto_publish_enabled'] ),
				'min_content_words'    => (int) $saved['min_content_words'],
			)
		);

		self::store_publishing_notice(
			'success',
			! empty( $saved['auto_publish_enabled'] )
				? __( 'Publishing settings saved. Auto-Publish is ON (Quality Gate still mandatory).', 'archondigital-autoblog' )
				: __( 'Publishing settings saved. Manual Draft mode remains active.', 'archondigital-autoblog' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PUBLISHING_SLUG ) );
		exit;
	}

	/**
	 * Execute Stage 7 SEO & Readability analysis on a selected WordPress post/page.
	 */
	public static function handle_seo_analyze(): void {
		self::require_content_capability();
		check_admin_referer( self::SEO_ANALYZE_NONCE );

		$raw_post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		try {
			$request = SEOAnalysisRequest::from_array( is_array( $raw_post ) ? $raw_post : array() );
		} catch ( \InvalidArgumentException $e ) {
			self::store_seo_notice( 'error', $e->getMessage() );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SEO_SLUG ) );
			exit;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$result  = ( new SEOService() )->analyze_post( $request, $user_id );

		if ( empty( $result['ok'] ) ) {
			self::store_seo_notice( 'error', (string) ( $result['message'] ?? __( 'SEO analysis failed.', 'archondigital-autoblog' ) ) );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'    => self::SEO_SLUG,
						'post_id' => $request->post_id,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		if ( isset( $result['result'] ) && $result['result'] instanceof SEOAnalysisResult && function_exists( 'set_transient' ) ) {
			set_transient( self::seo_last_result_key(), $result['result']->to_array(), 600 );
		} elseif ( ! empty( $result['record'] ) && function_exists( 'delete_transient' ) ) {
			delete_transient( self::seo_last_result_key() );
		}

		self::store_seo_notice(
			'success',
			(string) ( $result['message'] ?? __( 'SEO & Readability analysis completed.', 'archondigital-autoblog' ) )
		);

		$redirect_args = array(
			'page'    => self::SEO_SLUG,
			'post_id' => $request->post_id,
		);
		if ( ! empty( $result['analysis_id'] ) ) {
			$redirect_args['analysis_id'] = (int) $result['analysis_id'];
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Explicitly apply SEO metadata suggestions to the resolved external SEO plugin.
	 */
	public static function handle_seo_apply_metadata(): void {
		self::require_content_capability();
		check_admin_referer( self::SEO_APPLY_META_NONCE );

		$post_id        = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$expected_hash  = isset( $_POST['expected_content_hash'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['expected_content_hash'] ) ) : '';
		$language       = isset( $_POST['language'] ) ? sanitize_key( wp_unslash( $_POST['language'] ) ) : 'en';
		$target_kw      = isset( $_POST['target_keyword'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['target_keyword'] ) ) : '';
		$seo_title      = isset( $_POST['seo_title'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['seo_title'] ) ) : '';
		$seo_desc       = isset( $_POST['seo_description'] ) ? sanitize_textarea_field( (string) wp_unslash( $_POST['seo_description'] ) ) : '';
		$focus_keyword  = isset( $_POST['focus_keyword'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['focus_keyword'] ) ) : '';
		$confirm        = ! empty( $_POST['confirm_overwrite'] );
		$user_id        = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( $post_id <= 0 ) {
			self::store_seo_notice( 'error', __( 'Invalid post selected for metadata integration.', 'archondigital-autoblog' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SEO_SLUG ) );
			exit;
		}

		$result = ( new SEOService() )->apply_recommended_metadata(
			$post_id,
			array(
				'seo_title'       => $seo_title,
				'seo_description' => $seo_desc,
				'focus_keyword'   => $focus_keyword,
			),
			$expected_hash,
			$confirm,
			$user_id,
			in_array( $language, SEOAnalysisRequest::LANGUAGES, true ) ? $language : 'en',
			$target_kw
		);

		self::store_seo_notice(
			! empty( $result['ok'] ) ? 'success' : 'error',
			(string) ( $result['message'] ?? __( 'SEO metadata update finished.', 'archondigital-autoblog' ) )
		);

		if ( ! empty( $result['ok'] ) && function_exists( 'delete_transient' ) ) {
			delete_transient( self::seo_last_result_key() );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::SEO_SLUG,
					'post_id' => $post_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Persist global Stage 7 SEO Plugin Integration settings (`manage_adab_settings` required).
	 */
	public static function handle_save_seo_settings(): void {
		self::require_settings_capability();
		check_admin_referer( self::SEO_SETTINGS_NONCE );

		$target = isset( $_POST['target_plugin'] ) ? sanitize_key( wp_unslash( $_POST['target_plugin'] ) ) : 'auto';
		$saved  = SEOService::save_settings( array( 'target_plugin' => $target ) );

		Logger::info(
			'seo',
			'SEO integration settings updated.',
			array( 'target_plugin' => $saved['target_plugin'] )
		);

		self::store_seo_notice(
			'success',
			__( 'SEO plugin integration settings saved.', 'archondigital-autoblog' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SEO_SLUG ) );
		exit;
	}

	/**
	 * Activate, sync, or atomically switch Dual-Channel license provider (`manage_adab_settings` required).
	 * Never logs or persists plaintext license keys or redirects with keys in URL.
	 *
	 * Accepts zero declared parameters so WordPress hook dispatch never triggers a TypeError.
	 */
	public static function handle_activate_license(): void {
		self::dispatch_activate_license();
	}

	/**
	 * Execute the POST-only license activation / Freemius sync handler with optional CLI test overrides.
	 *
	 * @return array<string,mixed>|null Notice summary returned only when CLI tests request no exit.
	 * @throws \LogicException Outside CLI test execution when test overrides are supplied.
	 */
	public static function dispatch_activate_license(
		?LicenseManager $manager_override = null,
		?string $channel_override = null,
		bool $exit_after_redirect = true
	): ?array {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		if ( ( $manager_override !== null || $channel_override !== null || ! $exit_after_redirect ) && ! $is_test_ctx ) {
			throw new \LogicException( 'License activation test overrides are restricted to CLI test execution.' );
		}

		self::require_settings_capability();
		check_admin_referer( self::LICENSE_ACTIVATE_NONCE );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( $method !== 'POST' ) {
			wp_die(
				esc_html__( 'Method not allowed. Use POST.', 'archondigital-autoblog' ),
				esc_html__( 'Method Not Allowed', 'archondigital-autoblog' ),
				array( 'response' => 405 )
			);
		}

		$channel = self::resolve_validated_channel( $channel_override, $is_test_ctx );
		if ( $channel === null ) {
			return self::reject_invalid_channel_post( $exit_after_redirect, $is_test_ctx );
		}

		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$provider = LicenseStatus::migrate_legacy_provider( $provider );
		$raw_key  = isset( $_POST['license_key'] ) && is_string( $_POST['license_key'] )
			? trim( sanitize_text_field( (string) wp_unslash( $_POST['license_key'] ) ) )
			: '';

		$notice_type    = 'error';
		$notice_message = '';
		$result         = null;

		try {
			if ( ! in_array( $provider, LicenseStatus::ACTIVE_PROVIDERS, true ) ) {
				$notice_message = __( 'Unsupported license provider selected.', 'archondigital-autoblog' );
			} elseif ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL && $channel !== UpdateGuard::CHANNEL_INDONESIA_PRO ) {
				$notice_message = __( 'ArchonDigital (IDR) license activation is only available on the Indonesia Pro distribution channel.', 'archondigital-autoblog' );
			} elseif ( $provider === LicenseStatus::PROVIDER_FREEMIUS ) {
				if ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
					$notice_message = __( 'Freemius provider is isolated on the Indonesia Pro channel. Use an ArchonDigital license key instead.', 'archondigital-autoblog' );
				} elseif ( $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
					$notice_message = __( 'Freemius license activation and sync are only available on the Global Pro distribution channel.', 'archondigital-autoblog' );
				} elseif ( $raw_key !== '' ) {
					$notice_message = __( 'Freemius license keys cannot be activated through the raw key form. Use Freemius Connect or Freemius Account on this page to activate natively, then click Sync Freemius License Status.', 'archondigital-autoblog' );
				} else {
					$manager        = ( $manager_override !== null && $is_test_ctx )
						? $manager_override
						: LicenseManager::create_default();
					$protected_prev = $manager->is_previous_provider_protected();
					$fm_provider    = $manager->get_provider( LicenseStatus::PROVIDER_FREEMIUS );

					if ( $fm_provider instanceof FreemiusLicenseProvider ) {
						// Step A: Synchronize SDK cache with remote Freemius API without mutating repository/tokens.
						$sync_info   = $fm_provider->synchronize_sdk();
						$sync_status = (string) ( $sync_info['sync_status'] ?? 'remote_failed' );

						if ( in_array( $sync_status, array( 'sdk_unavailable', 'channel_invalid' ), true ) ) {
							$notice_type    = 'error';
							$notice_message = (string) ( $sync_info['message'] ?? __( 'Freemius SDK is unavailable on this channel.', 'archondigital-autoblog' ) );
						} elseif ( $sync_status === 'remote_failed' ) {
							$notice_type    = 'error';
							$notice_message = __( 'Freemius remote license synchronization failed; existing license state was preserved.', 'archondigital-autoblog' );
						} elseif ( $sync_status === 'unverified_local' ) {
							// SDK 2.13.5 may return cached array data after API errors without observable HTTP proof.
							// Preserve existing state & entitlement and never claim Sync successful.
							$notice_type    = 'warning';
							$notice_message = __( 'Status checked from local SDK data; remote Freemius sync could not be verified. Existing license state was preserved.', 'archondigital-autoblog' );
						} else {
							// Step B: Read & strictly verify SDK snapshot without mutating storage.
							$snapshot         = $fm_provider->read_verified_snapshot( 'validate' );
							$snap_status      = LicenseStatus::normalize_status( (string) ( $snapshot['status'] ?? LicenseStatus::FREE ) );
							$is_paid_verified = ! empty( $snapshot['ok'] ) && LicenseStatus::is_entitling_status( $snap_status );

							// Step C: Apply provider state safely.
							if ( $protected_prev ) {
								if ( $is_paid_verified ) {
									$result     = $manager->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
									$res_status = LicenseStatus::normalize_status( (string) ( $result['status'] ?? LicenseStatus::FREE ) );
									if ( ! empty( $result['ok'] ) && LicenseStatus::is_entitling_status( $res_status ) ) {
										if ( ! empty( $result['background_validation_active'] ) ) {
											LicenseCronScheduler::ensure_scheduled();
										}
										$notice_type    = ! empty( $result['token_storage_warning'] ) ? 'warning' : 'success';
										$notice_message = (string) ( $result['message'] ?? __( 'Freemius license synchronized.', 'archondigital-autoblog' ) );
									} else {
										$notice_type    = 'error';
										$notice_message = (string) ( $result['message'] ?? __( 'Freemius license synchronization failed; existing license state was preserved.', 'archondigital-autoblog' ) );
									}
								} else {
									$notice_type    = ( $sync_status === 'unregistered' || $sync_status === 'no_user' || ( ! empty( $snapshot['ok'] ) && $snap_status === LicenseStatus::FREE ) )
										? 'info'
										: 'warning';
									$notice_message = __( 'No verified paid or trial Freemius license was found; your existing license state was preserved.', 'archondigital-autoblog' );
								}
							} else {
								$result     = $manager->refresh_status( LicenseStatus::PROVIDER_FREEMIUS );
								$res_status = LicenseStatus::normalize_status( (string) ( $result['status'] ?? LicenseStatus::FREE ) );
								if (
									! empty( $result['ok'] )
									&& LicenseStatus::is_entitling_status( $res_status )
									&& ! empty( $result['background_validation_active'] )
								) {
									LicenseCronScheduler::ensure_scheduled();
								}

								if ( ! empty( $result['ok'] ) ) {
									if ( LicenseStatus::is_entitling_status( $res_status ) ) {
										$notice_type    = ! empty( $result['token_storage_warning'] ) ? 'warning' : 'success';
										$notice_message = (string) ( $result['message'] ?? __( 'Freemius license synchronized.', 'archondigital-autoblog' ) );
									} else {
										$notice_type    = 'info';
										$notice_message = __( 'Freemius sync complete: site is currently on the Free plan (no active paid license or trial found). Use Freemius Connect / Account to activate a license or start the 30-day cardless trial.', 'archondigital-autoblog' );
									}
								} else {
									$notice_type    = 'error';
									$notice_message = (string) ( $result['message'] ?? __( 'Freemius license synchronization failed.', 'archondigital-autoblog' ) );
								}
							}
						}
					} else {
						$notice_message = __( 'Freemius license provider is unavailable.', 'archondigital-autoblog' );
					}
				}
			} elseif ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL && $raw_key === '' ) {
				$notice_message = __( 'Please enter an ArchonDigital license key.', 'archondigital-autoblog' );
			} else {
				$manager = ( $manager_override !== null && $is_test_ctx )
					? $manager_override
					: LicenseManager::create_default();
				$result  = $manager->switch_provider(
					$provider,
					array(
						'license_key' => $raw_key,
					)
				);

				if ( ! empty( $result['ok'] ) && ! empty( $result['background_validation_active'] ) ) {
					LicenseCronScheduler::ensure_scheduled();
				}

				$notice_type = 'error';
				if ( ! empty( $result['ok'] ) ) {
					$notice_type = ! empty( $result['token_storage_warning'] ) ? 'warning' : 'success';
				}
				$notice_message = (string) ( $result['message'] ?? __( 'License check completed.', 'archondigital-autoblog' ) );
			}
		} finally {
			if ( $raw_key !== '' && function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $raw_key );
			}
		}

		self::store_license_notice( $notice_type, $notice_message );

		if ( ! $exit_after_redirect && $is_test_ctx ) {
			return array(
				'notice_type' => $notice_type,
				'message'     => $notice_message,
				'result'      => $result,
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
		exit;
	}

	/**
	 * Deactivate the active license and revert to Free (`manage_adab_settings` required).
	 *
	 * Accepts zero declared parameters so WordPress hook dispatch never triggers a TypeError.
	 */
	public static function handle_deactivate_license(): void {
		self::dispatch_deactivate_license();
	}

	/**
	 * Execute the POST-only license deactivation handler with optional CLI test overrides.
	 *
	 * @return array<string,mixed>|null Notice summary returned only when CLI tests request no exit.
	 * @throws \LogicException Outside CLI test execution when test overrides are supplied.
	 */
	public static function dispatch_deactivate_license(
		?LicenseManager $manager_override = null,
		?string $channel_override = null,
		bool $exit_after_redirect = true
	): ?array {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		if ( ( $manager_override !== null || $channel_override !== null || ! $exit_after_redirect ) && ! $is_test_ctx ) {
			throw new \LogicException( 'License deactivation test overrides are restricted to CLI test execution.' );
		}

		self::require_settings_capability();
		check_admin_referer( self::LICENSE_DEACTIVATE_NONCE );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( $method !== 'POST' ) {
			wp_die(
				esc_html__( 'Method not allowed. Use POST.', 'archondigital-autoblog' ),
				esc_html__( 'Method Not Allowed', 'archondigital-autoblog' ),
				array( 'response' => 405 )
			);
		}

		$channel = self::resolve_validated_channel( $channel_override, $is_test_ctx );
		if ( $channel === null ) {
			return self::reject_invalid_channel_post( $exit_after_redirect, $is_test_ctx );
		}

		$manager      = ( $manager_override !== null && $is_test_ctx )
			? $manager_override
			: LicenseManager::create_default();
		$current      = $manager->current_state();
		$cur_provider = LicenseStatus::migrate_legacy_provider( (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE ) );

		if ( $cur_provider === LicenseStatus::PROVIDER_FREEMIUS && $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
			$notice_type    = 'error';
			$notice_message = __( 'Freemius license deactivation is only available on the Global Pro distribution channel.', 'archondigital-autoblog' );
			self::store_license_notice( $notice_type, $notice_message );

			if ( ! $exit_after_redirect && $is_test_ctx ) {
				return array(
					'notice_type' => $notice_type,
					'message'     => $notice_message,
					'result'      => null,
				);
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
			exit;
		}

		if ( $cur_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL && $channel !== UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			$notice_type    = 'error';
			$notice_message = __( 'ArchonDigital license deactivation is only available on the Indonesia Pro distribution channel.', 'archondigital-autoblog' );
			self::store_license_notice( $notice_type, $notice_message );

			if ( ! $exit_after_redirect && $is_test_ctx ) {
				return array(
					'notice_type' => $notice_type,
					'message'     => $notice_message,
					'result'      => null,
				);
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
			exit;
		}

		$result = $manager->deactivate();
		$status = (string) ( $result['status'] ?? '' );

		if ( ! empty( $result['ok'] ) ) {
			LicenseCronScheduler::clear_all();
			$notice_type = 'success';
		} elseif ( $status === LicenseStatus::DEACTIVATION_PENDING ) {
			LicenseCronScheduler::ensure_scheduled();
			$notice_type = 'warning';
		} else {
			$notice_type = 'error';
		}

		$notice_message = (string) ( $result['message'] ?? __( 'License deactivation finished.', 'archondigital-autoblog' ) );
		self::store_license_notice( $notice_type, $notice_message );

		if ( ! $exit_after_redirect && $is_test_ctx ) {
			return array(
				'notice_type' => $notice_type,
				'message'     => $notice_message,
				'result'      => $result,
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
		exit;
	}

	/**
	 * Re-verify stored license state against active provider (`manage_adab_settings` required).
	 *
	 * Accepts zero declared parameters so WordPress hook dispatch never triggers a TypeError.
	 */
	public static function handle_refresh_license(): void {
		self::dispatch_refresh_license();
	}

	/**
	 * Execute the POST-only license refresh handler with optional CLI test overrides.
	 *
	 * @return array<string,mixed>|null Notice summary returned only when CLI tests request no exit.
	 * @throws \LogicException Outside CLI test execution when test overrides are supplied.
	 */
	public static function dispatch_refresh_license(
		?LicenseManager $manager_override = null,
		?string $channel_override = null,
		bool $exit_after_redirect = true
	): ?array {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		if ( ( $manager_override !== null || $channel_override !== null || ! $exit_after_redirect ) && ! $is_test_ctx ) {
			throw new \LogicException( 'License refresh test overrides are restricted to CLI test execution.' );
		}

		self::require_settings_capability();
		check_admin_referer( self::LICENSE_REFRESH_NONCE );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( $method !== 'POST' ) {
			wp_die(
				esc_html__( 'Method not allowed. Use POST.', 'archondigital-autoblog' ),
				esc_html__( 'Method Not Allowed', 'archondigital-autoblog' ),
				array( 'response' => 405 )
			);
		}

		$channel = self::resolve_validated_channel( $channel_override, $is_test_ctx );
		if ( $channel === null ) {
			return self::reject_invalid_channel_post( $exit_after_redirect, $is_test_ctx );
		}

		$manager      = ( $manager_override !== null && $is_test_ctx )
			? $manager_override
			: LicenseManager::create_default();
		$current      = $manager->current_state();
		$cur_provider = LicenseStatus::migrate_legacy_provider( (string) ( $current['provider'] ?? LicenseStatus::PROVIDER_NONE ) );

		if ( $cur_provider === LicenseStatus::PROVIDER_FREEMIUS && $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
			$notice_type    = 'error';
			$notice_message = __( 'Freemius license refresh is only available on the Global Pro distribution channel.', 'archondigital-autoblog' );
			self::store_license_notice( $notice_type, $notice_message );

			if ( ! $exit_after_redirect && $is_test_ctx ) {
				return array(
					'notice_type' => $notice_type,
					'message'     => $notice_message,
					'result'      => null,
				);
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
			exit;
		}

		if ( $cur_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL && $channel !== UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			$notice_type    = 'error';
			$notice_message = __( 'ArchonDigital license refresh is only available on the Indonesia Pro distribution channel.', 'archondigital-autoblog' );
			self::store_license_notice( $notice_type, $notice_message );

			if ( ! $exit_after_redirect && $is_test_ctx ) {
				return array(
					'notice_type' => $notice_type,
					'message'     => $notice_message,
					'result'      => null,
				);
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
			exit;
		}

		$result      = $manager->refresh_status();
		$notice_type = ! empty( $result['ok'] )
			? ( ! empty( $result['token_storage_warning'] ) ? 'warning' : 'success' )
			: ( (string) ( $result['status'] ?? '' ) === LicenseStatus::DEACTIVATION_PENDING ? 'warning' : 'error' );

		$notice_message = (string) ( $result['message'] ?? __( 'License status refreshed.', 'archondigital-autoblog' ) );
		self::store_license_notice( $notice_type, $notice_message );

		if ( ! $exit_after_redirect && $is_test_ctx ) {
			return array(
				'notice_type' => $notice_type,
				'message'     => $notice_message,
				'result'      => $result,
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
		exit;
	}

	/**
	 * User-initiated POST handler to start the 30-day cardless Freemius Native Trial (`manage_adab_settings` required).
	 *
	 * Accepts zero declared parameters so WordPress hook dispatch never triggers a TypeError.
	 */
	public static function handle_start_trial(): void {
		self::dispatch_start_trial();
	}

	/**
	 * Execute the trial start POST flow with optional CLI-only test service override.
	 *
	 * @return array<string,mixed>|null Notice summary returned only when CLI tests request no exit.
	 * @throws \LogicException Outside CLI test execution when test overrides are supplied.
	 */
	public static function dispatch_start_trial(
		?FreemiusTrialService $service_override = null,
		?string $channel_override = null,
		bool $exit_after_redirect = true
	): ?array {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		if ( ( $service_override !== null || $channel_override !== null || ! $exit_after_redirect ) && ! $is_test_ctx ) {
			throw new \LogicException( 'Trial start test overrides are restricted to CLI test execution.' );
		}

		self::require_settings_capability();

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( $method !== 'POST' ) {
			wp_die(
				esc_html__( 'Method not allowed. Use POST.', 'archondigital-autoblog' ),
				esc_html__( 'Method Not Allowed', 'archondigital-autoblog' ),
				array( 'response' => 405 )
			);
		}

		check_admin_referer( self::LICENSE_START_TRIAL_NONCE );

		$channel = self::resolve_validated_channel( $channel_override, $is_test_ctx );
		if ( $channel === null ) {
			return self::reject_invalid_channel_post( $exit_after_redirect, $is_test_ctx );
		}

		$service = ( $service_override !== null && $is_test_ctx )
			? $service_override
			: ( ( $channel_override !== null && $is_test_ctx )
				? new FreemiusTrialService( null, null, null, null, $channel )
				: new FreemiusTrialService() );

		$result = $service->request_trial();
		if ( ! empty( $result['ok'] ) ) {
			$notice_type = 'success';
		} elseif ( (string) ( $result['reason'] ?? '' ) === 'trial_start_in_progress' ) {
			$notice_type = 'warning';
		} else {
			$notice_type = 'error';
		}

		$notice_message = (string) ( $result['message'] ?? __( 'Trial request finished.', 'archondigital-autoblog' ) );
		self::store_license_notice( $notice_type, $notice_message );

		if ( ! $exit_after_redirect && $is_test_ctx ) {
			return array(
				'notice_type' => $notice_type,
				'message'     => $notice_message,
				'result'      => $result,
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::LICENSE_SLUG ) );
		exit;
	}

	private static function resolve_validated_channel( ?string $channel_override, bool $is_test_ctx ): ?string {
		$effective_override = ( $channel_override !== null && $is_test_ctx ) ? $channel_override : null;
		if ( ! UpdateGuard::is_valid_distribution_channel( $effective_override ) ) {
			return null;
		}

		return UpdateGuard::distribution_channel( $effective_override );
	}

	/**
	 * Reject license/trial POST submissions when `ADAB_DISTRIBUTION_CHANNEL` is invalid/malformed,
	 * preserving all stored license state and encrypted credentials.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function reject_invalid_channel_post( bool $exit_after_redirect, bool $is_test_ctx ): ?array {
		$notice_message = __( 'Invalid distribution channel configuration. License operations are disabled until ADAB_DISTRIBUTION_CHANNEL is set to global_pro, indonesia_pro, or wp_org_free.', 'archondigital-autoblog' );
		self::store_license_notice( 'error', $notice_message );

		Logger::warning(
			'license',
			'Rejected license admin POST action because distribution channel configuration is invalid.'
		);

		if ( ! $exit_after_redirect && $is_test_ctx ) {
			return array(
				'notice_type' => 'error',
				'http_status' => 400,
				'message'     => $notice_message,
				'result'      => null,
			);
		}

		wp_die(
			esc_html( $notice_message ),
			esc_html__( 'Invalid Distribution Channel', 'archondigital-autoblog' ),
			array( 'response' => 400 )
		);
	}

	/**
	 * Display stored Primary Keyword & Web Research metadata in WordPress Edit Draft screen.
	 *
	 * @param \WP_Post|mixed $post Current post object.
	 */
	public static function register_draft_meta_box( $post ): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) || ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		$post_id    = (int) $post->ID;
		$keyword    = ArticleRepository::get_primary_keyword( $post_id );
		$article_id = function_exists( 'get_post_meta' ) ? (int) get_post_meta( $post_id, ArticleRepository::META_ARTICLE_ID, true ) : 0;
		$mode       = ArticleRepository::get_research_mode( $post_id );

		if ( $keyword === '' && $article_id <= 0 && $mode !== GenerationRequest::MODE_WEB_RESEARCH ) {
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
	 * Render read-only Primary Keyword, Research Mode, and Research Sources Used on Edit Draft.
	 *
	 * @param \WP_Post|mixed $post Current post object.
	 */
	public static function render_draft_meta_box( $post ): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) || ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		$post_id    = (int) $post->ID;
		$keyword    = ArticleRepository::get_primary_keyword( $post_id );
		$mode       = ArticleRepository::get_research_mode( $post_id );
		$article_id = function_exists( 'get_post_meta' ) ? (int) get_post_meta( $post_id, ArticleRepository::META_ARTICLE_ID, true ) : 0;
		$sources    = $article_id > 0 ? ( new ResearchSourceRepository() )->find_by_article_id( $article_id ) : array();

		if ( $keyword === '' && $article_id <= 0 && empty( $sources ) ) {
			return;
		}

		if ( $keyword !== '' ) {
			echo '<p><strong>' . esc_html__( 'Primary Keyword:', 'archondigital-autoblog' ) . '</strong><br />'
				. '<code>' . esc_html( $keyword ) . '</code></p>';
		}

		echo '<p><strong>' . esc_html__( 'Generation Mode:', 'archondigital-autoblog' ) . '</strong><br />'
			. esc_html( $mode === GenerationRequest::MODE_WEB_RESEARCH ? __( 'Web Research', 'archondigital-autoblog' ) : __( 'AI-Only', 'archondigital-autoblog' ) )
			. '</p>';

		$wp_status = isset( $post->post_status ) ? (string) $post->post_status : 'draft';
		$pub_label = __( 'Draft', 'archondigital-autoblog' );
		if ( $wp_status === 'future' ) {
			$pub_label = sprintf(
				/* translators: %s: scheduled local date/time */
				__( 'Scheduled (%s)', 'archondigital-autoblog' ),
				isset( $post->post_date ) ? (string) $post->post_date : ''
			);
		} elseif ( $wp_status === 'publish' ) {
			$pub_label = __( 'Published', 'archondigital-autoblog' );
		}
		echo '<p><strong>' . esc_html__( 'Publication Status:', 'archondigital-autoblog' ) . '</strong><br />'
			. esc_html( $pub_label )
			. '</p>';

		if ( ! empty( $sources ) ) {
			echo '<p><strong>' . esc_html__( 'Research Sources Used:', 'archondigital-autoblog' ) . '</strong></p><ul>';
			foreach ( $sources as $src ) {
				$raw_url = isset( $src['source_url'] ) ? (string) $src['source_url'] : '';
				$url     = esc_url( $raw_url, array( 'http', 'https' ) );
				$label   = isset( $src['title'] ) && trim( (string) $src['title'] ) !== ''
					? (string) $src['title']
					: (string) ( $src['domain'] ?? $raw_url );
				if ( $url === '' ) {
					continue;
				}
				echo '<li><a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
				if ( ! empty( $src['domain'] ) ) {
					echo ' <small>(' . esc_html( (string) $src['domain'] ) . ')</small>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Per-user one-shot transient key for Providers page feedback.
	 */
	public static function providers_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_prov_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Prompt Studio feedback.
	 */
	public static function prompt_studio_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_ps_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Generate Article feedback.
	 */
	public static function generate_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_gen_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Bulk Generation feedback.
	 */
	public static function bulk_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_bulk_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Publishing & Scheduling feedback.
	 */
	public static function publishing_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_pub_notice_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Bulk Schedule preview summary.
	 */
	public static function publishing_preview_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_pub_preview_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Bulk Schedule execution summary.
	 */
	public static function publishing_bulk_results_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_pub_bulk_res_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Stage 7 SEO Intelligence feedback.
	 */
	public static function seo_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_seo_notice_' . $user_id;
	}

	/**
	 * Per-user transient key holding the latest live Stage 7 SEO analysis result (supports Free live view).
	 */
	public static function seo_last_result_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_seo_last_' . $user_id;
	}

	/**
	 * Per-user one-shot transient key for Stage 8B License & Edition feedback.
	 */
	public static function license_notice_key(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'adab_lic_notice_' . $user_id;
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

	private static function store_prompt_studio_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::prompt_studio_notice_key(),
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

	private static function store_bulk_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::bulk_notice_key(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);
		}
	}

	private static function store_publishing_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::publishing_notice_key(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);
		}
	}

	private static function store_seo_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::seo_notice_key(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);
		}
	}

	private static function store_license_notice( string $type, string $message ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::license_notice_key(),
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
					|| strpos( (string) $screen->id, self::GENERATE_SLUG ) !== false
					|| strpos( (string) $screen->id, self::BULK_SLUG ) !== false
					|| strpos( (string) $screen->id, self::ARTICLES_SLUG ) !== false
					|| strpos( (string) $screen->id, self::PUBLISHING_SLUG ) !== false
					|| strpos( (string) $screen->id, self::SEO_SLUG ) !== false
					|| strpos( (string) $screen->id, self::LICENSE_SLUG ) !== false;
			}
		}

		if ( isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $page === self::MENU_SLUG
				|| $page === self::PROVIDERS_SLUG
				|| $page === self::GENERATE_SLUG
				|| $page === self::BULK_SLUG
				|| $page === self::ARTICLES_SLUG
				|| $page === self::PUBLISHING_SLUG
				|| $page === self::SEO_SLUG
				|| $page === self::LICENSE_SLUG;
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
