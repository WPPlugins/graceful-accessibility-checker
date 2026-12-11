<?php
/**
 * Checker side of the integration contract (version 1) with Graceful Accessibility Widget.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Neither plugin requires or installs the other. The checker hooks the widget only when GRACEAW_VERSION is defined.
 */
final class WidgetPlugin {

	/**
	 * Whether the widget plugin is loaded.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return defined( 'GRACEAW_VERSION' );
	}

	/**
	 * In scan mode, the widget must print nothing, so scans see the site's real output.
	 *
	 * @return void
	 */
	public static function suppress_for_scan(): void {
		if ( self::is_active() ) {
			add_filter( 'graceaw_should_render', '__return_false', PHP_INT_MAX );
		}
	}
}
