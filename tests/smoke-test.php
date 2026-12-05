<?php
/**
 * End-to-end smoke test. Run on a THROWAWAY site only:
 *   wp eval-file wp-content/plugins/mediasmith/tests/smoke-test.php
 * Requires define( 'MEDIASMITH_PROVIDER', 'mock' ) and the GD extension.
 *
 * @package MediaSmith
 */

// phpcs:ignoreFile

if ( ! defined( 'MEDIASMITH_PROVIDER' ) || 'mock' !== MEDIASMITH_PROVIDER ) {
	WP_CLI::error( 'Set MEDIASMITH_PROVIDER to mock first.' );
}
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

$fails = 0;
$check = function ( $cond, $label ) use ( &$fails ) {
	WP_CLI::log( ( $cond ? 'PASS ' : 'FAIL ' ) . $label );
	if ( ! $cond ) {
		++$fails;
	}
};

MediaSmith_Settings::set( 'privacy_mode', 0 );
$img = function ( $path, $rgb ) {
	$im = imagecreatetruecolor( 900, 600 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, $rgb[0], $rgb[1], $rgb[2] ) );
	imagejpeg( $im, $path, 80 );
};

$parent = wp_insert_post( array( 'post_title' => 'Smoke Test Kitchen Remodel', 'post_status' => 'publish' ) );
$tmp    = wp_tempnam( 'x.jpg' );
$img( $tmp, array( 30, 60, 200 ) );
$id = media_handle_sideload( array( 'name' => 'IMG_9999 copy (3).JPG', 'tmp_name' => $tmp ), $parent );
$check( ! is_wp_error( $id ), 'upload' );

// Space-named file, as left by FTP imports.
$up  = wp_upload_dir();
$raw = 'Smoke Shot ' . wp_rand( 1000, 9999 ) . '.JPG';
$img( $up['path'] . '/' . $raw, array( 200, 30, 30 ) );
$sid = wp_insert_attachment( array( 'post_title' => pathinfo( $raw, PATHINFO_FILENAME ), 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ), $up['path'] . '/' . $raw, $parent );
wp_update_attachment_metadata( $sid, wp_generate_attachment_metadata( $sid, $up['path'] . '/' . $raw ) );

$old_url   = wp_get_attachment_url( $id );
$old_med   = wp_get_attachment_image_src( $id, 'medium' )[0];
$old_space = wp_get_attachment_url( $sid );
$post      = wp_insert_post( array( 'post_title' => 'Smoke ref', 'post_status' => 'publish', 'post_content' => '<img src="' . $old_med . '"><a href="' . $old_space . '">x</a><img src="' . str_replace( ' ', '%20', $old_space ) . '">' ) );
update_post_meta( $post, '_elementor_data', wp_slash( wp_json_encode( array( array( 'settings' => array( 'image' => array( 'url' => $old_url ) ) ) ) ) ) );
update_option( 'smoke_test_widget_opt', array( 'a' => array( 'b' => $old_url ) ) );

$problems = MediaSmith_Filename::problems( basename( get_attached_file( $id ) ) );
$check( in_array( 'camera', $problems, true ) && in_array( 'copy', $problems, true ), 'detects camera/copy name' );
$check( in_array( 'spaces', MediaSmith_Filename::problems( $raw ), true ), 'detects spaces' );
$check( ! MediaSmith_Filename::needs_rename( 'blue-kitchen-cabinets.jpg' ), 'tidy name left alone' );

$plan = MediaSmith_Renamer::plan( $id );
$check( ! is_wp_error( $plan ) && 0 === strpos( $plan['new_name'], 'blue-smoke-test-kitchen' ), 'dry run plan: ' . ( is_wp_error( $plan ) ? $plan->get_error_message() : $plan['new_name'] ) );
$check( file_exists( get_attached_file( $id ) ), 'dry run changed nothing' );

$res = MediaSmith_Renamer::rename( $id );
$new_url = wp_get_attachment_url( $id );
$check( ! is_wp_error( $res ) && file_exists( get_attached_file( $id ) ), 'renamed file exists' );
$check( ! file_exists( str_replace( basename( $new_url ), basename( $old_url ), get_attached_file( $id ) ) ), 'old file gone' );
$check( strtolower( basename( $new_url ) ) === basename( $new_url ), 'lowercase name and extension' );
$check( false !== strpos( get_post_field( 'post_content', $post ), basename( wp_get_attachment_image_src( $id, 'medium' )[0] ) ), 'post_content updated (sized image)' );
$check( false !== strpos( get_post_meta( $post, '_elementor_data', true ), str_replace( '/', '\\/', $new_url ) ), 'Elementor JSON updated' );
$opt = get_option( 'smoke_test_widget_opt' );
$check( $opt['a']['b'] === $new_url, 'serialized option updated' );
$path = wp_parse_url( $old_url, PHP_URL_PATH );
$check( MediaSmith_Redirects::lookup( $path ) === wp_parse_url( $new_url, PHP_URL_PATH ), 'redirect stored' );

$res2 = MediaSmith_Renamer::rename( $sid );
$c    = get_post_field( 'post_content', $post );
$check( ! is_wp_error( $res2 ) && false === strpos( $c, 'Smoke Shot' ) && false === strpos( $c, 'Smoke%20Shot' ), 'space and %20 references updated' );
$check( 'Smoke Shot' !== substr( get_the_title( $sid ), 0, 10 ), 'filename-derived title replaced' );


// Titles that equal the filename including the extension (and with -/_ differences) are filename-style.
$unique    = 'el-shot-' . wp_rand( 10000, 99999 ) . '_2025-10-08.png';
$tmp       = wp_tempnam( 'ext.png' );
$png       = imagecreatetruecolor( 400, 300 );
imagefill( $png, 0, 0, imagecolorallocate( $png, 20, 140, 40 ) );
imagepng( $png, $tmp );
imagedestroy( $png );
$eid       = media_handle_sideload( array( 'name' => $unique, 'tmp_name' => $tmp ), $parent );
$check( ! is_wp_error( $eid ), 'sideload png for title test' );
$file      = (string) get_post_meta( $eid, '_wp_attached_file', true );
$base      = basename( $file );
wp_update_post( array( 'ID' => $eid, 'post_title' => $base ) );
clean_post_cache( $eid );
$check( MediaSmith_Metadata::title_is_filename( $eid ), 'title with extension counts as filename' );
$check( MediaSmith_Metadata::title_equals_filename( str_replace( array( '-', '_' ), ' ', pathinfo( $base, PATHINFO_FILENAME ) ), $file ), 'hyphen/underscore/space normalisation' );
$check( ! MediaSmith_Metadata::title_equals_filename( 'Autumn Hills Beneath Mountain Peaks', 'placeholder-1.jpg' ), 'real titles are not filenames' );
$alt = MediaSmith_Metadata::apply_alt( $eid );
$check( ! is_wp_error( $alt ) && isset( $alt['title'] ) && $base !== get_the_title( $eid ), 'title with extension replaced: ' . get_the_title( $eid ) );

// A title that still matches the pre-rename filename (with extension) is cleaned on a later alt run.
wp_update_post( array( 'ID' => $eid, 'post_title' => $base ) );
clean_post_cache( $eid );
$ren = MediaSmith_Renamer::rename( $eid, true );
$check( ! is_wp_error( $ren ), 'rename for leftover-title test' );
wp_update_post( array( 'ID' => $eid, 'post_title' => $base ) );
clean_post_cache( $eid );
$check( MediaSmith_Metadata::title_is_filename( $eid ), 'old filename title still detected after rename' );
$alt2 = MediaSmith_Metadata::apply_alt( $eid );
$check( ! is_wp_error( $alt2 ) && isset( $alt2['title'] ) && $base !== get_the_title( $eid ), 'leftover filename title replaced after rename' );


$alt = MediaSmith_Metadata::apply_alt( $id );
$val = get_post_meta( $id, '_wp_attachment_image_alt', true );
$check( '' !== $val && strlen( $val ) < 125 && 0 !== stripos( $val, 'image of' ), 'alt text written: ' . $val );
update_post_meta( $id, '_wp_attachment_image_alt', 'Hand written' );
MediaSmith_Metadata::apply_alt( $id );
$check( 'Hand written' === get_post_meta( $id, '_wp_attachment_image_alt', true ), 'existing alt kept without overwrite' );

$check( true === MediaSmith_Renamer::revert( $res['log_id'] ), 'undo rename' );
$check( wp_get_attachment_url( $id ) === $old_url && file_exists( get_attached_file( $id ) ), 'original file restored' );
$check( false !== strpos( get_post_meta( $post, '_elementor_data', true ), str_replace( '/', '\\/', $old_url ) ), 'Elementor JSON restored' );
$check( null === MediaSmith_Redirects::lookup( $path ), 'redirect removed on undo' );

MediaSmith_Settings::set( 'privacy_mode', 1 );
MediaSmith_Provider_Mock::$calls = 0;
delete_post_meta( $id, '_mediasmith_suggestion' );
$p = MediaSmith_Renamer::rename( $id );
MediaSmith_Metadata::apply_alt( $id, true );
$check( ! is_wp_error( $p ) && preg_match( '/-view-\d+\.jpg$/', $p['new_name'] ), 'privacy rename pattern: ' . ( is_wp_error( $p ) ? $p->get_error_message() : $p['new_name'] ) );
$check( 0 === strpos( get_post_meta( $id, '_wp_attachment_image_alt', true ), 'Patient result, view' ), 'privacy alt template' );
$check( 0 === MediaSmith_Provider_Mock::$calls, 'privacy mode made zero AI calls' );
MediaSmith_Settings::set( 'privacy_mode', 0 );

update_post_meta( $sid, '_mediasmith_exclude', 1 );
$e = MediaSmith_Renamer::rename( $sid, true );
$check( is_wp_error( $e ) && 'mediasmith_excluded' === $e->get_error_code(), 'excluded image skipped' );

delete_option( 'smoke_test_widget_opt' );
WP_CLI::log( $fails ? "$fails FAILED" : 'ALL PASSED' );
if ( $fails ) {
	WP_CLI::halt( 1 );
}
