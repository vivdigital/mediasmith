<?php
/**
 * Gentle background queue (Action Scheduler when available, WP-Cron otherwise).
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
class MediaSmith_Queue {

	const HOOK   = 'mediasmith_process_queue';
	const OPTION = 'mediasmith_queue';
	const STATUS = 'mediasmith_queue_status';
	const LOCK   = 'mediasmith_queue_lock';
	const CURR   = 'mediasmith_queue_current';

	/**
	 * Seconds to wait after a rate-limit or outage error in the current batch.
	 *
	 * @var int
	 */
	private static $pause = 0;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'process' ) );
	}

	/**
	 * Add items to the queue.
	 *
	 * @param int[]    $ids   Attachment or post IDs.
	 * @param string[] $tasks alt, rename, meta, preview.
	 * @param array    $opts  overwrite (bool), force (bool), delay (int seconds).
	 * @return int Items queued.
	 */
	public static function enqueue( array $ids, array $tasks, array $opts = array() ) {
		$tasks = array_values( array_intersect( $tasks, array( 'preview', 'rename', 'alt', 'meta' ) ) );
		if ( empty( $tasks ) ) {
			return 0;
		}
		$queue = self::items();
		$added = 0;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$queue[] = array(
				'id'        => $id,
				'tasks'     => $tasks,
				'overwrite' => ! empty( $opts['overwrite'] ),
				'force'     => ! empty( $opts['force'] ),
			);
			++$added;
		}
		update_option( self::OPTION, $queue, false );
		self::schedule( isset( $opts['delay'] ) ? (int) $opts['delay'] : 5 );
		return $added;
	}

	/**
	 * Queued items.
	 *
	 * @return array
	 */
	public static function items() {
		$queue = get_option( self::OPTION, array() );
		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Status counters.
	 *
	 * @return array
	 */
	public static function status() {
		$status = get_option( self::STATUS, array() );
		return array_merge(
			array(
				'done'       => 0,
				'failed'     => 0,
				'last_run'   => 0,
				'last_error' => '',
			),
			is_array( $status ) ? $status : array()
		);
	}

	/**
	 * Which runner is in use.
	 *
	 * @return string
	 */
	public static function runner() {
		return function_exists( 'as_schedule_single_action' ) ? 'Action Scheduler' : 'WP-Cron';
	}

	/**
	 * Schedule the next batch if none is pending.
	 *
	 * @param int $delay Seconds.
	 */
	public static function schedule( $delay ) {
		$when = time() + max( 0, (int) $delay );
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' ) ) {
			if ( ! as_next_scheduled_action( self::HOOK, array(), 'mediasmith' ) ) {
				as_schedule_single_action( $when, self::HOOK, array(), 'mediasmith' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( $when, self::HOOK );
		}
	}

	/**
	 * Clear everything (deactivation or "Clear queue").
	 */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), 'mediasmith' );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Empty the queue.
	 */
	public static function clear() {
		update_option( self::OPTION, array(), false );
		self::unschedule_all();
	}

	/**
	 * Process one small batch, then schedule the next one after the delay.
	 *
	 * @param int|null $limit Override batch size (CLI).
	 * @return int Items processed.
	 */
	public static function process( $limit = null ) {
		if ( get_transient( self::LOCK ) ) {
			return 0;
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		$size  = null === $limit || ! is_numeric( $limit ) ? (int) MediaSmith_Settings::get( 'batch_size' ) : (int) $limit;
		$queue = self::items();
		$batch = array_splice( $queue, 0, max( 1, $size ) );
		update_option( self::OPTION, $queue, false );

		$status      = self::status();
		self::$pause = 0;
		$processed   = 0;
		foreach ( $batch as $i => $item ) {
			update_option( self::CURR, (int) $item['id'], false );
			$errors = self::run_item( $item );
			if ( self::$pause ) {
				// Rate limited or the API is down: put this item and the rest back, try later.
				$queue = array_merge( array_slice( $batch, $i ), $queue );
				update_option( self::OPTION, $queue, false );
				/* translators: %d: seconds. */
				$status['last_error']   = sprintf( __( 'The API asked us to slow down. Paused for %d seconds.', 'mediasmith' ), self::$pause );
				$status['paused_until'] = time() + self::$pause;
				break;
			}
			++$processed;
			if ( $errors ) {
				++$status['failed'];
				$status['last_error'] = '#' . (int) $item['id'] . ': ' . implode( '; ', $errors );
			} else {
				++$status['done'];
			}
		}
		$status['last_run'] = time();
		if ( ! self::$pause ) {
			$status['paused_until'] = 0;
		}
		update_option( self::STATUS, $status, false );
		delete_option( self::CURR );
		delete_transient( self::LOCK );

		if ( ! empty( $queue ) ) {
			self::schedule( max( (int) MediaSmith_Settings::get( 'batch_delay' ), self::$pause ) );
		}
		return $processed;
	}

	/**
	 * Progress for the live queue screen.
	 *
	 * @return array
	 */
	public static function progress() {
		$items  = self::items();
		$status = self::status();
		$next   = 0;
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$n    = as_next_scheduled_action( self::HOOK, array(), 'mediasmith' );
			$next = is_int( $n ) ? $n : ( true === $n ? time() : 0 );
		} else {
			$next = (int) wp_next_scheduled( self::HOOK );
		}
		$current = (int) get_option( self::CURR, 0 );
		$stale   = $items && $next && $next < time() - 5 * MINUTE_IN_SECONDS;
		return array(
			'waiting'      => count( $items ),
			'done'         => (int) $status['done'],
			'failed'       => (int) $status['failed'],
			'last_error'   => (string) $status['last_error'],
			'last_run'     => (int) $status['last_run'],
			'next_run'     => $next,
			'now'          => time(),
			'running'      => (bool) get_transient( self::LOCK ),
			'current'      => $current,
			'current_file' => $current ? basename( (string) get_post_meta( $current, '_wp_attached_file', true ) ) : '',
			'paused_until' => isset( $status['paused_until'] ) ? (int) $status['paused_until'] : 0,
			'stale'        => (bool) $stale,
			'runner'       => self::runner(),
			'next'         => array_map(
				static function ( $item ) {
					return array(
						'id'    => (int) $item['id'],
						'file'  => basename( (string) get_post_meta( (int) $item['id'], '_wp_attached_file', true ) ),
						'tasks' => array_values( (array) $item['tasks'] ),
					);
				},
				array_slice( $items, 0, 10 )
			),
		);
	}

	/**
	 * Run the tasks for one item.
	 *
	 * @param array $item Item.
	 * @return string[] Error messages (ignorable "skipped" results are not errors).
	 */
	public static function run_item( array $item ) {
		$errors = array();
		$ignore = array( 'mediasmith_name_ok', 'mediasmith_excluded', 'mediasmith_same', 'mediasmith_not_image', 'mediasmith_not_raster' );
		foreach ( (array) $item['tasks'] as $task ) {
			$result = null;
			if ( 'preview' === $task ) {
				$result = MediaSmith_Settings::privacy_mode() ? MediaSmith_Renamer::plan( $item['id'], ! empty( $item['force'] ) ) : MediaSmith_AI::describe_attachment( $item['id'] );
			} elseif ( 'rename' === $task ) {
				$result = MediaSmith_Renamer::rename( $item['id'], ! empty( $item['force'] ) );
			} elseif ( 'alt' === $task ) {
				$result = MediaSmith_Metadata::apply_alt( $item['id'], ! empty( $item['overwrite'] ) ? true : null );
			} elseif ( 'meta' === $task ) {
				$result = MediaSmith_Metadata::apply_meta_description( $item['id'], ! empty( $item['overwrite'] ) ? true : null );
			}
			if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'mediasmith_rate_limited', 'mediasmith_api_unavailable' ), true ) ) {
				$data        = $result->get_error_data();
				self::$pause = max( 60, (int) MediaSmith_Settings::get( 'batch_delay' ) * 2, is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0 );
				return array( $task . ': ' . $result->get_error_message() );
			}
			if ( is_wp_error( $result ) && ! in_array( $result->get_error_code(), $ignore, true ) ) {
				$errors[] = $task . ': ' . $result->get_error_message();
			}
		}
		return $errors;
	}
}
