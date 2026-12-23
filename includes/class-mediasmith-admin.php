<?php
/**
 * Admin screens: Media > MediaSmith (Library, Queue, Undo log, Settings tabs) and Media Library bulk actions.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class MediaSmith_Admin {

	const PAGE        = 'mediasmith';
	const RUN_NOW_MAX = 10;
	const PER_PAGE    = 20;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mediasmith_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_mediasmith_undo', array( __CLASS__, 'handle_undo' ) );
		add_action( 'admin_post_mediasmith_queue', array( __CLASS__, 'handle_queue_control' ) );
		add_action( 'admin_post_mediasmith_usage_reset', array( __CLASS__, 'handle_usage_reset' ) );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'library_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'library_bulk_handler' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_recover' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'media_assets' ) );
		add_filter( 'media_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'action_field' ), 20, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( MEDIASMITH_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Media menu entry.
	 */
	public static function menu() {
		$cap = MediaSmith_Plugin::current_user_can() ? MediaSmith_Plugin::capability() : MediaSmith_Plugin::generate_capability();
		add_media_page( __( 'MediaSmith', 'mediasmith' ), __( 'MediaSmith', 'mediasmith' ), $cap, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'mediasmith' ) . '</a>' );
		return $links;
	}

	/**
	 * Admin URL helper.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'upload.php' ) );
	}

	/**
	 * CSS.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'media_page_' . self::PAGE === $hook ) {
			wp_enqueue_style( 'mediasmith-admin', MEDIASMITH_URL . 'assets/admin.css', array(), MEDIASMITH_VERSION );
			self::script();
		} elseif ( in_array( $hook, array( 'upload.php', 'post.php' ), true ) ) {
			self::script();
		}
	}

	/**
	 * Script for the Media modal (Media Library grid and the editor).
	 */
	public static function media_assets() {
		if ( is_admin() ) {
			self::script();
		}
	}

	/**
	 * Enqueue the admin script with its settings.
	 */
	private static function script() {
		if ( ! MediaSmith_Plugin::current_user_can_generate() || wp_script_is( 'mediasmith-admin', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'mediasmith-admin', MEDIASMITH_URL . 'assets/admin.css', array(), MEDIASMITH_VERSION );
		wp_enqueue_script( 'mediasmith-admin', MEDIASMITH_URL . 'assets/admin.js', array(), MEDIASMITH_VERSION, true );
		wp_localize_script(
			'mediasmith-admin',
			'mediasmithAdmin',
			array(
				'rest'             => esc_url_raw( rest_url( MediaSmith_REST::NS ) ),
				'nonce'            => wp_create_nonce( 'wp_rest' ),
				'confirmOverwrite' => __( 'This replaces the meta description on every published post and page, including ones written by hand. Continue?', 'mediasmith' ),
				'confirmUndo'      => __( 'Undo this change?', 'mediasmith' ),
				'confirmRename'    => __( 'Rename this file? Every reference is updated, the old URL redirects, and you can undo it from the MediaSmith undo log.', 'mediasmith' ),
				'confirmAlt'       => __( 'Replace the existing alt text?', 'mediasmith' ),
				'working'          => __( 'Working...', 'mediasmith' ),
				'failed'           => __( 'Something went wrong.', 'mediasmith' ),
				'waiting'          => __( 'waiting', 'mediasmith' ),
				'processing'       => __( 'Processing', 'mediasmith' ),
				'nextRun'          => __( 'Next batch', 'mediasmith' ),
				'nextRunNow'       => __( 'any moment', 'mediasmith' ),
				'stale'            => __( 'The scheduler looks stalled (WP-Cron only runs when someone visits the site). Use "Run next batch now", or set up a real cron job.', 'mediasmith' ),
				'paused'           => __( 'Paused after a rate limit until', 'mediasmith' ),
				'empty'            => __( 'The queue is empty.', 'mediasmith' ),
			)
		);
	}

	/**
	 * Inline action buttons.
	 *
	 * @param int  $id           Attachment.
	 * @param bool $as_link      Links (list rows) instead of buttons.
	 * @param bool $with_exclude Include the exclude/include toggle.
	 * @return string HTML.
	 */
	public static function action_buttons( $id, $as_link = false, $with_exclude = true ) {
		$id = (int) $id;
		if ( ! MediaSmith_Plugin::current_user_can_generate() || ! current_user_can( 'edit_post', $id ) || ! wp_attachment_is_image( $id ) ) {
			return '';
		}
		$excluded = MediaSmith_Settings::is_excluded( $id );
		$actions  = array();
		if ( ! $excluded ) {
			$actions['alt'] = __( 'Generate alt text', 'mediasmith' );
			if ( MediaSmith_Plugin::current_user_can() && MediaSmith_Paths::is_raster( $id ) ) {
				$actions['rename'] = __( 'SEO rename', 'mediasmith' );
			}
		}
		if ( $with_exclude ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- an action name, not a query argument.
			$actions[ $excluded ? 'include' : 'exclude' ] = $excluded ? __( 'Include in MediaSmith', 'mediasmith' ) : __( 'Exclude from MediaSmith', 'mediasmith' );
		}
		if ( ! $actions ) {
			return '';
		}
		$html = '';
		foreach ( $actions as $task => $label ) {
			if ( $as_link ) {
				$html .= '<a href="#" class="mediasmith-action" data-id="' . $id . '" data-task="' . esc_attr( $task ) . '">' . esc_html( $label ) . '</a> ';
			} else {
				$html .= '<button type="button" class="button button-small mediasmith-action" data-id="' . $id . '" data-task="' . esc_attr( $task ) . '">' . esc_html( $label ) . '</button> ';
			}
		}
		return $html . '<span class="mediasmith-action-status" data-id="' . $id . '" role="status" aria-live="polite"></span>';
	}

	/**
	 * Row actions in the Media Library list view.
	 *
	 * @param array   $actions Actions.
	 * @param WP_Post $post    Attachment.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		$html = self::action_buttons( $post->ID, true );
		if ( '' === $html ) {
			return $actions;
		}
		// One row action per link, so WordPress separates them; the status goes on the last.
		preg_match_all( '#<a [^>]*class="mediasmith-action"[^>]*>.*?</a>#', $html, $links );
		preg_match( '#<span class="mediasmith-action-status".*?</span>#', $html, $status );
		foreach ( $links[0] as $i => $link ) {
			$actions[ 'mediasmith_' . $i ] = $link . ( count( $links[0] ) - 1 === $i && $status ? ' ' . $status[0] : '' );
		}
		return $actions;
	}

	/**
	 * Buttons in the attachment edit screen and Media modal details.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function action_field( $fields, $post ) {
		// The exclude checkbox is already in these fields, so no toggle button here.
		$html = self::action_buttons( $post->ID, false, false );
		if ( '' !== $html ) {
			$fields['mediasmith_actions'] = array(
				'label' => __( 'MediaSmith actions', 'mediasmith' ),
				'input' => 'html',
				'html'  => '<div class="mediasmith-actions">' . $html . '</div>',
			);
		}
		return $fields;
	}

	/**
	 * Register the settings option.
	 */
	public static function register_settings() {
		register_setting(
			'mediasmith',
			MediaSmith_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'MediaSmith_Settings', 'sanitize' ),
				'default'           => MediaSmith_Settings::defaults(),
			)
		);
	}

	/**
	 * One-time notice for the current user.
	 *
	 * @param string $message Message.
	 * @param string $type    success|error|warning|info.
	 */
	private static function flash( $message, $type = 'success' ) {
		set_transient(
			'mediasmith_notice_' . get_current_user_id(),
			array(
				'message' => $message,
				'type'    => $type,
			),
			60
		);
	}

	/**
	 * Print notices.
	 */
	public static function notices() {
		$notice = get_transient( 'mediasmith_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'mediasmith_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), wp_kses_post( $notice['message'] ) );
		}
		if ( current_user_can( 'manage_options' ) && get_transient( MediaSmith_Purge::HINT_TRANSIENT ) ) {
			delete_transient( MediaSmith_Purge::HINT_TRANSIENT );
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html__( 'MediaSmith renamed files. No supported page cache was detected, so clear your cache if you use one, so visitors see the new file names.', 'mediasmith' )
			);
		}
	}

	/**
	 * Put back renames that were interrupted (checked at most every 5 minutes).
	 */
	public static function maybe_recover() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) || get_transient( 'mediasmith_recover_check' ) ) {
			return;
		}
		set_transient( 'mediasmith_recover_check', 1, 5 * MINUTE_IN_SECONDS );
		if ( ! MediaSmith_DB::pending_logs( 600 ) ) {
			return;
		}
		$res = MediaSmith_Renamer::recover_all( 600 );
		if ( $res['recovered'] || $res['failed'] ) {
			$msg = sprintf(
				/* translators: %d: number of renames. */
				_n( 'MediaSmith found %d interrupted rename and put it back.', 'MediaSmith found %d interrupted renames and put them back.', max( 1, $res['recovered'] ), 'mediasmith' ),
				$res['recovered']
			);
			if ( $res['failed'] ) {
				$msg .= ' ' . esc_html( implode( ' | ', $res['failed'] ) );
			}
			self::flash( $msg, $res['failed'] ? 'warning' : 'info' );
		}
	}

	/**
	 * Media Library bulk actions (list view).
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function library_bulk_actions( $actions ) {
		if ( MediaSmith_Plugin::current_user_can_generate() ) {
			$actions['mediasmith_preview'] = __( 'MediaSmith: preview names (dry run)', 'mediasmith' );
			$actions['mediasmith_alt']     = __( 'MediaSmith: generate alt text', 'mediasmith' );
		}
		if ( MediaSmith_Plugin::current_user_can() ) {
			$actions['mediasmith_rename'] = __( 'MediaSmith: SEO rename', 'mediasmith' );
		}
		return $actions;
	}

	/**
	 * Handle Media Library bulk actions by queueing them.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      IDs.
	 * @return string
	 */
	public static function library_bulk_handler( $redirect, $action, $ids ) {
		$tasks = array(
			'mediasmith_preview' => array( 'preview' ),
			'mediasmith_alt'     => array( 'alt' ),
			'mediasmith_rename'  => array( 'rename' ),
		);
		if ( ! isset( $tasks[ $action ] ) || ! MediaSmith_Plugin::current_user_can_generate() ) {
			return $redirect;
		}
		if ( 'mediasmith_rename' === $action && ! MediaSmith_Plugin::current_user_can() ) {
			return $redirect;
		}
		$ids   = array_filter(
			array_map( 'intval', (array) $ids ),
			static function ( $id ) {
				return current_user_can( 'edit_post', $id );
			}
		);
		$count = MediaSmith_Queue::enqueue( $ids, $tasks[ $action ] );
		/* translators: %d: number of items. */
		self::flash( sprintf( _n( 'MediaSmith queued %d item. It runs in small background batches.', 'MediaSmith queued %d items. They run in small background batches.', $count, 'mediasmith' ), $count ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'queue' ) ) ) . '">' . esc_html__( 'View progress', 'mediasmith' ) . '</a>' );
		return $redirect;
	}

	/**
	 * Bulk form on the Tools screen.
	 */
	public static function handle_bulk() {
		if ( ! MediaSmith_Plugin::current_user_can_generate() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mediasmith' ), 403 );
		}
		check_admin_referer( 'mediasmith_bulk' );

		$action    = isset( $_POST['ms_action'] ) ? sanitize_key( wp_unslash( $_POST['ms_action'] ) ) : '';
		$ids       = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		$overwrite = ! empty( $_POST['overwrite'] );
		$force     = ! empty( $_POST['force'] );
		$scope     = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'selected';
		$filter    = isset( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'all';
		$back      = self::url( array( 'filter' => $filter ) );

		$tasks = array(
			'preview'    => array( 'preview' ),
			'alt'        => array( 'alt' ),
			'rename'     => array( 'rename' ),
			'alt_rename' => array( 'rename', 'alt' ),
			'meta'       => array( 'meta' ),
		);
		if ( ! isset( $tasks[ $action ] ) ) {
			self::flash( __( 'Choose an action.', 'mediasmith' ), 'warning' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( ! in_array( $action, array( 'preview', 'alt' ), true ) && ! MediaSmith_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'Only administrators can rename files or write meta descriptions.', 'mediasmith' ), 403 );
		}

		if ( 'meta' === $action && $overwrite ) {
			$typed = isset( $_POST['confirm_overwrite'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_overwrite'] ) ) : '';
			if ( 'OVERWRITE' !== $typed ) {
				self::flash( __( 'Not started: to replace every existing meta description, type OVERWRITE in the confirmation box.', 'mediasmith' ), 'warning' );
				wp_safe_redirect( $back );
				exit;
			}
		}
		if ( 'meta' === $action ) {
			$ids   = self::posts_missing_meta( $overwrite );
			$scope = 'all';
		} elseif ( 'all' === $scope ) {
			$ids = self::query_ids( $filter, -1 );
		}
		if ( 'meta' !== $action ) {
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) {
						return current_user_can( 'edit_post', $id );
					}
				)
			);
		}
		if ( empty( $ids ) ) {
			self::flash( __( 'Nothing to do: no matching items.', 'mediasmith' ), 'info' );
			wp_safe_redirect( $back );
			exit;
		}

		if ( 'selected' === $scope && count( $ids ) <= self::RUN_NOW_MAX ) {
			$ok     = 0;
			$errors = array();
			foreach ( $ids as $id ) {
				$err = MediaSmith_Queue::run_item(
					array(
						'id'        => $id,
						'tasks'     => $tasks[ $action ],
						'overwrite' => $overwrite,
						'force'     => $force,
					)
				);
				if ( $err ) {
					$errors[] = '#' . $id . ' ' . implode( '; ', $err );
				} else {
					++$ok;
				}
			}
			/* translators: %d: number of items. */
			$msg = sprintf( _n( 'Done: %d item processed.', 'Done: %d items processed.', $ok, 'mediasmith' ), $ok );
			if ( $errors ) {
				$msg .= '<br>' . esc_html( implode( ' | ', array_slice( $errors, 0, 5 ) ) );
			}
			self::flash( $msg, $errors ? 'warning' : 'success' );
		} else {
			$count = MediaSmith_Queue::enqueue(
				$ids,
				$tasks[ $action ],
				array(
					'overwrite' => $overwrite,
					'force'     => $force,
				)
			);
			/* translators: %d: number of items. */
			self::flash( sprintf( _n( 'Queued %d item for background processing.', 'Queued %d items for background processing.', $count, 'mediasmith' ), $count ) );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Undo handler.
	 */
	public static function handle_undo() {
		if ( ! MediaSmith_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mediasmith' ), 403 );
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Undo must be sent from the MediaSmith screen.', 'mediasmith' ), 405 );
		}
		check_admin_referer( 'mediasmith_undo' );
		$log_id = isset( $_POST['log'] ) ? absint( $_POST['log'] ) : 0;
		$log    = MediaSmith_DB::get_log( $log_id );
		if ( ! $log ) {
			$result = new WP_Error( 'missing', __( 'Undo entry not found.', 'mediasmith' ) );
		} elseif ( 'rename' === $log->action ) {
			$result = MediaSmith_Renamer::revert( $log_id );
		} else {
			$result = MediaSmith_Metadata::revert( $log_id );
		}
		if ( is_wp_error( $result ) ) {
			self::flash( esc_html( $result->get_error_message() ), 'error' );
		} else {
			/* translators: %s: summary of the change. */
			self::flash( sprintf( esc_html__( 'Undone: %s', 'mediasmith' ), esc_html( $log->summary ) ) );
		}
		$back = isset( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : 'media';
		wp_safe_redirect( self::url( array( 'tab' => 'log' === $back ? 'log' : 'library' ) ) );
		exit;
	}

	/**
	 * Hidden form that undo buttons submit (buttons use the form attribute, so
	 * they can sit inside another form).
	 *
	 * @param string $id   Form ID.
	 * @param string $back Tab to return to.
	 */
	private static function undo_form( $id, $back ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '" class="mediasmith-undo-form">';
		wp_nonce_field( 'mediasmith_undo' );
		echo '<input type="hidden" name="action" value="mediasmith_undo" /><input type="hidden" name="back" value="' . esc_attr( $back ) . '" /></form>';
	}

	/**
	 * Undo button.
	 *
	 * @param int    $log_id Log ID.
	 * @param string $form   Form ID.
	 * @param string $label  Label.
	 * @return string
	 */
	private static function undo_button( $log_id, $form, $label ) {
		return '<button type="submit" class="button button-small mediasmith-undo" form="' . esc_attr( $form ) . '" name="log" value="' . (int) $log_id . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Run next batch now / clear queue.
	 */
	public static function handle_queue_control() {
		if ( ! MediaSmith_Plugin::current_user_can_generate() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mediasmith' ), 403 );
		}
		check_admin_referer( 'mediasmith_queue' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		// Clearing, retrying failures, and running a batch that contains
		// renames or meta descriptions are administrator actions: an Editor
		// must not be able to trigger work only an administrator may queue.
		if ( in_array( $do, array( 'clear', 'retry_failed', 'clear_failures' ), true ) && ! MediaSmith_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mediasmith' ), 403 );
		}
		if ( 'run' === $do && MediaSmith_Queue::has_admin_tasks() && ! MediaSmith_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'The queue contains renames or meta descriptions, which only administrators can run.', 'mediasmith' ), 403 );
		}
		if ( 'clear' === $do ) {
			MediaSmith_Queue::clear();
			self::flash( __( 'Queue cleared.', 'mediasmith' ) );
		} elseif ( 'run' === $do ) {
			$n = MediaSmith_Queue::process( null, true );
			/* translators: %d: number of items. */
			self::flash( sprintf( __( 'Processed %d queued items.', 'mediasmith' ), $n ) );
		} elseif ( 'retry_failed' === $do ) {
			$n = MediaSmith_Queue::retry_failed();
			/* translators: %d: number of items. */
			self::flash( sprintf( __( 'Re-queued %d failed items.', 'mediasmith' ), $n ) );
		} elseif ( 'clear_failures' === $do ) {
			MediaSmith_Queue::clear_failures();
			self::flash( __( 'Failed items list cleared.', 'mediasmith' ) );
		}
		wp_safe_redirect( self::url( array( 'tab' => 'queue' ) ) );
		exit;
	}

	/**
	 * Image IDs for a filter.
	 *
	 * @param string $filter all|missing_alt|messy|excluded.
	 * @param int    $limit  Limit (-1 for all).
	 * @param int    $paged  Page.
	 * @param int    $total  Total found (by reference).
	 * @return int[]
	 */
	public static function query_ids( $filter, $limit = self::PER_PAGE, $paged = 1, &$total = 0 ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'posts_per_page' => -1,
		);
		if ( 'missing_alt' === $filter ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_wp_attachment_image_alt',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_wp_attachment_image_alt',
					'value' => '',
				),
			);
		} elseif ( 'excluded' === $filter ) {
			$args['meta_key'] = '_mediasmith_exclude'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		if ( 'messy' === $filter ) {
			$ids = self::messy_ids();
		} else {
			$ids = array_map( 'intval', get_posts( $args ) );
		}

		if ( in_array( $filter, array( 'missing_alt', 'messy' ), true ) ) {
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) {
						return ! MediaSmith_Settings::is_excluded( $id );
					}
				)
			);
		}
		$total = count( $ids );
		if ( $limit > 0 ) {
			$ids = array_slice( $ids, ( max( 1, $paged ) - 1 ) * $limit, $limit );
		}
		return $ids;
	}

	/**
	 * Raster images with messy file names, found with one SQL query on the
	 * attached file path (no per-image metadata loading). Excluded images are skipped.
	 *
	 * @return int[]
	 */
	public static function messy_ids() {
		global $wpdb;
		$mimes = MediaSmith_Paths::raster_mimes();
		$in    = implode( ', ', array_fill( 0, count( $mimes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only %s placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, f.meta_value AS file FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' LEFT JOIN {$wpdb->postmeta} x ON x.post_id = p.ID AND x.meta_key = '_mediasmith_exclude' WHERE p.post_type = 'attachment' AND p.post_mime_type IN ( {$in} ) AND x.meta_id IS NULL ORDER BY p.ID DESC", $mimes ) );
		$ids  = array();
		foreach ( (array) $rows as $row ) {
			$base = basename( (string) $row->file );
			$ext  = pathinfo( $base, PATHINFO_EXTENSION );
			$stem = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( $base, PATHINFO_FILENAME ) );
			if ( MediaSmith_Filename::needs_rename( $stem . ( '' !== $ext ? '.' . $ext : '' ) ) ) {
				$ids[] = (int) $row->ID;
			}
		}
		return $ids;
	}

	/**
	 * Published posts and pages missing a meta description.
	 *
	 * @param bool $all Include those that already have one.
	 * @return int[]
	 */
	public static function posts_missing_meta( $all = false ) {
		$types = (array) apply_filters( 'mediasmith_meta_post_types', array( 'post', 'page' ) );
		$args  = array(
			'post_type'      => $types,
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		);
		if ( ! $all ) {
			$key                = MediaSmith_Metadata::meta_key();
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => $key,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => $key,
					'value' => '',
				),
			);
		}
		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Page renderer.
	 */
	public static function render() {
		if ( ! MediaSmith_Plugin::current_user_can_generate() ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'library'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'library' => __( 'Library', 'mediasmith' ),
			'queue'   => __( 'Queue', 'mediasmith' ),
		);
		if ( MediaSmith_Plugin::current_user_can() ) {
			$tabs['log']      = __( 'Undo log', 'mediasmith' );
			$tabs['usage']    = __( 'Usage', 'mediasmith' );
			$tabs['settings'] = __( 'Settings', 'mediasmith' );
		}
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'library';
		}
		echo '<div class="wrap mediasmith">';
		echo '<h1>' . esc_html__( 'MediaSmith', 'mediasmith' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s">%3$s</a>', esc_url( self::url( array( 'tab' => $slug ) ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'render_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Status line about AI availability.
	 *
	 * @param bool $controls Show the run/clear buttons.
	 */
	private static function render_status( $controls = true ) {
		$items  = count( MediaSmith_Queue::items() );
		$status = MediaSmith_Queue::status();
		echo '<div class="mediasmith-status">';
		if ( MediaSmith_Settings::privacy_mode() ) {
			echo '<p><span class="mediasmith-badge mediasmith-badge-privacy">' . esc_html__( 'Privacy mode on', 'mediasmith' ) . '</span> ' . esc_html__( 'No images are sent to the AI. Renames and alt text use your templates.', 'mediasmith' ) . '</p>';
		} elseif ( defined( 'MEDIASMITH_PROVIDER' ) && 'mock' === MEDIASMITH_PROVIDER ) {
			echo '<p><span class="mediasmith-badge">' . esc_html__( 'Mock AI', 'mediasmith' ) . '</span> ' . esc_html__( 'Offline test provider is active; no API calls are made.', 'mediasmith' ) . '</p>';
		} elseif ( '' === MediaSmith_Settings::api_key() ) {
			echo '<p><span class="mediasmith-badge mediasmith-badge-warn">' . esc_html__( 'No API key', 'mediasmith' ) . '</span> <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Add your xAI API key', 'mediasmith' ) . '</a></p>';
		} elseif ( ! MediaSmith_Settings::has_consent() ) {
			echo '<p><span class="mediasmith-badge mediasmith-badge-warn">' . esc_html__( 'Consent needed', 'mediasmith' ) . '</span> <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Allow sending images to xAI', 'mediasmith' ) . '</a> ' . esc_html__( 'Nothing is sent until you agree.', 'mediasmith' ) . '</p>';
		} else {
			/* translators: %s: model name. */
			echo '<p><span class="mediasmith-badge mediasmith-badge-ok">' . esc_html__( 'Powered by Grok', 'mediasmith' ) . '</span> ' . esc_html( sprintf( __( 'Model: %s', 'mediasmith' ), MediaSmith_Settings::get( 'model' ) ) ) . '</p>';
		}
		if ( MediaSmith_Paths::offload_plugin_active() ) {
			echo '<p class="description">' . esc_html__( 'An offload plugin is active. Offloaded files are never renamed; alt text still works.', 'mediasmith' ) . '</p>';
		}
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: queued items, 2: runner name, 3: done count, 4: failed count. */
					__( 'Queue: %1$d waiting (%2$s). Processed: %3$d, failed: %4$d.', 'mediasmith' ),
					$items,
					MediaSmith_Queue::runner(),
					$status['done'],
					$status['failed']
				)
			)
		);
		if ( '' !== $status['last_error'] ) {
			/* translators: %s: error message. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last error: %s', 'mediasmith' ), $status['last_error'] ) ) . '</p>';
		}
		$has_failures = ! empty( $status['failures'] ) && is_array( $status['failures'] );
		if ( $controls && ( $items || $has_failures ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mediasmith-inline">';
			wp_nonce_field( 'mediasmith_queue' );
			echo '<input type="hidden" name="action" value="mediasmith_queue" />';
			if ( $items ) {
				echo '<button class="button" name="do" value="run">' . esc_html__( 'Run next batch now', 'mediasmith' ) . '</button> ';
			}
			if ( MediaSmith_Plugin::current_user_can() ) {
				echo '<button class="button" name="do" value="clear">' . esc_html__( 'Clear queue', 'mediasmith' ) . '</button> ';
				$failures = isset( $status['failures'] ) && is_array( $status['failures'] ) ? count( $status['failures'] ) : 0;
				if ( $failures ) {
					/* translators: %d: number of failed items. */
					echo '<button class="button" name="do" value="retry_failed">' . esc_html( sprintf( __( 'Retry %d failed', 'mediasmith' ), $failures ) ) . '</button> ';
					echo '<button class="button" name="do" value="clear_failures">' . esc_html__( 'Forget failures', 'mediasmith' ) . '</button>';
				}
			}
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Library tab.
	 */
	private static function render_library() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$filters = array(
			'all'         => __( 'All images', 'mediasmith' ),
			'missing_alt' => __( 'Missing alt text', 'mediasmith' ),
			'messy'       => __( 'Messy filenames', 'mediasmith' ),
			'excluded'    => __( 'Excluded', 'mediasmith' ),
		);
		if ( ! isset( $filters[ $filter ] ) ) {
			$filter = 'all';
		}

		self::render_status( false );

		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $filters as $slug => $label ) {
			$total = 0;
			self::query_ids( $slug, 1, 1, $total );
			$links[] = sprintf( '<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>', esc_url( self::url( array( 'filter' => $slug ) ) ), $slug === $filter ? ' class="current" aria-current="page"' : '', esc_html( $label ), (int) $total );
		}
		echo implode( ' | </li>', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</ul><div class="clear"></div>';

		$total = 0;
		$ids   = self::query_ids( $filter, self::PER_PAGE, $paged, $total );

		self::undo_form( 'mediasmith-undo-library', 'library' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="mediasmith-bulk">';
		wp_nonce_field( 'mediasmith_bulk' );
		echo '<input type="hidden" name="action" value="mediasmith_bulk" />';
		echo '<input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';

		echo '<div class="tablenav top"><div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="ms_action">' . esc_html__( 'Action', 'mediasmith' ) . '</label>';
		echo '<select name="ms_action" id="ms_action">';
		echo '<option value="">' . esc_html__( 'Choose an action', 'mediasmith' ) . '</option>';
		echo '<option value="preview">' . esc_html__( 'Preview new names and alt text (dry run)', 'mediasmith' ) . '</option>';
		echo '<option value="alt">' . esc_html__( 'Generate alt text', 'mediasmith' ) . '</option>';
		if ( MediaSmith_Plugin::current_user_can() ) {
			echo '<option value="rename">' . esc_html__( 'SEO rename', 'mediasmith' ) . '</option>';
			echo '<option value="alt_rename">' . esc_html__( 'Rename and alt text', 'mediasmith' ) . '</option>';
			echo '<option value="meta">' . esc_html__( 'Meta descriptions for posts and pages', 'mediasmith' ) . '</option>';
		}
		echo '</select> ';
		echo '<select name="scope"><option value="selected">' . esc_html__( 'Selected rows', 'mediasmith' ) . '</option><option value="all">' . esc_html__( 'Everything in this filter (background)', 'mediasmith' ) . '</option></select> ';
		echo '<label><input type="checkbox" name="overwrite" value="1" /> ' . esc_html__( 'Overwrite existing values', 'mediasmith' ) . '</label> ';
		echo '<label><input type="checkbox" name="force" value="1" /> ' . esc_html__( 'Rename even tidy names', 'mediasmith' ) . '</label> ';
		echo '<span class="mediasmith-confirm-overwrite"><label>' . esc_html__( 'Type OVERWRITE to replace existing meta descriptions:', 'mediasmith' ) . ' <input type="text" name="confirm_overwrite" class="small-text" autocomplete="off" /></label></span> ';
		submit_button( __( 'Apply', 'mediasmith' ), 'primary', 'submit', false );
		echo '</div></div>';

		echo '<table class="wp-list-table widefat fixed striped mediasmith-table"><thead><tr>';
		echo '<td class="manage-column column-cb check-column"><input type="checkbox" aria-label="' . esc_attr__( 'Select all', 'mediasmith' ) . '" /></td>';
		echo '<th class="column-thumb">' . esc_html__( 'Image', 'mediasmith' ) . '</th>';
		echo '<th>' . esc_html__( 'Current file', 'mediasmith' ) . '</th>';
		echo '<th>' . esc_html__( 'Proposed file (dry run)', 'mediasmith' ) . '</th>';
		echo '<th>' . esc_html__( 'Alt text', 'mediasmith' ) . '</th>';
		echo '<th class="column-actions">' . esc_html__( 'Undo', 'mediasmith' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $ids ) ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No images match this filter.', 'mediasmith' ) . '</td></tr>';
		}
		foreach ( $ids as $id ) {
			self::render_row( $id );
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( array( 'filter' => $filter ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
		echo '</form>';
		/* translators: %d: maximum number of rows processed immediately. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Up to %d selected rows run right away; larger jobs go to the background queue in small, spaced-out batches.', 'mediasmith' ), self::RUN_NOW_MAX ) ) . '</p>';
	}

	/**
	 * One table row.
	 *
	 * @param int $id Attachment.
	 */
	private static function render_row( $id ) {
		$info     = MediaSmith_Renamer::files( $id );
		$problems = MediaSmith_Filename::problems( $info['original'] );
		$alt      = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$sugg     = get_post_meta( $id, '_mediasmith_suggestion', true );
		$excluded = MediaSmith_Settings::is_excluded( $id );
		$error    = (string) get_post_meta( $id, '_mediasmith_last_error', true );

		$proposed = '';
		if ( $excluded ) {
			$proposed = '<em>' . esc_html__( 'Excluded', 'mediasmith' ) . '</em>';
		} elseif ( ! MediaSmith_Filename::needs_rename( $info['original'] ) ) {
			$proposed = '<span class="mediasmith-muted">' . esc_html__( 'Looks good', 'mediasmith' ) . '</span>';
		} elseif ( MediaSmith_Settings::privacy_mode() || null !== MediaSmith_AI::cached_suggestion( $id ) ) {
			$plan     = MediaSmith_Renamer::plan( $id );
			$proposed = is_wp_error( $plan ) ? esc_html( $plan->get_error_message() ) : '<code>' . esc_html( $plan['new_name'] ) . '</code>';
		} else {
			$proposed = '<span class="mediasmith-muted">' . esc_html__( 'Run a preview', 'mediasmith' ) . '</span>';
		}

		$alt_cell = '' !== $alt ? esc_html( $alt ) : '<span class="mediasmith-missing">' . esc_html__( 'Missing', 'mediasmith' ) . '</span>';
		if ( '' === $alt && is_array( $sugg ) && ! empty( $sugg['alt'] ) && ! MediaSmith_Settings::privacy_mode() ) {
			$alt_cell .= '<br><span class="mediasmith-muted">' . esc_html__( 'Suggested:', 'mediasmith' ) . ' ' . esc_html( $sugg['alt'] ) . '</span>';
		}
		if ( '' !== $error ) {
			$alt_cell .= '<br><span class="mediasmith-error">' . esc_html( $error ) . '</span>';
		}

		$undo   = '';
		$log_id = MediaSmith_Plugin::current_user_can() ? MediaSmith_DB::latest_log_id( $id, 'rename' ) : 0;
		if ( $log_id ) {
			$undo = self::undo_button( $log_id, 'mediasmith-undo-library', __( 'Undo rename', 'mediasmith' ) );
		}

		echo '<tr>';
		echo '<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $id . '"' . disabled( $excluded, true, false ) . ' /></th>';
		echo '<td class="column-thumb">' . wp_get_attachment_image( $id, array( 60, 60 ) ) . '</td>';
		echo '<td><a href="' . esc_url( get_edit_post_link( $id ) ) . '"><code>' . esc_html( $info['original'] ) . '</code></a>';
		if ( $problems ) {
			echo '<br>';
			foreach ( $problems as $p ) {
				echo '<span class="mediasmith-tag">' . esc_html( self::problem_label( $p ) ) . '</span> ';
			}
		}
		echo '</td>';
		echo '<td>' . wp_kses_post( $proposed ) . '</td>';
		echo '<td>' . wp_kses_post( $alt_cell ) . '</td>';
		echo '<td class="column-actions">' . $undo . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr/esc_html in undo_button().
		echo '</tr>';
	}

	/**
	 * Label for a filename problem code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function problem_label( $code ) {
		$labels = array(
			'spaces'      => __( 'spaces', 'mediasmith' ),
			'uppercase'   => __( 'uppercase', 'mediasmith' ),
			'camera'      => __( 'camera name', 'mediasmith' ),
			'uuid'        => __( 'random ID', 'mediasmith' ),
			'copy'        => __( 'copy', 'mediasmith' ),
			'digits'      => __( 'mostly numbers', 'mediasmith' ),
			'underscores' => __( 'underscores', 'mediasmith' ),
		);
		return isset( $labels[ $code ] ) ? $labels[ $code ] : $code;
	}

	/**
	 * Queue tab.
	 */
	private static function render_queue() {
		self::render_status( true );
		$p = MediaSmith_Queue::progress();
		echo '<div id="mediasmith-progress" class="mediasmith-progress" data-waiting="' . (int) $p['waiting'] . '">';
		echo '<p class="mediasmith-progress-line"><strong class="ms-p-waiting">' . (int) $p['waiting'] . '</strong> ' . esc_html__( 'waiting', 'mediasmith' ) . ' &middot; ';
		echo esc_html__( 'Processed', 'mediasmith' ) . ' <strong class="ms-p-done">' . (int) $p['done'] . '</strong> &middot; ';
		echo esc_html__( 'Failed', 'mediasmith' ) . ' <strong class="ms-p-failed">' . (int) $p['failed'] . '</strong>';
		echo '<span class="ms-p-current"></span> <span class="ms-p-next"></span></p>';
		echo '<div class="ms-p-progress"><span style="width:0"></span></div>';
		echo '<p class="ms-p-stale mediasmith-error" hidden></p>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th class="column-type">' . esc_html__( 'ID', 'mediasmith' ) . '</th><th>' . esc_html__( 'File', 'mediasmith' ) . '</th><th>' . esc_html__( 'Tasks', 'mediasmith' ) . '</th>';
		echo '</tr></thead><tbody class="ms-p-rows">';
		if ( empty( $p['next'] ) ) {
			echo '<tr><td colspan="3">' . esc_html__( 'The queue is empty.', 'mediasmith' ) . '</td></tr>';
		}
		foreach ( $p['next'] as $item ) {
			echo '<tr><td>' . (int) $item['id'] . '</td><td><code>' . esc_html( $item['file'] ) . '</code></td><td>' . esc_html( implode( ', ', $item['tasks'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description ms-p-more"' . ( $p['waiting'] > 10 ? '' : ' hidden' ) . '>' . esc_html__( 'Showing the next 10.', 'mediasmith' ) . '</p>';
		echo '</div>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: batch size, 2: delay in seconds. */
				__( 'Batches of %1$d with %2$d seconds between them. Change this under Settings. This page updates every few seconds.', 'mediasmith' ),
				(int) MediaSmith_Settings::get( 'batch_size' ),
				(int) MediaSmith_Settings::get( 'batch_delay' )
			)
		) . '</p>';
	}

	/**
	 * Undo log tab.
	 */
	private static function render_log() {
		$logs = MediaSmith_DB::recent_logs( 100 );
		self::undo_form( 'mediasmith-undo-log', 'log' );
		echo '<p>' . esc_html__( 'Every change MediaSmith makes is recorded here and can be undone with one click. Undo renames newest first.', 'mediasmith' ) . '</p>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th class="column-date">' . esc_html__( 'When (UTC)', 'mediasmith' ) . '</th><th class="column-type">' . esc_html__( 'Type', 'mediasmith' ) . '</th><th>' . esc_html__( 'Change', 'mediasmith' ) . '</th><th class="column-actions">' . esc_html__( 'Undo', 'mediasmith' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( empty( $logs ) ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No changes yet.', 'mediasmith' ) . '</td></tr>';
		}
		foreach ( $logs as $log ) {
			echo '<tr>';
			echo '<td>' . esc_html( $log->created ) . '</td>';
			echo '<td>' . esc_html( $log->action ) . '</td>';
			echo '<td>' . esc_html( $log->summary ) . ' <span class="mediasmith-muted">#' . (int) $log->object_id . '</span></td>';
			echo '<td>';
			if ( 'pending' === $log->status ) {
				echo '<span class="mediasmith-error">' . esc_html__( 'Interrupted', 'mediasmith' ) . '</span> ';
				echo self::undo_button( (int) $log->id, 'mediasmith-undo-log', __( 'Recover', 'mediasmith' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} elseif ( 'recovered' === $log->status ) {
				echo '<span class="mediasmith-muted">' . esc_html__( 'Recovered', 'mediasmith' ) . '</span>';
			} elseif ( 'failed' === $log->status ) {
				echo '<span class="mediasmith-muted">' . esc_html__( 'Not applied', 'mediasmith' ) . '</span>';
			} elseif ( (int) $log->reverted ) {
				echo '<span class="mediasmith-muted">' . esc_html__( 'Undone', 'mediasmith' ) . '</span>';
			} else {
				echo self::undo_button( (int) $log->id, 'mediasmith-undo-log', __( 'Undo', 'mediasmith' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		/* translators: %d: number of redirects. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Active redirects from old file URLs: %d', 'mediasmith' ), MediaSmith_Redirects::count() ) ) . '</p>';
	}

	/**
	 * Reset the usage log.
	 */
	public static function handle_usage_reset() {
		if ( ! MediaSmith_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mediasmith' ), 403 );
		}
		check_admin_referer( 'mediasmith_usage_reset' );
		MediaSmith_Usage::reset();
		self::flash( __( 'Usage log cleared.', 'mediasmith' ) );
		wp_safe_redirect( self::url( array( 'tab' => 'usage' ) ) );
		exit;
	}

	/**
	 * Usage tab: real token counts and cost from the API's usage data.
	 */
	private static function render_usage() {
		$u      = MediaSmith_Usage::get();
		$money  = static function ( $v ) {
			return '$' . number_format_i18n( (float) $v, (float) $v < 0.1 ? 4 : 2 );
		};
		$images = isset( $u['kinds']['describe'] ) ? $u['kinds']['describe'] : array(
			'calls' => 0,
			'cost'  => 0,
		);
		$meta   = isset( $u['kinds']['meta'] ) ? $u['kinds']['meta'] : array(
			'calls' => 0,
			'cost'  => 0,
		);
		$total  = (float) $images['cost'] + (float) $meta['cost'];
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: date. */
				__( 'Since %s. Costs come from the usage data xAI returns with each call.', 'mediasmith' ),
				wp_date( get_option( 'date_format' ), (int) $u['since'] )
			)
		) . '</p>';
		echo '<table class="widefat striped mediasmith-usage-summary"><tbody>';
		echo '<tr><th>' . esc_html__( 'Images described', 'mediasmith' ) . '</th><td>' . (int) $images['calls'] . '</td><th>' . esc_html__( 'Cost per image', 'mediasmith' ) . '</th><td>' . esc_html( $images['calls'] ? $money( $images['cost'] / $images['calls'] ) : '-' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Meta descriptions', 'mediasmith' ) . '</th><td>' . (int) $meta['calls'] . '</td><th>' . esc_html__( 'Total cost', 'mediasmith' ) . '</th><td>' . esc_html( $money( $total ) ) . '</td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'By model', 'mediasmith' ) . '</h2><table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'Model', 'mediasmith' ), __( 'Calls', 'mediasmith' ), __( 'Input tokens', 'mediasmith' ), __( 'Cached', 'mediasmith' ), __( 'Image tokens', 'mediasmith' ), __( 'Output tokens', 'mediasmith' ), __( 'Reasoning tokens', 'mediasmith' ), __( 'Cost', 'mediasmith' ) ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $u['models'] ) ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No API calls yet.', 'mediasmith' ) . '</td></tr>';
		}
		foreach ( $u['models'] as $model => $m ) {
			echo '<tr><td><code>' . esc_html( $model ) . '</code></td>';
			foreach ( array( 'calls', 'prompt', 'cached', 'image', 'completion', 'reasoning' ) as $k ) {
				echo '<td>' . esc_html( number_format_i18n( isset( $m[ $k ] ) ? (int) $m[ $k ] : 0 ) ) . '</td>';
			}
			echo '<td>' . esc_html( $money( isset( $m['cost'] ) ? $m['cost'] : 0 ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Recent calls', 'mediasmith' ) . '</h2><table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'When', 'mediasmith' ), __( 'Type', 'mediasmith' ), __( 'Model', 'mediasmith' ), __( 'Input', 'mediasmith' ), __( 'Image', 'mediasmith' ), __( 'Output', 'mediasmith' ), __( 'Reasoning', 'mediasmith' ), __( 'Cost', 'mediasmith' ) ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $u['recent'] ) ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No API calls yet.', 'mediasmith' ) . '</td></tr>';
		}
		foreach ( $u['recent'] as $r ) {
			echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r['time'] ) ) . '</td><td>' . esc_html( 'meta' === $r['kind'] ? __( 'Meta description', 'mediasmith' ) : __( 'Image', 'mediasmith' ) ) . '</td><td><code>' . esc_html( $r['model'] ) . '</code></td>';
			foreach ( array( 'prompt', 'image', 'completion', 'reasoning' ) as $k ) {
				echo '<td>' . esc_html( number_format_i18n( (int) $r[ $k ] ) ) . '</td>';
			}
			echo '<td>' . esc_html( $money( $r['cost'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$status = MediaSmith_Queue::status();
		if ( '' !== $status['last_error'] ) {
			/* translators: %s: error message. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last error: %s', 'mediasmith' ), $status['last_error'] ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mediasmith-inline">';
		wp_nonce_field( 'mediasmith_usage_reset' );
		echo '<input type="hidden" name="action" value="mediasmith_usage_reset" />';
		submit_button( __( 'Clear usage log', 'mediasmith' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s          = MediaSmith_Settings::all();
		$opt        = MediaSmith_Settings::OPTION;
		$key_locked = '' !== MediaSmith_Settings::key_from_constant();
		$has_key    = '' !== MediaSmith_Settings::api_key();

		echo '<form method="post" action="options.php">';
		settings_fields( 'mediasmith' );
		echo '<h2>' . esc_html__( 'AI (powered by Grok)', 'mediasmith' ) . '</h2><table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="ms-key">' . esc_html__( 'xAI API key', 'mediasmith' ) . '</label></th><td>';
		if ( $key_locked ) {
			echo '<p>' . esc_html__( 'Set by the MEDIASMITH_XAI_KEY constant or environment variable.', 'mediasmith' ) . '</p>';
		} else {
			echo '<input type="password" id="ms-key" class="regular-text" autocomplete="off" name="' . esc_attr( $opt ) . '[api_key]" value="" placeholder="' . esc_attr( $has_key ? __( 'Saved. Leave blank to keep it.', 'mediasmith' ) : 'xai-...' ) . '" />';
			if ( $has_key ) {
				echo ' <label><input type="checkbox" name="' . esc_attr( $opt ) . '[clear_api_key]" value="1" /> ' . esc_html__( 'Remove saved key', 'mediasmith' ) . '</label>';
			}
			echo '<p class="description">' . esc_html__( 'Stored privately and never shown again or logged. You can also define MEDIASMITH_XAI_KEY in wp-config.php.', 'mediasmith' ) . '</p>';
		}
		echo '</td></tr>';

		$models = MediaSmith_Provider_XAI::models();
		if ( ! isset( $models[ $s['model'] ] ) ) {
			$models[ $s['model'] ] = $s['model'];
		}
		self::select_row( __( 'Model', 'mediasmith' ), 'model', $s['model'], $models, __( 'Both models read images. Estimates use real usage at 768 pixels with low detail; see the Usage tab for your actual cost.', 'mediasmith' ) );
		self::select_row(
			__( 'Reasoning', 'mediasmith' ),
			'reasoning',
			$s['reasoning'],
			array(
				'auto'   => __( 'Lowest the model allows (recommended)', 'mediasmith' ),
				'low'    => __( 'Low', 'mediasmith' ),
				'medium' => __( 'Medium', 'mediasmith' ),
				'high'   => __( 'High (slower, costs more)', 'mediasmith' ),
			),
			__( 'Describing a photo needs little reasoning. Reasoning tokens are billed as output.', 'mediasmith' )
		);
		self::text_row( __( 'Analysis size (pixels)', 'mediasmith' ), 'analysis_max', $s['analysis_max'], __( 'Longest side of the copy sent to the API (256 to 2048). 768 is plenty for alt text.', 'mediasmith' ), 'number' );
		self::select_row(
			__( 'Image detail', 'mediasmith' ),
			'detail',
			$s['detail'],
			array(
				'low'  => __( 'Low (cheapest)', 'mediasmith' ),
				'high' => __( 'High (reads small text better, more tokens)', 'mediasmith' ),
			)
		);
		echo '<tr><th scope="row"><label for="ms-site_context">' . esc_html__( 'About this site', 'mediasmith' ) . '</label></th><td><textarea id="ms-site_context" class="large-text" rows="2" name="' . esc_attr( $opt ) . '[site_context]">' . esc_textarea( $s['site_context'] ) . '</textarea><p class="description">' . esc_html__( 'Optional one-line description of the business, so names and alt text use the right words.', 'mediasmith' ) . '</p></td></tr>';

		$consent = MediaSmith_Settings::consent_info();
		echo '<tr><th scope="row">' . esc_html__( 'Send images to xAI', 'mediasmith' ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( $opt ) . '[consent_shown]" value="1" />';
		if ( defined( 'MEDIASMITH_XAI_CONSENT' ) ) {
			echo '<p>' . esc_html( MEDIASMITH_XAI_CONSENT ? __( 'Allowed by the MEDIASMITH_XAI_CONSENT constant.', 'mediasmith' ) : __( 'Blocked by the MEDIASMITH_XAI_CONSENT constant.', 'mediasmith' ) ) . '</p>';
		} else {
			echo '<label><input type="checkbox" name="' . esc_attr( $opt ) . '[consent]" value="1"' . checked( MediaSmith_Settings::has_consent(), true, false ) . ' /> ' . esc_html__( 'I agree that MediaSmith may send the images I process (a small copy with location and camera data removed) and, for meta descriptions, page text to the xAI API.', 'mediasmith' ) . '</label>';
			if ( $consent && ! empty( $consent['time'] ) ) {
				$who = get_userdata( (int) $consent['user'] );
				/* translators: 1: date, 2: user name. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Agreed on %1$s by %2$s.', 'mediasmith' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $consent['time'] ), $who ? $who->display_name : '#' . (int) $consent['user'] ) ) . '</p>';
			}
		}
		echo '<p class="description">' . esc_html__( 'Nothing is sent to xAI until this is on. Privacy mode and excluded images never send anything.', 'mediasmith' ) . ' ';
		printf(
			/* translators: 1: terms URL, 2: privacy policy URL. */
			wp_kses_post( __( 'See the xAI <a href="%1$s" target="_blank" rel="noopener noreferrer">terms of service</a> and <a href="%2$s" target="_blank" rel="noopener noreferrer">privacy policy</a>.', 'mediasmith' ) ),
			esc_url( 'https://x.ai/legal/terms-of-service' ),
			esc_url( 'https://x.ai/legal/privacy-policy' )
		);
		echo '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Fields to fill', 'mediasmith' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" checked disabled /> ' . esc_html__( 'Alt text', 'mediasmith' ) . '</label><br>';
		self::checkbox( 'generate_title', $s['generate_title'], __( 'Title (only replaces camera-style titles unless overwriting)', 'mediasmith' ) );
		self::checkbox( 'generate_caption', $s['generate_caption'], __( 'Caption', 'mediasmith' ) );
		self::checkbox( 'generate_desc', $s['generate_desc'], __( 'Description', 'mediasmith' ) );
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Existing values', 'mediasmith' ) . '</th><td>';
		self::checkbox( 'overwrite', $s['overwrite'], __( 'Overwrite existing alt text and meta descriptions (off: only fill empty ones)', 'mediasmith' ) );
		echo '</td></tr></table>';

		echo '<h2>' . esc_html__( 'Uploads', 'mediasmith' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'On upload', 'mediasmith' ) . '</th><td><fieldset>';
		self::checkbox( 'auto_alt_on_upload', $s['auto_alt_on_upload'], __( 'Generate alt text for new uploads', 'mediasmith' ) );
		self::checkbox( 'rename_on_upload', $s['rename_on_upload'], __( 'Rename messy filenames on upload', 'mediasmith' ) );
		echo '</fieldset></td></tr></table>';

		echo '<h2>' . esc_html__( 'Privacy mode', 'mediasmith' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Privacy mode', 'mediasmith' ) . '</th><td>';
		if ( MediaSmith_Settings::privacy_locked() ) {
			echo '<p><strong>' . esc_html( MediaSmith_Settings::privacy_mode() ? __( 'On', 'mediasmith' ) : __( 'Off', 'mediasmith' ) ) . '</strong> ' . esc_html__( '(set by the MEDIASMITH_PRIVACY constant)', 'mediasmith' ) . '</p>';
		} else {
			self::checkbox( 'privacy_mode', $s['privacy_mode'], __( 'Never send images or page content to the AI. Use the templates below instead.', 'mediasmith' ) );
		}
		echo '<p class="description">' . esc_html__( 'Use this on medical, legal or any site where photos may show patients or clients. You can also exclude single images from the media edit screen.', 'mediasmith' ) . '</p></td></tr>';
		self::text_row( __( 'File name pattern', 'mediasmith' ), 'privacy_name', $s['privacy_name'], __( 'Tokens: {site}, {parent} (slug of the attached page), {n} (view number), {id}.', 'mediasmith' ) );
		self::text_row( __( 'Alt text template', 'mediasmith' ), 'privacy_alt', $s['privacy_alt'], __( 'Token: {n}. Never include names.', 'mediasmith' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Redirects', 'mediasmith' ) . '</th><td>';
		self::checkbox( 'privacy_no_redirects', $s['privacy_no_redirects'], __( 'In privacy mode, do not create redirects from old file URLs (old links will stop working instead of revealing the old name)', 'mediasmith' ) );
		echo '</td></tr></table>';

		$has_cf_token = '' !== MediaSmith_Purge::cloudflare_token();
		$detected     = MediaSmith_Purge::detected();
		echo '<h2>' . esc_html__( 'Cache purge', 'mediasmith' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Detected caches', 'mediasmith' ) . '</th><td>';
		if ( $detected ) {
			echo '<p>' . esc_html( implode( ', ', array_values( $detected ) ) ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Changed pages and file URLs are purged automatically after renames, undo and metadata updates. Hostinger page cache is purged through LiteSpeed Cache.', 'mediasmith' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'None of the supported cache plugins are active (LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer, Hostinger Tools, Breeze, WP Fastest Cache). After a rename, a notice will remind you to clear any cache you use.', 'mediasmith' ) . '</p>';
		}
		echo '</td></tr>';
		self::text_row( __( 'Cloudflare zone ID', 'mediasmith' ), 'cf_zone', $s['cf_zone'], __( 'Optional. Found on the zone Overview page in Cloudflare.', 'mediasmith' ) );
		echo '<tr><th scope="row"><label for="ms-cf-token">' . esc_html__( 'Cloudflare API token', 'mediasmith' ) . '</label></th><td>';
		if ( defined( 'MEDIASMITH_CF_TOKEN' ) ) {
			echo '<p>' . esc_html__( 'Set by the MEDIASMITH_CF_TOKEN constant.', 'mediasmith' ) . '</p>';
		} else {
			echo '<input type="password" id="ms-cf-token" class="regular-text" autocomplete="off" name="' . esc_attr( $opt ) . '[cf_token]" value="" placeholder="' . esc_attr( $has_cf_token ? __( 'Saved. Leave blank to keep it.', 'mediasmith' ) : '' ) . '" />';
			if ( $has_cf_token ) {
				echo ' <label><input type="checkbox" name="' . esc_attr( $opt ) . '[clear_cf_token]" value="1" /> ' . esc_html__( 'Remove saved token', 'mediasmith' ) . '</label>';
			}
			echo '<p class="description">' . esc_html__( 'Create a token with only the Zone > Cache Purge permission for this one zone. Stored privately and never shown again.', 'mediasmith' ) . '</p>';
		}
		$last = MediaSmith_Purge::last_status();
		if ( $last ) {
			/* translators: 1: date and time, 2: number of URLs, 3: Cloudflare result. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last purge: %1$s, %2$d URLs. Cloudflare: %3$s', 'mediasmith' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ), (int) $last['urls'], '' !== $last['cloudflare'] ? $last['cloudflare'] : __( 'not set up', 'mediasmith' ) ) ) . '</p>';
		}
		echo '</td></tr></table>';
		echo '<p class="description">' . esc_html__( 'Other caches can hook the mediasmith_purge_cache or mediasmith_purge_urls actions.', 'mediasmith' ) . '</p>';

		echo '<h2>' . esc_html__( 'Uninstall', 'mediasmith' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Data', 'mediasmith' ) . '</th><td>';
		self::checkbox( 'delete_on_uninstall', $s['delete_on_uninstall'], __( 'Delete all MediaSmith data on uninstall (settings, API key, undo log and redirects)', 'mediasmith' ) );
		echo '<p class="description">' . esc_html__( 'Off by default, so redirects from old file URLs keep working if you delete the plugin. Renamed files are never changed.', 'mediasmith' ) . '</p></td></tr></table>';

		echo '<h2>' . esc_html__( 'Background processing', 'mediasmith' ) . '</h2><table class="form-table" role="presentation">';
		self::text_row( __( 'Batch size', 'mediasmith' ), 'batch_size', $s['batch_size'], __( 'Images per batch (1 to 25). Keep it small on shared hosting.', 'mediasmith' ), 'number' );
		self::text_row( __( 'Delay between batches (seconds)', 'mediasmith' ), 'batch_delay', $s['batch_delay'], __( '10 to 3600. Default 60 is gentle on shared servers.', 'mediasmith' ), 'number' );
		self::text_row( __( 'Max file name length', 'mediasmith' ), 'max_slug_length', $s['max_slug_length'], '', 'number' );
		echo '</table>';

		submit_button();
		echo '</form>';
	}

	/**
	 * Text input row.
	 *
	 * @param string $label Label.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param string $help  Help.
	 * @param string $type  Input type.
	 */
	private static function text_row( $label, $key, $value, $help = '', $type = 'text' ) {
		$id = 'ms-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" class="' . ( 'number' === $type ? 'small-text' : 'regular-text' ) . '" name="' . esc_attr( MediaSmith_Settings::OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( $value ) . '" />';
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Select row.
	 *
	 * @param string $label   Label.
	 * @param string $key     Key.
	 * @param string $value   Current value.
	 * @param array  $options value => label.
	 * @param string $help    Help.
	 */
	private static function select_row( $label, $key, $value, array $options, $help = '' ) {
		$id = 'ms-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( MediaSmith_Settings::OPTION . '[' . $key . ']' ) . '">';
		foreach ( $options as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( (string) $value, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select>';
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Checkbox.
	 *
	 * @param string $key     Key.
	 * @param mixed  $checked Checked.
	 * @param string $label   Label.
	 */
	private static function checkbox( $key, $checked, $label ) {
		echo '<label><input type="checkbox" name="' . esc_attr( MediaSmith_Settings::OPTION . '[' . $key . ']' ) . '" value="1"' . checked( (bool) $checked, true, false ) . ' /> ' . esc_html( $label ) . '</label><br>';
	}
}
