<?php
/**
 * WP-CLI commands.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Generate alt text, rename messy media files and write meta descriptions.
 */
class MediaSmith_CLI {

	/**
	 * Generate alt text (and optional title, caption, description) for images.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs. Default: images missing alt text.
	 *
	 * [--all]
	 * : Include images that already have alt text (only changed with --overwrite).
	 *
	 * [--overwrite]
	 * : Replace existing values.
	 *
	 * [--dry-run]
	 * : Show what would change without saving.
	 *
	 * [--limit=<n>]
	 * : Maximum images to process.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mediasmith alt --dry-run --limit=5
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function alt( $args, $assoc ) {
		$ids     = $this->ids( $args, isset( $assoc['all'] ) ? 'all' : 'missing_alt', $assoc );
		$dry     = isset( $assoc['dry-run'] );
		$rows    = array();
		$changed = 0;
		foreach ( $ids as $id ) {
			$res = MediaSmith_Metadata::apply_alt( $id, isset( $assoc['overwrite'] ) ? true : null, $dry );
			if ( is_wp_error( $res ) ) {
				$rows[] = array(
					'id'     => $id,
					'field'  => '-',
					'new'    => '',
					'result' => $res->get_error_message(),
				);
				continue;
			}
			if ( empty( $res ) ) {
				$rows[] = array(
					'id'     => $id,
					'field'  => '-',
					'new'    => '',
					'result' => 'unchanged',
				);
			}
			foreach ( $res as $field => $pair ) {
				$rows[] = array(
					'id'     => $id,
					'field'  => $field,
					'new'    => $pair[1],
					'result' => $dry ? 'would set' : 'set',
				);
			}
			$changed += $res ? 1 : 0;
		}
		$this->table( $rows, array( 'id', 'field', 'new', 'result' ) );
		WP_CLI::success( sprintf( '%d of %d images %s.', $changed, count( $ids ), $dry ? 'would change' : 'changed' ) );
	}

	/**
	 * Rename messy image filenames to descriptive SEO slugs.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs. Default: images with messy names.
	 *
	 * [--force]
	 * : Rename even if the current name looks fine.
	 *
	 * [--dry-run]
	 * : Show the new names without renaming.
	 *
	 * [--limit=<n>]
	 * : Maximum images to process.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mediasmith rename --dry-run
	 *     wp mediasmith rename 123 124
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function rename( $args, $assoc ) {
		$ids   = $this->ids( $args, 'messy', $assoc );
		$dry   = isset( $assoc['dry-run'] );
		$force = isset( $assoc['force'] );
		$rows  = array();
		$done  = 0;
		foreach ( $ids as $id ) {
			$res = $dry ? MediaSmith_Renamer::plan( $id, $force ) : MediaSmith_Renamer::rename( $id, $force );
			if ( is_wp_error( $res ) ) {
				$rows[] = array(
					'id'     => $id,
					'old'    => '',
					'new'    => '',
					'refs'   => '',
					'undo'   => '',
					'result' => $res->get_error_message(),
				);
				continue;
			}
			++$done;
			$rows[] = array(
				'id'     => $id,
				'old'    => $res['old_name'],
				'new'    => $res['new_name'],
				'refs'   => $dry ? '' : $res['references'],
				'undo'   => $dry ? '' : $res['log_id'],
				'result' => $dry ? 'would rename' : 'renamed',
			);
		}
		$this->table( $rows, array( 'id', 'old', 'new', 'refs', 'undo', 'result' ) );
		WP_CLI::success( sprintf( '%d of %d images %s.', $done, count( $ids ), $dry ? 'would be renamed' : 'renamed' ) );
	}

	/**
	 * Write meta descriptions for published posts and pages (Rank Math aware).
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Post IDs. Default: published posts and pages missing one.
	 *
	 * [--overwrite]
	 * : Replace existing descriptions.
	 *
	 * [--dry-run]
	 * : Show without saving.
	 *
	 * [--limit=<n>]
	 * : Maximum posts.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function meta( $args, $assoc ) {
		$ids = $args ? array_map( 'absint', $args ) : MediaSmith_Admin::posts_missing_meta( isset( $assoc['overwrite'] ) );
		if ( isset( $assoc['limit'] ) ) {
			$ids = array_slice( $ids, 0, absint( $assoc['limit'] ) );
		}
		$dry  = isset( $assoc['dry-run'] );
		$rows = array();
		foreach ( $ids as $id ) {
			$res    = MediaSmith_Metadata::apply_meta_description( $id, isset( $assoc['overwrite'] ) ? true : null, $dry );
			$rows[] = array(
				'id'          => $id,
				'key'         => MediaSmith_Metadata::meta_key(),
				'description' => is_wp_error( $res ) ? $res->get_error_message() : ( $res ? $res[1] : '(kept existing)' ),
			);
		}
		$this->table( $rows, array( 'id', 'key', 'description' ) );
		WP_CLI::success( sprintf( '%d posts checked.', count( $ids ) ) );
	}

	/**
	 * Rename messy files, then fill missing alt text, in one pass.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Preview only.
	 *
	 * [--limit=<n>]
	 * : Maximum images per step.
	 *
	 * [--queue]
	 * : Put the work on the background queue instead of running it now.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function run( $args, $assoc ) {
		if ( isset( $assoc['queue'] ) ) {
			$ids = array_unique( array_merge( $this->ids( array(), 'messy', $assoc ), $this->ids( array(), 'missing_alt', $assoc ) ) );
			$n   = MediaSmith_Queue::enqueue( $ids, array( 'rename', 'alt' ) );
			WP_CLI::success( sprintf( 'Queued %d images (%s).', $n, MediaSmith_Queue::runner() ) );
			return;
		}
		WP_CLI::log( '== Rename ==' );
		$this->rename( array(), $assoc );
		WP_CLI::log( '== Alt text ==' );
		$this->alt( array(), $assoc );
	}

	/**
	 * Undo a change by its log ID, or every change with --all.
	 *
	 * ## OPTIONS
	 *
	 * [<log-id>]
	 * : Log entry ID (see `wp mediasmith log`).
	 *
	 * [--all]
	 * : Undo every change that has not been undone, newest first.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function undo( $args, $assoc = array() ) {
		if ( isset( $assoc['all'] ) ) {
			$done   = 0;
			$failed = 0;
			foreach ( MediaSmith_DB::recent_logs( 100000 ) as $row ) {
				if ( (int) $row->reverted || 'pending' === $row->status ) {
					continue;
				}
				$res = 'rename' === $row->action ? MediaSmith_Renamer::revert( $row->id ) : MediaSmith_Metadata::revert( $row->id );
				if ( is_wp_error( $res ) ) {
					++$failed;
					WP_CLI::warning( '#' . $row->id . ': ' . $res->get_error_message() );
				} else {
					++$done;
				}
			}
			WP_CLI::success( sprintf( '%d undone, %d failed.', $done, $failed ) );
			return;
		}
		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'Give a log ID or use --all.' );
		}
		$log = MediaSmith_DB::get_log( absint( $args[0] ) );
		if ( ! $log ) {
			WP_CLI::error( 'Log entry not found.' );
		}
		$res = 'rename' === $log->action ? MediaSmith_Renamer::revert( $log->id ) : MediaSmith_Metadata::revert( $log->id );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Undone: ' . $log->summary );
	}

	/**
	 * Show recent changes.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function log( $args, $assoc ) {
		$rows = array_map(
			static function ( $r ) {
				return (array) $r;
			},
			MediaSmith_DB::recent_logs( isset( $assoc['limit'] ) ? absint( $assoc['limit'] ) : 20 )
		);
		$this->table( $rows, array( 'id', 'object_id', 'action', 'summary', 'created', 'reverted', 'status' ) );
	}

	/**
	 * Put back renames that were interrupted part-way (PHP fatal, timeout, restart).
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Also recover entries younger than 10 minutes (only when nothing else is running).
	 *
	 * [--dry-run]
	 * : List interrupted renames without changing anything.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function recover( $args, $assoc ) {
		$age     = isset( $assoc['force'] ) ? 0 : 600;
		$pending = MediaSmith_DB::pending_logs( $age );
		if ( ! $pending ) {
			WP_CLI::success( 'No interrupted renames.' );
			return;
		}
		foreach ( $pending as $log ) {
			WP_CLI::log( sprintf( '#%d (attachment %d): %s', $log->id, $log->object_id, $log->summary ) );
		}
		if ( isset( $assoc['dry-run'] ) ) {
			return;
		}
		$res = MediaSmith_Renamer::recover_all( $age );
		foreach ( $res['failed'] as $f ) {
			WP_CLI::warning( $f );
		}
		WP_CLI::success( sprintf( '%d recovered, %d with problems.', $res['recovered'], count( $res['failed'] ) ) );
	}

	/**
	 * Show, grant or withdraw consent to send images and page text to xAI.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : status (default), grant or revoke.
	 *
	 * [--user=<id>]
	 * : User recorded as agreeing (grant). Default: the --user global or 0.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function consent( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'grant' === $action ) {
			MediaSmith_Settings::grant_consent( isset( $assoc['user'] ) ? absint( $assoc['user'] ) : get_current_user_id() );
		} elseif ( 'revoke' === $action ) {
			delete_option( MediaSmith_Settings::CONSENT );
		}
		$info = MediaSmith_Settings::consent_info();
		if ( defined( 'MEDIASMITH_XAI_CONSENT' ) ) {
			WP_CLI::log( 'Set by MEDIASMITH_XAI_CONSENT: ' . ( MEDIASMITH_XAI_CONSENT ? 'allowed' : 'blocked' ) );
		} elseif ( $info ) {
			WP_CLI::log( sprintf( 'Consent given %s UTC by user %d.', gmdate( 'Y-m-d H:i', (int) $info['time'] ), (int) $info['user'] ) );
		} else {
			WP_CLI::log( 'No consent: nothing is sent to xAI.' );
		}
	}

	/**
	 * Show or process the background queue.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : status (default), process, clear or retry-failed.
	 *
	 * [--limit=<n>]
	 * : Items to process with `process`.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function queue( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'process' === $action ) {
			$n = MediaSmith_Queue::process( isset( $assoc['limit'] ) ? absint( $assoc['limit'] ) : null, true );
			WP_CLI::success( sprintf( 'Processed %d items.', $n ) );
		} elseif ( 'retry-failed' === $action ) {
			$n = MediaSmith_Queue::retry_failed();
			WP_CLI::success( sprintf( 'Re-queued %d failed items.', $n ) );
		} elseif ( 'clear' === $action ) {
			MediaSmith_Queue::clear();
			WP_CLI::success( 'Queue cleared.' );
		}
		$status = MediaSmith_Queue::status();
		WP_CLI::log( sprintf( 'Waiting: %d | Runner: %s | Done: %d | Failed: %d | Last error: %s', count( MediaSmith_Queue::items() ), MediaSmith_Queue::runner(), $status['done'], $status['failed'], $status['last_error'] ? $status['last_error'] : '-' ) );
	}

	/**
	 * Resolve IDs.
	 *
	 * @param array  $args   Positional.
	 * @param string $filter Default filter.
	 * @param array  $assoc  Assoc.
	 * @return int[]
	 */
	private function ids( $args, $filter, $assoc ) {
		$ids = $args ? array_map( 'absint', $args ) : MediaSmith_Admin::query_ids( $filter, -1 );
		if ( isset( $assoc['limit'] ) ) {
			$ids = array_slice( $ids, 0, absint( $assoc['limit'] ) );
		}
		return $ids;
	}

	/**
	 * Print a table.
	 *
	 * @param array $rows   Rows.
	 * @param array $fields Fields.
	 */
	private function table( $rows, $fields ) {
		if ( empty( $rows ) ) {
			WP_CLI::log( 'Nothing to do.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, $fields );
	}
}
