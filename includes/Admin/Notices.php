<?php
/**
 * One notice at a time, dismissible per user, on our screens (plus the one-off activation notice on Plugins).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin;

use GracefulAC\Capabilities;
use GracefulAC\Scan\SiteStats;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Activation notice and the honest review prompt. No promotions of other products here.
 */
final class Notices {

	const USER_OPTION = 'graceac_dismissed';
	const REVIEW_URL  = 'https://wordpress.org/support/plugin/graceful-accessibility-checker/reviews/#new-post';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
	}

	/**
	 * Known notice IDs.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array( 'activation', 'review', 'widget_card', 'content_scan_tip' );
	}

	/**
	 * Has the current user dismissed a notice?
	 *
	 * @param string $id Notice ID.
	 * @return bool
	 */
	public static function is_dismissed( string $id ): bool {
		$dismissed = get_user_option( self::USER_OPTION );
		return is_array( $dismissed ) && in_array( $id, $dismissed, true );
	}

	/**
	 * Dismiss for the current user.
	 *
	 * @param string $id Notice ID.
	 * @return void
	 */
	public static function dismiss( string $id ): void {
		if ( ! in_array( $id, self::ids(), true ) ) {
			return;
		}
		$dismissed   = get_user_option( self::USER_OPTION );
		$dismissed   = is_array( $dismissed ) ? $dismissed : array();
		$dismissed[] = $id;
		update_user_option( get_current_user_id(), self::USER_OPTION, array_values( array_unique( $dismissed ) ) );
	}

	/**
	 * Which notice (if any) should show on this screen.
	 *
	 * @return string '' when none.
	 */
	public static function current(): string {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return '';
		}
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours    = Menu::is_our_screen();
		$plugins = $screen && 'plugins' === $screen->id;

		if ( ( $ours || $plugins ) && get_option( 'graceac_activation_notice' ) && ! self::is_dismissed( 'activation' ) ) {
			return 'activation';
		}
		if ( $ours && self::review_due() && ! self::is_dismissed( 'review' ) ) {
			return 'review';
		}
		return '';
	}

	/**
	 * Whether the admin script is needed for a notice on a non-plugin screen.
	 *
	 * @return bool
	 */
	public static function wants_assets(): bool {
		return '' !== self::current();
	}

	/**
	 * Ask for a review only after a success moment: 10 fixed issues, or the site score up 15 points.
	 *
	 * @return bool
	 */
	public static function review_due(): bool {
		if ( ! Settings::show_upsells() ) {
			return false;
		}
		$stats = SiteStats::stats();
		if ( $stats['resolved_total'] >= 10 ) {
			return true;
		}
		return null !== $stats['first_score'] && null !== $stats['best_score'] && ( $stats['best_score'] - $stats['first_score'] ) >= 15;
	}

	/**
	 * Print the notice.
	 *
	 * @return void
	 */
	public static function render(): void {
		$id = self::current();
		if ( 'activation' === $id ) {
			$scan_url = admin_url( 'admin.php?page=' . Menu::SLUG . '#graceac-start' );
			echo '<div class="notice notice-info graceac-notice" data-graceac-notice="activation"><p>';
			echo esc_html__( 'Graceful Accessibility Checker is ready.', 'graceful-accessibility-checker' ) . ' ';
			echo '<a class="button button-primary" href="' . esc_url( $scan_url ) . '">' . esc_html__( 'Scan your homepage', 'graceful-accessibility-checker' ) . '</a> ';
			echo '<button type="button" class="button-link graceac-dismiss" data-graceac-dismiss="activation">' . esc_html__( 'Dismiss this notice', 'graceful-accessibility-checker' ) . '</button>';
			echo '</p></div>';
		} elseif ( 'review' === $id ) {
			echo '<div class="notice notice-success graceac-notice" data-graceac-notice="review"><p>';
			echo esc_html__( 'Nice work: your scans show real progress. If Graceful Accessibility Checker helped, would you leave a short review on WordPress.org?', 'graceful-accessibility-checker' ) . ' ';
			echo '<a class="button" href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'graceful-accessibility-checker' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'graceful-accessibility-checker' ) . '</span></a> ';
			echo '<button type="button" class="button-link graceac-dismiss" data-graceac-dismiss="review">' . esc_html__( 'Already did', 'graceful-accessibility-checker' ) . '</button> | ';
			echo '<button type="button" class="button-link graceac-dismiss" data-graceac-dismiss="review">' . esc_html__( 'Never ask', 'graceful-accessibility-checker' ) . '</button>';
			echo '</p></div>';
		}
	}
}
