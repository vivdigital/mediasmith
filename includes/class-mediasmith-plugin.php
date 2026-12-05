<?php
/**
 * Bootstrap and hook wiring.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
class MediaSmith_Plugin {

	/**
	 * Wire up hooks.
	 */
	public static function init() {
		load_plugin_textdomain( 'mediasmith', false, dirname( plugin_basename( MEDIASMITH_FILE ) ) . '/languages' );

		MediaSmith_DB::maybe_upgrade();
		MediaSmith_Redirects::init();
		MediaSmith_Queue::init();
		MediaSmith_Metadata::init();

		if ( is_admin() ) {
			MediaSmith_Admin::init();
		}
	}

	/**
	 * Capability required to run MediaSmith actions (renames touch site-wide content).
	 *
	 * @return string
	 */
	public static function capability() {
		return (string) apply_filters( 'mediasmith_capability', 'manage_options' );
	}

	/**
	 * Whether the current user can run MediaSmith.
	 *
	 * @return bool
	 */
	public static function current_user_can() {
		return current_user_can( self::capability() );
	}
}
