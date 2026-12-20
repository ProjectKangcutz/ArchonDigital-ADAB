<?php
/**
 * Plugin Name:       Archon Booking & Queue QRIS
 * Plugin URI:        https://archondigital.web.id
 * Description:       Standalone appointment booking, queue management, and QRIS payment plugin for WordPress.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Archon Digital
 * Author URI:        https://archondigital.web.id
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       archon-booking-qris
 * Domain Path:       /languages
 *
 * @package ArchonDigital\BookingQris
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ABQ_VERSION' ) ) {
	define( 'ABQ_VERSION', '1.2.0' );
}

if ( ! defined( 'ABQ_PLUGIN_FILE' ) ) {
	define( 'ABQ_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'ABQ_PLUGIN_DIR' ) ) {
	define( 'ABQ_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'ABQ_PLUGIN_URL' ) ) {
	define( 'ABQ_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

require_once ABQ_PLUGIN_DIR . 'includes/Autoloader.php';

\ArchonDigital\BookingQris\Autoloader::register();

register_activation_hook(
	ABQ_PLUGIN_FILE,
	array( \ArchonDigital\BookingQris\Plugin::class, 'activate' )
);

register_deactivation_hook(
	ABQ_PLUGIN_FILE,
	array( \ArchonDigital\BookingQris\Plugin::class, 'deactivate' )
);

add_action(
	'plugins_loaded',
	array( \ArchonDigital\BookingQris\Plugin::class, 'init' )
);
