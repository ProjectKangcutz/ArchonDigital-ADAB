<?php
/**
 * Plugin Name:       ArchonDigital AutoBlog
 * Plugin URI:        https://archondigital.web.id/
 * Description:       Foundation stage (Tahap 1): database, security, secret manager, feature flags, logging, and admin dashboard. Content generation features arrive in later stages.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Author:            ArchonDigital
 * Author URI:        https://archondigital.web.id/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       archondigital-autoblog
 * Domain Path:       /languages
 *
 * @package ArchonDigital\AutoBlog
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'ADAB_PLUGIN_FILE' ) ) {
	return;
}

define( 'ADAB_PLUGIN_FILE', __FILE__ );
define( 'ADAB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ADAB_VERSION', '0.1.0' );
define( 'ADAB_TEXT_DOMAIN', 'archondigital-autoblog' );
if ( ! defined( 'ADAB_WEBSITE_URL' ) ) {
	define( 'ADAB_WEBSITE_URL', 'https://archondigital.web.id/' );
}
if ( ! defined( 'ADAB_SUPPORT_URL' ) ) {
	define( 'ADAB_SUPPORT_URL', ADAB_WEBSITE_URL );
}
if ( ! defined( 'ADAB_DOCUMENTATION_URL' ) ) {
	define( 'ADAB_DOCUMENTATION_URL', ADAB_WEBSITE_URL );
}
if ( ! defined( 'ADAB_DISTRIBUTION_CHANNEL' ) ) {
	define( 'ADAB_DISTRIBUTION_CHANNEL', 'wp_org_free' );
}

if ( PHP_VERSION_ID < 80200 ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'ArchonDigital AutoBlog requires PHP 8.2 or newer. The plugin is inactive.', 'archondigital-autoblog' );
			echo '</p></div>';
		}
	);
	return;
}

global $wp_version;
if ( isset( $wp_version ) && version_compare( $wp_version, '6.8', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'ArchonDigital AutoBlog requires WordPress 6.8 or newer. The plugin is inactive.', 'archondigital-autoblog' );
			echo '</p></div>';
		}
	);
	return;
}

require_once ADAB_PLUGIN_DIR . 'includes/Autoloader.php';

\ArchonDigital\AutoBlog\Autoloader::register();

register_activation_hook( __FILE__, array( 'ArchonDigital\\AutoBlog\\Core\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ArchonDigital\\AutoBlog\\Core\\Plugin', 'deactivate' ) );

\ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot();
\ArchonDigital\AutoBlog\Core\Plugin::boot();
