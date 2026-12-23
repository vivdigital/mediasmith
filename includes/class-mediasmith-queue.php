<?php
/**
 * Gentle background queue (Action Scheduler when available, WP-Cron otherwise).
 *
 * Items stay in the queue option until they finish: a batch claims its items
 * (with a timestamp) instead of removing them, so a fatal error, a timeout
 * or a concurrent enqueue cannot lose work. Claims older than CLAIM_TTL are
 * treated as abandoned and can be claimed again. Every read-modify-write of
 * the queue option happens under a short database advisory lock, and only
 * one batch runs at a time under a second lock.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
class MediaSmith_Queue {

	const HOOK      = 'mediasmith_process_queue';
	const OPTION    = 'mediasmith_queue';
	const STATUS    = 'mediasmith_queue_status';
	const LOCK      = 'mediasmith_queue_lock';
	const CURR      = 'mediasmith_queue_current';
	const CLAIM_TTL = 900; // Seconds before a claim is treated as abandoned.
	const FAILURES  = 50; // Failed items kept for retry.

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
	 * Run a callback while holding the short queue-mutation lock.
	 *
	 * @param callable $fn Callback.
	 * @return mixed Callback result, or null when the lock could not be taken.
	 */
	private static function with_mutation_lock( $fn ) {
		$lock = MediaSmith_DB::acquire_lock( 'queue_mutate', 10 );
		if ( '' === $lock ) {
			return null;
		}
		try {
			return call_user_func( $fn );
		} finally {
			MediaSmith_DB::release_lock( $lock );
		}
	}

	/**
	 * Add items to the queue. Identical items already waiting are not
	 * queued twice.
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
		$added = self::with_mutation_lock(
			static function () use ( $ids, $tasks, $opts ) {
				$queue = self::items();
				$seen  = array();
				foreach ( $queue as $item ) {
					if ( empty( $item['cancelled'] ) ) {
						$seen[ self::item_key( $item ) ] = true;
					}
				}
				$count = 0;
				foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
					if ( $id <= 0 ) {
						continue;
					}
					$item = array(
						'uid'       => wp_generate_uuid4(),
						'id'        => $id,
						'tasks'     => $tasks,
						'overwrite' => ! empty( $opts['overwrite'] ),
						'force'     => ! empty( $opts['force'] ),
					);
					if ( isset( $seen[ self::item_key( $item ) ] ) ) {
						continue;
					}
					$seen[ self::item_key( $item ) ] = true;
					$queue[]                         = $item;
					++$count;
				}
				if ( $count ) {
					update_option( self::OPTION, $queue, false );
				}
				return $count;
			}
		);
		$added = (int) $added;
		if ( $added ) {
			self::schedule( isset( $opts['delay'] ) ? (int) $opts['delay'] : 5 );
		}
		return $added;
	}

	/**
	 * Identity of a queue item for de-duplication.
	 *
	 * @param array $item Item.
	 * @return string
	 */
	private static function item_key( array $item ) {
		return (int) $item['id'] . '|' . implode( ',', (array) $item['tasks'] ) . '|' . ( ! empty( $item['overwrite'] ) ? '1' : '0' ) . '|' . ( ! empty( $item['force'] ) ? '1' : '0' );
	}

	/**
	 * Queued items (including claimed ones).
	 *
	 * @return array
	 */
	public static function items() {
		$queue = get_option( self::OPTION, array() );
		return is_array( $queue ) ? array_values( $queue ) : array();
	}

	/**
	 * Whether any waiting item needs administrator rights (rename or meta).
	 *
	 * @return bool
	 */
	public static function has_admin_tasks() {
		foreach ( self::items() as $item ) {
			if ( ! empty( $item['cancelled'] ) ) {
				continue;
			}
			if ( array_intersect( (array) $item['tasks'], array( 'rename', 'meta' ) ) ) {
				return true;
			}
		}
		return false;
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
				'done'         => 0,
				'failed'       => 0,
				'last_run'     => 0,
				'last_error'   => '',
				'paused_until' => 0,
				'failures'     => array(),
			),
			is_array( $status ) ? $status : array()
		);
	}

	/**
	 * Merge fields into the status option under the mutation lock.
	 *
	 * @param array $fields Fields to set.
	 */
	private static function update_status( array $fields ) {
		self::with_mutation_lock(
			static function () use ( $fields ) {
				update_option( self::STATUS, array_merge( self::status(), $fields ), false );
			}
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
	 * Clear scheduled batches (deactivation or "Clear queue").
	 */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), 'mediasmith' );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Empty the queue. Items a running batch has claimed are marked
	 * cancelled and dropped by that batch instead of being processed, so
	 * clearing during a run cannot resurrect or lose items.
	 */
	public static function clear() {
		self::with_mutation_lock(
			static function () {
				$keep = array();
				foreach ( self::items() as $item ) {
					if ( ! empty( $item['claimed_at'] ) && (int) $item['claimed_at'] > time() - self::CLAIM_TTL ) {
						$item['cancelled'] = 1;
						$keep[]            = $item;
					}
				}
				update_option( self::OPTION, $keep, false );
			}
		);
		self::unschedule_all();
	}

	/**
	 * Claim up to $size waiting items for this batch.
	 *
	 * @param int $size Batch size.
	 * @return array Claimed items.
	 */
	private static function claim_batch( $size ) {
		$claimed = self::with_mutation_lock(
			static function () use ( $size ) {
				$queue = self::items();
				$batch = array();
				$now   = time();
				foreach ( $queue as $i => $item ) {
					if ( count( $batch ) >= $size ) {
						break;
					}
					if ( ! empty( $item['cancelled'] ) ) {
						continue;
					}
					if ( ! empty( $item['claimed_at'] ) && (int) $item['claimed_at'] > $now - self::CLAIM_TTL ) {
						continue; // Another batch (or a crashed one, recently) holds it.
					}
					if ( empty( $item['uid'] ) ) {
						$item['uid'] = wp_generate_uuid4();
					}
					$item['claimed_at'] = $now;
					$queue[ $i ]        = $item;
					$batch[]            = $item;
				}
				// Drop cancelled items nobody holds any more.
				$queue = array_values(
					array_filter(
						$queue,
						static function ( $item ) use ( $now ) {
							return empty( $item['cancelled'] ) || ( ! empty( $item['claimed_at'] ) && (int) $item['claimed_at'] > $now - self::CLAIM_TTL );
						}
					)
				);
				update_option( self::OPTION, $queue, false );
				return $batch;
			}
		);
		return is_array( $claimed ) ? $claimed : array();
	}

	/**
	 * Remove finished items, or release claims, by uid.
	 *
	 * @param string[] $uids    Item uids.
	 * @param bool     $release True to unclaim (keep waiting), false to remove.
	 */
	private static function finish_items( array $uids, $release = false ) {
		if ( empty( $uids ) ) {
			return;
		}
		self::with_mutation_lock(
			static function () use ( $uids, $release ) {
				$queue = array();
				foreach ( self::items() as $item ) {
					if ( isset( $item['uid'] ) && in_array( $item['uid'], $uids, true ) ) {
						if ( $release && empty( $item['cancelled'] ) ) {
							unset( $item['claimed_at'] );
							$queue[] = $item;
						}
						continue;
					}
					$queue[] = $item;
				}
				update_option( self::OPTION, $queue, false );
			}
		);
	}

	/**
	 * Whether an item was cancelled (queue cleared) after being claimed.
	 *
	 * @param string $uid Item uid.
	 * @return bool
	 */
	private static function is_cancelled( $uid ) {
		foreach ( self::items() as $item ) {
			if ( isset( $item['uid'] ) && $item['uid'] === $uid ) {
				return ! empty( $item['cancelled'] );
			}
		}
		return true; // Gone from the queue: nothing to do.
	}

	/**
	 * Process one small batch, then schedule the next one after the delay.
	 *
	 * @param int|null $limit Override batch size (CLI).
	 * @param bool     $force Run even while paused after a rate limit
	 *                        (an administrator pressing "run now", or WP-CLI).
	 * @return int Items processed.
	 */
	public static function process( $limit = null, $force = false ) {
		$status = self::status();
		if ( ! $force && ! empty( $status['paused_until'] ) && (int) $status['paused_until'] > time() ) {
			self::schedule( (int) $status['paused_until'] - time() );
			return 0;
		}
		$lock = MediaSmith_DB::acquire_lock( 'queue_process' );
		if ( '' === $lock ) {
			return 0; // Another batch is already running.
		}
		try {
			return self::process_locked( $limit );
		} finally {
			MediaSmith_DB::release_lock( $lock );
		}
	}

	/**
	 * Process a batch while holding the process lock.
	 *
	 * @param int|null $limit Override batch size.
	 * @return int Items processed.
	 */
	private static function process_locked( $limit ) {
		$size  = null === $limit || ! is_numeric( $limit ) ? (int) MediaSmith_Settings::get( 'batch_size' ) : (int) $limit;
		$batch = self::claim_batch( max( 1, $size ) );
		if ( empty( $batch ) ) {
			return 0;
		}

		$status      = self::status();
		self::$pause = 0;
		$processed   = 0;
		foreach ( $batch as $i => $item ) {
			if ( self::is_cancelled( $item['uid'] ) ) {
				self::finish_items( array( $item['uid'] ) );
				continue;
			}
			update_option( self::CURR, (int) $item['id'], false );
			$errors = self::run_item( $item );
			if ( self::$pause ) {
				// Rate limited or the API is down: release this item and the
				// rest of the batch back to waiting, and pause. Tasks that
				// already finished for this item are idempotent on retry
				// (a renamed file reports "name looks good", cached
				// suggestions are reused), so nothing is paid for twice.
				$uids = array();
				foreach ( array_slice( $batch, $i ) as $rest ) {
					$uids[] = $rest['uid'];
				}
				self::finish_items( $uids, true );
				/* translators: %d: seconds. */
				$status['last_error']   = sprintf( __( 'The API asked us to slow down. Paused for %d seconds.', 'mediasmith' ), self::$pause );
				$status['paused_until'] = time() + self::$pause;
				break;
			}
			self::finish_items( array( $item['uid'] ) );
			++$processed;
			if ( $errors ) {
				++$status['failed'];
				$status['last_error'] = '#' . (int) $item['id'] . ': ' . implode( '; ', $errors );
				$failures             = isset( $status['failures'] ) && is_array( $status['failures'] ) ? $status['failures'] : array();
				array_unshift(
					$failures,
					array(
						'id'        => (int) $item['id'],
						'tasks'     => array_values( (array) $item['tasks'] ),
						'overwrite' => ! empty( $item['overwrite'] ),
						'force'     => ! empty( $item['force'] ),
						'error'     => implode( '; ', $errors ),
						'time'      => time(),
					)
				);
				$status['failures'] = array_slice( $failures, 0, self::FAILURES );
			} else {
				++$status['done'];
			}
		}
		$status['last_run'] = time();
		if ( ! self::$pause ) {
			$status['paused_until'] = 0;
		}
		self::update_status(
			array(
				'done'         => (int) $status['done'],
				'failed'       => (int) $status['failed'],
				'last_error'   => (string) $status['last_error'],
				'last_run'     => (int) $status['last_run'],
				'paused_until' => (int) $status['paused_until'],
				'failures'     => isset( $status['failures'] ) ? $status['failures'] : array(),
			)
		);
		delete_option( self::CURR );

		$waiting = array_filter(
			self::items(),
			static function ( $item ) {
				return empty( $item['cancelled'] );
			}
		);
		if ( ! empty( $waiting ) ) {
			self::schedule( max( (int) MediaSmith_Settings::get( 'batch_delay' ), self::$pause ) );
		}
		return $processed;
	}

	/**
	 * Re-queue the recorded failed items.
	 *
	 * @return int Items queued.
	 */
	public static function retry_failed() {
		$status   = self::status();
		$failures = isset( $status['failures'] ) && is_array( $status['failures'] ) ? $status['failures'] : array();
		$queued   = 0;
		foreach ( $failures as $failure ) {
			$queued += self::enqueue(
				array( (int) $failure['id'] ),
				(array) $failure['tasks'],
				array(
					'overwrite' => ! empty( $failure['overwrite'] ),
					'force'     => ! empty( $failure['force'] ),
				)
			);
		}
		self::update_status( array( 'failures' => array() ) );
		return $queued;
	}

	/**
	 * Forget the recorded failed items.
	 */
	public static function clear_failures() {
		self::update_status( array( 'failures' => array() ) );
	}

	/**
	 * Progress for the live queue screen.
	 *
	 * @return array
	 */
	public static function progress() {
		$items  = array_values(
			array_filter(
				self::items(),
				static function ( $item ) {
					return empty( $item['cancelled'] );
				}
			)
		);
		$status = self::status();
		$next   = 0;
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$n    = as_next_scheduled_action( self::HOOK, array(), 'mediasmith' );
			$next = is_int( $n ) ? $n : ( true === $n ? time() : 0 );
		} else {
			$next = (int) wp_next_scheduled( self::HOOK );
		}
		$current = (int) get_option( self::CURR, 0 );
		$running = false;
		foreach ( $items as $item ) {
			if ( ! empty( $item['claimed_at'] ) && (int) $item['claimed_at'] > time() - self::CLAIM_TTL ) {
				$running = true;
				break;
			}
		}
		if ( ! $running ) {
			$current = 0; // Leftover from a batch that died; not running now.
		}
		$stale   = $items && $next && $next < time() - 5 * MINUTE_IN_SECONDS;
		return array(
			'waiting'      => count( $items ),
			'done'         => (int) $status['done'],
			'failed'       => (int) $status['failed'],
			'failures'     => isset( $status['failures'] ) && is_array( $status['failures'] ) ? count( $status['failures'] ) : 0,
			'last_error'   => (string) $status['last_error'],
			'last_run'     => (int) $status['last_run'],
			'next_run'     => $next,
			'now'          => time(),
			'running'      => $running,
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
			if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'mediasmith_rate_limited', 'mediasmith_api_unavailable', 'mediasmith_busy' ), true ) ) {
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
