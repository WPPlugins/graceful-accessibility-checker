<?php
/**
 * PSR-4 style autoloader for the GracefulAC namespace.
 *
 * @package GracefulAC
 */

namespace GracefulAC;

defined( 'ABSPATH' ) || exit;

/**
 * Maps GracefulAC\Foo\Bar to includes/Foo/Bar.php.
 */
final class Autoloader {

	/**
	 * Register the autoloader.
	 *
	 * @return void
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( string $class_name ): void {
		if ( 0 !== strpos( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( __NAMESPACE__ ) + 1 );
		if ( ! preg_match( '/^[A-Za-z0-9\\\\]+$/', $relative ) ) {
			return;
		}
		$file = GRACEAC_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
