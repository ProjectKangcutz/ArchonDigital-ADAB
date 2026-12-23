<?php
/**
 * Persistence boundary for `adab_prompts` and `adab_prompt_versions` (Stage 9.10).
 *
 * Guarantees:
 * - Uses dynamic `$wpdb->prefix` via Database::table_name().
 * - Every edit or regeneration increments version_number and ALWAYS clears
 *   prior approval/snapshot fields so stale approvals can never be reused.
 * - Explicit approval writes an immutable JSON snapshot + SHA-256 hash.
 * - `verify_snapshot_integrity()` fails closed on tampering or missing state.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\PromptStudio;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class PromptRepository {

	public const STATUS_DRAFT    = 'draft';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_USED     = 'used';
	public const STATUS_ARCHIVED = 'archived';

	public const ALL_STATUSES = array(
		self::STATUS_DRAFT,
		self::STATUS_APPROVED,
		self::STATUS_USED,
		self::STATUS_ARCHIVED,
	);

	/**
	 * Create a prompt record (draft) plus version 1 atomically in InnoDB.
	 *
	 * @param array{system_prompt:string,user_prompt:string,combined_preview:string,content_hash:string,source:string} $prompt_data
	 * @return array<string,mixed>
	 * @throws \RuntimeException On SQL error.
	 */
	public function create_with_version(
		PromptStudioRequest $request,
		array $prompt_data,
		int $user_id,
		string $change_note = 'Initial prompt draft'
	): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new \RuntimeException( 'Database connection unavailable.' );
		}

		$prompts_table  = Database::table_name( 'prompts' );
		$versions_table = Database::table_name( 'prompt_versions' );
		$now            = Database::now_utc();
		$req_json       = wp_json_encode( $request->requirements );

		$wpdb->last_error = '';
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$insert_prompt = array(
				'user_id'           => max( 0, $user_id ),
				'workflow_scope'    => $request->workflow_scope,
				'title'             => $request->title,
				'topic'             => $request->topic,
				'keyword'           => $request->keyword,
				'language'          => $request->language,
				'style'             => $request->style,
				'audience'          => $request->audience,
				'search_intent'     => $request->search_intent,
				'generation_mode'   => $request->generation_mode,
				'length_preset'     => $request->length_preset,
				'min_words'         => $request->min_words,
				'max_words'         => $request->max_words,
				'requirements_json' => is_string( $req_json ) ? $req_json : '{}',
				'status'            => self::STATUS_DRAFT,
				'current_version'   => 1,
				'created_at'        => $now,
				'updated_at'        => $now,
			);
			$formats = array(
				'%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s',
				'%s', '%d', '%d',
				'%s', '%s', '%d', '%s', '%s',
			);
			if ( $request->min_chars !== null ) {
				$insert_prompt['min_chars'] = $request->min_chars;
				$formats[]                  = '%d';
			}
			if ( $request->max_chars !== null ) {
				$insert_prompt['max_chars'] = $request->max_chars;
				$formats[]                  = '%d';
			}

			$wpdb->last_error = '';
			$ok               = $wpdb->insert( $prompts_table, $insert_prompt, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok === false || ! empty( $wpdb->last_error ) || (int) $wpdb->insert_id <= 0 ) {
				throw new \RuntimeException( 'Failed inserting prompt record.' );
			}
			$prompt_id = (int) $wpdb->insert_id;

			$wpdb->last_error = '';
			$ok_ver           = $wpdb->insert(
				$versions_table,
				array(
					'prompt_id'            => $prompt_id,
					'version_number'       => 1,
					'source'               => (string) ( $prompt_data['source'] ?? 'deterministic' ),
					'system_prompt'        => (string) ( $prompt_data['system_prompt'] ?? '' ),
					'user_prompt'          => (string) ( $prompt_data['user_prompt'] ?? '' ),
					'combined_preview'     => (string) ( $prompt_data['combined_preview'] ?? '' ),
					'change_note'          => substr( trim( $change_note ), 0, 255 ),
					'content_hash'         => (string) ( $prompt_data['content_hash'] ?? '' ),
					'is_approved_snapshot' => 0,
					'created_by'           => max( 0, $user_id ),
					'created_at'           => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok_ver === false || ! empty( $wpdb->last_error ) || (int) $wpdb->insert_id <= 0 ) {
				throw new \RuntimeException( 'Failed inserting prompt version.' );
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}

		$created = $this->find_by_id( $prompt_id );
		if ( $created === null ) {
			throw new \RuntimeException( 'Created prompt could not be reloaded.' );
		}
		return $created;
	}

	/**
	 * Append a new prompt version (manual edit or regeneration).
	 * ALWAYS invalidates any prior approval and clears snapshot columns.
	 *
	 * @return array<string,mixed> Updated prompt row.
	 * @throws \RuntimeException On missing prompt or SQL failure.
	 */
	public function add_new_version_and_invalidate_approval(
		int $prompt_id,
		string $system_prompt,
		string $user_prompt,
		string $source,
		int $user_id,
		string $change_note = ''
	): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new \RuntimeException( 'Database connection unavailable.' );
		}

		$prompts_table  = Database::table_name( 'prompts' );
		$versions_table = Database::table_name( 'prompt_versions' );
		$now            = Database::now_utc();
		$system_prompt  = trim( str_replace( array( "\r\n", "\r" ), "\n", $system_prompt ) );
		$user_prompt    = trim( str_replace( array( "\r\n", "\r" ), "\n", $user_prompt ) );

		if ( $system_prompt === '' || $user_prompt === '' ) {
			throw new \InvalidArgumentException( __( 'System prompt and user prompt cannot be empty.', 'archondigital-autoblog' ) );
		}

		$allowed_sources = array( 'deterministic', 'ai', 'manual', 'regenerated' );
		$safe_source     = in_array( $source, $allowed_sources, true ) ? $source : 'manual';
		$preview         = PromptEngine::format_preview( $system_prompt, $user_prompt );
		$content_hash    = PromptEngine::compute_content_hash( $system_prompt, $user_prompt );

		$wpdb->last_error = '';
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT id, current_version, status FROM {$prompts_table} WHERE id = %d FOR UPDATE", $prompt_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Prompt not found.' );
			}
			$next_version = ( (int) $row['current_version'] ) + 1;

			$wpdb->last_error = '';
			$ok_ver           = $wpdb->insert(
				$versions_table,
				array(
					'prompt_id'            => $prompt_id,
					'version_number'       => $next_version,
					'source'               => $safe_source,
					'system_prompt'        => $system_prompt,
					'user_prompt'          => $user_prompt,
					'combined_preview'     => $preview,
					'change_note'          => substr( trim( $change_note ), 0, 255 ),
					'content_hash'         => $content_hash,
					'is_approved_snapshot' => 0,
					'created_by'           => max( 0, $user_id ),
					'created_at'           => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok_ver === false || ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Failed inserting new prompt version.' );
			}

			// Explicit approval invalidation: editing or regenerating ALWAYS returns prompt to draft.
			$wpdb->last_error = '';
			$ok_upd           = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$prompts_table}
					 SET status = %s,
					     current_version = %d,
					     approved_version = NULL,
					     approved_snapshot_hash = NULL,
					     approved_snapshot_json = NULL,
					     approved_by = NULL,
					     approved_at = NULL,
					     updated_at = %s
					 WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::STATUS_DRAFT,
					$next_version,
					$now,
					$prompt_id
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok_upd === false || ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Failed invalidating previous prompt approval.' );
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}

		$updated = $this->find_by_id( $prompt_id );
		if ( $updated === null ) {
			throw new \RuntimeException( 'Updated prompt could not be reloaded.' );
		}
		return $updated;
	}

	/**
	 * Explicitly approve a specific prompt version and store its immutable snapshot + hash.
	 * Duplicate approval of the exact same already-approved version is a safe no-op.
	 *
	 * @return array{ok:bool,already_approved:bool,prompt:?array<string,mixed>,snapshot_hash:string,error_code:string}
	 */
	public function approve_version( int $prompt_id, int $version_number, int $user_id ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return array( 'ok' => false, 'already_approved' => false, 'prompt' => null, 'snapshot_hash' => '', 'error_code' => 'db_unavailable' );
		}

		$prompts_table  = Database::table_name( 'prompts' );
		$versions_table = Database::table_name( 'prompt_versions' );
		$now            = Database::now_utc();

		$wpdb->last_error = '';
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$prompt = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$prompts_table} WHERE id = %d FOR UPDATE", $prompt_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			if ( ! is_array( $prompt ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return array( 'ok' => false, 'already_approved' => false, 'prompt' => null, 'snapshot_hash' => '', 'error_code' => 'not_found' );
			}

			if ( (string) $prompt['status'] === self::STATUS_ARCHIVED ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return array( 'ok' => false, 'already_approved' => false, 'prompt' => $prompt, 'snapshot_hash' => '', 'error_code' => 'archived' );
			}

			// Duplicate approval protection: keep existing immutable snapshot untouched.
			if (
				in_array( (string) $prompt['status'], array( self::STATUS_APPROVED, self::STATUS_USED ), true )
				&& (int) ( $prompt['approved_version'] ?? 0 ) === $version_number
				&& ! empty( $prompt['approved_snapshot_hash'] )
			) {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return array(
					'ok'               => true,
					'already_approved' => true,
					'prompt'           => $prompt,
					'snapshot_hash'    => (string) $prompt['approved_snapshot_hash'],
					'error_code'       => '',
				);
			}

			$version = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$versions_table} WHERE prompt_id = %d AND version_number = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$prompt_id,
					$version_number
				),
				ARRAY_A
			);
			if ( ! is_array( $version ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return array( 'ok' => false, 'already_approved' => false, 'prompt' => $prompt, 'snapshot_hash' => '', 'error_code' => 'version_not_found' );
			}

			$requirements = json_decode( (string) ( $prompt['requirements_json'] ?? '{}' ), true );
			$length_targets = array(
				'preset'    => (string) ( $prompt['length_preset'] ?? LengthController::PRESET_MEDIUM ),
				'min_words' => (int) ( $prompt['min_words'] ?? 900 ),
				'max_words' => (int) ( $prompt['max_words'] ?? 1200 ),
				'min_chars' => isset( $prompt['min_chars'] ) && $prompt['min_chars'] !== null ? (int) $prompt['min_chars'] : null,
				'max_chars' => isset( $prompt['max_chars'] ) && $prompt['max_chars'] !== null ? (int) $prompt['max_chars'] : null,
			);

			$snapshot = array(
				'prompt_id'       => $prompt_id,
				'version_number'  => $version_number,
				'workflow_scope'  => (string) ( $prompt['workflow_scope'] ?? PromptStudioRequest::SCOPE_SINGLE ),
				'system_prompt'   => (string) $version['system_prompt'],
				'user_prompt'     => (string) $version['user_prompt'],
				'language'        => (string) ( $prompt['language'] ?? 'id' ),
				'style'           => (string) ( $prompt['style'] ?? 'informative' ),
				'audience'        => (string) ( $prompt['audience'] ?? '' ),
				'keyword'         => (string) ( $prompt['keyword'] ?? '' ),
				'topic'           => (string) ( $prompt['topic'] ?? '' ),
				'search_intent'   => (string) ( $prompt['search_intent'] ?? 'informational' ),
				'generation_mode' => (string) ( $prompt['generation_mode'] ?? 'ai_only' ),
				'length_targets'  => $length_targets,
				'requirements'    => is_array( $requirements ) ? $requirements : array(),
				'approved_by'     => max( 0, $user_id ),
				'approved_at'     => $now,
			);

			$snapshot_hash = PromptEngine::compute_snapshot_hash( $snapshot );
			$snapshot_json = wp_json_encode( $snapshot );
			if ( ! is_string( $snapshot_json ) || $snapshot_json === '' ) {
				throw new \RuntimeException( 'Failed encoding approved prompt snapshot.' );
			}

			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$versions_table} SET is_approved_snapshot = CASE WHEN version_number = %d THEN 1 ELSE 0 END WHERE prompt_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$version_number,
					$prompt_id
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$wpdb->last_error = '';
			$ok_upd           = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$prompts_table}
					 SET status = %s,
					     approved_version = %d,
					     approved_snapshot_hash = %s,
					     approved_snapshot_json = %s,
					     approved_by = %d,
					     approved_at = %s,
					     updated_at = %s
					 WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::STATUS_APPROVED,
					$version_number,
					$snapshot_hash,
					$snapshot_json,
					max( 0, $user_id ),
					$now,
					$now,
					$prompt_id
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $ok_upd === false || ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Failed persisting approved prompt snapshot.' );
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array( 'ok' => false, 'already_approved' => false, 'prompt' => null, 'snapshot_hash' => '', 'error_code' => 'approve_failed' );
		}

		return array(
			'ok'               => true,
			'already_approved' => false,
			'prompt'           => $this->find_by_id( $prompt_id ),
			'snapshot_hash'    => $snapshot_hash,
			'error_code'       => '',
		);
	}

	/**
	 * Transition an approved prompt to `used` while keeping its immutable snapshot intact.
	 */
	public function mark_used( int $prompt_id ): bool {
		global $wpdb;
		if ( $prompt_id <= 0 || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = Database::table_name( 'prompts' );
		$now   = Database::now_utc();
		$res   = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_USED,
				$now,
				$prompt_id,
				self::STATUS_APPROVED
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $res !== false;
	}

	public function archive( int $prompt_id ): bool {
		global $wpdb;
		if ( $prompt_id <= 0 || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = Database::table_name( 'prompts' );
		$now   = Database::now_utc();
		$res   = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_ARCHIVED,
				$now,
				$prompt_id
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $res !== false;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_by_id( int $prompt_id ): ?array {
		global $wpdb;
		if ( $prompt_id <= 0 || ! is_object( $wpdb ) || ! Database::table_exists( 'prompts' ) ) {
			return null;
		}
		$table = Database::table_name( 'prompts' );
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $prompt_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function find_version( int $prompt_id, int $version_number ): ?array {
		global $wpdb;
		if ( $prompt_id <= 0 || $version_number <= 0 || ! is_object( $wpdb ) || ! Database::table_exists( 'prompt_versions' ) ) {
			return null;
		}
		$table = Database::table_name( 'prompt_versions' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE prompt_id = %d AND version_number = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$prompt_id,
				$version_number
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function list_versions( int $prompt_id ): array {
		global $wpdb;
		if ( $prompt_id <= 0 || ! is_object( $wpdb ) || ! Database::table_exists( 'prompt_versions' ) ) {
			return array();
		}
		$table = Database::table_name( 'prompt_versions' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE prompt_id = %d ORDER BY version_number DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$prompt_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,total_pages:int}
	 */
	public function list_prompts(
		?int $user_id = null,
		?string $scope = null,
		?string $status = null,
		int $page = 1,
		int $per_page = 15
	): array {
		global $wpdb;
		$page     = max( 1, $page );
		$per_page = max( 1, min( 50, $per_page ) );

		if ( ! is_object( $wpdb ) || ! Database::table_exists( 'prompts' ) ) {
			return array( 'items' => array(), 'total' => 0, 'page' => $page, 'total_pages' => 1 );
		}

		$table  = Database::table_name( 'prompts' );
		$where  = array( '1=1' );
		$params = array();

		if ( $user_id !== null && $user_id > 0 ) {
			$where[]  = 'user_id = %d';
			$params[] = $user_id;
		}
		if ( $scope !== null && in_array( $scope, PromptStudioRequest::SCOPES, true ) ) {
			$where[]  = 'workflow_scope = %s';
			$params[] = $scope;
		}
		if ( $status !== null && in_array( $status, self::ALL_STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = ! empty( $params )
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$offset   = ( $page - 1 ) * $per_page;
		$list_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$lparams  = array_merge( $params, array( $per_page, $offset ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( $list_sql, ...$lparams ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items'       => is_array( $rows ) ? $rows : array(),
			'total'       => $total,
			'page'        => $page,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Fetch approved/used prompts eligible for handoff to Single or Bulk generator.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_approved_for_scope( string $scope, ?int $user_id = null, int $limit = 30 ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! Database::table_exists( 'prompts' ) ) {
			return array();
		}
		if ( ! in_array( $scope, PromptStudioRequest::SCOPES, true ) ) {
			return array();
		}

		$table  = Database::table_name( 'prompts' );
		$limit  = max( 1, min( 100, $limit ) );
		$params = array( $scope, self::STATUS_APPROVED, self::STATUS_USED );
		$user_sql = '';
		if ( $user_id !== null && $user_id > 0 ) {
			$user_sql = 'AND user_id = %d';
			$params[] = $user_id;
		}
		$params[] = $limit;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, title, workflow_scope, keyword, topic, language, style, audience, generation_mode, length_preset, min_words, max_words, min_chars, max_chars, status, approved_version, approved_snapshot_hash, approved_at
				 FROM {$table}
				 WHERE workflow_scope = %s
				   AND status IN (%s, %s)
				   AND approved_snapshot_hash IS NOT NULL
				   {$user_sql}
				 ORDER BY approved_at DESC, id DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fail-closed verification of an approved immutable snapshot payload and hash.
	 *
	 * @param array<string,mixed> $prompt_row
	 * @return array{ok:bool,error_code:string,snapshot:?array<string,mixed>,snapshot_hash:string}
	 */
	public static function verify_snapshot_integrity( array $prompt_row, ?string $expected_hash = null ): array {
		$status = (string) ( $prompt_row['status'] ?? '' );
		if ( ! in_array( $status, array( self::STATUS_APPROVED, self::STATUS_USED ), true ) ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_not_approved',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		$stored_hash = (string) ( $prompt_row['approved_snapshot_hash'] ?? '' );
		$raw_json    = (string) ( $prompt_row['approved_snapshot_json'] ?? '' );
		if ( preg_match( '/^[a-f0-9]{64}$/', $stored_hash ) !== 1 || $raw_json === '' ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_snapshot_missing',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		$snapshot = json_decode( $raw_json, true );
		if ( ! is_array( $snapshot ) ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_snapshot_corrupt',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		$computed = PromptEngine::compute_snapshot_hash( $snapshot );
		if ( ! hash_equals( $stored_hash, $computed ) ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_snapshot_tampered',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		if ( $expected_hash !== null && $expected_hash !== '' && ! hash_equals( $stored_hash, strtolower( trim( $expected_hash ) ) ) ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_hash_mismatch',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		$sys_p  = trim( (string) ( $snapshot['system_prompt'] ?? '' ) );
		$user_p = trim( (string) ( $snapshot['user_prompt'] ?? '' ) );
		if ( $sys_p === '' || $user_p === '' ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_snapshot_empty',
				'snapshot'      => null,
				'snapshot_hash' => '',
			);
		}

		return array(
			'ok'            => true,
			'error_code'    => '',
			'snapshot'      => $snapshot,
			'snapshot_hash' => $stored_hash,
		);
	}
}
