<?php
/**
 * Content scan: a resumable queue that runs in this browser tab. No limits in code.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin\Screens;

use GracefulAC\Admin\Notices;
use GracefulAC\Capabilities;
use GracefulAC\Rest\AdminController;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Graceful Accessibility Checker → Content scan.
 */
final class ContentScanScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'graceful-accessibility-checker' ) );
		}
		$types = Settings::public_post_types();
		$scan  = Settings::scannable_post_types();
		$state = AdminController::state();
		?>
		<div class="wrap graceac-admin">
			<h1><?php esc_html_e( 'Content scan', 'graceful-accessibility-checker' ); ?></h1>
			<p><?php esc_html_e( 'Scan all published content, one page at a time, in this browser tab. Results appear in the editor and on the Overview screen.', 'graceful-accessibility-checker' ); ?></p>

			<?php if ( ! Notices::is_dismissed( 'content_scan_tip' ) ) : ?>
				<div class="graceac-card graceac-info" data-graceac-notice="content_scan_tip">
					<p><?php esc_html_e( 'Keep this tab open while the scan runs. You can pause and resume it, even after reloading the page.', 'graceful-accessibility-checker' ); ?></p>
					<p><button type="button" class="button-link graceac-dismiss" data-graceac-dismiss="content_scan_tip"><?php esc_html_e( 'Dismiss this tip', 'graceful-accessibility-checker' ); ?></button></p>
				</div>
			<?php endif; ?>

			<form class="graceac-card graceac-queue-form" data-graceac-queue>
				<fieldset>
					<legend><h2 class="graceac-legend"><?php esc_html_e( 'What to scan', 'graceful-accessibility-checker' ); ?></h2></legend>
					<?php foreach ( $types as $name => $type ) : ?>
						<?php
						if ( ! in_array( $name, $scan, true ) ) {
							continue;
						}
						$count = wp_count_posts( $name );
						$pub   = isset( $count->publish ) ? (int) $count->publish : 0;
						?>
						<p>
							<label>
								<input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $name ); ?>" checked>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: post type name, 2: number of published items. */
										__( '%1$s (%2$s published)', 'graceful-accessibility-checker' ),
										(string) $type->labels->name,
										number_format_i18n( $pub )
									)
								);
								?>
							</label>
						</p>
					<?php endforeach; ?>
					<p>
						<label for="graceac-days"><?php esc_html_e( 'Only content not scanned in the last', 'graceful-accessibility-checker' ); ?></label>
						<select id="graceac-days" name="days">
							<option value="0"><?php esc_html_e( 'Any time (scan everything)', 'graceful-accessibility-checker' ); ?></option>
							<option value="7"><?php esc_html_e( '7 days', 'graceful-accessibility-checker' ); ?></option>
							<option value="30"><?php esc_html_e( '30 days', 'graceful-accessibility-checker' ); ?></option>
							<option value="90"><?php esc_html_e( '90 days', 'graceful-accessibility-checker' ); ?></option>
						</select>
					</p>
				</fieldset>

				<p class="graceac-queue-actions">
					<button type="button" class="button button-primary" data-action="start"><?php esc_html_e( 'Scan all published content', 'graceful-accessibility-checker' ); ?></button>
					<button type="button" class="button" data-action="pause" hidden><?php esc_html_e( 'Pause', 'graceful-accessibility-checker' ); ?></button>
					<button type="button" class="button button-primary" data-action="resume" hidden><?php esc_html_e( 'Resume', 'graceful-accessibility-checker' ); ?></button>
					<button type="button" class="button" data-action="cancel" hidden><?php esc_html_e( 'Cancel', 'graceful-accessibility-checker' ); ?></button>
				</p>

				<div class="graceac-progress" hidden>
					<label for="graceac-progress-bar" class="graceac-progress__label"><?php esc_html_e( 'Progress', 'graceful-accessibility-checker' ); ?></label>
					<progress id="graceac-progress-bar" max="100" value="0"></progress>
				</div>
				<p class="graceac-status" role="status" aria-live="polite"></p>

				<div class="graceac-partial" hidden>
					<h2><?php esc_html_e( 'Pages that were only partly checked', 'graceful-accessibility-checker' ); ?></h2>
					<p><?php esc_html_e( 'Some checks didn’t finish in time on these pages, so they may have more issues. Open each page and choose Scan now in the Accessibility sidebar for a full check.', 'graceful-accessibility-checker' ); ?></p>
					<ul></ul>
					<nav class="graceac-pager" aria-label="<?php esc_attr_e( 'Pages of the partly checked list', 'graceful-accessibility-checker' ); ?>" hidden>
						<button type="button" class="button" data-page="prev"><?php esc_html_e( 'Previous page', 'graceful-accessibility-checker' ); ?></button>
						<span class="graceac-pager__label"></span>
						<button type="button" class="button" data-page="next"><?php esc_html_e( 'Next page', 'graceful-accessibility-checker' ); ?></button>
					</nav>
				</div>

				<div class="graceac-errors" hidden>
					<h2><?php esc_html_e( 'Pages that could not be scanned', 'graceful-accessibility-checker' ); ?></h2>
					<ul></ul>
					<nav class="graceac-pager" aria-label="<?php esc_attr_e( 'Pages of the list of pages that could not be scanned', 'graceful-accessibility-checker' ); ?>" hidden>
						<button type="button" class="button" data-page="prev"><?php esc_html_e( 'Previous page', 'graceful-accessibility-checker' ); ?></button>
						<span class="graceac-pager__label"></span>
						<button type="button" class="button" data-page="next"><?php esc_html_e( 'Next page', 'graceful-accessibility-checker' ); ?></button>
					</nav>
				</div>
			</form>
			<script type="application/json" id="graceac-queue-state"><?php echo wp_json_encode( $state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
		</div>
		<?php
	}
}
