<?php
/**
 * Plugin Name:       Archon Medika Demo Importer
 * Plugin URI:        https://archondigital.web.id/
 * Description:       Importer konten demo idempoten khusus subsite Archon Medika di WordPress Multisite (26 produk WooCommerce simulasi, 15 artikel kesehatan, 11 halaman, menu, media WebP, dan pengaturan Customizer).
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Archon Digital
 * Author URI:        https://archondigital.web.id/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       archon-medika-demo-importer
 * Network:           false
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AMDI_VERSION', '1.0.0' );
define( 'AMDI_FILE', __FILE__ );
define( 'AMDI_DIR', plugin_dir_path( __FILE__ ) );
define( 'AMDI_URL', plugin_dir_url( __FILE__ ) );
define( 'AMDI_META_KEY', '_archon_demo_content_id' );
define( 'AMDI_REPORT_OPTION', 'amdi_last_import_report' );

require_once AMDI_DIR . 'includes/class-amdi-guards.php';
require_once AMDI_DIR . 'includes/class-amdi-media.php';
require_once AMDI_DIR . 'includes/class-amdi-importer.php';
require_once AMDI_DIR . 'includes/class-amdi-admin.php';

/**
 * Initialize admin interface inside subsite dashboard only (never Network Admin or frontend).
 */
function amdi_bootstrap() {
	if ( is_admin() && ! is_network_admin() ) {
		AMDI_Admin::init();
	}
}
add_action( 'plugins_loaded', 'amdi_bootstrap' );
