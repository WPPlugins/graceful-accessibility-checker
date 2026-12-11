<?php
/**
 * Privacy policy text and anonymisation of authorship on user deletion.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Privacy;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.

/**
 * The plugin stores no visitor data. It stores which user ran a scan or created an ignore.
 */
final class PrivacyPolicy {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
		add_action( 'delete_user', array( __CLASS__, 'anonymise_current_site' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'anonymise_network' ) );
	}

	/**
	 * Suggested privacy policy text.
	 *
	 * @return void
	 */
	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'Graceful Accessibility Checker does not collect or store any information about visitors and sets no cookies. It does not connect to any external service.', 'graceful-accessibility-checker' ) . '</p>';
		$text .= '<p>' . esc_html__( 'When logged-in users scan content, the plugin stores the scan results (the page elements that have accessibility issues) in this site’s database, together with the user ID of the person who ran the scan or chose to ignore an issue, the date, and any comment they wrote. When a user is deleted, their user ID is removed from these records.', 'graceful-accessibility-checker' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Graceful Accessibility Checker', 'graceful-accessibility-checker' ), wp_kses_post( $text ) );
	}

	/**
	 * Anonymise a deleted user's records on the current site.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function anonymise_current_site( $user_id ): void {
		self::anonymise( (int) $user_id );
	}

	/**
	 * Network deletion: anonymise on every site that has our tables.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function anonymise_network( $user_id ): void {
		if ( ! is_multisite() ) {
			self::anonymise( (int) $user_id );
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			if ( get_option( 'graceac_db_version' ) ) {
				self::anonymise( (int) $user_id );
			}
			restore_current_blog();
		}
	}

	/**
	 * Replace the user ID with 0 in scans, ignores and issue events; remove the user's unfinished uploads.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function anonymise( int $user_id ): void {
		global $wpdb;
		if ( $user_id <= 0 || ! get_option( 'graceac_db_version' ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}graceac_scans SET user_id = 0 WHERE user_id = %d", $user_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}graceac_ignores SET user_id = 0 WHERE user_id = %d", $user_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}graceac_issue_events SET user_id = 0 WHERE user_id = %d", $user_id ) );
		// Unfinished uploads are not results; they are removed rather than kept without an owner.
		\GracefulAC\Scan\ScanParts::delete_for_user( $user_id );
	}
}
