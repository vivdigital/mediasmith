<?php
/**
 * Uninstall. By default nothing is removed, so redirect data stays in place. Turn on
 * "Delete all MediaSmith data on uninstall" in the settings to remove settings, the
 * API key, the queue, the undo log and the redirects. Renamed files and metadata
 * already written are never changed.
 *
 * @package MediaSmith
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$mediasmith_settings = get_option( 'mediasmith_settings', array() );
if ( empty( $mediasmith_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'mediasmith_settings', 'mediasmith_xai_key', 'mediasmith_queue', 'mediasmith_queue_status', 'mediasmith_db_version', 'mediasmith_consent', 'mediasmith_cf_token', 'mediasmith_usage', 'mediasmith_purge_status', 'mediasmith_queue_current' ) as $mediasmith_option ) {
	delete_option( $mediasmith_option );
}
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediasmith_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediasmith_redirects" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
delete_post_meta_by_key( '_mediasmith_suggestion' );
delete_post_meta_by_key( '_mediasmith_last_error' );
delete_post_meta_by_key( '_mediasmith_exclude' );
delete_post_meta_by_key( '_mediasmith_usage' );
foreach ( array( 'administrator', 'editor' ) as $mediasmith_role_name ) {
	$mediasmith_role = get_role( $mediasmith_role_name );
	if ( $mediasmith_role ) {
		$mediasmith_role->remove_cap( 'mediasmith_generate' );
	}
}
