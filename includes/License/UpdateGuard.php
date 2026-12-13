<?php
/**
 * Channel Update Isolation Guard (Stage 8B).
 *
 * Prevents WordPress.org auto-updates (`api.wordpress.org` / `downloads.wordpress.org`)
 * from overwriting or downgrading a WooCommerce / Indonesia Pro distribution
 * installation (`provider === 'woocommerce'` or `ADAB_DISTRIBUTION_CHANNEL === 'indonesia_pro'`).
 *
 * Does NOT build an unapproved custom updater server; strictly blocks
 * cross-channel wordpress.org package replacement.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License;

defined( 'ABSPATH' ) || exit;

final class UpdateGuard {

	public static function register(): void {
		add_filter( 'site_transient_update_plugins', array( self::class, 'filter_update_transient' ) );
	}

	/**
	 * Filter `site_transient_update_plugins` to strip WordPress.org plugin update
	 * entries whenever this site is on the WooCommerce / Indonesia Pro channel.
	 *
	 * @param mixed                    $transient     Update plugins transient object.
	 * @param array<string,mixed>|null $license_state Optional explicit state for deterministic tests.
	 * @param string|null              $plugin_file   Optional plugin file path override.
	 * @return mixed
	 */
	public static function filter_update_transient(
		$transient,
		?array $license_state = null,
		?string $plugin_file = null
	) {
		if ( ! is_object( $transient ) || empty( $transient->response ) || ! is_array( $transient->response ) ) {
			return $transient;
		}

		if ( ! self::should_block_wp_org_updates( $license_state ) ) {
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
	 * @param array<string,mixed>|null $license_state
	 */
	public static function should_block_wp_org_updates( ?array $license_state = null ): bool {
		if ( defined( 'ADAB_DISTRIBUTION_CHANNEL' ) && strtolower( trim( (string) ADAB_DISTRIBUTION_CHANNEL ) ) === 'indonesia_pro' ) {
			return true;
		}

		$state = $license_state ?? ( new LicenseRepository() )->get();
		$provider = LicenseStatus::migrate_legacy_provider(
			isset( $state['provider'] ) && is_string( $state['provider'] )
				? $state['provider']
				: LicenseStatus::PROVIDER_NONE
		);

		return $provider === LicenseStatus::PROVIDER_WOOCOMMERCE;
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
