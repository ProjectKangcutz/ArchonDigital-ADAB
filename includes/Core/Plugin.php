<?php
/**
 * Plugin bootstrap: registers WordPress hooks. Runs no database work on
 * page load (migrations run only at activation / explicit checks).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Core;

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Bulk\BatchCronDispatcher;
use ArchonDigital\AutoBlog\License\FreemiusSyncListener;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Publishing\PublishingHooks;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'init', array( self::class, 'load_textdomain' ) );
		BatchCronDispatcher::register();
		PublishingHooks::register();
		UpdateGuard::register();
		LicenseCronScheduler::register();
		FreemiusSyncListener::register();

		if ( is_admin() ) {
			Admin::register();
		}
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( ADAB_TEXT_DOMAIN, false, dirname( plugin_basename( ADAB_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Deactivation deliberately preserves every table, option, and
	 * capability. It clears pending batch and license cron schedules and logs.
	 */
	public static function deactivate(): void {
		BatchCronDispatcher::clear_all();
		LicenseCronScheduler::clear_all();
		Logger::info( 'core', 'Plugin deactivated; data preserved and cron hooks cleared.' );
	}
}
