<?php
/**
 * WP-Cron background scheduler for license verification and pending deactivation retries (Stage 8 Tahap 1).
 *
 * Security & operational invariants:
 * - Registered unconditionally via `Plugin::boot()` (NEVER inside `is_admin()`).
 * - Uses recurring 12-hour `twicedaily` cadence with bounded random jitter (60..900s)
 *   to avoid synchronized thundering-herd spikes against the license server.
 * - Pre-flight guards skip remote HTTP calls when `ADAB_MASTER_KEY` is unavailable
 *   or when no encrypted instance token exists for `archondigital`.
 * - Enforces transient lock (`adab_license_sync_lock`) and bounded failure cooldown
 *   backoff (`adab_license_sync_cooldown`) on network/provider outages.
 * - Also retries `deactivation_pending` server slot release automatically.
 * - Cleared cleanly via `clear_all()` during `Plugin::deactivate()`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class LicenseCronScheduler {

	public const CRON_HOOK         = 'adab_license_sync_cron';
	public const LOCK_TRANSIENT    = 'adab_license_sync_lock';
	public const COOLDOWN_OPTION   = 'adab_license_sync_cooldown';
	public const LOCK_TTL_SECONDS  = 180;
	public const JITTER_MIN_SEC    = 60;
	public const JITTER_MAX_SEC    = 900;
	public const MAX_BACKOFF_SEC   = 14400; // 4 hours cap.
	public const BASE_BACKOFF_SEC  = 900;   // 15 minutes base.

	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'handle_cron' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ) );
	}

	public static function is_wp_cron_disabled(): bool {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	public static function maybe_schedule(): void {
		if ( self::is_wp_cron_disabled() ) {
			return;
		}
		if ( self::should_schedule_sync() ) {
			self::ensure_scheduled();
		}
	}

	/**
	 * Determine whether stored license state warrants periodic background sync.
	 */
	public static function should_schedule_sync( ?LicenseRepository $repository = null, ?SecretManager $secrets = null ): bool {
		$repo     = $repository ?? new LicenseRepository();
		$state    = $repo->get();
		$provider = (string) ( $state['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$status   = LicenseStatus::normalize_status( (string) ( $state['status'] ?? LicenseStatus::FREE ) );

		if ( ! in_array( $provider, LicenseStatus::ACTIVE_PROVIDERS, true ) ) {
			return false;
		}

		if ( ! LicenseStatus::is_entitling_status( $status ) && $status !== LicenseStatus::DEACTIVATION_PENDING ) {
			return false;
		}

		if ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			$sec = $secrets ?? SecretManager::from_config();
			return $sec->is_available() && $repo->has_encrypted_instance_token();
		}

		return true;
	}

	/**
	 * Schedule `twicedaily` license sync with bounded jitter if not already scheduled.
	 */
	public static function ensure_scheduled( bool $force = false, ?int $now_utc = null ): bool {
		if ( self::is_wp_cron_disabled() || ! function_exists( 'wp_schedule_event' ) ) {
			return false;
		}

		if ( ! $force && ! self::should_schedule_sync() ) {
			return false;
		}

		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_HOOK ) !== false ) {
			return true;
		}

		$now    = $now_utc ?? time();
		$jitter = self::compute_jitter_seconds();
		$first  = $now + $jitter;

		return wp_schedule_event( $first, 'twicedaily', self::CRON_HOOK ) !== false;
	}

	public static function compute_jitter_seconds(): int {
		try {
			return random_int( self::JITTER_MIN_SEC, self::JITTER_MAX_SEC );
		} catch ( \Throwable $e ) {
			return self::JITTER_MIN_SEC;
		}
	}

	/**
	 * WordPress cron callback entrypoint.
	 */
	public static function handle_cron(): void {
		self::run_sync();
	}

	/**
	 * Execute a guarded license background sync cycle.
	 *
	 * @return array{ok:bool,outcome:string,error_code:string}
	 */
	public static function run_sync(
		?LicenseManager $manager = null,
		?LicenseRepository $repository = null,
		?SecretManager $secrets = null,
		?callable $clock = null,
		?string $channel_override = null
	): array {
		$now_ts = $clock !== null ? (int) call_user_func( $clock ) : time();
		$repo   = $repository ?? new LicenseRepository();
		$sec    = $secrets ?? SecretManager::from_config();

		if ( ! self::acquire_lock( $now_ts ) ) {
			return array(
				'ok'         => false,
				'outcome'    => 'skipped_locked',
				'error_code' => '',
			);
		}

		try {
			$state    = $repo->get();
			$provider = (string) ( $state['provider'] ?? LicenseStatus::PROVIDER_NONE );
			$status   = LicenseStatus::normalize_status( (string) ( $state['status'] ?? LicenseStatus::FREE ) );

			if ( $provider === LicenseStatus::PROVIDER_NONE || $provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
				return array(
					'ok'         => true,
					'outcome'    => 'skipped_no_active_provider',
					'error_code' => '',
				);
			}

			$is_pending_deact = ( $status === LicenseStatus::DEACTIVATION_PENDING );
			if ( ! $is_pending_deact && ! LicenseStatus::is_entitling_status( $status ) ) {
				return array(
					'ok'         => true,
					'outcome'    => 'skipped_not_entitling',
					'error_code' => '',
				);
			}

			if ( $provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
				if ( ! $sec->is_available() ) {
					Logger::warning(
						'license',
						'Scheduled license sync skipped: ADAB_MASTER_KEY is unavailable.'
					);
					return array(
						'ok'         => false,
						'outcome'    => 'skipped_master_key_unavailable',
						'error_code' => LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE,
					);
				}

				if ( ! $repo->has_encrypted_instance_token() ) {
					return array(
						'ok'         => false,
						'outcome'    => 'skipped_missing_token',
						'error_code' => LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
					);
				}
			}

			if ( $provider === LicenseStatus::PROVIDER_FREEMIUS ) {
				$fs_provider = $manager !== null ? ( $manager->providers()[ LicenseStatus::PROVIDER_FREEMIUS ] ?? null ) : null;
				if ( $channel_override !== null && EntitlementResolver::can_create_test_fixture() ) {
					$fs_channel = UpdateGuard::distribution_channel( $channel_override );
				} elseif ( $fs_provider instanceof \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider ) {
					$fs_channel = $fs_provider->effective_channel();
				} else {
					$fs_channel = UpdateGuard::distribution_channel();
				}

				if ( $fs_channel === '' ) {
					return array(
						'ok'         => false,
						'outcome'    => 'skipped_channel_invalid',
						'error_code' => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
					);
				}

				if ( $fs_channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
					return array(
						'ok'         => false,
						'outcome'    => 'skipped_channel_isolated',
						'error_code' => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
					);
				}
			}

			if ( self::is_in_cooldown( $now_ts ) ) {
				return array(
					'ok'         => false,
					'outcome'    => 'skipped_cooldown',
					'error_code' => LicenseStatus::ERROR_NETWORK,
				);
			}

			$mgr    = $manager ?? LicenseManager::create_default( $repo, $sec );
			$result = $is_pending_deact
				? $mgr->deactivate( $provider )
				: $mgr->validate( $provider );

			$err_code = isset( $result['error_code'] ) && is_string( $result['error_code'] )
				? $result['error_code']
				: '';

			if (
				empty( $result['ok'] )
				&& in_array( $err_code, array( LicenseStatus::ERROR_NETWORK, LicenseStatus::ERROR_PROVIDER_UNAVAILABLE ), true )
			) {
				self::record_failure_cooldown( $now_ts );
				return array(
					'ok'         => false,
					'outcome'    => 'deferred_with_backoff',
					'error_code' => $err_code,
				);
			}

			self::clear_cooldown();

			return array(
				'ok'         => ! empty( $result['ok'] ),
				'outcome'    => $is_pending_deact ? 'deactivation_retried' : 'validated',
				'error_code' => $err_code,
			);
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Clear all scheduled license sync events and lock/cooldown state.
	 */
	public static function clear_all(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON_HOOK );
		} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}

		if ( function_exists( '_get_cron_array' ) && function_exists( 'wp_unschedule_event' ) ) {
			$crons = _get_cron_array();
			if ( is_array( $crons ) ) {
				foreach ( $crons as $timestamp => $hooks ) {
					if ( ! is_array( $hooks ) || empty( $hooks[ self::CRON_HOOK ] ) || ! is_array( $hooks[ self::CRON_HOOK ] ) ) {
						continue;
					}
					foreach ( $hooks[ self::CRON_HOOK ] as $event ) {
						$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
						wp_unschedule_event( (int) $timestamp, self::CRON_HOOK, $args );
					}
				}
			}
		}

		self::release_lock();
		self::clear_cooldown();
	}

	public static function is_in_cooldown( ?int $now_utc = null ): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$now      = $now_utc ?? time();
		$cooldown = get_option( self::COOLDOWN_OPTION, null );
		return is_array( $cooldown ) && isset( $cooldown['until'] ) && (int) $cooldown['until'] > $now;
	}

	public static function record_failure_cooldown( int $now_utc ): int {
		$failures = 1;
		if ( function_exists( 'get_option' ) ) {
			$prev = get_option( self::COOLDOWN_OPTION, null );
			if ( is_array( $prev ) && isset( $prev['failures'] ) ) {
				$failures = max( 1, (int) $prev['failures'] + 1 );
			}
		}

		$exp     = min( 4, $failures - 1 );
		$backoff = min( self::MAX_BACKOFF_SEC, self::BASE_BACKOFF_SEC * ( 1 << $exp ) );
		$until   = $now_utc + $backoff;

		if ( function_exists( 'update_option' ) ) {
			update_option(
				self::COOLDOWN_OPTION,
				array(
					'failures' => $failures,
					'until'    => $until,
				),
				false
			);
		}

		return $backoff;
	}

	public static function clear_cooldown(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::COOLDOWN_OPTION );
		}
	}

	private static function acquire_lock( int $now_utc ): bool {
		if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			$existing = get_transient( self::LOCK_TRANSIENT );
			if ( is_numeric( $existing ) && (int) $existing > $now_utc ) {
				return false;
			}
			set_transient( self::LOCK_TRANSIENT, $now_utc + self::LOCK_TTL_SECONDS, self::LOCK_TTL_SECONDS );
			return true;
		}
		return true;
	}

	private static function release_lock(): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LOCK_TRANSIENT );
		}
	}
}
