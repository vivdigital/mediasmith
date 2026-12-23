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
		$seen = array();
		foreach ( $map as $old => $new ) {
			// Two renditions must never land on the same target name.
			$key = strtolower( $new );
			if ( isset( $seen[ $key ] ) && $seen[ $key ] !== $old ) {
				return false;
			}
			$seen[ $key ] = $old;
			if ( $old === $new ) {
				continue;
			}
			$target = path_join( $dir, $new );
			if ( ! file_exists( $target ) ) {
				continue;
			}
			// A case-only rename of our own file is fine: on a
			// case-insensitive filesystem the target resolves back to the
			// source. On a case-sensitive filesystem a different file that
			// merely differs by case is a real collision and must not be
			// overwritten.
			$source = path_join( $dir, $old );
			if ( strtolower( $old ) === strtolower( $new ) && file_exists( $source ) && realpath( $target ) === realpath( $source ) ) {
				continue;
			}
			return false;
		}
		return true;
	}

	/**
	 * Every file must be a plain name inside the uploads folder.
	 *
	 * @param array $info From files().
	 * @param array $map  Optional old => new map to check too.
	 * @return true|WP_Error
	 */
	private static function check_files( array $info, array $map = array() ) {
		$names = array_merge( $info['files'], array_values( $map ) );
		if ( ! MediaSmith_Paths::inside_uploads( $info['dir'] . '/.' ) && ! MediaSmith_Paths::inside_uploads( path_join( $info['dir'], $info['main'] ) ) ) {
			return new WP_Error( 'mediasmith_outside_uploads', __( 'The file is outside the uploads folder, so it is not renamed.', 'mediasmith' ) );
		}
		foreach ( $names as $name ) {
			if ( ! MediaSmith_Paths::safe_basename( $name ) || ! MediaSmith_Paths::inside_uploads( path_join( $info['dir'], $name ) ) ) {
				return new WP_Error( 'mediasmith_outside_uploads', __( 'The file is outside the uploads folder, so it is not renamed.', 'mediasmith' ) );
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
		if ( ! MediaSmith_Paths::is_raster( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_not_raster', __( 'Only JPEG, PNG, GIF, WebP and AVIF images are renamed. SVG, PDF and other files are left alone.', 'mediasmith' ) );
		}
		if ( MediaSmith_Paths::is_offloaded( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_offloaded', __( 'This file is served from offloaded storage (for example S3), so it is not renamed.', 'mediasmith' ) );
		}
		$info = self::files( $attachment_id );
		$safe = self::check_files( $info );
		if ( is_wp_error( $safe ) ) {
			return $safe;
		}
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

		$stem  = '';
		$map   = array();
		$found = false;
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
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			// Never return a colliding map: renaming onto an existing file
			// would overwrite it.
			return new WP_Error( 'mediasmith_no_free_name', __( 'Every similar file name is already taken, so nothing was renamed.', 'mediasmith' ) );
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
		$lock = MediaSmith_DB::acquire_lock( 'rename_' . (int) $attachment_id );
		if ( '' === $lock ) {
			return new WP_Error( 'mediasmith_busy', __( 'This image is already being renamed by another process. Try again in a moment.', 'mediasmith' ) );
		}
		try {
			return self::rename_locked( $attachment_id, $force );
		} finally {
			MediaSmith_DB::release_lock( $lock );
		}
	}

	/**
	 * Rename while holding the per-attachment lock.
	 *
	 * @param int  $attachment_id Attachment.
	 * @param bool $force         Rename even if the name looks fine.
	 * @return array|WP_Error
	 */
	private static function rename_locked( $attachment_id, $force = false ) {
		$plan = self::plan( $attachment_id, $force );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$attachment_id = (int) $attachment_id;
		$info          = self::files( $attachment_id );
		$map           = $plan['map'];
		$safe          = self::check_files( $info, $map );
		if ( is_wp_error( $safe ) ) {
			return $safe;
		}
		// Re-check at move time, not just plan time: another process may have
		// created a file with a target name since the plan was made.
		if ( ! self::targets_free( $info['dir'], $map ) ) {
			return new WP_Error( 'mediasmith_no_free_name', __( 'A file with the new name already exists, so nothing was renamed.', 'mediasmith' ) );
		}

		$old_attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$old_meta     = wp_get_attachment_metadata( $attachment_id, true );
		$old_backup   = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$new_attached = ( '' !== $info['rel_dir'] ? $info['rel_dir'] . '/' : '' ) . $map[ $info['main'] ];
		$base         = self::uploads_path() . ( '' !== $info['rel_dir'] ? '/' . $info['rel_dir'] : '' );
		$paths        = array();
		foreach ( $map as $old => $new ) {
			if ( $old !== $new ) {
				$paths[] = array( $base . '/' . $old, $base . '/' . $new );
			}
		}
		$old_title = (string) get_post_field( 'post_title', $attachment_id );
		$old_slug  = (string) get_post_field( 'post_name', $attachment_id );
		$old_guid  = (string) get_post_field( 'guid', $attachment_id );

		// A slug WordPress derived from the old filename (the usual case)
		// follows the file, so the attachment page URL cannot keep an old
		// or sensitive name. A hand-written slug is left alone.
		$new_slug  = null;
		$old_stem  = pathinfo( $info['original'], PATHINFO_FILENAME );
		$new_stem  = pathinfo( $map[ $info['original'] ], PATHINFO_FILENAME );
		$slug_from = array( sanitize_title( $old_stem ), sanitize_title( $old_title ) );
		if ( '' !== $old_slug && in_array( $old_slug, $slug_from, true ) && sanitize_title( $new_stem ) !== $old_slug ) {
			$post     = get_post( $attachment_id );
			$new_slug = wp_unique_post_slug( sanitize_title( $new_stem ), $attachment_id, $post ? $post->post_status : 'inherit', 'attachment', $post ? (int) $post->post_parent : 0 );
		}
		// The GUID usually embeds the original file URL; point it at the new
		// file so the old name does not linger there either.
		$new_guid = null;
		if ( '' !== $old_guid ) {
			$guid = $old_guid;
			foreach ( $paths as $p ) {
				$guid = str_replace( $p[0], $p[1], $guid );
				$guid = str_replace( implode( '/', array_map( 'rawurlencode', explode( '/', $p[0] ) ) ), implode( '/', array_map( 'rawurlencode', explode( '/', $p[1] ) ) ), $guid );
			}
			if ( $guid !== $old_guid ) {
				$new_guid = $guid;
			}
		}
		$no_redirects = ! empty( $plan['privacy'] ) && (bool) MediaSmith_Settings::get( 'privacy_no_redirects' );

		// 0. Journal first: if PHP dies mid-way, the pending entry lets us put everything back.
		if ( ! empty( $plan['privacy'] ) ) {
			// Do not write the old (possibly sensitive) name into the log.
			/* translators: %s: new file name. */
			$summary = sprintf( __( 'Renamed a file to %s (privacy mode)', 'mediasmith' ), $map[ $info['original'] ] );
		} else {
			/* translators: 1: old file name, 2: new file name. */
			$summary = sprintf( __( 'Renamed %1$s to %2$s', 'mediasmith' ), $info['original'], $map[ $info['original'] ] );
		}
		$data    = array(
			'dir_rel'      => $info['rel_dir'],
			'map'          => $map,
			'old_attached' => $old_attached,
			'new_attached' => $new_attached,
			'old_meta'     => $old_meta,
			'old_backup'   => $old_backup,
			'paths'        => $paths,
			'touched'      => array(),
			'skipped'      => array(),
			'old_title'    => null,
			'title_before' => $old_title,
			'old_slug'     => $old_slug,
			'new_slug'     => $new_slug,
			'old_guid'     => $old_guid,
			'new_guid'     => $new_guid,
			'no_redirects' => $no_redirects ? 1 : 0,
		);
		$log_id  = MediaSmith_DB::add_log( $attachment_id, 'rename', $summary, $data, 'pending' );
		if ( ! $log_id ) {
			return new WP_Error( 'mediasmith_journal', __( 'Could not write the undo journal, so nothing was renamed.', 'mediasmith' ) );
		}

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
				MediaSmith_DB::update_log( $log_id, null, 'failed' );
				MediaSmith_DB::mark_reverted( $log_id );
				/* translators: %s: file name. */
				return new WP_Error( 'mediasmith_rename_failed', sprintf( __( 'Could not rename %s. Nothing was changed.', 'mediasmith' ), $old ) );
			}
			$done[ $old ] = $new;
			self::step( 'file', $attachment_id, $log_id );
		}
		self::step( 'files_moved', $attachment_id, $log_id );

		// 2. Attachment records.
		update_post_meta( $attachment_id, '_wp_attached_file', $new_attached );
		if ( is_array( $old_meta ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_metadata', self::remap_meta( $old_meta, $map, $new_attached ) );
		}
		if ( is_array( $old_backup ) && $old_backup ) {
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', self::remap_sizes( $old_backup, $map ) );
		}
		self::step( 'meta_updated', $attachment_id, $log_id );

		// 3. References.
		$pairs = array();
		foreach ( $paths as $p ) {
			$pairs = array_merge( $pairs, MediaSmith_References::pairs_for( $p[0], $p[1] ) );
		}
		// Search for the full upload paths (plain, JSON-escaped and URL-encoded), never bare
		// basenames, so short names like logo.png cannot over-match.
		$needles = array_keys( $pairs );
		$refs    = MediaSmith_References::replace( $pairs, $needles );
		self::step( 'references_updated', $attachment_id, $log_id );

		$suggestion = get_post_meta( $attachment_id, '_mediasmith_suggestion', true );
		if ( is_array( $suggestion ) ) {
			$suggestion['file'] = $map[ $info['main'] ];
			update_post_meta( $attachment_id, '_mediasmith_suggestion', $suggestion );
		}

		// A title WordPress copied from the old filename goes too (it may hold a name).
		$new_title = null;
		if ( MediaSmith_Metadata::title_equals_filename( $old_title, $info['original'] ) || MediaSmith_Metadata::title_equals_filename( $old_title, $info['main'] ) ) {
			if ( $plan['privacy'] ) {
				$new_title = strtr( (string) MediaSmith_Settings::get( 'privacy_alt' ), array( '{n}' => (string) MediaSmith_Filename::view_number( $attachment_id ) ) );
			} elseif ( is_array( $suggestion ) && ! empty( $suggestion['title'] ) ) {
				$new_title = $suggestion['title'];
			} else {
				$new_title = ucfirst( str_replace( '-', ' ', pathinfo( $map[ $info['original'] ], PATHINFO_FILENAME ) ) );
			}
		}
		$postarr = array( 'ID' => $attachment_id );
		if ( null !== $new_title ) {
			$postarr['post_title'] = $new_title;
		}
		if ( null !== $new_slug ) {
			$postarr['post_name'] = $new_slug;
		}
		if ( count( $postarr ) > 1 ) {
			wp_update_post( wp_slash( $postarr ) );
		}
		if ( null !== $new_guid ) {
			self::set_guid( $attachment_id, $new_guid );
		}

		// 4. Redirects, then finalise the journal.
		if ( ! $no_redirects ) {
			MediaSmith_Redirects::add( $paths, $attachment_id, $log_id );
		}
		$data['touched']   = $refs['touched'];
		$data['skipped']   = $refs['skipped'];
		$data['old_title'] = null === $new_title ? null : $old_title;
		$data['new_title'] = $new_title;
		MediaSmith_DB::update_log( $log_id, $data, 'done' );

		clean_post_cache( $attachment_id );
		do_action( 'mediasmith_renamed', $attachment_id, $plan, $log_id );

		$plan['log_id']     = $log_id;
		$plan['references'] = $refs['count'];
		$plan['skipped']    = $refs['skipped'];
		return $plan;
	}

	/**
	 * Journal checkpoint. Tests hook this to simulate a crash.
	 *
	 * @param string $step          Step name.
	 * @param int    $attachment_id Attachment.
	 * @param int    $log_id        Journal entry.
	 */
	private static function step( $step, $attachment_id, $log_id ) {
		do_action( 'mediasmith_rename_step', $step, $attachment_id, $log_id );
	}

	/**
	 * Move renamed files back to their old names.
	 *
	 * @param string $dir          Folder.
	 * @param array  $map          old => new basenames.
	 * @param string $required_old Basename that must exist afterwards (the main file).
	 * @param array  $problems     Filled with names that could not be moved back.
	 * @return array old => new for files actually moved.
	 */
	private static function move_files_back( $dir, array $map, $required_old, array &$problems ) {
		$done = array();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			$from = path_join( $dir, $new );
			$to   = path_join( $dir, $old );
			if ( file_exists( $from ) && file_exists( $to ) && realpath( $from ) !== realpath( $to ) ) {
				$problems[] = $new;
				continue;
			}
			if ( file_exists( $from ) ) {
				if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					$done[ $old ] = $new;
				} else {
					$problems[] = $new;
				}
			} elseif ( $old === $required_old && ! file_exists( $to ) ) {
				$problems[] = $new;
			}
			// A size that was missing on disk before the rename is missing
			// under both names; that is not a problem.
		}
		return $done;
	}

	/**
	 * Set the GUID directly: wp_update_post() deliberately keeps the
	 * existing GUID on update, so it cannot be changed through it.
	 *
	 * @param int    $id   Attachment.
	 * @param string $guid New GUID.
	 */
	private static function set_guid( $id, $guid ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'guid' => $guid ), array( 'ID' => (int) $id ) );
		clean_post_cache( (int) $id );
	}

	/**
	 * Restore slug and GUID recorded in a journal entry, when they still
	 * hold the values the rename set (a later hand edit wins).
	 *
	 * @param int   $id   Attachment.
	 * @param array $data Journal data.
	 * @return array Post fields to update (may be empty).
	 */
	private static function slug_guid_restore( $id, array $data ) {
		$fields = array();
		if ( ! empty( $data['new_slug'] ) && isset( $data['old_slug'] ) && (string) get_post_field( 'post_name', $id ) === (string) $data['new_slug'] ) {
			$fields['post_name'] = (string) $data['old_slug'];
		}
		if ( ! empty( $data['new_guid'] ) && isset( $data['old_guid'] ) && (string) get_post_field( 'guid', $id ) === (string) $data['new_guid'] ) {
			self::set_guid( $id, (string) $data['old_guid'] );
		}
		return $fields;
	}

	/**
	 * Put back a rename that was interrupted (PHP fatal, timeout, server restart).
	 *
	 * Files are moved back, attachment records restored, every reference to the
	 * new names is pointed at the old names again, and redirects are removed.
	 *
	 * @param int $log_id Pending journal entry.
	 * @return true|WP_Error
	 */
	public static function recover( $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || 'rename' !== $log->action || 'pending' !== $log->status ) {
			return new WP_Error( 'mediasmith_no_log', __( 'No interrupted rename with that ID.', 'mediasmith' ) );
		}
		$lock = MediaSmith_DB::acquire_lock( 'rename_' . (int) $log->object_id );
		if ( '' === $lock ) {
			return new WP_Error( 'mediasmith_busy', __( 'This image is already being renamed by another process. Try again in a moment.', 'mediasmith' ) );
		}
		try {
			return self::recover_locked( $log_id );
		} finally {
			MediaSmith_DB::release_lock( $lock );
		}
	}

	/**
	 * Recover while holding the per-attachment lock.
	 *
	 * @param int $log_id Pending journal entry.
	 * @return true|WP_Error
	 */
	private static function recover_locked( $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || 'rename' !== $log->action || 'pending' !== $log->status ) {
			return new WP_Error( 'mediasmith_no_log', __( 'No interrupted rename with that ID.', 'mediasmith' ) );
		}
		$id   = (int) $log->object_id;
		$data = (array) $log->data;
		$dir  = path_join( wp_get_upload_dir()['basedir'], (string) $data['dir_rel'] );
		foreach ( (array) $data['map'] as $old => $new ) {
			if ( ! MediaSmith_Paths::safe_basename( $old ) || ! MediaSmith_Paths::safe_basename( $new ) || ! MediaSmith_Paths::inside_uploads( path_join( $dir, $old ) ) ) {
				return new WP_Error( 'mediasmith_outside_uploads', __( 'The journal points outside the uploads folder, so it was not used.', 'mediasmith' ) );
			}
		}

		$problems = array();
		self::move_files_back( $dir, (array) $data['map'], basename( (string) $data['old_attached'] ), $problems );
		if ( $problems ) {
			// Leave the journal pending so recovery can be retried once the
			// blocking file is dealt with; do not touch records yet.
			/* translators: %s: file names. */
			return new WP_Error( 'mediasmith_partial', sprintf( __( 'These files could not be moved back, so recovery is still pending: %s', 'mediasmith' ), implode( ', ', $problems ) ) );
		}

		update_post_meta( $id, '_wp_attached_file', $data['old_attached'] );
		if ( is_array( $data['old_meta'] ) ) {
			update_post_meta( $id, '_wp_attachment_metadata', $data['old_meta'] );
		}
		if ( is_array( $data['old_backup'] ) && $data['old_backup'] ) {
			update_post_meta( $id, '_wp_attachment_backup_sizes', $data['old_backup'] );
		}

		// We do not know which rows were touched before the crash, so search for the new names.
		$pairs = array();
		foreach ( (array) $data['paths'] as $p ) {
			$pairs = array_merge( $pairs, MediaSmith_References::pairs_for( $p[1], $p[0] ) );
		}
		$needles = array_keys( $pairs );
		MediaSmith_References::replace( $pairs, $needles );
		MediaSmith_Redirects::remove_for_log( (int) $log_id, (array) $data['paths'] );

		$suggestion = get_post_meta( $id, '_mediasmith_suggestion', true );
		if ( is_array( $suggestion ) ) {
			$suggestion['file'] = basename( (string) $data['old_attached'] );
			update_post_meta( $id, '_mediasmith_suggestion', $suggestion );
		}
		$postarr = array_merge( array( 'ID' => $id ), self::slug_guid_restore( $id, $data ) );
		if ( isset( $data['title_before'] ) && (string) get_post_field( 'post_title', $id ) !== (string) $data['title_before'] ) {
			$postarr['post_title'] = (string) $data['title_before'];
		}
		if ( count( $postarr ) > 1 ) {
			wp_update_post( wp_slash( $postarr ) );
		}

		MediaSmith_DB::update_log( $log_id, null, 'recovered' );
		MediaSmith_DB::mark_reverted( $log_id );
		clean_post_cache( $id );
		do_action( 'mediasmith_rename_reverted', $id, $log_id );
		return true;
	}

	/**
	 * Recover every interrupted rename.
	 *
	 * @param int $min_age Only entries at least this many seconds old.
	 * @return array { recovered: int, failed: string[] }
	 */
	public static function recover_all( $min_age = 600 ) {
		$out = array(
			'recovered' => 0,
			'failed'    => array(),
		);
		foreach ( MediaSmith_DB::pending_logs( $min_age ) as $log ) {
			$res = self::recover( (int) $log->id );
			if ( is_wp_error( $res ) ) {
				$out['failed'][] = '#' . (int) $log->id . ': ' . $res->get_error_message();
			} else {
				++$out['recovered'];
			}
		}
		return $out;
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
		$lock = MediaSmith_DB::acquire_lock( 'rename_' . (int) $log->object_id );
		if ( '' === $lock ) {
			return new WP_Error( 'mediasmith_busy', __( 'This image is already being renamed by another process. Try again in a moment.', 'mediasmith' ) );
		}
		try {
			return self::revert_locked( $log_id );
		} finally {
			MediaSmith_DB::release_lock( $lock );
		}
	}

	/**
	 * Undo while holding the per-attachment lock.
	 *
	 * @param int $log_id Log entry.
	 * @return true|WP_Error
	 */
	private static function revert_locked( $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || 'rename' !== $log->action ) {
			return new WP_Error( 'mediasmith_no_log', __( 'Undo entry not found.', 'mediasmith' ) );
		}
		if ( (int) $log->reverted ) {
			return new WP_Error( 'mediasmith_reverted', __( 'This change was already undone.', 'mediasmith' ) );
		}
		if ( 'pending' === $log->status ) {
			return self::recover_locked( $log_id );
		}
		$id   = (int) $log->object_id;
		$data = $log->data;
		if ( (string) get_post_meta( $id, '_wp_attached_file', true ) !== $data['new_attached'] ) {
			return new WP_Error( 'mediasmith_changed', __( 'The file was changed again after this rename. Undo the newer change first.', 'mediasmith' ) );
		}
		$dir = path_join( wp_get_upload_dir()['basedir'], $data['dir_rel'] );
		foreach ( $data['map'] as $old => $new ) {
			if ( ! MediaSmith_Paths::safe_basename( $old ) || ! MediaSmith_Paths::safe_basename( $new ) || ! MediaSmith_Paths::inside_uploads( path_join( $dir, $new ) ) ) {
				return new WP_Error( 'mediasmith_outside_uploads', __( 'The undo entry points outside the uploads folder, so it was not used.', 'mediasmith' ) );
			}
		}

		foreach ( $data['map'] as $old => $new ) {
			if ( $old !== $new && file_exists( path_join( $dir, $old ) ) && file_exists( path_join( $dir, $new ) ) && realpath( path_join( $dir, $old ) ) !== realpath( path_join( $dir, $new ) ) ) {
				/* translators: %s: file name. */
				return new WP_Error( 'mediasmith_conflict', sprintf( __( 'A file named %s exists again, so the undo was stopped.', 'mediasmith' ), $old ) );
			}
		}
		$problems = array();
		$moved    = self::move_files_back( $dir, (array) $data['map'], basename( (string) $data['old_attached'] ), $problems );
		if ( $problems ) {
			// Put back anything already moved and leave the entry un-undone,
			// so the undo can be retried instead of half-applied.
			foreach ( $moved as $old => $new ) {
				@rename( path_join( $dir, $old ), path_join( $dir, $new ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			}
			/* translators: %s: file names. */
			return new WP_Error( 'mediasmith_partial', sprintf( __( 'These files could not be moved back, so the undo was stopped: %s', 'mediasmith' ), implode( ', ', $problems ) ) );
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

		$postarr = array_merge( array( 'ID' => $id ), self::slug_guid_restore( $id, (array) $data ) );
		// Restore the old title only when it still holds the value the
		// rename set; a later hand edit wins. (Entries from before
		// new_title was recorded restore unconditionally, as before.)
		if ( isset( $data['old_title'] ) && null !== $data['old_title'] && ( ! isset( $data['new_title'] ) || null === $data['new_title'] || (string) get_post_field( 'post_title', $id ) === (string) $data['new_title'] ) ) {
			$postarr['post_title'] = $data['old_title'];
		}
		if ( count( $postarr ) > 1 ) {
			wp_update_post( wp_slash( $postarr ) );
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
