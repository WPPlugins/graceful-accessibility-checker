<?php
/**
 * Site summary used by the Overview screen and GET /overview.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin;

use GracefulAC\Issues\IssueRepository;
use GracefulAC\Rules\RuleCatalogue;
use GracefulAC\Scan\SiteStats;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the overview data. Only objects the current user can edit are listed.
 */
final class OverviewData {

	/**
	 * Build the overview.
	 *
	 * @return array<string, mixed>
	 */
	public static function build(): array {
		$site  = SiteStats::site_score();
		$stats = SiteStats::stats();

		$top = array();
		foreach ( IssueRepository::top_rules( 10 ) as $row ) {
			$doc   = RuleCatalogue::get( $row['rule_id'] );
			$top[] = array(
				'rule_id' => $row['rule_id'],
				'title'   => RuleCatalogue::count_title( $doc, $row['n'] ),
				'impact'  => $row['impact'],
				'count'   => $row['n'],
				'objects' => $row['objects'],
			);
		}

		$affected = array();
		foreach ( IssueRepository::most_affected( 25 ) as $row ) {
			$item = self::describe_object( $row['object_type'], $row['object_id'] );
			if ( null === $item ) {
				continue;
			}
			$item['count'] = $row['n'];
			$affected[]    = $item;
			if ( count( $affected ) >= 10 ) {
				break;
			}
		}

		$trend = array();
		foreach ( SiteStats::trend() as $date => $row ) {
			$trend[] = array(
				'date'  => $date,
				'score' => $row['score'],
				'open'  => $row['open'],
			);
		}

		return array(
			'score'          => $site['score'],
			'objects'        => $site['objects'],
			'partial'        => $site['partial'],
			'last_scan'      => '' !== $site['last_scan'] ? mysql_to_rfc3339( $site['last_scan'] ) : '',
			'counts'         => IssueRepository::counts(),
			'top_rules'      => $top,
			'most_affected'  => $affected,
			'resolved_total' => $stats['resolved_total'],
			'trend'          => $trend,
		);
	}

	/**
	 * Title and links for an object, or null if the user can't edit it or it no longer exists.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return array<string, mixed>|null
	 */
	public static function describe_object( string $object_type, int $object_id ): ?array {
		if ( 'front_page' === $object_type ) {
			return array(
				'object_type' => 'front_page',
				'object_id'   => 0,
				'title'       => __( 'Homepage (latest posts)', 'graceful-accessibility-checker' ),
				'edit_url'    => '',
				'view_url'    => home_url( '/' ),
			);
		}
		$post = get_post( $object_id );
		if ( ! $post || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $object_id ) ) {
			return null;
		}
		$title = get_the_title( $post );
		return array(
			'object_type' => 'post',
			'object_id'   => $object_id,
			'title'       => '' !== $title ? $title : __( '(no title)', 'graceful-accessibility-checker' ),
			'edit_url'    => (string) get_edit_post_link( $object_id, 'raw' ),
			'view_url'    => (string) get_permalink( $post ),
		);
	}
}
