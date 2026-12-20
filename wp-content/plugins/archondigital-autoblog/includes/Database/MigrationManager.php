<?php
/**
 * Ordered, idempotent schema migrations.
 *
 * The stored schema version lives in wp_options (`adab_schema_version`)
 * and is advanced ONLY after every pending migration succeeds and all
 * tables are verified present. A failed run leaves the stored version
 * untouched, so the next activation (or dashboard re-check) retries
 * safely. Migrations never drop data.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Database;

use ArchonDigital\AutoBlog\Logging\Logger;

defined( 'ABSPATH' ) || exit;

final class MigrationManager {

	public const TARGET_VERSION = 8;
	private const OPTION_KEY    = 'adab_schema_version';

	public static function current_version(): int {
		return (int) get_option( self::OPTION_KEY, 0 );
	}

	public static function target_version(): int {
		return self::TARGET_VERSION;
	}

	public static function needs_migration(): bool {
		return self::current_version() < self::TARGET_VERSION;
	}

	/**
	 * Run all pending migrations in order. Returns true when the schema
	 * is at (or reaches) the target version. Safe to call repeatedly.
	 */
	public static function run_pending(): bool {
		$current = self::current_version();

		if ( $current >= self::TARGET_VERSION ) {
			return true;
		}

		try {
			foreach ( self::migrations() as $version => $migration ) {
				if ( $version <= $current ) {
					continue;
				}
				$migration();
			}
		} catch ( \Throwable $e ) {
			// Sanitized: never persist exception text that could embed
			// SQL or credentials into the logs table.
			Logger::error( 'database', 'Schema migration failed.', array( 'error_code' => $e->getCode() ) );
			return false;
		}

		if ( ! Database::all_tables_exist() ) {
			Logger::error( 'database', 'Schema migration incomplete: expected tables are missing.' );
			return false;
		}

		// Only now — after full success — advance the stored version.
		update_option( self::OPTION_KEY, self::TARGET_VERSION, false );

		Logger::info( 'database', 'Schema migrated.', array( 'version' => self::TARGET_VERSION ) );
		return true;
	}

	/**
	 * @return array<int,callable> Version => migration callable.
	 */
	private static function migrations(): array {
		return array(
			1 => static function () {
				Installer::install_schema_v1();
			},
			2 => static function () {
				Installer::install_schema_v2();
			},
			3 => static function () {
				Installer::install_schema_v3();
			},
			4 => static function () {
				Installer::install_schema_v4();
			},
			5 => static function () {
				Installer::install_schema_v5();
			},
			6 => static function () {
				Installer::install_schema_v6();
			},
			7 => static function () {
				Installer::install_schema_v7();
			},
			8 => static function () {
				Installer::install_schema_v8();
			},
		);
	}
}
