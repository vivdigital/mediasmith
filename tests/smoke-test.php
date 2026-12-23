<?php
/**
 * End-to-end smoke test. Run on a THROWAWAY site only:
 *   wp eval-file wp-content/plugins/mediasmith/tests/smoke-test.php
 * Requires define( 'MEDIASMITH_PROVIDER', 'mock' ) and the GD extension.
 *
 * @package MediaSmith
 */

// phpcs:ignoreFile

defined( 'ABSPATH' ) || exit;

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


// ---- Group A: safety ------------------------------------------------------

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin ? $admin[0]->ID : 1 );
$throw_redirect = function ( $loc ) {
	throw new Exception( 'redirect:' . $loc );
};
$throw_die = function () {
	return function ( $message, $title = '', $args = array() ) {
		$code = is_array( $args ) && isset( $args['response'] ) ? $args['response'] : 0;
		throw new Exception( 'die:' . $code );
	};
};

// Non-raster files are never renamed.
$svg_path = $up['path'] . '/Logo File ' . wp_rand( 1000, 9999 ) . '.svg';
file_put_contents( $svg_path, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>' );
$svg = wp_insert_attachment( array( 'post_title' => 'svg', 'post_mime_type' => 'image/svg+xml', 'post_status' => 'inherit' ), $svg_path );
$r   = MediaSmith_Renamer::plan( $svg, true );
$check( is_wp_error( $r ) && 'mediasmith_not_raster' === $r->get_error_code(), 'SVG skipped for rename' );
$pdf_path = $up['path'] . '/Scan ' . wp_rand( 1000, 9999 ) . '.pdf';
file_put_contents( $pdf_path, '%PDF-1.4' );
$pdf = wp_insert_attachment( array( 'post_title' => 'pdf', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), $pdf_path );
$r   = MediaSmith_Renamer::plan( $pdf, true );
$check( is_wp_error( $r ) && 'mediasmith_not_raster' === $r->get_error_code(), 'PDF skipped for rename' );

// Offloaded media is never renamed.
$off_tmp = wp_tempnam( 'o.jpg' );
$img( $off_tmp, array( 90, 90, 90 ) );
$off = media_handle_sideload( array( 'name' => 'IMG_7000.JPG', 'tmp_name' => $off_tmp ), $parent );
add_filter( 'mediasmith_is_offloaded', '__return_true' );
$r = MediaSmith_Renamer::plan( $off );
$check( is_wp_error( $r ) && 'mediasmith_offloaded' === $r->get_error_code(), 'offloaded (filter) refused' );
remove_filter( 'mediasmith_is_offloaded', '__return_true' );
update_post_meta( $off, 'amazonS3_info', array( 'bucket' => 'x', 'key' => 'y' ) );
$r = MediaSmith_Renamer::plan( $off );
$check( is_wp_error( $r ) && 'mediasmith_offloaded' === $r->get_error_code(), 'offloaded (as3cf meta) refused' );
delete_post_meta( $off, 'amazonS3_info' );

// Files outside uploads are refused.
$outside = WP_CONTENT_DIR . '/ms-outside-' . wp_rand( 1000, 9999 ) . '.jpg';
$img( $outside, array( 10, 10, 10 ) );
$out_id = wp_insert_attachment( array( 'post_title' => 'outside', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ), $outside );
update_post_meta( $out_id, '_wp_attached_file', '../ms-outside-x/../' . basename( $outside ) );
$r = MediaSmith_Renamer::plan( $out_id, true );
$check( is_wp_error( $r ) && 'mediasmith_outside_uploads' === $r->get_error_code(), 'file outside uploads refused: ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'renamable' ) );
$check( file_exists( $outside ), 'outside file untouched' );
$check( ! MediaSmith_Paths::inside_uploads( $up['basedir'] . '/../../wp-config.php' ), 'realpath check rejects ../ escape' );
$check( MediaSmith_Paths::inside_uploads( $up['path'] . '/new-name.jpg' ), 'realpath check accepts new file in uploads' );
wp_delete_file( $outside );

// EXIF/GPS stripped from the copy that is sent; the original is untouched.
$exif_tmp = wp_tempnam( 'e.jpg' );
$img( $exif_tmp, array( 120, 80, 40 ) );
$jpg  = file_get_contents( $exif_tmp );
$app1 = "Exif\0\0" . 'GPSMARKER-48.8584N-2.2945E-CAMERA-SERIAL-123';
$jpg  = substr( $jpg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpg, 2 );
file_put_contents( $exif_tmp, $jpg );
$eid2      = media_handle_sideload( array( 'name' => 'IMG_8000.jpg', 'tmp_name' => $exif_tmp ), $parent );
$orig_file = get_attached_file( $eid2 );
// Make sure the analysed rendition (full file here) carries the marker.
$meta = wp_get_attachment_metadata( $eid2 );
$meta['sizes'] = array();
wp_update_attachment_metadata( $eid2, $meta );
file_put_contents( $orig_file, $jpg );
$orig_md5 = md5_file( $orig_file );
$sent     = array();
$spy      = function ( $copy ) use ( &$sent ) {
	$bytes  = file_get_contents( $copy );
	$size   = getimagesize( $copy );
	$sent[] = array( 'path' => $copy, 'marker' => false !== strpos( $bytes, 'GPSMARKER' ), 'exif' => false !== strpos( $bytes, "Exif\0" ), 'max' => max( $size[0], $size[1] ) );
};
add_action( 'mediasmith_analysis_image', $spy );
delete_post_meta( $eid2, '_mediasmith_suggestion' );
$check( false !== strpos( file_get_contents( $orig_file ), 'GPSMARKER' ), 'fixture has GPS marker' );
$d = MediaSmith_AI::describe_attachment( $eid2 );
remove_action( 'mediasmith_analysis_image', $spy );
$check( ! is_wp_error( $d ) && 1 === count( $sent ), 'describe ran on a copy' );
$check( $sent && ! $sent[0]['marker'] && ! $sent[0]['exif'], 'copy has no EXIF/GPS' );
$check( $sent && $sent[0]['max'] <= 768, 'copy downscaled to 768px max (' . ( $sent ? $sent[0]['max'] : 0 ) . ')' );
$check( $sent && ! file_exists( $sent[0]['path'] ), 'temporary copy deleted' );
$check( md5_file( $orig_file ) === $orig_md5, 'original file unchanged' );

// Consent gate: no consent, no HTTP request.
$saved_consent = get_option( 'mediasmith_consent' );
delete_option( 'mediasmith_consent' );
$http = 0;
$fake = function ( $pre, $args, $url ) use ( &$http ) {
	if ( false !== strpos( $url, 'api.x.ai' ) ) {
		++$http;
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => 'A tidy test description for this page.' ) ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
};
add_filter( 'pre_http_request', $fake, 10, 3 );
$xai = new MediaSmith_Provider_XAI( 'test-not-a-key', 'grok-4.7' );
$r   = $xai->meta_description( 'T', 'Body', array() );
$check( is_wp_error( $r ) && 'mediasmith_consent' === $r->get_error_code() && 0 === $http, 'no consent: refused, zero HTTP calls' );
$check( ! MediaSmith_Settings::has_consent(), 'has_consent false without option' );
MediaSmith_Settings::grant_consent( get_current_user_id() );
$r = $xai->meta_description( 'T', 'Body', array() );
$check( ! is_wp_error( $r ) && 1 === $http, 'with consent: request allowed' );
remove_filter( 'pre_http_request', $fake, 10 );
MediaSmith_Settings::sanitize( array( 'consent_shown' => 1 ) );
$check( ! get_option( 'mediasmith_consent' ), 'unticking consent in the form withdraws it' );
MediaSmith_Settings::sanitize( array( 'model' => 'grok-4.7' ) );
MediaSmith_Settings::grant_consent( 1 );
MediaSmith_Settings::sanitize( array( 'model' => 'grok-4.7' ) );
$check( (bool) get_option( 'mediasmith_consent' ), 'other settings saves keep consent' );
$check( 'grok-4.3' === MediaSmith_Settings::defaults()['model'], 'default model is grok-4.3' );
$saved_settings = get_option( MediaSmith_Settings::OPTION );
delete_option( MediaSmith_Settings::OPTION );
$check( 'grok-4.3' === MediaSmith_Settings::get( 'model' ), 'fresh install uses grok-4.3' );
update_option( MediaSmith_Settings::OPTION, array( 'site_context' => 'Acme' ), false );
$check( 'grok-4.3' === MediaSmith_Settings::get( 'model' ), 'saved settings without a model key use the new default' );
update_option( MediaSmith_Settings::OPTION, array( 'model' => 'grok-4.7', 'site_context' => 'Acme' ), false );
$check( 'grok-4.7' === MediaSmith_Settings::get( 'model' ), 'explicitly saved model is left untouched' );
if ( $saved_settings ) {
	update_option( MediaSmith_Settings::OPTION, $saved_settings, false );
} else {
	delete_option( MediaSmith_Settings::OPTION );
}
if ( $saved_consent ) {
	update_option( 'mediasmith_consent', $saved_consent, false );
} else {
	delete_option( 'mediasmith_consent' );
}

// Undo only via POST.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['log']               = 1;
add_filter( 'wp_die_handler', $throw_die );
$caught = '';
try {
	MediaSmith_Admin::handle_undo();
} catch ( Exception $ex ) {
	$caught = $ex->getMessage();
}
remove_filter( 'wp_die_handler', $throw_die );
$check( 'die:405' === $caught, 'GET undo rejected (' . $caught . ')' );

// Item 18: overwrite-all meta needs the typed confirmation.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = array( 'ms_action' => 'meta', 'overwrite' => '1', 'scope' => 'all', '_wpnonce' => wp_create_nonce( 'mediasmith_bulk' ), '_wp_http_referer' => '/wp-admin/upload.php?page=mediasmith' );
$before = count( MediaSmith_Queue::items() );
add_filter( 'wp_redirect', $throw_redirect );
try {
	MediaSmith_Admin::handle_bulk();
} catch ( Exception $ex ) {
	$caught = $ex->getMessage();
}
remove_filter( 'wp_redirect', $throw_redirect );
$notice = get_transient( 'mediasmith_notice_' . get_current_user_id() );
$check( count( MediaSmith_Queue::items() ) === $before && $notice && false !== strpos( $notice['message'], 'OVERWRITE' ), 'overwrite-all meta blocked without typed OVERWRITE' );
delete_transient( 'mediasmith_notice_' . get_current_user_id() );
$_POST = $_REQUEST = array();

// Redirects: one row per old path, read-only cached lookup.
global $wpdb;
$rt = MediaSmith_DB::redirects_table();
MediaSmith_Redirects::add( array( array( '/wp-content/uploads/dup-old.jpg', '/wp-content/uploads/dup-a.jpg' ) ), 0, 0 );
MediaSmith_Redirects::add( array( array( '/wp-content/uploads/dup-old.jpg', '/wp-content/uploads/dup-b.jpg' ) ), 0, 0 );
$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rt} WHERE old_hash = %s", md5( '/wp-content/uploads/dup-old.jpg' ) ) );
$check( 1 === $rows, 'unique old path (one row)' );
$check( '/wp-content/uploads/dup-b.jpg' === MediaSmith_Redirects::lookup( '/wp-content/uploads/dup-old.jpg' ), 'newest redirect wins' );
$queries_before = $wpdb->num_queries;
MediaSmith_Redirects::lookup( '/wp-content/uploads/dup-old.jpg' );
$check( $wpdb->num_queries === $queries_before, 'second lookup served from cache (no query)' );
$check( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$rt} WHERE old_hash = %s", md5( '/wp-content/uploads/dup-old.jpg' ) ) ), 'lookup does not write' );
$dupe = false;
$wpdb->suppress_errors( true );
$dupe = $wpdb->insert( $rt, array( 'old_path' => '/wp-content/uploads/dup-old.jpg', 'old_hash' => md5( '/wp-content/uploads/dup-old.jpg' ), 'new_path' => '/x.jpg' ) );
$wpdb->suppress_errors( false );
$check( false === $dupe, 'database rejects duplicate old path' );
$wpdb->delete( $rt, array( 'old_hash' => md5( '/wp-content/uploads/dup-old.jpg' ) ) );
MediaSmith_Redirects::flush();

// Crash-safe journal: die after files moved and references updated, then recover.
foreach ( array( 'file', 'references_updated' ) as $crash_at ) {
	$ctmp = wp_tempnam( 'c.jpg' );
	$img( $ctmp, array( 200, 200, 30 ) );
	$cid      = media_handle_sideload( array( 'name' => 'DSC_' . wp_rand( 1000, 9999 ) . '.JPG', 'tmp_name' => $ctmp ), $parent );
	$c_url    = wp_get_attachment_url( $cid );
	$c_file   = get_attached_file( $cid );
	$c_att    = get_post_meta( $cid, '_wp_attached_file', true );
	$c_post   = wp_insert_post( array( 'post_title' => 'Crash ref', 'post_status' => 'publish', 'post_content' => '<img src="' . $c_url . '">' ) );
	$c_title  = get_the_title( $cid );
	$crash    = function ( $step ) use ( $crash_at ) {
		if ( $step === $crash_at ) {
			throw new Exception( 'simulated crash at ' . $step );
		}
	};
	add_action( 'mediasmith_rename_step', $crash );
	$msg = '';
	try {
		MediaSmith_Renamer::rename( $cid );
	} catch ( Exception $ex ) {
		$msg = $ex->getMessage();
	}
	remove_action( 'mediasmith_rename_step', $crash );
	$pending = MediaSmith_DB::pending_logs( 0 );
	$check( '' !== $msg && 1 === count( $pending ), "crash at {$crash_at}: journal entry pending" );
	$check( ! file_exists( $c_file ) || 'file' === $crash_at, "crash at {$crash_at}: state is broken before recovery" );
	$res = MediaSmith_Renamer::recover_all( 0 );
	clean_post_cache( $cid );
	clean_post_cache( $c_post );
	$check( 1 === $res['recovered'] && ! $res['failed'], "crash at {$crash_at}: recovered" );
	$check( file_exists( $c_file ) && get_post_meta( $cid, '_wp_attached_file', true ) === $c_att, "crash at {$crash_at}: file and record restored" );
	$check( false !== strpos( get_post_field( 'post_content', $c_post ), $c_url ), "crash at {$crash_at}: references restored" );
	$check( null === MediaSmith_Redirects::lookup( wp_parse_url( $c_url, PHP_URL_PATH ) ), "crash at {$crash_at}: no redirect left" );
	$check( get_the_title( $cid ) === $c_title, "crash at {$crash_at}: title restored" );
	$log = MediaSmith_DB::get_log( (int) $pending[ array_key_first( $pending ) ]->id );
	$check( 'recovered' === $log->status && 1 === (int) $log->reverted, "crash at {$crash_at}: journal marked recovered" );
	$sizes_ok = true;
	foreach ( (array) wp_get_attachment_metadata( $cid )['sizes'] as $sz ) {
		$sizes_ok = $sizes_ok && file_exists( path_join( dirname( $c_file ), $sz['file'] ) );
	}
	$check( $sizes_ok, "crash at {$crash_at}: every size file back" );
	// A normal rename still works afterwards.
	$again = MediaSmith_Renamer::rename( $cid );
	$check( ! is_wp_error( $again ) && 'done' === MediaSmith_DB::get_log( $again['log_id'] )->status, "crash at {$crash_at}: later rename completes (status done)" );
	MediaSmith_Renamer::revert( $again['log_id'] );
	wp_delete_post( $c_post, true );
}


// ---- Group B: editor UX, purge, progress, backoff --------------------------

$editor_role = get_role( 'editor' );
$check( $editor_role && $editor_role->has_cap( 'mediasmith_generate' ), 'editors get mediasmith_generate' );
$ed = wp_insert_user( array( 'user_login' => 'ms_editor_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$sub = wp_insert_user( array( 'user_login' => 'ms_sub_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$btmp = wp_tempnam( 'b.jpg' );
$img( $btmp, array( 50, 160, 90 ) );
$bid = media_handle_sideload( array( 'name' => 'IMG_5555.JPG', 'tmp_name' => $btmp ), $parent );
$rest = function ( $method, $route ) {
	$req = new WP_REST_Request( $method, '/mediasmith/v1' . $route );
	return rest_do_request( $req );
};
wp_set_current_user( $ed );
$r = $rest( 'POST', '/attachments/' . $bid . '/alt' );
$check( 200 === $r->get_status() && '' !== $r->get_data()['alt'], 'editor can generate alt via REST' );
$r = $rest( 'POST', '/attachments/' . $bid . '/rename' );
$check( in_array( $r->get_status(), array( 401, 403 ), true ), 'editor cannot rename (' . $r->get_status() . ')' );
$r = $rest( 'GET', '/queue' );
$check( 200 === $r->get_status() && isset( $r->get_data()['waiting'], $r->get_data()['next_run'], $r->get_data()['stale'] ), 'editor can read queue progress' );
$check( ! MediaSmith_Plugin::current_user_can(), 'editor has no manage_options' );
wp_set_current_user( $sub );
$r = $rest( 'POST', '/attachments/' . $bid . '/alt' );
$check( in_array( $r->get_status(), array( 401, 403 ), true ), 'subscriber refused' );
wp_set_current_user( $admin ? $admin[0]->ID : 1 );
$r = $rest( 'POST', '/attachments/' . $bid . '/exclude' );
$check( 200 === $r->get_status() && MediaSmith_Settings::is_excluded( $bid ), 'exclude via REST' );
$r = $rest( 'POST', '/attachments/' . $bid . '/include' );
$check( 200 === $r->get_status() && ! MediaSmith_Settings::is_excluded( $bid ), 'include via REST' );
$check( false !== strpos( MediaSmith_Admin::action_buttons( $bid ), 'data-task="rename"' ), 'admin sees rename button' );
$fields = MediaSmith_Admin::action_field( array(), get_post( $bid ) );
$check( isset( $fields['mediasmith_actions'] ), 'buttons in attachment edit/modal fields' );
$rows = MediaSmith_Admin::row_actions( array(), get_post( $bid ) );
$check( isset( $rows['mediasmith_0'], $rows['mediasmith_1'] ) && false !== strpos( $rows['mediasmith_0'], 'data-task="alt"' ) && false !== strpos( end( $rows ), 'mediasmith-action-status' ), 'list row actions (separate links)' );

// Purge: LiteSpeed hooks, Cloudflare by URL, and the action for others.
$bref = wp_insert_post( array( 'post_title' => 'Purge ref', 'post_status' => 'publish', 'post_content' => '<img src="' . wp_get_attachment_url( $bid ) . '">' ) );
$b_old = wp_get_attachment_url( $bid );
if ( ! defined( 'LSCWP_V' ) ) {
	define( 'LSCWP_V', 'test' );
}
$ls_urls = array();
$ls_posts = array();
$cf_calls = array();
$purged  = array();
add_action( 'litespeed_purge_url', function ( $u ) use ( &$ls_urls ) { $ls_urls[] = $u; } );
add_action( 'litespeed_purge_post', function ( $p ) use ( &$ls_posts ) { $ls_posts[] = $p; } );
add_action( 'mediasmith_purge_urls', function ( $u ) use ( &$purged ) { $purged = $u; } );
MediaSmith_Settings::set( 'cf_zone', str_repeat( 'a', 32 ) );
update_option( 'mediasmith_cf_token', 'test-cf-token', false );
$cf = function ( $pre, $args, $url ) use ( &$cf_calls ) {
	if ( false !== strpos( $url, 'api.cloudflare.com' ) ) {
		$cf_calls[] = array( 'url' => $url, 'files' => json_decode( $args['body'], true )['files'], 'auth' => $args['headers']['Authorization'] );
		return array( 'headers' => array(), 'body' => '{"success":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
};
add_filter( 'pre_http_request', $cf, 10, 3 );
$br = MediaSmith_Renamer::rename( $bid, true );
$check( ! is_wp_error( $br ), 'rename for purge test' );
$check( in_array( $b_old, $purged, true ) && in_array( wp_get_attachment_url( $bid ), $purged, true ), 'purge list has old and new file URLs' );
$check( in_array( get_permalink( $bref ), $purged, true ), 'purge list has the page that references the image' );
$check( in_array( $b_old, $ls_urls, true ) && in_array( $bref, $ls_posts, true ), 'LiteSpeed purge hooks fired' );
$check( 1 <= count( $cf_calls ) && in_array( $b_old, $cf_calls[0]['files'], true ) && 'Bearer test-cf-token' === $cf_calls[0]['auth'] && false !== strpos( $cf_calls[0]['url'], '/zones/' . str_repeat( 'a', 32 ) . '/purge_cache' ), 'Cloudflare purge by URL' );
$max_chunk = 0;
foreach ( $cf_calls as $c ) {
	$max_chunk = max( $max_chunk, count( $c['files'] ) );
}
$check( $max_chunk <= 30, 'Cloudflare chunks of 30 or fewer' );
$big = array();
for ( $i = 0; $i < 65; $i++ ) {
	$big[] = home_url( '/x' . $i . '.jpg' );
}
$cf_calls = array();
$check( 'ok' === MediaSmith_Purge::cloudflare_purge( $big ) && 3 === count( $cf_calls ), '65 URLs sent in 3 requests' );
$cf_calls = array();
$purged   = array();
MediaSmith_Renamer::revert( $br['log_id'] );
$check( in_array( $b_old, $purged, true ) && count( $cf_calls ) >= 1, 'purge after undo too' );
remove_filter( 'pre_http_request', $cf, 10 );
delete_option( 'mediasmith_cf_token' );
MediaSmith_Settings::set( 'cf_zone', '' );
$check( 'test-cf-token' !== get_option( 'mediasmith_cf_token' ), 'test token removed' );
wp_delete_post( $bref, true );

// Common cache plugins: public functions, full-cache fallback, metadata, hint.
$GLOBALS['ms_cache_calls'] = array();
if ( ! function_exists( 'rocket_clean_files' ) ) {
	function rocket_clean_files( $u ) { $GLOBALS['ms_cache_calls']['rocket_files'][] = $u; }
}
if ( ! function_exists( 'w3tc_flush_url' ) ) {
	function w3tc_flush_url( $u ) { $GLOBALS['ms_cache_calls']['w3tc_url'][] = $u; }
}
if ( ! function_exists( 'w3tc_flush_post' ) ) {
	function w3tc_flush_post( $id ) { $GLOBALS['ms_cache_calls']['w3tc_post'][] = $id; }
}
if ( ! function_exists( 'wpsc_delete_url_cache' ) ) {
	function wpsc_delete_url_cache( $u ) { $GLOBALS['ms_cache_calls']['wpsc_url'][] = $u; }
}
if ( ! function_exists( 'sg_cachepress_purge_cache' ) ) {
	function sg_cachepress_purge_cache( $u = null ) { $GLOBALS['ms_cache_calls']['sg'][] = $u; }
}
if ( ! function_exists( 'wpfc_clear_cache_by_url' ) ) {
	function wpfc_clear_cache_by_url( $u ) { $GLOBALS['ms_cache_calls']['wpfc_url'][] = $u; }
}
if ( ! function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
	function wpfc_clear_post_cache_by_id( $id ) { $GLOBALS['ms_cache_calls']['wpfc_post'][] = $id; }
}
if ( ! function_exists( 'rocket_clean_domain' ) ) {
	function rocket_clean_domain() { $GLOBALS['ms_cache_calls']['rocket_domain'][] = 1; }
}
if ( ! function_exists( 'wpfc_clear_all_cache' ) ) {
	function wpfc_clear_all_cache() { $GLOBALS['ms_cache_calls']['wpfc_all'][] = 1; }
}
$found = MediaSmith_Purge::detected();
$check( isset( $found['litespeed'], $found['wp_rocket'], $found['w3tc'], $found['super_cache'], $found['siteground'], $found['wpfc'] ), 'common cache plugins detected from public functions' );
$check( ! isset( $found['hostinger'] ) && ! isset( $found['breeze'] ), 'Hostinger and Breeze stay inactive without their classes' );
$cache_action = array();
add_action( 'mediasmith_purge_cache', function ( $u, $p, $c, $d ) use ( &$cache_action ) { $cache_action = array( $u, $p, $c, $d ); }, 10, 4 );
$GLOBALS['ms_cache_calls'] = array();
$sample_urls = array( home_url( '/sample.jpg' ), get_permalink( $bid ) );
$sample_posts = array( (int) $bid );
MediaSmith_Purge::purge( $sample_urls, $sample_posts, 'rename' );
$check( $sample_urls === ( $GLOBALS['ms_cache_calls']['rocket_files'][0] ?? null ), 'WP Rocket rocket_clean_files got the URLs' );
$check( in_array( $sample_urls[0], $GLOBALS['ms_cache_calls']['w3tc_url'] ?? array(), true ) && in_array( $bid, $GLOBALS['ms_cache_calls']['w3tc_post'] ?? array(), true ), 'W3 Total Cache flushed URL and post' );
$check( in_array( $sample_urls[0], $GLOBALS['ms_cache_calls']['wpsc_url'] ?? array(), true ), 'WP Super Cache wpsc_delete_url_cache' );
$check( in_array( $sample_urls[0], $GLOBALS['ms_cache_calls']['sg'] ?? array(), true ), 'SiteGround Optimizer purged by URL' );
$check( in_array( $sample_urls[0], $GLOBALS['ms_cache_calls']['wpfc_url'] ?? array(), true ) && in_array( $bid, $GLOBALS['ms_cache_calls']['wpfc_post'] ?? array(), true ), 'WP Fastest Cache purged URL and post' );
$check( isset( $cache_action[2], $cache_action[3]['wp_rocket'] ) && 'rename' === $cache_action[2], 'mediasmith_purge_cache action fired with context' );
$check( empty( $GLOBALS['ms_cache_calls']['rocket_domain'] ) && empty( $GLOBALS['ms_cache_calls']['wpfc_all'] ), 'full-cache helpers skipped when per-URL exists' );
delete_transient( MediaSmith_Purge::HINT_TRANSIENT );

// Full-cache fallback when only a domain/all helper exists (hide the per-URL functions via a dummy detected list + direct calls).
$GLOBALS['ms_cache_calls'] = array();
MediaSmith_Purge::purge_wp_rocket( array(), array() );
MediaSmith_Purge::purge_wpfc( array(), array() );
$check( empty( $GLOBALS['ms_cache_calls']['rocket_domain'] ) && empty( $GLOBALS['ms_cache_calls']['wpfc_all'] ), 'full flush not used when URL/post helpers exist even with empty lists' );

$meta_purged = array();
$meta_ctx    = '';
add_action( 'mediasmith_purge_cache', function ( $u, $p, $c ) use ( &$meta_purged, &$meta_ctx ) { $meta_purged = $u; $meta_ctx = $c; }, 10, 3 );
$mparent = wp_insert_post( array( 'post_title' => 'Cache parent', 'post_status' => 'publish', 'post_content' => 'body' ) );
wp_update_post( array( 'ID' => $bid, 'post_parent' => $mparent ) );
MediaSmith_Settings::grant_consent( 1 );
$applied = MediaSmith_Metadata::apply_alt( $bid, true );
$check( ! is_wp_error( $applied ) && is_array( $applied ), 'alt apply for metadata purge' );
$check( 'metadata' === $meta_ctx && ( in_array( get_permalink( $bid ), $meta_purged, true ) || in_array( get_permalink( $mparent ), $meta_purged, true ) ), 'metadata change purges the attachment or parent page' );
wp_update_post( array( 'ID' => $bid, 'post_parent' => 0 ) );
wp_delete_post( $mparent, true );

add_filter( 'mediasmith_detected_caches', '__return_empty_array' );
remove_all_actions( 'mediasmith_purge_urls' );
remove_all_actions( 'mediasmith_purge_cache' );
delete_transient( MediaSmith_Purge::HINT_TRANSIENT );
MediaSmith_Purge::purge( array( home_url( '/hint.jpg' ) ), array(), 'rename' );
$check( (bool) get_transient( MediaSmith_Purge::HINT_TRANSIENT ), 'rename with no cache sets a clear-cache notice' );
delete_transient( MediaSmith_Purge::HINT_TRANSIENT );
MediaSmith_Purge::purge( array( home_url( '/hint.jpg' ) ), array(), 'metadata' );
$check( ! get_transient( MediaSmith_Purge::HINT_TRANSIENT ), 'metadata change does not set the rename notice' );
remove_filter( 'mediasmith_detected_caches', '__return_empty_array' );
ob_start();
set_transient( MediaSmith_Purge::HINT_TRANSIENT, 1, DAY_IN_SECONDS );
MediaSmith_Admin::notices();
$hint_html = ob_get_clean();
$check( false !== strpos( $hint_html, 'No supported page cache' ) && ! get_transient( MediaSmith_Purge::HINT_TRANSIENT ), 'admin notice suggests a cache clear and is shown once' );

// Backoff: 429 with Retry-After, then success.
MediaSmith_Settings::grant_consent( 1 );
$calls  = 0;
$delays = array();
$flaky  = function ( $pre, $args, $url ) use ( &$calls ) {
	if ( false === strpos( $url, 'api.x.ai' ) ) {
		return $pre;
	}
	++$calls;
	if ( $calls < 3 ) {
		return array( 'headers' => array( 'retry-after' => '7' ), 'body' => '{"error":"slow down"}', 'response' => array( 'code' => 429, 'message' => 'Too Many Requests' ), 'cookies' => array(), 'filename' => null );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => 'Fine.' ) ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
$rec = function ( $d ) use ( &$delays ) {
	$delays[] = $d;
	return 0;
};
add_filter( 'pre_http_request', $flaky, 10, 3 );
add_filter( 'mediasmith_retry_delay', $rec );
$r = ( new MediaSmith_Provider_XAI( 'test-not-a-key', 'grok-4.7' ) )->meta_description( 'T', 'B', array() );
$check( 'Fine.' === $r && 3 === $calls, 'retried 429 twice then succeeded' );
$check( array( 7, 7 ) === $delays, 'honoured Retry-After (' . implode( ',', $delays ) . ')' );
remove_filter( 'pre_http_request', $flaky, 10 );
$calls  = 0;
$delays = array();
$down   = function ( $pre, $args, $url ) use ( &$calls ) {
	if ( false === strpos( $url, 'api.x.ai' ) ) {
		return $pre;
	}
	++$calls;
	return array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 503, 'message' => 'Unavailable' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $down, 10, 3 );
$r = ( new MediaSmith_Provider_XAI( 'test-not-a-key', 'grok-4.7' ) )->meta_description( 'T', 'B', array() );
$check( is_wp_error( $r ) && 'mediasmith_api_unavailable' === $r->get_error_code() && 3 === $calls, '503: three tries then gives up' );
$check( array( 1, 2 ) === $delays, 'exponential backoff 1s, 2s (' . implode( ',', $delays ) . ')' );
remove_filter( 'pre_http_request', $down, 10 );
remove_filter( 'mediasmith_retry_delay', $rec );
if ( $saved_consent ) {
	update_option( 'mediasmith_consent', $saved_consent, false );
} else {
	delete_option( 'mediasmith_consent' );
}

// Queue pauses and keeps the item on a rate limit.
class MediaSmith_Smoke_Limited_Provider implements MediaSmith_Provider {
	public function describe_image( $file, array $context ) {
		return new WP_Error( 'mediasmith_rate_limited', 'slow down', array( 'retry_after' => 120 ) );
	}
	public function meta_description( $title, $text, array $context ) {
		return new WP_Error( 'mediasmith_rate_limited', 'slow down', array( 'retry_after' => 120 ) );
	}
}
MediaSmith_Queue::clear();
update_option( MediaSmith_Queue::STATUS, array(), false );
delete_post_meta( $eid2, '_mediasmith_suggestion' );
delete_post_meta( $eid2, '_wp_attachment_image_alt' );
MediaSmith_AI::set_provider( new MediaSmith_Smoke_Limited_Provider() );
MediaSmith_Queue::enqueue( array( $eid2 ), array( 'alt' ) );
$n  = MediaSmith_Queue::process();
$st = MediaSmith_Queue::status();
$check( 0 === $n && 1 === count( MediaSmith_Queue::items() ) && 0 === (int) $st['failed'], 'rate-limited item kept in queue, not failed' );
$check( $st['paused_until'] >= time() + 100, 'queue paused for Retry-After' );
MediaSmith_AI::set_provider( null );
MediaSmith_Queue::clear();
update_option( MediaSmith_Queue::STATUS, array(), false );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $ed );
wp_delete_user( $sub );


// ---- Group C: cost and quality ---------------------------------------------

// Usage and cost.
delete_option( 'mediasmith_usage' );
$sample = array( 'prompt_tokens' => 1561, 'completion_tokens' => 134, 'prompt_tokens_details' => array( 'image_tokens' => 178, 'cached_tokens' => 1152 ), 'completion_tokens_details' => array( 'reasoning_tokens' => 87 ), 'cost_in_usd_ticks' => 27200000 );
$check( abs( MediaSmith_Usage::cost( 'grok-4.7', $sample ) - 0.00272 ) < 1e-9, 'cost from API ticks' );
unset( $sample['cost_in_usd_ticks'] );
$check( abs( MediaSmith_Usage::cost( 'grok-4.7', $sample ) - 0.00272 ) < 1e-6, 'cost from price table matches API (' . MediaSmith_Usage::cost( 'grok-4.7', $sample ) . ')' );

// Structured output, reasoning effort, detail and usage logging in the real provider (HTTP faked).
MediaSmith_Settings::grant_consent( 1 );
$bodies = array();
$mode   = 'ok';
$api    = function ( $pre, $args, $url ) use ( &$bodies, &$mode ) {
	if ( false === strpos( $url, 'api.x.ai' ) ) {
		return $pre;
	}
	$body     = json_decode( $args['body'], true );
	$bodies[] = $body;
	if ( 'schema400' === $mode && isset( $body['response_format'] ) ) {
		return array( 'headers' => array(), 'body' => '{"error":"Invalid response_format for this model"}', 'response' => array( 'code' => 400, 'message' => 'Bad Request' ), 'cookies' => array(), 'filename' => null );
	}
	$content = wp_json_encode( array( 'alt' => 'Red strawberries in black trays', 'title' => 'Strawberries', 'caption' => 'c', 'description' => 'd', 'filename' => 'red-strawberries-black-trays' ) );
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $content ) ) ), 'usage' => array( 'prompt_tokens' => 500, 'completion_tokens' => 80, 'prompt_tokens_details' => array( 'image_tokens' => 178, 'cached_tokens' => 0 ), 'completion_tokens_details' => array( 'reasoning_tokens' => 0 ), 'cost_in_usd_ticks' => 7500000 ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $api, 10, 3 );
$copy = MediaSmith_AI::prepare_image( get_attached_file( $eid2 ) );
$x47  = new MediaSmith_Provider_XAI( 'test-not-a-key', 'grok-4.7', array( 'detail' => 'low', 'reasoning' => 'auto' ) );
$out  = $x47->describe_image( $copy, array( 'language' => 'German (Germany) [de_DE]', 'focus_keyword' => 'kitchen remodel', 'parent_title' => 'Kitchen' ) );
$b    = $bodies[0];
$check( is_array( $out ) && 'red-strawberries-black-trays' === $out['filename'], 'structured JSON parsed' );
$check( isset( $b['response_format']['json_schema']['schema']['required'] ) && 5 === count( $b['response_format']['json_schema']['schema']['required'] ) && false === $b['response_format']['json_schema']['schema']['additionalProperties'], 'json_schema sent (strict, 5 required keys)' );
$check( 'low' === $b['reasoning_effort'] && 'low' === $b['messages'][1]['content'][0]['image_url']['detail'], 'grok-4.7: reasoning low, detail low' );
$txt = $b['messages'][1]['content'][1]['text'];
$check( false !== strpos( $txt, 'German' ) && false !== strpos( $txt, 'kitchen remodel' ), 'prompt has language and focus keyword' );
$bodies = array();
( new MediaSmith_Provider_XAI( 'test-not-a-key', 'grok-4.3', array( 'detail' => 'high' ) ) )->describe_image( $copy, array() );
$check( 'none' === $bodies[0]['reasoning_effort'] && 'high' === $bodies[0]['messages'][1]['content'][0]['image_url']['detail'], 'grok-4.3: reasoning none, detail high' );
$u = MediaSmith_Usage::get();
$check( 2 === (int) $u['kinds']['describe']['calls'] && isset( $u['models']['grok-4.3'] ) && abs( MediaSmith_Usage::cost_per_image() - 0.00075 ) < 1e-9, 'usage logged per call (cost per image ' . MediaSmith_Usage::cost_per_image() . ')' );
$check( false === strpos( wp_json_encode( $u ), 'test-not-a-key' ), 'usage log never holds the key' );
$mode   = 'schema400';
$bodies = array();
delete_transient( 'mediasmith_no_schema_' . md5( 'grok-4.7' ) );
$out = $x47->describe_image( $copy, array() );
$check( is_array( $out ) && 2 === count( $bodies ) && ! isset( $bodies[1]['response_format'] ), 'falls back to plain JSON when schema is rejected' );
delete_transient( 'mediasmith_no_schema_' . md5( 'grok-4.7' ) );
wp_delete_file( $copy );
remove_filter( 'pre_http_request', $api, 10 );
delete_option( 'mediasmith_usage' );
if ( $saved_consent ) {
	update_option( 'mediasmith_consent', $saved_consent, false );
} else {
	delete_option( 'mediasmith_consent' );
}

// Site language, focus keyword and parent title reach the provider; cache keyed by settings.
class MediaSmith_Smoke_Spy_Provider extends MediaSmith_Provider_Mock {
	public static $ctx = array();
	public function describe_image( $file, array $context ) {
		self::$ctx = $context;
		return parent::describe_image( $file, $context );
	}
}
add_filter( 'mediasmith_locale', function () { return 'de_DE'; } );
update_post_meta( $parent, 'rank_math_focus_keyword', 'kuechenrenovierung,kueche' );
MediaSmith_AI::set_provider( new MediaSmith_Smoke_Spy_Provider() );
MediaSmith_Settings::set( 'model', 'grok-4.7' );
MediaSmith_Settings::set( 'analysis_max', 768 );
delete_post_meta( $eid2, '_mediasmith_suggestion' );
MediaSmith_Provider_Mock::$calls = 0;
MediaSmith_AI::describe_attachment( $eid2 );
$ctx = MediaSmith_Smoke_Spy_Provider::$ctx;
$check( false !== strpos( $ctx['language'], 'de_DE' ) && 'kuechenrenovierung' === $ctx['focus_keyword'] && 'Smoke Test Kitchen Remodel' === $ctx['parent_title'], 'context: language, first focus keyword, parent title' );
MediaSmith_AI::describe_attachment( $eid2 );
$check( 1 === MediaSmith_Provider_Mock::$calls, 'second describe served from cache' );
MediaSmith_Settings::set( 'model', 'grok-4.3' );
MediaSmith_AI::describe_attachment( $eid2 );
$check( 2 === MediaSmith_Provider_Mock::$calls, 'model change invalidates cache' );
MediaSmith_Settings::set( 'analysis_max', 512 );
MediaSmith_AI::describe_attachment( $eid2 );
$check( 3 === MediaSmith_Provider_Mock::$calls, 'analysis size change invalidates cache' );
MediaSmith_Settings::set( 'model', 'grok-4.7' );
MediaSmith_Settings::set( 'analysis_max', 768 );
remove_all_filters( 'mediasmith_locale' );
delete_post_meta( $parent, 'rank_math_focus_keyword' );
MediaSmith_AI::set_provider( null );
$check( null === MediaSmith_AI::cached_suggestion( $eid2 ), 'stale suggestion not reused after settings change' );

// Messy filter: one SQL query, same answer as the slow per-image scan.
$slow = array();
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC' ) ) as $aid ) {
	if ( ! MediaSmith_Paths::is_raster( $aid ) || MediaSmith_Settings::is_excluded( $aid ) ) {
		continue;
	}
	$info = MediaSmith_Renamer::files( $aid );
	if ( MediaSmith_Filename::needs_rename( $info['original'] ) ) {
		$slow[] = (int) $aid;
	}
}
$fast = MediaSmith_Admin::messy_ids();
sort( $slow );
sort( $fast );
$check( $slow === $fast, 'messy SQL matches per-image scan (' . count( $fast ) . ' images)' );
$q0 = $wpdb->num_queries;
MediaSmith_Admin::messy_ids();
$check( 1 === $wpdb->num_queries - $q0, 'messy filter uses one query' );

// Reference scan uses full paths: a same-named file in another folder is not touched.
$ltmp = wp_tempnam( 'l.png' );
$lim  = imagecreatetruecolor( 300, 200 );
imagepng( $lim, $ltmp );
$lid       = media_handle_sideload( array( 'name' => 'IMG_1.png', 'tmp_name' => $ltmp ), $parent );
$lname     = basename( get_attached_file( $lid ) );
$other     = wp_insert_post( array( 'post_title' => 'Other folder', 'post_status' => 'publish', 'post_content' => '<img src="/wp-content/uploads/1999/01/' . $lname . '">' ) );
$lr        = MediaSmith_Renamer::rename( $lid, true );
$lt        = MediaSmith_DB::get_log( $lr['log_id'] )->data['touched'];
$touched_other = false;
foreach ( $lt as $t ) {
	$touched_other = $touched_other || ( 'post' === $t['type'] && $other === $t['id'] );
}
$check( ! is_wp_error( $lr ) && ! $touched_other && false !== strpos( get_post_field( 'post_content', $other ), '1999/01/' . $lname ), 'same basename in another folder untouched' );
MediaSmith_Renamer::revert( $lr['log_id'] );
wp_delete_post( $other, true );


// ---- Group D: P0 safety fixes --------------------------------------------

// A rename never overwrites: when every candidate name is taken it refuses.
$ctmp = wp_tempnam( 'c.jpg' );
$img( $ctmp, array( 10, 120, 200 ) );
$cid2  = media_handle_sideload( array( 'name' => 'IMG_4242.jpg', 'tmp_name' => $ctmp ), $parent );
$cplan = MediaSmith_Renamer::plan( $cid2, true );
$cdir  = dirname( get_attached_file( $cid2 ) );
$cstem = pathinfo( $cplan['new_name'], PATHINFO_FILENAME );
file_put_contents( $cdir . '/' . $cstem . '.jpg', 'victim' );
for ( $i = 2; $i <= 200; $i++ ) {
	file_put_contents( $cdir . '/' . $cstem . '-' . $i . '.jpg', 'x' );
}
$cr = MediaSmith_Renamer::rename( $cid2, true );
$check( is_wp_error( $cr ) && 'mediasmith_no_free_name' === $cr->get_error_code(), 'all names taken: rename refuses instead of overwriting' );
$check( 'victim' === file_get_contents( $cdir . '/' . $cstem . '.jpg' ) && file_exists( get_attached_file( $cid2 ) ), 'existing file untouched after refused rename' );
for ( $i = 1; $i <= 200; $i++ ) {
	wp_delete_file( $cdir . '/' . $cstem . ( $i > 1 ? '-' . $i : '' ) . '.jpg' );
}

// Slug and GUID follow a filename-derived rename, and undo restores them.
$stmp = wp_tempnam( 's.jpg' );
$img( $stmp, array( 200, 120, 10 ) );
$sid2 = media_handle_sideload( array( 'name' => 'Jane Doe Patient.jpg', 'tmp_name' => $stmp ), $parent );
$old_slug = get_post_field( 'post_name', $sid2 );
$sr = MediaSmith_Renamer::rename( $sid2 );
$new_slug = get_post_field( 'post_name', $sid2 );
$check( ! is_wp_error( $sr ) && 'jane-doe-patient' === $old_slug && $new_slug !== $old_slug && false === strpos( $new_slug, 'jane' ), 'attachment slug follows rename (' . $old_slug . ' -> ' . $new_slug . ')' );
$check( false === strpos( get_post_field( 'guid', $sid2 ), 'Jane' ), 'GUID no longer holds the old name' );
MediaSmith_Renamer::revert( $sr['log_id'] );
$check( get_post_field( 'post_name', $sid2 ) === $old_slug, 'undo restores the slug' );

// Alt/meta undo refuses to clobber a later hand edit.
delete_post_meta( $sid2, '_wp_attachment_image_alt' );
MediaSmith_Metadata::apply_alt( $sid2, true );
$alt_log = MediaSmith_DB::latest_log_id( $sid2, 'alt' );
$written = get_post_meta( $sid2, '_wp_attachment_image_alt', true );
update_post_meta( $sid2, '_wp_attachment_image_alt', 'Hand edited later' );
$ur = MediaSmith_Metadata::revert( $alt_log );
$check( is_wp_error( $ur ) && 'mediasmith_changed' === $ur->get_error_code() && 'Hand edited later' === get_post_meta( $sid2, '_wp_attachment_image_alt', true ), 'alt undo stops instead of clobbering a hand edit' );
update_post_meta( $sid2, '_wp_attachment_image_alt', $written );
$check( true === MediaSmith_Metadata::revert( $alt_log ), 'alt undo works when nothing changed since' );

// Privacy mode: no redirect and no old name in the log summary, when asked.
MediaSmith_Settings::set( 'privacy_mode', 1 );
MediaSmith_Settings::set( 'privacy_no_redirects', 1 );
$ptmp = wp_tempnam( 'p.jpg' );
$img( $ptmp, array( 90, 90, 160 ) );
$pid2 = media_handle_sideload( array( 'name' => 'Secret Patient Name.jpg', 'tmp_name' => $ptmp ), $parent );
$p_old_path = wp_parse_url( wp_get_attachment_url( $pid2 ), PHP_URL_PATH );
$pr = MediaSmith_Renamer::rename( $pid2 );
$plog = MediaSmith_DB::get_log( $pr['log_id'] );
$check( ! is_wp_error( $pr ) && null === MediaSmith_Redirects::lookup( $p_old_path ), 'privacy no-redirects: old URL does not redirect' );
$check( false === strpos( $plog->summary, 'Secret' ), 'privacy log summary hides the old name' );
MediaSmith_Renamer::revert( $pr['log_id'] );
MediaSmith_Settings::set( 'privacy_mode', 0 );
MediaSmith_Settings::set( 'privacy_no_redirects', 0 );

// Queue: de-duplication, stale-claim reclaim, failures kept for retry, pause honoured.
MediaSmith_Queue::clear();
update_option( MediaSmith_Queue::STATUS, array(), false );
delete_post_meta( $eid2, '_mediasmith_suggestion' );
$a = MediaSmith_Queue::enqueue( array( $eid2 ), array( 'alt' ) );
$b = MediaSmith_Queue::enqueue( array( $eid2 ), array( 'alt' ) );
$check( 1 === $a && 0 === $b && 1 === count( MediaSmith_Queue::items() ), 'identical queue item is not queued twice' );
$q = MediaSmith_Queue::items();
$q[0]['claimed_at'] = time() - 10000; // A batch that died holding this item.
update_option( MediaSmith_Queue::OPTION, $q, false );
$n = MediaSmith_Queue::process( null, true );
$check( 1 === $n && 0 === count( MediaSmith_Queue::items() ), 'stale claim is reclaimed and processed, not lost' );

class MediaSmith_Smoke_Broken_Provider implements MediaSmith_Provider {
	public function describe_image( $file, array $context ) {
		return new WP_Error( 'mediasmith_api', 'boom' );
	}
	public function meta_description( $title, $text, array $context ) {
		return new WP_Error( 'mediasmith_api', 'boom' );
	}
}
delete_post_meta( $eid2, '_mediasmith_suggestion' );
MediaSmith_AI::set_provider( new MediaSmith_Smoke_Broken_Provider() );
MediaSmith_Queue::enqueue( array( $eid2 ), array( 'alt' ) );
MediaSmith_Queue::process( null, true );
$st = MediaSmith_Queue::status();
$check( 0 === count( MediaSmith_Queue::items() ) && 1 === count( $st['failures'] ), 'failed item is recorded for retry' );
MediaSmith_AI::set_provider( null );
$check( 1 === MediaSmith_Queue::retry_failed() && 1 === count( MediaSmith_Queue::items() ), 'retry_failed re-queues the failure' );
MediaSmith_Queue::process( null, true );
$check( 0 === count( MediaSmith_Queue::items() ), 'retried item completes with a working provider' );

MediaSmith_Queue::enqueue( array( $eid2 ), array( 'alt' ) );
update_option( MediaSmith_Queue::STATUS, array_merge( MediaSmith_Queue::status(), array( 'paused_until' => time() + 600 ) ), false );
$check( 0 === MediaSmith_Queue::process() && 1 === count( MediaSmith_Queue::items() ), 'paused queue does not run on cron' );
$check( 1 === MediaSmith_Queue::process( null, true ), 'forced run overrides the pause' );
update_option( MediaSmith_Queue::STATUS, array(), false );

// An Editor cannot run a batch containing admin-only work.
$ed2 = wp_create_user( 'ms_editor2_' . wp_rand( 1000, 9999 ), wp_generate_password(), 'ms-editor2@example.com' );
( new WP_User( $ed2 ) )->set_role( 'editor' );
MediaSmith_Queue::enqueue( array( $eid2 ), array( 'rename' ) );
wp_set_current_user( $ed2 );
$_POST['do']            = 'run';
$_REQUEST['_wpnonce']   = wp_create_nonce( 'mediasmith_queue' );
add_filter( 'wp_die_handler', $throw_die );
$caught = '';
try {
	MediaSmith_Admin::handle_queue_control();
} catch ( Exception $e ) {
	$caught = $e->getMessage();
}
remove_filter( 'wp_die_handler', $throw_die );
$check( 'die:403' === $caught && 1 === count( MediaSmith_Queue::items() ), 'editor cannot run a batch containing renames' );
wp_set_current_user( $admin ? $admin[0]->ID : 1 );
MediaSmith_Queue::clear();
wp_delete_user( $ed2 );


delete_option( 'smoke_test_widget_opt' );
WP_CLI::log( $fails ? "$fails FAILED" : 'ALL PASSED' );
if ( $fails ) {
	WP_CLI::halt( 1 );
}
