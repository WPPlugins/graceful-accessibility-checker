<?php
/**
 * "Accessibility" score column (sortable) and a "Scan" row action on post list screens.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin;

use GracefulAC\Assets;
use GracefulAC\Capabilities;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the stored score (post meta _graceac_score) or "Not scanned", and lets the user scan a published
 * item from the list. The scan runs in this browser tab like every other scan (same proof and seal checks).
 */
final class ListColumns {

	const COLUMN = 'graceac_score';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'current_screen', array( __CLASS__, 'setup' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'sort' ) );
	}

	/**
	 * Attach column hooks on list screens of scannable post types.
	 *
	 * @param \WP_Screen $screen Screen.
	 * @return void
	 */
	public static function setup( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base || ! current_user_can( Capabilities::VIEW ) ) {
			return;
		}
		$type = (string) $screen->post_type;
		if ( ! in_array( $type, Settings::scannable_post_types(), true ) ) {
			return;
		}
		add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'cell' ), 10, 2 );
		add_filter( "manage_{$screen->id}_sortable_columns", array( __CLASS__, 'sortable' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Scripts for the Scan row action.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		Assets::runner();
		Assets::script( 'graceac-admin', 'admin' );
		Assets::style( 'graceac-admin', 'admin' );
		wp_enqueue_script( 'graceac-admin' );
		wp_enqueue_style( 'graceac-admin' );
	}

	/**
	 * Add "Scan" to a published item's row actions, for users who can see its results.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Post.
	 * @return array<string, string>
	 */
	public static function row_actions( $actions, $post ): array {
		$actions = (array) $actions;
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, Settings::scannable_post_types(), true ) || ! Capabilities::can_view_post( (int) $post->ID ) ) {
			return $actions;
		}
		$actions['graceac_scan'] = sprintf(
			'<button type="button" class="button-link graceac-row-scan" data-graceac-scan-row="%1$d" aria-label="%2$s">%3$s</button>',
			(int) $post->ID,
			esc_attr(
				sprintf(
					/* translators: %s: post title. */
					__( 'Scan “%s” for accessibility issues', 'graceful-accessibility-checker' ),
					wp_strip_all_tags( get_the_title( $post ) )
				)
			),
			esc_html__( 'Scan', 'graceful-accessibility-checker' )
		);
		return $actions;
	}

	/**
	 * Add the column.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ): array {
		$columns                 = (array) $columns;
		$columns[ self::COLUMN ] = __( 'Accessibility', 'graceful-accessibility-checker' );
		return $columns;
	}

	/**
	 * Print a cell.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public static function cell( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		if ( ! Capabilities::can_view_post( (int) $post_id ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}
		$score = get_post_meta( (int) $post_id, '_graceac_score', true );
		echo '<span class="graceac-score" data-graceac-score="' . (int) $post_id . '">';
		if ( '' === $score ) {
			echo esc_html__( 'Not scanned', 'graceful-accessibility-checker' );
		} else {
			echo esc_html(
				sprintf(
					/* translators: %d: accessibility score from 0 to 100. */
					__( '%d / 100', 'graceful-accessibility-checker' ),
					(int) $score
				)
			);
		}
		echo '</span><span class="graceac-row-note" data-graceac-row-note="' . (int) $post_id . '"></span>';
	}

	/**
	 * Make it sortable.
	 *
	 * @param array<string, string> $columns Sortable columns.
	 * @return array<string, string>
	 */
	public static function sortable( $columns ): array {
		$columns                 = (array) $columns;
		$columns[ self::COLUMN ] = self::COLUMN;
		return $columns;
	}

	/**
	 * Sort by score; unscanned posts are kept (listed first when ascending).
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public static function sort( $query ): void {
		if ( ! is_admin() || ! $query instanceof \WP_Query || ! $query->is_main_query() || self::COLUMN !== $query->get( 'orderby' ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin list sorting chosen by the user.
		$query->set(
			'meta_query',
			array(
				'relation'      => 'OR',
				'graceac_score' => array(
					'key'  => '_graceac_score',
					'type' => 'NUMERIC',
				),
				array(
					'key'     => '_graceac_score',
					'compare' => 'NOT EXISTS',
				),
			)
		);
		$query->set( 'orderby', 'graceac_score' );
	}
}
