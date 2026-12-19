<?php
/**
 * Activation: registers capabilities and runs pending schema migrations
 * exactly once per version change. Idempotent — safe to re-run.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Core;

use ArchonDigital\AutoBlog\Bulk\BatchCronDispatcher;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\KeyManager;

defined( 'ABSPATH' ) || exit;

final class Activator {

	public static function activate(): void {
		Capabilities::register();

		$ok = MigrationManager::run_pending();

		if ( $ok ) {
			// Generate the installation key once; never replace an existing key.
			if ( ! \\ArchonDigital\\AutoBlog\\License\\EntitlementResolver::can_create_test_fixture() ) {
				KeyManager::initialize();
			}
			if ( ! BatchCronDispatcher::is_wp_cron_disabled() ) {
				BatchCronDispatcher::rearm_active_batches();
			}
			if ( ! LicenseCronScheduler::is_wp_cron_disabled() ) {
				LicenseCronScheduler::ensure_scheduled();
			}
			Logger::info( 'core', 'Plugin activated; schema at current version.' );
		} else {
			// Never fatal during activation: the dashboard surfaces the
			// failure and offers a re-check action.
			Logger::error( 'core', 'Schema migration did not complete during activation.' );
		}
	}
}
