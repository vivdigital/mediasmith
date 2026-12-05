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
		$safe          = self::check_files( $info, $map );
		if ( is_wp_error( $safe ) ) {
			return $safe;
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

		// 0. Journal first: if PHP dies mid-way, the pending entry lets us put everything back.
		/* translators: 1: old file name, 2: new file name. */
		$summary = sprintf( __( 'Renamed %1$s to %2$s', 'mediasmith' ), $info['original'], $map[ $info['original'] ] );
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
		$pairs   = array();
		$needles = array();
		foreach ( $paths as $p ) {
			$pairs     = array_merge( $pairs, MediaSmith_References::pairs_for( $p[0], $p[1] ) );
			$needles[] = basename( $p[0] );
			$needles[] = rawurlencode( basename( $p[0] ) );
		}
		$refs = MediaSmith_References::replace( $pairs, $needles );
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
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $attachment_id,
						'post_title' => $new_title,
					)
				)
			);
		}

		// 4. Redirects, then finalise the journal.
		MediaSmith_Redirects::add( $paths, $attachment_id, $log_id );
		$data['touched']   = $refs['touched'];
		$data['skipped']   = $refs['skipped'];
		$data['old_title'] = null === $new_title ? null : $old_title;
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
		$id   = (int) $log->object_id;
		$data = (array) $log->data;
		$dir  = path_join( wp_get_upload_dir()['basedir'], (string) $data['dir_rel'] );
		foreach ( (array) $data['map'] as $old => $new ) {
			if ( ! MediaSmith_Paths::safe_basename( $old ) || ! MediaSmith_Paths::safe_basename( $new ) || ! MediaSmith_Paths::inside_uploads( path_join( $dir, $old ) ) ) {
				return new WP_Error( 'mediasmith_outside_uploads', __( 'The journal points outside the uploads folder, so it was not used.', 'mediasmith' ) );
			}
		}

		$problems = array();
		foreach ( (array) $data['map'] as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			$from = path_join( $dir, $new );
			$to   = path_join( $dir, $old );
			if ( file_exists( $from ) && ( ! file_exists( $to ) || strtolower( $old ) === strtolower( $new ) ) ) {
				if ( ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					$problems[] = $new;
				}
			}
		}

		update_post_meta( $id, '_wp_attached_file', $data['old_attached'] );
		if ( is_array( $data['old_meta'] ) ) {
			update_post_meta( $id, '_wp_attachment_metadata', $data['old_meta'] );
		}
		if ( is_array( $data['old_backup'] ) && $data['old_backup'] ) {
			update_post_meta( $id, '_wp_attachment_backup_sizes', $data['old_backup'] );
		}

		// We do not know which rows were touched before the crash, so search for the new names.
		$pairs   = array();
		$needles = array();
		foreach ( (array) $data['paths'] as $p ) {
			$pairs     = array_merge( $pairs, MediaSmith_References::pairs_for( $p[1], $p[0] ) );
			$needles[] = basename( $p[1] );
			$needles[] = rawurlencode( basename( $p[1] ) );
		}
		MediaSmith_References::replace( $pairs, $needles );
		MediaSmith_Redirects::remove_for_log( (int) $log_id, (array) $data['paths'] );

		$suggestion = get_post_meta( $id, '_mediasmith_suggestion', true );
		if ( is_array( $suggestion ) ) {
			$suggestion['file'] = basename( (string) $data['old_attached'] );
			update_post_meta( $id, '_mediasmith_suggestion', $suggestion );
		}
		if ( isset( $data['title_before'] ) && (string) get_post_field( 'post_title', $id ) !== (string) $data['title_before'] ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $id,
						'post_title' => (string) $data['title_before'],
					)
				)
			);
		}

		MediaSmith_DB::update_log( $log_id, null, 'recovered' );
		MediaSmith_DB::mark_reverted( $log_id );
		clean_post_cache( $id );
		do_action( 'mediasmith_rename_reverted', $id, $log_id );
		if ( $problems ) {
			/* translators: %s: file names. */
			return new WP_Error( 'mediasmith_partial', sprintf( __( 'Recovered, but these files could not be moved back: %s', 'mediasmith' ), implode( ', ', $problems ) ) );
		}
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
		if ( (int) $log->reverted ) {
			return new WP_Error( 'mediasmith_reverted', __( 'This change was already undone.', 'mediasmith' ) );
		}
		if ( 'pending' === $log->status ) {
			return self::recover( $log_id );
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
