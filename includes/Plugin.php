<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * @package GracefulAC
 */

namespace GracefulAC;

use GracefulAC\Admin\ListColumns;
use GracefulAC\Admin\Menu;
use GracefulAC\Admin\Notices;
use GracefulAC\Editor\BlockEditor;
use GracefulAC\Install\Installer;
use GracefulAC\Privacy\PrivacyPolicy;
use GracefulAC\Rest\Routes;
use GracefulAC\Scan\ResultStore;
use GracefulAC\Scan\ScanMode;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every service. Fires graceac_loaded when done.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Boot on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}
		self::$instance = new self();
		self::$instance->register();

		/**
		 * Fires after the free plugin has registered its services.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'graceac_loaded', self::$instance );
	}

	/**
	 * The plugin instance, if booted.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Hook everything up. Logged-out front-end requests only get cheap add_action calls.
	 *
	 * @return void
	 */
	private function register(): void {
		// Front end: scan mode exits immediately without a scan token in the URL.
		ScanMode::register();

		// Data housekeeping and privacy (hooks only; no queries until they fire).
		Installer::register();
		PrivacyPolicy::register();
		ResultStore::register();

		add_action( 'rest_api_init', array( Routes::class, 'register' ) );

		if ( is_admin() ) {
			Settings::register();
			Menu::register();
			Notices::register();
			ListColumns::register();
			BlockEditor::register();
		}
	}
}
