<?php
/**
 * Tables, migrations, capabilities and scheduled housekeeping.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Install;

use GracefulAC\Capabilities;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Installs and upgrades per site (lazily on multisite).
 */
final class Installer {

	const PRUNE_HOOK     = 'graceac_prune';
	const RETENTION_DAYS = 180;

	/**
	 * Register runtime hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'on_new_site' ), 200 );
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune' ) );
	}

	/**
	 * Activation callback.
	 *
	 * @param bool $network_wide Whether this is a network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		// Network activation: every site installs lazily on its first admin request (see maybe_install).
		self::install();
		if ( ! $network_wide ) {
			add_option( 'graceac_activation_notice', 1, '', false );
		}
	}

	/**
	 * Remove per-site scheduled work on single-site and network deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			wp_clear_scheduled_hook( self::PRUNE_HOOK );
			return;
		}

		$offset = 0;
		do {
			$sites = get_sites(
				array(
					'network_id' => get_current_network_id(),
					'fields'     => 'ids',
					'number'     => 100,
					'offset'     => $offset,
					'orderby'    => 'id',
					'order'      => 'ASC',
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					wp_clear_scheduled_hook( self::PRUNE_HOOK );
				} finally {
					restore_current_blog();
				}
			}
			$site_count = count( $sites );
			$offset    += $site_count;
		} while ( 100 === $site_count );
	}

	/**
	 * Install or upgrade the current site if needed.
	 *
	 * @return void
	 */
	public static function maybe_install(): void {
		if ( (int) get_option( 'graceac_db_version', 0 ) !== GRACEAC_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * A new site was created on a network where we are network-active.
	 *
	 * @param \WP_Site $site New site.
	 * @return void
	 */
	public static function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( GRACEAC_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Create or update tables, options and capabilities for the current site.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'graceac_';

		$sql = array();

		$sql[] = "CREATE TABLE {$p}scans (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url_hash char(40) NOT NULL DEFAULT '',
  scan_type varchar(20) NOT NULL,
  status varchar(10) NOT NULL,
  axe_version varchar(16) NOT NULL,
  ruleset_hash char(12) NOT NULL,
  builder varchar(20) NOT NULL DEFAULT '',
  counts longtext NULL,
  score tinyint(3) unsigned NULL,
  duration_ms int(10) unsigned NULL,
  page_errors smallint(5) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY obj (object_type,object_id,created_at),
  KEY created (created_at)
) $collate;";

		$sql[] = "CREATE TABLE {$p}issues (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url_hash char(40) NOT NULL DEFAULT '',
  rule_id varchar(80) NOT NULL,
  result_type varchar(10) NOT NULL,
  impact varchar(10) NOT NULL,
  wcag varchar(60) NOT NULL DEFAULT '',
  owner varchar(10) NOT NULL DEFAULT 'unknown',
  owner_detail varchar(120) NOT NULL DEFAULT '',
  block_index int(11) NOT NULL DEFAULT -1,
  fingerprint char(40) NOT NULL,
  selector text NULL,
  xpath text NULL,
  ancestry text NULL,
  name_norm varchar(80) NOT NULL DEFAULT '',
  snippet text NULL,
  summary text NULL,
  data longtext NULL,
  status varchar(10) NOT NULL DEFAULT 'open',
  first_seen_scan_id bigint(20) unsigned NOT NULL,
  last_seen_scan_id bigint(20) unsigned NOT NULL,
  resolved_at datetime NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY obj_fp (object_type,object_id,fingerprint),
  KEY obj_status (object_type,object_id,status),
  KEY rule_status (rule_id,status),
  KEY owner_status (owner,status),
  KEY status_resolved (status,resolved_at),
  KEY status_counts (status,result_type,impact,owner),
  KEY status_rule (status,result_type,rule_id),
  KEY status_obj (status,result_type,object_type,object_id)
) $collate;";

		$sql[] = "CREATE TABLE {$p}ignores (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(16) NOT NULL,
  rule_id varchar(80) NOT NULL,
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  fingerprint char(40) NOT NULL DEFAULT '',
  owner_filter varchar(10) NOT NULL DEFAULT '',
  reason varchar(30) NOT NULL,
  comment text NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (rule_id,scope),
  KEY obj (object_type,object_id),
  KEY fp (fingerprint)
) $collate;";

		$sql[] = "CREATE TABLE {$p}issue_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  issue_id bigint(20) unsigned NOT NULL,
  event varchar(20) NOT NULL,
  detail text NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY issue (issue_id),
  KEY user (user_id)
) $collate;";

		// Parts of large scan results waiting for their final save (ScanParts); never a scan result on their own.
		$sql[] = "CREATE TABLE {$p}scan_parts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  upload char(32) NOT NULL,
  part_index int(10) unsigned NOT NULL,
  binding char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  nodes longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY part (upload,part_index),
  KEY created (created_at),
  KEY user (user_id)
) $collate;";

		dbDelta( $sql );

		// The version is recorded only when every table and the parts table's unique key exist, so a failed
		// upgrade is tried again on the next load instead of being taken as done.
		if ( self::schema_ready() ) {
			update_option( 'graceac_db_version', GRACEAC_DB_VERSION, false );
		}
		add_option( 'graceac_settings', Settings::defaults() );
		add_option( 'graceac_installed_at', time(), '', false );

		Capabilities::sync();

		if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::PRUNE_HOOK );
		}
	}

	/**
	 * Whether every table exists and the parts table has its unique key (one row per upload and part).
	 *
	 * @return bool
	 */
	public static function schema_ready(): bool {
		global $wpdb;
		foreach ( array( 'scans', 'issues', 'ignores', 'issue_events', 'scan_parts' ) as $t ) {
			$name = $wpdb->prefix . 'graceac_' . $t;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check during install.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) {
				return false;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check during install.
		$key = $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}graceac_scan_parts WHERE Key_name = 'part' AND Non_unique = 0", ARRAY_A );
		return is_array( $key ) && 2 === count( $key );
	}

	/**
	 * Weekly retention: prune resolved issues and old scans (keeps each object's latest scan).
	 *
	 * @return void
	 */
	public static function prune(): void {
		global $wpdb;
		\GracefulAC\Scan\ScanParts::purge_expired();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Housekeeping on our own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}graceac_issues WHERE status = 'resolved' AND resolved_at < %s", $cutoff ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Housekeeping on our own table.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE s FROM {$wpdb->prefix}graceac_scans s
				LEFT JOIN ( SELECT MAX(id) AS keep_id FROM {$wpdb->prefix}graceac_scans GROUP BY object_type, object_id ) k ON k.keep_id = s.id
				WHERE s.created_at < %s AND k.keep_id IS NULL",
				$cutoff
			)
		);
	}
}
