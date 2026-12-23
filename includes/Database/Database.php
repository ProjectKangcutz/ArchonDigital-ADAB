<?php
/**
 * Table naming and existence helpers. All table names are built from the
 * active database prefix at runtime — never hardcoded.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Database;

defined( 'ABSPATH' ) || exit;

final class Database {

	/**
	 * Short (unprefixed) table names owned by this plugin, in creation order.
	 */
	public const TABLES = array(
		'keywords',
		'jobs',
		'articles',
		'article_versions',
		'research_sources',
		'provider_configs',
		'usage_logs',
		'logs',
		'templates',
		'batches',
		'publication_events',
		'seo_analyses',
		'prompts',
		'prompt_versions',
	);

	/**
	 * Full physical table name for a short name.
	 *
	 * @param string      $short  Short name from self::TABLES.
	 * @param string|null $prefix Explicit prefix (tests); defaults to $wpdb->prefix.
	 */
	public static function table_name( string $short, ?string $prefix = null ): string {
		global $wpdb;
		if ( $prefix === null ) {
			$prefix = isset( $wpdb->prefix ) ? $wpdb->prefix : '';
		}
		return $prefix . 'adab_' . $short;
	}

	public static function table_exists( string $short ): bool {
		global $wpdb;
		$table = self::table_name( $short );
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
		return $found === $table;
	}

	/**
	 * @return string[] Short names of plugin tables that currently exist.
	 */
	public static function existing_tables(): array {
		$existing = array();
		foreach ( self::TABLES as $short ) {
			if ( self::table_exists( $short ) ) {
				$existing[] = $short;
			}
		}
		return $existing;
	}

	public static function all_tables_exist(): bool {
		return count( self::existing_tables() ) === count( self::TABLES );
	}

	public static function charset_collate(): string {
		global $wpdb;
		return $wpdb->get_charset_collate();
	}

	/**
	 * Current UTC timestamp in MySQL format, WordPress convention.
	 * The application — not the database — owns timestamp assignment so
	 * UTC semantics stay explicit and portable across MySQL/MariaDB.
	 */
	public static function now_utc(): string {
		return current_time( 'mysql', true );
	}
}
