<?php
/**
 * Test bootstrap: loads WordPress in CLI mode.
 *
 * Custom standalone runner (PHPUnit is not installed in this
 * environment). Run via: php tests/run.php
 *
 * @package ArchonDigital\AutoBlog
 */

if ( php_sapi_name() !== 'cli' ) {
	exit;
}

if ( ! defined( 'ADAB_RUNNING_TESTS' ) ) {
	define( 'ADAB_RUNNING_TESTS', true );
}

$_SERVER['HTTP_HOST']       = isset( $_SERVER['HTTP_HOST'] ) && $_SERVER['HTTP_HOST'] !== '' ? $_SERVER['HTTP_HOST'] : 'pluginautoblog.test';
$_SERVER['REQUEST_SCHEME']  = isset( $_SERVER['REQUEST_SCHEME'] ) ? $_SERVER['REQUEST_SCHEME'] : 'http';
$_SERVER['REQUEST_URI']     = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
$_SERVER['SCRIPT_NAME']     = isset( $_SERVER['SCRIPT_NAME'] ) ? $_SERVER['SCRIPT_NAME'] : '/tests/run.php';

$wp_load = dirname( __DIR__, 4 ) . '/wp-load.php';
if ( ! is_readable( $wp_load ) ) {
	fwrite( STDERR, "WordPress not found at {$wp_load}; integration suites cannot run.\n" );
	exit( 2 );
}

require_once $wp_load;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
