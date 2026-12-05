<?php
/**
 * Uninstall: remove settings, key, queue and tables. Renamed files and
 * the metadata already written stay as they are.
 *
 * @package MediaSmith
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'mediasmith_settings', 'mediasmith_xai_key', 'mediasmith_queue', 'mediasmith_queue_status', 'mediasmith_db_version' ) as $mediasmith_option ) {
	delete_option( $mediasmith_option );
}
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediasmith_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediasmith_redirects" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
delete_post_meta_by_key( '_mediasmith_suggestion' );
delete_post_meta_by_key( '_mediasmith_last_error' );
