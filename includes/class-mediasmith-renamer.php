<?php
/**
 * SEO renaming of attachment files, with reference updates, redirects and undo.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renamer.
 */
class MediaSmith_Renamer {

	/**
	 * URL path of the uploads base, e.g. /wp-content/uploads.
	 *
	 * @return string
	 */
	public static function uploads_path() {
		$dir  = wp_get_upload_dir();
		$path = (string) wp_parse_url( $dir['baseurl'], PHP_URL_PATH );
		return untrailingslashit( $path );
	}

	/**
	 * Every file that belongs to an attachment, as basenames in its folder.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array { dir, rel_dir, main, original, files[] }
	 */
	public static function files( $attachment_id ) {
		$rel  = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$file = get_attached_file( $attachment_id, true );
		$meta = wp_get_attachment_metadata( $attachment_id, true );
		$meta = is_array( $meta ) ? $meta : array();

		$files = array( basename( $file ) );
		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = basename( $meta['original_image'] );
		}
		foreach ( isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = basename( $size['file'] );
			}
			foreach ( isset( $size['sources'] ) ? (array) $size['sources'] : array() as $src ) {
				if ( ! empty( $src['file'] ) ) {
					$files[] = basename( $src['file'] );
				}
			}
		}
		foreach ( isset( $meta['sources'] ) ? (array) $meta['sources'] : array() as $src ) {
			if ( ! empty( $src['file'] ) ) {
				$files[] = basename( $src['file'] );
			}
		}
		$backup = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backup ) ? $backup : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = basename( $size['file'] );
			}
		}

		$rel_dir = dirname( $rel );
		return array(
			'dir'      => dirname( $file ),
			'rel_dir'  => ( '.' === $rel_dir || '' === $rel_dir ) ? '' : $rel_dir,
			'main'     => basename( $file ),
			'original' => ! empty( $meta['original_image'] ) ? basename( $meta['original_image'] ) : basename( $file ),
			'files'    => array_values( array_unique( $files ) ),
		);
	}

	/**
	 * Stem shared by all renditions (original name without extension).
	 *
	 * @param array $info From files().
	 * @return string
	 */
	private static function old_stem( array $info ) {
		$stem = pathinfo( $info['original'], PATHINFO_FILENAME );
		if ( $info['original'] === $info['main'] ) {
			$stem = preg_replace( '/-(scaled|rotated)$/', '', $stem );
		}
		return $stem;
	}

	/**
	 * Map each old basename to a new one for a given new stem.
	 *
	 * @param array  $info     From files().
	 * @param string $new_stem New stem.
	 * @return array old => new
	 */
	private static function map( array $info, $new_stem ) {
		$old_stem = self::old_stem( $info );
		$map      = array();
		foreach ( $info['files'] as $f ) {
			if ( 0 === strpos( $f, $old_stem ) ) {
				$rest = substr( $f, strlen( $old_stem ) );
			} else {
				// Unexpected name: keep any size suffix pattern.
				$rest = preg_match( '/(-\d+x\d+|-scaled|-rotated|-e\d+)*\.[A-Za-z0-9]+$/', $f, $m ) ? $m[0] : '.' . pathinfo( $f, PATHINFO_EXTENSION );
			}
			$ext       = pathinfo( $rest, PATHINFO_EXTENSION );
			$rest      = '' === $ext ? $rest : substr( $rest, 0, -strlen( $ext ) ) . MediaSmith_Filename::ext( $ext );
			$map[ $f ] = $new_stem . $rest;
		}
		return $map;
	}

	/**
	 * Whether every target name is free.
	 *
	 * @param string $dir Folder.
	 * @param array  $map old => new.
	 * @return bool
	 */
	private static function targets_free( $dir, array $map ) {
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			// Same name differing only by case is fine (renaming our own file).
			if ( strtolower( $old ) === strtolower( $new ) ) {
				continue;
			}
			if ( file_exists( path_join( $dir, $new ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Work out a rename without changing anything (dry run).
	 *
	 * @param int  $attachment_id Attachment.
	 * @param bool $force         Rename even if the current name looks fine.
	 * @return array|WP_Error
	 */
	public static function plan( $attachment_id, $force = false ) {
		$attachment_id = (int) $attachment_id;
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_not_attachment', __( 'Not a media item.', 'mediasmith' ) );
		}
		if ( MediaSmith_Settings::is_excluded( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_excluded', __( 'This image is excluded from MediaSmith.', 'mediasmith' ) );
		}
		$info = self::files( $attachment_id );
		if ( ! file_exists( path_join( $info['dir'], $info['main'] ) ) ) {
			return new WP_Error( 'mediasmith_missing', __( 'The file is missing on disk.', 'mediasmith' ) );
		}
		$problems = MediaSmith_Filename::problems( $info['original'] );
		if ( ! $force && ! MediaSmith_Filename::needs_rename( $info['original'] ) ) {
			return new WP_Error( 'mediasmith_name_ok', __( 'The filename already looks good.', 'mediasmith' ) );
		}

		$max     = (int) MediaSmith_Settings::get( 'max_slug_length' );
		$privacy = MediaSmith_Settings::privacy_mode();
		if ( $privacy ) {
			$n    = MediaSmith_Filename::view_number( $attachment_id );
			$base = '';
		} else {
			$suggestion = MediaSmith_AI::describe_attachment( $attachment_id );
			if ( is_wp_error( $suggestion ) ) {
				return $suggestion;
			}
			$base = MediaSmith_Filename::slugify( '' !== $suggestion['filename'] ? $suggestion['filename'] : $suggestion['alt'], $max );
			if ( '' === $base ) {
				return new WP_Error( 'mediasmith_no_slug', __( 'Could not build a filename from the description.', 'mediasmith' ) );
			}
		}

		$stem = '';
		$map  = array();
		for ( $i = 0; $i < 200; $i++ ) {
			if ( $privacy ) {
				$stem = MediaSmith_Filename::privacy_stem( $attachment_id, (string) MediaSmith_Settings::get( 'privacy_name' ), $n + $i );
			} else {
				$suffix = $i ? '-' . ( $i + 1 ) : '';
				$stem   = substr( $base, 0, $max - strlen( $suffix ) );
				$stem   = rtrim( $stem, '-' ) . $suffix;
			}
			$map = self::map( $info, $stem );
			if ( self::targets_free( $info['dir'], $map ) ) {
				break;
			}
		}

		$changed = array_filter(
			$map,
			static function ( $to, $from ) {
				return $to !== $from;
			},
			ARRAY_FILTER_USE_BOTH
		);
		if ( empty( $changed ) ) {
			return new WP_Error( 'mediasmith_same', __( 'The new name is the same as the current one.', 'mediasmith' ) );
		}

		$base_url = self::uploads_path() . ( '' !== $info['rel_dir'] ? '/' . $info['rel_dir'] : '' );
		return array(
			'id'       => $attachment_id,
			'old_name' => $info['original'],
			'new_name' => $map[ $info['original'] ],
			'old_url'  => $base_url . '/' . $info['original'],
			'new_url'  => $base_url . '/' . $map[ $info['original'] ],
			'problems' => $problems,
			'map'      => $map,
			'privacy'  => $privacy,
		);
	}

	/**
	 * Rename for real.
	 *
	 * @param int  $attachment_id Attachment.
	 * @param bool $force         Rename even if the name looks fine.
	 * @return array|WP_Error Plan plus log_id and references count.
	 */
	public static function rename( $attachment_id, $force = false ) {
		$plan = self::plan( $attachment_id, $force );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$attachment_id = (int) $attachment_id;
		$info          = self::files( $attachment_id );
		$map           = $plan['map'];

		// 1. Files. Roll back on any failure.
		$done = array();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			$from = path_join( $info['dir'], $old );
			$to   = path_join( $info['dir'], $new );
			if ( ! file_exists( $from ) ) {
				continue; // A size listed in metadata but missing on disk.
			}
			if ( ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				foreach ( array_reverse( $done, true ) as $o => $n ) {
					@rename( path_join( $info['dir'], $n ), path_join( $info['dir'], $o ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				}
				/* translators: %s: file name. */
				return new WP_Error( 'mediasmith_rename_failed', sprintf( __( 'Could not rename %s. Nothing was changed.', 'mediasmith' ), $old ) );
			}
			$done[ $old ] = $new;
		}

		// 2. Attachment records.
		$old_attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$old_meta     = wp_get_attachment_metadata( $attachment_id, true );
		$old_backup   = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$new_attached = ( '' !== $info['rel_dir'] ? $info['rel_dir'] . '/' : '' ) . $map[ $info['main'] ];

		update_post_meta( $attachment_id, '_wp_attached_file', $new_attached );
		if ( is_array( $old_meta ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_metadata', self::remap_meta( $old_meta, $map, $new_attached ) );
		}
		if ( is_array( $old_backup ) && $old_backup ) {
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', self::remap_sizes( $old_backup, $map ) );
		}

		// 3. References and redirects.
		$base    = self::uploads_path() . ( '' !== $info['rel_dir'] ? '/' . $info['rel_dir'] : '' );
		$pairs   = array();
		$needles = array();
		$paths   = array();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			$pairs     = array_merge( $pairs, MediaSmith_References::pairs_for( $base . '/' . $old, $base . '/' . $new ) );
			$needles[] = $old;
			$needles[] = rawurlencode( $old );
			$paths[]   = array( $base . '/' . $old, $base . '/' . $new );
		}
		$refs = MediaSmith_References::replace( $pairs, $needles );

		$suggestion = get_post_meta( $attachment_id, '_mediasmith_suggestion', true );
		if ( is_array( $suggestion ) ) {
			$suggestion['file'] = $map[ $info['main'] ];
			update_post_meta( $attachment_id, '_mediasmith_suggestion', $suggestion );
		}

		// A title WordPress copied from the old filename goes too (it may hold a name).
		$old_title = (string) get_post_field( 'post_title', $attachment_id );
		$new_title = null;
		$norm      = static function ( $v ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $v ) );
		};
		if ( $norm( $old_title ) === $norm( self::old_stem( $info ) ) || $norm( $old_title ) === $norm( pathinfo( $info['original'], PATHINFO_FILENAME ) ) ) {
			if ( $plan['privacy'] ) {
				$new_title = strtr( (string) MediaSmith_Settings::get( 'privacy_alt' ), array( '{n}' => (string) MediaSmith_Filename::view_number( $attachment_id ) ) );
			} elseif ( is_array( $suggestion ) && ! empty( $suggestion['title'] ) ) {
				$new_title = $suggestion['title'];
			} else {
				$new_title = ucfirst( str_replace( '-', ' ', pathinfo( $map[ $info['original'] ], PATHINFO_FILENAME ) ) );
			}
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $attachment_id,
						'post_title' => $new_title,
					)
				)
			);
		}

		/* translators: 1: old file name, 2: new file name. */
		$summary = sprintf( __( 'Renamed %1$s to %2$s', 'mediasmith' ), $info['original'], $map[ $info['original'] ] );
		$log_id  = MediaSmith_DB::add_log(
			$attachment_id,
			'rename',
			$summary,
			array(
				'dir_rel'      => $info['rel_dir'],
				'map'          => $map,
				'old_attached' => $old_attached,
				'new_attached' => $new_attached,
				'old_meta'     => $old_meta,
				'old_backup'   => $old_backup,
				'paths'        => $paths,
				'touched'      => $refs['touched'],
				'skipped'      => $refs['skipped'],
				'old_title'    => null === $new_title ? null : $old_title,
			)
		);
		MediaSmith_Redirects::add( $paths, $attachment_id, $log_id );

		clean_post_cache( $attachment_id );
		do_action( 'mediasmith_renamed', $attachment_id, $plan, $log_id );

		$plan['log_id']     = $log_id;
		$plan['references'] = $refs['count'];
		$plan['skipped']    = $refs['skipped'];
		return $plan;
	}

	/**
	 * Undo a rename.
	 *
	 * @param int $log_id Log entry.
	 * @return true|WP_Error
	 */
	public static function revert( $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || 'rename' !== $log->action ) {
			return new WP_Error( 'mediasmith_no_log', __( 'Undo entry not found.', 'mediasmith' ) );
		}
		if ( (int) $log->reverted ) {
			return new WP_Error( 'mediasmith_reverted', __( 'This change was already undone.', 'mediasmith' ) );
		}
		$id   = (int) $log->object_id;
		$data = $log->data;
		if ( (string) get_post_meta( $id, '_wp_attached_file', true ) !== $data['new_attached'] ) {
			return new WP_Error( 'mediasmith_changed', __( 'The file was changed again after this rename. Undo the newer change first.', 'mediasmith' ) );
		}
		$dir = path_join( wp_get_upload_dir()['basedir'], $data['dir_rel'] );

		foreach ( $data['map'] as $old => $new ) {
			if ( $old !== $new && strtolower( $old ) !== strtolower( $new ) && file_exists( path_join( $dir, $old ) ) ) {
				/* translators: %s: file name. */
				return new WP_Error( 'mediasmith_conflict', sprintf( __( 'A file named %s exists again, so the undo was stopped.', 'mediasmith' ), $old ) );
			}
		}
		foreach ( $data['map'] as $old => $new ) {
			if ( $old !== $new && file_exists( path_join( $dir, $new ) ) ) {
				@rename( path_join( $dir, $new ), path_join( $dir, $old ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			}
		}

		update_post_meta( $id, '_wp_attached_file', $data['old_attached'] );
		if ( is_array( $data['old_meta'] ) ) {
			update_post_meta( $id, '_wp_attachment_metadata', $data['old_meta'] );
		}
		if ( is_array( $data['old_backup'] ) && $data['old_backup'] ) {
			update_post_meta( $id, '_wp_attachment_backup_sizes', $data['old_backup'] );
		}

		$pairs = array();
		foreach ( $data['paths'] as $p ) {
			$pairs = array_merge( $pairs, MediaSmith_References::pairs_for( $p[1], $p[0] ) );
		}
		MediaSmith_References::replace_in_rows( (array) $data['touched'], $pairs );
		MediaSmith_Redirects::remove_for_log( (int) $log_id, $data['paths'] );

		$suggestion = get_post_meta( $id, '_mediasmith_suggestion', true );
		if ( is_array( $suggestion ) ) {
			$suggestion['file'] = basename( $data['old_attached'] );
			update_post_meta( $id, '_mediasmith_suggestion', $suggestion );
		}

		if ( isset( $data['old_title'] ) && null !== $data['old_title'] ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $id,
						'post_title' => $data['old_title'],
					)
				)
			);
		}

		MediaSmith_DB::mark_reverted( $log_id );
		clean_post_cache( $id );
		do_action( 'mediasmith_rename_reverted', $id, $log_id );
		return true;
	}

	/**
	 * Rewrite filenames inside attachment metadata.
	 *
	 * @param array  $meta         Metadata.
	 * @param array  $map          old => new basenames.
	 * @param string $new_attached New _wp_attached_file.
	 * @return array
	 */
	private static function remap_meta( array $meta, array $map, $new_attached ) {
		$meta['file'] = $new_attached;
		if ( ! empty( $meta['original_image'] ) && isset( $map[ basename( $meta['original_image'] ) ] ) ) {
			$meta['original_image'] = $map[ basename( $meta['original_image'] ) ];
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$meta['sizes'] = self::remap_sizes( $meta['sizes'], $map );
		}
		if ( ! empty( $meta['sources'] ) && is_array( $meta['sources'] ) ) {
			$meta['sources'] = self::remap_sizes( $meta['sources'], $map );
		}
		return $meta;
	}

	/**
	 * Rewrite 'file' keys in a sizes-like array.
	 *
	 * @param array $sizes Sizes.
	 * @param array $map   Map.
	 * @return array
	 */
	private static function remap_sizes( array $sizes, array $map ) {
		foreach ( $sizes as $k => $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}
			if ( ! empty( $size['file'] ) && isset( $map[ basename( $size['file'] ) ] ) ) {
				$sizes[ $k ]['file'] = $map[ basename( $size['file'] ) ];
			}
			if ( ! empty( $size['sources'] ) && is_array( $size['sources'] ) ) {
				$sizes[ $k ]['sources'] = self::remap_sizes( $size['sources'], $map );
			}
		}
		return $sizes;
	}
}
