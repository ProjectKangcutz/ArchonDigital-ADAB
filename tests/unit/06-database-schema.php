<?php
/**
 * FND-004..FND-009: 11 tables, dynamic prefix, InnoDB, indexes,
 * idempotent migrations, upgrade preserves data. DB-mutating checks
 * use sentinel rows and clean up after themselves.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;

$runner->suite( '06 Database schema (FND-004..009)' );

global $wpdb;

// Ensure pending schema migrations (e.g., in-place Stage 3 -> Stage 4 plugin
// update while already active) run before checking current-version schema &
// re-run idempotency. Also complete `article_id` NULLability if a prior
// pre-fix v4 run marked version=4 before the ALTER TABLE fix.
if ( MigrationManager::needs_migration() ) {
	$runner->assert( MigrationManager::run_pending(), 'pending schema migrations succeed before schema assertions' );
} elseif ( Database::table_exists( 'research_sources' ) ) {
	$rs_nullable = $wpdb->get_var(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'article_id'",
			Database::table_name( 'research_sources' )
		)
	);
	if ( $rs_nullable !== null && strtoupper( (string) $rs_nullable ) !== 'YES' ) {
		Installer::install_schema_v4();
	}
}

// FND-005: naming is prefix-driven, and no hardcoded prefix in source.
$runner->assert_same( 'altfoo_adab_jobs', Database::table_name( 'jobs', 'altfoo_' ), 'table_name() honors explicit alternative prefix' );
$runner->assert_same( $wpdb->prefix . 'adab_jobs', Database::table_name( 'jobs' ), 'table_name() defaults to $wpdb->prefix' );

$source_hits = array();
$it          = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', FilesystemIterator::SKIP_DOTS )
);
foreach ( $it as $file ) {
	if ( $file->isFile() && substr( $file->getFilename(), -4 ) === '.php' ) {
		$code = file_get_contents( $file->getPathname() );
		if ( preg_match( '/(?:^|[\s(\'"])wp_adab_/', $code ) ) {
			$source_hits[] = $file->getFilename();
		}
	}
}
$runner->assert_same( array(), $source_hits, 'no hardcoded prefixed table names in includes/' );

// FND-004: exactly the 12 expected tables exist with the active prefix.
$expected = array();
foreach ( Database::TABLES as $short ) {
	$expected[] = $wpdb->prefix . 'adab_' . $short;
}
sort( $expected );
$found_rows = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s",
		$wpdb->esc_like( $wpdb->prefix . 'adab_' ) . '%'
	)
);
sort( $found_rows );
$runner->assert_same( $expected, $found_rows, 'exactly the 12 plugin tables exist' );
$runner->assert_same( 12, count( Database::TABLES ), 'schema declares 12 tables' );

// FND-006: every plugin table is InnoDB.
$engines = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s",
		$wpdb->esc_like( $wpdb->prefix . 'adab_' ) . '%'
	)
);
$runner->assert_same( array( 'InnoDB' ), $engines, 'all plugin tables use InnoDB' );

// FND-007: expected indexes (unique + key) present.
$expected_indexes = array(
	'keywords'           => array( 'uq_keywords_hash' ),
	'jobs'               => array( 'uq_jobs_idempotency_key', 'idx_jobs_status_priority', 'idx_jobs_batch_status', 'idx_jobs_lock', 'idx_jobs_article' ),
	'article_versions'   => array( 'uq_article_version' ),
	'research_sources'   => array( 'uq_source_per_article', 'uq_source_per_session', 'idx_research_article', 'idx_research_token', 'idx_research_job' ),
	'provider_configs'   => array( 'uq_provider_name', 'idx_provider_active' ),
	'templates'          => array( 'uq_template_slug' ),
	'logs'               => array( 'idx_logs_level_created' ),
	'usage_logs'         => array( 'idx_usage_provider_created' ),
	'batches'            => array( 'idx_batches_status', 'idx_batches_user' ),
	'articles'           => array( 'idx_articles_status' ),
	'publication_events' => array( 'idx_pub_events_article', 'idx_pub_events_batch', 'idx_pub_events_type_created', 'idx_pub_events_result_created' ),
	'seo_analyses'       => array( 'idx_seo_post_created', 'idx_seo_user_created', 'idx_seo_content_hash' ),
);
foreach ( $expected_indexes as $short => $names ) {
	$table   = Database::table_name( $short );
	$present = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
			$table
		)
	);
	foreach ( $names as $name ) {
		$runner->assert( in_array( $name, $present, true ), "index {$name} exists on {$short}" );
	}
}

// Idempotency/unique policies with sentinel rows (cleaned up below).
$now        = Database::now_utc();
$created_ids = array();

$run_insert = static function ( string $table, array $row ) use ( $wpdb ) {
	$wpdb->last_error = '';
	$wpdb->insert( $table, $row );
	return $wpdb->last_error;
};

$hash = hash( 'sha256', 'sentinel-keyword-06' );
$err  = $run_insert(
	Database::table_name( 'keywords' ),
	array( 'keyword' => 'sentinel-keyword-06', 'keyword_hash' => $hash, 'created_at' => $now, 'updated_at' => $now )
);
$runner->assert_same( '', $err, 'sentinel keyword inserted' );
$keyword_id = (int) $wpdb->insert_id;
$created_ids[] = array( Database::table_name( 'keywords' ), $keyword_id );

$err = $run_insert(
	Database::table_name( 'keywords' ),
	array( 'keyword' => 'sentinel-keyword-06', 'keyword_hash' => $hash, 'created_at' => $now, 'updated_at' => $now )
);
$runner->assert( $err !== '', 'duplicate keyword_hash rejected by UNIQUE' );

// Jobs: NULL idempotency_key must be rejected; duplicates must be rejected.
$wpdb->last_error = '';
$wpdb->query(
	"INSERT INTO " . Database::table_name( 'jobs' ) . // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	" (keyword_id, idempotency_key, created_at, updated_at) VALUES ({$keyword_id}, NULL, '{$now}', '{$now}')"
);
$runner->assert( $wpdb->last_error !== '', 'NULL idempotency_key rejected by NOT NULL (no NULL-unique bypass)' );
$wpdb->last_error = '';

$job_key = hash( 'sha256', 'suite06-job' );
$err     = $run_insert(
	Database::table_name( 'jobs' ),
	array( 'keyword_id' => $keyword_id, 'idempotency_key' => $job_key, 'created_at' => $now, 'updated_at' => $now )
);
$runner->assert_same( '', $err, 'job with idempotency key inserted' );
$created_ids[] = array( Database::table_name( 'jobs' ), (int) $wpdb->insert_id );

$err = $run_insert(
	Database::table_name( 'jobs' ),
	array( 'keyword_id' => $keyword_id, 'idempotency_key' => $job_key, 'created_at' => $now, 'updated_at' => $now )
);
$runner->assert( $err !== '', 'duplicate idempotency_key rejected by UNIQUE' );

// Empty-string key: first insert would succeed at SQL level (app layer must
// reject empties); second empty collides on UNIQUE. Documented behavior:
// the DB guarantees at most one empty-key row; app validation is mandatory.
$err = $run_insert(
	Database::table_name( 'jobs' ),
	array( 'keyword_id' => $keyword_id, 'idempotency_key' => '', 'created_at' => $now, 'updated_at' => $now )
);
$empty_job_id = (int) $wpdb->insert_id;
if ( $empty_job_id > 0 ) {
	$created_ids[] = array( Database::table_name( 'jobs' ), $empty_job_id );
}
$err2 = $run_insert(
	Database::table_name( 'jobs' ),
	array( 'keyword_id' => $keyword_id, 'idempotency_key' => '', 'created_at' => $now, 'updated_at' => $now )
);
$runner->assert( $err2 !== '', 'second empty idempotency_key collides on UNIQUE (app must also reject empty)' );

// FND-008: re-running the installer is a no-op for schema + data.
$messages = Installer::install_schema_v1();
$runner->assert_same( array(), $messages, 'dbDelta re-run reports no changes (idempotent DDL)' );
$v4_messages = Installer::install_schema_v4();
$runner->assert_same( array(), $v4_messages, 'install_schema_v4() re-run reports no changes (idempotent DDL)' );
$v5_messages = Installer::install_schema_v5();
$runner->assert_same( array(), $v5_messages, 'install_schema_v5() re-run reports no changes (idempotent DDL)' );
$v6_messages = Installer::install_schema_v6();
$runner->assert_same( array(), $v6_messages, 'install_schema_v6() re-run reports no changes (idempotent DDL)' );
$v7_messages = Installer::install_schema_v7();
$runner->assert_same( array(), $v7_messages, 'install_schema_v7() re-run reports no changes (idempotent DDL)' );
$still = $wpdb->get_var(
	$wpdb->prepare( 'SELECT keyword_hash FROM %i WHERE id = %d', Database::table_name( 'keywords' ), $keyword_id ) // phpcs:ignore
);
$runner->assert_same( $hash, $still, 'sentinel row intact after installer re-run' );

// FND-009: migration re-run (simulated upgrade from version 0) preserves data.
update_option( 'adab_schema_version', 0 );
$ok = MigrationManager::run_pending();
$runner->assert( $ok, 'run_pending() succeeds from version 0' );
$runner->assert_same( MigrationManager::TARGET_VERSION, MigrationManager::current_version(), 'schema version advanced only after success' );
$still = $wpdb->get_var(
	$wpdb->prepare( 'SELECT keyword_hash FROM %i WHERE id = %d', Database::table_name( 'keywords' ), $keyword_id ) // phpcs:ignore
);
$runner->assert_same( $hash, $still, 'data intact across migration re-run (upgrade simulation)' );

// Second run_pending is a no-op success.
$runner->assert( MigrationManager::run_pending(), 'run_pending() idempotent at target version' );

// Cleanup sentinels.
foreach ( $created_ids as $pair ) {
	$wpdb->delete( $pair[0], array( 'id' => $pair[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
$left_kw = (int) $wpdb->get_var(
	$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE keyword_hash = %s', Database::table_name( 'keywords' ), $hash ) // phpcs:ignore
);
$runner->assert_same( 0, $left_kw, 'sentinel cleanup complete' );
