<?php
/**
 * Read API for stored issues.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Issues;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; results change on every scan so object caching is not useful.

/**
 * Prepared, paginated queries on {prefix}graceac_issues.
 */
final class IssueRepository {

	const STATUSES = array( 'open', 'ignored', 'resolved' );

	/**
	 * One issue by ID.
	 *
	 * @param int $id Issue ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}graceac_issues WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Issues for an object (open and ignored by default).
	 *
	 * @param string $object_type   Object type.
	 * @param int    $object_id     Object ID.
	 * @param bool   $with_resolved Include resolved issues.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_object( string $object_type, int $object_id, bool $with_resolved = false ): array {
		global $wpdb;
		if ( $with_resolved ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}graceac_issues WHERE object_type = %s AND object_id = %d ORDER BY id ASC",
					$object_type,
					$object_id
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}graceac_issues WHERE object_type = %s AND object_id = %d AND status IN ('open','ignored') ORDER BY id ASC",
					$object_type,
					$object_id
				),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Paginated query.
	 *
	 * @param array<string, mixed> $args rule_id, status, owner, object_type, object_id, per_page, page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$status      = in_array( $args['status'] ?? 'open', self::STATUSES, true ) ? (string) $args['status'] : 'open';
		$rule_id     = isset( $args['rule_id'] ) ? (string) $args['rule_id'] : '';
		$owner       = isset( $args['owner'] ) ? (string) $args['owner'] : '';
		$object_type = isset( $args['object_type'] ) ? (string) $args['object_type'] : '';
		$per_page    = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$page        = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset      = ( $page - 1 ) * $per_page;

		// Empty strings mean "any"; every value is a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}graceac_issues
				WHERE status = %s
				AND ( %s = '' OR rule_id = %s )
				AND ( %s = '' OR owner = %s )
				AND ( %s = '' OR object_type = %s )
				ORDER BY id DESC LIMIT %d OFFSET %d",
				$status,
				$rule_id,
				$rule_id,
				$owner,
				$owner,
				$object_type,
				$object_type,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Site-wide counts of open issues by impact, owner and result type.
	 *
	 * @return array{impact: array<string,int>, owner: array<string,int>, review: int, violations: int}
	 */
	public static function counts(): array {
		global $wpdb;
		$out  = array(
			'impact'     => array(
				'critical' => 0,
				'serious'  => 0,
				'moderate' => 0,
				'minor'    => 0,
			),
			'owner'      => array(
				'content' => 0,
				'builder' => 0,
				'theme'   => 0,
				'plugin'  => 0,
				'unknown' => 0,
			),
			'review'     => 0,
			'violations' => 0,
		);
		$rows = $wpdb->get_results( "SELECT result_type, impact, owner, COUNT(*) AS n FROM {$wpdb->prefix}graceac_issues WHERE status = 'open' GROUP BY result_type, impact, owner", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$n = (int) $row['n'];
			if ( 'review' === $row['result_type'] ) {
				$out['review'] += $n;
				continue;
			}
			$out['violations'] += $n;
			if ( isset( $out['impact'][ $row['impact'] ] ) ) {
				$out['impact'][ $row['impact'] ] += $n;
			}
			if ( isset( $out['owner'][ $row['owner'] ] ) ) {
				$out['owner'][ $row['owner'] ] += $n;
			}
		}
		return $out;
	}

	/**
	 * Top rules by open violation count.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array{rule_id:string, impact:string, n:int, objects:int}>
	 */
	public static function top_rules( int $limit = 10 ): array {
		global $wpdb;
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT rule_id, MAX(CASE impact WHEN 'critical' THEN 4 WHEN 'serious' THEN 3 WHEN 'moderate' THEN 2 ELSE 1 END) AS sev, COUNT(*) AS n, COUNT(DISTINCT object_type, object_id) AS objects
				FROM {$wpdb->prefix}graceac_issues WHERE status = 'open' AND result_type = 'violation'
				GROUP BY rule_id ORDER BY n DESC LIMIT %d",
				max( 1, min( 50, $limit ) )
			),
			ARRAY_A
		);
		$out    = array();
		$levels = array(
			4 => 'critical',
			3 => 'serious',
			2 => 'moderate',
			1 => 'minor',
		);
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'rule_id' => (string) $row['rule_id'],
				'impact'  => $levels[ (int) $row['sev'] ] ?? 'minor',
				'n'       => (int) $row['n'],
				'objects' => (int) $row['objects'],
			);
		}
		return $out;
	}

	/**
	 * Objects with the most open violations.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array{object_type:string, object_id:int, n:int}>
	 */
	public static function most_affected( int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_type, object_id, COUNT(*) AS n FROM {$wpdb->prefix}graceac_issues
				WHERE status = 'open' AND result_type = 'violation'
				GROUP BY object_type, object_id ORDER BY n DESC LIMIT %d",
				max( 1, min( 50, $limit ) )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'n'           => (int) $row['n'],
			);
		}
		return $out;
	}

	/**
	 * Shape an issue row for the REST API and UI. Snippets stay plain text.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	public static function to_api( array $row ): array {
		$data = isset( $row['data'] ) && is_string( $row['data'] ) ? json_decode( $row['data'], true ) : null;
		return array(
			'id'           => (int) $row['id'],
			'object_type'  => (string) $row['object_type'],
			'object_id'    => (int) $row['object_id'],
			'rule_id'      => (string) $row['rule_id'],
			'result_type'  => (string) $row['result_type'],
			'impact'       => (string) $row['impact'],
			'wcag'         => '' === (string) $row['wcag'] ? array() : explode( ',', (string) $row['wcag'] ),
			'owner'        => (string) $row['owner'],
			'owner_detail' => (string) $row['owner_detail'],
			'block_index'  => isset( $row['block_index'] ) ? (int) $row['block_index'] : -1,
			'fingerprint'  => (string) $row['fingerprint'],
			'selector'     => (string) $row['selector'],
			'snippet'      => (string) $row['snippet'],
			'summary'      => (string) $row['summary'],
			'data'         => is_array( $data ) ? $data : null,
			'status'       => (string) $row['status'],
			'updated_at'   => (string) $row['updated_at'],
		);
	}
}
