<?php
/**
 * Activation: registers capabilities and runs pending schema migrations
 * exactly once per version change. Idempotent — safe to re-run.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Core;

use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class Activator {

	public static function activate(): void {
		Capabilities::register();

		$ok = MigrationManager::run_pending();

		if ( $ok ) {
			Logger::info( 'core', 'Plugin activated; schema at current version.' );
		} else {
			// Never fatal during activation: the dashboard surfaces the
			// failure and offers a re-check action.
			Logger::error( 'core', 'Schema migration did not complete during activation.' );
		}
	}
}
