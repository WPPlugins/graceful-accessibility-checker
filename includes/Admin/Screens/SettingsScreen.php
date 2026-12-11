<?php
/**
 * Settings screen (Settings API form, saved through options.php with graceac_manage).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin\Screens;

use GracefulAC\Admin\Notices;
use GracefulAC\Capabilities;
use GracefulAC\Integration\WidgetPlugin;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Graceful Accessibility Checker → Settings.
 */
final class SettingsScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'graceful-accessibility-checker' ) );
		}
		$s     = Settings::all();
		$types = Settings::public_post_types();
		$name  = Settings::OPTION;
		?>
		<div class="wrap graceac-admin">
			<h1><?php esc_html_e( 'Accessibility Checker settings', 'graceful-accessibility-checker' ); ?></h1>
			<?php settings_errors(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( Settings::GROUP ); ?>

				<h2><?php esc_html_e( 'General', 'graceful-accessibility-checker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'graceful-accessibility-checker' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Post types not to scan', 'graceful-accessibility-checker' ); ?></legend>
								<p class="description" id="graceac-types-desc"><?php esc_html_e( 'All public post types are scanned. Tick any you want to leave out.', 'graceful-accessibility-checker' ); ?></p>
								<?php foreach ( $types as $type_name => $type ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[excluded_post_types][]" value="<?php echo esc_attr( $type_name ); ?>" <?php checked( in_array( $type_name, (array) $s['excluded_post_types'], true ) ); ?>>
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: post type name. */
												__( 'Don’t scan %s', 'graceful-accessibility-checker' ),
												(string) $type->labels->name
											)
										);
										?>
									</label><br>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Pre-publish check', 'graceful-accessibility-checker' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[prepublish]" value="1" <?php checked( (bool) $s['prepublish'] ); ?>> <?php esc_html_e( 'Show an accessibility check before publishing in the block editor', 'graceful-accessibility-checker' ); ?></label>
							<p class="description"><?php esc_html_e( 'It never blocks publishing.', 'graceful-accessibility-checker' ); ?></p>
							<p>
								<label for="graceac-threshold"><?php esc_html_e( 'List issues of this severity or higher:', 'graceful-accessibility-checker' ); ?></label>
								<select id="graceac-threshold" name="<?php echo esc_attr( $name ); ?>[prepublish_threshold]">
									<option value="critical" <?php selected( $s['prepublish_threshold'], 'critical' ); ?>><?php esc_html_e( 'Critical', 'graceful-accessibility-checker' ); ?></option>
									<option value="serious" <?php selected( $s['prepublish_threshold'], 'serious' ); ?>><?php esc_html_e( 'Serious', 'graceful-accessibility-checker' ); ?></option>
									<option value="any" <?php selected( $s['prepublish_threshold'], 'any' ); ?>><?php esc_html_e( 'Any severity', 'graceful-accessibility-checker' ); ?></option>
								</select>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall', 'graceful-accessibility-checker' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[keep_data]" value="1" <?php checked( (bool) $s['keep_data'] ); ?>> <?php esc_html_e( 'Keep scan results and settings when the plugin is deleted', 'graceful-accessibility-checker' ); ?></label>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Scanning', 'graceful-accessibility-checker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Scan after saving', 'graceful-accessibility-checker' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Scan after saving', 'graceful-accessibility-checker' ); ?></legend>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[editor_profile]" value="fast" <?php checked( $s['editor_profile'], 'fast' ); ?>> <?php esc_html_e( 'Quick check of the most common issues (recommended)', 'graceful-accessibility-checker' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[editor_profile]" value="full" <?php checked( $s['editor_profile'], 'full' ); ?>> <?php esc_html_e( 'Full check every time', 'graceful-accessibility-checker' ); ?></label>
								<p class="description"><?php esc_html_e( '“Scan now” in the editor always runs the full check.', 'graceful-accessibility-checker' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="graceac-exclude"><?php esc_html_e( 'Leave out these elements', 'graceful-accessibility-checker' ); ?></label></th>
						<td>
							<textarea id="graceac-exclude" class="large-text code" rows="4" name="<?php echo esc_attr( $name ); ?>[exclude_selectors]" aria-describedby="graceac-exclude-desc"><?php echo esc_textarea( implode( "\n", (array) $s['exclude_selectors'] ) ); ?></textarea>
							<p class="description" id="graceac-exclude-desc"><?php esc_html_e( 'One CSS selector per line, for example a third-party chat widget (#chat-widget). Up to 20.', 'graceful-accessibility-checker' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<?php self::widget_card(); ?>
		</div>
		<?php
	}

	/**
	 * Companion plugin card (integration contract): dismissible, hidden when the widget is active.
	 *
	 * @return void
	 */
	private static function widget_card(): void {
		if ( WidgetPlugin::is_active() || ! Settings::show_upsells() || Notices::is_dismissed( 'widget_card' ) ) {
			return;
		}
		?>
		<aside class="graceac-card graceac-info" data-graceac-notice="widget_card" aria-labelledby="graceac-widget-card-title">
			<h2 id="graceac-widget-card-title"><?php esc_html_e( 'Visitor display preferences', 'graceful-accessibility-checker' ); ?></h2>
			<p><?php esc_html_e( 'Want to let visitors adjust text size and contrast? Graceful Accessibility Widget is a free, appearance-only toolbar. It doesn’t fix your site’s code; this checker helps with that.', 'graceful-accessibility-checker' ); ?></p>
			<p>
				<a href="https://wordpress.org/plugins/graceful-accessibility-widget/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Graceful Accessibility Widget on WordPress.org', 'graceful-accessibility-checker' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'graceful-accessibility-checker' ); ?></span></a>
				<button type="button" class="button-link graceac-dismiss" data-graceac-dismiss="widget_card"><?php esc_html_e( 'Dismiss', 'graceful-accessibility-checker' ); ?></button>
			</p>
		</aside>
		<?php
	}
}
