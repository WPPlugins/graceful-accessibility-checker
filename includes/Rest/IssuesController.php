<?php
/**
 * Issues for an object, ignores and undo.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rest;

use GracefulAC\Capabilities;
use GracefulAC\Issues\IgnoreRepository;
use GracefulAC\Issues\IssueRepository;
use GracefulAC\Rules\RuleCatalogue;
use GracefulAC\Scan\Builder;
use GracefulAC\Scan\ResultStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.

/**
 * GET /objects/{type}/{id}/issues, POST /issues/{id}/ignore, DELETE /ignores/{id}.
 */
final class IssuesController {

	/**
	 * Permission: view plus object scope.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_view( \WP_REST_Request $request ) {
		$ok = Capabilities::can_view_object( (string) $request->get_param( 'object_type' ), (int) $request->get_param( 'object_id' ) );
		return $ok ? true : Routes::forbidden();
	}

	/**
	 * Issues, ignores, score and last scan for an object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function for_object( \WP_REST_Request $request ) {
		return rest_ensure_response(
			self::payload(
				(string) $request->get_param( 'object_type' ),
				(int) $request->get_param( 'object_id' ),
				(string) $request->get_param( 'context' )
			)
		);
	}

	/**
	 * Build the object payload.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $context     Display context.
	 * @return array<string, mixed>
	 */
	public static function payload( string $object_type, int $object_id, string $context ): array {
		global $wpdb;
		$issues = array_map( array( IssueRepository::class, 'to_api' ), IssueRepository::for_object( $object_type, $object_id ) );
		$scan   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, scan_type, status, axe_version, score, counts, created_at FROM {$wpdb->prefix}graceac_scans WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1",
				$object_type,
				$object_id
			),
			ARRAY_A
		);

		$ignored_owners = array();
		foreach ( $issues as $issue ) {
			if ( 'ignored' === $issue['status'] ) {
				$ignored_owners[ $issue['rule_id'] ][ $issue['owner'] ] = true;
			}
		}

		$can_manage = current_user_can( Capabilities::MANAGE );
		$ignores    = array();
		foreach ( IgnoreRepository::for_object( $object_type, $object_id ) as $ig ) {
			if ( 'global_rule' === $ig['scope'] ) {
				$owners = $ignored_owners[ $ig['rule_id'] ] ?? array();
				if ( ! $owners || ( '' !== $ig['owner_filter'] && ! isset( $owners[ $ig['owner_filter'] ] ) ) ) {
					continue;
				}
				if ( ! $can_manage ) {
					$ignores[] = array(
						'id'           => (int) $ig['id'],
						'scope'        => $ig['scope'],
						'reason'       => $ig['reason'],
						'rule_id'      => $ig['rule_id'],
						'owner_filter' => $ig['owner_filter'],
					);
					continue;
				}
			}
			$ignores[] = IgnoreRepository::to_api( $ig );
		}

		$rule_ids = array_map(
			static function ( $i ) {
				return $i['rule_id'];
			},
			$issues
		);
		$builder  = 'post' === $object_type ? Builder::detect( $object_id ) : '';

		return array(
			'object_type' => $object_type,
			'object_id'   => $object_id,
			'builder'     => $builder,
			'score'       => is_array( $scan ) && null !== $scan['score'] ? (int) $scan['score'] : null,
			'last_scan'   => is_array( $scan ) ? array(
				'id'          => (int) $scan['id'],
				'scan_type'   => (string) $scan['scan_type'],
				'partial'     => 'partial' === $scan['status'],
				'axe_version' => (string) $scan['axe_version'],
				'created_at'  => str_replace( ' ', 'T', (string) $scan['created_at'] ) . 'Z',
				'counts'      => json_decode( (string) $scan['counts'], true ),
			) : null,
			'issues'      => $issues,
			'ignores'     => $ignores,
			'rules'       => RuleCatalogue::many( $rule_ids, $context, $builder ),
			'can'         => array(
				'ignore' => Capabilities::can_ignore_on( $object_type, $object_id ),
				'manage' => current_user_can( Capabilities::MANAGE ),
			),
		);
	}

	/**
	 * Permission for creating an ignore (global scope needs manage).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_ignore( \WP_REST_Request $request ) {
		$issue = IssueRepository::get( (int) $request->get_param( 'id' ) );
		if ( null === $issue || ! Capabilities::can_ignore_on( (string) $issue['object_type'], (int) $issue['object_id'] ) ) {
			return Routes::forbidden();
		}
		if ( 'global_rule' === $request->get_param( 'scope' ) && ! current_user_can( Capabilities::MANAGE ) ) {
			return Routes::forbidden();
		}
		return true;
	}

	/**
	 * Create an ignore and re-apply ignores.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function ignore( \WP_REST_Request $request ) {
		$issue = IssueRepository::get( (int) $request->get_param( 'id' ) );
		if ( null === $issue ) {
			return Routes::forbidden();
		}
		$scope   = (string) $request->get_param( 'scope' );
		$comment = sanitize_textarea_field( (string) $request->get_param( 'comment' ) );
		$owner   = ( 'global_rule' === $scope && $request->get_param( 'owner_only' ) ) ? (string) $issue['owner'] : '';
		$id      = IgnoreRepository::create( $issue, $scope, (string) $request->get_param( 'reason' ), $comment, $owner, get_current_user_id() );
		if ( 0 === $id ) {
			return new \WP_Error( 'graceac_ignore_failed', __( 'The ignore could not be saved.', 'graceful-accessibility-checker' ), array( 'status' => 400 ) );
		}
		self::reapply( $scope, (string) $issue['rule_id'], (string) $issue['object_type'], (int) $issue['object_id'] );

		$out              = self::payload( (string) $issue['object_type'], (int) $issue['object_id'], (string) $request->get_param( 'context' ) );
		$out['ignore_id'] = $id;
		return rest_ensure_response( $out );
	}

	/**
	 * Permission for deleting an ignore.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_unignore( \WP_REST_Request $request ) {
		$ignore = IgnoreRepository::get( (int) $request->get_param( 'id' ) );
		if ( null === $ignore ) {
			return Routes::forbidden();
		}
		if ( 'global_rule' === $ignore['scope'] ) {
			return current_user_can( Capabilities::MANAGE ) ? true : Routes::forbidden();
		}
		return Capabilities::can_ignore_on( (string) $ignore['object_type'], (int) $ignore['object_id'] ) ? true : Routes::forbidden();
	}

	/**
	 * Delete an ignore (Undo) and re-apply ignores.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function unignore( \WP_REST_Request $request ) {
		$ignore = IgnoreRepository::get( (int) $request->get_param( 'id' ) );
		if ( null === $ignore || ! IgnoreRepository::delete( (int) $ignore['id'] ) ) {
			return new \WP_Error( 'graceac_unignore_failed', __( 'The ignore could not be removed.', 'graceful-accessibility-checker' ), array( 'status' => 400 ) );
		}
		self::reapply( (string) $ignore['scope'], (string) $ignore['rule_id'], (string) $ignore['object_type'], (int) $ignore['object_id'] );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Re-apply ignores where a change can matter, and refresh scores.
	 *
	 * @param string $scope       Scope.
	 * @param string $rule_id     Rule.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return void
	 */
	private static function reapply( string $scope, string $rule_id, string $object_type, int $object_id ): void {
		$objects = 'global_rule' === $scope ? IgnoreRepository::objects_with_rule( $rule_id ) : array(
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
		);
		foreach ( $objects as $o ) {
			ResultStore::apply_ignores( $o['object_type'], $o['object_id'], get_current_user_id() );
			ResultStore::recompute( $o['object_type'], $o['object_id'] );
		}
	}
}
