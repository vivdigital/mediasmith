<?php
/**
 * Safe search-replace of media URLs across posts, postmeta and options.
 *
 * Handles plain text, JSON-escaped URLs (Elementor) and PHP-serialized data.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reference updater.
 */
class MediaSmith_References {

	/**
	 * Meta keys never touched by search-replace.
	 *
	 * @return string[]
	 */
	public static function skip_meta_keys() {
		return (array) apply_filters(
			'mediasmith_skip_meta_keys',
			array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_mediasmith_suggestion', '_mediasmith_exclude', '_mediasmith_last_error', '_elementor_css', '_elementor_element_cache' )
		);
	}

	/**
	 * Build replacement pairs for one old to new file mapping.
	 *
	 * @param string $old_path Path under the site root, e.g. /wp-content/uploads/2026/12/IMG 1.JPG.
	 * @param string $new_path New path.
	 * @return array old => new
	 */
	public static function pairs_for( $old_path, $new_path ) {
		$pairs    = array();
		$enc      = static function ( $p ) {
			return implode( '/', array_map( 'rawurlencode', explode( '/', $p ) ) );
		};
		$variants = array(
			array( $old_path, $new_path ),
			array( $enc( $old_path ), $enc( $new_path ) ),
		);
		foreach ( $variants as $v ) {
			$pairs[ $v[0] ]                            = $v[1];
			$pairs[ str_replace( '/', '\\/', $v[0] ) ] = str_replace( '/', '\\/', $v[1] );
		}
		return $pairs;
	}

	/**
	 * Find and update every reference. Returns the rows touched so they can be reverted.
	 *
	 * @param array    $pairs   old => new strings.
	 * @param string[] $needles Short strings used to find candidate rows (old basenames).
	 * @param bool     $dry_run Only count.
	 * @return array { touched: array, skipped: array, count: int }
	 */
	public static function replace( array $pairs, array $needles, $dry_run = false ) {
		global $wpdb;
		$touched = array();
		$skipped = array();
		$needles = array_values( array_unique( array_filter( $needles ) ) );
		if ( empty( $pairs ) || empty( $needles ) ) {
			return array(
				'touched' => $touched,
				'skipped' => $skipped,
				'count'   => 0,
			);
		}

		// Posts.
		$where = self::like_clause( array( 'post_content', 'post_excerpt' ), $needles );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built with $wpdb->prepare().
		$rows = $wpdb->get_results( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_type <> 'revision' AND ( {$where} )" );
		foreach ( (array) $rows as $row ) {
			$update = array();
			foreach ( array( 'post_content', 'post_excerpt' ) as $col ) {
				$new = self::replace_value( $row->$col, $pairs );
				if ( is_string( $new ) && $new !== $row->$col ) {
					$update[ $col ] = $new;
				}
			}
			if ( $update ) {
				if ( ! $dry_run ) {
					$wpdb->update( $wpdb->posts, $update, array( 'ID' => $row->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					clean_post_cache( (int) $row->ID );
				}
				$touched[] = array(
					'type' => 'post',
					'id'   => (int) $row->ID,
				);
			}
		}

		// Post meta.
		$where = self::like_clause( array( 'meta_value' ), $needles );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built with $wpdb->prepare().
		$rows = $wpdb->get_results( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE ( {$where} )" );
		$skip = self::skip_meta_keys();
		foreach ( (array) $rows as $row ) {
			if ( in_array( $row->meta_key, $skip, true ) || 0 === strpos( $row->meta_key, '_mediasmith' ) ) {
				continue;
			}
			$new = self::replace_value( $row->meta_value, $pairs );
			if ( null === $new ) {
				$skipped[] = array(
					'type' => 'meta',
					'id'   => (int) $row->meta_id,
					'key'  => $row->meta_key,
				);
				continue;
			}
			if ( $new !== $row->meta_value ) {
				if ( ! $dry_run ) {
					$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					wp_cache_delete( (int) $row->post_id, 'post_meta' );
					self::flush_builder_cache( (int) $row->post_id, $row->meta_key );
				}
				$touched[] = array(
					'type'    => 'meta',
					'id'      => (int) $row->meta_id,
					'post_id' => (int) $row->post_id,
					'key'     => $row->meta_key,
				);
			}
		}

		// Options.
		$where = self::like_clause( array( 'option_value' ), $needles );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built with $wpdb->prepare().
		$rows = $wpdb->get_results( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\_transient\_%' AND option_name NOT LIKE '\_site\_transient\_%' AND option_name NOT LIKE 'mediasmith\_%' AND ( {$where} )" );
		foreach ( (array) $rows as $row ) {
			$new = self::replace_value( $row->option_value, $pairs );
			if ( null === $new ) {
				$skipped[] = array(
					'type' => 'option',
					'id'   => (int) $row->option_id,
					'key'  => $row->option_name,
				);
				continue;
			}
			if ( $new !== $row->option_value ) {
				if ( ! $dry_run ) {
					$wpdb->update( $wpdb->options, array( 'option_value' => $new ), array( 'option_id' => $row->option_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					wp_cache_delete( $row->option_name, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
				}
				$touched[] = array(
					'type' => 'option',
					'id'   => (int) $row->option_id,
					'key'  => $row->option_name,
				);
			}
		}

		if ( ! $dry_run && $touched ) {
			self::flush_global_builder_cache();
		}

		return array(
			'touched' => $touched,
			'skipped' => $skipped,
			'count'   => count( $touched ),
		);
	}

	/**
	 * Apply pairs to exactly the rows recorded in an undo log.
	 *
	 * @param array $touched Rows from replace().
	 * @param array $pairs   old => new.
	 * @return int Rows changed.
	 */
	public static function replace_in_rows( array $touched, array $pairs ) {
		global $wpdb;
		$changed = 0;
		foreach ( $touched as $t ) {
			$id = (int) $t['id'];
			if ( 'post' === $t['type'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ) );
				if ( ! $row ) {
					continue;
				}
				$update = array();
				foreach ( array( 'post_content', 'post_excerpt' ) as $col ) {
					$new = self::replace_value( $row->$col, $pairs );
					if ( is_string( $new ) && $new !== $row->$col ) {
						$update[ $col ] = $new;
					}
				}
				if ( $update ) {
					$wpdb->update( $wpdb->posts, $update, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					clean_post_cache( $id );
					++$changed;
				}
			} elseif ( 'meta' === $t['type'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) );
				if ( ! $row ) {
					continue;
				}
				$new = self::replace_value( $row->meta_value, $pairs );
				if ( is_string( $new ) && $new !== $row->meta_value ) {
					$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'meta_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					wp_cache_delete( (int) $row->post_id, 'post_meta' );
					self::flush_builder_cache( (int) $row->post_id, $row->meta_key );
					++$changed;
				}
			} elseif ( 'option' === $t['type'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_id = %d", $id ) );
				if ( ! $row ) {
					continue;
				}
				$new = self::replace_value( $row->option_value, $pairs );
				if ( is_string( $new ) && $new !== $row->option_value ) {
					$wpdb->update( $wpdb->options, array( 'option_value' => $new ), array( 'option_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					wp_cache_delete( $row->option_name, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					++$changed;
				}
			}
		}
		if ( $changed ) {
			self::flush_global_builder_cache();
		}
		return $changed;
	}

	/**
	 * Replace inside a stored value. Returns null when the value is serialized
	 * data containing PHP objects (left untouched for safety).
	 *
	 * @param string $value Raw DB value.
	 * @param array  $pairs old => new.
	 * @return string|null
	 */
	public static function replace_value( $value, array $pairs ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			if ( false === $data && 'b:0;' !== trim( $value ) ) {
				return null;
			}
			$ok   = true;
			$data = self::walk( $data, $pairs, $ok );
			if ( ! $ok ) {
				return null;
			}
			return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		}
		return strtr( $value, $pairs );
	}

	/**
	 * Recursively replace strings in unserialized data.
	 *
	 * @param mixed $data  Data.
	 * @param array $pairs Pairs.
	 * @param bool  $ok    Set false if an object is found.
	 * @return mixed
	 */
	private static function walk( $data, array $pairs, &$ok ) {
		if ( is_string( $data ) ) {
			if ( is_serialized( $data ) ) {
				$inner = self::replace_value( $data, $pairs );
				if ( null === $inner ) {
					$ok = false;
					return $data;
				}
				return $inner;
			}
			return strtr( $data, $pairs );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::walk( $v, $pairs, $ok );
			}
			return $data;
		}
		if ( is_object( $data ) ) {
			$ok = false;
		}
		return $data;
	}

	/**
	 * WHERE clause: any column LIKE any needle.
	 *
	 * @param string[] $cols    Columns.
	 * @param string[] $needles Needles.
	 * @return string
	 */
	private static function like_clause( array $cols, array $needles ) {
		global $wpdb;
		$parts = array();
		foreach ( $cols as $col ) {
			foreach ( $needles as $needle ) {
				$parts[] = $wpdb->prepare( "{$col} LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		return implode( ' OR ', $parts );
	}

	/**
	 * Clear page-builder caches for a post whose data changed.
	 *
	 * @param int    $post_id  Post.
	 * @param string $meta_key Meta key changed.
	 */
	private static function flush_builder_cache( $post_id, $meta_key ) {
		if ( 0 === strpos( $meta_key, '_elementor' ) ) {
			delete_post_meta( $post_id, '_elementor_css' );
			delete_post_meta( $post_id, '_elementor_element_cache' );
		}
	}

	/**
	 * Clear global builder CSS caches.
	 */
	private static function flush_global_builder_cache() {
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		do_action( 'mediasmith_references_updated' );
	}
}
