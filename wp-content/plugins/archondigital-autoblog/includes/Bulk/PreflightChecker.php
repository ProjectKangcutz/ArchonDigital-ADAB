<?php
/**
 * Runtime budget & execution-window preflight evaluator (K-07).
 *
 * Design rules:
 * - Independent timestamp resolution: injected `request_start` ->
 *   `$_SERVER['REQUEST_TIME_FLOAT']` -> `$_SERVER['REQUEST_TIME']` -> null.
 *   Never uses an `elseif` chain that skips valid fallbacks when an earlier
 *   source is present but invalid (`<= 0`, non-numeric, non-finite, `> $now`).
 * - Never calls `set_time_limit()` and never assumes PHP `max_execution_time=0`
 *   means unbounded HTTP runtime on Web SAPIs.
 * - Computes `required_window`, `target_runtime`, and `effective_stale_threshold`
 *   (strictly `>= 360s`, well above `300s`).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;

defined( 'ABSPATH' ) || exit;

final class PreflightChecker {

	public const SAFETY_BUFFER_SECONDS      = 15;
	public const TARGET_BUFFER_SECONDS      = 30;
	public const STALE_GRACE_SECONDS        = 150;
	public const MIN_STALE_THRESHOLD        = 360;
	public const WATCHDOG_EXTRA_SECONDS     = 15;
	public const LOCKED_BACKOFF_MIN_SECONDS = 60;
	public const LOCKED_BACKOFF_MAX_SECONDS = 180;

	/**
	 * Evaluate PHP execution budget and derive effective stale/watchdog windows.
	 *
	 * @param array{
	 *   generation_mode?:string,
	 *   llm_timeout?:int,
	 *   research_timeout?:int,
	 *   now?:float|int,
	 *   request_start?:mixed,
	 *   max_execution_time?:int,
	 *   sapi?:string,
	 *   use_server_superglobal?:bool
	 * } $context
	 * @return array{
	 *   ok:bool,
	 *   verdict:string,
	 *   reason:string,
	 *   time_source:string,
	 *   sapi:string,
	 *   is_cli:bool,
	 *   max_execution_time:int,
	 *   elapsed_seconds:?float,
	 *   remaining_php_seconds:?float,
	 *   required_window_seconds:int,
	 *   target_runtime_seconds:int,
	 *   effective_stale_threshold:int,
	 *   watchdog_delay_seconds:int,
	 *   locked_backoff_seconds:int
	 * }
	 */
	public static function evaluate_preflight( array $context = array() ): array {
		$mode = isset( $context['generation_mode'] ) && in_array( $context['generation_mode'], GenerationRequest::MODES, true )
			? (string) $context['generation_mode']
			: GenerationRequest::MODE_AI_ONLY;

		$llm_timeout = ProviderConfigRepository::sanitize_timeout(
			isset( $context['llm_timeout'] ) ? (int) $context['llm_timeout'] : ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS
		);
		$research_timeout = ResearchConfigRepository::sanitize_timeout(
			isset( $context['research_timeout'] ) ? (int) $context['research_timeout'] : ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS
		);

		$is_web_research = ( $mode === GenerationRequest::MODE_WEB_RESEARCH );
		$required_window = $is_web_research
			? ( $research_timeout + $llm_timeout + self::SAFETY_BUFFER_SECONDS )
			: ( $llm_timeout + self::SAFETY_BUFFER_SECONDS );
		$target_runtime  = $is_web_research
			? ( $research_timeout + $llm_timeout + self::TARGET_BUFFER_SECONDS )
			: ( $llm_timeout + self::TARGET_BUFFER_SECONDS );

		$effective_stale_threshold = max( self::MIN_STALE_THRESHOLD, $target_runtime + self::STALE_GRACE_SECONDS );
		$watchdog_delay_seconds    = $effective_stale_threshold + self::WATCHDOG_EXTRA_SECONDS;
		$locked_backoff_seconds    = max(
			self::LOCKED_BACKOFF_MIN_SECONDS,
			min( self::LOCKED_BACKOFF_MAX_SECONDS, (int) ceil( $effective_stale_threshold / 4 ) )
		);

		$now = isset( $context['now'] ) && is_numeric( $context['now'] )
			? (float) $context['now']
			: microtime( true );

		$allow_server = ! array_key_exists( 'use_server_superglobal', $context ) || (bool) $context['use_server_superglobal'];

		// Independent checks (no elseif chain skipping fallbacks when earlier source is invalid).
		$start       = null;
		$time_source = 'elapsed_unknown';

		if ( array_key_exists( 'request_start', $context ) && self::is_valid_timestamp( $context['request_start'], $now ) ) {
			$start       = (float) $context['request_start'];
			$time_source = 'injected';
		}

		if ( $start === null && $allow_server && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && self::is_valid_timestamp( $_SERVER['REQUEST_TIME_FLOAT'], $now ) ) {
			$start       = (float) $_SERVER['REQUEST_TIME_FLOAT'];
			$time_source = 'request_time_float';
		}

		if ( $start === null && $allow_server && isset( $_SERVER['REQUEST_TIME'] ) && self::is_valid_timestamp( $_SERVER['REQUEST_TIME'], $now ) ) {
			$start       = (float) $_SERVER['REQUEST_TIME'];
			$time_source = 'request_time';
		}

		$elapsed = $start !== null ? max( 0.0, $now - $start ) : null;

		$max_exec = array_key_exists( 'max_execution_time', $context )
			? (int) $context['max_execution_time']
			: (int) ini_get( 'max_execution_time' );
		$max_exec = max( 0, $max_exec );

		$sapi   = isset( $context['sapi'] ) ? (string) $context['sapi'] : (string) php_sapi_name();
		$is_cli = in_array( strtolower( $sapi ), array( 'cli', 'phpdbg' ), true );

		$remaining_php = ( $max_exec > 0 && $elapsed !== null )
			? ( (float) $max_exec - $elapsed )
			: null;

		$ok      = true;
		$verdict = 'ok';
		$reason  = '';

		if ( $max_exec > 0 && $elapsed === null ) {
			$ok      = false;
			$verdict = 'blocked_elapsed_unknown';
			$reason  = 'elapsed_unknown';
		} elseif ( $max_exec > 0 && $remaining_php !== null && $remaining_php < (float) $required_window ) {
			$ok      = false;
			$verdict = 'blocked_insufficient_time';
			$reason  = 'insufficient_php_execution_time';
		} elseif ( $max_exec <= 0 && $is_cli ) {
			$ok      = true;
			$verdict = 'cli_external_limits_only';
		} elseif ( $max_exec <= 0 && ! $is_cli ) {
			$ok      = true;
			$verdict = 'warning_unknown_web_limits';
		}

		return array(
			'ok'                        => $ok,
			'verdict'                   => $verdict,
			'reason'                    => $reason,
			'time_source'               => $time_source,
			'sapi'                      => $sapi,
			'is_cli'                    => $is_cli,
			'max_execution_time'        => $max_exec,
			'elapsed_seconds'           => $elapsed,
			'remaining_php_seconds'     => $remaining_php,
			'required_window_seconds'   => $required_window,
			'target_runtime_seconds'    => $target_runtime,
			'effective_stale_threshold' => $effective_stale_threshold,
			'watchdog_delay_seconds'    => $watchdog_delay_seconds,
			'locked_backoff_seconds'    => $locked_backoff_seconds,
		);
	}

	/**
	 * Check whether a candidate timestamp is numeric, finite, strictly > 0, and <= $now.
	 *
	 * @param mixed $candidate
	 */
	public static function is_valid_timestamp( $candidate, float $now ): bool {
		if ( ! is_int( $candidate ) && ! is_float( $candidate ) && ! ( is_string( $candidate ) && is_numeric( trim( $candidate ) ) ) ) {
			return false;
		}
		$val = (float) $candidate;
		if ( ! is_finite( $val ) || $val <= 0.0 ) {
			return false;
		}
		return $val <= $now;
	}
}
