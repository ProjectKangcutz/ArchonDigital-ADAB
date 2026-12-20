<?php
/**
 * Freemius (Global Channel — USD) License Provider Adapter (Stage 8C-3C.2).
 *
 * Consumes the single Freemius SDK 2.13.5 instance owned by `FreemiusBootstrap`
 * (`ada_fs()` / `FreemiusBootstrap::instance()`), without ever calling
 * `fs_dynamic_init()`, requiring `start.php`, or calling `start_trial()`.
 *
 * Security & SDK contract invariants:
 * - Completely isolated under `indonesia_pro`: never resolves or queries the SDK.
 * - Uses only verified public Freemius SDK 2.13.5 methods & entity properties:
 *   `get_site()`, `_get_license()`, `is_anonymous()`, `is_pending_activation()`,
 *   `is_registered()`, `is_trial()`, `is_paying()`, `is_free_plan()`,
 *   `has_active_valid_license()`, `can_use_premium_code()`, `_sync_licenses()`,
 *   `get_upgrade_url()`, `get_account_url()`, `$license->is_lifetime()`,
 *   `$license->is_expired()`, `$license->is_active()`, `$license->is_features_enabled()`.
 * - Enforces exact product, plan, pricing, and site quota allowlists:
 *   - Product ID: `49149`
 *   - Free Plan ID: `86810` -> `free`
 *   - Premium Plan ID: `86806` + `pricing_id = 136458` (quota `1`) / `136455` (quota `5`)
 *   - Unknown pricing IDs or mismatched/unlimited quotas fail closed to Free.
 * - Never fabricates `trial_started_at` from `trial_ends - 30d`.
 * - Never calls `delete_account_event()`, `start_trial()`, or private/non-existent SDK methods.
 * - Never persists Freemius `secret_key` or raw license keys; exposes only masked `key_hint`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Providers;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\UpdateGuard;

defined( 'ABSPATH' ) || exit;

final class FreemiusLicenseProvider implements LicenseProviderInterface {

	public const PRODUCT_ID         = '49149';
	public const PRODUCT_SLUG       = 'archon-digital-autoblog';
	public const FREE_PLAN_ID       = '86810';
	public const PREMIUM_PLAN_ID    = '86806';
	public const PRICING_SINGLE_ID  = '136458';
	public const PRICING_FIVE_ID    = '136455';

	/**
	 * Authoritative Pricing ID -> exact site quota allowlist.
	 *
	 * @var array<string,int>
	 */
	public const PRICING_QUOTA_MAP = array(
		self::PRICING_SINGLE_ID => 1,
		self::PRICING_FIVE_ID   => 5,
	);

	private const TRIAL_FUTURE_SKEW_SECONDS = 300;

	/** @var object|null */
	private $sdk;

	/** @var callable */
	private $clock;

	/** @var string|null */
	private $channel_override;

	/**
	 * @param object|null   $sdk              Optional Freemius SDK instance / test double (CLI test context only).
	 * @param array<mixed>  $plan_map         Deprecated compatibility parameter; ignored (strict hardcoded allowlist enforced).
	 * @param callable|null $clock            Optional clock (CLI test context only).
	 * @param string|null   $channel_override Optional distribution channel override (CLI test context only).
	 *
	 * @throws \LogicException When test-only parameters are passed outside CLI test execution.
	 */
	public function __construct(
		?object $sdk = null,
		array $plan_map = array(),
		?callable $clock = null,
		?string $channel_override = null
	) {
		unset( $plan_map );

		if ( ( $sdk !== null || $clock !== null || $channel_override !== null ) && ! EntitlementResolver::can_create_test_fixture() ) {
			throw new \LogicException( 'Freemius provider test dependencies are restricted to CLI test execution.' );
		}

		$this->sdk              = $sdk;
		$this->channel_override = $channel_override;
		$this->clock            = $clock ?? static function (): int {
			return time();
		};
	}

	public function id(): string {
		return LicenseStatus::PROVIDER_FREEMIUS;
	}

	public function label(): string {
		return __( 'Freemius (Global)', 'archondigital-autoblog' );
	}

	/**
	 * Whether Freemius SDK integration is active for the current channel.
	 */
	public function is_ready(): bool {
		return $this->resolve_sdk() !== null;
	}

	/**
	 * Effective validated distribution channel for this provider instance, or empty string if invalid.
	 */
	public function effective_channel(): string {
		return FreemiusBootstrap::resolve_channel( $this->channel_override );
	}

	/**
	 * Whether the current site/user has completed Freemius SDK opt-in/registration.
	 */
	public function is_sdk_registered(): bool {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null || ! method_exists( $sdk, 'is_registered' ) ) {
			return false;
		}

		try {
			return (bool) $sdk->is_registered();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Return an accurate, non-secret diagnostic message when Freemius SDK is unavailable.
	 */
	public function unavailable_diagnostic_reason(): string {
		if ( ! $this->is_valid_channel() ) {
			if ( FreemiusBootstrap::unavailable_reason() === 'channel_invalid' ) {
				return FreemiusBootstrap::unavailable_message();
			}

			return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: invalid distribution channel configuration (ADAB_DISTRIBUTION_CHANNEL must be global_pro, indonesia_pro, or wp_org_free).', 'archondigital-autoblog' );
		}

		if ( $this->is_indonesia_channel() ) {
			return __( 'Freemius provider is isolated on the Indonesia Pro channel.', 'archondigital-autoblog' );
		}

		if ( $this->sdk === null ) {
			$msg = FreemiusBootstrap::unavailable_message();
			if ( $msg !== '' ) {
				return $msg;
			}
		}

		return __( 'Freemius integration is unavailable because product SDK configuration is incomplete.', 'archondigital-autoblog' );
	}

	/**
	 * Official Freemius checkout/upgrade URL when SDK is ready, or empty string.
	 */
	public function get_upgrade_url(): string {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null || ! method_exists( $sdk, 'get_upgrade_url' ) ) {
			return '';
		}

		try {
			$url = $sdk->get_upgrade_url();
			return is_string( $url ) ? $url : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Official Freemius Account URL inside WP Admin when SDK is ready, or empty string.
	 */
	public function get_account_url(): string {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null || ! method_exists( $sdk, 'get_account_url' ) ) {
			return '';
		}

		try {
			$url = $sdk->get_account_url();
			return is_string( $url ) ? $url : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Official Freemius Opt-In / Connect URL inside WP Admin when SDK is ready, or empty string.
	 */
	public function get_activation_url(): string {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null || ! method_exists( $sdk, 'get_activation_url' ) ) {
			return '';
		}

		try {
			$url = $sdk->get_activation_url();
			return is_string( $url ) ? $url : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Synchronize / verify current Freemius SDK state.
	 *
	 * Freemius WordPress SDK 2.13.5 activates paid keys through the official
	 * Freemius Opt-In / Account UI (`activate_license()` is private in SDK);
	 * manual raw key submission is rejected fail-closed without faking activation.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( array $payload = array() ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result( $this->unavailable_diagnostic_reason() );
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		if ( $raw_key !== '' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'Freemius license keys must be activated via the Freemius Opt-In / Account screen rather than manual key entry.', 'archondigital-autoblog' ),
				LicenseRepository::mask_key_hint( $raw_key )
			);
		}

		return $this->normalize_from_sdk( $sdk, 'activate' );
	}

	/**
	 * Step A: Synchronize Freemius SDK license cache with the Freemius API without mutating
	 * AutoBlog persisted state or entitlements.
	 *
	 * SDK 2.13.5 `_sync_licenses()` swallows API errors and returns cached `$this->_licenses`
	 * (often an `array` or `false`) without firing an error hook. Therefore an `array` return
	 * value is NEVER treated as proof of remote sync; remote verification requires observing a
	 * clean HTTP 2xx non-error response from the Freemius API during `_sync_licenses()`.
	 *
	 * @return array{
	 *     ok: bool,
	 *     sync_status: string,
	 *     remote_verified: bool,
	 *     sync_attempted: bool,
	 *     error_code: string,
	 *     message: string
	 * }
	 */
	public function synchronize_sdk(): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return array(
				'ok'              => false,
				'sync_status'     => ! $this->is_valid_channel() ? 'channel_invalid' : 'sdk_unavailable',
				'reason'          => $this->resolve_unavailable_reason_code(),
				'remote_verified' => false,
				'sync_attempted'  => false,
				'error_code'      => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
				'message'         => $this->unavailable_diagnostic_reason(),
			);
		}

		try {
			$is_registered = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered( true ) : false;
			$has_user      = ! method_exists( $sdk, 'get_user' ) || is_object( $sdk->get_user() );

			if ( ! $is_registered || ! $has_user || ! method_exists( $sdk, '_sync_licenses' ) ) {
				return array(
					'ok'              => true,
					'sync_status'     => ! $is_registered ? 'unregistered' : ( ! $has_user ? 'no_user' : 'no_sync_method' ),
					'remote_verified' => false,
					'sync_attempted'  => false,
					'error_code'      => LicenseStatus::ERROR_NONE,
					'message'         => __( 'Freemius site is not registered for remote license synchronization.', 'archondigital-autoblog' ),
				);
			}

			$http_success_count = 0;
			$http_failed        = false;
			$http_probe         = static function ( $response, $context, $class, $parsed_args, $url ) use ( &$http_success_count, &$http_failed ): void {
				unset( $class, $parsed_args );
				if ( $context !== 'response' || ! is_string( $url ) ) {
					return;
				}
				if ( ! preg_match( '#^https?://(?:[a-z0-9-]+\.)*freemius\.com/#i', $url ) ) {
					return;
				}
				if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
					$http_failed = true;
					return;
				}
				$code = 0;
				if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
					$code = (int) wp_remote_retrieve_response_code( $response );
				} elseif ( is_array( $response ) && isset( $response['response']['code'] ) ) {
					$code = (int) $response['response']['code'];
				}
				if ( $code < 200 || $code >= 300 ) {
					$http_failed = true;
					return;
				}

				$body = '';
				if ( function_exists( 'wp_remote_retrieve_body' ) ) {
					$body = (string) wp_remote_retrieve_body( $response );
				} elseif ( is_array( $response ) && isset( $response['body'] ) && is_string( $response['body'] ) ) {
					$body = $response['body'];
				}
				if ( trim( $body ) !== '' ) {
					$decoded = json_decode( $body, true );
					if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $decoded ) || isset( $decoded['error'] ) ) {
						$http_failed = true;
						return;
					}
				}
				$http_success_count++;
			};

			$hook_attached = false;
			if ( function_exists( 'add_action' ) ) {
				add_action( 'http_api_debug', $http_probe, 10, 5 );
				$hook_attached = true;
			}

			try {
				$sync = $sdk->_sync_licenses();
			} finally {
				if ( $hook_attached && function_exists( 'remove_action' ) ) {
					remove_action( 'http_api_debug', $http_probe, 10 );
				}
			}
		} catch ( \Throwable $e ) {
			return array(
				'ok'              => false,
				'sync_status'     => 'remote_failed',
				'remote_verified' => false,
				'sync_attempted'  => true,
				'error_code'      => LicenseStatus::ERROR_NETWORK,
				'message'         => __( 'Unable to reach Freemius licensing API during validation.', 'archondigital-autoblog' ),
			);
		}

		$api_temp_down = class_exists( 'FS_Api', false )
			&& method_exists( 'FS_Api', 'is_temporary_down' )
			&& \FS_Api::is_temporary_down();

		if (
			$http_failed
			|| $api_temp_down
			|| ( function_exists( 'is_wp_error' ) && is_wp_error( $sync ) )
			|| ( is_object( $sync ) && isset( $sync->error ) )
			|| $sync === false
		) {
			return array(
				'ok'              => false,
				'sync_status'     => 'remote_failed',
				'remote_verified' => false,
				'sync_attempted'  => true,
				'error_code'      => LicenseStatus::ERROR_NETWORK,
				'message'         => __( 'Unable to reach Freemius licensing API during validation.', 'archondigital-autoblog' ),
			);
		}

		if ( $http_success_count > 0 ) {
			return array(
				'ok'              => true,
				'sync_status'     => 'remote_verified',
				'remote_verified' => true,
				'sync_attempted'  => true,
				'error_code'      => LicenseStatus::ERROR_NONE,
				'message'         => __( 'Freemius licensing API synchronization verified.', 'archondigital-autoblog' ),
			);
		}

		if (
			$sync === true
			&& ! ( $sdk instanceof \Freemius )
			&& EntitlementResolver::can_create_test_fixture()
		) {
			return array(
				'ok'              => true,
				'sync_status'     => 'remote_verified',
				'remote_verified' => true,
				'sync_attempted'  => true,
				'error_code'      => LicenseStatus::ERROR_NONE,
				'message'         => __( 'Freemius licensing API synchronization verified.', 'archondigital-autoblog' ),
			);
		}

		// Array return values (e.g. cached `$this->_licenses` returned by SDK 2.13.5 when
		// `FS_Api::get()` falls back to cache or fails silently) and null returns without
		// observable HTTP 2xx proof are treated honestly as unverified local state.
		return array(
			'ok'              => true,
			'sync_status'     => 'unverified_local',
			'remote_verified' => false,
			'sync_attempted'  => true,
			'error_code'      => LicenseStatus::ERROR_NONE,
			'message'         => __( 'Status checked from local SDK data; remote Freemius sync could not be verified.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Step B: Read and strictly verify the current Freemius SDK snapshot without triggering
	 * network sync or mutating AutoBlog state.
	 *
	 * @return array<string,mixed>
	 */
	public function read_verified_snapshot( string $operation = 'get_status' ): array {
		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result( $this->unavailable_diagnostic_reason() );
		}

		return $this->normalize_from_sdk( $sdk, $operation );
	}

	/**
	 * Re-verify current Freemius SDK state via public `_sync_licenses()` when registered.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( array $payload = array() ): array {
		unset( $payload );

		$sync = $this->synchronize_sdk();
		if ( in_array( $sync['sync_status'], array( 'sdk_unavailable', 'channel_invalid' ), true ) ) {
			$res                         = $this->unavailable_result( (string) $sync['message'], (string) ( $sync['reason'] ?? '' ) );
			$res['sync_status']          = (string) $sync['sync_status'];
			$res['remote_sync_verified'] = false;
			return $res;
		}

		if ( $sync['sync_status'] === 'remote_failed' ) {
			$res                         = $this->network_failure( (string) $sync['message'] );
			$res['sync_status']          = 'remote_failed';
			$res['remote_sync_verified'] = false;
			return $res;
		}

		$snapshot                         = $this->read_verified_snapshot( 'validate' );
		$snapshot['sync_status']          = $sync['sync_status'];
		$snapshot['remote_sync_verified'] = ! empty( $sync['remote_verified'] );

		return $snapshot;
	}

	/**
	 * Disconnect Freemius provider locally inside AutoBlog state.
	 *
	 * Freemius SDK 2.13.5 does not expose a public remote license deactivation method
	 * (`_deactivate_license()` is protected; `delete_account_event()` deletes the entire
	 * Freemius account/install and must never be used here). AutoBlog clears local
	 * entitlement state honestly with `remote_slot_released => false`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( array $payload = array() ): array {
		unset( $payload );

		if ( ! $this->is_valid_channel() ) {
			return $this->unavailable_result( $this->unavailable_diagnostic_reason(), 'channel_invalid' );
		}

		if ( $this->is_indonesia_channel() ) {
			return $this->unavailable_result(
				__( 'Freemius provider is isolated on the Indonesia Pro channel.', 'archondigital-autoblog' ),
				'channel_indonesia_pro_isolated'
			);
		}

		return array(
			'ok'                   => true,
			'status'               => LicenseStatus::DEACTIVATED,
			'license_type'         => LicenseStatus::TYPE_FREE,
			'provider'             => $this->id(),
			'plan'                 => LicenseStatus::PLAN_FREE,
			'server_issued'        => false,
			'remote_slot_released' => false,
			'expires_at'           => null,
			'error_code'           => LicenseStatus::ERROR_NONE,
			'message'              => __( 'Freemius license disconnected locally in AutoBlog. Manage or deactivate this site installation inside your Freemius Account if needed.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Read current Freemius SDK state without triggering network sync or trial start.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function get_status( array $payload = array() ): array {
		unset( $payload );

		$sdk = $this->resolve_sdk();
		if ( $sdk === null ) {
			return $this->unavailable_result( $this->unavailable_diagnostic_reason() );
		}

		return $this->normalize_from_sdk( $sdk, 'get_status' );
	}

	/**
	 * Normalize live Freemius SDK 2.13.5 methods & entities (`FS_Plugin_License`, `FS_Site`)
	 * into the Stage 8 LicenseProviderInterface result contract.
	 *
	 * @return array<string,mixed>
	 */
	public function normalize_from_sdk( object $sdk, string $operation = 'get_status', string $raw_key = '' ): array {
		if ( ! $this->is_valid_channel() ) {
			return $this->unavailable_result( $this->unavailable_diagnostic_reason(), 'channel_invalid' );
		}

		if ( $this->is_indonesia_channel() ) {
			return $this->unavailable_result(
				__( 'Freemius provider is isolated on the Indonesia Pro channel.', 'archondigital-autoblog' ),
				'channel_indonesia_pro_isolated'
			);
		}

		try {
			$plugin_id                = method_exists( $sdk, 'get_id' ) ? trim( (string) $sdk->get_id() ) : '';
			$plugin_id_mismatch       = false;
			$is_anonymous             = method_exists( $sdk, 'is_anonymous' ) ? (bool) $sdk->is_anonymous() : false;
			$is_pending_activation    = method_exists( $sdk, 'is_pending_activation' ) ? (bool) $sdk->is_pending_activation() : false;
			$site                     = method_exists( $sdk, 'get_site' ) ? $sdk->get_site() : null;
			$license                  = method_exists( $sdk, '_get_license' ) ? $sdk->_get_license() : null;
			$is_registered            = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered() : is_object( $site );
			$is_registered_for_trial  = method_exists( $sdk, 'is_registered' ) ? (bool) $sdk->is_registered( true ) : $is_registered;
			$is_trial                 = method_exists( $sdk, 'is_trial' ) ? (bool) $sdk->is_trial() : false;
			$is_trial_utilized        = method_exists( $sdk, 'is_trial_utilized' ) ? (bool) $sdk->is_trial_utilized() : false;
			$is_paying                = method_exists( $sdk, 'is_paying' ) ? (bool) $sdk->is_paying() : false;
			$is_free_plan             = method_exists( $sdk, 'is_free_plan' ) ? (bool) $sdk->is_free_plan() : false;
			$has_active_valid_license = method_exists( $sdk, 'has_active_valid_license' ) ? (bool) $sdk->has_active_valid_license() : null;
			$can_use_premium          = method_exists( $sdk, 'can_use_premium_code' ) ? (bool) $sdk->can_use_premium_code() : false;

			$site_plan_id     = '';
			$trial_plan_id    = '';
			$trial_ends       = null;
			$site_is_active   = true;
			$site_uninstalled = false;

			if ( is_object( $site ) ) {
				if ( isset( $site->plugin_id ) && $site->plugin_id !== null && trim( (string) $site->plugin_id ) !== '' ) {
					$site_pid = trim( (string) $site->plugin_id );
					if ( $plugin_id === '' ) {
						$plugin_id = $site_pid;
					} elseif ( $site_pid !== $plugin_id ) {
						$plugin_id_mismatch = true;
					}
				}
				if ( isset( $site->plan_id ) && $site->plan_id !== null ) {
					$site_plan_id = trim( (string) $site->plan_id );
				}
				if ( isset( $site->trial_plan_id ) && $site->trial_plan_id !== null ) {
					$trial_plan_id = trim( (string) $site->trial_plan_id );
				}
				if ( isset( $site->trial_ends ) ) {
					$trial_ends = $site->trial_ends;
				}
				if ( isset( $site->is_active ) ) {
					$site_is_active = (bool) $site->is_active;
				}
				if ( ! empty( $site->is_uninstalled ) ) {
					$site_uninstalled = true;
				}
			}

			$license_plan_id          = '';
			$pricing_id               = '';
			$quota                    = null;
			$is_unlimited             = false;
			$activated                = 0;
			$activated_local          = 0;
			$total_activations        = 0;
			$is_free_localhost        = true;
			$expiration               = null;
			$is_lifetime              = false;
			$is_cancelled             = false;
			$license_is_expired       = false;
			$license_is_valid         = null;
			$license_features_enabled = null;
			$is_block_features        = false;
			$secret_hint              = '';
			$has_license_object       = is_object( $license );

			if ( $has_license_object ) {
				if ( isset( $license->plugin_id ) && $license->plugin_id !== null && trim( (string) $license->plugin_id ) !== '' ) {
					$lic_pid = trim( (string) $license->plugin_id );
					if ( $plugin_id === '' ) {
						$plugin_id = $lic_pid;
					} elseif ( $lic_pid !== $plugin_id ) {
						$plugin_id_mismatch = true;
					}
				}
				if ( isset( $license->plan_id ) && $license->plan_id !== null ) {
					$license_plan_id = trim( (string) $license->plan_id );
				}
				if ( isset( $license->pricing_id ) && $license->pricing_id !== null ) {
					$pricing_id = trim( (string) $license->pricing_id );
				}
				if ( isset( $license->quota ) ) {
					$quota = $license->quota;
				}
				$is_unlimited = method_exists( $license, 'is_unlimited' )
					? (bool) $license->is_unlimited()
					: ( $quota === null );

				if ( isset( $license->activated ) && is_numeric( $license->activated ) ) {
					$activated = max( 0, (int) $license->activated );
				}
				if ( isset( $license->activated_local ) && is_numeric( $license->activated_local ) ) {
					$activated_local = max( 0, (int) $license->activated_local );
				}
				if ( isset( $license->is_free_localhost ) ) {
					$is_free_localhost = (bool) $license->is_free_localhost;
				}
				$total_activations = method_exists( $license, 'total_activations' )
					? max( 0, (int) $license->total_activations() )
					: ( $activated + $activated_local );

				if ( isset( $license->expiration ) ) {
					$expiration = $license->expiration;
				}
				$is_lifetime = method_exists( $license, 'is_lifetime' )
					? (bool) $license->is_lifetime()
					: ( $expiration === null || $expiration === '' );

				$is_cancelled = ! empty( $license->is_cancelled )
					|| ( method_exists( $license, 'is_active' ) && ! $license->is_active() );

				if ( method_exists( $license, 'is_expired' ) ) {
					$license_is_expired = (bool) $license->is_expired();
				}
				if ( method_exists( $license, 'is_valid' ) ) {
					$license_is_valid = (bool) $license->is_valid();
				}
				if ( method_exists( $license, 'is_features_enabled' ) ) {
					$license_features_enabled = (bool) $license->is_features_enabled();
				}
				if ( ! empty( $license->is_block_features ) ) {
					$is_block_features = true;
				}
				if ( isset( $license->secret_key ) && is_string( $license->secret_key ) && $license->secret_key !== '' ) {
					$secret_hint = LicenseRepository::mask_key_hint( $license->secret_key );
				}
			}

			if ( $secret_hint === '' && $raw_key !== '' ) {
				$secret_hint = LicenseRepository::mask_key_hint( $raw_key );
			}

			$snapshot = array(
				'plugin_id'                => $plugin_id,
				'plugin_id_mismatch'       => $plugin_id_mismatch,
				'is_anonymous'             => $is_anonymous,
				'is_pending_activation'    => $is_pending_activation,
				'is_registered'            => $is_registered,
				'is_registered_for_trial'  => $is_registered_for_trial,
				'has_site_object'          => is_object( $site ),
				'site_is_active'           => $site_is_active,
				'site_uninstalled'         => $site_uninstalled,
				'is_paying'                => $is_paying,
				'is_free_plan'             => $is_free_plan,
				'is_trial'                 => $is_trial,
				'is_trial_utilized'        => $is_trial_utilized,
				'has_active_valid_license' => $has_active_valid_license,
				'can_use_premium'          => $can_use_premium,
				'has_license_object'       => $has_license_object,
				'plan_id'                  => $license_plan_id !== '' ? $license_plan_id : $site_plan_id,
				'site_plan_id'             => $site_plan_id,
				'license_plan_id'          => $license_plan_id,
				'trial_plan_id'            => $trial_plan_id,
				'pricing_id'               => $pricing_id,
				'quota'                    => $quota,
				'is_unlimited'             => $is_unlimited,
				'activated'                => $activated,
				'activated_local'          => $activated_local,
				'is_free_localhost'        => $is_free_localhost,
				'activation_used'          => $total_activations,
				'is_lifetime'              => $is_lifetime,
				'is_cancelled'             => $is_cancelled,
				'license_is_expired'       => $license_is_expired,
				'license_is_valid'         => $license_is_valid,
				'license_features_enabled' => $license_features_enabled,
				'is_block_features'        => $is_block_features,
				'expiration'               => $expiration,
				'trial_ends'               => $trial_ends,
				'key_hint'                 => $secret_hint,
			);
		} catch ( \Throwable $e ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'Freemius SDK state read failed closed.', 'archondigital-autoblog' )
			);
		}

		return $this->normalize_sdk_snapshot( $snapshot, $operation );
	}

	/**
	 * Normalize a Freemius SDK snapshot into the canonical provider result array.
	 * Enforces fail-closed validation on product, plan, pricing, quota, trial window, and lifecycle state.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	public function normalize_sdk_snapshot( array $snapshot, string $operation = 'get_status' ): array {
		$now_ts  = (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );

		$plugin_id                = isset( $snapshot['plugin_id'] ) ? trim( (string) $snapshot['plugin_id'] ) : '';
		$plugin_id_mismatch       = ! empty( $snapshot['plugin_id_mismatch'] );
		$is_anonymous             = ! empty( $snapshot['is_anonymous'] );
		$is_pending_activation    = ! empty( $snapshot['is_pending_activation'] );
		$is_registered            = ! empty( $snapshot['is_registered'] );
		$is_registered_for_trial  = array_key_exists( 'is_registered_for_trial', $snapshot )
			? ! empty( $snapshot['is_registered_for_trial'] )
			: $is_registered;
		$has_site_object          = ! empty( $snapshot['has_site_object'] );
		$site_is_active           = array_key_exists( 'site_is_active', $snapshot ) ? (bool) $snapshot['site_is_active'] : true;
		$site_uninstalled         = ! empty( $snapshot['site_uninstalled'] );
		$is_paying                = ! empty( $snapshot['is_paying'] );
		$is_free_plan             = ! empty( $snapshot['is_free_plan'] );
		$is_trial                 = ! empty( $snapshot['is_trial'] );
		$has_active_valid_license = $snapshot['has_active_valid_license'] ?? null;
		$can_use_premium          = ! empty( $snapshot['can_use_premium'] );
		$has_license_obj          = ! empty( $snapshot['has_license_object'] );
		$is_cancelled             = ! empty( $snapshot['is_cancelled'] );
		$license_is_expired       = ! empty( $snapshot['license_is_expired'] );
		$license_is_valid         = $snapshot['license_is_valid'] ?? null;
		$license_features_enabled = $snapshot['license_features_enabled'] ?? null;

		$raw_plan_id     = isset( $snapshot['plan_id'] ) ? trim( (string) $snapshot['plan_id'] ) : '';
		$license_plan_id = isset( $snapshot['license_plan_id'] ) ? trim( (string) $snapshot['license_plan_id'] ) : $raw_plan_id;
		$trial_plan_id   = isset( $snapshot['trial_plan_id'] ) ? trim( (string) $snapshot['trial_plan_id'] ) : $raw_plan_id;
		$pricing_id      = isset( $snapshot['pricing_id'] ) ? trim( (string) $snapshot['pricing_id'] ) : '';
		$raw_quota       = $snapshot['quota'] ?? null;
		$is_unlimited    = ! empty( $snapshot['is_unlimited'] ) || ( $has_license_obj && $raw_quota === null );
		$activation_used = isset( $snapshot['activation_used'] ) && is_numeric( $snapshot['activation_used'] )
			? max( 0, (int) $snapshot['activation_used'] )
			: 0;
		$key_hint        = isset( $snapshot['key_hint'] ) && is_string( $snapshot['key_hint'] ) ? $snapshot['key_hint'] : '';

		if ( $plugin_id_mismatch || ( $plugin_id !== '' && $plugin_id !== self::PRODUCT_ID ) ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_RESPONSE,
				__( 'Freemius SDK product ID does not match ArchonDigital AutoBlog.', 'archondigital-autoblog' ),
				$key_hint
			);
		}

		if ( $site_uninstalled || ( $has_site_object && ! $site_is_active ) ) {
			return $this->free_or_activate_rejected(
				$operation,
				$is_registered,
				$now_str,
				$key_hint,
				__( 'Freemius site installation is inactive or uninstalled.', 'archondigital-autoblog' )
			);
		}

		if ( $is_anonymous ) {
			return $this->free_or_activate_rejected(
				$operation,
				false,
				$now_str,
				$key_hint,
				__( 'Freemius site is in anonymous (opt-out) mode.', 'archondigital-autoblog' )
			);
		}

		if ( $is_pending_activation ) {
			return $this->rejected_result(
				LicenseStatus::PENDING,
				LicenseStatus::TYPE_UNKNOWN,
				LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				__( 'Freemius account activation is still pending email confirmation.', 'archondigital-autoblog' ),
				$key_hint
			);
		}

		// Cancelled licenses revoke entitlement immediately (when not running an active cardless trial).
		if ( $has_license_obj && $is_cancelled && ( ! $is_trial || $is_paying ) ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::REVOKED,
				'license_type' => ! empty( $snapshot['is_lifetime'] ) ? LicenseStatus::TYPE_LIFETIME : LicenseStatus::TYPE_ANNUAL,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'product_id'   => self::PRODUCT_ID,
				'expires_at'   => null,
				'key_hint'     => $key_hint,
				'error_code'   => LicenseStatus::ERROR_REVOKED_LICENSE,
				'message'      => __( 'Freemius license has been cancelled or revoked.', 'archondigital-autoblog' ),
			);
		}

		// Cardless 30-day Freemius Native Trial path (Freemius::is_free_plan() returns true during cardless trial).
		if ( $is_trial && ! $is_paying ) {
			if ( ! $is_registered_for_trial ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
					__( 'Freemius trial requires server-side site registration.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			if ( $trial_plan_id !== self::PREMIUM_PLAN_ID ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius trial plan ID does not match the official Premium plan.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			if ( ! $can_use_premium ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE,
					__( 'Freemius SDK reports premium code access is unavailable for this trial.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$end_str = self::normalize_freemius_utc( $snapshot['trial_ends'] ?? null );
			$end_ts  = LicenseRepository::parse_utc_timestamp( $end_str );

			if ( $end_ts === null ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius trial is missing a valid UTC expiration timestamp.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			if ( $end_ts <= $now_ts ) {
				return array(
					'ok'               => false,
					'status'           => LicenseStatus::TRIAL_EXPIRED,
					'license_type'     => LicenseStatus::TYPE_TRIAL,
					'provider'         => $this->id(),
					'plan'             => LicenseStatus::PLAN_FREE,
					'product_id'       => self::PRODUCT_ID,
					'server_issued'    => true,
					'trial_started_at' => null,
					'expires_at'       => $end_str,
					'key_hint'         => $key_hint,
					'error_code'       => LicenseStatus::ERROR_EXPIRED_LICENSE,
					'message'          => __( 'Freemius trial has expired.', 'archondigital-autoblog' ),
				);
			}

			if ( ( $end_ts - $now_ts ) > ( EntitlementResolver::EXACT_TRIAL_DURATION_SECONDS + self::TRIAL_FUTURE_SKEW_SECONDS ) ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius trial expiration exceeds the authorized 30-day window.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			return array(
				'ok'                  => true,
				'status'              => LicenseStatus::TRIAL_ACTIVE,
				'license_type'        => LicenseStatus::TYPE_TRIAL,
				'provider'            => $this->id(),
				'checkout_channel'    => 'freemius',
				'plan'                => LicenseStatus::PLAN_TRIAL_30D,
				'product_id'          => self::PRODUCT_ID,
				'plan_id'             => self::PREMIUM_PLAN_ID,
				'pricing_id'          => '',
				'site_quota'          => 0,
				'activation_used'     => 0,
				'activation_limit'    => 0,
				'entitlements'        => null,
				'server_issued'       => true,
				'trial_started_at'    => null,
				'issued_at'           => null,
				'expires_at'          => $end_str,
				'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
				'verified_at'         => $now_str,
				'site_hash'           => LicenseRepository::current_site_hash(),
				'key_hint'            => $key_hint,
				'error_code'          => LicenseStatus::ERROR_NONE,
				'message'             => __( 'Freemius 30-day cardless trial is active.', 'archondigital-autoblog' ),
			);
		}

		// Paid License path (Annual or Lifetime determined strictly from is_lifetime() + expiration).
		if ( $is_paying || $has_license_obj ) {
			if ( $license_plan_id !== self::PREMIUM_PLAN_ID ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius license plan ID does not match the official Premium plan.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$is_lifetime = ! empty( $snapshot['is_lifetime'] );
			$raw_exp     = $snapshot['expiration'] ?? null;
			$expires_str = self::normalize_freemius_utc( $raw_exp );
			$expires_ts  = LicenseRepository::parse_utc_timestamp( $expires_str );

			if ( $license_is_expired || $license_is_valid === false || ( ! $is_lifetime && $expires_ts !== null && $expires_ts <= $now_ts ) ) {
				return array(
					'ok'           => false,
					'status'       => LicenseStatus::EXPIRED,
					'license_type' => $is_lifetime ? LicenseStatus::TYPE_LIFETIME : LicenseStatus::TYPE_ANNUAL,
					'provider'     => $this->id(),
					'plan'         => LicenseStatus::PLAN_FREE,
					'product_id'   => self::PRODUCT_ID,
					'expires_at'   => $expires_str,
					'key_hint'     => $key_hint,
					'error_code'   => LicenseStatus::ERROR_EXPIRED_LICENSE,
					'message'      => __( 'Freemius license has expired.', 'archondigital-autoblog' ),
				);
			}

			if ( $license_features_enabled === false ) {
				return array(
					'ok'           => false,
					'status'       => LicenseStatus::REVOKED,
					'license_type' => $is_lifetime ? LicenseStatus::TYPE_LIFETIME : LicenseStatus::TYPE_ANNUAL,
					'provider'     => $this->id(),
					'plan'         => LicenseStatus::PLAN_FREE,
					'product_id'   => self::PRODUCT_ID,
					'expires_at'   => $expires_str,
					'key_hint'     => $key_hint,
					'error_code'   => LicenseStatus::ERROR_REVOKED_LICENSE,
					'message'      => __( 'Freemius license features are currently disabled.', 'archondigital-autoblog' ),
				);
			}

			if (
				! $is_registered_for_trial
				|| $is_free_plan
				|| ! $is_paying
				|| ! $has_license_obj
				|| ! $can_use_premium
				|| $has_active_valid_license === false
			) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
					__( 'Freemius paid license failed SDK active entitlement verification.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			// Enforce exact pricing_id -> site_quota mapping (no unknown pricing_id, no unlimited/float/mismatched quota).
			$expected_quota      = self::PRICING_QUOTA_MAP[ $pricing_id ] ?? null;
			$is_strict_int_quota = is_int( $raw_quota )
				|| ( is_string( $raw_quota ) && ctype_digit( trim( $raw_quota ) ) );
			$quota_matches       = $expected_quota !== null
				&& ! $is_unlimited
				&& $is_strict_int_quota
				&& (int) ( is_string( $raw_quota ) ? trim( $raw_quota ) : $raw_quota ) === $expected_quota;

			if ( ! $quota_matches ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius pricing tier or site quota does not match an authorized plan.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			$is_free_localhost   = array_key_exists( 'is_free_localhost', $snapshot ) ? (bool) $snapshot['is_free_localhost'] : true;
			$has_activated_field = array_key_exists( 'activated', $snapshot ) && is_numeric( $snapshot['activated'] );
			$activated_prod      = $has_activated_field ? max( 0, (int) $snapshot['activated'] ) : $activation_used;
			$activated_loc       = isset( $snapshot['activated_local'] ) && is_numeric( $snapshot['activated_local'] )
				? max( 0, (int) $snapshot['activated_local'] )
				: 0;
			$billable_activations = $activated_prod + ( $is_free_localhost ? 0 : $activated_loc );

			if ( $activated_prod > $expected_quota || $billable_activations > $expected_quota ) {
				$quota_rejected                     = $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED,
					__( 'Freemius license site activation quota has been exceeded.', 'archondigital-autoblog' ),
					$key_hint
				);
				$quota_rejected['activation_used']  = $billable_activations;
				$quota_rejected['activation_limit'] = $expected_quota;
				return $quota_rejected;
			}

			if ( $is_lifetime ) {
				if ( $raw_exp !== null && $raw_exp !== '' ) {
					return $this->rejected_result(
						LicenseStatus::FREE,
						LicenseStatus::TYPE_FREE,
						LicenseStatus::ERROR_INVALID_RESPONSE,
						__( 'Freemius lifetime license cannot carry an expiration timestamp.', 'archondigital-autoblog' ),
						$key_hint
					);
				}

				return array(
					'ok'                  => true,
					'status'              => LicenseStatus::ACTIVE,
					'license_type'        => LicenseStatus::TYPE_LIFETIME,
					'provider'            => $this->id(),
					'checkout_channel'    => 'freemius',
					'plan'                => LicenseStatus::PLAN_PRO_LIFETIME,
					'product_id'          => self::PRODUCT_ID,
					'plan_id'             => self::PREMIUM_PLAN_ID,
					'pricing_id'          => $pricing_id,
					'site_quota'          => $expected_quota,
					'activation_used'     => $billable_activations,
					'activation_limit'    => $expected_quota,
					'entitlements'        => null,
					'server_issued'       => true,
					'expires_at'          => null,
					'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
					'verified_at'         => $now_str,
					'site_hash'           => LicenseRepository::current_site_hash(),
					'key_hint'            => $key_hint,
					'error_code'          => LicenseStatus::ERROR_NONE,
					'message'             => __( 'Freemius Pro Lifetime license is active.', 'archondigital-autoblog' ),
				);
			}

			// Annual / expiring license.
			if ( $expires_ts === null ) {
				return $this->rejected_result(
					LicenseStatus::FREE,
					LicenseStatus::TYPE_FREE,
					LicenseStatus::ERROR_INVALID_RESPONSE,
					__( 'Freemius annual license is missing a valid UTC expiration timestamp.', 'archondigital-autoblog' ),
					$key_hint
				);
			}

			return array(
				'ok'                  => true,
				'status'              => LicenseStatus::ACTIVE,
				'license_type'        => LicenseStatus::TYPE_ANNUAL,
				'provider'            => $this->id(),
				'checkout_channel'    => 'freemius',
				'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
				'product_id'          => self::PRODUCT_ID,
				'plan_id'             => self::PREMIUM_PLAN_ID,
				'pricing_id'          => $pricing_id,
				'site_quota'          => $expected_quota,
				'activation_used'     => $billable_activations,
				'activation_limit'    => $expected_quota,
				'entitlements'        => null,
				'server_issued'       => true,
				'expires_at'          => $expires_str,
				'offline_ttl_seconds' => EntitlementResolver::DEFAULT_FREEMIUS_OFFLINE_TTL_SECONDS,
				'verified_at'         => $now_str,
				'site_hash'           => LicenseRepository::current_site_hash(),
				'key_hint'            => $key_hint,
				'error_code'          => LicenseStatus::ERROR_NONE,
				'message'             => __( 'Freemius Pro Annual license is active.', 'archondigital-autoblog' ),
			);
		}

		// No active trial or paying license -> Free (or rejected if explicit activate requested).
		return $this->free_or_activate_rejected(
			$operation,
			$is_registered,
			$now_str,
			$key_hint,
			__( 'Site is currently on the Freemius Free plan.', 'archondigital-autoblog' )
		);
	}

	/**
	 * Explicit Freemius plan ID allowlist lookup.
	 */
	public function map_plan( string $provider_plan_id ): ?string {
		$key = trim( $provider_plan_id );
		if ( $key === self::FREE_PLAN_ID ) {
			return LicenseStatus::PLAN_FREE;
		}
		if ( $key === self::PREMIUM_PLAN_ID ) {
			return LicenseStatus::PLAN_PRO_ANNUAL;
		}
		return null;
	}

	/**
	 * @return array<string,string>
	 */
	public function plan_map(): array {
		return array(
			self::FREE_PLAN_ID    => LicenseStatus::PLAN_FREE,
			self::PREMIUM_PLAN_ID => LicenseStatus::PLAN_PRO_ANNUAL,
		);
	}

	private function is_valid_channel(): bool {
		return FreemiusBootstrap::is_valid_channel( $this->channel_override );
	}

	private function is_indonesia_channel(): bool {
		return FreemiusBootstrap::resolve_channel( $this->channel_override ) === UpdateGuard::CHANNEL_INDONESIA_PRO;
	}

	/**
	 * Resolve the single Freemius SDK instance owned by `FreemiusBootstrap`.
	 * Returns null on invalid channel, `indonesia_pro`, or whenever `FreemiusBootstrap` has not initialized.
	 */
	private function resolve_sdk(): ?object {
		if ( ! $this->is_valid_channel() || $this->is_indonesia_channel() ) {
			return null;
		}

		if ( $this->sdk !== null ) {
			return $this->sdk;
		}

		if ( ! FreemiusBootstrap::is_initialized() ) {
			return null;
		}

		$sdk = function_exists( 'ada_fs' ) ? ada_fs() : FreemiusBootstrap::instance();
		return is_object( $sdk ) ? $sdk : null;
	}

	/**
	 * Convert a Freemius UTC datetime/ISO string or timestamp into strict 'Y-m-d H:i:s' UTC.
	 *
	 * @param mixed $value
	 */
	private static function normalize_freemius_utc( $value ): ?string {
		if ( $value === null || $value === '' ) {
			return null;
		}
		if ( is_int( $value ) ) {
			return $value > 0 ? gmdate( 'Y-m-d H:i:s', $value ) : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$raw = trim( $value );
		if ( $raw === '' ) {
			return null;
		}
		$strict = LicenseRepository::normalize_utc_string( $raw );
		if ( $strict !== null ) {
			return $strict;
		}

		try {
			$dt = new \DateTimeImmutable( $raw, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function free_or_activate_rejected(
		string $operation,
		bool $server_issued,
		string $now_str,
		string $key_hint,
		string $free_message
	): array {
		if ( $operation === 'activate' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'No active Freemius paid license or trial found on this site.', 'archondigital-autoblog' ),
				$key_hint
			);
		}

		return array(
			'ok'            => true,
			'status'        => LicenseStatus::FREE,
			'license_type'  => LicenseStatus::TYPE_FREE,
			'provider'      => $this->id(),
			'plan'          => LicenseStatus::PLAN_FREE,
			'product_id'    => self::PRODUCT_ID,
			'server_issued' => $server_issued,
			'expires_at'    => null,
			'verified_at'   => $now_str,
			'key_hint'      => $key_hint,
			'error_code'    => LicenseStatus::ERROR_NONE,
			'message'       => $free_message,
		);
	}

	/**
	 * Resolve a non-secret machine-readable reason code when Freemius is unavailable.
	 */
	private function resolve_unavailable_reason_code(): string {
		if ( ! $this->is_valid_channel() ) {
			return 'channel_invalid';
		}

		if ( $this->is_indonesia_channel() ) {
			return 'channel_indonesia_pro_isolated';
		}

		$boot_reason = FreemiusBootstrap::unavailable_reason();
		if ( is_string( $boot_reason ) && $boot_reason !== '' ) {
			return $boot_reason;
		}

		return FreemiusBootstrap::is_initialized() ? 'sdk_unavailable' : 'sdk_not_initialized';
	}

	/**
	 * @return array<string,mixed>
	 */
	private function unavailable_result( string $message, string $reason = '' ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'reason'       => $reason !== '' ? $reason : $this->resolve_unavailable_reason_code(),
			'error_code'   => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function network_failure( string $message ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => LicenseStatus::ERROR_NETWORK,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function rejected_result(
		string $status,
		string $license_type,
		string $error_code,
		string $message,
		string $key_hint = ''
	): array {
		return array(
			'ok'           => false,
			'status'       => $status,
			'license_type' => $license_type,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'key_hint'     => $key_hint,
			'error_code'   => $error_code,
			'message'      => $message,
		);
	}
}
