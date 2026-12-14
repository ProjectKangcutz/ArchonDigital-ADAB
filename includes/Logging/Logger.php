<?php
/**
 * Minimal structured logger writing to the `logs` table.
 *
 * Safety rules: secret-bearing keys in context data are redacted before
 * persistence, messages are supplied by plugin code only (never raw user
 * secrets), and logging never throws into the caller. When the logs
 * table does not exist yet (early migration), entries fall back to the
 * PHP error log so failures stay visible without a database.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Logging;

use ArchonDigital\AutoBlog\Database\Database;

defined( 'ABSPATH' ) || exit;

final class Logger {

	public const LEVELS = array( 'debug', 'info', 'warning', 'error' );

	/** Context keys matching this pattern are redacted before storage. */
	private const SECRET_KEY_PATTERN = '/pass|secret|token|api[_-]?key|consumer[_-]?key|public[_-]?key|license[_-]?key|private[_-]?key|credential|auth|signature|master[_-]?key|fingerprint/i';

	/** @var callable|null Injectable sink for tests: function(array $entry): void */
	private static $sink;

	/** @var bool|null Cached logs-table existence (per request). */
	private static $table_exists;

	public static function set_sink( ?callable $sink ): void {
		self::$sink = $sink;
	}

	/** Forget the cached logs-table check (call after migrations). */
	public static function reset_table_cache(): void {
		self::$table_exists = null;
	}

	public static function debug( string $context, string $message, array $data = array() ): void {
		self::log( 'debug', $context, $message, $data );
	}

	public static function info( string $context, string $message, array $data = array() ): void {
		self::log( 'info', $context, $message, $data );
	}

	public static function warning( string $context, string $message, array $data = array() ): void {
		self::log( 'warning', $context, $message, $data );
	}

	public static function error( string $context, string $message, array $data = array() ): void {
		self::log( 'error', $context, $message, $data );
	}

	public static function log( string $level, string $context, string $message, array $data = array() ): void {
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			$level = 'info';
		}

		$entry = array(
			'level'        => $level,
			'context'      => substr( $context, 0, 64 ),
			'message'      => self::scrub_string( $message ),
			'context_data' => self::scrub( $data ),
			'user_id'      => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'created_at'   => function_exists( 'current_time' ) ? Database::now_utc() : gmdate( 'Y-m-d H:i:s' ),
		);

		try {
			if ( self::$sink !== null ) {
				call_user_func( self::$sink, $entry );
				return;
			}
			self::persist( $entry );
		} catch ( \Throwable $e ) {
			// Logging must never break the caller.
			error_log( '[adab:' . $entry['level'] . ':' . $entry['context'] . '] ' . $entry['message'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * Recursively redact secret-looking keys and secret-like inline tokens.
	 * Exposed for unit tests.
	 *
	 * @param array $data
	 * @return array
	 */
	public static function scrub( array $data ): array {
		$clean = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && preg_match( self::SECRET_KEY_PATTERN, $key ) ) {
				$clean[ $key ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$clean[ $key ] = self::scrub( $value );
			} elseif ( is_string( $value ) ) {
				$clean[ $key ] = self::scrub_string( $value );
			} else {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Redact secret/credential/license-key patterns appearing inside free-text strings.
	 */
	public static function scrub_string( string $text ): string {
		if ( $text === '' ) {
			return '';
		}

		$patterns = array(
			// Bearer tokens in Authorization headers or error text.
			'/\b(Bearer)\s+[A-Za-z0-9._~+\/-]{8,}=*(?![A-Za-z0-9._~+\/-])/i' => '$1 [redacted]',
			// Inline key=value / token: value assignments inside messages.
			'/\b(license[_-]?key|instance[_-]?token|api[_-]?key|consumer[_-]?key|consumer[_-]?secret|secret[_-]?key|public[_-]?key|master[_-]?key|password|token|secret)\s*([:=])\s*["\']?([^\s,;\]}"\']{6,})["\']?/i' => '$1$2[redacted]',
			// Well-known prefixed secrets/keys/tokens (OpenAI, Freemius, WooCommerce, Google, Tavily, ArchonDigital).
			'/(?<![A-Za-z0-9_-])(?:sk-(?:live_[A-Za-z0-9_-]{8,}|[A-Za-z0-9_-]{12,})|sk_(?:live|test)_[A-Za-z0-9_-]{8,}|pk_(?:(?:live|test)_)?[A-Za-z0-9_-]{6,}|(?:ck|cs)_[A-Za-z0-9]{6,}|inst_[A-Za-z0-9_-]{6,}|AIza[0-9A-Za-z_-]{20,}|tvly-[A-Za-z0-9_-]{16,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|xox[baprs]-[A-Za-z0-9-]{16,}|AKIA[0-9A-Z]{16})(?![A-Za-z0-9_-])/i' => '[redacted]',
			// Uppercase license keys formatted like ADAB-PRO-1122-3344, ADAB-INLINE-8899-0011, IDWC-9988-7766-5544, or ADAB-CRON-1111.
			'/(?<![A-Za-z0-9-])(?:ADAB|IDWC|WC)(?:-[A-Z0-9]{2,12}){2,}(?![A-Za-z0-9-])/' => '[redacted]',
			// Case-insensitive license keys containing at least one digit (avoids matching lowercase slugs like adab-license-key-input).
			'/(?<![A-Za-z0-9-])(?:ADAB|IDWC|WC)(?=[A-Za-z0-9-]*\d)(?:-[A-Za-z0-9]{2,12}){2,}(?![A-Za-z0-9-])/i' => '[redacted]',
			// Compact JWT tokens.
			'/(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{6,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{4,}=*(?![A-Za-z0-9_-])/' => '[redacted]',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
	}

	private static function persist( array $entry ): void {
		global $wpdb;

		if ( self::$table_exists === null ) {
			self::$table_exists = isset( $wpdb ) ? Database::table_exists( 'logs' ) : false;
		}

		if ( ! self::$table_exists || ! isset( $wpdb ) ) {
			error_log( '[adab:' . $entry['level'] . ':' . $entry['context'] . '] ' . $entry['message'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return;
		}

		$user_id = $entry['user_id'] > 0 ? $entry['user_id'] : null;
		$data    = array(
			'level'        => $entry['level'],
			'context'      => $entry['context'],
			'message'      => $entry['message'],
			'context_data' => ! empty( $entry['context_data'] )
				? wp_json_encode( $entry['context_data'] )
				: null,
			'user_id'      => $user_id,
			'created_at'   => $entry['created_at'],
		);

		$inserted = $wpdb->insert( Database::table_name( 'logs' ), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $inserted === false ) {
			$wpdb->last_error = '';
			error_log( '[adab:' . $entry['level'] . ':' . $entry['context'] . '] ' . $entry['message'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
