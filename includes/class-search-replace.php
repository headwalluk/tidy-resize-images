<?php
/**
 * Search_Replace class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Rewrites a renamed attachment's URLs in post content and post meta, raw and JSON-escaped.
 *
 * Serialised meta is walked and serialised again; the plugin's own _tri_ meta is never
 * rewritten. Every method takes a dry-run flag. See docs/developers/internals.md,
 * "Search-replace".
 *
 * @since 0.1.0
 */
class Search_Replace {

	/**
	 * Maximum sample rows per table included in the dry-run Report.
	 */
	private const SAMPLE_LIMIT = 10;

	/**
	 * Rewrite every `$old_url` reference to `$new_url` in scope.
	 *
	 * Report shape:
	 *   array(
	 *     'success' => bool,
	 *     'dry_run' => bool,
	 *     'old_url' => string,
	 *     'new_url' => string,
	 *     'tables'  => array(
	 *       'posts'    => array(
	 *         'rows_examined' => int,
	 *         'rows_changed'  => int,
	 *         'samples'       => array<array{row_id:int, col:string, occurrences:int}>,
	 *       ),
	 *       'postmeta' => array(
	 *         'rows_examined' => int,
	 *         'rows_changed'  => int,
	 *         'samples'       => array<array{row_id:int, post_id:int, meta_key:string, occurrences:int}>,
	 *       ),
	 *     ),
	 *   )
	 *
	 * @since 0.1.0
	 *
	 * @param string              $old_url Source URL to find.
	 * @param string              $new_url Replacement URL.
	 * @param array<string, bool> $scope   { 'posts' => bool, 'postmeta' => bool }.
	 *                                     Both default true if unset.
	 * @param bool                $is_dry_run When true, no DB writes; the Report
	 *                                     still shows what *would* change.
	 *
	 * @return array<string, mixed> Report.
	 */
	public function rewrite( string $old_url, string $new_url, array $scope = array(), bool $is_dry_run = false ): array {
		$report            = $this->blank_report( $is_dry_run );
		$report['old_url'] = $old_url;
		$report['new_url'] = $new_url;

		if ( '' === $old_url || $old_url === $new_url ) {
			return $report;
		}

		$pairs = array(
			array(
				'old_url' => $old_url,
				'new_url' => $new_url,
			),
		);

		return $this->apply_pairs( $pairs, $scope, $is_dry_run, $report );
	}

	/**
	 * Rewrite all URL references for an attachment whose files have been
	 * renamed (e.g. PNG → WebP conversion).
	 *
	 * Derives every `(old_url, new_url)` rename pair by comparing the
	 * before/after `_wp_attachment_metadata` arrays — full-size + every
	 * intermediate size + the WP-core `original_image` (when present) —
	 * then rewrites all pairs in a single combined scan.
	 *
	 * Called after each conversion, and in reverse on restore. Links to a file another attachment
	 * still uses are left alone; see docs/developers/internals.md, "Search-replace".
	 *
	 * @since 0.1.0
	 *
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $old_meta      Pre-swap metadata.
	 * @param array<string, mixed> $new_meta      Post-swap metadata.
	 * @param array<string, bool>  $scope         { 'posts' => bool, 'postmeta' => bool }.
	 * @param bool                 $is_dry_run       No DB writes if true.
	 *
	 * @return array<string, mixed> Report with `attachment_id`,
	 *                              `pairs_processed`, and `pairs` added.
	 */
	public function rewrite_attachment_rename(
		int $attachment_id,
		array $old_meta,
		array $new_meta,
		array $scope = array(),
		bool $is_dry_run = false
	): array {
		$pairs  = $this->drop_shared_pairs( $this->derive_rename_pairs( $old_meta, $new_meta ), $attachment_id );
		$report = $this->blank_report( $is_dry_run );

		$report['attachment_id']   = $attachment_id;
		$report['pairs_processed'] = count( $pairs );
		$report['pairs']           = $pairs;

		return $this->apply_pairs( $pairs, $scope, $is_dry_run, $report );
	}

	/**
	 * Run the batched posts/postmeta rewrite for a set of pairs, honouring
	 * the scope toggles, and fold the per-table fragments into `$report`.
	 *
	 * A no-op (returns `$report` unchanged) when there are no pairs.
	 *
	 * @since 0.6.0
	 *
	 * @param array<int, array{old_url:string, new_url:string}> $pairs   Rename pairs.
	 * @param array<string, bool>                               $scope   Scope toggles.
	 * @param bool                                              $is_dry_run No DB writes if true.
	 * @param array<string, mixed>                              $report  Report skeleton.
	 *
	 * @return array<string, mixed>
	 */
	private function apply_pairs( array $pairs, array $scope, bool $is_dry_run, array $report ): array {
		if ( ! empty( $pairs ) ) {
			$do_posts    = ! isset( $scope['posts'] ) || (bool) $scope['posts'];
			$do_postmeta = ! isset( $scope['postmeta'] ) || (bool) $scope['postmeta'];

			if ( $do_posts ) {
				$report['tables']['posts'] = $this->rewrite_posts( $pairs, $is_dry_run );
			}

			if ( $do_postmeta ) {
				$report['tables']['postmeta'] = $this->rewrite_postmeta( $pairs, $is_dry_run );
			}
		}

		return $report;
	}

	/**
	 * Pair the old and new URLs of the full-size file, each size and the unscaled original.
	 *
	 * A size or original with no replacement is paired with the new full-size file.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $old_meta Pre-swap metadata.
	 * @param array<string, mixed> $new_meta Post-swap metadata.
	 *
	 * @return array<int, array{old_url: string, new_url: string}>
	 */
	private function derive_rename_pairs( array $old_meta, array $new_meta ): array {
		$upload   = wp_upload_dir();
		$base_url = trailingslashit( (string) ( $upload['baseurl'] ?? '' ) );

		$old_file = (string) ( $old_meta['file'] ?? '' );
		$new_file = (string) ( $new_meta['file'] ?? '' );

		$pairs = array();

		// Full-size.
		if ( '' !== $old_file && '' !== $new_file && $old_file !== $new_file ) {
			$pairs[] = array(
				'old_url' => $base_url . $old_file,
				'new_url' => $base_url . $new_file,
			);
		}

		// Intermediate sizes live in the same dir as the full-size file.
		$old_dir_url = $base_url . $this->get_relative_dir( $old_file );
		$new_dir_url = $base_url . $this->get_relative_dir( $new_file );

		$old_sizes = isset( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ? $old_meta['sizes'] : array();
		$new_sizes = isset( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ? $new_meta['sizes'] : array();

		foreach ( $old_sizes as $size_key => $old_size ) {
			$old_basename = (string) ( $old_size['file'] ?? '' );
			$new_basename = (string) ( $new_sizes[ $size_key ]['file'] ?? '' );

			if ( '' !== $old_basename && '' !== $new_basename && $old_dir_url . $old_basename !== $new_dir_url . $new_basename ) {
				$pairs[] = array(
					'old_url' => $old_dir_url . $old_basename,
					'new_url' => $new_dir_url . $new_basename,
				);
			}
		}

		// WP's `original_image` (kept by big_image_size_threshold scaling).
		$old_orig = (string) ( $old_meta['original_image'] ?? '' );
		$new_orig = (string) ( $new_meta['original_image'] ?? '' );

		if ( '' !== $old_orig && '' !== $new_orig && $old_dir_url . $old_orig !== $new_dir_url . $new_orig ) {
			$pairs[] = array(
				'old_url' => $old_dir_url . $old_orig,
				'new_url' => $new_dir_url . $new_orig,
			);
		}

		return $this->add_full_size_pairs( $pairs, $old_meta, $new_meta, $old_dir_url, $new_dir_url );
	}

	/**
	 * Drop pairs whose old file is still on disk and used by another attachment.
	 *
	 * A bare URL doesn't say which attachment it meant, and it still works.
	 *
	 * @since 2.1.2
	 *
	 * @param array<int, array{old_url: string, new_url: string}> $pairs         Rename pairs.
	 * @param int                                                 $attachment_id Attachment that was renamed.
	 *
	 * @return array<int, array{old_url: string, new_url: string}>
	 */
	private function drop_shared_pairs( array $pairs, int $attachment_id ): array {
		$upload    = wp_upload_dir();
		$base_url  = trailingslashit( (string) ( $upload['baseurl'] ?? '' ) );
		$base_path = trailingslashit( (string) ( $upload['basedir'] ?? '' ) );
		$paths     = array();

		foreach ( $pairs as $pair ) {
			$path = $base_path . substr( $pair['old_url'], strlen( $base_url ) );

			if ( is_file( $path ) ) {
				$paths[ $pair['old_url'] ] = $path;
			}
		}

		$shared_paths = get_paths_used_by_others( array_values( $paths ), $attachment_id );

		return array_values( array_filter( $pairs, static fn( array $pair ): bool => ! in_array( $paths[ $pair['old_url'] ] ?? '', $shared_paths, true ) ) );
	}

	/**
	 * Point old files that have no replacement at the new full-size file, and drop pairs for URLs still in use.
	 *
	 * @since 2.1.2
	 *
	 * @param array<int, array{old_url: string, new_url: string}> $pairs       Pairs found so far.
	 * @param array<string, mixed>                                $old_meta    Pre-swap metadata.
	 * @param array<string, mixed>                                $new_meta    Post-swap metadata.
	 * @param string                                              $old_dir_url Old directory URL, with trailing slash.
	 * @param string                                              $new_dir_url New directory URL, with trailing slash.
	 *
	 * @return array<int, array{old_url: string, new_url: string}>
	 */
	private function add_full_size_pairs( array $pairs, array $old_meta, array $new_meta, string $old_dir_url, string $new_dir_url ): array {
		$old_file = (string) ( $old_meta['file'] ?? '' );
		$new_file = (string) ( $new_meta['file'] ?? '' );
		$result   = array();

		if ( '' !== $old_file && '' !== $new_file ) {
			$new_full_url = $new_dir_url . basename( $new_file );
			$live_urls    = array();

			foreach ( get_attachment_file_paths( $new_file, $new_meta ) as $path ) {
				$live_urls[] = $new_dir_url . basename( $path );
			}

			foreach ( get_attachment_file_paths( $old_file, $old_meta ) as $path ) {
				$pairs[] = array(
					'old_url' => $old_dir_url . basename( $path ),
					'new_url' => $new_full_url,
				);
			}

			// The first pair for a URL wins, so the full-size ones only fill gaps.
			foreach ( $pairs as $pair ) {
				if ( ! isset( $result[ $pair['old_url'] ] ) && ! in_array( $pair['old_url'], $live_urls, true ) ) {
					$result[ $pair['old_url'] ] = $pair;
				}
			}
		}

		return array_values( $result );
	}

	/**
	 * Get the directory part of an upload-relative path, with a trailing slash; '' for the uploads root.
	 *
	 * @since 2.1.2
	 *
	 * @param string $file Path relative to the uploads directory.
	 *
	 * @return string
	 */
	private function get_relative_dir( string $file ): string {
		$directory = dirname( $file );

		return in_array( $directory, array( '', '.' ), true ) ? '' : trailingslashit( $directory );
	}

	/**
	 * Build an empty Report with default zero values.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_dry_run Whether the upcoming run is a dry-run.
	 *
	 * @return array<string, mixed>
	 */
	private function blank_report( bool $is_dry_run ): array {
		return array(
			'success' => true,
			'dry_run' => $is_dry_run,
			'old_url' => '',
			'new_url' => '',
			'tables'  => array(
				'posts'    => $this->blank_table(),
				'postmeta' => $this->blank_table(),
			),
		);
	}

	/**
	 * Build an empty per-table report fragment.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, mixed>
	 */
	private function blank_table(): array {
		return array(
			'rows_examined' => 0,
			'rows_changed'  => 0,
			'rows_failed'   => 0,
			'samples'       => array(),
		);
	}

	/**
	 * Rewrite occurrences of any pair in `wp_posts.post_content`.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, array{old_url:string, new_url:string}> $pairs   Rename pairs.
	 * @param bool                                              $is_dry_run No DB writes if true.
	 *
	 * @return array<string, mixed> Per-table report fragment.
	 */
	private function rewrite_posts( array $pairs, bool $is_dry_run ): array {
		global $wpdb;

		$report = $this->blank_table();

		list( $where, $args ) = $this->build_like_clause( 'post_content', $pairs );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is composed solely of literal "post_content LIKE %s" fragments; every URL value is bound via prepared %s args (placeholders live in the imploded fragments, so the static check can't see them). Search-replace inherently scans all matching rows; cache invalidation via clean_post_cache below.
		$rows = empty( $where ) ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE " . implode( ' OR ', $where ),
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$report['rows_examined'] = count( (array) $rows );

		foreach ( (array) $rows as $row ) {
			$new_content = $this->rewrite_string( (string) $row->post_content, $pairs );

			if ( $new_content !== $row->post_content ) {
				++$report['rows_changed'];

				if ( count( $report['samples'] ) < self::SAMPLE_LIMIT ) {
					$report['samples'][] = array(
						'row_id'      => (int) $row->ID,
						'col'         => 'post_content',
						'occurrences' => $this->count_occurrences( (string) $row->post_content, $pairs ),
					);
				}

				if ( ! $is_dry_run ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct UPDATE of post_content; clean_post_cache below invalidates.
					$updated = $wpdb->update(
						$wpdb->posts,
						array( 'post_content' => $new_content ),
						array( 'ID' => (int) $row->ID )
					);

					if ( false === $updated ) {
						++$report['rows_failed'];
						log_error( sprintf( 'Search_Replace: could not update post %d. %s', (int) $row->ID, $wpdb->last_error ) );
					}

					clean_post_cache( (int) $row->ID );
				}
			}
		}

		return $report;
	}

	/**
	 * Rewrite occurrences of any pair in `wp_postmeta.meta_value`,
	 * serialized-data-aware.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, array{old_url:string, new_url:string}> $pairs   Rename pairs.
	 * @param bool                                              $is_dry_run No DB writes if true.
	 *
	 * @return array<string, mixed> Per-table report fragment.
	 */
	private function rewrite_postmeta( array $pairs, bool $is_dry_run ): array {
		global $wpdb;

		$report = $this->blank_table();

		list( $where, $args ) = $this->build_like_clause( 'meta_value', $pairs );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- $where is composed solely of literal "meta_value LIKE %s" fragments; every URL value is bound via prepared %s args (placeholders live in the imploded fragments, so the static check can't see them). Search-replace inherently scans all matching rows; cache invalidation via clean_post_cache below.
		$rows = empty( $where ) ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE " . implode( ' OR ', $where ),
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		foreach ( (array) $rows as $row ) {
			// The plugin's own meta stores original paths; rewriting it would corrupt the backup records.
			if ( str_starts_with( (string) $row->meta_key, META_PREFIX ) ) {
				continue;
			}

			++$report['rows_examined'];

			list( $new_value, $changed_count ) = $this->rewrite_value( $row->meta_value, $pairs );

			if ( $changed_count > 0 ) {
				++$report['rows_changed'];

				if ( count( $report['samples'] ) < self::SAMPLE_LIMIT ) {
					$report['samples'][] = array(
						'row_id'      => (int) $row->meta_id,
						'post_id'     => (int) $row->post_id,
						'meta_key'    => (string) $row->meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- sample-report field name, not a query input.
						'occurrences' => $changed_count,
					);
				}

				if ( ! $is_dry_run ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct UPDATE of meta_value; clean_post_cache invalidates.
					$updated = $wpdb->update(
						$wpdb->postmeta,
						array( 'meta_value' => $new_value ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- $wpdb->update column array, not a meta_query input.
						array( 'meta_id' => (int) $row->meta_id )
					);

					if ( false === $updated ) {
						++$report['rows_failed'];
						log_error( sprintf( 'Search_Replace: could not update meta %d on post %d. %s', (int) $row->meta_id, (int) $row->post_id, $wpdb->last_error ) );
					}

					clean_post_cache( (int) $row->post_id );
				}
			}
		}

		return $report;
	}

	/**
	 * Build the WHERE fragments and arguments that find rows containing any pair's old URL.
	 *
	 * Matches on the longest prefix the old URLs share, raw and JSON-escaped, rather than one
	 * LIKE per URL; rewrite_string() then applies the exact pairs. See
	 * docs/developers/internals.md, "Search-replace". Both arrays are empty when there are no
	 * usable pairs.
	 *
	 * @since 0.6.0
	 *
	 * @param string                                            $column Column to match (`post_content` | `meta_value`).
	 * @param array<int, array{old_url:string, new_url:string}> $pairs  Rename pairs.
	 *
	 * @return array{0: array<int, string>, 1: array<int, string>}
	 */
	private function build_like_clause( string $column, array $pairs ): array {
		global $wpdb;

		$where = array();
		$args  = array();

		$old_urls = array();

		foreach ( $pairs as $pair ) {
			$old_url = (string) ( $pair['old_url'] ?? '' );

			if ( '' !== $old_url ) {
				$old_urls[] = $old_url;
			}
		}

		$prefix = $this->longest_common_prefix( $old_urls );

		if ( '' !== $prefix ) {
			$where[] = $column . ' LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $prefix ) . '%';

			$prefix_json = $this->json_escape( $prefix );

			if ( $prefix_json !== $prefix ) {
				$where[] = $column . ' LIKE %s';
				$args[]  = '%' . $wpdb->esc_like( $prefix_json ) . '%';
			}
		}

		return array( $where, $args );
	}

	/**
	 * Find the longest prefix a list of strings shares; empty when there is none.
	 *
	 * @since 0.6.0
	 *
	 * @param array<int, string> $strings Strings to compare.
	 *
	 * @return string
	 */
	private function longest_common_prefix( array $strings ): string {
		$prefix = empty( $strings ) ? '' : (string) $strings[0];

		foreach ( $strings as $candidate ) {
			$candidate      = (string) $candidate;
			$compare_length = min( strlen( $prefix ), strlen( $candidate ) );
			$match_length   = 0;

			while ( $match_length < $compare_length && $prefix[ $match_length ] === $candidate[ $match_length ] ) {
				++$match_length;
			}

			$prefix = substr( $prefix, 0, $match_length );

			if ( '' === $prefix ) {
				break;
			}
		}

		return $prefix;
	}

	/**
	 * Rewrite a meta value (which may be a serialised array, a serialised
	 * scalar, or a plain string) against every pair.
	 *
	 * Returns `[ $new_value, $occurrences ]`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed                                             $raw   Raw meta value as stored in the DB.
	 * @param array<int, array{old_url:string, new_url:string}> $pairs Rename pairs.
	 *
	 * @return array{0: mixed, 1: int}
	 */
	private function rewrite_value( mixed $raw, array $pairs ): array {
		$result = array( $raw, 0 );

		if ( ! is_string( $raw ) ) {
			// Only strings are stored; anything else passes through.
		} elseif ( is_serialized( $raw ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Serialised meta is how WordPress stores arrays; allowed_classes=false prevents object injection.
			$data                             = @unserialize( $raw, array( 'allowed_classes' => false ) );
			list( $new_data, $changed_count ) = $this->walk_data( $data, $pairs );

			if ( $changed_count > 0 ) {
				$result = array( maybe_serialize( $new_data ), $changed_count );
			}
		} else {
			$new_string = $this->rewrite_string( $raw, $pairs );

			if ( $new_string !== $raw ) {
				$result = array( $new_string, $this->count_occurrences( $raw, $pairs ) );
			}
		}

		return $result;
	}

	/**
	 * Rewrite every string in nested data; returns the data and the number of changes.
	 *
	 * Objects are returned unchanged.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed                                             $data  The (possibly nested) data.
	 * @param array<int, array{old_url:string, new_url:string}> $pairs Rename pairs.
	 *
	 * @return array{0: mixed, 1: int}
	 */
	private function walk_data( mixed $data, array $pairs ): array {
		$total_changed = 0;
		$result        = $data;

		if ( is_array( $data ) ) {
			$result = array();

			foreach ( $data as $key => $value ) {
				list( $new_value, $sub_changed ) = $this->walk_data( $value, $pairs );
				$result[ $key ]                  = $new_value;
				$total_changed                  += $sub_changed;
			}
		} elseif ( is_string( $data ) ) {
			$new_string = $this->rewrite_string( $data, $pairs );

			if ( $new_string !== $data ) {
				$total_changed = $this->count_occurrences( $data, $pairs );
				$result        = $new_string;
			}
		} else {
			// Objects and scalars other than strings are left as they are.
		}

		return array( $result, $total_changed );
	}

	/**
	 * Replace every pair's old URL, raw and JSON-escaped, in a string.
	 *
	 * One pass, so a URL written by one pair is never changed again by another.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                            $value The string to rewrite.
	 * @param array<int, array{old_url:string, new_url:string}> $pairs Rename pairs.
	 *
	 * @return string
	 */
	private function rewrite_string( string $value, array $pairs ): string {
		$replacements = array();

		foreach ( $pairs as $pair ) {
			$old_url = (string) ( $pair['old_url'] ?? '' );
			$new_url = (string) ( $pair['new_url'] ?? '' );

			if ( '' !== $old_url ) {
				$replacements[ $old_url ]                       = $new_url;
				$replacements[ $this->json_escape( $old_url ) ] = $this->json_escape( $new_url );
			}
		}

		return empty( $replacements ) ? $value : strtr( $value, $replacements );
	}

	/**
	 * Convert forward slashes to JSON-escaped backslash-slash.
	 *
	 * Example: `https://site.tld/path` → `https:\/\/site.tld\/path`.
	 *
	 * @since 0.1.0
	 *
	 * @param string $url Source URL.
	 *
	 * @return string
	 */
	private function json_escape( string $url ): string {
		return str_replace( '/', '\\/', $url );
	}

	/**
	 * Count occurrences of every pair's old URL (raw + JSON-escaped) in a
	 * string.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                            $haystack The string to search.
	 * @param array<int, array{old_url:string, new_url:string}> $pairs    Rename pairs.
	 *
	 * @return int
	 */
	private function count_occurrences( string $haystack, array $pairs ): int {
		$total = 0;

		foreach ( $pairs as $pair ) {
			$old_url = (string) ( $pair['old_url'] ?? '' );

			if ( '' === $old_url ) {
				continue;
			}

			$total    += substr_count( $haystack, $old_url );
			$json_form = $this->json_escape( $old_url );

			if ( $json_form !== $old_url ) {
				$total += substr_count( $haystack, $json_form );
			}
		}

		return $total;
	}
}
