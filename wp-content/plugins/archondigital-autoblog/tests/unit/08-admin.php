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
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Security\SecretManager;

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

Admin::enqueue_assets( 'autoblog_page_' . Admin::SEO_SLUG );
$runner->assert( wp_style_is( 'adab-admin', 'enqueued' ), 'admin.css enqueued on SEO Intelligence screen' );

// FND-011: anonymous user is denied by Dashboard itself (defense in depth).
wp_set_current_user( 0 );
ob_start();
Dashboard::render();
$denied_html = ob_get_clean();
$runner->assert( strpos( $denied_html, 'do not have permission' ) !== false, 'dashboard denies anonymous user' );
$runner->assert( strpos( $denied_html, 'Plugin Foundation' ) === false, 'denied output leaks no dashboard content' );

// Authorized administrator sees the dashboard (FND-010 content).
// Isolate provider_configs so local site configuration never masks unconfigured vs active states,
// and restore existing rows in finally (matching Suites 11 and 12).
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
if ( $admins ) {
	global $wpdb;
	$cfg_table     = Database::table_name( 'provider_configs' );
	$existing_cfgs = $wpdb->get_results(
		$wpdb->prepare( "SELECT * FROM {$cfg_table} WHERE name = %s", ProviderConfigRepository::DEFAULT_NAME ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		ARRAY_A
	);

	wp_set_current_user( $admins[0]->ID );
	try {
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$cfg_table} WHERE name = %s", ProviderConfigRepository::DEFAULT_NAME ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		ob_start();
		Dashboard::render();
		$html = ob_get_clean();
		$runner->assert( strpos( $html, 'ArchonDigital AutoBlog' ) !== false, 'dashboard shows plugin name' );
		$runner->assert( strpos( $html, 'https://archondigital.web.id/' ) !== false, 'dashboard links to official ArchonDigital website' );
		$runner->assert( strpos( $html, 'assets/icon-128x128.png' ) !== false, 'dashboard hero renders official 128x128 plugin icon' );
		$runner->assert_same( 'https://archondigital.web.id/', defined( 'ADAB_WEBSITE_URL' ) ? ADAB_WEBSITE_URL : '', 'ADAB_WEBSITE_URL matches official website' );
		$runner->assert_same( 'https://archondigital.web.id/', defined( 'ADAB_SUPPORT_URL' ) ? ADAB_SUPPORT_URL : '', 'ADAB_SUPPORT_URL defaults to official website' );
		$runner->assert_same( 'https://archondigital.web.id/', defined( 'ADAB_DOCUMENTATION_URL' ) ? ADAB_DOCUMENTATION_URL : '', 'ADAB_DOCUMENTATION_URL defaults to official website' );
		$runner->assert(
			file_exists( ADAB_PLUGIN_DIR . 'assets/icon-128x128.png' )
				&& file_exists( ADAB_PLUGIN_DIR . 'assets/icon-256x256.png' ),
			'official WordPress.org PNG icons exist in assets/'
		);
		$runner->assert( strpos( $html, '14 of 14 present' ) !== false, 'dashboard shows 14 of 14 tables' );
		$runner->assert( strpos( $html, 'Not configured' ) !== false, 'dashboard states providers not configured (Stage 2)' );
		$runner->assert( strpos( $html, 'Web Research (Stage 4)' ) !== false, 'dashboard renders Web Research (Stage 4) card' );
		$runner->assert( strpos( $html, 'Bulk Generation (Stage 5)' ) !== false, 'dashboard renders Bulk Generation (Stage 5) card' );
		$runner->assert( strpos( $html, 'Publishing &amp; Scheduling (Stage 6)' ) !== false, 'dashboard renders Publishing & Scheduling (Stage 6) card' );
		$runner->assert( strpos( $html, 'SEO Intelligence (Stage 7)' ) !== false, 'dashboard renders SEO Intelligence (Stage 7) card' );
		$runner->assert(
			strpos( $html, 'Stage 7 active:' ) !== false
				&& strpos( $html, 'deterministic SEO &amp; readability intelligence' ) !== false
				&& strpos( $html, 'Quality Gate Publishing &amp; Scheduling' ) !== false,
			'dashboard reflects Stage 7 active notice banner'
		);
		$runner->assert( strpos( $html, Admin::NONCE_ACTION ) !== false || strpos( $html, '_wpnonce' ) !== false, 'diagnostics form carries a nonce field' );

		// Regression: active provider selected without an encrypted API key still reports Not configured.
		$prov_repo = new ProviderConfigRepository();
		$prov_repo->set_active_provider( 'gemini' );
		ob_start();
		Dashboard::render();
		$html_no_key = ob_get_clean();
		$runner->assert( strpos( $html_no_key, 'Not configured' ) !== false, 'dashboard keeps Not configured when active provider has no API key' );
		$runner->assert( strpos( $html_no_key, 'has no API key stored yet' ) !== false, 'dashboard explains missing API key for active provider' );

		// Regression: configured active provider shows Active status alongside Stage 3 banner.
		$test_secrets = new SecretManager( base64_encode( random_bytes( 32 ) ) );
		$prov_repo->save_all(
			'gemini',
			array(
				'gemini' => array(
					'model'   => 'gemini-3.8-flash',
					'api_key' => 'AIzaTestDashboard_' . bin2hex( random_bytes( 4 ) ),
				),
			),
			$test_secrets
		);
		ob_start();
		Dashboard::render();
		$html_active = ob_get_clean();
		$runner->assert(
			strpos( $html_active, '>Active<' ) !== false
				&& strpos( $html_active, 'Gemini' ) !== false
				&& strpos( $html_active, 'gemini-3.8-flash' ) !== false,
			'dashboard shows Active provider and model once API key is configured'
		);
		$runner->assert(
			strpos( $html_active, 'Stage 7 active:' ) !== false,
			'dashboard keeps Stage 7 banner when provider is active'
		);
	} finally {
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$cfg_table} WHERE name = %s", ProviderConfigRepository::DEFAULT_NAME ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( is_array( $existing_cfgs ) ) {
			foreach ( $existing_cfgs as $row ) {
				unset( $row['id'] );
				$wpdb->insert( $cfg_table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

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
