<?php
/**
 * FND-015: every PHP file in the plugin passes `php -l`.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

$runner->suite( '10 PHP lint (FND-015)' );

$plugin_dir = dirname( __DIR__, 2 );
$it         = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_dir, FilesystemIterator::SKIP_DOTS )
);
$count = 0;
foreach ( $it as $file ) {
	if ( ! $file->isFile() || substr( $file->getFilename(), -4 ) !== '.php' ) {
		continue;
	}
	$count++;
	$out = array();
	$code = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file->getPathname() ) . ' 2>&1', $out, $code );
	$rel = str_replace( $plugin_dir . DIRECTORY_SEPARATOR, '', $file->getPathname() );
	$runner->assert( $code === 0, "php -l {$rel}" );
}
$runner->assert( $count >= 14, "linted at least 14 files (got {$count})" );
