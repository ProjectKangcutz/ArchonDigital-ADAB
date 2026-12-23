<?php
/**
 * Persistence and encryption boundary for `adab_provider_configs`.
 *
 * Security & consistency guarantees:
 * - API keys are encrypted via SecretManager (Sodium / OpenSSL AES-256-GCM)
 *   before touching the database; fails closed without ADAB_MASTER_KEY.
 * - Plaintext keys are never returned by get()/get_all() and never written
 *   into settings_json.
 * - Leaving api_key empty on save preserves the previously stored ciphertext.
 * - At most one provider row may have is_active = 1; updates execute inside
 *   a MySQL advisory lock + InnoDB transaction to prevent concurrent races.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;

defined( 'ABSPATH' ) || exit;

final class ProviderConfigRepository {

	public const DEFAULT_NAME                 = 'default';
	public const DEFAULT_TIMEOUT_SECONDS      = 30;
	public const MIN_TIMEOUT_SECONDS          = 5;
	public const MAX_TIMEOUT_SECONDS          = 120;
	public const CONNECTION_TEST_MAX_TIMEOUT  = 30;
	public const DEFAULT_KEY_VERSION          = 1;

	/** @var ProviderRegistry */
	private $registry;

	public function __construct( ?ProviderRegistry $registry = null ) {
		$this->registry = $registry ?? new ProviderRegistry();
	}

	/**
	 * Clamp a user-supplied API timeout into the allowed 5..120s range.
	 */
	public static function sanitize_timeout( int $seconds ): int {
		if ( $seconds <= 0 ) {
			return self::DEFAULT_TIMEOUT_SECONDS;
		}
		return max( self::MIN_TIMEOUT_SECONDS, min( self::MAX_TIMEOUT_SECONDS, $seconds ) );
	}

	/**
	 * Derive the bounded connection-test timeout (5..30s) from stored config.
	 */
	public static function connection_test_timeout( int $configured_timeout ): int {
		$clamped = self::sanitize_timeout( $configured_timeout );
		return min( self::CONNECTION_TEST_MAX_TIMEOUT, $clamped );
	}

	/**
	 * Return safe, non-secret configuration metadata for all registered providers.
	 *
	 * @return array<string,array{
	 *   provider:string,
	 *   model:string,
	 *   timeout_seconds:int,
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
				self::DEFAULT_NAME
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
			$row             = $by_provider[ $id ] ?? null;
			$result[ $id ]   = $this->hydrate_safe_config( $adapter, $row );
		}

		return $result;
	}

	/**
	 * Return safe non-secret configuration for a single registered provider.
	 */
	public function get( string $provider ): ?array {
		$adapter = $this->registry->get( $provider );
		if ( $adapter === null ) {
			return null;
		}

		$row = $this->fetch_raw_row( $provider );
		return $this->hydrate_safe_config( $adapter, $row );
	}

	/**
	 * Return the active provider ID, or null when none is active.
	 */
	public function get_active_provider(): ?string {
		global $wpdb;

		$table  = Database::table_name( 'provider_configs' );
		$active = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT provider FROM {$table} WHERE name = %s AND is_active = 1 ORDER BY id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::DEFAULT_NAME
			)
		);

		if ( ! is_string( $active ) || $active === '' || ! $this->registry->has( $active ) ) {
			return null;
		}

		return $active;
	}

	/**
	 * Persist a single provider's configuration (and optionally activate it).
	 *
	 * @param array{model?:string,timeout_seconds?:int,api_key?:string,is_active?:bool} $data
	 * @throws ProviderException
	 * @throws SecretUnavailableException
	 */
	public function save( string $provider, array $data, ?SecretManager $secrets = null ): void {
		$adapter = $this->registry->get( $provider );
		if ( $adapter === null ) {
			throw new ProviderException( 'unknown_provider', __( 'Unsupported provider selected.', 'archondigital-autoblog' ) );
		}

		$raw_model = isset( $data['model'] ) ? (string) $data['model'] : '';
		$model     = $raw_model !== '' ? $adapter->normalize_model( $raw_model ) : $adapter->default_model();
		if ( ! $adapter->is_valid_model_format( $model ) ) {
			throw new ProviderException( 'invalid_model', __( 'Invalid model identifier format.', 'archondigital-autoblog' ) );
		}

		$timeout   = isset( $data['timeout_seconds'] )
			? self::sanitize_timeout( (int) $data['timeout_seconds'] )
			: self::DEFAULT_TIMEOUT_SECONDS;
		$api_key   = isset( $data['api_key'] ) ? trim( (string) $data['api_key'] ) : '';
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

		$settings_json = wp_json_encode(
			array(
				'model'           => $model,
				'timeout_seconds' => $timeout,
			)
		);

		$this->with_lock(
			function () use ( $provider, $settings_json, $encrypted_payload, $set_active ) {
				$this->persist_single_row( $provider, (string) $settings_json, $encrypted_payload, $set_active );
			}
		);
	}

	/**
	 * Atomically save multiple providers and enforce at most one active provider.
	 *
	 * @param string|null $active_provider Provider ID to mark active, or null for none.
	 * @param array<string,array{model?:string,timeout_seconds?:int,api_key?:string}> $configs
	 * @throws ProviderException
	 * @throws SecretUnavailableException
	 */
	public function save_all( ?string $active_provider, array $configs, ?SecretManager $secrets = null ): void {
		if ( $active_provider !== null && $active_provider !== '' && ! $this->registry->has( $active_provider ) ) {
			throw new ProviderException( 'unknown_provider', __( 'Unsupported active provider selected.', 'archondigital-autoblog' ) );
		}
		$active_target = ( $active_provider !== null && $active_provider !== '' ) ? $active_provider : null;

		$prepared = array();
		foreach ( $this->registry->all() as $id => $adapter ) {
			$input     = $configs[ $id ] ?? array();
			$raw_model = isset( $input['model'] ) ? (string) $input['model'] : '';
			$model     = $raw_model !== '' ? $adapter->normalize_model( $raw_model ) : $adapter->default_model();
			if ( ! $adapter->is_valid_model_format( $model ) ) {
				throw new ProviderException( 'invalid_model', __( 'Invalid model identifier format.', 'archondigital-autoblog' ) );
			}

			$timeout = isset( $input['timeout_seconds'] )
				? self::sanitize_timeout( (int) $input['timeout_seconds'] )
				: self::DEFAULT_TIMEOUT_SECONDS;
			$api_key = isset( $input['api_key'] ) ? trim( (string) $input['api_key'] ) : '';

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

			$prepared[ $id ] = array(
				'settings_json'     => (string) wp_json_encode(
					array(
						'model'           => $model,
						'timeout_seconds' => $timeout,
					)
				),
				'encrypted_payload' => $encrypted_payload,
				'is_active'         => ( $active_target === $id ),
			);
		}

		$this->with_lock(
			function () use ( $prepared, $active_target ) {
				global $wpdb;
				$table = Database::table_name( 'provider_configs' );
				$now   = Database::now_utc();

				if ( $active_target === null ) {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE {$table} SET is_active = 0, updated_at = %s WHERE name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$now,
							self::DEFAULT_NAME
						)
					);
				}

				foreach ( $prepared as $id => $entry ) {
					$this->persist_single_row(
						$id,
						$entry['settings_json'],
						$entry['encrypted_payload'],
						$entry['is_active']
					);
				}
			}
		);
	}

	/**
	 * Atomically set the active provider (or deactivate all when null).
	 *
	 * @throws ProviderException
	 */
	public function set_active_provider( ?string $provider ): void {
		if ( $provider !== null && $provider !== '' && ! $this->registry->has( $provider ) ) {
			throw new ProviderException( 'unknown_provider', __( 'Unsupported provider selected.', 'archondigital-autoblog' ) );
		}
		$target = ( $provider !== null && $provider !== '' ) ? $provider : null;

		$this->with_lock(
			function () use ( $target ) {
				global $wpdb;
				$table = Database::table_name( 'provider_configs' );
				$now   = Database::now_utc();

				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET is_active = 0, updated_at = %s WHERE name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$now,
						self::DEFAULT_NAME
					)
				);

				if ( $target !== null ) {
					$adapter = $this->registry->get( $target );
					$existing = $this->fetch_raw_row( $target );
					if ( $existing === null && $adapter !== null ) {
						$settings = (string) wp_json_encode(
							array(
								'model'           => $adapter->default_model(),
								'timeout_seconds' => self::DEFAULT_TIMEOUT_SECONDS,
							)
						);
						$this->persist_single_row( $target, $settings, null, true );
					} else {
						$wpdb->query(
							$wpdb->prepare(
								"UPDATE {$table} SET is_active = 1, updated_at = %s WHERE provider = %s AND name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								$now,
								$target,
								self::DEFAULT_NAME
							)
						);
					}
				}
			}
		);
	}

	/**
	 * Explicitly clear a provider's encrypted API key and deactivate it.
	 */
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
						self::DEFAULT_NAME
					)
				);
				$cleared = $updated !== false;
			}
		);

		return $cleared;
	}

	/**
	 * Decrypt a stored provider API key on the server for outbound API use.
	 * Returns null when no key is stored. Fails closed on crypto errors.
	 *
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
				self::DEFAULT_NAME
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string,mixed>|null $row
	 * @return array<string,mixed>
	 */
	private function hydrate_safe_config( ProviderInterface $adapter, ?array $row ): array {
		$model   = $adapter->default_model();
		$timeout = self::DEFAULT_TIMEOUT_SECONDS;

		if ( is_array( $row ) && isset( $row['settings_json'] ) && is_string( $row['settings_json'] ) && $row['settings_json'] !== '' ) {
			$decoded = json_decode( $row['settings_json'], true );
			if ( is_array( $decoded ) ) {
				if ( isset( $decoded['model'] ) && is_string( $decoded['model'] ) && $adapter->is_valid_model_format( $decoded['model'] ) ) {
					$model = $adapter->normalize_model( $decoded['model'] );
				}
				if ( isset( $decoded['timeout_seconds'] ) ) {
					$timeout = self::sanitize_timeout( (int) $decoded['timeout_seconds'] );
				}
			}
		}

		$has_key = is_array( $row ) && ! empty( $row['encrypted_key'] );

		return array(
			'provider'        => $adapter->id(),
			'model'           => $model,
			'timeout_seconds' => $timeout,
			'is_active'       => is_array( $row ) && (int) ( $row['is_active'] ?? 0 ) === 1,
			'has_key'         => $has_key,
			'key_alg'         => $has_key && isset( $row['key_alg'] ) ? (string) $row['key_alg'] : null,
			'key_version'     => is_array( $row ) && isset( $row['key_version'] ) ? (int) $row['key_version'] : self::DEFAULT_KEY_VERSION,
			'updated_at'      => is_array( $row ) && isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
		);
	}

	/**
	 * Execute a single row upsert inside an already-locked transaction.
	 *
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
					self::DEFAULT_NAME,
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
						self::DEFAULT_NAME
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
						self::DEFAULT_NAME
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
					self::DEFAULT_NAME,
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
					self::DEFAULT_NAME,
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
	 * Serialize provider-config mutations with an advisory lock + InnoDB transaction.
	 *
	 * @param callable():void $fn
	 */
	private function with_lock( callable $fn ): void {
		global $wpdb;

		$lock_name = 'adab_prov_cfg_' . md5( Database::table_name( 'provider_configs' ) );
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
