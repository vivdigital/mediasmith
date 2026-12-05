<?php
/**
 * File safety checks: uploads confinement, raster-only renames, offloaded media.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Path and file-type guards.
 */
class MediaSmith_Paths {

	/**
	 * Real path of the uploads base folder, without a trailing slash.
	 *
	 * @return string Empty if it cannot be resolved.
	 */
	public static function basedir() {
		$dir  = wp_get_upload_dir();
		$real = realpath( $dir['basedir'] );
		return false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) );
	}

	/**
	 * Whether a path resolves to somewhere inside the uploads folder.
	 * Missing files are checked through their parent folder.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function inside_uploads( $path ) {
		$base = self::basedir();
		$path = (string) $path;
		if ( '' === $base || '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		$real = realpath( $path );
		if ( false === $real ) {
			$parent = realpath( dirname( $path ) );
			if ( false === $parent ) {
				return false;
			}
			$name = basename( $path );
			if ( '' === $name || '.' === $name || '..' === $name ) {
				return false;
			}
			$real = trailingslashit( $parent ) . $name;
		}
		$real = wp_normalize_path( $real );
		return 0 === strpos( $real, $base . '/' );
	}

	/**
	 * A basename that is safe to join to a folder (no separators or dot names).
	 *
	 * @param string $name File name.
	 * @return bool
	 */
	public static function safe_basename( $name ) {
		$name = (string) $name;
		return '' !== $name && '.' !== $name && '..' !== $name && basename( $name ) === $name && false === strpbrk( $name, "/\\\0" );
	}

	/**
	 * Raster image MIME types that may be renamed or sent for analysis.
	 *
	 * @return string[]
	 */
	public static function raster_mimes() {
		return (array) apply_filters( 'mediasmith_raster_mimes', array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ) );
	}

	/**
	 * Whether an attachment is a raster image (not SVG, PDF, video or other files).
	 *
	 * @param int $attachment_id Attachment.
	 * @return bool
	 */
	public static function is_raster( $attachment_id ) {
		return in_array( (string) get_post_mime_type( $attachment_id ), self::raster_mimes(), true );
	}

	/**
	 * Whether an attachment is served from offloaded storage (S3, cloud buckets),
	 * where renaming local files would break URLs.
	 *
	 * @param int $attachment_id Attachment.
	 * @return bool
	 */
	public static function is_offloaded( $attachment_id ) {
		$offloaded = false;
		// WP Offload Media (as3cf) keeps an items table and legacy meta.
		if ( get_post_meta( $attachment_id, 'amazonS3_info', true ) ) {
			$offloaded = true;
		} elseif ( class_exists( 'DeliciousBrains\WP_Offload_Media\Items\Media_Library_Item' ) ) {
			$item      = call_user_func( array( 'DeliciousBrains\WP_Offload_Media\Items\Media_Library_Item', 'get_by_source_id' ), (int) $attachment_id );
			$offloaded = ! empty( $item );
		}
		// Media Cloud.
		if ( ! $offloaded ) {
			$meta = wp_get_attachment_metadata( $attachment_id, true );
			if ( is_array( $meta ) && ( ! empty( $meta['s3'] ) || get_post_meta( $attachment_id, 'ilab_s3_info', true ) ) ) {
				$offloaded = true;
			}
		}
		// Stream-wrapper paths (s3://, gs://).
		if ( ! $offloaded ) {
			$file = (string) get_attached_file( $attachment_id, true );
			if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $file ) ) {
				$offloaded = true;
			}
		}
		/**
		 * Filter whether an attachment is offloaded. Return true to stop renames.
		 *
		 * @param bool $offloaded     Detected value.
		 * @param int  $attachment_id Attachment.
		 */
		return (bool) apply_filters( 'mediasmith_is_offloaded', $offloaded, (int) $attachment_id );
	}

	/**
	 * Whether any known offload plugin is active (for an admin notice).
	 *
	 * @return bool
	 */
	public static function offload_plugin_active() {
		return class_exists( 'Amazon_S3_And_CloudFront' ) || defined( 'AS3CF_PLUGIN_FILE_PATH' ) || defined( 'MEDIA_CLOUD_VERSION' ) || class_exists( 'MediaCloud\Plugin\Tools\ToolsManager' );
	}
}
