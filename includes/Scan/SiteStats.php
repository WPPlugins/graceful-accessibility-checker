<?php
/**
 * Site score, daily trend aggregates and the issues-fixed counter.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.

/**
 * Daily aggregates live in a non-autoloaded option (decision recorded in DECISIONS: no extra table).
 */
final class SiteStats {

	const DAILY_OPTION = 'graceac_daily';
	const STATS_OPTION = 'graceac_stats';
	const WINDOW_DAYS  = 90;
	const KEEP_DAYS    = 180;

	/**
	 * Mean of the latest score of every object scanned in the last 90 days.
	 *
	 * @return array{score:int|null, objects:int, last_scan:string, partial:int}
	 */
	public static function site_score(): array {
		global $wpdb;
		$since   = gmdate( 'Y-m-d H:i:s', time() - self::WINDOW_DAYS * DAY_IN_SECONDS );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT AVG(s.score) AS avg_score, COUNT(*) AS objects, MAX(s.created_at) AS last_scan, SUM( s.status = 'partial' ) AS partial
				FROM {$wpdb->prefix}graceac_scans s
				INNER JOIN (
					SELECT MAX(id) AS id FROM {$wpdb->prefix}graceac_scans
					WHERE created_at >= %s GROUP BY object_type, object_id
				) latest ON latest.id = s.id
				WHERE s.score IS NOT NULL",
				$since
			),
			ARRAY_A
		);
		$objects = is_array( $row ) ? (int) $row['objects'] : 0;
		return array(
			'score'     => $objects > 0 ? (int) round( (float) $row['avg_score'] ) : null,
			'objects'   => $objects,
			'last_scan' => is_array( $row ) && ! empty( $row['last_scan'] ) ? (string) $row['last_scan'] : '',
			'partial'   => is_array( $row ) ? (int) $row['partial'] : 0,
		);
	}

	/**
	 * Record today's site score and open violation count.
	 *
	 * @return void
	 */
	public static function record_daily(): void {
		global $wpdb;
		$score = self::site_score();
		$open  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}graceac_issues WHERE status = 'open' AND result_type = 'violation'" );
		$daily = get_option( self::DAILY_OPTION, array() );
		$daily = is_array( $daily ) ? $daily : array();

		$daily[ gmdate( 'Y-m-d' ) ] = array(
			'score' => $score['score'],
			'open'  => $open,
		);
		ksort( $daily );
		if ( count( $daily ) > self::KEEP_DAYS ) {
			$daily = array_slice( $daily, -self::KEEP_DAYS, null, true );
		}
		update_option( self::DAILY_OPTION, $daily, false );
		self::note_score( $score['score'] );
	}

	/**
	 * The last 90 days of daily aggregates.
	 *
	 * @return array<string, array{score:int|null, open:int}>
	 */
	public static function trend(): array {
		$daily = get_option( self::DAILY_OPTION, array() );
		$daily = is_array( $daily ) ? $daily : array();
		$since = gmdate( 'Y-m-d', time() - self::WINDOW_DAYS * DAY_IN_SECONDS );
		$out   = array();
		foreach ( $daily as $date => $row ) {
			if ( is_string( $date ) && $date >= $since && is_array( $row ) ) {
				$out[ $date ] = array(
					'score' => isset( $row['score'] ) ? (int) $row['score'] : null,
					'open'  => (int) ( $row['open'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Increment the issues-fixed counter.
	 *
	 * @param int $n Number resolved.
	 * @return void
	 */
	public static function add_resolved( int $n ): void {
		$stats                    = self::stats();
		$stats['resolved_total'] += max( 0, $n );
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Stored counters.
	 *
	 * @return array{resolved_total:int, best_score:int|null, first_score:int|null}
	 */
	public static function stats(): array {
		$stats = get_option( self::STATS_OPTION, array() );
		$stats = is_array( $stats ) ? $stats : array();
		return array(
			'resolved_total' => (int) ( $stats['resolved_total'] ?? 0 ),
			'best_score'     => isset( $stats['best_score'] ) ? (int) $stats['best_score'] : null,
			'first_score'    => isset( $stats['first_score'] ) ? (int) $stats['first_score'] : null,
		);
	}

	/**
	 * Remember the first site score, so the review prompt can tell when it rose by 15 points.
	 *
	 * @param int|null $score Current site score.
	 * @return void
	 */
	public static function note_score( ?int $score ): void {
		if ( null === $score ) {
			return;
		}
		$stats = self::stats();
		if ( null === $stats['first_score'] ) {
			$stats['first_score'] = $score;
		}
		$stats['best_score'] = null === $stats['best_score'] ? $score : max( $stats['best_score'], $score );
		update_option( self::STATS_OPTION, $stats, false );
	}
}
