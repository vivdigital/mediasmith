<?php
/**
 * Cache purge after renames, undo and metadata changes: LiteSpeed Cache,
 * WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer,
 * Hostinger (via LiteSpeed), Breeze, WP Fastest Cache, optional Cloudflare
 * purge-by-URL, and actions for other caches.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache purging.
 */
class MediaSmith_Purge {

	const TOKEN_OPTION   = 'mediasmith_cf_token';
	const STATUS_OPTION  = 'mediasmith_purge_status';
	const HINT_TRANSIENT = 'mediasmith_cache_hint';
	const CF_CHUNK       = 30;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'mediasmith_renamed', array( __CLASS__, 'after_rename' ), 20, 3 );
		add_action( 'mediasmith_rename_reverted', array( __CLASS__, 'after_revert' ), 20, 2 );
		add_action( 'mediasmith_metadata_updated', array( __CLASS__, 'after_metadata' ), 20, 3 );
	}

	/**
	 * After a rename.
	 *
	 * @param int   $attachment_id Attachment.
	 * @param array $plan          Plan.
	 * @param int   $log_id        Log entry.
	 */
	public static function after_rename( $attachment_id, $plan, $log_id ) {
		self::purge_for_log( (int) $attachment_id, (int) $log_id, 'rename' );
	}

	/**
	 * After an undo or recovery.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $log_id        Log entry.
	 */
	public static function after_revert( $attachment_id, $log_id ) {
		self::purge_for_log( (int) $attachment_id, (int) $log_id, 'rename' );
	}

	/**
	 * After alt text or a meta description is written.
	 *
	 * @param int    $post_id Post or attachment.
	 * @param string $kind    'alt' or 'meta'.
	 * @param int    $log_id  Log entry.
	 */
	public static function after_metadata( $post_id, $kind = '', $log_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Kind and log are for the action signature.
		$post_id  = (int) $post_id;
		$post_ids = array_values( array_unique( array_filter( array( $post_id, (int) wp_get_post_parent_id( $post_id ) ) ) ) );
		$urls     = array();
		foreach ( $post_ids as $pid ) {
			$link   = get_permalink( $pid );
			$status = get_post_status( $pid );
			if ( $link && $status && in_array( $status, array( 'publish', 'inherit' ), true ) ) {
				$urls[] = $link;
			}
		}
		self::purge( array_values( array_unique( $urls ) ), $post_ids, 'metadata' );
	}

	/**
	 * Purge every old and new file URL and every page whose content changed.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param int    $log_id        Log entry.
	 * @param string $context       'rename' or 'metadata'.
	 * @return array { urls: string[], post_ids: int[] }
	 */
	public static function purge_for_log( $attachment_id, $log_id, $context = 'rename' ) {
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
		self::purge( $urls, $post_ids, $context );
		return array(
			'urls'     => $urls,
			'post_ids' => $post_ids,
		);
	}

	/**
	 * Known cache plugins and whether each one is active.
	 *
	 * @return array<string, array{label: string, active: bool}>
	 */
	public static function integrations() {
		$items = array(
			'litespeed'   => array(
				'label'  => __( 'LiteSpeed Cache', 'mediasmith' ),
				'active' => self::litespeed_active(),
			),
			'hostinger'   => array(
				'label'  => __( 'Hostinger Tools', 'mediasmith' ),
				'active' => self::hostinger_active(),
			),
			'wp_rocket'   => array(
				'label'  => __( 'WP Rocket', 'mediasmith' ),
				'active' => function_exists( 'rocket_clean_files' ) || function_exists( 'rocket_clean_domain' ),
			),
			'w3tc'        => array(
				'label'  => __( 'W3 Total Cache', 'mediasmith' ),
				'active' => function_exists( 'w3tc_flush_url' ) || function_exists( 'w3tc_flush_all' ),
			),
			'super_cache' => array(
				'label'  => __( 'WP Super Cache', 'mediasmith' ),
				'active' => function_exists( 'wpsc_delete_url_cache' ) || defined( 'WPCACHEHOME' ),
			),
			'siteground'  => array(
				'label'  => __( 'SiteGround Optimizer', 'mediasmith' ),
				'active' => function_exists( 'sg_cachepress_purge_cache' ) || function_exists( 'sg_cachepress_purge_everything' ),
			),
			'breeze'      => array(
				'label'  => __( 'Breeze', 'mediasmith' ),
				'active' => defined( 'BREEZE_VERSION' ) || class_exists( 'Breeze_PurgeCache', false ),
			),
			'wpfc'        => array(
				'label'  => __( 'WP Fastest Cache', 'mediasmith' ),
				'active' => function_exists( 'wpfc_clear_cache_by_url' ) || function_exists( 'wpfc_clear_all_cache' ) || class_exists( 'WpFastestCache', false ),
			),
		);

		/**
		 * Cache integrations MediaSmith can talk to.
		 *
		 * @param array<string, array{label: string, active: bool}> $items Integrations.
		 */
		return (array) apply_filters( 'mediasmith_cache_integrations', $items );
	}

	/**
	 * Active cache plugins (id => label). Hostinger Tools is listed when present,
	 * but page cache on Hostinger is purged through LiteSpeed Cache.
	 *
	 * @return array<string, string>
	 */
	public static function detected() {
		$found = array();
		foreach ( self::integrations() as $id => $item ) {
			if ( ! empty( $item['active'] ) && ! empty( $item['label'] ) ) {
				$found[ $id ] = $item['label'];
			}
		}
		if ( self::cloudflare_configured() ) {
			$found['cloudflare'] = __( 'Cloudflare', 'mediasmith' );
		}

		/**
		 * Detected caches, used for Settings and the "please clear your cache" notice.
		 *
		 * @param array<string, string> $found id => label.
		 */
		return (array) apply_filters( 'mediasmith_detected_caches', $found );
	}

	/**
	 * Whether we can actually send a purge to at least one cache.
	 * Hostinger Tools alone does not count: it follows LiteSpeed.
	 *
	 * @param array<string, string>|null $detected Detected caches, or null to look up.
	 * @return bool
	 */
	public static function can_purge( $detected = null ) {
		$detected = is_array( $detected ) ? $detected : self::detected();
		unset( $detected['hostinger'] );
		if ( $detected ) {
			return true;
		}
		return (bool) has_action( 'mediasmith_purge_urls' ) || (bool) has_action( 'mediasmith_purge_cache' );
	}

	/**
	 * Purge URLs and posts from every cache we know.
	 *
	 * @param string[] $urls     Absolute URLs.
	 * @param int[]    $post_ids Posts whose pages changed.
	 * @param string   $context  'rename' (hint if nothing is detected) or 'metadata'.
	 */
	public static function purge( array $urls, array $post_ids = array(), $context = 'rename' ) {
		$detected = self::detected();
		$status   = array(
			'time'       => time(),
			'urls'       => count( $urls ),
			'caches'     => array_keys( $detected ),
			'litespeed'  => isset( $detected['litespeed'] ),
			'cloudflare' => '',
		);

		if ( isset( $detected['litespeed'] ) ) {
			self::purge_litespeed( $urls, $post_ids );
		}
		if ( isset( $detected['wp_rocket'] ) ) {
			self::purge_wp_rocket( $urls, $post_ids );
		}
		if ( isset( $detected['w3tc'] ) ) {
			self::purge_w3tc( $urls, $post_ids );
		}
		if ( isset( $detected['super_cache'] ) ) {
			self::purge_super_cache( $urls, $post_ids );
		}
		if ( isset( $detected['siteground'] ) ) {
			self::purge_siteground( $urls, $post_ids );
		}
		if ( isset( $detected['breeze'] ) ) {
			self::purge_breeze( $urls, $post_ids );
		}
		if ( isset( $detected['wpfc'] ) ) {
			self::purge_wpfc( $urls, $post_ids );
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

		/**
		 * A cache plugin or CDN can hook here to purge after MediaSmith changes files or metadata.
		 *
		 * @param string[] $urls      Absolute URLs.
		 * @param int[]    $post_ids  Posts whose content changed.
		 * @param string   $context   'rename' or 'metadata'.
		 * @param array    $detected  Detected caches (id => label).
		 */
		do_action( 'mediasmith_purge_cache', $urls, $post_ids, $context, $detected );

		if ( 'rename' === $context && ! self::can_purge( $detected ) ) {
			set_transient( self::HINT_TRANSIENT, 1, DAY_IN_SECONDS );
		}

		update_option( self::STATUS_OPTION, $status, false );
	}

	/**
	 * LiteSpeed Cache (also used on Hostinger).
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_litespeed( array $urls, array $post_ids ) {
		foreach ( $post_ids as $pid ) {
			do_action( 'litespeed_purge_post', (int) $pid ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API.
		}
		foreach ( $urls as $url ) {
			do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API.
		}
	}

	/**
	 * WP Rocket: per-URL and per-post, or the whole domain if that is all it offers.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_wp_rocket( array $urls, array $post_ids ) {
		if ( function_exists( 'rocket_clean_files' ) && $urls ) {
			rocket_clean_files( $urls );
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			foreach ( $post_ids as $pid ) {
				rocket_clean_post( (int) $pid );
			}
		}
		if ( ! function_exists( 'rocket_clean_files' ) && ! function_exists( 'rocket_clean_post' ) && function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
	}

	/**
	 * W3 Total Cache.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_w3tc( array $urls, array $post_ids ) {
		if ( function_exists( 'w3tc_flush_url' ) ) {
			foreach ( $urls as $url ) {
				w3tc_flush_url( $url );
			}
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			foreach ( $post_ids as $pid ) {
				w3tc_flush_post( (int) $pid );
			}
		}
		if ( ! function_exists( 'w3tc_flush_url' ) && ! function_exists( 'w3tc_flush_post' ) && function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
	}

	/**
	 * WP Super Cache.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_super_cache( array $urls, array $post_ids ) {
		if ( function_exists( 'wpsc_delete_url_cache' ) ) {
			foreach ( $urls as $url ) {
				wpsc_delete_url_cache( $url );
			}
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			foreach ( $post_ids as $pid ) {
				wpsc_delete_post_cache( (int) $pid );
			}
		} elseif ( function_exists( 'wp_cache_post_change' ) ) {
			foreach ( $post_ids as $pid ) {
				wp_cache_post_change( (int) $pid );
			}
		}
		if ( ! function_exists( 'wpsc_delete_url_cache' ) && ! function_exists( 'wpsc_delete_post_cache' ) && ! function_exists( 'wp_cache_post_change' ) && function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
	}

	/**
	 * SiteGround Optimizer. The public helper accepts a URL, or flushes everything.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_siteground( array $urls, array $post_ids ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Posts are unused: SG exposes a URL or full-cache helper.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			if ( $urls ) {
				foreach ( $urls as $url ) {
					sg_cachepress_purge_cache( $url );
				}
			} else {
				sg_cachepress_purge_cache();
			}
			return;
		}
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
		}
	}

	/**
	 * Breeze (Cloudways): URL and post helpers, or a full flush.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_breeze( array $urls, array $post_ids ) {
		$did = false;
		if ( function_exists( 'breeze_purge_local_cache_for_urls' ) && $urls ) {
			$base = function_exists( 'breeze_get_cache_base_path' ) ? breeze_get_cache_base_path() : '';
			breeze_purge_local_cache_for_urls( $urls, $base );
			$did = true;
		}
		if ( class_exists( 'Breeze_PurgeCache', false ) && is_callable( array( 'Breeze_PurgeCache', 'purge_varnish_urls' ) ) && $urls ) {
			Breeze_PurgeCache::purge_varnish_urls( $urls );
			$did = true;
		}
		if ( class_exists( 'Breeze_PurgeCache', false ) ) {
			foreach ( $post_ids as $pid ) {
				do_action( 'purge_post_cache', (int) $pid ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze documented hook.
			}
			$did = true;
		}
		if ( ! $did && class_exists( 'Breeze_PurgeCache', false ) && is_callable( array( 'Breeze_PurgeCache', 'breeze_cache_flush' ) ) ) {
			Breeze_PurgeCache::breeze_cache_flush();
		}
	}

	/**
	 * WP Fastest Cache: per-URL and per-post, or a full flush.
	 *
	 * @param string[] $urls     URLs.
	 * @param int[]    $post_ids Posts.
	 */
	public static function purge_wpfc( array $urls, array $post_ids ) {
		if ( function_exists( 'wpfc_clear_cache_by_url' ) ) {
			foreach ( $urls as $url ) {
				wpfc_clear_cache_by_url( $url );
			}
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			foreach ( $post_ids as $pid ) {
				wpfc_clear_post_cache_by_id( (int) $pid );
			}
		}
		if ( ! function_exists( 'wpfc_clear_cache_by_url' ) && ! function_exists( 'wpfc_clear_post_cache_by_id' ) && function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache();
		}
	}

	/**
	 * Whether LiteSpeed Cache is active.
	 *
	 * @return bool
	 */
	public static function litespeed_active() {
		return defined( 'LSCWP_V' ) || class_exists( 'LiteSpeed\Core', false );
	}

	/**
	 * Whether the Hostinger Tools plugin is present.
	 * Hostinger page cache is LiteSpeed; Hostinger Tools also flushes hCDN after a LiteSpeed purge-all.
	 *
	 * @return bool
	 */
	public static function hostinger_active() {
		return defined( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ) || class_exists( '\Hostinger\Cdn\CachePurger', false );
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
