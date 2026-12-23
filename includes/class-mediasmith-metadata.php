<?php
/**
 * Alt text, title, caption, description and page meta descriptions.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Metadata writer.
 */
class MediaSmith_Metadata {


	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 99, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'exclude_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save_exclude_field' ), 10, 2 );
		add_action( 'wp_head', array( __CLASS__, 'print_meta_description' ), 2 );
	}

	/**
	 * Queue new uploads when the upload options are on. Both are off by default.
	 *
	 * @param  array $metadata      Metadata.
	 * @param  int   $attachment_id Attachment.
	 * @return array
	 */
	public static function on_upload( $metadata, $attachment_id ) {
		$alt    = (bool) MediaSmith_Settings::get( 'auto_alt_on_upload' );
		$rename = (bool) MediaSmith_Settings::get( 'rename_on_upload' );
		if ( ( $alt || $rename ) && wp_attachment_is_image( $attachment_id ) ) {
			$tasks = array();
			if ( $rename ) {
				$tasks[] = 'rename';
			}
			if ( $alt ) {
				$tasks[] = 'alt';
			}
			MediaSmith_Queue::enqueue( array( (int) $attachment_id ), $tasks, array( 'delay' => 5 ) );
		}
		return $metadata;
	}

	/**
	 * Whether an attachment title is just the filename WordPress copied in.
	 *
	 * @param  int $attachment_id Attachment.
	 * @return bool
	 */
	public static function title_is_filename( $attachment_id ) {
		$title = (string) get_post_field( 'post_title', $attachment_id );
		if ( '' === trim( $title ) ) {
			return true;
		}
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( self::title_equals_filename( $title, $file ) ) {
			return true;
		}
		// A title left over from before a rename (including one that still has the old extension).
		$log_id = MediaSmith_DB::latest_log_id( $attachment_id, 'rename' );
		if ( $log_id ) {
			$log = MediaSmith_DB::get_log( $log_id );
			if ( $log && ! empty( $log->data['old_attached'] ) && self::title_equals_filename( $title, $log->data['old_attached'] ) ) {
				return true;
			}
		}
		return (bool) array_intersect( array( 'camera', 'uuid', 'digits' ), MediaSmith_Filename::problems( strtolower( $title ) . '.jpg' ) );
	}

	/**
	 * Whether a title is just the filename, with or without its extension.
	 * Hyphens and underscores are treated as the same, and letter case is ignored.
	 *
	 * @param  string $title Title.
	 * @param  string $file  Path or basename (with or without extension).
	 * @return bool
	 */
	public static function title_equals_filename( $title, $file ) {
		$base       = basename( (string) $file );
		$stem       = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( $base, PATHINFO_FILENAME ) );
		$ext        = pathinfo( $base, PATHINFO_EXTENSION );
		$norm       = static function ( $value ) {
			$value = strtolower( (string) $value );
			$value = str_replace( array( '-', '_' ), '', $value );
			return preg_replace( '/[^a-z0-9]/', '', $value );
		};
		$candidates = array( $stem, $base );
		if ( '' !== $ext ) {
			$candidates[] = $stem . '.' . $ext;
		}
		$nt = $norm( $title );
		foreach ( $candidates as $candidate ) {
			if ( $nt === $norm( $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Generate and apply image metadata.
	 *
	 * @param  int       $attachment_id Attachment.
	 * @param  bool|null $overwrite     Overwrite existing values (null = setting).
	 * @param  bool      $dry_run       Only return what would change.
	 * @return array|WP_Error Changes: field => [old, new].
	 */
	public static function apply_alt( $attachment_id, $overwrite = null, $dry_run = false ) {
		$attachment_id = (int) $attachment_id;
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_not_image', __( 'Not an image.', 'mediasmith' ) );
		}
		if ( MediaSmith_Settings::is_excluded( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_excluded', __( 'This image is excluded from MediaSmith.', 'mediasmith' ) );
		}
		$overwrite = null === $overwrite ? (bool) MediaSmith_Settings::get( 'overwrite' ) : (bool) $overwrite;
		$post      = get_post( $attachment_id );
		$current   = array(
			'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'       => (string) $post->post_title,
			'caption'     => (string) $post->post_excerpt,
			'description' => (string) $post->post_content,
		);

		if ( MediaSmith_Settings::privacy_mode() ) {
			$n      = MediaSmith_Filename::view_number( $attachment_id );
			$alt    = strtr( (string) MediaSmith_Settings::get( 'privacy_alt' ), array( '{n}' => (string) $n ) );
			$wanted = array( 'alt' => MediaSmith_AI::truncate( $alt, 124 ) );
		} else {
			$s = MediaSmith_AI::describe_attachment( $attachment_id );
			if ( is_wp_error( $s ) ) {
				update_post_meta( $attachment_id, '_mediasmith_last_error', $s->get_error_message() );
				return $s;
			}
			$wanted = array( 'alt' => $s['alt'] );
			if ( MediaSmith_Settings::get( 'generate_title' ) ) {
				$wanted['title'] = $s['title'];
			}
			if ( MediaSmith_Settings::get( 'generate_caption' ) ) {
				$wanted['caption'] = $s['caption'];
			}
			if ( MediaSmith_Settings::get( 'generate_desc' ) ) {
				$wanted['description'] = $s['description'];
			}
		}

		$changes = array();
		foreach ( $wanted as $field => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$empty = '' === trim( $current[ $field ] ) || ( 'title' === $field && self::title_is_filename( $attachment_id ) );
			if ( ( $empty || $overwrite ) && $value !== $current[ $field ] ) {
				$changes[ $field ] = array( $current[ $field ], $value );
			}
		}
		if ( $dry_run || empty( $changes ) ) {
			return $changes;
		}

		if ( isset( $changes['alt'] ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $changes['alt'][1] );
		}
		$postarr = array( 'ID' => $attachment_id );
		$map     = array(
			'title'       => 'post_title',
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
		);
		foreach ( $map as $field => $col ) {
			if ( isset( $changes[ $field ] ) ) {
				$postarr[ $col ] = $changes[ $field ][1];
			}
		}
		if ( count( $postarr ) > 1 ) {
			wp_update_post( wp_slash( $postarr ) );
		}
		delete_post_meta( $attachment_id, '_mediasmith_last_error' );

		/* translators: %s: alt text. */
		$summary = isset( $changes['alt'] ) ? sprintf( __( 'Alt text: %s', 'mediasmith' ), $changes['alt'][1] ) : __( 'Updated image details', 'mediasmith' );
		$log_id  = MediaSmith_DB::add_log( $attachment_id, 'alt', $summary, array( 'changes' => $changes ) );
		if ( ! $log_id ) {
			// No undo record could be written: put the old values back
			// rather than make a change that cannot be undone.
			if ( isset( $changes['alt'] ) ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $changes['alt'][0] ) );
			}
			$rollback = array( 'ID' => $attachment_id );
			foreach ( $map as $field => $col ) {
				if ( isset( $changes[ $field ] ) ) {
					$rollback[ $col ] = $changes[ $field ][0];
				}
			}
			if ( count( $rollback ) > 1 ) {
				wp_update_post( wp_slash( $rollback ) );
			}
			return new WP_Error( 'mediasmith_journal', __( 'Could not write the undo log, so nothing was changed.', 'mediasmith' ) );
		}
		do_action( 'mediasmith_metadata_updated', $attachment_id, 'alt', $log_id );
		return $changes;
	}

	/**
	 * Where meta descriptions are stored on this site.
	 *
	 * @return string Meta key.
	 */
	public static function meta_key() {
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return 'rank_math_description';
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return '_yoast_wpseo_metadesc';
		}
		return '_mediasmith_meta_description';
	}

	/**
	 * Generate and save a meta description for a post or page.
	 *
	 * @param  int       $post_id   Post.
	 * @param  bool|null $overwrite Overwrite existing (null = setting).
	 * @param  bool      $dry_run   Only return the text.
	 * @return array|WP_Error [old, new] or empty array when skipped.
	 */
	public static function apply_meta_description( $post_id, $overwrite = null, $dry_run = false ) {
		$post_id   = (int) $post_id;
		$overwrite = null === $overwrite ? (bool) MediaSmith_Settings::get( 'overwrite' ) : (bool) $overwrite;
		$key       = self::meta_key();
		$old       = (string) get_post_meta( $post_id, $key, true );
		if ( '' !== trim( $old ) && ! $overwrite ) {
			return array();
		}
		$new = MediaSmith_AI::meta_description_for_post( $post_id );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( '' === $new || $new === $old ) {
			return array();
		}
		if ( ! $dry_run ) {
			update_post_meta( $post_id, $key, wp_slash( $new ) );
			$log_id = MediaSmith_DB::add_log(
				$post_id,
				'meta',
				/* translators: %s: meta description. */
				sprintf( __( 'Meta description: %s', 'mediasmith' ), $new ),
				array(
					'key' => $key,
					'old' => $old,
					'new' => $new,
				)
			);
			if ( ! $log_id ) {
				if ( '' === $old ) {
					delete_post_meta( $post_id, $key );
				} else {
					update_post_meta( $post_id, $key, wp_slash( $old ) );
				}
				return new WP_Error( 'mediasmith_journal', __( 'Could not write the undo log, so nothing was changed.', 'mediasmith' ) );
			}
			do_action( 'mediasmith_metadata_updated', $post_id, 'meta', $log_id );
		}
		return array( $old, $new );
	}

	/**
	 * Undo an alt or meta change.
	 *
	 * @param  int $log_id Log.
	 * @return true|WP_Error
	 */
	public static function revert( $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || ! in_array( $log->action, array( 'alt', 'meta' ), true ) ) {
			return new WP_Error( 'mediasmith_no_log', __( 'Undo entry not found.', 'mediasmith' ) );
		}
		if ( (int) $log->reverted ) {
			return new WP_Error( 'mediasmith_reverted', __( 'This change was already undone.', 'mediasmith' ) );
		}
		$id = (int) $log->object_id;
		// Never clobber a later hand edit: undo only when the current
		// values are still the ones MediaSmith wrote.
		if ( 'meta' === $log->action ) {
			if ( (string) get_post_meta( $id, $log->data['key'], true ) !== (string) $log->data['new'] ) {
				return new WP_Error( 'mediasmith_changed', __( 'The meta description was changed again after MediaSmith wrote it, so the undo was stopped. Edit it by hand if you still want the old text.', 'mediasmith' ) );
			}
		} else {
			$post    = get_post( $id );
			$current = array(
				'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'title'       => $post ? (string) $post->post_title : '',
				'caption'     => $post ? (string) $post->post_excerpt : '',
				'description' => $post ? (string) $post->post_content : '',
			);
			foreach ( (array) $log->data['changes'] as $field => $pair ) {
				if ( isset( $current[ $field ] ) && $current[ $field ] !== (string) $pair[1] ) {
					/* translators: %s: field name (alt, title, caption or description). */
					return new WP_Error( 'mediasmith_changed', sprintf( __( 'The %s was changed again after MediaSmith wrote it, so the undo was stopped. Edit it by hand if you still want the old text.', 'mediasmith' ), $field ) );
				}
			}
		}
		if ( 'meta' === $log->action ) {
			if ( '' === $log->data['old'] ) {
				delete_post_meta( $id, $log->data['key'] );
			} else {
				update_post_meta( $id, $log->data['key'], wp_slash( $log->data['old'] ) );
			}
		} else {
			$changes = (array) $log->data['changes'];
			if ( isset( $changes['alt'] ) ) {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $changes['alt'][0] ) );
			}
			$postarr = array( 'ID' => $id );
			foreach ( array(
				'title'       => 'post_title',
				'caption'     => 'post_excerpt',
				'description' => 'post_content',
			) as $field => $col ) {
				if ( isset( $changes[ $field ] ) ) {
					$postarr[ $col ] = $changes[ $field ][0];
				}
			}
			if ( count( $postarr ) > 1 ) {
				wp_update_post( wp_slash( $postarr ) );
			}
		}
		MediaSmith_DB::mark_reverted( $log_id );
		return true;
	}

	/**
	 * Print our own meta description only when no SEO plugin handles it.
	 */
	public static function print_meta_description() {
		if ( '_mediasmith_meta_description' !== self::meta_key() || ! is_singular() ) {
			return;
		}
		$desc = (string) get_post_meta( get_queried_object_id(), '_mediasmith_meta_description', true );
		if ( '' !== $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
	}

	/**
	 * Per-image exclude checkbox in the media modal and edit screen.
	 *
	 * @param  array   $fields Fields.
	 * @param  WP_Post $post   Attachment.
	 * @return array
	 */
	public static function exclude_field( $fields, $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$name                         = 'attachments[' . (int) $post->ID . '][mediasmith_exclude]';
		$checked                      = MediaSmith_Settings::is_excluded( $post->ID );
		$fields['mediasmith_exclude'] = array(
			'label' => __( 'MediaSmith', 'mediasmith' ),
			'input' => 'html',
			'html'  => '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />'
			. '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . ' /> '
			. esc_html__( 'Exclude this image (no AI, no rename)', 'mediasmith' ) . '</label>',
		);
		return $fields;
	}

	/**
	 * Save the exclude checkbox.
	 *
	 * @param  array $post       Post data.
	 * @param  array $attachment Attachment fields.
	 * @return array
	 */
	public static function save_exclude_field( $post, $attachment ) {
		if ( isset( $attachment['mediasmith_exclude'] ) && current_user_can( 'edit_post', $post['ID'] ) ) {
			if ( '1' === (string) $attachment['mediasmith_exclude'] ) {
				update_post_meta( $post['ID'], '_mediasmith_exclude', 1 );
			} else {
				delete_post_meta( $post['ID'], '_mediasmith_exclude' );
			}
		}
		return $post;
	}
}
