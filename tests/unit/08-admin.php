<?php
/**
 * FND-010/FND-011/FND-012: admin menu visible to authorized users,
 * unauthorized users denied, invalid nonce rejected (probe subprocess).
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\Dashboard;

$runner->suite( '08 Admin dashboard & nonce (FND-010..012)' );

// Menu registration (Admin hooks register in admin context; wire manually in CLI).
Admin::register();
do_action( 'admin_menu' );
$runner->assert(
	isset( $GLOBALS['admin_page_hooks'][ Admin::MENU_SLUG ] ),
	'admin menu registered for plugin slug'
);

// Assets load only on the plugin screen.
Admin::enqueue_assets( 'toplevel_page_' . Admin::MENU_SLUG );
$runner->assert( wp_style_is( 'adab-admin', 'enqueued' ), 'admin.css enqueued on plugin screen' );
$runner->assert( wp_script_is( 'adab-admin', 'enqueued' ), 'admin.js enqueued on plugin screen' );

wp_dequeue_style( 'adab-admin' );
wp_dequeue_script( 'adab-admin' );
wp_deregister_style( 'adab-admin' );
wp_deregister_script( 'adab-admin' );
Admin::enqueue_assets( 'dashboard' );
$runner->assert( ! wp_style_is( 'adab-admin', 'enqueued' ), 'assets NOT enqueued on unrelated screens' );

// FND-011: anonymous user is denied by Dashboard itself (defense in depth).
wp_set_current_user( 0 );
ob_start();
Dashboard::render();
$denied_html = ob_get_clean();
$runner->assert( strpos( $denied_html, 'do not have permission' ) !== false, 'dashboard denies anonymous user' );
$runner->assert( strpos( $denied_html, 'Plugin Foundation' ) === false, 'denied output leaks no dashboard content' );

// Authorized administrator sees the dashboard (FND-010 content).
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
if ( $admins ) {
	wp_set_current_user( $admins[0]->ID );
	ob_start();
	Dashboard::render();
	$html = ob_get_clean();
	$runner->assert( strpos( $html, 'ArchonDigital AutoBlog' ) !== false, 'dashboard shows plugin name' );
	$runner->assert( strpos( $html, '10 of 10 present' ) !== false, 'dashboard shows 10 of 10 tables' );
	$runner->assert( strpos( $html, 'Not configured' ) !== false, 'dashboard states providers not configured (Stage 2)' );
	$runner->assert(
		strpos( $html, 'Single-article WordPress draft generation is available' ) !== false
			&& strpos( $html, 'Bulk generation, web research, automated publishing, and scheduling remain deferred' ) !== false,
		'dashboard reflects Stage 3 single-draft generation and deferred Stage 4 features'
	);
	$runner->assert( strpos( $html, Admin::NONCE_ACTION ) !== false || strpos( $html, '_wpnonce' ) !== false, 'diagnostics form carries a nonce field' );

	// FND-012 (unit level): bad nonce fails verification, good nonce passes.
	$runner->assert( wp_verify_nonce( 'invalid-nonce-value', Admin::NONCE_ACTION ) === false, 'invalid nonce rejected by wp_verify_nonce()' );
	$good = wp_create_nonce( Admin::NONCE_ACTION );
	$runner->assert( (bool) wp_verify_nonce( $good, Admin::NONCE_ACTION ), 'valid nonce accepted by wp_verify_nonce() (returns int 1/2)' );
} else {
	$runner->assert( false, 'administrator user required for dashboard content checks' );
}

// FND-012 (handler level): probes run the real handler in subprocesses
// because check_admin_referer() dies on failure by design.
$php_bin = PHP_BINARY;
$run_php = dirname( __DIR__ ) . '/run.php';

$out_denied = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=cap-denied 2>&1' );
$runner->assert(
	strpos( $out_denied, 'WP_DIE_STATUS=403' ) !== false && strpos( $out_denied, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
	'diagnostics handler denies unauthorized user with HTTP 403 (subprocess probe)'
);

$out_invalid = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=nonce-invalid 2>&1' );
$runner->assert(
	strpos( $out_invalid, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
	'diagnostics handler dies on invalid nonce (subprocess probe)'
);

$out_valid = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=nonce-valid 2>&1' );
$runner->assert(
	strpos( $out_valid, 'Are you sure you want to do this' ) === false && strpos( $out_valid, 'HANDLER_RETURNED_WITHOUT_EXIT' ) === false,
	'diagnostics handler proceeds (redirect+exit) with valid nonce (subprocess probe)'
);

// Diagnostics notice scoping: requires manage_adab_settings AND AutoBlog screen.
$prev_get    = $_GET;
$prev_screen = $GLOBALS['current_screen'] ?? null;

$_GET['adab_diag'] = 'ok';
$_GET['page']      = Admin::MENU_SLUG;

wp_set_current_user( 0 );
$GLOBALS['current_screen'] = (object) array( 'id' => 'toplevel_page_' . Admin::MENU_SLUG );
ob_start();
Admin::show_diagnostics_notice();
$runner->assert_same( '', ob_get_clean(), 'diagnostics notice hidden from user without capability' );

if ( $admins ) {
	wp_set_current_user( $admins[0]->ID );
	$_GET['page']              = 'index.php';
	$GLOBALS['current_screen'] = (object) array( 'id' => 'dashboard' );
	ob_start();
	Admin::show_diagnostics_notice();
	$runner->assert_same( '', ob_get_clean(), 'diagnostics notice hidden on non-AutoBlog admin screen' );

	$_GET['page']              = Admin::MENU_SLUG;
	$GLOBALS['current_screen'] = (object) array( 'id' => 'toplevel_page_' . Admin::MENU_SLUG );
	ob_start();
	Admin::show_diagnostics_notice();
	$notice_html = ob_get_clean();
	$runner->assert( strpos( $notice_html, 'notice-success' ) !== false, 'diagnostics notice shown to authorized user on AutoBlog screen' );
}

$_GET                      = $prev_get;
$GLOBALS['current_screen'] = $prev_screen;

wp_set_current_user( 0 );
