<?php
/**
 * Staging for scan results that arrive in more than one request.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the parts of one scan's findings until the final save joins them.
 *
 * Every part is bound to the user, the object, the scan token and the page proof of the scan that produced it, so
 * parts from another scan, user or page are never joined. A part sent twice (a retry) replaces itself. Nothing here
 * is a scan result until the final save succeeds.
 *
 * The final save writes a receipt row (part RECEIPT) inside the scan's own transaction. The unique key makes it the
 * single winner: a second final save for the same upload waits on that row and, once the first commits, returns
 * the first one's result instead of saving again. If the server stops before the commit, the receipt is rolled back
 * with everything else and a retry can finish; after the commit, a retry finds the receipt and gets the original
 * result. Rows are eligible for cleanup 24 hours after they were written; cleanup runs when a part is received and
 * in the weekly maintenance task.
 */
final class ScanParts {

	const EXPIRES = DAY_IN_SECONDS;
	// Part number of an upload's receipt; real parts are numbered below MAX_PARTS.
	const RECEIPT   = 4294967295;
	const MAX_PARTS = 100000;

	// Per user and site, across unfinished uploads. Receipts and saved findings are separate.
	const MAX_PENDING_BYTES = 64 * 1024 * 1024;
	const MAX_PENDING_ROWS  = 2048;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'graceac_scan_parts';
	}

	/**
	 * What binds a part to its scan: user, object, token and page proof.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $token       Scan token.
	 * @param string $proof       Page proof.
	 * @return string
	 */
	public static function binding( int $user_id, string $object_type, int $object_id, string $token, string $proof ): string {
		return hash( 'sha256', $user_id . '|' . $object_type . '|' . $object_id . '|' . $token . '|' . $proof );
	}

	/**
	 * Store (or replace, on a retry) one part.
	 *
	 * @param string            $upload  Upload ID.
	 * @param int               $index   Part number, from 0.
	 * @param string            $binding Binding hash.
	 * @param int               $user_id User ID.
	 * @param array<int, mixed> $nodes   Raw findings of this part.
	 * @return bool|\WP_Error True on success, false for a database or ownership error, WP_Error for a full staging area.
	 */
	public static function put( string $upload, int $index, string $binding, int $user_id, array $nodes ) {
		global $wpdb;
		self::purge_expired();
		$json = wp_json_encode( array_values( $nodes ) );
		if ( false === $json || $index < 0 || $index >= self::MAX_PARTS ) {
			return false;
		}
		// Serialize admission across tabs and uploads without changing the schema. MySQL releases this
		// connection-owned lock on disconnect. Use a database-specific name under MySQL's 64-byte limit.
		$lock = 'graceac:' . substr( hash( 'sha256', DB_NAME . '|' . self::table() . '|' . $user_id ), 0, 48 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging requires fresh counts under the same database lock.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return false;
		}
		try {
			$previous = $wpdb->get_row( $wpdb->prepare( "SELECT binding, OCTET_LENGTH(nodes) AS bytes FROM {$wpdb->prefix}graceac_scan_parts WHERE upload = %s AND part_index = %d", $upload, $index ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error || ( null !== $previous && ! hash_equals( (string) $previous['binding'], $binding ) ) ) {
				return false;
			}

			$usage = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS part_count, COALESCE(SUM(OCTET_LENGTH(nodes)), 0) AS bytes FROM {$wpdb->prefix}graceac_scan_parts WHERE user_id = %d AND part_index < %d", $user_id, self::MAX_PARTS ), ARRAY_A );
			if ( ! is_array( $usage ) ) {
				return false;
			}
			$bytes = (int) $usage['bytes'] - (int) ( $previous['bytes'] ?? 0 ) + strlen( $json );
			if ( $bytes > self::MAX_PENDING_BYTES || ( null === $previous && (int) $usage['part_count'] >= self::MAX_PENDING_ROWS ) ) {
				return new \WP_Error( 'graceac_staging_full', __( 'Your temporary scan storage is full. This scan was not saved and earlier results were kept. Finish any other scans and try again after temporary storage clears.', 'graceful-accessibility-checker' ), array( 'status' => 429 ) );
			}

			$data = array(
				'nodes'      => $json,
				'created_at' => current_time( 'mysql', true ),
			);
			$key  = array(
				'upload'     => $upload,
				'part_index' => $index,
				'binding'    => $binding,
				'user_id'    => $user_id,
			);
			if ( null === $previous ) {
				// INSERT cannot overwrite a different user's concurrent claim on the same part.
				return false !== $wpdb->insert( self::table(), $data + $key, array( '%s', '%s', '%s', '%d', '%s', '%d' ) );
			}
			return false !== $wpdb->update( self::table(), $data, $key, array( '%s', '%s' ), array( '%s', '%d', '%s', '%d' ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		// phpcs:enable
	}

	/**
	 * All findings of an upload, in part order, if exactly parts 0..$count-1 arrived for this binding.
	 *
	 * @param string $upload  Upload ID.
	 * @param string $binding Binding hash.
	 * @param int    $count   Number of parts the browser sent.
	 * @return array<int, mixed>|null Raw findings; null if a part is missing, extra or unreadable.
	 */
	public static function collect( string $upload, string $binding, int $count ): ?array {
		global $wpdb;
		if ( $count < 1 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table; read once.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT part_index, binding, nodes FROM {$wpdb->prefix}graceac_scan_parts WHERE upload = %s AND part_index < %d ORDER BY part_index ASC", $upload, self::MAX_PARTS ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) || count( $rows ) !== $count ) {
			return null;
		}
		$nodes = array();
		foreach ( $rows as $i => $row ) {
			if ( (int) $row['part_index'] !== $i || ! hash_equals( $binding, (string) $row['binding'] ) ) {
				return null;
			}
			$part = json_decode( (string) $row['nodes'], true );
			if ( ! is_array( $part ) ) {
				return null;
			}
			foreach ( $part as $node ) {
				$nodes[] = $node;
			}
		}
		return $nodes;
	}

	/**
	 * Remove an upload's parts (not its receipt), only those belonging to this binding.
	 *
	 * @param string $upload  Upload ID.
	 * @param string $binding Binding hash.
	 * @return void
	 */
	public static function discard( string $upload, string $binding ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_scan_parts WHERE upload = %s AND binding = %s AND part_index < %d", $upload, $binding, self::MAX_PARTS ) );
	}

	/**
	 * Claim the final save of an upload. Call inside the scan's transaction: the receipt row exists for others only
	 * once that transaction commits. A concurrent claim for the same upload waits for it.
	 *
	 * @param string $upload  Upload ID.
	 * @param string $binding Binding hash.
	 * @param int    $user_id User ID.
	 * @return bool Whether this request holds the claim (false: another final save already has it).
	 */
	public static function claim( string $upload, string $binding, int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table; INSERT IGNORE: the unique key decides the single winner.
		$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}graceac_scan_parts ( upload, part_index, binding, user_id, nodes, created_at ) VALUES ( %s, %d, %s, %d, %s, %s )", $upload, self::RECEIPT, $binding, $user_id, '{}', current_time( 'mysql', true ) ) );
		return 1 === $done && '' === (string) $wpdb->last_error;
	}

	/**
	 * Record the saved result on the claimed receipt (inside the same transaction, before it commits).
	 *
	 * @param string               $upload  Upload ID.
	 * @param string               $binding Binding hash.
	 * @param array<string, mixed> $result  The result returned to the browser.
	 * @return bool
	 */
	public static function settle( string $upload, string $binding, array $result ): bool {
		global $wpdb;
		$json = wp_json_encode( $result );
		if ( false === $json ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}graceac_scan_parts SET nodes = %s WHERE upload = %s AND part_index = %d AND binding = %s", $json, $upload, self::RECEIPT, $binding ) );
		return 1 === $done && '' === (string) $wpdb->last_error;
	}

	/**
	 * The committed result of an upload's final save, if it was saved.
	 *
	 * @param string $upload  Upload ID.
	 * @param string $binding Binding hash.
	 * @return array<string, mixed>|null
	 */
	public static function receipt( string $upload, string $binding ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table; must read the committed row.
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT nodes FROM {$wpdb->prefix}graceac_scan_parts WHERE upload = %s AND part_index = %d AND binding = %s", $upload, self::RECEIPT, $binding ) );
		$out  = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $out ) && isset( $out['scan_id'] ) ? $out : null;
	}

	/**
	 * Remove unfinished uploads older than a day (the longest a scan token lasts).
	 *
	 * @return void
	 */
	public static function purge_expired(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Housekeeping on our own staging table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_scan_parts WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::EXPIRES ) ) );
	}

	/**
	 * Remove a deleted user's unfinished uploads.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function delete_for_user( int $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own staging table.
		$wpdb->delete( self::table(), array( 'user_id' => $user_id ), array( '%d' ) );
	}
}
