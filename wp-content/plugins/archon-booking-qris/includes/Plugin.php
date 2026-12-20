<?php
/**
 * Core plugin lifecycle handler for Archon Booking & Queue QRIS.
 *
 * @package ArchonDigital\BookingQris
 */

namespace ArchonDigital\BookingQris;

use ArchonDigital\BookingQris\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages plugin initialization, activation, deactivation, and capabilities.
 */
final class Plugin {

	/**
	 * Custom capability for managing bookings and queues.
	 *
	 * @var string
	 */
	public const CAPABILITY_MANAGE_QUEUE = 'archon_manage_queue';

	/**
	 * Option key storing the installed database schema version.
	 *
	 * @var string
	 */
	public const OPTION_DB_VERSION = 'abq_db_version';

	/**
	 * Option key controlling whether plugin data is removed on uninstall.
	 *
	 * @var string
	 */
	public const OPTION_DELETE_DATA_ON_UNINSTALL = 'abq_delete_data_on_uninstall';

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Queue & booking domain service.
	 *
	 * @var Services\QueueService|null
	 */
	private ?Services\QueueService $queue_service = null;

	/**
	 * Midtrans Core API client.
	 *
	 * @var Payment\MidtransClient|null
	 */
	private ?Payment\MidtransClient $midtrans_client = null;

	/**
	 * Prevent direct instantiation.
	 */
	private function __construct() {}

	/**
	 * Get the singleton plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Get shared QueueService instance.
	 *
	 * @return Services\QueueService
	 */
	public function queue_service(): Services\QueueService {
		if ( null === $this->queue_service ) {
			$this->queue_service = new Services\QueueService();
		}

		return $this->queue_service;
	}

	/**
	 * Get shared MidtransClient instance.
	 *
	 * @return Payment\MidtransClient
	 */
	public function midtrans_client(): Payment\MidtransClient {
		if ( null === $this->midtrans_client ) {
			$this->midtrans_client = new Payment\MidtransClient();
		}

		return $this->midtrans_client;
	}

	/**
	 * Initialize plugin hooks on plugins_loaded.
	 *
	 * @return void
	 */
	public static function init(): void {
		$plugin = self::instance();
		$plugin->register_hooks();
	}

	/**
	 * Register core WordPress lifecycle hooks.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade_schema' ) );

		$expiration_job = new Cron\ExpirationJob();
		$expiration_job->register();

		$rest_controller = new Api\RestController( $this->queue_service(), $this->midtrans_client() );
		$rest_controller->register();

		$shortcodes = new Frontend\Shortcodes( $this->queue_service() );
		$shortcodes->register();

		$monetization = new Monetization\MonetizationManager();
		$monetization->register();

		if ( is_admin() ) {
			$menu_page = new Admin\MenuPage( $this->queue_service() );
			$menu_page->register();
		}
	}

	/**
	 * Load plugin translation files.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'archon-booking-qris',
			false,
			dirname( plugin_basename( ABQ_PLUGIN_FILE ) ) . '/languages'
		);
	}

	/**
	 * Ensure database schema and capabilities are up to date after plugin updates.
	 *
	 * @return void
	 */
	public function maybe_upgrade_schema(): void {
		$installed_version = (string) get_option( self::OPTION_DB_VERSION, '' );

		if ( version_compare( $installed_version, Schema::DB_VERSION, '<' ) ) {
			Schema::create_tables();
			Schema::backfill_v110_data();
			self::grant_capabilities();
			update_option( self::OPTION_DB_VERSION, Schema::DB_VERSION );
		}
	}

	/**
	 * Run plugin activation routines.
	 *
	 * @param bool $network_wide Whether the plugin is being activated network-wide.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_single_site();
				restore_current_blog();
			}

			return;
		}

		self::activate_single_site();
	}

	/**
	 * Execute activation tasks for a single WordPress site.
	 *
	 * @return void
	 */
	private static function activate_single_site(): void {
		Schema::create_tables();
		Schema::backfill_v110_data();
		self::grant_capabilities();

		update_option( self::OPTION_DB_VERSION, Schema::DB_VERSION );

		if ( false === get_option( self::OPTION_DELETE_DATA_ON_UNINSTALL, false ) ) {
			add_option( self::OPTION_DELETE_DATA_ON_UNINSTALL, 0 );
		}

		Cron\ExpirationJob::schedule();
		flush_rewrite_rules();
	}

	/**
	 * Run plugin deactivation routines.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated network-wide.
	 * @return void
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_single_site();
				restore_current_blog();
			}

			return;
		}

		self::deactivate_single_site();
	}

	/**
	 * Execute deactivation tasks for a single WordPress site.
	 *
	 * @return void
	 */
	private static function deactivate_single_site(): void {
		Cron\ExpirationJob::unschedule();
		flush_rewrite_rules();
	}

	/**
	 * Grant custom queue management capability to the administrator role.
	 *
	 * @return void
	 */
	public static function grant_capabilities(): void {
		$role = get_role( 'administrator' );

		if ( null !== $role && ! $role->has_cap( self::CAPABILITY_MANAGE_QUEUE ) ) {
			$role->add_cap( self::CAPABILITY_MANAGE_QUEUE );
		}
	}

	/**
	 * Revoke custom queue management capability from the administrator role.
	 *
	 * @return void
	 */
	public static function revoke_capabilities(): void {
		$role = get_role( 'administrator' );

		if ( null !== $role && $role->has_cap( self::CAPABILITY_MANAGE_QUEUE ) ) {
			$role->remove_cap( self::CAPABILITY_MANAGE_QUEUE );
		}
	}
}
