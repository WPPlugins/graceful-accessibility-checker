<?php
/**
 * Ignores: element, rule on object, and global rule scopes.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Issues;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.

/**
 * CRUD and matching for {prefix}graceac_ignores.
 */
final class IgnoreRepository {

	const SCOPES  = array( 'element', 'rule_on_object', 'global_rule' );
	const REASONS = array( 'false_positive', 'not_applicable', 'decorative', 'will_fix_later', 'other' );
	const OWNERS  = array( 'content', 'builder', 'theme', 'plugin', 'unknown' );

	/**
	 * Create an ignore from an issue.
	 *
	 * @param array<string, mixed> $issue        Issue row.
	 * @param string               $scope        Scope.
	 * @param string               $reason       Reason.
	 * @param string               $comment      Comment (plain text).
	 * @param string               $owner_filter Owner restriction for global ignores ('' = any).
	 * @param int                  $user_id      User ID.
	 * @return int Ignore ID (0 on failure).
	 */
	public static function create( array $issue, string $scope, string $reason, string $comment, string $owner_filter, int $user_id ): int {
		global $wpdb;
		if ( ! in_array( $scope, self::SCOPES, true ) || ! in_array( $reason, self::REASONS, true ) ) {
			return 0;
		}
		if ( '' !== $owner_filter && ! in_array( $owner_filter, self::OWNERS, true ) ) {
			return 0;
		}
		$row = array(
			'scope'        => $scope,
			'rule_id'      => (string) $issue['rule_id'],
			'object_type'  => 'global_rule' === $scope ? '' : (string) $issue['object_type'],
			'object_id'    => 'global_rule' === $scope ? 0 : (int) $issue['object_id'],
			'fingerprint'  => 'element' === $scope ? (string) $issue['fingerprint'] : '',
			'owner_filter' => 'global_rule' === $scope ? $owner_filter : '',
			'reason'       => $reason,
			'comment'      => $comment,
			'user_id'      => $user_id,
			'created_at'   => current_time( 'mysql', true ),
		);
		$ok  = $wpdb->insert( $wpdb->prefix . 'graceac_ignores', $row, array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s' ) );
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		/**
		 * Fires after an ignore is created.
		 *
		 * @param int                  $id  Ignore ID.
		 * @param array<string, mixed> $row Ignore row.
		 */
		do_action( 'graceac_ignore_created', $id, $row );
		return $id;
	}

	/**
	 * One ignore.
	 *
	 * @param int $id Ignore ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}graceac_ignores WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Delete an ignore.
	 *
	 * @param int $id Ignore ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row ) {
			return false;
		}
		$ok = (bool) $wpdb->delete( $wpdb->prefix . 'graceac_ignores', array( 'id' => $id ), array( '%d' ) );
		if ( $ok ) {
			/**
			 * Fires after an ignore is deleted.
			 *
			 * @param int                  $id  Ignore ID.
			 * @param array<string, mixed> $row Ignore row.
			 */
			do_action( 'graceac_ignore_deleted', $id, $row );
		}
		return $ok;
	}

	/**
	 * Ignores that can apply to an object: its element and rule ignores plus every global ignore.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_object( string $object_type, int $object_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}graceac_ignores WHERE ( object_type = %s AND object_id = %d ) OR scope = 'global_rule' ORDER BY id ASC",
				$object_type,
				$object_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Distinct objects that have issues for a rule (used when a global ignore changes).
	 *
	 * @param string $rule_id Rule ID.
	 * @return array<int, array{object_type:string, object_id:int}>
	 */
	public static function objects_with_rule( string $rule_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT object_type, object_id FROM {$wpdb->prefix}graceac_issues WHERE rule_id = %s AND status IN ('open','ignored')",
				$rule_id
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
			);
		}
		return $out;
	}

	/**
	 * Does any ignore match this issue? Returns the first matching ignore ID or 0.
	 *
	 * @param array<string, mixed>             $issue   Issue row.
	 * @param array<int, array<string, mixed>> $ignores Candidate ignores.
	 * @return int
	 */
	public static function matches( array $issue, array $ignores ): int {
		foreach ( $ignores as $ig ) {
			if ( (string) $ig['rule_id'] !== (string) $issue['rule_id'] ) {
				continue;
			}
			switch ( $ig['scope'] ) {
				case 'element':
					if ( (string) $ig['object_type'] === (string) $issue['object_type'] && (int) $ig['object_id'] === (int) $issue['object_id'] && (string) $ig['fingerprint'] === (string) $issue['fingerprint'] ) {
						return (int) $ig['id'];
					}
					break;
				case 'rule_on_object':
					if ( (string) $ig['object_type'] === (string) $issue['object_type'] && (int) $ig['object_id'] === (int) $issue['object_id'] ) {
						return (int) $ig['id'];
					}
					break;
				case 'global_rule':
					if ( '' === (string) $ig['owner_filter'] || (string) $ig['owner_filter'] === (string) $issue['owner'] ) {
						return (int) $ig['id'];
					}
					break;
			}
		}
		return 0;
	}

	/**
	 * Re-key element ignores after a fuzzy match.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $old_fp      Old fingerprint.
	 * @param string $new_fp      New fingerprint.
	 * @return int|false Rows updated, or false on a database error.
	 */
	public static function rekey( string $object_type, int $object_id, string $old_fp, string $new_fp ) {
		global $wpdb;
		return $wpdb->update(
			$wpdb->prefix . 'graceac_ignores',
			array( 'fingerprint' => $new_fp ),
			array(
				'scope'       => 'element',
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'fingerprint' => $old_fp,
			),
			array( '%s' ),
			array( '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * Shape an ignore for the API. Names come from the user record; comments are plain text.
	 *
	 * @param array<string, mixed> $row Ignore row.
	 * @return array<string, mixed>
	 */
	public static function to_api( array $row ): array {
		$user = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : false;
		return array(
			'id'           => (int) $row['id'],
			'scope'        => (string) $row['scope'],
			'rule_id'      => (string) $row['rule_id'],
			'object_type'  => (string) $row['object_type'],
			'object_id'    => (int) $row['object_id'],
			'fingerprint'  => (string) $row['fingerprint'],
			'owner_filter' => (string) $row['owner_filter'],
			'reason'       => (string) $row['reason'],
			'comment'      => (string) $row['comment'],
			'user'         => $user ? (string) $user->display_name : '',
			'created_at'   => (string) $row['created_at'],
		);
	}
}
