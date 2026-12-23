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

	const DB_VERSION = '3';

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

		self::prepare_redirect_hashes();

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
			status varchar(10) NOT NULL DEFAULT 'done',
			PRIMARY KEY  (id),
			KEY object_id (object_id),
			KEY status (status)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$red} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			old_path varchar(255) NOT NULL DEFAULT '',
			old_hash char(32) NOT NULL DEFAULT '',
			new_path varchar(255) NOT NULL DEFAULT '',
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			log_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY old_hash (old_hash),
			KEY log_id (log_id)
			) {$charset};"
		);
		MediaSmith_Plugin::add_caps();
		update_option( 'mediasmith_db_version', self::DB_VERSION, false );
	}

	/**
	 * Before adding the unique old_hash key to an existing redirects table:
	 * add the column, fill it, and drop duplicate old paths (newest wins).
	 */
	private static function prepare_redirect_hashes() {
		global $wpdb;
		$red = self::redirects_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $red ) ) ) !== $red ) {
			return;
		}
		$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$red}" );
		if ( ! in_array( 'old_hash', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE {$red} ADD old_hash char(32) NOT NULL DEFAULT ''" );
		}
		$rows = (array) $wpdb->get_results( "SELECT id, old_path, old_hash FROM {$red} ORDER BY id DESC" );
		$seen = array();
		foreach ( $rows as $row ) {
			$hash = md5( (string) $row->old_path );
			if ( isset( $seen[ $hash ] ) ) {
				$wpdb->delete( $red, array( 'id' => (int) $row->id ), array( '%d' ) );
				continue;
			}
			$seen[ $hash ] = true;
			if ( $hash !== $row->old_hash ) {
				$wpdb->update( $red, array( 'old_hash' => $hash ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
			}
		}
		// The old non-unique index is replaced by old_hash.
		$indexes = (array) $wpdb->get_col( "SHOW INDEX FROM {$red}", 2 );
		if ( in_array( 'old_path', $indexes, true ) ) {
			$wpdb->query( "ALTER TABLE {$red} DROP INDEX old_path" );
		}
		// phpcs:enable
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
	 * @param string $status    done|pending.
	 * @return int Log ID.
	 */
	public static function add_log( $object_id, $action, $summary, array $data, $status = 'done' ) {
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
				'status'    => $status,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a log entry's data and status (journal finalisation).
	 *
	 * @param int        $log_id Log ID.
	 * @param array|null $data   New data, or null to keep it.
	 * @param string     $status Status.
	 */
	public static function update_log( $log_id, $data, $status ) {
		global $wpdb;
		$fields = array( 'status' => $status );
		if ( is_array( $data ) ) {
			$fields['data'] = wp_json_encode( $data );
		}
		$wpdb->update( self::log_table(), $fields, array( 'id' => (int) $log_id ), null, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rename journal entries that never finished.
	 *
	 * @param int $min_age Only entries at least this many seconds old.
	 * @return array Log rows (data decoded).
	 */
	public static function pending_logs( $min_age = 0 ) {
		global $wpdb;
		$table  = self::log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, (int) $min_age ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'pending' AND created <= %s ORDER BY id DESC", $cutoff ) );
		return array_filter( array_map( array( __CLASS__, 'get_log' ), array_map( 'intval', $ids ) ) );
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
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, action, summary, user_id, created, reverted, status FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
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
	 * Take a MySQL advisory lock (released automatically if PHP dies and the
	 * database connection closes). Falls back to no locking on database
	 * engines without GET_LOCK (for example the SQLite plugin), so the
	 * plugin keeps working there, just without this protection.
	 *
	 * @param string $name    Lock name (scoped to this site).
	 * @param int    $timeout Seconds to wait for the lock.
	 * @return string Lock handle, or '' when another process holds it.
	 */
	public static function acquire_lock( $name, $timeout = 0 ) {
		global $wpdb;
		$lock = 'mediasmith_' . substr( md5( get_current_blog_id() . '|' . $name ), 0, 40 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, max( 0, (int) $timeout ) ) );
		if ( '1' === (string) $got ) {
			return $lock;
		}
		if ( null === $got && '' !== (string) $wpdb->last_error ) {
			return 'unsupported';
		}
		return '';
	}

	/**
	 * Release a lock from acquire_lock().
	 *
	 * @param string $lock Lock handle.
	 */
	public static function release_lock( $lock ) {
		global $wpdb;
		if ( $lock && 'unsupported' !== $lock ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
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
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE object_id = %d AND action = %s AND reverted = 0 AND status = 'done' ORDER BY id DESC LIMIT 1", $object_id, $action ) );
	}
}
