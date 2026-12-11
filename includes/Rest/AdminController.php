<?php
/**
 * Overview, content scan queue and notice dismissal endpoints.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rest;

use GracefulAC\Admin\Notices;
use GracefulAC\Admin\OverviewData;
use GracefulAC\Capabilities;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET /overview, GET|POST|DELETE /queue, POST /notices/{id}/dismiss.
 */
final class AdminController {

	const QUEUE_META  = 'graceac_queue';
	const PER_PAGE    = 50;
	const MAX_MESSAGE = 200;

	/**
	 * Permission: manage.
	 *
	 * @return bool|\WP_Error
	 */
	public static function can_manage() {
		return current_user_can( Capabilities::MANAGE ) ? true : Routes::forbidden();
	}

	/**
	 * Permission: any logged-in user who can read (cookie nonce is checked by core).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_dismiss( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'read' ) || ! in_array( (string) $request->get_param( 'id' ), Notices::ids(), true ) ) {
			return Routes::forbidden();
		}
		return true;
	}

	/**
	 * Site overview.
	 *
	 * @return \WP_REST_Response
	 */
	public static function overview() {
		return rest_ensure_response( OverviewData::build() );
	}

	/**
	 * Dismiss a notice for the current user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function dismiss_notice( \WP_REST_Request $request ) {
		Notices::dismiss( (string) $request->get_param( 'id' ) );
		return rest_ensure_response( array( 'dismissed' => true ) );
	}

	/**
	 * The stored queue state for this user on this site. Every failed and partly checked page is kept (as
	 * IDs, like the pages still to scan), so the totals are true counts, not the length of a capped list.
	 *
	 * @return array<string, mixed>
	 */
	private static function raw(): array {
		$state = get_user_option( self::QUEUE_META );
		if ( ! is_array( $state ) ) {
			return array(
				'status'    => 'idle',
				'remaining' => array(),
				'total'     => 0,
				'done'      => 0,
				'errors'    => array(),
				'partial'   => array(),
			);
		}
		$errors = array();
		foreach ( (array) ( $state['errors'] ?? array() ) as $err ) {
			if ( is_array( $err ) && ! empty( $err['id'] ) ) {
				$errors[] = array(
					'id'      => (int) $err['id'],
					'message' => (string) ( $err['message'] ?? '' ),
				);
			}
		}
		$partial = array();
		foreach ( (array) ( $state['partial'] ?? array() ) as $item ) {
			$id = is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : (int) $item;
			if ( $id > 0 ) {
				$partial[] = $id;
			}
		}
		return array(
			'status'    => in_array( $state['status'] ?? '', array( 'running', 'paused', 'done' ), true ) ? (string) $state['status'] : 'paused',
			'remaining' => array_values( array_map( 'intval', (array) ( $state['remaining'] ?? array() ) ) ),
			'total'     => (int) ( $state['total'] ?? 0 ),
			'done'      => (int) ( $state['done'] ?? 0 ),
			'errors'    => $errors,
			'partial'   => $partial,
		);
	}

	/**
	 * Current queue state for this user on this site, as the screen shows it: true totals of failed and
	 * partly checked pages, and one page (PER_PAGE items, with titles) of each list.
	 *
	 * @param int                       $partial_page Page of the partly checked list (1-based).
	 * @param int                       $errors_page  Page of the failed list (1-based).
	 * @param array<string, mixed>|null $raw          Stored state (read when null).
	 * @return array<string, mixed>
	 */
	public static function state( int $partial_page = 1, int $errors_page = 1, ?array $raw = null ): array {
		$raw                   = null === $raw ? self::raw() : $raw;
		$partial               = (array) $raw['partial'];
		$errors                = (array) $raw['errors'];
		$partial_page          = self::clamp_page( $partial_page, count( $partial ) );
		$errors_page           = self::clamp_page( $errors_page, count( $errors ) );
		$view                  = $raw;
		$view['partial_count'] = count( $partial );
		$view['error_count']   = count( $errors );
		$view['partial_page']  = $partial_page;
		$view['errors_page']   = $errors_page;
		$view['per_page']      = self::PER_PAGE;
		$view['partial']       = array();
		foreach ( array_slice( $partial, ( $partial_page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $id ) {
			$view['partial'][] = array(
				'id'    => (int) $id,
				'title' => self::title( (int) $id ),
			);
		}
		$view['errors'] = array();
		foreach ( array_slice( $errors, ( $errors_page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $err ) {
			$view['errors'][] = array(
				'id'      => (int) $err['id'],
				'title'   => self::title( (int) $err['id'] ),
				'message' => (string) $err['message'],
			);
		}
		return $view;
	}

	/**
	 * Keep a requested page inside the list.
	 *
	 * @param int $page  Requested page.
	 * @param int $count Items in the list.
	 * @return int
	 */
	private static function clamp_page( int $page, int $count ): int {
		$pages = max( 1, (int) ceil( $count / self::PER_PAGE ) );
		return min( max( 1, $page ), $pages );
	}

	/**
	 * Plain-text title of a queued item.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private static function title( int $id ): string {
		return wp_strip_all_tags( get_the_title( $id ) );
	}

	/**
	 * Save the queue state.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private static function save_state( array $state ): void {
		update_user_option( get_current_user_id(), self::QUEUE_META, $state );
	}

	/**
	 * GET /queue.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function queue_get( \WP_REST_Request $request ) {
		return rest_ensure_response( self::state( (int) $request->get_param( 'partial_page' ), (int) $request->get_param( 'errors_page' ) ) );
	}

	/**
	 * POST /queue: start, progress, pause, resume.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function queue_update( \WP_REST_Request $request ) {
		$action = (string) $request->get_param( 'action' );
		$state  = self::raw();

		if ( 'start' === $action ) {
			$allowed = Settings::scannable_post_types();
			$types   = array_values( array_intersect( $allowed, array_map( 'sanitize_key', (array) $request->get_param( 'post_types' ) ) ) );
			if ( empty( $types ) ) {
				$types = $allowed;
			}
			$ids   = self::collect_ids( $types, (int) $request->get_param( 'days' ) );
			$state = array(
				'status'    => empty( $ids ) ? 'done' : 'running',
				'remaining' => $ids,
				'total'     => count( $ids ),
				'done'      => 0,
				'errors'    => array(),
				'partial'   => array(),
			);
		} elseif ( 'progress' === $action ) {
			$id  = (int) $request->get_param( 'id' );
			$pos = array_search( $id, $state['remaining'], true );
			if ( false === $pos ) {
				// Already counted. A tab that was reloaded mid-scan may have reported this page as failed while
				// it was unloading, and the reloaded tab then scanned it: a later success clears that failure
				// (the page is not counted twice). Anything else is a repeat and changes nothing.
				$failed = array_values( array_filter( $state['errors'], static fn( $err ) => (int) $err['id'] === $id ) );
				if ( $failed && $request->get_param( 'ok' ) ) {
					$state['errors'] = array_values( array_filter( $state['errors'], static fn( $err ) => (int) $err['id'] !== $id ) );
					if ( $request->get_param( 'partial' ) && ! in_array( $id, $state['partial'], true ) ) {
						$state['partial'][] = $id;
					}
					self::save_state( $state );
				}
				return rest_ensure_response( self::state( (int) $request->get_param( 'partial_page' ), (int) $request->get_param( 'errors_page' ), $state ) );
			}
			array_splice( $state['remaining'], (int) $pos, 1 );
			++$state['done'];
			if ( ! $request->get_param( 'ok' ) ) {
				$state['errors'][] = array(
					'id'      => $id,
					'message' => mb_substr( sanitize_text_field( (string) $request->get_param( 'message' ) ), 0, self::MAX_MESSAGE ),
				);
			}
			// A scan that ran out of time: the page is counted as scanned but listed as needing another scan.
			if ( $request->get_param( 'ok' ) && $request->get_param( 'partial' ) ) {
				$state['partial'][] = $id;
			}
			if ( empty( $state['remaining'] ) ) {
				$state['status'] = 'done';
			}
		} elseif ( 'pause' === $action && 'running' === $state['status'] ) {
			$state['status'] = 'paused';
		} elseif ( 'resume' === $action && 'paused' === $state['status'] ) {
			$state['status'] = 'running';
		}

		self::save_state( $state );
		return rest_ensure_response( self::state( (int) $request->get_param( 'partial_page' ), (int) $request->get_param( 'errors_page' ), $state ) );
	}

	/**
	 * DELETE /queue: cancel and clear.
	 *
	 * @return \WP_REST_Response
	 */
	public static function queue_delete() {
		delete_user_option( get_current_user_id(), self::QUEUE_META );
		return rest_ensure_response( self::state() );
	}

	/**
	 * Published content to scan. No limit in code.
	 *
	 * @param string[] $types Post types.
	 * @param int      $days  Only items not scanned in this many days (0 = all).
	 * @return int[]
	 */
	public static function collect_ids( array $types, int $days ): array {
		$args = array(
			'post_type'              => $types,
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			'posts_per_page'         => -1,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => false,
		);
		if ( $days > 0 ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-only, user-initiated queue build.
			$args['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'     => '_graceac_scanned_at',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_graceac_scanned_at',
					'value'   => time() - $days * DAY_IN_SECONDS,
					'compare' => '<',
					'type'    => 'NUMERIC',
				),
			);
		}
		$ids = get_posts( $args );
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( current_user_can( 'edit_post', $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}
}
