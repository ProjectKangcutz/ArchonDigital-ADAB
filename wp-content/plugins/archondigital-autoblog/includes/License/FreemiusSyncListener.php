<?php
/**
 * Native Freemius SDK Event Synchronization Listener (Stage 8C-3C.4).
 *
 * Bridges Freemius WordPress SDK 2.13.5 native lifecycle events
 * (`after_license_change`, `after_account_connection`, and `after_account_plan_sync`)
 * into AutoBlog's canonical `LicenseManager` + `LicenseRepository` +
 * `EntitlementResolver` pipeline.
 *
 * Security & SDK contract invariants:
 * - Attaches at most once per SDK object instance (idempotent via object-id tracking).
 * - Uses static recursion guard (`$in_flight`) to prevent re-entrant sync loops.
 * - Never calls `fs_dynamic_init()`, private/protected SDK methods, `start_trial()`,
 *   or unnecessary remote `_sync_licenses()` calls inside event callbacks.
 * - Only synchronizes state on `global_pro` (never on `indonesia_pro` or `wp_org_free`).
 * - Never overwrites an active `archondigital` license or legacy `woocommerce` record
 *   on Free account connection or unentitled Freemius events (`switch_provider()`
 *   verifies entitling Freemius state before switching).
 * - Never stores plaintext license keys or secrets.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\Logging\Logger;

defined( 'ABSPATH' ) || exit;

final class FreemiusSyncListener {

	/**
	 * Track attached SDK instances by `spl_object_id` so references stay alive and
	 * listeners are attached at most once per SDK instance.
	 *
	 * @var array<int,object>
	 */
	private static array $attached_sdks = array();

	/**
	 * Track whether `ada_fs_loaded` WordPress hook has been registered.
	 */
	private static bool $hook_registered = false;

	/**
	 * Re-entrancy guard preventing nested callback recursion.
	 */
	private static bool $in_flight = false;

	/**
	 * Register SDK load listener and attach immediately if the singleton SDK is already loaded.
	 */
	public static function register(): void {
		if ( ! self::$hook_registered && function_exists( 'add_action' ) ) {
			self::$hook_registered = true;
			add_action( FreemiusBootstrap::LOADED_ACTION, array( self::class, 'on_sdk_loaded' ) );
		}

		if ( FreemiusBootstrap::is_loaded() ) {
			$sdk = FreemiusBootstrap::instance();
			if ( is_object( $sdk ) ) {
				self::attach_to_sdk( $sdk );
			}
		}
	}

	/**
	 * Callback for `ada_fs_loaded` action fired by `FreemiusBootstrap::boot()`.
	 */
	public static function on_sdk_loaded(): void {
		$sdk = FreemiusBootstrap::instance();
		if ( is_object( $sdk ) ) {
			self::attach_to_sdk( $sdk );
		}
	}

	/**
	 * Idempotently attach native SDK event listeners to a Freemius SDK instance.
	 *
	 * Uses verified public Freemius SDK 2.13.5 `Freemius::add_action()` API for:
	 * - `after_license_change`
	 * - `after_account_connection`
	 * - `after_account_plan_sync`
	 */
	public static function attach_to_sdk( object $sdk ): bool {
		if ( ! FreemiusBootstrap::is_valid_channel() ) {
			return false;
		}

		if ( FreemiusBootstrap::resolve_channel() === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
			return false;
		}

		$id = spl_object_id( $sdk );
		if ( isset( self::$attached_sdks[ $id ] ) ) {
			return false;
		}

		if ( ! method_exists( $sdk, 'add_action' ) ) {
			return false;
		}

		self::$attached_sdks[ $id ] = $sdk;

		$sdk->add_action( 'after_license_change', array( self::class, 'on_after_license_change' ), 10, 2 );
		$sdk->add_action( 'after_account_connection', array( self::class, 'on_after_account_connection' ), 10, 2 );
		$sdk->add_action( 'after_account_plan_sync', array( self::class, 'on_after_account_plan_sync' ), 10, 2 );

		return true;
	}

	/**
	 * Handle Freemius SDK `after_license_change` native event.
	 *
	 * @param mixed ...$args Unused SDK hook payload parameters.
	 */
	public static function on_after_license_change( ...$args ): void {
		unset( $args );
		self::sync_from_event( 'after_license_change' );
	}

	/**
	 * Handle Freemius SDK `after_account_connection` native event.
	 *
	 * @param mixed ...$args Unused SDK hook payload parameters.
	 */
	public static function on_after_account_connection( ...$args ): void {
		unset( $args );
		self::sync_from_event( 'after_account_connection' );
	}

	/**
	 * Handle Freemius SDK `after_account_plan_sync` native event.
	 *
	 * Guarantees Paid, Trial, and Free state transitions are synchronized
	 * cleanly without triggering start_trial() or unrequested network syncs.
	 *
	 * @param mixed ...$args Unused SDK hook payload parameters.
	 */
	public static function on_after_account_plan_sync( ...$args ): void {
		unset( $args );
		self::sync_from_event( 'after_account_plan_sync' );
	}

	/**
	 * Guarded synchronization entrypoint executed on native Freemius SDK events.
	 *
	 * Optional dependency overrides are strictly restricted to CLI test execution.
	 *
	 * @return array<string,mixed>
	 * @throws \LogicException Outside CLI test execution when overrides are supplied.
	 */
	public static function sync_from_event(
		string $event_name = 'sdk_event',
		?LicenseManager $manager_override = null,
		?LicenseRepository $repository_override = null,
		?string $channel_override = null
	): array {
		$has_overrides = $manager_override !== null
			|| $repository_override !== null
			|| $channel_override !== null;

		if ( $has_overrides && ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'FreemiusSyncListener test overrides are restricted to CLI test execution.' );
		}

		if ( self::$in_flight ) {
			return array(
				'ok'     => false,
				'reason' => 'reentrant_sync_blocked',
			);
		}

		self::$in_flight = true;

		try {
			$effective_override = ( $channel_override !== null && EntitlementResolver::can_create_test_fixture() )
				? $channel_override
				: null;

			if ( ! FreemiusBootstrap::is_valid_channel( $effective_override ) ) {
				return array(
					'ok'     => false,
					'reason' => 'channel_invalid',
				);
			}

			$channel = $effective_override !== null
				? UpdateGuard::distribution_channel( $effective_override )
				: FreemiusBootstrap::resolve_channel();

			if ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
				return array(
					'ok'     => false,
					'reason' => 'channel_indonesia_pro_isolated',
				);
			}

			if ( $channel !== UpdateGuard::CHANNEL_GLOBAL_PRO ) {
				return array(
					'ok'     => false,
					'reason' => 'channel_not_global_pro',
				);
			}

			$repo          = ( $repository_override !== null && EntitlementResolver::can_create_test_fixture() )
				? $repository_override
				: new LicenseRepository();
			$prev_state    = $repo->get();
			$prev_provider = LicenseStatus::migrate_legacy_provider(
				(string) ( $prev_state['provider'] ?? LicenseStatus::PROVIDER_NONE )
			);
			$prev_status   = LicenseStatus::normalize_status(
				(string) ( $prev_state['status'] ?? LicenseStatus::FREE )
			);

			$manager        = ( $manager_override !== null && EntitlementResolver::can_create_test_fixture() )
				? $manager_override
				: LicenseManager::create_default( $repo );
			$protected_prev = $manager->is_previous_provider_protected();
			$fm_provider    = $manager->get_provider( LicenseStatus::PROVIDER_FREEMIUS );
			$snapshot       = $fm_provider instanceof FreemiusLicenseProvider
				? $fm_provider->read_verified_snapshot( 'get_status' )
				: null;

			// If another protected provider record exists (`archondigital` active/expired/revoked/
			// `deactivation_pending`/tokenized or legacy `woocommerce`), NEVER overwrite it on
			// Freemius Free, revoked, expired, invalid, or unverified snapshots.
			if ( $protected_prev ) {
				if (
					$snapshot === null
					|| empty( $snapshot['ok'] )
					|| ! LicenseStatus::is_entitling_status( (string) ( $snapshot['status'] ?? '' ) )
				) {
					$result = array(
						'ok'                          => false,
						'preserved_existing_provider' => true,
						'status'                      => $prev_status,
						'error_code'                  => LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
						'message'                     => __( 'Existing license state preserved because Freemius event did not verify an active Paid or Trial entitlement.', 'archondigital-autoblog' ),
						'state'                       => $prev_state,
						'entitlement'                 => $manager->resolve_entitlements(),
					);
				} else {
					$result = $manager->switch_provider( LicenseStatus::PROVIDER_FREEMIUS, array() );
				}
			} else {
				// Current provider is `none` or already `freemius`:
				// read already-updated local SDK state without triggering remote `_sync_licenses()`
				// so activations, trials, downgrades, cancellations, and expirations all persist cleanly.
				$result = $manager->refresh_status( LicenseStatus::PROVIDER_FREEMIUS );
			}

			$final_status = LicenseStatus::normalize_status( (string) ( $result['status'] ?? LicenseStatus::FREE ) );
			if (
				! empty( $result['ok'] )
				&& LicenseStatus::is_entitling_status( $final_status )
				&& ! empty( $result['background_validation_active'] )
			) {
				LicenseCronScheduler::ensure_scheduled();
			}

			Logger::info(
				'license',
				'Synchronized Freemius license state from native SDK event.',
				array(
					'event'      => sanitize_key( $event_name ),
					'ok'         => ! empty( $result['ok'] ),
					'status'     => $final_status,
					'error_code' => (string) ( $result['error_code'] ?? LicenseStatus::ERROR_NONE ),
				)
			);

			return $result;
		} finally {
			self::$in_flight = false;
		}
	}

	/**
	 * Number of SDK object instances currently attached (CLI test inspection helper).
	 */
	public static function attached_count_for_testing(): int {
		if ( ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'FreemiusSyncListener inspection helpers are restricted to CLI test execution.' );
		}

		return count( self::$attached_sdks );
	}

	/**
	 * Reset listener attachment state (CLI test execution only).
	 *
	 * @throws \LogicException Outside CLI test execution.
	 */
	public static function reset_for_testing(): void {
		if ( ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'FreemiusSyncListener reset is restricted to CLI test execution.' );
		}

		self::$attached_sdks = array();
		self::$in_flight     = false;

		if ( self::$hook_registered && function_exists( 'add_action' ) && ! has_action( FreemiusBootstrap::LOADED_ACTION, array( self::class, 'on_sdk_loaded' ) ) ) {
			add_action( FreemiusBootstrap::LOADED_ACTION, array( self::class, 'on_sdk_loaded' ) );
		}
	}
}
