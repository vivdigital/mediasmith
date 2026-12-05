<?php
/**
 * Filename analysis and slug building.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filename helpers.
 */
class MediaSmith_Filename {

	/**
	 * Why a filename looks random or messy. Empty array means it looks fine.
	 *
	 * @param string $filename Basename with extension.
	 * @return string[] Reason codes.
	 */
	public static function problems( $filename ) {
		$reasons = array();
		$ext     = pathinfo( $filename, PATHINFO_EXTENSION );
		$stem    = pathinfo( $filename, PATHINFO_FILENAME );
		$stem    = preg_replace( '/-(scaled|rotated)$/', '', $stem );

		if ( preg_match( '/\s|%20/', $filename ) ) {
			$reasons[] = 'spaces';
		}
		if ( strtolower( $filename ) !== $filename ) {
			$reasons[] = 'uppercase';
		}
		if ( preg_match( '/^(img|dsc|dscn|dscf|dcim|pxl|mvimg|vid|photo|image|scan|screenshot|screen[\s_\-]?shot|capture|untitled|unnamed|whatsapp[\s_\-]image|fb[\s_\-]img|received|wp|gopr|sam)(?:[\s_\-]*\d+|$)/i', $stem ) ) {
			$reasons[] = 'camera';
		}
		if ( preg_match( '/[0-9a-f]{8}[\-_]?[0-9a-f]{4}[\-_]?[0-9a-f]{4}[\-_]?[0-9a-f]{4}[\-_]?[0-9a-f]{12}/i', $stem ) || preg_match( '/^[0-9a-f]{16,}$/i', str_replace( array( '-', '_' ), '', $stem ) ) ) {
			$reasons[] = 'uuid';
		}
		if ( preg_match( '/(^|[\s_\-])copy([\s_\-]|$)|\(\d+\)/i', $stem ) ) {
			$reasons[] = 'copy';
		}
		$letters = preg_match_all( '/[a-z]/i', $stem );
		$digits  = preg_match_all( '/\d/', $stem );
		if ( $digits >= 5 && $digits > $letters ) {
			$reasons[] = 'digits';
		}
		if ( '' !== $ext && strtolower( $ext ) !== $ext && ! in_array( 'uppercase', $reasons, true ) ) {
			$reasons[] = 'uppercase';
		}
		if ( strpos( $stem, '_' ) !== false ) {
			$reasons[] = 'underscores';
		}
		return array_values( array_unique( (array) apply_filters( 'mediasmith_filename_problems', $reasons, $filename ) ) );
	}

	/**
	 * Whether a name needs renaming.
	 *
	 * @param string $filename Basename.
	 * @return bool
	 */
	public static function needs_rename( $filename ) {
		$problems = self::problems( $filename );
		// Underscores alone are not worth a rename.
		return ! empty( array_diff( $problems, array( 'underscores' ) ) );
	}

	/**
	 * Turn words into a lowercase hyphenated slug of at most $max characters.
	 *
	 * @param string $text Words.
	 * @param int    $max  Max length.
	 * @return string
	 */
	public static function slugify( $text, $max = 60 ) {
		$text = remove_accents( (string) $text );
		$text = strtolower( $text );
		$text = preg_replace( '/[^a-z0-9]+/', '-', $text );
		$text = trim( preg_replace( '/-+/', '-', $text ), '-' );

		// Drop filler words.
		$stop  = array( 'a', 'an', 'the', 'of', 'and', 'with', 'on', 'in', 'image', 'photo', 'picture', 'showing' );
		$parts = array_values(
			array_filter(
				explode( '-', $text ),
				static function ( $w ) use ( $stop ) {
					return '' !== $w && ! in_array( $w, $stop, true );
				}
			)
		);

		$slug = '';
		foreach ( $parts as $part ) {
			$next = '' === $slug ? $part : $slug . '-' . $part;
			if ( strlen( $next ) > $max ) {
				break;
			}
			$slug = $next;
		}
		if ( '' === $slug && ! empty( $parts ) ) {
			$slug = substr( $parts[0], 0, $max );
		}
		return $slug;
	}

	/**
	 * Normalize an extension to lowercase.
	 *
	 * @param string $ext Extension.
	 * @return string
	 */
	public static function ext( $ext ) {
		return strtolower( (string) $ext );
	}

	/**
	 * Fill the privacy-mode name pattern.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $pattern       Pattern with {site}, {parent}, {n}, {id}.
	 * @param int    $n             View number.
	 * @return string
	 */
	public static function privacy_stem( $attachment_id, $pattern, $n ) {
		$parent = (int) wp_get_post_parent_id( $attachment_id );
		$site   = self::slugify( get_bloginfo( 'name' ), 20 );
		$pslug  = $parent ? self::slugify( (string) get_post_field( 'post_name', $parent ), 30 ) : 'media';
		$stem   = strtr(
			$pattern,
			array(
				'{site}'   => '' === $site ? 'site' : $site,
				'{parent}' => '' === $pslug ? 'media' : $pslug,
				'{n}'      => (string) (int) $n,
				'{id}'     => (string) (int) $attachment_id,
			)
		);
		$stem   = strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', $stem ) );
		return trim( preg_replace( '/-+/', '-', $stem ), '-' );
	}

	/**
	 * Position (1-based) of an attachment among its siblings, for "view N".
	 *
	 * @param int $attachment_id Attachment.
	 * @return int
	 */
	public static function view_number( $attachment_id ) {
		$parent   = (int) wp_get_post_parent_id( $attachment_id );
		$siblings = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_parent'    => $parent,
				'post_mime_type' => 'image',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
				'no_found_rows'  => true,
			)
		);
		$pos      = array_search( (int) $attachment_id, array_map( 'intval', $siblings ), true );
		return false === $pos ? 1 : $pos + 1;
	}
}
