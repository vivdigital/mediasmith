<?php
/**
 * REST endpoints for inline actions (media screens) and live queue progress.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST API.
 */
class MediaSmith_REST {

	const NS = 'mediasmith/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/attachments/(?P<id>\d+)/(?P<task>alt|preview|rename|exclude|include)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'attachment_action' ),
				'permission_callback' => array( __CLASS__, 'can_act' ),
				'args'                => array(
					'id'        => array(
						'sanitize_callback' => 'absint',
					),
					'overwrite' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/queue',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'queue' ),
				'permission_callback' => array( 'MediaSmith_Plugin', 'current_user_can_generate' ),
			)
		);
	}

	/**
	 * Permission: alt text, preview and exclude need the generate capability and
	 * edit rights on the image; renames touch the whole site and need manage_options.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_act( $request ) {
		$id   = (int) $request['id'];
		$task = (string) $request['task'];
		if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		if ( 'rename' === $task ) {
			return MediaSmith_Plugin::current_user_can();
		}
		return MediaSmith_Plugin::current_user_can_generate();
	}

	/**
	 * Run one action on one attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function attachment_action( $request ) {
		$id   = (int) $request['id'];
		$task = (string) $request['task'];
		delete_post_meta( $id, '_mediasmith_last_error' );

		if ( 'exclude' === $task || 'include' === $task ) {
			if ( 'exclude' === $task ) {
				update_post_meta( $id, '_mediasmith_exclude', 1 );
			} else {
				delete_post_meta( $id, '_mediasmith_exclude' );
			}
			return rest_ensure_response(
				array(
					'id'       => $id,
					'excluded' => 'exclude' === $task,
					'message'  => 'exclude' === $task ? __( 'Excluded from MediaSmith.', 'mediasmith' ) : __( 'Included in MediaSmith again.', 'mediasmith' ),
				)
			);
		}

		if ( 'preview' === $task ) {
			$result = MediaSmith_Settings::privacy_mode() ? MediaSmith_Renamer::plan( $id, true ) : MediaSmith_AI::describe_attachment( $id );
		} elseif ( 'alt' === $task ) {
			$result = MediaSmith_Metadata::apply_alt( $id, (bool) $request['overwrite'] );
		} else {
			$result = MediaSmith_Renamer::rename( $id, true );
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 400 ) );
		}

		$out = array(
			'id'    => $id,
			'alt'   => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'title' => get_the_title( $id ),
			'file'  => basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			'url'   => wp_get_attachment_url( $id ),
		);
		if ( 'rename' === $task ) {
			/* translators: %s: new file name. */
			$out['message'] = sprintf( __( 'Renamed to %s. Old URLs redirect.', 'mediasmith' ), $result['new_name'] );
		} elseif ( 'alt' === $task ) {
			$out['message'] = '' !== $out['alt'] ? __( 'Alt text saved.', 'mediasmith' ) : __( 'No change.', 'mediasmith' );
		} else {
			$out['suggestion'] = is_array( $result ) ? $result : array();
			$out['message']    = __( 'Suggestion ready.', 'mediasmith' );
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Queue progress.
	 *
	 * @return WP_REST_Response
	 */
	public static function queue() {
		return rest_ensure_response( MediaSmith_Queue::progress() );
	}
}
