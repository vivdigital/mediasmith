<?php
/**
 * 301 redirects from old upload URLs to renamed files.
 *
 * Works when missing uploads fall through to WordPress (the default Apache
 * .htaccess and the usual nginx try_files setup).
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Redirects.
 */
class MediaSmith_Redirects {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 0 );
	}

	/**
	 * Store redirects, and point older redirects at the newest name.
	 *
	 * @param array $paths         List of [old_path, new_path].
	 * @param int   $attachment_id Attachment.
	 * @param int   $log_id        Log entry.
	 */
	public static function add( array $paths, $attachment_id, $log_id ) {
		global $wpdb;
		$table = MediaSmith_DB::redirects_table();
		foreach ( $paths as $p ) {
			// Chains: A -> B, then B -> C becomes A -> C.
			$wpdb->update( $table, array( 'new_path' => $p[1] ), array( 'new_path' => $p[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// A file now living at a path that used to redirect should not redirect.
			$wpdb->delete( $table, array( 'old_hash' => md5( $p[1] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// One rule per old path (unique key): the newest wins.
			$wpdb->delete( $table, array( 'old_hash' => md5( $p[0] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'old_path'      => $p[0],
					'old_hash'      => md5( $p[0] ),
					'new_path'      => $p[1],
					'attachment_id' => (int) $attachment_id,
					'log_id'        => (int) $log_id,
					'hits'          => 0,
					'created'       => current_time( 'mysql', true ),
				)
			);
		}
		self::flush();
	}

	/**
	 * Invalidate cached lookups.
	 */
	public static function flush() {
		wp_cache_delete( 'last_changed', 'mediasmith_redirects' );
	}

	/**
	 * Remove redirects created by a log entry and restore older chains.
	 *
	 * @param int   $log_id Log entry.
	 * @param array $paths  List of [old_path, new_path].
	 */
	public static function remove_for_log( $log_id, array $paths ) {
		global $wpdb;
		$table = MediaSmith_DB::redirects_table();
		$wpdb->delete( $table, array( 'log_id' => (int) $log_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $paths as $p ) {
			$wpdb->update( $table, array( 'new_path' => $p[0] ), array( 'new_path' => $p[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// The restored path holds a real file again, so no rule may redirect it.
			$wpdb->delete( $table, array( 'old_hash' => md5( $p[0] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		self::flush();
	}

	/**
	 * Find a redirect target for a request path. Read-only and cached.
	 *
	 * @param string $path Request path (no query string).
	 * @return string|null New path.
	 */
	public static function lookup( $path ) {
		global $wpdb;
		$table = MediaSmith_DB::redirects_table();
		$path  = (string) $path;
		$gen   = wp_cache_get_last_changed( 'mediasmith_redirects' );
		foreach ( array_unique( array( $path, rawurldecode( $path ) ) ) as $candidate ) {
			$hash   = md5( $candidate );
			$key    = $hash . ':' . $gen;
			$target = wp_cache_get( $key, 'mediasmith_redirects' );
			if ( false === $target ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$target = (string) $wpdb->get_var( $wpdb->prepare( "SELECT new_path FROM {$table} WHERE old_hash = %s LIMIT 1", $hash ) );
				wp_cache_set( $key, $target, 'mediasmith_redirects', HOUR_IN_SECONDS );
			}
			if ( '' !== $target ) {
				return $target;
			}
		}
		return null;
	}

	/**
	 * Redirect requests for renamed (now missing) files under the uploads folder.
	 */
	public static function maybe_redirect() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$base = MediaSmith_Renamer::uploads_path();
		if ( '' === $path || 0 !== strpos( rawurldecode( $path ), $base . '/' ) ) {
			return;
		}
		// Only for files that no longer exist (works with or without pretty permalinks).
		$relative = substr( rawurldecode( $path ), strlen( $base ) );
		if ( false !== strpos( $relative, '..' ) || file_exists( wp_get_upload_dir()['basedir'] . $relative ) ) {
			return;
		}
		$target = self::lookup( $path );
		if ( ! $target ) {
			return;
		}
		$url = home_url();
		$url = preg_replace( '#^(https?://[^/]+).*$#', '$1', $url ) . implode( '/', array_map( 'rawurlencode', explode( '/', $target ) ) );
		wp_safe_redirect( $url, 301, 'MediaSmith' );
		exit;
	}

	/**
	 * Count redirects.
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		$table = MediaSmith_DB::redirects_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
