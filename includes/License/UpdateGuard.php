<?php
/**
 * Channel Update Isolation Guard (Stage 8 Tahap 1).
 *
 * Prevents WordPress.org auto-updates (`api.wordpress.org` / `downloads.wordpress.org`)
 * from overwriting or downgrading a Pro channel installation (`global_pro`,
 * `indonesia_pro`, or a verified active `archondigital` license on `wp_org_free`).
 *
 * Security invariants:
 * - Uses the explicit build marker `ADAB_DISTRIBUTION_CHANNEL` (`wp_org_free`,
 *   `global_pro`, `indonesia_pro`) as authoritative channel identity so deleting or
 *   tampering local options cannot convert an isolated Pro build to wp.org updates.
 * - On `wp_org_free`, checks verified `EntitlementResolver` output rather than
 *   trusting an unverified/tampered raw `'provider' => 'archondigital'` option.
 * - Does NOT fabricate a custom updater server; strictly blocks cross-channel
 *   wordpress.org package replacement.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

defined( 'ABSPATH' ) || exit;

final class UpdateGuard {

	public const CHANNEL_WP_ORG_FREE   = 'wp_org_free';
	public const CHANNEL_GLOBAL_PRO    = 'global_pro';
	public const CHANNEL_INDONESIA_PRO = 'indonesia_pro';

	/** @var string[] */
	public const ALL_CHANNELS = array(
		self::CHANNEL_WP_ORG_FREE,
		self::CHANNEL_GLOBAL_PRO,
		self::CHANNEL_INDONESIA_PRO,
	);

	public static function register(): void {
		add_filter( 'site_transient_update_plugins', array( self::class, 'filter_update_transient' ) );
	}

	/**
	 * Return the raw normalized `ADAB_DISTRIBUTION_CHANNEL` string (empty string if undefined).
	 * Test channel overrides are ignored outside CLI test execution.
	 */
	public static function raw_distribution_channel( ?string $channel_override = null ): string {
		$raw = '';
		if ( $channel_override !== null && EntitlementResolver::can_create_test_fixture() ) {
			$raw = $channel_override;
		} elseif ( defined( 'ADAB_DISTRIBUTION_CHANNEL' ) ) {
			$raw = is_string( ADAB_DISTRIBUTION_CHANNEL ) ? ADAB_DISTRIBUTION_CHANNEL : '__non_string__';
		}

		return strtolower( trim( $raw ) );
	}

	/**
	 * Whether the active distribution channel marker is one of the allowed constants.
	 */
	public static function is_valid_distribution_channel( ?string $channel_override = null ): bool {
		return in_array( self::raw_distribution_channel( $channel_override ), self::ALL_CHANNELS, true );
	}

	/**
	 * Resolve validated distribution channel build marker, or empty string when invalid/missing.
	 * Invalid or malformed channels NEVER silently coerce into `wp_org_free`.
	 */
	public static function distribution_channel( ?string $channel_override = null ): string {
		$normalized = self::raw_distribution_channel( $channel_override );
		return in_array( $normalized, self::ALL_CHANNELS, true )
			? $normalized
			: '';
	}

	/**
	 * Filter `site_transient_update_plugins` to strip WordPress.org plugin update
	 * entries whenever this site runs an isolated Pro channel or verified ArchonDigital license.
	 *
	 * @param mixed                    $transient        Update plugins transient object.
	 * @param array<string,mixed>|null $license_state    Optional state fixture (CLI test context only).
	 * @param string|null              $plugin_file      Optional plugin file path override.
	 * @param string|null              $channel_override Optional build marker override (CLI test context only).
	 * @param int|null                 $now_utc          Optional clock (CLI test context only).
	 * @param LicenseSignatureVerifier|null $verifier    Optional signature verifier (CLI test context only).
	 * @param string|null              $site_url_override Optional site URL override (CLI test context only).
	 * @return mixed
	 */
	public static function filter_update_transient(
		$transient,
		?array $license_state = null,
		?string $plugin_file = null,
		?string $channel_override = null,
		?int $now_utc = null,
		?LicenseSignatureVerifier $verifier = null,
		?string $site_url_override = null
	) {
		if ( ! is_object( $transient ) || empty( $transient->response ) || ! is_array( $transient->response ) ) {
			return $transient;
		}

		if ( ! self::should_block_wp_org_updates( $license_state, $channel_override, $now_utc, $verifier, $site_url_override ) ) {
			return $transient;
		}

		$target_file = $plugin_file;
		if ( $target_file === null ) {
			$target_file = defined( 'ADAB_PLUGIN_FILE' ) ? (string) ADAB_PLUGIN_FILE : __FILE__;
		}

		$basename = function_exists( 'plugin_basename' )
			? plugin_basename( $target_file )
			: basename( dirname( $target_file ) ) . '/' . basename( $target_file );

		if ( ! isset( $transient->response[ $basename ] ) ) {
			return $transient;
		}

		$entry = $transient->response[ $basename ];
		if ( self::is_wp_org_update_entry( $entry ) ) {
			unset( $transient->response[ $basename ] );
		}

		return $transient;
	}

	/**
	 * Determine whether wordpress.org package replacement must be suppressed.
	 *
	 * @param array<string,mixed>|null $license_state
	 */
	public static function should_block_wp_org_updates(
		?array $license_state = null,
		?string $channel_override = null,
		?int $now_utc = null,
		?LicenseSignatureVerifier $verifier = null,
		?string $site_url_override = null
	): bool {
		if ( ! self::is_valid_distribution_channel( $channel_override ) ) {
			return true;
		}

		$channel = self::distribution_channel( $channel_override );
		if ( $channel === self::CHANNEL_INDONESIA_PRO || $channel === self::CHANNEL_GLOBAL_PRO ) {
			return true;
		}

		if ( $license_state !== null && EntitlementResolver::can_create_test_fixture() ) {
			$eval_now = $now_utc ?? time();
			$resolved = EntitlementResolver::for_testing( $license_state, $eval_now, $verifier, $site_url_override )->resolve();
		} else {
			$resolved = EntitlementResolver::from_repository()->resolve();
		}

		return ! empty( $resolved['is_premium'] )
			&& isset( $resolved['provider'] )
			&& $resolved['provider'] === LicenseStatus::PROVIDER_ARCHONDIGITAL;
	}

	/**
	 * @param mixed $entry
	 */
	private static function is_wp_org_update_entry( $entry ): bool {
		$urls = array();
		if ( is_object( $entry ) ) {
			if ( isset( $entry->package ) && is_string( $entry->package ) ) {
				$urls[] = $entry->package;
			}
			if ( isset( $entry->url ) && is_string( $entry->url ) ) {
				$urls[] = $entry->url;
			}
		} elseif ( is_array( $entry ) ) {
			if ( isset( $entry['package'] ) && is_string( $entry['package'] ) ) {
				$urls[] = $entry['package'];
			}
			if ( isset( $entry['url'] ) && is_string( $entry['url'] ) ) {
				$urls[] = $entry['url'];
			}
		}

		foreach ( $urls as $raw_url ) {
			$host = parse_url( $raw_url, PHP_URL_HOST );
			if ( ! is_string( $host ) || $host === '' ) {
				continue;
			}
			$host = strtolower( trim( $host ) );
			if ( $host === 'wordpress.org' || substr( $host, -14 ) === '.wordpress.org' ) {
				return true;
			}
		}

		return false;
	}
}
