<?php
/**
 * Cache purge after renames and undo: LiteSpeed Cache, optional Cloudflare
 * purge-by-URL, and an action for other caches.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache purging.
 */
class MediaSmith_Purge {

	const TOKEN_OPTION  = 'mediasmith_cf_token';
	const STATUS_OPTION = 'mediasmith_purge_status';
	const CF_CHUNK      = 30;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'mediasmith_renamed', array( __CLASS__, 'after_rename' ), 20, 3 );
		add_action( 'mediasmith_rename_reverted', array( __CLASS__, 'after_revert' ), 20, 2 );
	}

	/**
	 * After a rename.
	 *
	 * @param int   $attachment_id Attachment.
	 * @param array $plan          Plan.
	 * @param int   $log_id        Log entry.
	 */
	public static function after_rename( $attachment_id, $plan, $log_id ) {
		self::purge_for_log( (int) $attachment_id, (int) $log_id );
	}

	/**
	 * After an undo or recovery.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $log_id        Log entry.
	 */
	public static function after_revert( $attachment_id, $log_id ) {
		self::purge_for_log( (int) $attachment_id, (int) $log_id );
	}

	/**
	 * Purge every old and new file URL and every page whose content changed.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $log_id        Log entry.
	 * @return array { urls: string[], post_ids: int[] }
	 */
	public static function purge_for_log( $attachment_id, $log_id ) {
		$log = MediaSmith_DB::get_log( $log_id );
		if ( ! $log || ! is_array( $log->data ) ) {
			return array(
				'urls'     => array(),
				'post_ids' => array(),
			);
		}
		$origin = preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url() );
		$urls   = array();
		foreach ( isset( $log->data['paths'] ) ? (array) $log->data['paths'] : array() as $p ) {
			foreach ( array( $p[0], $p[1] ) as $path ) {
				$urls[] = $origin . implode( '/', array_map( 'rawurlencode', explode( '/', (string) $path ) ) );
			}
		}
		$post_ids = array( (int) $attachment_id );
		foreach ( isset( $log->data['touched'] ) ? (array) $log->data['touched'] : array() as $t ) {
			if ( 'post' === $t['type'] ) {
				$post_ids[] = (int) $t['id'];
			} elseif ( 'meta' === $t['type'] && ! empty( $t['post_id'] ) ) {
				$post_ids[] = (int) $t['post_id'];
			}
		}
		$post_ids = array_values( array_unique( array_filter( $post_ids ) ) );
		foreach ( $post_ids as $pid ) {
			$link = get_permalink( $pid );
			if ( $link && 'publish' === get_post_status( $pid ) ) {
				$urls[] = $link;
			}
		}
		$urls = array_values( array_unique( $urls ) );
		self::purge( $urls, $post_ids );
		return array(
			'urls'     => $urls,
			'post_ids' => $post_ids,
		);
	}

	/**
	 * Purge URLs and posts from every cache we know.
	 *
	 * @param string[] $urls     Absolute URLs.
	 * @param int[]    $post_ids Posts whose pages changed.
	 */
	public static function purge( array $urls, array $post_ids = array() ) {
		$status = array(
			'time'       => time(),
			'urls'       => count( $urls ),
			'litespeed'  => false,
			'cloudflare' => '',
		);

		if ( self::litespeed_active() ) {
			foreach ( $post_ids as $pid ) {
				do_action( 'litespeed_purge_post', (int) $pid ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API.
			}
			foreach ( $urls as $url ) {
				do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API.
			}
			$status['litespeed'] = true;
		}

		if ( self::cloudflare_configured() && $urls ) {
			$status['cloudflare'] = self::cloudflare_purge( $urls );
		}

		/**
		 * Purge these URLs from any other cache or CDN.
		 *
		 * @param string[] $urls     Absolute URLs (old and new file URLs and changed pages).
		 * @param int[]    $post_ids Posts whose content changed.
		 */
		do_action( 'mediasmith_purge_urls', $urls, $post_ids );
		update_option( self::STATUS_OPTION, $status, false );
	}

	/**
	 * Whether LiteSpeed Cache is active.
	 *
	 * @return bool
	 */
	public static function litespeed_active() {
		return defined( 'LSCWP_V' ) || class_exists( 'LiteSpeed\Core' );
	}

	/**
	 * Cloudflare zone ID from settings.
	 *
	 * @return string
	 */
	public static function cloudflare_zone() {
		return (string) MediaSmith_Settings::get( 'cf_zone' );
	}

	/**
	 * Cloudflare API token (zone-scoped Cache Purge). Never print this.
	 *
	 * @return string
	 */
	public static function cloudflare_token() {
		if ( defined( 'MEDIASMITH_CF_TOKEN' ) && MEDIASMITH_CF_TOKEN ) {
			return (string) MEDIASMITH_CF_TOKEN;
		}
		return (string) get_option( self::TOKEN_OPTION, '' );
	}

	/**
	 * Whether Cloudflare purge is set up.
	 *
	 * @return bool
	 */
	public static function cloudflare_configured() {
		return '' !== self::cloudflare_zone() && '' !== self::cloudflare_token();
	}

	/**
	 * Purge URLs at Cloudflare in chunks.
	 *
	 * @param string[] $urls URLs.
	 * @return string 'ok' or an error summary (never includes the token).
	 */
	public static function cloudflare_purge( array $urls ) {
		$zone = self::cloudflare_zone();
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $zone ) ) {
			return __( 'Cloudflare zone ID looks wrong.', 'mediasmith' );
		}
		$errors = array();
		foreach ( array_chunk( $urls, self::CF_CHUNK ) as $chunk ) {
			$response = wp_remote_post(
				'https://api.cloudflare.com/client/v4/zones/' . $zone . '/purge_cache',
				array(
					'timeout' => 15,
					'headers' => array(
						'Authorization' => 'Bearer ' . self::cloudflare_token(),
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( array( 'files' => array_values( $chunk ) ) ),
				)
			);
			if ( is_wp_error( $response ) ) {
				$errors[] = $response->get_error_message();
				continue;
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( empty( $body['success'] ) ) {
				$msg      = isset( $body['errors'][0]['message'] ) ? (string) $body['errors'][0]['message'] : (string) wp_remote_retrieve_response_code( $response );
				$errors[] = wp_strip_all_tags( $msg );
			}
		}
		return $errors ? implode( '; ', array_unique( $errors ) ) : 'ok';
	}

	/**
	 * Last purge result for the settings screen.
	 *
	 * @return array|null
	 */
	public static function last_status() {
		$s = get_option( self::STATUS_OPTION );
		return is_array( $s ) ? $s : null;
	}
}
