<?php
/**
 * Uninstall routine for Archon Booking & Queue QRIS.
 *
 * Removes scheduled hooks and, when enabled via plugin options or filter,
 * drops custom database tables, options, and capabilities.
 *
 * @package ArchonDigital\BookingQris
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/Autoloader.php';

\ArchonDigital\BookingQris\Autoloader::register();

/**
 * Clean up plugin artifacts for a single WordPress site.
 *
 * @return void
 */
function abq_uninstall_single_site(): void {
	\ArchonDigital\BookingQris\Cron\ExpirationJob::unschedule();

	$delete_data = (bool) get_option(
		\ArchonDigital\BookingQris\Plugin::OPTION_DELETE_DATA_ON_UNINSTALL,
		false
	);

	/**
	 * Filter whether all custom tables, options, and capabilities should be purged on uninstall.
	 *
	 * @param bool $delete_data Current purge preference.
	 */
	$should_purge = (bool) apply_filters( 'abq_delete_data_on_uninstall', $delete_data );

	if ( ! $should_purge ) {
		return;
	}

	\ArchonDigital\BookingQris\Database\Schema::drop_tables();
	\ArchonDigital\BookingQris\Plugin::revoke_capabilities();

	delete_option( \ArchonDigital\BookingQris\Plugin::OPTION_DB_VERSION );
	delete_option( \ArchonDigital\BookingQris\Plugin::OPTION_DELETE_DATA_ON_UNINSTALL );
	delete_option( \ArchonDigital\BookingQris\Admin\SettingsPage::OPTION_KEY );
	delete_option( 'abq_monetization_settings' );
	delete_option( 'abq_monetization_slots' );
	delete_transient( 'abq_monetization_remote_feed' );
}

if ( is_multisite() ) {
	$abq_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $abq_site_ids as $abq_site_id ) {
		switch_to_blog( (int) $abq_site_id );
		abq_uninstall_single_site();
		restore_current_blog();
	}
} else {
	abq_uninstall_single_site();
}
