<?php
/**
 * Script and style registration (admin and editor only; nothing on the front end).
 *
 * @package GracefulAC
 */

namespace GracefulAC;

defined( 'ABSPATH' ) || exit;

/**
 * Registers build/ assets with their generated dependency manifests.
 */
final class Assets {

	const TEXT_DOMAIN = 'graceful-accessibility-checker';

	/**
	 * Read a build manifest.
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: string[], version: string}
	 */
	private static function manifest( string $name ): array {
		$file = GRACEAC_DIR . 'build/' . $name . '.asset.php';
		$data = is_readable( $file ) ? include $file : array();
		return array(
			'dependencies' => isset( $data['dependencies'] ) ? (array) $data['dependencies'] : array(),
			'version'      => isset( $data['version'] ) ? (string) $data['version'] : GRACEAC_VERSION,
		);
	}

	/**
	 * Register a build script and its translations.
	 *
	 * @param string $handle Handle.
	 * @param string $name   Entry name.
	 * @return void
	 */
	public static function script( string $handle, string $name ): void {
		if ( wp_script_is( $handle, 'registered' ) ) {
			return;
		}
		$m = self::manifest( $name );
		wp_register_script( $handle, GRACEAC_URL . 'build/' . $name . '.js', $m['dependencies'], $m['version'], true );
		wp_set_script_translations( $handle, self::TEXT_DOMAIN );
	}

	/**
	 * Register the shared scan runner.
	 *
	 * @return void
	 */
	public static function runner(): void {
		self::script( 'graceac-runner', 'runner' );
		$scanner = self::manifest( 'scanner' );
		wp_add_inline_script(
			'graceac-runner',
			'window.graceacRunner = ' . wp_json_encode(
				array(
					'scannerUrl' => add_query_arg( 'ver', $scanner['version'], GRACEAC_URL . 'build/scanner.js' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Register a build stylesheet.
	 *
	 * @param string   $handle Handle.
	 * @param string   $name   File base name.
	 * @param string[] $deps   Dependencies.
	 * @return void
	 */
	public static function style( string $handle, string $name, array $deps = array() ): void {
		$file = GRACEAC_DIR . 'build/' . $name . '.css';
		$ver  = is_readable( $file ) ? (string) filemtime( $file ) : GRACEAC_VERSION;
		wp_register_style( $handle, GRACEAC_URL . 'build/' . $name . '.css', $deps, $ver );
	}
}
