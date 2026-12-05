<?php
/**
 * Custom tables: undo log and redirects.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database helper.
 */
class MediaSmith_DB {

	const DB_VERSION = '1';

	/**
	 * Log table name.
	 *
	 * @return string
	 */
	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'mediasmith_log';
	}

	/**
	 * Redirects table name.
	 *
	 * @return string
	 */
	public static function redirects_table() {
		global $wpdb;
		return $wpdb->prefix . 'mediasmith_redirects';
	}

	/**
	 * Create or upgrade tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$log     = self::log_table();
		$red     = self::redirects_table();

		dbDelta(
			"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(20) NOT NULL DEFAULT '',
			summary text NOT NULL,
			data longtext NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			reverted tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY object_id (object_id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$red} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			old_path varchar(255) NOT NULL DEFAULT '',
			new_path varchar(255) NOT NULL DEFAULT '',
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			log_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY old_path (old_path(191)),
			KEY log_id (log_id)
			) {$charset};"
		);
		update_option( 'mediasmith_db_version', self::DB_VERSION, false );
	}

	/**
	 * Install tables if missing (e.g. after a manual file copy).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'mediasmith_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Add an undo log entry.
	 *
	 * @param int    $object_id Attachment or post ID.
	 * @param string $action    rename|alt|meta.
	 * @param string $summary   Human summary.
	 * @param array  $data      Undo data.
	 * @return int Log ID.
	 */
	public static function add_log( $object_id, $action, $summary, array $data ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::log_table(),
			array(
				'object_id' => (int) $object_id,
				'action'    => $action,
				'summary'   => $summary,
				'data'      => wp_json_encode( $data ),
				'user_id'   => get_current_user_id(),
				'created'   => current_time( 'mysql', true ),
				'reverted'  => 0,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Get a log entry.
	 *
	 * @param int $log_id Log ID.
	 * @return object|null
	 */
	public static function get_log( $log_id ) {
		global $wpdb;
		$table = self::log_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $log_id ) );
		if ( $row ) {
			$row->data = json_decode( $row->data, true );
		}
		return $row;
	}

	/**
	 * Recent log entries.
	 *
	 * @param int $limit  Limit.
	 * @param int $offset Offset.
	 * @return array
	 */
	public static function recent_logs( $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table = self::log_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, action, summary, user_id, created, reverted FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
	}

	/**
	 * Mark a log entry reverted.
	 *
	 * @param int $log_id Log ID.
	 */
	public static function mark_reverted( $log_id ) {
		global $wpdb;
		$wpdb->update( self::log_table(), array( 'reverted' => 1 ), array( 'id' => (int) $log_id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Latest non-reverted log for an object and action.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $action    Action.
	 * @return int
	 */
	public static function latest_log_id( $object_id, $action ) {
		global $wpdb;
		$table = self::log_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE object_id = %d AND action = %s AND reverted = 0 ORDER BY id DESC LIMIT 1", $object_id, $action ) );
	}
}
