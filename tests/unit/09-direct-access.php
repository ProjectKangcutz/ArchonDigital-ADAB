<?php
/**
 * FND-013: every runtime PHP file blocks direct access (exits silently
 * when ABSPATH is undefined). Verified in subprocesses.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

$runner->suite( '09 Direct access (FND-013)' );

$plugin_dir = dirname( __DIR__, 2 );
$files      = array( $plugin_dir . '/archondigital-autoblog.php', $plugin_dir . '/uninstall.php' );
$it         = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_dir . '/includes', FilesystemIterator::SKIP_DOTS )
);
foreach ( $it as $file ) {
	if ( $file->isFile() && substr( $file->getFilename(), -4 ) === '.php' ) {
		$files[] = $file->getPathname();
	}
}
sort( $files );

foreach ( $files as $file ) {
	$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
	$rel = str_replace( $plugin_dir . DIRECTORY_SEPARATOR, '', $file );
	$runner->assert( $out === null || trim( (string) $out ) === '', "direct access blocked: {$rel}" );
}
