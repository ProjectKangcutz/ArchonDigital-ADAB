<?php
/**
 * PSR-4 style autoloader for the ArchonDigital\AutoBlog namespace.
 *
 * Maps `ArchonDigital\AutoBlog\Foo\Bar` => `includes/Foo/Bar.php`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	private const PREFIX = 'ArchonDigital\\AutoBlog\\';

	public static function register(): void {
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	public static function autoload( string $class ): void {
		if ( strpos( $class, self::PREFIX ) !== 0 ) {
			return;
		}
		$relative = substr( $class, strlen( self::PREFIX ) );
		$base     = defined( 'ADAB_PLUGIN_DIR' ) ? ADAB_PLUGIN_DIR : dirname( __DIR__ ) . '/';
		$path     = $base . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
