<?php
/**
 * Plugin Name:       Graceful Accessibility Checker
 * Description:       Find and fix accessibility issues as you edit. Scans run in your browser with the bundled axe-core engine. No account and no external services.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Optima Themes
 * Author URI:        https://optimathemes.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       graceful-accessibility-checker
 *
 * @package GracefulAC
 */

defined( 'ABSPATH' ) || exit;

define( 'GRACEAC_VERSION', '1.0.0' );
define( 'GRACEAC_DB_VERSION', 2 );
define( 'GRACEAC_API_VERSION', 1 );
define( 'GRACEAC_FILE', __FILE__ );
define( 'GRACEAC_DIR', plugin_dir_path( __FILE__ ) );
define( 'GRACEAC_URL', plugin_dir_url( __FILE__ ) );

/**
 * Whether this WordPress and PHP meet the minimum requirements.
 *
 * @return bool
 */
function graceac_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, '7.4', '>=' ) && version_compare( (string) $wp_version, '6.5', '>=' );
}

if ( ! graceac_requirements_met() ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Graceful Accessibility Checker needs WordPress 6.5 or later and PHP 7.4 or later. It is not running.', 'graceful-accessibility-checker' ) . '</p></div>';
		}
	);
	return;
}

require_once GRACEAC_DIR . 'includes/Autoloader.php';
GracefulAC\Autoloader::register();

register_activation_hook( __FILE__, array( 'GracefulAC\\Install\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'GracefulAC\\Install\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'GracefulAC\\Plugin', 'boot' ) );
