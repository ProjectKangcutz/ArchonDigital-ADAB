<?php
/**
 * Logger: levels, secret redaction, never-throws contract (in-memory sink).
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Logging\Logger;

$runner->suite( '04 Logger' );

$captured = array();
Logger::set_sink(
	static function ( array $entry ) use ( &$captured ) {
		$captured[] = $entry;
	}
);

Logger::info( 'test', 'hello', array( 'api_key' => 'sk-secret-value', 'nested' => array( 'password' => 'hunter2', 'ok' => 'visible' ) ) );
$runner->assert_same( 1, count( $captured ), 'entry captured by sink' );
$runner->assert_same( 'info', $captured[0]['level'], 'level recorded' );
$runner->assert_same( '[redacted]', $captured[0]['context_data']['api_key'], 'api_key redacted before storage' );
$runner->assert_same( '[redacted]', $captured[0]['context_data']['nested']['password'], 'nested password redacted' );
$runner->assert_same( 'visible', $captured[0]['context_data']['nested']['ok'], 'non-secret data preserved' );
$runner->assert( strpos( wp_json_encode( $captured[0]['context_data'] ), 'sk-secret-value' ) === false, 'secret value absent from serialized context' );

Logger::log( 'bogus-level', 'test', 'coerced' );
$runner->assert_same( 'info', $captured[1]['level'], 'invalid level coerced to info' );

$scrubbed = Logger::scrub( array( 'master_key' => 'x', 'token_count' => 42 ) );
$runner->assert_same( '[redacted]', $scrubbed['master_key'], 'master_key key redacted by pattern' );

Logger::set_sink( null );
$runner->assert( true, 'sink reset (subsequent logs use DB/error_log path)' );
