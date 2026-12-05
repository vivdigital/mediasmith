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
		MediaSmith_DB::maybe_upgrade();
		MediaSmith_Redirects::init();
		MediaSmith_Queue::init();
		MediaSmith_Metadata::init();
		MediaSmith_REST::init();
		MediaSmith_Purge::init();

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
	 * Capability for alt text generation (Editors by default).
	 *
	 * @return string
	 */
	public static function generate_capability() {
		return (string) apply_filters( 'mediasmith_generate_capability', 'mediasmith_generate' );
	}

	/**
	 * Whether the current user can generate alt text. Administrators always can.
	 *
	 * @return bool
	 */
	public static function current_user_can_generate() {
		return current_user_can( self::generate_capability() ) || self::current_user_can();
	}

	/**
	 * Give the generate capability to Administrators and Editors.
	 */
	public static function add_caps() {
		foreach ( (array) apply_filters( 'mediasmith_generate_roles', array( 'administrator', 'editor' ) ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role && ! $role->has_cap( 'mediasmith_generate' ) ) {
				$role->add_cap( 'mediasmith_generate' );
			}
		}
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
