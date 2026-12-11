<?php
/**
 * Normalises scan payloads and stores them (doc 03 §6).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

use GracefulAC\Issues\IgnoreRepository;
use GracefulAC\Issues\IssueRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, written atomically per scan.

/**
 * Upsert by fingerprint, fuzzy re-key, resolve, apply ignores, score.
 */
final class ResultStore {

	/**
	 * Whether a database write failed during the current store().
	 *
	 * @var bool
	 */
	private static $failed = false;

	/**
	 * Status-change actions held back until the scan is committed.
	 *
	 * @var array<int, array<int, mixed>>|null
	 */
	private static $deferred = null;

	/**
	 * Record a write result: false (a database error) fails the whole store().
	 *
	 * @param mixed $result Result of $wpdb->insert/update/query.
	 * @return mixed
	 */
	private static function w( $result ) {
		if ( false === $result ) {
			self::$failed = true;
		}
		return $result;
	}

	/**
	 * Axe version of each scan that last saw one of these issues.
	 *
	 * @param array<string, array<string, mixed>> $rows Issue rows keyed by fingerprint.
	 * @return array<int, string>|null Scan ID => axe version; null if the read failed.
	 */
	private static function engine_versions( array $rows ): ?array {
		global $wpdb;
		$ids = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['last_seen_scan_id'] ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		if ( ! $ids ) {
			return array();
		}
		$ids  = array_values( $ids );
		$list = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is only %d placeholders, one per ID.
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT id, axe_version FROM {$wpdb->prefix}graceac_scans WHERE id IN ( {$list} )", ...$ids ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $found as $scan ) {
			$out[ (int) $scan['id'] ] = (string) $scan['axe_version'];
		}
		return $out;
	}

	/**
	 * Mark the store as failed if the last database read failed (an unreadable table must not look empty).
	 *
	 * @return void
	 */
	private static function r(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			self::$failed = true;
		}
	}

	const MAX_BYTES   = 2097152;
	const MAX_SNIPPET = 2048;
	const MAX_SUMMARY = 1024;
	const MAX_PATH    = 1000;
	// Markup comparisons (the only costly identity check) per finding; see fuzzy_match().
	const SIMILARITY_BUDGET = 200;
	const SCAN_TYPES        = array( 'editor_fast', 'full', 'content_queue' );
	const IMPACTS           = array( 'critical', 'serious', 'moderate', 'minor' );
	const OWNERS            = array( 'content', 'builder', 'theme', 'plugin', 'unknown' );

	/**
	 * Register data-lifecycle hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'deleted_post', array( __CLASS__, 'delete_object_data' ) );
	}

	/**
	 * Remove our data when a post is permanently deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function delete_object_data( $post_id ): void {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! get_option( 'graceac_db_version' ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE e FROM {$wpdb->prefix}graceac_issue_events e INNER JOIN {$wpdb->prefix}graceac_issues i ON i.id = e.issue_id WHERE i.object_type = 'post' AND i.object_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_issues WHERE object_type = 'post' AND object_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_scans WHERE object_type = 'post' AND object_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_ignores WHERE object_type = 'post' AND object_id = %d", $post_id ) );
	}

	/**
	 * Validate and normalise a raw scan payload.
	 *
	 * @param mixed $raw Decoded JSON.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function normalise( $raw ) {
		if ( ! is_array( $raw ) || ! isset( $raw['nodes'] ) || ! is_array( $raw['nodes'] ) ) {
			return new \WP_Error( 'graceac_bad_payload', __( 'The scan results were not in the expected format.', 'graceful-accessibility-checker' ), array( 'status' => 400 ) );
		}
		$partial = ! empty( $raw['partial'] );
		// No limit on the number of findings: large results arrive in parts (see ScanParts), each request under MAX_BYTES.
		$nodes = array_values( $raw['nodes'] );
		$rules = array();
		foreach ( (array) ( $raw['rules'] ?? array() ) as $rule ) {
			$rule = (string) $rule;
			if ( preg_match( '/^[a-z0-9-]{1,80}$/', $rule ) ) {
				$rules[ $rule ] = true;
			}
		}

		$out = array();
		foreach ( $nodes as $node ) {
			$n = self::normalise_node( $node );
			if ( null !== $n ) {
				$out[]                  = $n;
				$rules[ $n['rule_id'] ] = true;
			}
		}

		$axe_version = isset( $raw['axe_version'] ) ? (string) $raw['axe_version'] : '';
		$hash        = isset( $raw['ruleset_hash'] ) ? (string) $raw['ruleset_hash'] : '';

		return array(
			'nodes'        => $out,
			'rules'        => array_keys( $rules ),
			'partial'      => $partial,
			'duration_ms'  => max( 0, min( 3600000, (int) ( $raw['duration_ms'] ?? 0 ) ) ),
			'page_errors'  => max( 0, min( 65535, (int) ( $raw['page_errors'] ?? 0 ) ) ),
			'axe_version'  => preg_match( '/^\d+\.\d+\.\d+$/', $axe_version ) ? $axe_version : '',
			'ruleset_hash' => preg_match( '/^[a-f0-9]{1,12}$/', $hash ) ? $hash : '',
		);
	}

	/**
	 * Normalise one node; null if invalid.
	 *
	 * @param mixed $node Raw node.
	 * @return array<string, mixed>|null
	 */
	private static function normalise_node( $node ): ?array {
		if ( ! is_array( $node ) ) {
			return null;
		}
		$rule_id = isset( $node['rule_id'] ) ? (string) $node['rule_id'] : '';
		if ( ! preg_match( '/^[a-z0-9-]{1,80}$/', $rule_id ) ) {
			return null;
		}
		$result_type = ( $node['result_type'] ?? '' ) === 'review' ? 'review' : 'violation';
		$impact      = in_array( $node['impact'] ?? '', self::IMPACTS, true ) ? (string) $node['impact'] : 'moderate';
		$owner       = in_array( $node['owner'] ?? '', self::OWNERS, true ) ? (string) $node['owner'] : 'unknown';

		$wcag = array();
		foreach ( (array) ( $node['wcag'] ?? array() ) as $tag ) {
			if ( is_string( $tag ) && preg_match( '/^wcag(\d)(\d)(\d{1,2})$/', $tag, $m ) ) {
				$wcag[] = $m[1] . '.' . $m[2] . '.' . $m[3];
			}
		}
		$wcag_str = substr( implode( ',', array_unique( $wcag ) ), 0, 60 );

		$traits_in = isset( $node['traits'] ) && is_array( $node['traits'] ) ? $node['traits'] : array();
		$traits    = array(
			'tag'         => isset( $traits_in['tag'] ) ? (string) $traits_in['tag'] : '',
			'role'        => isset( $traits_in['role'] ) ? (string) $traits_in['role'] : '',
			'name'        => isset( $traits_in['name'] ) ? self::cut( (string) $traits_in['name'], 500 ) : '',
			'path'        => isset( $traits_in['path'] ) ? self::cut( (string) $traits_in['path'], 500 ) : '',
			'landmark'    => isset( $traits_in['landmark'] ) ? (string) $traits_in['landmark'] : '',
			'block_name'  => isset( $traits_in['block_name'] ) ? (string) $traits_in['block_name'] : '',
			'block_index' => isset( $traits_in['block_index'] ) ? (int) $traits_in['block_index'] : -1,
			'nth'         => isset( $traits_in['nth'] ) ? max( 0, (int) $traits_in['nth'] ) : 0,
		);

		$data = null;
		if ( isset( $node['data'] ) && is_array( $node['data'] ) ) {
			$data = array();
			foreach ( array( 'fgColor', 'bgColor', 'contrastRatio', 'fontSize', 'fontWeight', 'expectedContrastRatio' ) as $key ) {
				if ( isset( $node['data'][ $key ] ) && is_scalar( $node['data'][ $key ] ) ) {
					$data[ $key ] = self::cut( (string) $node['data'][ $key ], 40 );
				}
			}
			$data = empty( $data ) ? null : $data;
		}

		return array(
			'rule_id'      => $rule_id,
			'result_type'  => $result_type,
			'impact'       => $impact,
			'wcag'         => $wcag_str,
			'owner'        => $owner,
			'owner_detail' => self::cut( (string) preg_replace( '/[^A-Za-z0-9\/_.:-]/', '', (string) ( $node['owner_detail'] ?? '' ) ), 120 ),
			'selector'     => self::cut( (string) ( $node['selector'] ?? '' ), self::MAX_PATH ),
			'xpath'        => self::cut( (string) ( $node['xpath'] ?? '' ), self::MAX_PATH ),
			'ancestry'     => self::cut( (string) ( $node['ancestry'] ?? '' ), self::MAX_PATH ),
			'snippet'      => self::cut( (string) ( $node['snippet'] ?? '' ), self::MAX_SNIPPET ),
			'summary'      => self::cut( (string) ( $node['summary'] ?? '' ), self::MAX_SUMMARY ),
			'data'         => $data,
			'traits'       => $traits,
			'block_index'  => max( -1, min( 100000, $traits['block_index'] ) ),
			'name_norm'    => Fingerprint::normalise_name( $traits['name'] ),
		);
	}

	/**
	 * Cut a string to a byte length without breaking UTF-8, and strip invalid bytes.
	 *
	 * @param string $value Value.
	 * @param int    $max   Max bytes.
	 * @return string
	 */
	private static function cut( string $value, int $max ): string {
		$value = wp_check_invalid_utf8( $value, true );
		if ( strlen( $value ) <= $max ) {
			return $value;
		}
		$value = substr( $value, 0, $max );
		return wp_check_invalid_utf8( $value, true );
	}

	/**
	 * Store a normalised scan. Returns the scan summary.
	 *
	 * @param array<string, mixed>                      $payload   Normalised payload.
	 * @param array{object_type:string, object_id:int}  $target    Target.
	 * @param string                                    $scan_type Scan type.
	 * @param int                                       $user_id   User ID.
	 * @param string                                    $builder   Detected builder.
	 * @param array{upload:string, binding:string}|null $claim    For results sent in parts: the upload whose final
	 *                                                            save this is (see ScanParts::claim()).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function store( array $payload, array $target, string $scan_type, int $user_id, string $builder = '', ?array $claim = null ) {
		global $wpdb;
		$object_type = (string) $target['object_type'];
		$object_id   = (int) $target['object_id'];
		$scan_type   = in_array( $scan_type, self::SCAN_TYPES, true ) ? $scan_type : 'full';
		$now         = current_time( 'mysql', true );
		$partial     = ! empty( $payload['partial'] );

		self::$failed   = false;
		self::$deferred = array();
		// Without a transaction a later failure could not be undone, so nothing is written.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::abort( $object_type, $object_id );
		}
		// One final save per upload: the receipt row is written first, so a concurrent final save for the same upload
		// waits here until this one commits (and then finds the receipt) or rolls back (and then saves).
		if ( null !== $claim && ! ScanParts::claim( $claim['upload'], $claim['binding'], $user_id ) ) {
			$wpdb->query( 'ROLLBACK' );
			self::$deferred = null;
			return new \WP_Error( 'graceac_already_saved', __( 'These scan results were already saved.', 'graceful-accessibility-checker' ), array( 'status' => 409 ) );
		}

		$ok = $wpdb->insert(
			$wpdb->prefix . 'graceac_scans',
			array(
				'object_type'  => $object_type,
				'object_id'    => $object_id,
				'scan_type'    => $scan_type,
				'status'       => $partial ? 'partial' : 'done',
				'axe_version'  => (string) $payload['axe_version'],
				'ruleset_hash' => (string) $payload['ruleset_hash'],
				'builder'      => $builder,
				'duration_ms'  => (int) $payload['duration_ms'],
				'page_errors'  => (int) $payload['page_errors'],
				'user_id'      => $user_id,
				'created_at'   => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);
		if ( ! $ok ) {
			return self::abort( $object_type, $object_id );
		}
		$scan_id = (int) $wpdb->insert_id;

		$existing = array();
		$rows     = IssueRepository::for_object( $object_type, $object_id, true );
		self::r();
		if ( self::$failed ) {
			return self::abort( $object_type, $object_id );
		}
		foreach ( $rows as $row ) {
			$existing[ (string) $row['fingerprint'] ] = $row;
		}

		// Fingerprints for this scan's nodes (duplicates collapse to one).
		$nodes = array();
		foreach ( (array) $payload['nodes'] as $node ) {
			$fp = Fingerprint::compute( $node['rule_id'], $object_type, $object_id, $node['traits'] );
			if ( ! isset( $nodes[ $fp ] ) ) {
				$nodes[ $fp ] = $node;
			}
		}

		// Exact matches are reserved first, so a fuzzy match can never take an issue that is still present as is.
		$claimed = array();
		foreach ( array_keys( $nodes ) as $fp ) {
			if ( isset( $existing[ $fp ] ) ) {
				$claimed[ $fp ] = true;
			}
		}
		// Then elements whose markup changed (builder class/ID churn) are matched only on strong evidence.
		foreach ( $nodes as $fp => $node ) {
			if ( isset( $existing[ $fp ] ) ) {
				continue;
			}
			$match = self::fuzzy_match( $node, $existing, $claimed );
			if ( null === $match ) {
				continue;
			}
			$old_fp = (string) $match['fingerprint'];
			self::w( $wpdb->update( $wpdb->prefix . 'graceac_issues', array( 'fingerprint' => $fp ), array( 'id' => (int) $match['id'] ), array( '%s' ), array( '%d' ) ) );
			self::w( IgnoreRepository::rekey( $object_type, $object_id, $old_fp, $fp ) );
			self::event( (int) $match['id'], 'rekey', $old_fp . '>' . $fp, $user_id );
			$match['fingerprint'] = $fp;
			unset( $existing[ $old_fp ] );
			$existing[ $fp ] = $match;
			$claimed[ $fp ]  = true;
		}

		$seen     = array();
		$resolved = 0;
		foreach ( $nodes as $fp => $node ) {
			$fields = array(
				'result_type'       => $node['result_type'],
				'impact'            => $node['impact'],
				'wcag'              => $node['wcag'],
				'owner'             => $node['owner'],
				'owner_detail'      => $node['owner_detail'],
				'block_index'       => $node['block_index'],
				'selector'          => $node['selector'],
				'xpath'             => $node['xpath'],
				'ancestry'          => $node['ancestry'],
				'name_norm'         => $node['name_norm'],
				'snippet'           => $node['snippet'],
				'summary'           => $node['summary'],
				'data'              => null === $node['data'] ? null : wp_json_encode( $node['data'] ),
				'last_seen_scan_id' => $scan_id,
				'updated_at'        => $now,
			);

			if ( isset( $existing[ $fp ] ) ) {
				$row = $existing[ $fp ];
				if ( 'resolved' === $row['status'] ) {
					$fields['status']      = 'open';
					$fields['resolved_at'] = null;
					self::event( (int) $row['id'], 'reopened', '', $user_id );
					self::status_changed( (int) $row['id'], 'resolved', 'open', $user_id );
					$existing[ $fp ]['status'] = 'open';
				}
				self::w( $wpdb->update( $wpdb->prefix . 'graceac_issues', $fields, array( 'id' => (int) $row['id'] ) ) );
			} else {
				$fields += array(
					'object_type'        => $object_type,
					'object_id'          => $object_id,
					'rule_id'            => $node['rule_id'],
					'fingerprint'        => $fp,
					'status'             => 'open',
					'first_seen_scan_id' => $scan_id,
				);
				self::w( $wpdb->insert( $wpdb->prefix . 'graceac_issues', $fields ) );
				$fields['id']    = (int) $wpdb->insert_id;
				$existing[ $fp ] = $fields;
			}
			$seen[ $fp ] = true;
			if ( self::$failed ) {
				break;
			}
		}

		// Resolve what this scan checked but no longer found. Partial scans resolve nothing.
		if ( ! $partial && ! self::$failed ) {
			$checked = array_flip( (array) $payload['rules'] );
			// An issue counts as fixed only if the engine version that last reported it is known and is the one that no
			// longer finds it. When the engine changed in between (an axe-core upgrade), or either version is unknown,
			// the issue is resolved but not counted. Checked per issue, so a partial or quick scan in between doesn't
			// hide the change.
			$engine_of = self::engine_versions( $existing );
			if ( null === $engine_of ) {
				return self::abort( $object_type, $object_id );
			}
			foreach ( $existing as $fp => $row ) {
				if ( isset( $seen[ $fp ] ) || 'resolved' === $row['status'] || ! isset( $checked[ (string) $row['rule_id'] ] ) ) {
					continue;
				}
				self::w(
					$wpdb->update(
						$wpdb->prefix . 'graceac_issues',
						array(
							'status'      => 'resolved',
							'resolved_at' => $now,
							'updated_at'  => $now,
						),
						array( 'id' => (int) $row['id'] )
					)
				);
				$last_engine = $engine_of[ (int) ( $row['last_seen_scan_id'] ?? 0 ) ] ?? '';
				$same_engine = '' !== $last_engine && $last_engine === (string) $payload['axe_version'];
				if ( 'open' === $row['status'] && 'violation' === $row['result_type'] && $same_engine ) {
					++$resolved;
				}
				self::status_changed( (int) $row['id'], (string) $row['status'], 'resolved', $user_id );
			}
		}

		if ( ! self::$failed ) {
			self::apply_ignores( $object_type, $object_id, $user_id );
		}
		$summary = self::$failed ? null : self::recompute( $object_type, $object_id, $scan_id );

		$result = null === $summary ? array() : array(
			'scan_id' => $scan_id,
			'score'   => $summary['score'],
			'counts'  => $summary['counts'],
			'partial' => $partial,
		);
		if ( null !== $claim && ! self::$failed && null !== $summary && ! ScanParts::settle( $claim['upload'], $claim['binding'], $result ) ) {
			self::$failed = true;
		}

		// Nothing counts until every write succeeded and the transaction is committed.
		if ( self::$failed || null === $summary || false === $wpdb->query( 'COMMIT' ) ) {
			return self::abort( $object_type, $object_id );
		}
		$deferred       = (array) self::$deferred;
		self::$deferred = null;
		foreach ( $deferred as $args ) {
			/** This action is documented in includes/Scan/ResultStore.php (status_changed). */
			do_action( 'graceac_issue_status_changed', ...$args );
		}

		if ( $resolved > 0 ) {
			SiteStats::add_resolved( $resolved );
		}
		SiteStats::record_daily();
		// The "ready, scan your homepage" notice has done its job once anything is scanned.
		delete_option( 'graceac_activation_notice' );

		/**
		 * Fires after scan results are stored.
		 *
		 * @param int                  $scan_id Scan ID.
		 * @param array<string, mixed> $target  Target.
		 * @param array<string, int>   $counts  Counts.
		 */
		do_action( 'graceac_scan_saved', $scan_id, $target, $summary['counts'] );

		return $result;
	}

	/**
	 * Roll back a failed store(): earlier results, open issues and the score stay as they were.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return \WP_Error
	 */
	private static function abort( string $object_type, int $object_id ): \WP_Error {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		self::$deferred = null;
		self::$failed   = false;
		if ( 'post' === $object_type && $object_id > 0 ) {
			wp_cache_delete( $object_id, 'post_meta' );
		}
		return new \WP_Error( 'graceac_store_failed', __( 'The scan results could not be saved, so nothing was changed. Try again.', 'graceful-accessibility-checker' ), array( 'status' => 500 ) );
	}

	/**
	 * The file an element points to (src, href or data of its first tag), without size suffixes. The path keeps its
	 * case; a file on another host keeps its (lower-case) host.
	 *
	 * @param string $snippet HTML snippet.
	 * @return string
	 */
	public static function resource( string $snippet ): string {
		$first = (string) strtok( $snippet, '>' );
		if ( ! preg_match( '/\s(?:src|href|data)\s*=\s*("|\')(.*?)\1/i', $first, $m ) ) {
			return '';
		}
		$url  = html_entity_decode( $m[2], ENT_QUOTES );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = (string) preg_replace( '/-\d{1,5}x\d{1,5}(?=\.[a-z0-9]{2,5}$)|-scaled(?=\.[a-z0-9]{2,5}$)/i', '', $path );
		// A file on another host is a different file, even with the same path.
		// Paths keep their case (Plant.jpg and plant.jpg are different files on most servers); hosts don't have case.
		$host = Fingerprint::host( $url );
		if ( '' !== $host && Fingerprint::host( home_url( '/' ) ) !== $host ) {
			$path = '//' . $host . $path;
		}
		return $path;
	}

	/**
	 * Find the one open or ignored issue (same object and rule) that is the same element after a markup change.
	 * Position alone is never enough: the file it points to must be the same, and there must be evidence of
	 * identity (the same file, the same accessible name, or near-identical markup). If more than one issue
	 * qualifies, nothing is matched and the finding shows as new. Every candidate is checked; only the markup
	 * comparison has a budget, and if the budget runs out before uniqueness is proven, nothing is matched either.
	 *
	 * @param array<string, mixed>                $node     Normalised node.
	 * @param array<string, array<string, mixed>> $existing Existing issues keyed by fingerprint.
	 * @param array<string, bool>                 $claimed  Fingerprints already taken by this scan.
	 * @param int                                 $budget   Markup comparisons allowed (tests pass a small one).
	 * @return array<string, mixed>|null
	 */
	public static function fuzzy_match( array $node, array $existing, array $claimed, int $budget = self::SIMILARITY_BUDGET ): ?array {
		$found    = array();
		$unproven = false;
		$res_node = self::resource( (string) $node['snippet'] );
		foreach ( $existing as $fp => $row ) {
			if ( isset( $claimed[ $fp ] ) || (string) $row['rule_id'] !== $node['rule_id'] || ! in_array( $row['status'], array( 'open', 'ignored' ), true ) ) {
				continue;
			}
			$res_row = self::resource( (string) ( $row['snippet'] ?? '' ) );
			if ( $res_node !== $res_row ) {
				continue; // A different file is a different element, even in the same place.
			}
			$hits = 0;
			foreach ( array( 'selector', 'xpath', 'ancestry', 'name_norm' ) as $key ) {
				$a = (string) ( $row[ $key ] ?? '' );
				if ( '' !== $a && $a === (string) $node[ $key ] ) {
					++$hits;
				}
			}
			if ( $hits < 2 ) {
				continue;
			}
			$name     = (string) ( $row['name_norm'] ?? '' );
			$identity = '' !== $res_node || ( '' !== $name && $name === (string) $node['name_norm'] );
			if ( ! $identity ) {
				if ( $budget <= 0 ) {
					$unproven = true; // This one might qualify too, so a single match found so far is not proven unique.
					continue;
				}
				--$budget;
				$identity = self::similarity( (string) ( $row['snippet'] ?? '' ), (string) $node['snippet'] ) >= 0.9;
			}
			if ( ! $identity ) {
				continue;
			}
			$found[] = $row;
			if ( count( $found ) > 1 ) {
				return null; // Ambiguous: show the finding as new rather than guess.
			}
		}
		return 1 === count( $found ) && ! $unproven ? $found[0] : null;
	}

	/**
	 * Normalised Levenshtein similarity on the first 300 characters (PHP 7.4 safe, no 255 limit).
	 *
	 * @param string $a First string.
	 * @param string $b Second string.
	 * @return float 0..1
	 */
	public static function similarity( string $a, string $b ): float {
		$a = substr( $a, 0, 300 );
		$b = substr( $b, 0, 300 );
		if ( '' === $a || '' === $b ) {
			return 0.0;
		}
		if ( $a === $b ) {
			return 1.0;
		}
		$la   = strlen( $a );
		$lb   = strlen( $b );
		$prev = range( 0, $lb );
		for ( $i = 1; $i <= $la; $i++ ) {
			$cur = array( $i );
			for ( $j = 1; $j <= $lb; $j++ ) {
				$cost      = ( $a[ $i - 1 ] === $b[ $j - 1 ] ) ? 0 : 1;
				$cur[ $j ] = min( $prev[ $j ] + 1, $cur[ $j - 1 ] + 1, $prev[ $j - 1 ] + $cost );
			}
			$prev = $cur;
		}
		return 1.0 - ( $prev[ $lb ] / max( $la, $lb ) );
	}

	/**
	 * Apply ignores to an object's open and ignored issues.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $user_id     Acting user.
	 * @return void
	 */
	public static function apply_ignores( string $object_type, int $object_id, int $user_id ): void {
		global $wpdb;
		$ignores = IgnoreRepository::for_object( $object_type, $object_id );
		self::r();
		$issues = IssueRepository::for_object( $object_type, $object_id );
		self::r();
		if ( self::$failed ) {
			return;
		}
		foreach ( $issues as $issue ) {
			$match = IgnoreRepository::matches( $issue, $ignores );
			$want  = $match > 0 ? 'ignored' : 'open';
			if ( $want !== $issue['status'] ) {
				self::w( $wpdb->update( $wpdb->prefix . 'graceac_issues', array( 'status' => $want ), array( 'id' => (int) $issue['id'] ), array( '%s' ), array( '%d' ) ) );
				self::status_changed( (int) $issue['id'], (string) $issue['status'], $want, $user_id );
			}
		}
	}

	/**
	 * Recompute an object's score and counts; store them on the scan row and in post meta.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $scan_id     Scan row to update (0 = the latest).
	 * @return array{score:int, counts:array<string,int>}
	 */
	public static function recompute( string $object_type, int $object_id, int $scan_id = 0 ): array {
		global $wpdb;
		$counts     = array(
			'critical' => 0,
			'serious'  => 0,
			'moderate' => 0,
			'minor'    => 0,
			'review'   => 0,
			'ignored'  => 0,
		);
		$violations = array();
		$issues     = IssueRepository::for_object( $object_type, $object_id );
		self::r();
		foreach ( $issues as $issue ) {
			if ( 'ignored' === $issue['status'] ) {
				++$counts['ignored'];
				continue;
			}
			if ( 'review' === $issue['result_type'] ) {
				++$counts['review'];
				continue;
			}
			if ( isset( $counts[ $issue['impact'] ] ) ) {
				++$counts[ $issue['impact'] ];
			}
			$violations[] = array(
				'rule_id' => (string) $issue['rule_id'],
				'impact'  => (string) $issue['impact'],
			);
		}
		$score = Score::compute( $violations );

		if ( 0 === $scan_id ) {
			$scan_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}graceac_scans WHERE object_type = %s AND object_id = %d", $object_type, $object_id ) );
		}
		if ( $scan_id > 0 ) {
			self::w(
				$wpdb->update(
					$wpdb->prefix . 'graceac_scans',
					array(
						'score'  => $score,
						'counts' => wp_json_encode( $counts ),
					),
					array( 'id' => $scan_id ),
					array( '%d', '%s' ),
					array( '%d' )
				)
			);
		}
		if ( 'post' === $object_type && $object_id > 0 ) {
			// update_post_meta() also returns false when the value is unchanged, so confirm what is stored.
			if ( false === update_post_meta( $object_id, '_graceac_score', $score ) && (string) get_post_meta( $object_id, '_graceac_score', true ) !== (string) $score ) {
				self::$failed = true;
			}
		}
		return array(
			'score'  => $score,
			'counts' => $counts,
		);
	}

	/**
	 * Log an issue event.
	 *
	 * @param int    $issue_id Issue ID.
	 * @param string $event    Event name.
	 * @param string $detail   Detail.
	 * @param int    $user_id  User ID.
	 * @return void
	 */
	public static function event( int $issue_id, string $event, string $detail, int $user_id ): void {
		global $wpdb;
		$result = $wpdb->insert(
			$wpdb->prefix . 'graceac_issue_events',
			array(
				'issue_id'   => $issue_id,
				'event'      => substr( $event, 0, 20 ),
				'detail'     => $detail,
				'user_id'    => $user_id,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s' )
		);
		self::w( $result );
	}

	/**
	 * Record and announce a status change.
	 *
	 * @param int    $issue_id Issue ID.
	 * @param string $old      Old status.
	 * @param string $to       New status.
	 * @param int    $user_id  User ID.
	 * @return void
	 */
	private static function status_changed( int $issue_id, string $old, string $to, int $user_id ): void {
		self::event( $issue_id, 'status', $old . '>' . $to, $user_id );
		if ( is_array( self::$deferred ) ) {
			// Inside store(): announce only after the scan is committed.
			self::$deferred[] = array( $issue_id, $old, $to, $user_id );
			return;
		}

		/**
		 * Fires when an issue moves between open, ignored and resolved.
		 *
		 * @param int    $issue_id Issue ID.
		 * @param string $old      Old status.
		 * @param string $new      New status.
		 * @param int    $user_id  User ID.
		 */
		do_action( 'graceac_issue_status_changed', $issue_id, $old, $to, $user_id );
	}
}
