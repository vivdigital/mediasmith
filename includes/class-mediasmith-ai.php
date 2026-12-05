<?php
/**
 * AI facade: picks a provider, enforces privacy mode and cleans output.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * AI facade.
 */
class MediaSmith_AI {

	/**
	 * Provider override (tests).
	 *
	 * @var MediaSmith_Provider|null
	 */
	private static $provider = null;

	/**
	 * Set a provider (tests).
	 *
	 * @param MediaSmith_Provider|null $provider Provider.
	 */
	public static function set_provider( $provider ) {
		self::$provider = $provider;
	}

	/**
	 * Current provider.
	 *
	 * @return MediaSmith_Provider
	 */
	public static function provider() {
		if ( self::$provider ) {
			return self::$provider;
		}
		$name = defined( 'MEDIASMITH_PROVIDER' ) ? MEDIASMITH_PROVIDER : 'xai';
		if ( 'mock' === $name ) {
			$provider = new MediaSmith_Provider_Mock();
		} else {
			$provider = new MediaSmith_Provider_XAI(
				MediaSmith_Settings::api_key(),
				MediaSmith_Settings::get( 'model' ),
				array(
					'detail'    => MediaSmith_Settings::get( 'detail' ),
					'reasoning' => MediaSmith_Settings::get( 'reasoning' ),
				)
			);
		}
		return apply_filters( 'mediasmith_provider', $provider );
	}

	/**
	 * Whether AI calls are possible right now.
	 *
	 * @return bool
	 */
	public static function available() {
		if ( MediaSmith_Settings::privacy_mode() ) {
			return false;
		}
		if ( self::is_mock() ) {
			return true;
		}
		return '' !== MediaSmith_Settings::api_key() && MediaSmith_Settings::has_consent();
	}

	/**
	 * Whether the offline mock provider is active (no external calls).
	 *
	 * @return bool
	 */
	public static function is_mock() {
		return defined( 'MEDIASMITH_PROVIDER' ) && 'mock' === MEDIASMITH_PROVIDER;
	}

	/**
	 * Consent gate for external calls.
	 *
	 * @return true|WP_Error
	 */
	public static function check_consent() {
		if ( self::is_mock() || MediaSmith_Settings::has_consent() ) {
			return true;
		}
		return new WP_Error( 'mediasmith_consent', __( 'Nothing was sent: turn on "Send images to xAI" under Media > MediaSmith > Settings first.', 'mediasmith' ) );
	}

	/**
	 * Describe an attachment. Never sends anything in privacy mode or for excluded images.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error
	 */
	public static function describe_attachment( $attachment_id ) {
		if ( MediaSmith_Settings::privacy_mode() ) {
			return new WP_Error( 'mediasmith_privacy', __( 'Privacy mode is on, so images are never sent to the AI.', 'mediasmith' ) );
		}
		if ( MediaSmith_Settings::is_excluded( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_excluded', __( 'This image is excluded from MediaSmith.', 'mediasmith' ) );
		}
		if ( ! wp_attachment_is_image( $attachment_id ) || ! MediaSmith_Paths::is_raster( $attachment_id ) ) {
			return new WP_Error( 'mediasmith_not_image', __( 'Not an image.', 'mediasmith' ) );
		}
		$consent = self::check_consent();
		if ( is_wp_error( $consent ) ) {
			return $consent;
		}

		$cache_key = self::cache_key( $attachment_id );
		$cached    = get_post_meta( $attachment_id, '_mediasmith_suggestion', true );
		if ( is_array( $cached ) && ! empty( $cached['alt'] ) && isset( $cached['file'], $cached['key'] ) && basename( (string) get_attached_file( $attachment_id ) ) === $cached['file'] && $cache_key === $cached['key'] ) {
			return $cached;
		}

		$file = self::analysis_file( $attachment_id );
		if ( ! $file ) {
			return new WP_Error( 'mediasmith_unreadable', __( 'Image file not found.', 'mediasmith' ) );
		}
		// Send a clean, downscaled copy: no EXIF, GPS or other embedded metadata. The original is never touched.
		$copy = self::prepare_image( $file );
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}

		$parent = (int) wp_get_post_parent_id( $attachment_id );
		/**
		 * Fires with the stripped temporary copy just before it is sent.
		 *
		 * @param string $copy          Temporary file.
		 * @param int    $attachment_id Attachment.
		 */
		do_action( 'mediasmith_analysis_image', $copy, $attachment_id );
		$result = self::provider()->describe_image(
			$copy,
			array(
				'site_name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_context'  => (string) MediaSmith_Settings::get( 'site_context' ),
				'parent_title'  => $parent ? wp_strip_all_tags( get_the_title( $parent ) ) : '',
				'focus_keyword' => $parent ? self::focus_keyword( $parent ) : '',
				'language'      => self::language(),
			)
		);
		wp_delete_file( $copy );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$clean         = self::clean( $result );
		$clean['file'] = basename( (string) get_attached_file( $attachment_id ) );
		$clean['key']  = $cache_key;
		update_post_meta( $attachment_id, '_mediasmith_suggestion', $clean );
		return $clean;
	}

	/**
	 * A fresh cached suggestion, without calling the API.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array|null
	 */
	public static function cached_suggestion( $attachment_id ) {
		$cached = get_post_meta( $attachment_id, '_mediasmith_suggestion', true );
		if ( is_array( $cached ) && ! empty( $cached['alt'] ) && isset( $cached['file'], $cached['key'] ) && basename( (string) get_attached_file( $attachment_id ) ) === $cached['file'] && self::cache_key( $attachment_id ) === $cached['key'] ) {
			return $cached;
		}
		return null;
	}

	/**
	 * Pick a reasonably small rendition to send (saves tokens and bandwidth).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|false
	 */
	public static function analysis_file( $attachment_id ) {
		$full = get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( $full && is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
			foreach ( array( 'large', 'medium_large', 'medium' ) as $size ) {
				if ( ! empty( $meta['sizes'][ $size ]['file'] ) ) {
					$candidate = path_join( dirname( $full ), $meta['sizes'][ $size ]['file'] );
					if ( is_readable( $candidate ) && preg_match( '/\.(jpe?g|png|webp)$/i', $candidate ) ) {
						return $candidate;
					}
				}
			}
		}
		return ( $full && is_readable( $full ) ) ? $full : false;
	}

	/**
	 * Longest side, in pixels, of the copy sent for analysis.
	 *
	 * @return int
	 */
	public static function analysis_max() {
		$max = (int) MediaSmith_Settings::get( 'analysis_max' );
		return max( 256, min( 2048, (int) apply_filters( 'mediasmith_analysis_max', $max ? $max : 768 ) ) );
	}

	/**
	 * Suggestion cache key: changes with the model, prompt version and image settings.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string
	 */
	public static function cache_key( $attachment_id ) {
		return md5(
			implode(
				'|',
				array(
					self::is_mock() ? 'mock' : 'xai',
					(string) MediaSmith_Settings::get( 'model' ),
					MediaSmith_Provider_XAI::PROMPT_VERSION,
					self::analysis_max(),
					(string) MediaSmith_Settings::get( 'detail' ),
					self::language(),
					(string) MediaSmith_Settings::get( 'site_context' ),
					(string) wp_get_post_parent_id( $attachment_id ),
				)
			)
		);
	}

	/**
	 * Site language as a readable name, e.g. "German (Germany)".
	 *
	 * @return string Empty for US English (the default).
	 */
	public static function language() {
		$locale = (string) apply_filters( 'mediasmith_locale', determine_locale() );
		if ( '' === $locale || 'en_US' === $locale ) {
			return '';
		}
		$name = '';
		if ( class_exists( 'Locale' ) ) {
			$name = (string) Locale::getDisplayName( $locale, 'en' );
		}
		return ( '' !== $name && $name !== $locale ) ? $name . ' [' . $locale . ']' : 'the language of the locale ' . $locale;
	}

	/**
	 * Focus keyword of a post from Rank Math or Yoast SEO.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function focus_keyword( $post_id ) {
		$kw = (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		if ( '' === $kw ) {
			$kw = (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
		}
		$kw = trim( strtok( $kw, ',' ) );
		return (string) apply_filters( 'mediasmith_focus_keyword', mb_substr( wp_strip_all_tags( $kw ), 0, 80 ), $post_id );
	}

	/**
	 * Re-encode a downscaled copy into a temporary JPEG. Re-encoding drops EXIF,
	 * GPS, XMP and IPTC data. Never sends the original file.
	 *
	 * @param string $file Source image.
	 * @return string|WP_Error Temporary file path (caller deletes it).
	 */
	public static function prepare_image( $file ) {
		$max  = self::analysis_max();
		$dest = trailingslashit( get_temp_dir() ) . 'mediasmith-' . wp_generate_password( 12, false ) . '.jpg';
		$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( $size && function_exists( 'imagecreatefromstring' ) && function_exists( 'imagejpeg' ) ) {
			$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$src   = false === $bytes ? false : @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $src ) {
				$w     = imagesx( $src );
				$h     = imagesy( $src );
				$scale = min( 1, $max / max( 1, $w, $h ) );
				$nw    = max( 1, (int) round( $w * $scale ) );
				$nh    = max( 1, (int) round( $h * $scale ) );
				$dst   = imagecreatetruecolor( $nw, $nh );
				imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) ); // Transparent areas become white.
				imagecopyresampled( $dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h );
				$ok = imagejpeg( $dst, $dest, 82 );
				imagedestroy( $src );
				imagedestroy( $dst );
				if ( $ok && file_exists( $dest ) ) {
					return $dest;
				}
			}
		}

		// Fallback: the WordPress image editor (Imagick strips profiles when saving).
		$editor = wp_get_image_editor( $file );
		if ( ! is_wp_error( $editor ) ) {
			add_filter( 'image_strip_meta', '__return_true', 99 );
			$editor->resize( $max, $max, false );
			$editor->set_quality( 82 );
			$saved = $editor->save( $dest, 'image/jpeg' );
			remove_filter( 'image_strip_meta', '__return_true', 99 );
			if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && file_exists( $saved['path'] ) ) {
				return $saved['path'];
			}
		}
		return new WP_Error( 'mediasmith_strip_failed', __( 'Could not make a clean copy of the image (GD or Imagick is needed), so nothing was sent.', 'mediasmith' ) );
	}

	/**
	 * Clean model output.
	 *
	 * @param array $raw Raw keys.
	 * @return array
	 */
	public static function clean( array $raw ) {
		$out = array();
		foreach ( array( 'alt', 'title', 'caption', 'description', 'filename' ) as $key ) {
			$value       = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
			$value       = trim( wp_strip_all_tags( $value ) );
			$out[ $key ] = preg_replace( '/\s+/', ' ', $value );
		}
		$out['alt'] = self::clean_alt( $out['alt'] );
		return $out;
	}

	/**
	 * Alt text rules: no "image of", under 125 characters.
	 *
	 * @param string $alt Alt.
	 * @return string
	 */
	public static function clean_alt( $alt ) {
		$alt = preg_replace( '/^(an?\s+)?(image|picture|photo|photograph|graphic)\s+(of|showing)\s+/i', '', trim( (string) $alt ) );
		$alt = trim( $alt, " \t\n\r\0\x0B\"'" );
		$alt = self::truncate( $alt, 124 );
		return '' === $alt ? '' : ucfirst( $alt );
	}

	/**
	 * Truncate at a word boundary.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	public static function truncate( $text, $max ) {
		$text = trim( (string) $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max );
		$words = preg_replace( '/\s+\S*$/u', '', $cut );
		if ( is_string( $words ) && mb_strlen( $words ) > $max * 0.6 ) {
			$cut = $words;
		}
		return rtrim( $cut, ' ,;:-' );
	}

	/**
	 * Generate a meta description for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string|WP_Error
	 */
	public static function meta_description_for_post( $post_id ) {
		if ( MediaSmith_Settings::privacy_mode() && ! apply_filters( 'mediasmith_privacy_allow_text_meta', false, $post_id ) ) {
			return new WP_Error( 'mediasmith_privacy', __( 'Privacy mode is on, so page content is not sent to the AI.', 'mediasmith' ) );
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'mediasmith_no_post', __( 'Post not found.', 'mediasmith' ) );
		}
		$consent = self::check_consent();
		if ( is_wp_error( $consent ) ) {
			return $consent;
		}
		$text = wp_strip_all_tags( strip_shortcodes( $post->post_content ), true );
		if ( '' === trim( $text ) ) {
			$text = (string) $post->post_excerpt;
		}
		$text   = mb_substr( preg_replace( '/\s+/', ' ', $text ), 0, 3000 );
		$result = self::provider()->meta_description(
			wp_strip_all_tags( get_the_title( $post ) ),
			$text,
			array(
				'site_name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_context'  => (string) MediaSmith_Settings::get( 'site_context' ),
				'focus_keyword' => self::focus_keyword( $post->ID ),
				'language'      => self::language(),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = trim( wp_strip_all_tags( $result ), " \t\n\r\0\x0B\"'" );
		return self::truncate( preg_replace( '/\s+/', ' ', $result ), 160 );
	}
}
