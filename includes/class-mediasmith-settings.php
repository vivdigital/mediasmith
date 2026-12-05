<?php
/**
 * Settings storage and helpers.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings access.
 */
class MediaSmith_Settings {

	const OPTION     = 'mediasmith_settings';
	const KEY_OPTION = 'mediasmith_xai_key';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'model'               => 'grok-4.7',
			'privacy_mode'        => 0,
			'privacy_name'        => '{site}-{parent}-view-{n}',
			'privacy_alt'         => 'Patient result, view {n}',
			'auto_alt_on_upload'  => 0,
			'rename_on_upload'    => 0,
			'generate_title'      => 1,
			'generate_caption'    => 0,
			'generate_desc'       => 0,
			'overwrite'           => 0,
			'batch_size'          => 3,
			'batch_delay'         => 60,
			'max_slug_length'     => 60,
			'site_context'        => '',
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Update one setting.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public static function set( $key, $value ) {
		$all         = self::all();
		$all[ $key ] = $value;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Sanitize the settings array (Settings API callback).
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		foreach ( array( 'privacy_mode', 'auto_alt_on_upload', 'rename_on_upload', 'generate_title', 'generate_caption', 'generate_desc', 'overwrite', 'delete_on_uninstall' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		$out['model']           = isset( $input['model'] ) ? preg_replace( '/[^A-Za-z0-9._\-]/', '', (string) $input['model'] ) : $out['model'];
		$out['model']           = '' === $out['model'] ? self::defaults()['model'] : $out['model'];
		$out['privacy_name']    = isset( $input['privacy_name'] ) ? sanitize_text_field( $input['privacy_name'] ) : $out['privacy_name'];
		$out['privacy_alt']     = isset( $input['privacy_alt'] ) ? sanitize_text_field( $input['privacy_alt'] ) : $out['privacy_alt'];
		$out['site_context']    = isset( $input['site_context'] ) ? sanitize_textarea_field( $input['site_context'] ) : '';
		$out['batch_size']      = isset( $input['batch_size'] ) ? max( 1, min( 25, absint( $input['batch_size'] ) ) ) : $out['batch_size'];
		$out['batch_delay']     = isset( $input['batch_delay'] ) ? max( 10, min( 3600, absint( $input['batch_delay'] ) ) ) : $out['batch_delay'];
		$out['max_slug_length'] = isset( $input['max_slug_length'] ) ? max( 20, min( 100, absint( $input['max_slug_length'] ) ) ) : $out['max_slug_length'];

		if ( false === strpos( $out['privacy_name'], '{n}' ) ) {
			$out['privacy_name'] .= '-{n}';
		}

		// API key lives in its own non-autoloaded option. Blank keeps the saved key.
		if ( isset( $input['api_key'] ) && ! self::key_from_constant() ) {
			$key = trim( sanitize_text_field( wp_unslash( $input['api_key'] ) ) );
			if ( '' !== $key ) {
				update_option( self::KEY_OPTION, $key, false );
			}
		}
		if ( ! empty( $input['clear_api_key'] ) ) {
			delete_option( self::KEY_OPTION );
		}

		return $out;
	}

	/**
	 * Key from constant or environment, if set.
	 *
	 * @return string
	 */
	public static function key_from_constant() {
		if ( defined( 'MEDIASMITH_XAI_KEY' ) && MEDIASMITH_XAI_KEY ) {
			return (string) MEDIASMITH_XAI_KEY;
		}
		$env = getenv( 'MEDIASMITH_XAI_KEY' );
		return $env ? (string) $env : '';
	}

	/**
	 * The xAI API key. Never log or print this.
	 *
	 * @return string
	 */
	public static function api_key() {
		$key = self::key_from_constant();
		if ( '' !== $key ) {
			return $key;
		}
		return (string) get_option( self::KEY_OPTION, '' );
	}

	/**
	 * Whether privacy mode is on (constant wins).
	 *
	 * @return bool
	 */
	public static function privacy_mode() {
		if ( defined( 'MEDIASMITH_PRIVACY' ) ) {
			return (bool) MEDIASMITH_PRIVACY;
		}
		return (bool) self::get( 'privacy_mode' );
	}

	/**
	 * Whether privacy mode is forced by the constant.
	 *
	 * @return bool
	 */
	public static function privacy_locked() {
		return defined( 'MEDIASMITH_PRIVACY' );
	}

	/**
	 * Whether an attachment is excluded from MediaSmith.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_excluded( $attachment_id ) {
		return (bool) get_post_meta( $attachment_id, '_mediasmith_exclude', true );
	}
}
