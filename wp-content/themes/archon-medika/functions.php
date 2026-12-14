<?php
/**
 * Archon Medika functions and definitions
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARCHON_MEDIKA_VERSION', '1.0.0' );
define( 'ARCHON_MEDIKA_DIR', get_template_directory() );
define( 'ARCHON_MEDIKA_URI', get_template_directory_uri() );

require_once ARCHON_MEDIKA_DIR . '/inc/sanitization.php';
require_once ARCHON_MEDIKA_DIR . '/inc/setup.php';
require_once ARCHON_MEDIKA_DIR . '/inc/enqueue.php';
require_once ARCHON_MEDIKA_DIR . '/inc/customizer.php';
require_once ARCHON_MEDIKA_DIR . '/inc/template-functions.php';
require_once ARCHON_MEDIKA_DIR . '/inc/template-tags.php';
require_once ARCHON_MEDIKA_DIR . '/inc/integrations/woocommerce.php';
