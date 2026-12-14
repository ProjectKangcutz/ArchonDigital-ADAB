<?php
/**
 * FND-001/FND-002: activation without fatal error; deactivation and
 * repeated activation preserve data. Ends with the plugin ACTIVATED.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Core\Activator;
use ArchonDigital\AutoBlog\Database\Database;

$runner->suite( '07 Lifecycle (FND-001/002)' );

global $wpdb;
$plugin_file = 'archondigital-autoblog/archondigital-autoblog.php';

// Ensure the plugin is active to start (FND-001 evidence).
if ( ! is_plugin_active( $plugin_file ) ) {
	$result = activate_plugin( $plugin_file );
	$runner->assert( $result === null, 'activate_plugin() succeeds (null = no WP_Error)' );
} else {
	$runner->assert( true, 'plugin already active at suite start' );
}

// Sentinel row that must survive deactivate/reactivate cycles.
// Clean up any residue from a previously crashed run first.
$now  = Database::now_utc();
$hash = hash( 'sha256', 'sentinel-lifecycle' );
$wpdb->delete( Database::table_name( 'keywords' ), array( 'keyword_hash' => $hash ) ); // phpcs:ignore
$wpdb->insert(
	Database::table_name( 'keywords' ),
	array( 'keyword' => 'sentinel-lifecycle', 'keyword_hash' => $hash, 'created_at' => $now, 'updated_at' => $now )
);
$sentinel_id = (int) $wpdb->insert_id;
$runner->assert( $sentinel_id > 0, 'lifecycle sentinel inserted' );

$count_before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table_name( 'keywords' ) ); // phpcs:ignore

// FND-002: deactivation preserves tables, rows, and options.
deactivate_plugins( $plugin_file );
$runner->assert( ! is_plugin_active( $plugin_file ), 'plugin deactivated' );
$runner->assert( Database::all_tables_exist(), 'all tables still exist after deactivation' );
$runner->assert_same(
	$hash,
	$wpdb->get_var( $wpdb->prepare( 'SELECT keyword_hash FROM %i WHERE id = %d', Database::table_name( 'keywords' ), $sentinel_id ) ), // phpcs:ignore
	'sentinel row preserved after deactivation'
);
$runner->assert_same( \ArchonDigital\AutoBlog\Database\MigrationManager::TARGET_VERSION, (int) get_option( 'adab_schema_version' ), 'schema version option preserved after deactivation' );

// Reactivation is clean and preserves the row.
$result = activate_plugin( $plugin_file );
$runner->assert( $result === null, 'reactivation succeeds (FND-001 repeated)' );
$runner->assert_same(
	$hash,
	$wpdb->get_var( $wpdb->prepare( 'SELECT keyword_hash FROM %i WHERE id = %d', Database::table_name( 'keywords' ), $sentinel_id ) ), // phpcs:ignore
	'sentinel row preserved after reactivation'
);
$count_after = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table_name( 'keywords' ) ); // phpcs:ignore
$runner->assert_same( $count_before, $count_after, 'keyword row count unchanged across activate/deactivate cycle' );

// Activator invoked repeatedly is harmless (idempotent).
Activator::activate();
Activator::activate();
$runner->assert_same(
	$hash,
	$wpdb->get_var( $wpdb->prepare( 'SELECT keyword_hash FROM %i WHERE id = %d', Database::table_name( 'keywords' ), $sentinel_id ) ), // phpcs:ignore
	'sentinel row preserved after repeated Activator::activate()'
);

// Cleanup sentinel; plugin intentionally left ACTIVATED.
$wpdb->delete( Database::table_name( 'keywords' ), array( 'id' => $sentinel_id ) ); // phpcs:ignore
$runner->assert( is_plugin_active( $plugin_file ), 'plugin left activated after lifecycle suite' );
