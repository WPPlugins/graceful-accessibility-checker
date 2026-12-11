<?php
/**
 * Page builder detection for a scanned post.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

defined( 'ABSPATH' ) || exit;

/**
 * Detects whether a post's content is managed by a page builder.
 */
final class Builder {

	/**
	 * Detect the builder for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string '', 'elementor', 'divi', 'bricks', 'beaver' or 'oxygen'.
	 */
	public static function detect( int $post_id ): string {
		$builder = '';
		if ( $post_id > 0 ) {
			if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
				$builder = 'elementor';
			} elseif ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
				$builder = 'divi';
			} elseif ( ! empty( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) ) {
				$builder = 'bricks';
			} elseif ( get_post_meta( $post_id, '_fl_builder_enabled', true ) ) {
				$builder = 'beaver';
			} elseif ( '' !== (string) get_post_meta( $post_id, 'ct_builder_shortcodes', true ) ) {
				$builder = 'oxygen';
			}
		}

		/**
		 * Filters the detected builder.
		 *
		 * @param string $builder Builder slug or ''.
		 * @param int    $post_id Post ID.
		 */
		$builder = (string) apply_filters( 'graceac_builder_detect', $builder, $post_id );
		return in_array( $builder, array( '', 'elementor', 'divi', 'bricks', 'beaver', 'oxygen' ), true ) ? $builder : sanitize_key( $builder );
	}
}
