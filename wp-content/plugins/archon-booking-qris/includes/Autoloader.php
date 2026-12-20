<?php
/**
 * Lightweight PSR-4 Autoloader for Archon Booking & Queue QRIS.
 *
 * @package ArchonDigital\BookingQris
 */

namespace ArchonDigital\BookingQris;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps the ArchonDigital\BookingQris\ namespace prefix to the includes/ directory.
 */
final class Autoloader {

	/**
	 * Root namespace prefix.
	 *
	 * @var string
	 */
	private const PREFIX = 'ArchonDigital\\BookingQris\\';

	/**
	 * Whether the autoloader has already been registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Register the PSR-4 autoloader callback with SPL.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		spl_autoload_register( array( __CLASS__, 'autoload' ) );
		self::$registered = true;
	}

	/**
	 * Attempt to load a class file matching the plugin namespace.
	 *
	 * @param string $class Fully-qualified class name.
	 * @return void
	 */
	public static function autoload( string $class ): void {
		$prefix_length = strlen( self::PREFIX );

		if ( strncmp( self::PREFIX, $class, $prefix_length ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class, $prefix_length );
		$relative_path  = str_replace( '\\', DIRECTORY_SEPARATOR, $relative_class ) . '.php';
		$file           = __DIR__ . DIRECTORY_SEPARATOR . $relative_path;

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
