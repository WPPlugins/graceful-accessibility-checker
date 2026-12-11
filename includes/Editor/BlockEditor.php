<?php
/**
 * Block editor sidebar and pre-publish panel.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Editor;

use GracefulAC\Assets;
use GracefulAC\Capabilities;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the sidebar only on post editor screens for scannable post types the user can edit.
 */
final class BlockEditor {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Enqueue editor assets.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ! in_array( $post->post_type, Settings::scannable_post_types(), true ) ) {
			return;
		}
		if ( ! Capabilities::can_view_post( (int) $post->ID ) ) {
			return;
		}

		Assets::runner();
		Assets::script( 'graceac-editor', 'editor' );
		Assets::style( 'graceac-editor', 'editor', array( 'wp-components' ) );

		$settings = Settings::all();
		wp_add_inline_script(
			'graceac-editor',
			'window.graceacEditor = ' . wp_json_encode(
				array(
					'postId'      => (int) $post->ID,
					'profile'     => 'full' === $settings['editor_profile'] ? 'full' : 'fast',
					'prepublish'  => (bool) $settings['prepublish'],
					'threshold'   => (string) $settings['prepublish_threshold'],
					'canIgnore'   => Capabilities::can_ignore_on( 'post', (int) $post->ID ),
					'canManage'   => current_user_can( Capabilities::MANAGE ),
					'overviewUrl' => current_user_can( Capabilities::MANAGE ) ? admin_url( 'admin.php?page=graceac#graceac-about' ) : '',
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( 'graceac-editor' );
		wp_enqueue_style( 'graceac-editor' );
	}
}
