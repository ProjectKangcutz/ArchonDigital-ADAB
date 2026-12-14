<?php
/**
 * Parent-First InnoDB 7-state transaction executor (Stage 5).
 *
 * Enforces:
 * - Anti-nested transaction guard (`$tx_depth > 0` throws `\LogicException`).
 * - Poisoned-connection rejection (after indeterminate START/ROLLBACK/COMMIT).
 * - Verified `START TRANSACTION` before acquiring Parent-First `FOR UPDATE` lock.
 * - Parent batch `FOR UPDATE` lock before invoking callback (and job `FOR UPDATE`
 *   in `run_job_scoped_tx()`), rolling back cleanly if parent/job is missing.
 * - Explicit `tx_action` ('COMMIT' | 'ROLLBACK') contract on callback returns.
 * - Single rollback owner (`rollback_active_tx_once()`), preventing double
 *   rollback and forbidding ROLLBACK after `commit_attempted`.
 * - Non-DB diagnostic logging (`error_log()` only) so `$wpdb->last_error`
 *   and poisoned connections are never abused for in-TX logging.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class BatchTxExecutor {

	public const STATE_NOT_STARTED        = 'not_started';
	public const STATE_ACTIVE             = 'active';
	public const STATE_ROLLBACK_ATTEMPTED = 'rollback_attempted';
	public const STATE_ROLLBACK_VERIFIED  = 'rollback_verified';
	public const STATE_COMMIT_ATTEMPTED   = 'commit_attempted';
	public const STATE_COMMITTED          = 'committed';
	public const STATE_INDETERMINATE      = 'indeterminate';

	/** @var int */
	private static $tx_depth = 0;

	/** @var array<int,bool> Connection object IDs poisoned by indeterminate TX */
	private static $poisoned_connections = array();

	public static function current_depth(): int {
		return self::$tx_depth;
	}

	public static function is_connection_poisoned( ?object $db = null ): bool {
		global $wpdb;
		$conn = $db ?? $wpdb;
		if ( ! is_object( $conn ) ) {
			return false;
		}
		return ! empty( self::$poisoned_connections[ spl_object_id( $conn ) ] );
	}

	public static function poison_connection( object $conn ): void {
		self::$poisoned_connections[ spl_object_id( $conn ) ] = true;
	}

	/**
	 * Strictly for deterministic unit tests restoring shared `$wpdb` after
	 * simulated connection-poisoning scenarios.
	 */
	public static function reset_connection_poison_for_test( ?object $db = null ): void {
		global $wpdb;
		$conn = $db ?? $wpdb;
		if ( is_object( $conn ) ) {
			unset( self::$poisoned_connections[ spl_object_id( $conn ) ] );
		}
	}

	/**
	 * Lightweight connectivity check on a DB connection before attempting recovery.
	 */
	public static function is_connection_healthy( ?object $db = null ): bool {
		global $wpdb;
		$conn = $db ?? $wpdb;
		if ( ! is_object( $conn ) || self::is_connection_poisoned( $conn ) ) {
			return false;
		}
		try {
			$conn->last_error = '';
			$val              = $conn->get_var( 'SELECT 1' );
			if ( isset( $conn->last_error ) && $conn->last_error !== '' ) {
				return false;
			}
			return is_numeric( $val ) && (int) $val === 1;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Assert a SQL operation succeeded. Zero affected rows (`0`) is valid;
	 * `false` or non-empty `$conn->last_error` throws `\RuntimeException`.
	 *
	 * @param mixed $result
	 * @throws \RuntimeException
	 */
	public static function assert_sql_ok( object $conn, $result, string $context = 'SQL operation failed' ): void {
		$err = isset( $conn->last_error ) ? (string) $conn->last_error : '';
		if ( $result === false || $err !== '' ) {
			throw new \RuntimeException( $context . ( $err !== '' ? ': ' . self::redact_text( $err ) : '' ) );
		}
	}

	/**
	 * Execute a Parent-First InnoDB transaction locking `adab_batches` row first.
	 *
	 * Callback signature:
	 *   fn( object $conn, array $batch_row, ?int $connection_id ): array{tx_action:'COMMIT'|'ROLLBACK',...}
	 *
	 * @return array<string,mixed>
	 * @throws \LogicException On nested transaction or invalid callback contract.
	 * @throws TransactionIndeterminateException When START, ROLLBACK, or COMMIT enters indeterminate state.
	 * @throws \Throwable When callback throws and ROLLBACK succeeds cleanly.
	 */
	public static function run_parent_first_tx( int $batch_id, callable $callback, ?object $db = null ): array {
		global $wpdb;
		$conn = $db ?? $wpdb;

		if ( ! is_object( $conn ) ) {
			throw new \RuntimeException( 'Database connection is unavailable.' );
		}
		if ( $batch_id <= 0 ) {
			throw new \InvalidArgumentException( 'Batch ID must be positive.' );
		}
		if ( self::is_connection_poisoned( $conn ) ) {
			throw new TransactionIndeterminateException(
				'Database connection is poisoned by an earlier indeterminate transaction.',
				'preflight',
				self::STATE_INDETERMINATE
			);
		}
		if ( self::$tx_depth > 0 ) {
			throw new \LogicException( 'Nested transactions are forbidden inside BatchTxExecutor.' );
		}

		$tx_state = self::STATE_NOT_STARTED;
		self::$tx_depth++;

		$rollback_once = static function ( string $reason ) use ( $conn, &$tx_state, $batch_id ): bool {
			if ( $tx_state !== self::STATE_ACTIVE ) {
				return false;
			}
			$tx_state    = self::STATE_ROLLBACK_ATTEMPTED;
			$prior_error = isset( $conn->last_error ) ? (string) $conn->last_error : '';

			try {
				$conn->last_error = '';
				$rb               = $conn->query( 'ROLLBACK' );
				$rb_err           = isset( $conn->last_error ) ? (string) $conn->last_error : '';
				if ( $rb === false || $rb_err !== '' ) {
					$tx_state = self::STATE_INDETERMINATE;
					self::poison_connection( $conn );
					self::safe_log_tx_diagnostic(
						'rollback_failed',
						$batch_id,
						null,
						$reason . ' | prior=' . $prior_error . ' | rb=' . $rb_err
					);
					return false;
				}
				$tx_state = self::STATE_ROLLBACK_VERIFIED;
				return true;
			} catch ( \Throwable $e ) {
				$tx_state = self::STATE_INDETERMINATE;
				self::poison_connection( $conn );
				self::safe_log_tx_diagnostic(
					'rollback_threw',
					$batch_id,
					null,
					$reason . ' | prior=' . $prior_error . ' | ex=' . $e->getMessage()
				);
				return false;
			}
		};

		try {
			try {
				$conn->last_error = '';
				$started          = $conn->query( 'START TRANSACTION' );
				$start_err        = isset( $conn->last_error ) ? (string) $conn->last_error : '';
				if ( $started === false || $start_err !== '' ) {
					$tx_state = self::STATE_INDETERMINATE;
					self::poison_connection( $conn );
					self::safe_log_tx_diagnostic( 'start_transaction_failed', $batch_id, null, $start_err );
					throw new TransactionIndeterminateException(
						'START TRANSACTION failed; connection state is indeterminate.',
						'start',
						self::STATE_INDETERMINATE
					);
				}
				$tx_state = self::STATE_ACTIVE;
			} catch ( TransactionIndeterminateException $e ) {
				throw $e;
			} catch ( \Throwable $e ) {
				$tx_state = self::STATE_INDETERMINATE;
				self::poison_connection( $conn );
				self::safe_log_tx_diagnostic( 'start_transaction_threw', $batch_id, null, $e->getMessage() );
				throw new TransactionIndeterminateException(
					'START TRANSACTION threw an exception; connection state is indeterminate.',
					'start',
					self::STATE_INDETERMINATE,
					$e
				);
			}

			try {
				$conn->last_error = '';
				$cid_raw          = $conn->get_var( 'SELECT CONNECTION_ID()' );
				self::assert_sql_ok( $conn, $cid_raw, 'Failed reading CONNECTION_ID()' );
				$connection_id = is_numeric( $cid_raw ) ? (int) $cid_raw : null;

				$batches_table    = Database::table_name( 'batches' );
				$conn->last_error = '';
				$batch_row        = $conn->get_row(
					$conn->prepare(
						"SELECT * FROM {$batches_table} WHERE id = %d FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$batch_id
					),
					ARRAY_A
				);
				if ( isset( $conn->last_error ) && $conn->last_error !== '' ) {
					throw new \RuntimeException( 'Parent batch FOR UPDATE lock failed: ' . self::redact_text( (string) $conn->last_error ) );
				}

				if ( ! is_array( $batch_row ) ) {
					$rb_ok = $rollback_once( 'parent_batch_not_found' );
					if ( ! $rb_ok ) {
						throw new TransactionIndeterminateException(
							'Parent batch missing and ROLLBACK failed; transaction state is indeterminate.',
							'rollback',
							self::STATE_INDETERMINATE
						);
					}
					return array(
						'ok'        => false,
						'committed' => false,
						'tx_action' => 'ROLLBACK',
						'tx_state'  => self::STATE_ROLLBACK_VERIFIED,
						'status'    => 'batch_not_found',
						'error'     => 'batch_not_found',
					);
				}

				$result = $callback( $conn, $batch_row, $connection_id );

				if ( $tx_state !== self::STATE_ACTIVE ) {
					$tx_state = self::STATE_INDETERMINATE;
					self::poison_connection( $conn );
					throw new TransactionIndeterminateException(
						'Transaction state drifted unexpectedly inside callback.',
						'callback',
						self::STATE_INDETERMINATE
					);
				}

				if ( ! is_array( $result ) || ! isset( $result['tx_action'] ) || ! in_array( $result['tx_action'], array( 'COMMIT', 'ROLLBACK' ), true ) ) {
					throw new \LogicException( 'Transaction callback must return an array with explicit tx_action ("COMMIT" or "ROLLBACK").' );
				}

				if ( $result['tx_action'] === 'ROLLBACK' ) {
					$rb_ok = $rollback_once( 'explicit_callback_rollback' );
					if ( ! $rb_ok ) {
						throw new TransactionIndeterminateException(
							'Explicit ROLLBACK failed; transaction state is indeterminate.',
							'rollback',
							self::STATE_INDETERMINATE
						);
					}
					$result['committed'] = false;
					$result['tx_state']  = self::STATE_ROLLBACK_VERIFIED;
					if ( ! array_key_exists( 'ok', $result ) ) {
						$result['ok'] = false;
					}
					return $result;
				}

				// Explicit COMMIT path — ROLLBACK must NEVER run after this point.
				$tx_state = self::STATE_COMMIT_ATTEMPTED;
				try {
					$conn->last_error = '';
					$cm               = $conn->query( 'COMMIT' );
					$cm_err           = isset( $conn->last_error ) ? (string) $conn->last_error : '';
					if ( $cm === false || $cm_err !== '' ) {
						$tx_state = self::STATE_INDETERMINATE;
						self::poison_connection( $conn );
						self::safe_log_tx_diagnostic( 'commit_failed', $batch_id, null, $cm_err );
						throw new TransactionIndeterminateException(
							'COMMIT outcome indeterminate; recovery required on a separate healthy connection.',
							'commit',
							self::STATE_INDETERMINATE
						);
					}
					$tx_state            = self::STATE_COMMITTED;
					$result['committed'] = true;
					$result['tx_state']  = self::STATE_COMMITTED;
					if ( ! array_key_exists( 'ok', $result ) ) {
						$result['ok'] = true;
					}
					if ( ! isset( $result['connection_id'] ) ) {
						$result['connection_id'] = $connection_id;
					}
					return $result;
				} catch ( TransactionIndeterminateException $e ) {
					throw $e;
				} catch ( \Throwable $e ) {
					$tx_state = self::STATE_INDETERMINATE;
					self::poison_connection( $conn );
					self::safe_log_tx_diagnostic( 'commit_threw', $batch_id, null, $e->getMessage() );
					throw new TransactionIndeterminateException(
						'COMMIT threw an exception; outcome is indeterminate.',
						'commit',
						self::STATE_INDETERMINATE,
						$e
					);
				}
			} catch ( TransactionIndeterminateException $e ) {
				throw $e;
			} catch ( \Throwable $e ) {
				if ( $tx_state === self::STATE_ACTIVE ) {
					$rb_ok = $rollback_once( 'callback_exception: ' . $e->getMessage() );
					if ( ! $rb_ok ) {
						throw new TransactionIndeterminateException(
							'Callback failed and ROLLBACK outcome is indeterminate.',
							'rollback',
							self::STATE_INDETERMINATE,
							$e
						);
					}
					throw $e;
				}
				$tx_state = self::STATE_INDETERMINATE;
				self::poison_connection( $conn );
				throw new TransactionIndeterminateException(
					'Unexpected transaction failure outside active state.',
					'unknown',
					self::STATE_INDETERMINATE,
					$e
				);
			}
		} finally {
			self::$tx_depth = max( 0, self::$tx_depth - 1 );
		}
	}

	/**
	 * Acquire Parent batch lock (`FOR UPDATE`) and immediately lock the target
	 * child job (`FOR UPDATE`) before invoking `$callback`.
	 *
	 * Callback signature:
	 *   fn( object $conn, array $batch_row, array $job_row, ?int $connection_id ): array{tx_action:'COMMIT'|'ROLLBACK',...}
	 *
	 * @return array<string,mixed>
	 */
	public static function run_job_scoped_tx( int $batch_id, int $job_id, callable $callback, ?object $db = null ): array {
		if ( $job_id <= 0 ) {
			throw new \InvalidArgumentException( 'Job ID must be positive.' );
		}

		return self::run_parent_first_tx(
			$batch_id,
			static function ( object $conn, array $batch_row, ?int $connection_id ) use ( $batch_id, $job_id, $callback ): array {
				$jobs_table       = Database::table_name( 'jobs' );
				$conn->last_error = '';
				$job_row          = $conn->get_row(
					$conn->prepare(
						"SELECT * FROM {$jobs_table} WHERE id = %d AND batch_id = %d FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$job_id,
						$batch_id
					),
					ARRAY_A
				);
				if ( isset( $conn->last_error ) && $conn->last_error !== '' ) {
					throw new \RuntimeException( 'Child job FOR UPDATE lock failed: ' . self::redact_text( (string) $conn->last_error ) );
				}

				if ( ! is_array( $job_row ) ) {
					return array(
						'ok'        => false,
						'tx_action' => 'ROLLBACK',
						'status'    => 'job_not_found',
						'error'     => 'job_not_found',
					);
				}

				return $callback( $conn, $batch_row, $job_row, $connection_id );
			},
			$db
		);
	}

	public static function safe_log_tx_diagnostic( string $event, int $batch_id, ?int $job_id, string $detail ): void {
		$clean = self::redact_text( substr( $detail, 0, 240 ) );
		error_log(
			sprintf(
				'[adab:bulk_tx:%s] batch_id=%d job_id=%s detail=%s',
				preg_replace( '/[^a-z0-9_-]/i', '', $event ),
				$batch_id,
				$job_id !== null ? (string) $job_id : 'null',
				$clean
			)
		); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	private static function redact_text( string $text ): string {
		$patterns = array(
			'/Bearer\s+[A-Za-z0-9._-]+/i',
			'/x-goog-api-key\s*:\s*[^\s,;]+/i',
			'/x-api-key\s*:\s*[^\s,;]+/i',
			'/\b(?:AIza[A-Za-z0-9_-]{10,}|sk-[A-Za-z0-9_-]{10,}|tvly-[A-Za-z0-9_-]{10,})\b/',
			'/(?:api_key|token|secret|password)=[^\s&;]+/i',
		);
		$redacted = preg_replace( $patterns, '[redacted]', $text );
		return is_string( $redacted ) ? $redacted : '[redacted]';
	}
}
