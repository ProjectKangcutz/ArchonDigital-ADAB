<?php
/**
 * Isolated persistence and encryption boundary for Research providers
 * (`adab_provider_configs` rows with `name = 'research'`).
 *
 * Security & isolation guarantees:
 * - Strictly isolated from LLM provider rows (`name = 'default'`). Saving,
 *   activating, or clearing Tavily NEVER alters Gemini/OpenAI rows.
 * - Encrypts API keys via SecretManager (Sodium / OpenSSL AES-256-GCM);
 *   fails closed without ADAB_MASTER_KEY.
 * - Preserves existing ciphertext when api_key input is blank.
 * - Zeroes local plaintext key buffers via sodium_memzero().
 * - Never returns plaintext or ciphertext in get() / get_all() metadata.
 * - Mutates strictly under MySQL GET_LOCK + InnoDB transaction.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;

defined( 'ABSPATH' ) || exit;

final class ResearchConfigRepository {

	public const SCOPE_NAME                  = 'research';
	public const DEFAULT_TIMEOUT_SECONDS     = 30;
	public const MIN_TIMEOUT_SECONDS         = 5;
	public const MAX_TIMEOUT_SECONDS         = 60;
	public const CONNECTION_TEST_MAX_TIMEOUT = 30;
	public const DEFAULT_KEY_VERSION         = 1;

	/** @var ResearchProviderRegistry */
	private $registry;

	public function __construct( ?ResearchProviderRegistry $registry = null ) {
		$this->registry = $registry ?? new ResearchProviderRegistry();
	}

	public static function sanitize_timeout( int $seconds ): int {
		if ( $seconds <= 0 ) {
			return self::DEFAULT_TIMEOUT_SECONDS;
		}
		return max( self::MIN_TIMEOUT_SECONDS, min( self::MAX_TIMEOUT_SECONDS, $seconds ) );
	}

	public static function connection_test_timeout( int $configured_timeout ): int {
		return min( self::CONNECTION_TEST_MAX_TIMEOUT, self::sanitize_timeout( $configured_timeout ) );
	}

	public static function sanitize_search_depth( string $depth ): string {
		$clean = strtolower( trim( $depth ) );
		return in_array( $clean, ResearchRequest::DEPTHS, true )
			? $clean
			: ResearchRequest::DEFAULT_SEARCH_DEPTH;
	}

	public static function sanitize_max_results( int $max_results ): int {
		if ( $max_results <= 0 ) {
			return ResearchRequest::DEFAULT_MAX_RESULTS;
		}
		return max( ResearchRequest::MIN_RESULTS, min( ResearchRequest::MAX_RESULTS, $max_results ) );
	}

	/**
	 * @return array<string,array{
	 *   provider:string,
	 *   timeout_seconds:int,
	 *   default_search_depth:string,
	 *   default_max_results:int,
	 *   is_active:bool,
	 *   has_key:bool,
	 *   key_alg:?string,
	 *   key_version:int,
	 *   updated_at:?string
	 * }>
	 */
	public function get_all(): array {
		global $wpdb;

		$table = Database::table_name( 'provider_configs' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT provider, encrypted_key, key_alg, key_version, settings_json, is_active, updated_at
				 FROM {$table}
				 WHERE name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::SCOPE_NAME
			),
			ARRAY_A
		);

		$by_provider = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['provider'] ) ) {
					$by_provider[ (string) $row['provider'] ] = $row;
				}
			}
		}

		$result = array();
		foreach ( $this->registry->all() as $id => $adapter ) {
			$row           = $by_provider[ $id ] ?? null;
			$result[ $id ] = $this->hydrate_safe_config( $adapter, $row );
		}

		return $result;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function get( string $provider ): ?array {
		$adapter = $this->registry->get( $provider );
		if ( $adapter === null ) {
			return null;
		}

		$row = $this->fetch_raw_row( $provider );
		return $this->hydrate_safe_config( $adapter, $row );
	}

	public function get_active_provider(): ?string {
		global $wpdb;

		$table  = Database::table_name( 'provider_configs' );
		$active = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT provider FROM {$table} WHERE name = %s AND is_active = 1 ORDER BY id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::SCOPE_NAME
			)
		);

		if ( ! is_string( $active ) || $active === '' || ! $this->registry->has( $active ) ) {
			return null;
		}

		return $active;
	}

	/**
	 * Persist a research provider config and optional encrypted API key.
	 *
	 * @param array{
	 *   timeout_seconds?:int,
	 *   default_search_depth?:string,
	 *   default_max_results?:int,
	 *   api_key?:string,
	 *   is_active?:bool
	 * } $data
	 * @throws ProviderException
	 * @throws SecretUnavailableException
	 */
	public function save( string $provider, array $data, ?SecretManager $secrets = null ): void {
		$adapter = $this->registry->get( $provider );
		if ( $adapter === null ) {
			throw new ProviderException( 'unknown_research_provider', __( 'Unsupported research provider selected.', 'archondigital-autoblog' ) );
		}

		$timeout = isset( $data['timeout_seconds'] )
			? self::sanitize_timeout( (int) $data['timeout_seconds'] )
			: self::DEFAULT_TIMEOUT_SECONDS;

		$depth = isset( $data['default_search_depth'] )
			? self::sanitize_search_depth( (string) $data['default_search_depth'] )
			: ResearchRequest::DEFAULT_SEARCH_DEPTH;

		$max_results = isset( $data['default_max_results'] )
			? self::sanitize_max_results( (int) $data['default_max_results'] )
			: ResearchRequest::DEFAULT_MAX_RESULTS;

		$api_key    = isset( $data['api_key'] ) ? trim( (string) $data['api_key'] ) : '';
		$set_active = isset( $data['is_active'] ) ? (bool) $data['is_active'] : null;

		$encrypted_payload = null;
		if ( $api_key !== '' ) {
			$secrets = $secrets ?? SecretManager::from_config();
			try {
				if ( ! $secrets->is_available() ) {
					throw new SecretUnavailableException( 'Secret encryption is unavailable.' );
				}
				$encrypted_payload = $secrets->encrypt( $api_key );
			} finally {
				if ( function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $api_key );
				}
			}
		}

		$settings_json = (string) wp_json_encode(
			array(
				'timeout_seconds'      => $timeout,
				'default_search_depth' => $depth,
				'default_max_results'  => $max_results,
			)
		);

		$this->with_lock(
			function () use ( $provider, $settings_json, $encrypted_payload, $set_active ) {
				$this->persist_single_row( $provider, $settings_json, $encrypted_payload, $set_active );
			}
		);
	}

	public function clear_key( string $provider ): bool {
		if ( ! $this->registry->has( $provider ) ) {
			return false;
		}

		$cleared = false;
		$this->with_lock(
			function () use ( $provider, &$cleared ) {
				global $wpdb;
				$table   = Database::table_name( 'provider_configs' );
				$now     = Database::now_utc();
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table}
						 SET encrypted_key = NULL, key_alg = NULL, key_nonce = NULL, key_tag = NULL, is_active = 0, updated_at = %s
						 WHERE provider = %s AND name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$now,
						$provider,
						self::SCOPE_NAME
					)
				);
				$cleared = $updated !== false;
			}
		);

		return $cleared;
	}

	/**
	 * @throws SecretUnavailableException
	 * @throws SecretDecryptionException
	 */
	public function decrypt_key( string $provider, ?SecretManager $secrets = null ): ?string {
		if ( ! $this->registry->has( $provider ) ) {
			return null;
		}

		$row = $this->fetch_raw_row( $provider );
		if ( $row === null || empty( $row['encrypted_key'] ) ) {
			return null;
		}

		$secrets = $secrets ?? SecretManager::from_config();
		return $secrets->decrypt(
			array(
				'v'          => SecretManager::FORMAT_VERSION,
				'alg'        => isset( $row['key_alg'] ) ? (string) $row['key_alg'] : '',
				'nonce'      => isset( $row['key_nonce'] ) ? (string) $row['key_nonce'] : '',
				'ciphertext' => (string) $row['encrypted_key'],
				'tag'        => isset( $row['key_tag'] ) && $row['key_tag'] !== '' ? (string) $row['key_tag'] : null,
			)
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function fetch_raw_row( string $provider ): ?array {
		global $wpdb;

		$table = Database::table_name( 'provider_configs' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, provider, name, encrypted_key, key_alg, key_nonce, key_tag, key_version, settings_json, is_active, created_at, updated_at
				 FROM {$table}
				 WHERE provider = %s AND name = %s
				 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$provider,
				self::SCOPE_NAME
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string,mixed>|null $row
	 * @return array<string,mixed>
	 */
	private function hydrate_safe_config( ResearchProviderInterface $adapter, ?array $row ): array {
		$timeout     = self::DEFAULT_TIMEOUT_SECONDS;
		$depth       = ResearchRequest::DEFAULT_SEARCH_DEPTH;
		$max_results = ResearchRequest::DEFAULT_MAX_RESULTS;

		if ( is_array( $row ) && isset( $row['settings_json'] ) && is_string( $row['settings_json'] ) && $row['settings_json'] !== '' ) {
			$decoded = json_decode( $row['settings_json'], true );
			if ( is_array( $decoded ) ) {
				if ( isset( $decoded['timeout_seconds'] ) ) {
					$timeout = self::sanitize_timeout( (int) $decoded['timeout_seconds'] );
				}
				if ( isset( $decoded['default_search_depth'] ) && is_string( $decoded['default_search_depth'] ) ) {
					$depth = self::sanitize_search_depth( $decoded['default_search_depth'] );
				}
				if ( isset( $decoded['default_max_results'] ) ) {
					$max_results = self::sanitize_max_results( (int) $decoded['default_max_results'] );
				}
			}
		}

		$has_key = is_array( $row ) && ! empty( $row['encrypted_key'] );

		return array(
			'provider'             => $adapter->id(),
			'timeout_seconds'      => $timeout,
			'default_search_depth' => $depth,
			'default_max_results'  => $max_results,
			'is_active'            => is_array( $row ) && (int) ( $row['is_active'] ?? 0 ) === 1,
			'has_key'              => $has_key,
			'key_alg'              => $has_key && isset( $row['key_alg'] ) ? (string) $row['key_alg'] : null,
			'key_version'          => is_array( $row ) && isset( $row['key_version'] ) ? (int) $row['key_version'] : self::DEFAULT_KEY_VERSION,
			'updated_at'           => is_array( $row ) && isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
		);
	}

	/**
	 * @param array{v:int,alg:string,nonce:string,ciphertext:string,tag:?string}|null $encrypted_payload
	 */
	private function persist_single_row( string $provider, string $settings_json, ?array $encrypted_payload, ?bool $set_active ): void {
		global $wpdb;

		$table    = Database::table_name( 'provider_configs' );
		$now      = Database::now_utc();
		$existing = $this->fetch_raw_row( $provider );

		if ( $set_active === true ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET is_active = 0, updated_at = %s WHERE name = %s AND provider <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$now,
					self::SCOPE_NAME,
					$provider
				)
			);
		}

		$is_active = $set_active !== null
			? ( $set_active ? 1 : 0 )
			: ( is_array( $existing ) ? (int) ( $existing['is_active'] ?? 0 ) : 0 );

		if ( $existing !== null ) {
			if ( $encrypted_payload !== null ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table}
						 SET encrypted_key = %s, key_alg = %s, key_nonce = %s, key_tag = %s, key_version = %d, settings_json = %s, is_active = %d, updated_at = %s
						 WHERE provider = %s AND name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$encrypted_payload['ciphertext'],
						$encrypted_payload['alg'],
						$encrypted_payload['nonce'],
						$encrypted_payload['tag'],
						self::DEFAULT_KEY_VERSION,
						$settings_json,
						$is_active,
						$now,
						$provider,
						self::SCOPE_NAME
					)
				);
			} else {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table}
						 SET settings_json = %s, is_active = %d, updated_at = %s
						 WHERE provider = %s AND name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$settings_json,
						$is_active,
						$now,
						$provider,
						self::SCOPE_NAME
					)
				);
			}
			return;
		}

		if ( $encrypted_payload !== null ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table}
					 (provider, name, encrypted_key, key_alg, key_nonce, key_tag, key_version, settings_json, is_active, created_at, updated_at)
					 VALUES (%s, %s, %s, %s, %s, %s, %d, %s, %d, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$provider,
					self::SCOPE_NAME,
					$encrypted_payload['ciphertext'],
					$encrypted_payload['alg'],
					$encrypted_payload['nonce'],
					$encrypted_payload['tag'],
					self::DEFAULT_KEY_VERSION,
					$settings_json,
					$is_active,
					$now,
					$now
				)
			);
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table}
					 (provider, name, encrypted_key, key_alg, key_nonce, key_tag, key_version, settings_json, is_active, created_at, updated_at)
					 VALUES (%s, %s, NULL, NULL, NULL, NULL, %d, %s, %d, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$provider,
					self::SCOPE_NAME,
					self::DEFAULT_KEY_VERSION,
					$settings_json,
					$is_active,
					$now,
					$now
				)
			);
		}
	}

	/**
	 * @param callable():void $fn
	 */
	private function with_lock( callable $fn ): void {
		global $wpdb;

		$lock_name = 'adab_res_cfg_' . md5( Database::table_name( 'provider_configs' ) );
		$locked    = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock_name ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			$fn();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		} finally {
			if ( $locked === 1 ) {
				$wpdb->query(
					$wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				);
			}
		}
	}
}
