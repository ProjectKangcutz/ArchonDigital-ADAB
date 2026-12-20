<?php
/**
 * Schema v1 installer: builds the 10 plugin tables via dbDelta().
 *
 * Schema policy (see docs/DATABASE.md for the full rationale):
 * - InnoDB everywhere; WordPress charset/collation; dynamic prefix.
 * - No foreign keys; relations are application-managed.
 * - Status-ish columns are VARCHAR + application validation (no ENUM,
 *   which dbDelta handles poorly across versions).
 * - Timestamps are DATETIME NOT NULL, assigned by the application in UTC.
 * - Indexed VARCHAR columns stay <= 191 chars so utf8mb4 indexes fit the
 *   classic 767-byte limit on every supported MySQL/MariaDB build.
 * - Long-text deduplication uses CHAR(64) SHA-256 hashes + UNIQUE.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Database;

defined( 'ABSPATH' ) || exit;

final class Installer {

	/**
	 * Create/upgrade all tables to schema v1. Idempotent via dbDelta().
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v1(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$sql     = array();

		foreach ( self::schema_v1() as $short => $columns ) {
			$table = Database::table_name( $short );
			$lines = array();
			foreach ( $columns as $line ) {
				$lines[] = '  ' . $line;
			}
			$sql[] = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		}

		$result = dbDelta( $sql );

		if ( $wpdb->last_error ) {
			$message = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta failed: ' . $message );
		}

		self::ensure_innodb();

		if ( class_exists( 'ArchonDigital\\AutoBlog\\Logging\\Logger' ) ) {
			\ArchonDigital\AutoBlog\Logging\Logger::reset_table_cache();
		}

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Upgrade usage_logs to schema v2 (adds `model` column + index).
	 * Idempotent via dbDelta(); preserves all existing Stage 1 rows and
	 * leaves the other nine tables untouched.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v2(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$table   = Database::table_name( 'usage_logs' );
		$lines   = array();
		foreach ( self::schema_v2_usage_logs() as $line ) {
			$lines[] = '  ' . $line;
		}

		$sql    = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		$result = dbDelta( array( $sql ) );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v2 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Upgrade `articles` to schema v3 (adds nullable `idempotency_key` + UNIQUE).
	 * Idempotent via dbDelta(); preserves all existing Stage 1/2 rows and
	 * leaves the other nine tables untouched.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v3(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$table   = Database::table_name( 'articles' );
		$lines   = array();
		foreach ( self::schema_v3_articles() as $line ) {
			$lines[] = '  ' . $line;
		}

		$sql    = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		$result = dbDelta( array( $sql ) );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v3 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Upgrade `research_sources` to schema v4 (nullable article_id, provider,
	 * research_token, extracted_content, published_date, fetched_at, and
	 * session/article indexes). Idempotent via dbDelta(); preserves all existing
	 * Stage 1–3 rows and leaves the other nine tables untouched.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v4(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$table   = Database::table_name( 'research_sources' );
		$lines   = array();
		foreach ( self::schema_v4_research_sources() as $line ) {
			$lines[] = '  ' . $line;
		}

		$sql    = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		$result = dbDelta( array( $sql ) );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v4 failed: ' . $message );
		}

		$messages = is_array( $result ) ? $result : array();

		// WordPress dbDelta() does not modify NULLability on existing columns
		// when the base column type matches. Explicitly upgrade `article_id` from
		// NOT NULL (schema v1..v3) to NULL (schema v4) when needed.
		$is_nullable = $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'article_id'",
				$table
			)
		);
		if ( $is_nullable !== null && strtoupper( (string) $is_nullable ) !== 'YES' ) {
			$wpdb->last_error = '';
			$wpdb->query( "ALTER TABLE `{$table}` MODIFY COLUMN `article_id` BIGINT UNSIGNED NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->last_error ) {
				$message          = $wpdb->last_error;
				$wpdb->last_error = '';
				throw new \RuntimeException( 'Schema v4 ALTER research_sources.article_id failed: ' . $message );
			}
			$messages[] = "Changed column {$table}.article_id to NULL";
		}

		self::ensure_innodb();

		return $messages;
	}

	/**
	 * Upgrade `batches`, `jobs`, and `research_sources` to schema v5 for Stage 5
	 * Bulk Generation & Batch Processing. Idempotent via dbDelta(); preserves
	 * all Stage 1–4 rows and leaves the other seven tables untouched.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v5(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$tables  = array(
			'batches'          => self::schema_v5_batches(),
			'jobs'             => self::schema_v5_jobs(),
			'research_sources' => self::schema_v5_research_sources(),
		);

		$sql = array();
		foreach ( $tables as $short => $columns ) {
			$table = Database::table_name( $short );
			$lines = array();
			foreach ( $columns as $line ) {
				$lines[] = '  ' . $line;
			}
			$sql[] = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		}

		$result = dbDelta( $sql );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v5 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Create `publication_events` audit table in schema v6 for Stage 6
	 * Publishing & Scheduling Engine. Idempotent via dbDelta(); preserves all
	 * Stage 1–5 data.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v6(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$table   = Database::table_name( 'publication_events' );
		$lines   = array();
		foreach ( self::schema_v6_publication_events() as $line ) {
			$lines[] = '  ' . $line;
		}

		$sql    = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		$result = dbDelta( array( $sql ) );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v6 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Upgrade to schema v7 by creating `adab_seo_analyses` for Stage 7 SEO
	 * Optimization & Content Intelligence. Idempotent via dbDelta(); leaves
	 * all Stage 1-6 tables and existing rows completely untouched.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v7(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$table   = Database::table_name( 'seo_analyses' );
		$lines   = array();
		foreach ( self::schema_v7_seo_analyses() as $line ) {
			$lines[] = '  ' . $line;
		}

		$sql    = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		$result = dbDelta( array( $sql ) );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v7 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Upgrade to schema v8 by creating `adab_prompts` and `adab_prompt_versions`
	 * for Stage 9.10 Prompt Studio & Approval Workflow. Idempotent via dbDelta();
	 * preserves all Stage 1-7 tables and existing rows.
	 *
	 * @return string[] Human-readable dbDelta result messages.
	 * @throws \RuntimeException When the database layer reports an error.
	 */
	public static function install_schema_v8(): array {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		global $wpdb;
		$collate = Database::charset_collate();
		$tables  = array(
			'prompts'         => self::schema_v8_prompts(),
			'prompt_versions' => self::schema_v8_prompt_versions(),
		);

		$sql = array();
		foreach ( $tables as $short => $columns ) {
			$table = Database::table_name( $short );
			$lines = array();
			foreach ( $columns as $line ) {
				$lines[] = '  ' . $line;
			}
			$sql[] = "CREATE TABLE {$table} (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB {$collate};";
		}

		$result = dbDelta( $sql );

		if ( $wpdb->last_error ) {
			$message          = $wpdb->last_error;
			$wpdb->last_error = '';
			throw new \RuntimeException( 'dbDelta v8 failed: ' . $message );
		}

		self::ensure_innodb();

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Safety net: force InnoDB on any plugin table whose engine drifted
	 * (dbDelta preserves engines on ALTER, but a table pre-created by
	 * other means could differ). Runs only during install/migration.
	 */
	public static function ensure_innodb(): void {
		global $wpdb;
		foreach ( Database::existing_tables() as $short ) {
			$table  = Database::table_name( $short );
			$engine = $wpdb->get_var(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
					$table
				)
			);
			if ( $engine !== null && strcasecmp( (string) $engine, 'InnoDB' ) !== 0 ) {
				$wpdb->query( "ALTER TABLE `{$table}` ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Column/index definitions for schema v1, keyed by short table name.
	 *
	 * @return array<string,string[]>
	 */
	private static function schema_v1(): array {
		$pk      = 'PRIMARY KEY  (id)';
		$created = 'created_at DATETIME NOT NULL';
		$updated = 'updated_at DATETIME NOT NULL';
		$id      = 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT';

		return array(
			'keywords'         => array(
				$id,
				'keyword VARCHAR(255) NOT NULL',
				'keyword_hash CHAR(64) NOT NULL',
				"language VARCHAR(16) NOT NULL DEFAULT 'en'",
				"status VARCHAR(32) NOT NULL DEFAULT 'new'",
				'intent VARCHAR(32) NULL',
				'volume BIGINT UNSIGNED NULL',
				'difficulty TINYINT UNSIGNED NULL',
				$created,
				$updated,
				$pk,
				'UNIQUE KEY uq_keywords_hash (keyword_hash)',
				'KEY idx_keywords_status (status)',
				'KEY idx_keywords_created (created_at)',
			),
			'jobs'             => array(
				$id,
				'batch_id BIGINT UNSIGNED NULL',
				'keyword_id BIGINT UNSIGNED NULL',
				// NOT NULL + UNIQUE is deliberate: a nullable UNIQUE key
				// would allow unlimited NULLs in MySQL/MariaDB and break
				// idempotency. The application MUST supply a non-empty,
				// scope-unique key for every job (see docs/DATABASE.md).
				'idempotency_key VARCHAR(191) NOT NULL',
				"status VARCHAR(32) NOT NULL DEFAULT 'queued'",
				'priority INT NOT NULL DEFAULT 0',
				'attempts INT UNSIGNED NOT NULL DEFAULT 0',
				'max_attempts INT UNSIGNED NOT NULL DEFAULT 3',
				'last_error TEXT NULL',
				'scheduled_at DATETIME NULL',
				'started_at DATETIME NULL',
				'finished_at DATETIME NULL',
				$created,
				$updated,
				$pk,
				'UNIQUE KEY uq_jobs_idempotency_key (idempotency_key)',
				'KEY idx_jobs_status_priority (status, priority)',
				'KEY idx_jobs_batch (batch_id)',
				'KEY idx_jobs_keyword (keyword_id)',
				'KEY idx_jobs_scheduled (scheduled_at)',
			),
			'articles'         => array(
				$id,
				'job_id BIGINT UNSIGNED NULL',
				'keyword_id BIGINT UNSIGNED NULL',
				'title VARCHAR(255) NOT NULL',
				'slug VARCHAR(191) NULL',
				'content LONGTEXT NULL',
				'excerpt TEXT NULL',
				"status VARCHAR(32) NOT NULL DEFAULT 'draft'",
				'public_post_id BIGINT UNSIGNED NULL',
				'seo_title VARCHAR(255) NULL',
				'seo_description VARCHAR(512) NULL',
				$created,
				$updated,
				$pk,
				'KEY idx_articles_job (job_id)',
				'KEY idx_articles_keyword (keyword_id)',
				'KEY idx_articles_status (status)',
				'KEY idx_articles_public_post (public_post_id)',
			),
			'article_versions' => array(
				$id,
				'article_id BIGINT UNSIGNED NOT NULL',
				'version_number INT UNSIGNED NOT NULL',
				'title VARCHAR(255) NULL',
				'content LONGTEXT NULL',
				'change_note VARCHAR(255) NULL',
				'created_by BIGINT UNSIGNED NULL',
				$created,
				$pk,
				'UNIQUE KEY uq_article_version (article_id, version_number)',
			),
			'research_sources' => array(
				$id,
				self::research_article_id_column_v1(),
				'job_id BIGINT UNSIGNED NULL',
				'url_hash CHAR(64) NOT NULL',
				'source_url TEXT NOT NULL',
				'title VARCHAR(255) NULL',
				'snippet TEXT NULL',
				'domain VARCHAR(191) NULL',
				'relevance_score DECIMAL(5,4) NULL',
				$created,
				$pk,
				'UNIQUE KEY uq_source_per_article (article_id, url_hash)',
			),
			'provider_configs' => array(
				$id,
				'provider VARCHAR(64) NOT NULL',
				"name VARCHAR(128) NOT NULL DEFAULT 'default'",
				// Ciphertext only — secrets never touch this table in plaintext.
				'encrypted_key TEXT NULL',
				'key_alg VARCHAR(64) NULL',
				'key_nonce VARCHAR(64) NULL',
				'key_tag VARCHAR(64) NULL',
				'key_version INT UNSIGNED NOT NULL DEFAULT 1',
				'settings_json LONGTEXT NULL',
				'is_active TINYINT NOT NULL DEFAULT 0',
				$created,
				$updated,
				$pk,
				'UNIQUE KEY uq_provider_name (provider, name)',
				'KEY idx_provider_active (provider, is_active)',
			),
			'usage_logs'       => array(
				$id,
				'provider VARCHAR(64) NOT NULL',
				'job_id BIGINT UNSIGNED NULL',
				'article_id BIGINT UNSIGNED NULL',
				'operation VARCHAR(64) NOT NULL',
				'tokens_in INT UNSIGNED NULL',
				'tokens_out INT UNSIGNED NULL',
				'units DECIMAL(12,6) NULL',
				'cost_usd DECIMAL(12,6) NULL',
				'duration_ms INT UNSIGNED NULL',
				"status VARCHAR(32) NOT NULL DEFAULT 'success'",
				$created,
				$pk,
				'KEY idx_usage_provider_created (provider, created_at)',
				'KEY idx_usage_job (job_id)',
			),
			'logs'             => array(
				$id,
				'level VARCHAR(16) NOT NULL',
				'context VARCHAR(64) NOT NULL',
				'message TEXT NOT NULL',
				'context_data LONGTEXT NULL',
				'user_id BIGINT UNSIGNED NULL',
				$created,
				$pk,
				'KEY idx_logs_level_created (level, created_at)',
				'KEY idx_logs_context_created (context, created_at)',
			),
			'templates'        => array(
				$id,
				'name VARCHAR(191) NOT NULL',
				'slug VARCHAR(191) NOT NULL',
				'prompt_template LONGTEXT NOT NULL',
				'variables_json LONGTEXT NULL',
				'is_default TINYINT NOT NULL DEFAULT 0',
				$created,
				$updated,
				$pk,
				'UNIQUE KEY uq_template_slug (slug)',
				'KEY idx_templates_default (is_default)',
			),
			'batches'          => array(
				$id,
				'name VARCHAR(191) NOT NULL',
				"status VARCHAR(32) NOT NULL DEFAULT 'pending'",
				'total_jobs INT UNSIGNED NOT NULL DEFAULT 0',
				'completed_jobs INT UNSIGNED NOT NULL DEFAULT 0',
				'failed_jobs INT UNSIGNED NOT NULL DEFAULT 0',
				'settings_json LONGTEXT NULL',
				$created,
				$updated,
				$pk,
				'KEY idx_batches_status (status)',
				'KEY idx_batches_created (created_at)',
			),
		);
	}

	/**
	 * Schema v2 definition for `usage_logs`.
	 *
	 * @return string[]
	 */
	private static function schema_v2_usage_logs(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'provider VARCHAR(64) NOT NULL',
			'model VARCHAR(128) NULL',
			'job_id BIGINT UNSIGNED NULL',
			'article_id BIGINT UNSIGNED NULL',
			'operation VARCHAR(64) NOT NULL',
			'tokens_in INT UNSIGNED NULL',
			'tokens_out INT UNSIGNED NULL',
			'units DECIMAL(12,6) NULL',
			'cost_usd DECIMAL(12,6) NULL',
			'duration_ms INT UNSIGNED NULL',
			"status VARCHAR(32) NOT NULL DEFAULT 'success'",
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'KEY idx_usage_provider_created (provider, created_at)',
			'KEY idx_usage_model_created (model, created_at)',
			'KEY idx_usage_job (job_id)',
		);
	}

	/**
	 * Schema v3 definition for `articles`.
	 *
	 * Nullable `idempotency_key` allows existing Stage 1/2 rows to stay valid
	 * (MySQL/MariaDB allow multiple NULLs in a UNIQUE index) while enforcing
	 * strict uniqueness for Stage 3 generation tokens.
	 *
	 * @return string[]
	 */
	private static function schema_v3_articles(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'job_id BIGINT UNSIGNED NULL',
			'keyword_id BIGINT UNSIGNED NULL',
			'idempotency_key VARCHAR(64) NULL',
			'title VARCHAR(255) NOT NULL',
			'slug VARCHAR(191) NULL',
			'content LONGTEXT NULL',
			'excerpt TEXT NULL',
			"status VARCHAR(32) NOT NULL DEFAULT 'draft'",
			'public_post_id BIGINT UNSIGNED NULL',
			'seo_title VARCHAR(255) NULL',
			'seo_description VARCHAR(512) NULL',
			'created_at DATETIME NOT NULL',
			'updated_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'UNIQUE KEY uq_articles_idempotency (idempotency_key)',
			'KEY idx_articles_job (job_id)',
			'KEY idx_articles_keyword (keyword_id)',
			'KEY idx_articles_status (status)',
			'KEY idx_articles_public_post (public_post_id)',
		);
	}

	/**
	 * Schema v4 definition for `research_sources`.
	 *
	 * @return string[]
	 */
	private static function schema_v4_research_sources(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'article_id BIGINT UNSIGNED NULL',
			'job_id BIGINT UNSIGNED NULL',
			"provider VARCHAR(64) NOT NULL DEFAULT 'tavily'",
			'research_token VARCHAR(64) NULL',
			'url_hash CHAR(64) NOT NULL',
			'source_url TEXT NOT NULL',
			'title VARCHAR(255) NULL',
			'snippet TEXT NULL',
			'extracted_content LONGTEXT NULL',
			'domain VARCHAR(191) NULL',
			'relevance_score DECIMAL(5,4) NULL',
			'published_date VARCHAR(64) NULL',
			'fetched_at DATETIME NULL',
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'UNIQUE KEY uq_source_per_article (article_id, url_hash)',
			'UNIQUE KEY uq_source_per_session (research_token, url_hash)',
			'KEY idx_research_article (article_id)',
			'KEY idx_research_token (research_token)',
		);
	}

	/**
	 * Schema v5 definition for `batches`.
	 *
	 * @return string[]
	 */
	private static function schema_v5_batches(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'user_id BIGINT UNSIGNED NOT NULL DEFAULT 0',
			'name VARCHAR(191) NOT NULL',
			"status VARCHAR(32) NOT NULL DEFAULT 'pending'",
			'total_jobs INT UNSIGNED NOT NULL DEFAULT 0',
			'completed_jobs INT UNSIGNED NOT NULL DEFAULT 0',
			'failed_jobs INT UNSIGNED NOT NULL DEFAULT 0',
			'cancelled_jobs INT UNSIGNED NOT NULL DEFAULT 0',
			'settings_json LONGTEXT NULL',
			'created_at DATETIME NOT NULL',
			'updated_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'KEY idx_batches_status (status)',
			'KEY idx_batches_created (created_at)',
			'KEY idx_batches_user (user_id)',
		);
	}

	/**
	 * Schema v5 definition for `jobs`.
	 *
	 * @return string[]
	 */
	private static function schema_v5_jobs(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'batch_id BIGINT UNSIGNED NULL',
			'keyword_id BIGINT UNSIGNED NULL',
			'article_id BIGINT UNSIGNED NULL',
			'idempotency_key VARCHAR(191) NOT NULL',
			"status VARCHAR(32) NOT NULL DEFAULT 'queued'",
			'priority INT NOT NULL DEFAULT 0',
			'attempts INT UNSIGNED NOT NULL DEFAULT 0',
			'max_attempts INT UNSIGNED NOT NULL DEFAULT 3',
			'locked_by VARCHAR(64) NULL',
			'locked_at DATETIME NULL',
			'error_code VARCHAR(64) NULL',
			'last_error TEXT NULL',
			'payload_json LONGTEXT NULL',
			'scheduled_at DATETIME NULL',
			'started_at DATETIME NULL',
			'finished_at DATETIME NULL',
			'created_at DATETIME NOT NULL',
			'updated_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'UNIQUE KEY uq_jobs_idempotency_key (idempotency_key)',
			'KEY idx_jobs_status_priority (status, priority)',
			'KEY idx_jobs_batch (batch_id)',
			'KEY idx_jobs_keyword (keyword_id)',
			'KEY idx_jobs_scheduled (scheduled_at)',
			'KEY idx_jobs_batch_status (batch_id, status, priority, id)',
			'KEY idx_jobs_lock (status, locked_at)',
			'KEY idx_jobs_article (article_id)',
		);
	}

	/**
	 * Schema v5 definition for `research_sources` (adds idx_research_job).
	 *
	 * @return string[]
	 */
	private static function schema_v5_research_sources(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'article_id BIGINT UNSIGNED NULL',
			'job_id BIGINT UNSIGNED NULL',
			"provider VARCHAR(64) NOT NULL DEFAULT 'tavily'",
			'research_token VARCHAR(64) NULL',
			'url_hash CHAR(64) NOT NULL',
			'source_url TEXT NOT NULL',
			'title VARCHAR(255) NULL',
			'snippet TEXT NULL',
			'extracted_content LONGTEXT NULL',
			'domain VARCHAR(191) NULL',
			'relevance_score DECIMAL(5,4) NULL',
			'published_date VARCHAR(64) NULL',
			'fetched_at DATETIME NULL',
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'UNIQUE KEY uq_source_per_article (article_id, url_hash)',
			'UNIQUE KEY uq_source_per_session (research_token, url_hash)',
			'KEY idx_research_article (article_id)',
			'KEY idx_research_token (research_token)',
			'KEY idx_research_job (job_id)',
		);
	}

	/**
	 * Schema v6 definition for `publication_events` audit log.
	 *
	 * @return string[]
	 */
	private static function schema_v6_publication_events(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'article_id BIGINT UNSIGNED NOT NULL',
			'batch_id BIGINT UNSIGNED NULL',
			'event_type VARCHAR(64) NOT NULL',
			'previous_status VARCHAR(32) NOT NULL',
			'new_status VARCHAR(32) NOT NULL',
			'scheduled_at DATETIME NULL',
			'result VARCHAR(32) NOT NULL',
			'error_code VARCHAR(64) NULL',
			'error_message TEXT NULL',
			'actor_user_id BIGINT UNSIGNED NULL',
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'KEY idx_pub_events_article (article_id, created_at)',
			'KEY idx_pub_events_batch (batch_id, created_at)',
			'KEY idx_pub_events_type_created (event_type, created_at)',
			'KEY idx_pub_events_result_created (result, created_at)',
		);
	}

	/**
	 * Schema v7 definition for `seo_analyses` (Stage 7 SEO analysis snapshots).
	 *
	 * @return string[]
	 */
	private static function schema_v7_seo_analyses(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'post_id BIGINT UNSIGNED NOT NULL',
			'user_id BIGINT UNSIGNED NOT NULL DEFAULT 0',
			'analysis_version VARCHAR(32) NOT NULL',
			'content_hash CHAR(64) NOT NULL',
			'overall_score DECIMAL(5,2) NULL',
			'status VARCHAR(20) NOT NULL',
			'results_json LONGTEXT NOT NULL',
			'recommendations_json LONGTEXT NULL',
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'KEY idx_seo_post_created (post_id, created_at)',
			'KEY idx_seo_user_created (user_id, created_at)',
			'KEY idx_seo_content_hash (content_hash)',
		);
	}

	/**
	 * Schema v8 definition for `prompts` (Stage 9.10 Prompt Studio records).
	 *
	 * @return string[]
	 */
	private static function schema_v8_prompts(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'user_id BIGINT UNSIGNED NOT NULL DEFAULT 0',
			"workflow_scope VARCHAR(16) NOT NULL DEFAULT 'single'",
			'title VARCHAR(191) NOT NULL',
			'topic VARCHAR(200) NOT NULL',
			'keyword VARCHAR(120) NOT NULL',
			"language VARCHAR(16) NOT NULL DEFAULT 'id'",
			"style VARCHAR(32) NOT NULL DEFAULT 'informative'",
			'audience VARCHAR(120) NULL',
			"search_intent VARCHAR(32) NOT NULL DEFAULT 'informational'",
			"generation_mode VARCHAR(32) NOT NULL DEFAULT 'ai_only'",
			"length_preset VARCHAR(32) NOT NULL DEFAULT 'medium'",
			'min_words INT UNSIGNED NOT NULL DEFAULT 900',
			'max_words INT UNSIGNED NOT NULL DEFAULT 1200',
			'min_chars INT UNSIGNED NULL',
			'max_chars INT UNSIGNED NULL',
			'requirements_json LONGTEXT NULL',
			"status VARCHAR(24) NOT NULL DEFAULT 'draft'",
			'current_version INT UNSIGNED NOT NULL DEFAULT 1',
			'approved_version INT UNSIGNED NULL',
			'approved_snapshot_hash CHAR(64) NULL',
			'approved_snapshot_json LONGTEXT NULL',
			'approved_by BIGINT UNSIGNED NULL',
			'approved_at DATETIME NULL',
			'created_at DATETIME NOT NULL',
			'updated_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'KEY idx_prompts_user_status (user_id, status)',
			'KEY idx_prompts_scope_status (workflow_scope, status)',
			'KEY idx_prompts_updated (updated_at)',
		);
	}

	/**
	 * Schema v8 definition for `prompt_versions` (immutable version history).
	 *
	 * @return string[]
	 */
	private static function schema_v8_prompt_versions(): array {
		return array(
			'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
			'prompt_id BIGINT UNSIGNED NOT NULL',
			'version_number INT UNSIGNED NOT NULL',
			"source VARCHAR(24) NOT NULL DEFAULT 'deterministic'",
			'system_prompt LONGTEXT NOT NULL',
			'user_prompt LONGTEXT NOT NULL',
			'combined_preview LONGTEXT NOT NULL',
			'change_note VARCHAR(255) NULL',
			'content_hash CHAR(64) NOT NULL',
			'is_approved_snapshot TINYINT(1) NOT NULL DEFAULT 0',
			'created_by BIGINT UNSIGNED NOT NULL DEFAULT 0',
			'created_at DATETIME NOT NULL',
			'PRIMARY KEY  (id)',
			'UNIQUE KEY uq_prompt_version (prompt_id, version_number)',
			'KEY idx_prompt_versions_hash (content_hash)',
		);
	}

	/**
	 * Keep `install_schema_v1()` idempotent when called on an already-v4 database
	 * without downgrading `research_sources.article_id` back to NOT NULL.
	 */
	private static function research_article_id_column_v1(): string {
		global $wpdb;
		if ( isset( $wpdb ) && Database::table_exists( 'research_sources' ) ) {
			$table = Database::table_name( 'research_sources' );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME IN ('article_id', 'research_token')", // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					if ( ( $row['COLUMN_NAME'] ?? '' ) === 'research_token' ) {
						return 'article_id BIGINT UNSIGNED NULL';
					}
					if ( ( $row['COLUMN_NAME'] ?? '' ) === 'article_id' && strtoupper( (string) ( $row['IS_NULLABLE'] ?? '' ) ) === 'YES' ) {
						return 'article_id BIGINT UNSIGNED NULL';
					}
				}
			}
		}
		return 'article_id BIGINT UNSIGNED NOT NULL';
	}
}
