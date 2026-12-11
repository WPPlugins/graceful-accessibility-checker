<?php
/**
 * Admin menu: Overview, Content scan, Settings.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin;

use GracefulAC\Admin\Screens\ContentScanScreen;
use GracefulAC\Admin\Screens\OverviewScreen;
use GracefulAC\Admin\Screens\SettingsScreen;
use GracefulAC\Assets;
use GracefulAC\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers our screens. Screens can be added by others through graceac_admin_screens.
 */
final class Menu {

	const SLUG = 'graceac';

	/**
	 * Hook suffixes of our screens.
	 *
	 * @var string[]
	 */
	private static $hooks = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GRACEAC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the menu.
	 *
	 * @return void
	 */
	public static function menu(): void {
		$hooks   = array();
		$hooks[] = (string) add_menu_page(
			__( 'Accessibility Checker', 'graceful-accessibility-checker' ),
			__( 'Accessibility Checker', 'graceful-accessibility-checker' ),
			Capabilities::MANAGE,
			self::SLUG,
			array( OverviewScreen::class, 'render' ),
			'dashicons-universal-access-alt',
			81
		);
		$hooks[] = (string) add_submenu_page( self::SLUG, __( 'Overview', 'graceful-accessibility-checker' ), __( 'Overview', 'graceful-accessibility-checker' ), Capabilities::MANAGE, self::SLUG, array( OverviewScreen::class, 'render' ) );
		$hooks[] = (string) add_submenu_page( self::SLUG, __( 'Content scan', 'graceful-accessibility-checker' ), __( 'Content scan', 'graceful-accessibility-checker' ), Capabilities::MANAGE, 'graceac-content-scan', array( ContentScanScreen::class, 'render' ) );
		$hooks[] = (string) add_submenu_page( self::SLUG, __( 'Accessibility Checker settings', 'graceful-accessibility-checker' ), __( 'Settings', 'graceful-accessibility-checker' ), Capabilities::MANAGE, 'graceac-settings', array( SettingsScreen::class, 'render' ) );

		self::$hooks = array_values( array_filter( $hooks ) );

		/**
		 * Fires after the free screens are registered, so add-ons can add theirs under the same menu.
		 *
		 * @param string $parent_slug Parent menu slug.
		 */
		do_action( 'graceac_admin_screens', self::SLUG );
	}

	/**
	 * Whether the current admin screen is one of ours.
	 *
	 * @return bool
	 */
	public static function is_our_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, self::$hooks, true );
	}

	/**
	 * Enqueue admin assets on our screens only.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ): void {
		if ( ! in_array( (string) $hook, self::$hooks, true ) && ! Notices::wants_assets() ) {
			return;
		}
		Assets::runner();
		Assets::script( 'graceac-admin', 'admin' );
		Assets::style( 'graceac-admin', 'admin' );
		wp_enqueue_script( 'graceac-admin' );
		wp_enqueue_style( 'graceac-admin' );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Capabilities::MANAGE ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=graceac-settings' ) ) . '">' . esc_html__( 'Settings', 'graceful-accessibility-checker' ) . '</a>' );
		}
		return $links;
	}
}
