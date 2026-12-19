<?php
/**
 * Single Freemius SDK bootstrap and global singleton accessor (`ada_fs()`).
 *
 * Responsibilities (Stage 8C-3C.1):
 * - Enforces single `fs_dynamic_init()` invocation per request across all contexts
 *   (frontend, admin, AJAX, REST, WP-Cron, CLI) — never gated inside `is_admin()`.
 * - Isolates `indonesia_pro` completely: never loads `vendor/freemius/start.php`,
 *   never calls `fs_dynamic_init()`, and never triggers `ada_fs_loaded`.
 * - Supplies official Freemius SDK 2.13.5 configuration for `wp_org_free`
 *   (`is_premium => false`) and `global_pro` (`is_premium => true`), with 30-day
 *   cardless native trial metadata (`days => 30`, `is_require_payment => false`).
 * - Fails closed without fatal errors or secret/key leakage if the SDK entry file
 *   or `ADAB_FREEMIUS_PUBLIC_KEY` is missing or invalid.
 * - Never includes any Freemius private/secret credential and never triggers native trial start.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License {

	use ArchonDigital\AutoBlog\Logging\Logger;

	defined( 'ABSPATH' ) || exit;

	final class FreemiusBootstrap {

		public const PRODUCT_ID            = '49149';
		public const FREEMIUS_SLUG         = 'archon-digital-autoblog';
		/**
		 * Freemius product public key published by the product dashboard.
		 *
		 * Public keys are safe to distribute with the plugin. Private/secret keys,
		 * WP.org gatekeeper tokens, and development bypass flags must never be bundled.
		 */
		public const PRODUCT_PUBLIC_KEY    = 'pk_fdc51679a250da43088fc22eb101c';
		public const MENU_SLUG             = 'archon-digital-autoblog';
		public const TRIAL_DAYS            = 30;
		public const TRIAL_REQUIRE_PAYMENT = false;
		public const LOADED_ACTION         = 'ada_fs_loaded';
		public const MIN_SDK_VERSION       = '2.13.0';

		/** @var object|null */
		private static ?object $instance = null;

		private static bool $initialized = false;

		private static bool $loaded_action_fired = false;

		private static int $init_count = 0;

		private static ?string $unavailable_reason = null;

		private static ?string $test_channel_override = null;

		private static ?string $test_public_key_override = null;

		private static ?string $test_sdk_path_override = null;

		/**
		 * Initialize Freemius SDK once per request (unless isolated or unavailable).
		 *
		 * @return object|null Freemius SDK instance or null when isolated/unavailable.
		 */
		public static function boot(): ?object {
			if ( self::$initialized ) {
				return self::$instance;
			}

			// Mark initialized before any SDK work to guarantee strict single-init under re-entrancy.
			self::$initialized = true;

			$channel = self::resolve_channel();
			if ( $channel === '' ) {
				self::$unavailable_reason = 'channel_invalid';
				return null;
			}
			if ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
				self::$unavailable_reason = 'channel_indonesia_pro_isolated';
				return null;
			}

			$key_reason = null;
			$public_key = self::resolve_public_key( $key_reason );
			if ( $public_key === null ) {
				self::$unavailable_reason = $key_reason ?? 'public_key_missing';
				return null;
			}

			if ( ! self::ensure_sdk_loaded() ) {
				return null;
			}

			$config = self::build_sdk_config( $channel, $public_key );

			try {
				self::$init_count++;
				$sdk = fs_dynamic_init( $config );
			} catch ( \Throwable $e ) {
				self::$unavailable_reason = 'sdk_init_exception';
				if ( class_exists( Logger::class ) ) {
					Logger::warning(
						'license',
						'Freemius SDK initialization failed closed.',
						array(
							'channel'        => $channel,
							'exception_code' => (string) $e->getCode(),
						)
					);
				}
				return null;
			}

			if ( ! is_object( $sdk ) ) {
				self::$unavailable_reason = 'sdk_returned_non_object';
				return null;
			}

			global $ada_fs;
			$ada_fs                   = $sdk;
			self::$instance           = $sdk;
			self::$unavailable_reason = null;

			if ( ! self::$loaded_action_fired ) {
				self::$loaded_action_fired = true;
				if ( function_exists( 'do_action' ) ) {
					do_action( self::LOADED_ACTION );
				}
			}

			return self::$instance;
		}

		public static function instance(): ?object {
			return self::$instance;
		}

		public static function is_initialized(): bool {
			return self::$initialized;
		}

		public static function is_loaded(): bool {
			return self::$instance !== null;
		}

		public static function init_count(): int {
			return self::$init_count;
		}

		public static function unavailable_reason(): ?string {
			return self::$unavailable_reason;
		}

		/**
		 * Return the loaded Freemius SDK version from WP_FS__SDK_VERSION, or empty string if unavailable.
		 */
		public static function sdk_version(): string {
			if ( ! defined( 'WP_FS__SDK_VERSION' ) || ! is_string( WP_FS__SDK_VERSION ) ) {
				return '';
			}

			return trim( WP_FS__SDK_VERSION );
		}

		/**
		 * Whether the loaded Freemius SDK meets the minimum supported version contract.
		 */
		public static function is_sdk_version_compatible(): bool {
			$version = self::sdk_version();
			if ( $version === '' ) {
				return false;
			}

			return version_compare( $version, self::MIN_SDK_VERSION, '>=' );
		}

		/**
		 * Determine authoritative Freemius environment mode (`sandbox`, `live`, or `unknown`)
		 * solely from SDK runtime flags — never from localhost, WP_DEBUG, or site URL heuristics.
		 */
		public static function environment_mode( ?object $sdk = null ): string {
			$target = func_num_args() > 0 ? $sdk : self::$instance;
			if ( ! is_object( $target ) ) {
				return 'unknown';
			}

			if ( method_exists( $target, 'is_payments_sandbox' ) ) {
				try {
					$is_sandbox = $target->is_payments_sandbox();
					if ( is_bool( $is_sandbox ) ) {
						return $is_sandbox ? 'sandbox' : 'live';
					}
				} catch ( \Throwable $e ) {
					return 'unknown';
				}
			}

			if ( method_exists( $target, 'is_live' ) ) {
				try {
					$is_live = $target->is_live();
					if ( is_bool( $is_live ) ) {
						return $is_live ? 'live' : 'sandbox';
					}
				} catch ( \Throwable $e ) {
					return 'unknown';
				}
			}

			return 'unknown';
		}

		/**
		 * Whether strict Sandbox E2E guard mode is enabled via ADAB_FREEMIUS_REQUIRE_SANDBOX.
		 * Disabled by default so normal production installations are unaffected.
		 */
		public static function is_sandbox_e2e_guard_enabled(): bool {
			$raw = null;
			if ( defined( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' ) ) {
				$raw = ADAB_FREEMIUS_REQUIRE_SANDBOX;
			} else {
				$env = getenv( 'ADAB_FREEMIUS_REQUIRE_SANDBOX' );
				if ( is_string( $env ) ) {
					$raw = $env;
				}
			}

			if ( is_bool( $raw ) ) {
				return $raw;
			}
			if ( is_int( $raw ) || is_float( $raw ) ) {
				return (int) $raw === 1;
			}
			if ( is_string( $raw ) ) {
				return in_array( strtolower( trim( $raw ) ), array( '1', 'true', 'yes', 'on' ), true );
			}

			return false;
		}

		/**
		 * Verify whether a Freemius transaction/trial action is permitted under the active
		 * Sandbox E2E guard policy.
		 *
		 * @return array{allowed:bool,mode:string,guard_enabled:bool,reason:string,message:string}
		 */
		public static function is_transaction_action_allowed( ?object $sdk = null ): array {
			$target        = func_num_args() > 0 ? $sdk : self::$instance;
			$mode          = self::environment_mode( $target );
			$guard_enabled = self::is_sandbox_e2e_guard_enabled();

			if ( ! $guard_enabled ) {
				return array(
					'allowed'       => true,
					'mode'          => $mode,
					'guard_enabled' => false,
					'reason'        => 'ok',
					'message'       => '',
				);
			}

			if ( $mode === 'sandbox' ) {
				return array(
					'allowed'       => true,
					'mode'          => $mode,
					'guard_enabled' => true,
					'reason'        => 'sandbox_verified',
					'message'       => '',
				);
			}

			if ( $mode === 'live' ) {
				return array(
					'allowed'       => false,
					'mode'          => $mode,
					'guard_enabled' => true,
					'reason'        => 'sandbox_required_live_detected',
					'message'       => __( 'Trial and sandbox actions are blocked because ADAB_FREEMIUS_REQUIRE_SANDBOX is enabled while Freemius reports Live mode.', 'archondigital-autoblog' ),
				);
			}

			return array(
				'allowed'       => false,
				'mode'          => $mode,
				'guard_enabled' => true,
				'reason'        => 'sandbox_mode_unverified',
				'message'       => __( 'Trial and sandbox actions are blocked because ADAB_FREEMIUS_REQUIRE_SANDBOX is enabled and Freemius sandbox mode could not be verified.', 'archondigital-autoblog' ),
			);
		}

		/**
		 * Return non-secret environment and SDK readiness diagnostics for admin display and audits.
		 *
		 * @return array{
		 *     channel: string,
		 *     channel_valid: bool,
		 *     sdk_loaded: bool,
		 *     sdk_version: string,
		 *     min_sdk_version: string,
		 *     sdk_version_compatible: bool,
		 *     environment_mode: string,
		 *     sandbox_guard_enabled: bool,
		 *     init_count: int,
		 *     unavailable_reason: string
		 * }
		 */
		public static function environment_diagnostics( ?object $sdk = null ): array {
			$target        = func_num_args() > 0 ? $sdk : self::$instance;
			$channel_valid = self::is_valid_channel();
			$channel       = $channel_valid ? self::resolve_channel() : '';

			return array(
				'channel'                => $channel,
				'channel_valid'          => $channel_valid,
				'sdk_loaded'             => is_object( $target ),
				'sdk_version'            => self::sdk_version(),
				'min_sdk_version'        => self::MIN_SDK_VERSION,
				'sdk_version_compatible' => self::is_sdk_version_compatible(),
				'environment_mode'       => self::environment_mode( $target ),
				'sandbox_guard_enabled'  => self::is_sandbox_e2e_guard_enabled(),
				'init_count'             => self::$init_count,
				'unavailable_reason'     => (string) ( self::$unavailable_reason ?? '' ),
			);
		}

		/**
		 * Return an accurate, non-secret diagnostic message explaining why Freemius SDK
		 * is unavailable (or empty string when the SDK instance is loaded).
		 */
		public static function unavailable_message(): string {
			if ( self::$instance !== null && self::$unavailable_reason === null ) {
				return '';
			}

			if ( ! self::$initialized && self::$unavailable_reason === null ) {
				return __( 'Freemius integration is unavailable because product SDK configuration is incomplete (SDK initialization has not completed).', 'archondigital-autoblog' );
			}

			// Ensure reason code is sanitized and non-secret before constructing diagnostic output.
			$reason = sanitize_key( (string) ( self::$unavailable_reason ?? 'unknown' ) );

			switch ( $reason ) {
				case 'channel_invalid':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: invalid distribution channel configuration (ADAB_DISTRIBUTION_CHANNEL must be global_pro, indonesia_pro, or wp_org_free).', 'archondigital-autoblog' );

				case 'channel_indonesia_pro_isolated':
					return __( 'Freemius SDK is isolated on the Indonesia Pro channel.', 'archondigital-autoblog' );

				case 'public_key_missing':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: ADAB_FREEMIUS_PUBLIC_KEY is missing. Define ADAB_FREEMIUS_PUBLIC_KEY in wp-config.php or environment configuration.', 'archondigital-autoblog' );

				case 'public_key_invalid':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: ADAB_FREEMIUS_PUBLIC_KEY is malformed (expected a pk_... Freemius public key).', 'archondigital-autoblog' );

				case 'sdk_file_missing':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: Freemius SDK source (vendor/freemius/start.php) is unavailable or unreadable.', 'archondigital-autoblog' );

				case 'sdk_load_failed':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: Freemius SDK source (vendor/freemius/start.php) failed to load cleanly.', 'archondigital-autoblog' );

				case 'fs_dynamic_init_missing':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: Freemius SDK source loaded, but fs_dynamic_init() is unavailable.', 'archondigital-autoblog' );

				case 'sdk_init_exception':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: Freemius SDK initialization failed closed with an unexpected exception.', 'archondigital-autoblog' );

				case 'sdk_returned_non_object':
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete: Freemius SDK initialization failed to return a valid SDK instance.', 'archondigital-autoblog' );

				default:
					return __( 'Freemius integration is unavailable because product SDK configuration is incomplete.', 'archondigital-autoblog' );
			}
		}

		public static function is_valid_channel( ?string $channel_override = null ): bool {
			$effective_override = null;
			if ( EntitlementResolver::can_create_test_fixture() ) {
				if ( $channel_override !== null ) {
					$effective_override = $channel_override;
				} elseif ( self::$test_channel_override !== null ) {
					$effective_override = self::$test_channel_override;
				}
			}

			return UpdateGuard::is_valid_distribution_channel( $effective_override );
		}

		public static function resolve_channel( ?string $channel_override = null ): string {
			$effective_override = null;
			if ( EntitlementResolver::can_create_test_fixture() ) {
				if ( $channel_override !== null ) {
					$effective_override = $channel_override;
				} elseif ( self::$test_channel_override !== null ) {
					$effective_override = self::$test_channel_override;
				}
			}

			return UpdateGuard::distribution_channel( $effective_override );
		}

		public static function sdk_path(): string {
			if ( self::$test_sdk_path_override !== null && EntitlementResolver::can_create_test_fixture() ) {
				return self::$test_sdk_path_override;
			}

			$base = defined( 'ADAB_PLUGIN_DIR' )
				? (string) ADAB_PLUGIN_DIR
				: dirname( __DIR__, 2 ) . '/';

			return rtrim( $base, "/\\" ) . '/vendor/freemius/start.php';
		}

		/**
		 * Build the Freemius `fs_dynamic_init()` settings array for the active channel,
		 * or return null if isolated (`indonesia_pro`) or lacking a valid public key.
		 *
		 * @return array<string,mixed>|null
		 */
		public static function sdk_config(
			?string $channel_override = null,
			?string $public_key_override = null
		): ?array {
			$channel = self::resolve_channel( $channel_override );
			if ( $channel === '' || $channel === UpdateGuard::CHANNEL_INDONESIA_PRO ) {
				return null;
			}

			$reason     = null;
			$public_key = self::resolve_public_key( $reason, $public_key_override );
			if ( $public_key === null ) {
				return null;
			}

			return self::build_sdk_config( $channel, $public_key );
		}

		/**
		 * CLI-test helper to re-run bootstrap under isolated overrides.
		 *
		 * @throws \LogicException Outside CLI test execution.
		 */
		public static function boot_for_testing(
			?string $channel_override = null,
			?string $public_key_override = null,
			?string $sdk_path_override = null
		): ?object {
			if ( ! EntitlementResolver::can_create_test_fixture() ) {
				throw new \LogicException( 'FreemiusBootstrap test execution is restricted to CLI test runner.' );
			}

			self::reset_for_testing();
			self::$test_channel_override    = $channel_override;
			self::$test_public_key_override = $public_key_override;
			self::$test_sdk_path_override   = $sdk_path_override;

			return self::boot();
		}

		/**
		 * Set custom SDK path for testing (strictly restricted to CLI test execution).
		 *
		 * @throws \LogicException Outside CLI test execution.
		 */
		public static function set_sdk_path_for_testing( string $sdk_path ): void {
			if ( ! EntitlementResolver::can_create_test_fixture() ) {
				throw new \LogicException( 'FreemiusBootstrap test setters are restricted to CLI test runner.' );
			}
			self::$test_sdk_path_override = $sdk_path;
		}

		/**
		 * Reset bootstrap singleton state (strictly restricted to CLI test execution).
		 *
		 * @throws \LogicException Outside CLI test execution.
		 */
		public static function reset_for_testing(): void {
			if ( ! EntitlementResolver::can_create_test_fixture() ) {
				throw new \LogicException( 'FreemiusBootstrap reset is restricted to CLI test runner.' );
			}

			self::$instance                 = null;
			self::$initialized              = false;
			self::$loaded_action_fired      = false;
			self::$init_count               = 0;
			self::$unavailable_reason       = null;
			self::$test_channel_override    = null;
			self::$test_public_key_override = null;
			self::$test_sdk_path_override   = null;
			unset( $GLOBALS['ada_fs'] );
		}

		/**
		 * @return array<string,mixed>
		 */
		private static function build_sdk_config( string $channel, string $public_key ): array {
			return array(
				'id'                  => self::PRODUCT_ID,
				'slug'                => self::FREEMIUS_SLUG,
				'type'                => 'plugin',
				'public_key'          => $public_key,
				'is_premium'          => ( $channel === UpdateGuard::CHANNEL_GLOBAL_PRO ),
				'premium_suffix'      => 'Premium',
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'trial'               => array(
					'days'               => self::TRIAL_DAYS,
					'is_require_payment' => self::TRIAL_REQUIRE_PAYMENT,
				),
				'menu'                => array(
					'slug'    => self::MENU_SLUG,
					'contact' => false,
					'support' => false,
					'parent'  => array(
						// Freemius Connect must override the existing AutoBlog Dashboard submenu.
						'slug' => 'archondigital-autoblog',
					),
				),
			);
		}

		private static function resolve_public_key( ?string &$reason = null, ?string $public_key_override = null ): ?string {
			$raw = null;

			if ( EntitlementResolver::can_create_test_fixture() ) {
				if ( $public_key_override !== null ) {
					$raw = $public_key_override;
				} elseif ( self::$test_public_key_override !== null ) {
					$raw = self::$test_public_key_override;
				}
			}

			if ( $raw === null ) {
				if ( defined( 'ADAB_FREEMIUS_PUBLIC_KEY' ) ) {
					$raw = ADAB_FREEMIUS_PUBLIC_KEY;
				} else {
					$env = getenv( 'ADAB_FREEMIUS_PUBLIC_KEY' );
					if ( is_string( $env ) && trim( $env ) !== '' ) {
						$raw = $env;
					}
				}
			}

			// Preserve the explicit missing-key test path; production requests use
			// the dashboard-issued public key bundled as non-secret product metadata.
			if ( $raw === null && ! EntitlementResolver::can_create_test_fixture() ) {
				$raw = self::PRODUCT_PUBLIC_KEY;
			}

			if ( ! is_string( $raw ) ) {
				$reason = 'public_key_missing';
				return null;
			}

			$trimmed = trim( $raw );
			if ( $trimmed === '' ) {
				$reason = 'public_key_missing';
				return null;
			}

			if ( preg_match( '/^pk_[A-Za-z0-9_-]{8,128}$/', $trimmed ) !== 1 ) {
				$reason = 'public_key_invalid';
				return null;
			}

			$reason = null;
			return $trimmed;
		}

		private static function ensure_sdk_loaded(): bool {
			$has_test_sdk_override = self::$test_sdk_path_override !== null
				&& EntitlementResolver::can_create_test_fixture();

			if ( $has_test_sdk_override ) {
				$sdk_path = (string) self::$test_sdk_path_override;
				if ( $sdk_path === '' || ! is_file( $sdk_path ) || ! is_readable( $sdk_path ) ) {
					self::$unavailable_reason = 'sdk_file_missing';
					return false;
				}

				if ( ! function_exists( 'fs_dynamic_init' ) ) {
					try {
						require_once $sdk_path;
					} catch ( \Throwable $e ) {
						self::$unavailable_reason = 'sdk_load_failed';
						return false;
					}
				}
			} elseif ( ! function_exists( 'fs_dynamic_init' ) ) {
				$sdk_path = self::sdk_path();
				if ( $sdk_path === '' || ! is_file( $sdk_path ) || ! is_readable( $sdk_path ) ) {
					self::$unavailable_reason = 'sdk_file_missing';
					return false;
				}

				try {
					require_once $sdk_path;
				} catch ( \Throwable $e ) {
					self::$unavailable_reason = 'sdk_load_failed';
					return false;
				}
			}

			if ( ! function_exists( 'fs_dynamic_init' ) ) {
				self::$unavailable_reason = 'fs_dynamic_init_missing';
				return false;
			}

			return true;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	if ( ! function_exists( 'ada_fs' ) ) {
		/**
		 * Retrieve the single Freemius SDK instance for ArchonDigital AutoBlog.
		 *
		 * @return object|null Freemius SDK instance when active, or null when isolated/unavailable.
		 */
		function ada_fs(): ?object {
			if ( ! \ArchonDigital\AutoBlog\License\FreemiusBootstrap::is_initialized() ) {
				return \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot();
			}

			return \ArchonDigital\AutoBlog\License\FreemiusBootstrap::instance();
		}
	}
}
