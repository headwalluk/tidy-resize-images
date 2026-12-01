<?php
/**
 * Trash Manager: original-file backup, restore, and purge.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Trash Manager.
 *
 * When the image processor (M2) decides to mutate an attachment, the
 * caller (upload handler in M5, bulk processor in M7) must first call
 * `Trash_Manager::backup()` to preserve the original file. Restoration
 * later reverses the file-level changes.
 *
 * Trash directory layout:
 *
 *   wp-content/uploads/tri-trash/{year}/{month}/{attachment_id}-{timestamp}-{basename}
 *
 * The {attachment_id}-{timestamp} prefix ensures uniqueness without
 * hashing — same attachment can be backed up again later (after a
 * `purge()`) without filename collision.
 *
 * Per-attachment meta key `_tri_backup` carries the restore record.
 *
 * Caveat: the file-level restore implemented here puts the original
 * file back in place and rebuilds attachment metadata. If the
 * processor renamed the file during conversion (e.g. logo.png →
 * logo.webp), the DB content (post_content, postmeta) may still hold
 * URLs pointing to the renamed file. The DB-side rewriting belongs to
 * Search_Replace (M6). Trash_Manager surfaces this via the
 * `filename_changed` flag in the backup record so the Trash admin
 * page (M4.3) can warn before restoring.
 *
 * @since 0.1.0
 */
class Trash_Manager {

	/**
	 * Sub-directory name under wp-content/uploads/ for trashed originals.
	 */
	private const TRASH_DIRNAME = 'tri-trash';

	/**
	 * Back up an attachment's current file to the trash directory.
	 *
	 * Idempotent: if a backup already exists for this attachment, the
	 * call is a no-op (returns true). Use `purge()` first if you want
	 * to overwrite the existing backup.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return bool True on success (including idempotent no-op), false on hard failure.
	 */
	public function backup( int $attachment_id ): bool {
		$success = false;

		if ( ! is_null( $this->get_backup( $attachment_id ) ) ) {
			// Already backed up — idempotent success.
			$success = true;
		} else {
			$current_file = (string) get_attached_file( $attachment_id );

			if ( '' !== $current_file && file_exists( $current_file ) ) {
				$basename   = basename( $current_file );
				$trash_path = $this->trash_path( $attachment_id, $basename );
				$trash_dir  = dirname( $trash_path );

				wp_mkdir_p( $trash_dir );

				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed copy is logged in the else branch.
				if ( @copy( $current_file, $trash_path ) ) {
					$size      = @getimagesize( $current_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- nullable result; non-image attachments would simply produce zeros.
					$bytes_raw = filesize( $current_file );
					$bytes     = is_int( $bytes_raw ) ? $bytes_raw : 0;

					update_post_meta(
						$attachment_id,
						META_BACKUP,
						array(
							'path'             => $trash_path,
							'orig_path'        => $current_file,
							'orig_basename'    => $basename,
							'mime'             => is_array( $size ) ? ( $size['mime'] ?? '' ) : '',
							'bytes'            => $bytes,
							'width'            => is_array( $size ) ? (int) ( $size[0] ?? 0 ) : 0,
							'height'           => is_array( $size ) ? (int) ( $size[1] ?? 0 ) : 0,
							'trashed_at'       => now_formatted(),
							'filename_changed' => false,
						)
					);

					$success = true;
				} else {
					log_error( sprintf( 'Trash_Manager: could not back up attachment %d: copy from %s to %s failed.', $attachment_id, $current_file, $trash_path ) );
				}
			} else {
				log_error( sprintf( 'Trash_Manager: could not back up attachment %d: its file %s is missing.', $attachment_id, $current_file ) );
			}
		}

		return $success;
	}

	/**
	 * Augment an existing backup record with the derivatives that a
	 * pending parent rename will orphan.
	 *
	 * Called from `Attachment_Processor::commit()` only on the
	 * filename-changing branch, after the parent backup is already in
	 * place. Copies every file referenced by the pre-convert
	 * `_wp_attachment_metadata` snapshot (every `sizes[*]['file']` plus
	 * WP's `original_image`) into the trash directory, and stores both
	 * the metadata snapshot and a basename-keyed map of trash paths back
	 * onto the existing `_tri_backup` record.
	 *
	 * The metadata snapshot is stored in full so `restore()` can write
	 * it back directly — that's how orphan size entries (theme-registered
	 * sizes that no longer match WP's currently-registered sizes) survive
	 * a round-trip without being lost on regeneration.
	 *
	 * Idempotent in spirit but not in implementation: calling twice with
	 * the same metadata would re-copy. Callers are expected to invoke at
	 * most once per backup record.
	 *
	 * @since 0.5.0
	 *
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $orig_metadata Pre-convert
	 *                                            `_wp_attachment_metadata`
	 *                                            snapshot.
	 *
	 * @return bool True on success (including the no-derivatives case).
	 */
	public function backup_derivatives( int $attachment_id, array $orig_metadata ): bool {
		$success  = false;
		$existing = $this->get_backup( $attachment_id );

		if ( ! is_null( $existing ) ) {
			// Idempotent, mirroring backup(): if a derivative set is already
			// recorded, don't re-copy. Re-copying stamps a fresh timestamp
			// into the trash filenames and overwrites the record's map, which
			// would orphan the previous run's files (nothing would reference
			// them, so purge() could never find them). This happens when an
			// already-backed-up attachment is reprocessed (e.g. after an
			// interrupted bulk run).
			$current_file    = (string) get_attached_file( $attachment_id );
			$has_derivatives = ! empty( $existing['derivatives'] ) && is_array( $existing['derivatives'] );

			if ( $has_derivatives ) {
				$success = true;
			} elseif ( '' !== $current_file ) {
				$base_dir    = trailingslashit( dirname( $current_file ) );
				$derivatives = array();
				$basenames   = array();

				if ( ! empty( $orig_metadata['sizes'] ) && is_array( $orig_metadata['sizes'] ) ) {
					foreach ( $orig_metadata['sizes'] as $size ) {
						$basename = (string) ( $size['file'] ?? '' );

						if ( '' !== $basename ) {
							$basenames[] = $basename;
						}
					}
				}

				$orig_image_basename = (string) ( $orig_metadata['original_image'] ?? '' );

				if ( '' !== $orig_image_basename ) {
					$basenames[] = $orig_image_basename;
				}

				// Dedupe — themes occasionally register two size keys that
				// map to the same dimensions and therefore the same file.
				$basenames = array_unique( $basenames );

				foreach ( $basenames as $basename ) {
					$orig_path = $base_dir . $basename;

					if ( file_exists( $orig_path ) ) {
						$trash_path = $this->trash_path( $attachment_id, $basename );

						wp_mkdir_p( dirname( $trash_path ) );

						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed copy is logged in the else branch.
						if ( @copy( $orig_path, $trash_path ) ) {
							$derivatives[ $basename ] = array(
								'trash_path' => $trash_path,
								'orig_path'  => $orig_path,
							);
						} else {
							log_error( sprintf( 'Trash_Manager: could not back up derivative %s of attachment %d.', $orig_path, $attachment_id ) );
						}
					}
				}

				$existing['metadata']    = $orig_metadata;
				$existing['derivatives'] = $derivatives;

				update_post_meta( $attachment_id, META_BACKUP, $existing );

				$success = true;
			} else {
				log_error( sprintf( 'Trash_Manager: cannot back up derivatives of attachment %d: it has no attached file.', $attachment_id ) );
			}
		}

		return $success;
	}

	/**
	 * Restore an attachment to its backed-up state.
	 *
	 * Steps:
	 * 1. Read the backup meta — return false if none.
	 * 2. Verify the backup file exists on disk.
	 * 3. Delete the current file plus any intermediate sizes.
	 * 4. Move the backup file back to its original path.
	 * 5. Update `_wp_attached_file` and rebuild `_wp_attachment_metadata`
	 *    (which also regenerates intermediate sizes for the original
	 *    format).
	 * 6. Clear the `_tri_backup` meta.
	 * 7. Clear the gating meta (`_tri_processed_at`,
	 *    `_tri_conversion_skipped`) so the bulk scanner treats the
	 *    restored attachment as a fresh candidate. The `_tri_processing_log`
	 *    history is intentionally left in place as a round-trip record.
	 *
	 * Caveat: DB content references (post_content, postmeta) are NOT
	 * rewritten here — that's Search_Replace's job (M6).
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return bool True on success.
	 */
	public function restore( int $attachment_id ): bool {
		$success = false;
		$backup  = $this->get_backup( $attachment_id );

		if ( ! is_null( $backup ) ) {
			$trash_path          = (string) ( $backup['path'] ?? '' );
			$orig_path           = (string) ( $backup['orig_path'] ?? '' );
			$is_filename_changed = ! empty( $backup['filename_changed'] );

			if ( '' !== $trash_path && '' !== $orig_path && file_exists( $trash_path ) ) {
				// Capture metadata BEFORE we delete the converted file —
				// needed by Search_Replace below to compute the reverse
				// rename pairs (current converted URLs → restored URLs).
				$pre_restore_meta = $is_filename_changed ? wp_get_attachment_metadata( $attachment_id ) : null;

				$this->delete_current_image_files( $attachment_id );

				wp_mkdir_p( dirname( $orig_path ) );

				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Both paths are under uploads/, so WP_Filesystem adds nothing; a failure is logged in the else branch.
				if ( @rename( $trash_path, $orig_path ) ) {
					update_attached_file( $attachment_id, $orig_path );

					// M11: replay each backed-up derivative back to its
					// original path. Pre-M11 records have no 'derivatives'
					// field; the loop is a no-op for those.
					$this->restore_derivatives( $backup );

					$snapshot = isset( $backup['metadata'] ) && is_array( $backup['metadata'] )
						? $backup['metadata']
						: null;

					if ( ! is_null( $snapshot ) ) {
						// Use the stored metadata snapshot directly so
						// theme-registered orphan size entries survive the
						// round-trip. wp_create_image_subsizes would only
						// rebuild currently-registered sizes, dropping the
						// orphans we just restored from disk.
						$metadata = $snapshot;
					} else {
						if ( ! function_exists( 'wp_create_image_subsizes' ) ) {
							require_once ABSPATH . 'wp-admin/includes/image.php';
						}

						// Use wp_create_image_subsizes (not wp_generate_attachment_metadata)
						// so the wp_generate_attachment_metadata filter does not fire.
						// Otherwise Upload_Handler's filter would treat the just-restored
						// file as a fresh upload and immediately re-process it.
						$metadata = wp_create_image_subsizes( $orig_path, $attachment_id );
					}

					if ( is_array( $metadata ) ) {
						wp_update_attachment_metadata( $attachment_id, $metadata );
					}

					if ( ! empty( $backup['mime'] ) ) {
						wp_update_post(
							array(
								'ID'             => $attachment_id,
								'post_mime_type' => (string) $backup['mime'],
							)
						);
					}

					// Reverse the processor's URL rewrites when the file was renamed.
					// "Old" here is the converted state we just deleted, "New" is the
					// restored state — Search_Replace::rewrite_attachment_rename
					// derives the right pairs from the metadata diff.
					if ( $is_filename_changed && is_array( $pre_restore_meta ) && is_array( $metadata ) ) {
						$scope = Plugin::instance()->get_settings()->get_search_replace_scope();
						Plugin::instance()->get_search_replace()->rewrite_attachment_rename( $attachment_id, $pre_restore_meta, $metadata, $scope, false );
					}

					delete_post_meta( $attachment_id, META_BACKUP );

					// Clear the gating meta so the bulk scanner picks the
					// attachment up again. Restore is an explicit "let's try
					// this image again" gesture; carrying the previous
					// processed-at marker would silently keep the attachment
					// out of subsequent runs even after the file has been
					// reverted.
					delete_post_meta( $attachment_id, META_PROCESSED_AT );
					Plugin::instance()->get_skip_memo()->clear( $attachment_id );

					$success = true;
				} else {
					log_error( sprintf( 'Trash_Manager: restore of attachment %d failed: could not move %s back to %s. The original is still in the trash; the attachment has no file until it is moved by hand.', $attachment_id, $trash_path, $orig_path ) );
				}
			} else {
				log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: the backed-up file %s is missing.', $attachment_id, $trash_path ) );
			}
		} else {
			log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: it has no backup record.', $attachment_id ) );
		}

		return $success;
	}

	/**
	 * Purge an attachment's backup — delete the trash file and clear meta.
	 *
	 * Returns true even if there was nothing to purge (no backup recorded
	 * or file already missing) — purge is idempotent.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return bool
	 */
	public function purge( int $attachment_id ): bool {
		$backup = $this->get_backup( $attachment_id );

		if ( ! is_null( $backup ) ) {
			$trash_path = (string) ( $backup['path'] ?? '' );
			$trash_dirs = array();

			if ( '' !== $trash_path ) {
				$trash_dirs[ dirname( $trash_path ) ] = true;

				if ( file_exists( $trash_path ) ) {
					wp_delete_file( $trash_path );
				}
			}

			$derivatives = isset( $backup['derivatives'] ) && is_array( $backup['derivatives'] )
				? $backup['derivatives']
				: array();

			foreach ( $derivatives as $entry ) {
				$derivative_trash_path = is_array( $entry ) ? (string) ( $entry['trash_path'] ?? '' ) : '';

				if ( '' !== $derivative_trash_path ) {
					$trash_dirs[ dirname( $derivative_trash_path ) ] = true;

					if ( file_exists( $derivative_trash_path ) ) {
						wp_delete_file( $derivative_trash_path );
					}
				}
			}

			delete_post_meta( $attachment_id, META_BACKUP );

			// Leave no empty year/month directory tree behind.
			foreach ( array_keys( $trash_dirs ) as $trash_dir ) {
				$this->prune_empty_dirs( $trash_dir );
			}
		}

		return true;
	}

	/**
	 * Empty the trash entirely — clear every backup record and remove the
	 * whole `tri-trash` directory from disk.
	 *
	 * Where `purge()` removes only what a single backup record tracks, this
	 * reconciles the directory too: orphaned trash files (e.g. left when an
	 * interrupted or repeated run overwrote a record) are removed along with
	 * the empty year/month tree. All filesystem work is strictly scoped to
	 * the `tri-trash` directory, which `backup()` recreates on demand via
	 * `wp_mkdir_p()`.
	 *
	 * @since 0.7.0
	 *
	 * @return array{records: int, dir_removed: bool} Report.
	 */
	public function empty_trash(): array {
		$records = $this->count_trashed();

		delete_post_meta_by_key( META_BACKUP );

		$dir_removed = $this->remove_directory_tree( $this->trash_root() );

		return array(
			'records'     => $records,
			'dir_removed' => $dir_removed,
		);
	}

	/**
	 * Get the backup record for an attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_backup( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, META_BACKUP, true );

		return is_array( $raw ) && ! empty( $raw ) ? $raw : null;
	}

	/**
	 * List attachment IDs that currently have a trash backup.
	 *
	 * Sorted by attachment post date descending — newest uploads first.
	 * Sorting by trash time is not done here because `trashed_at` lives
	 * inside a serialised meta array, which can't be sorted cheaply via
	 * MySQL. If chronological-by-trash sorting becomes important later,
	 * add a scalar `_tri_backup_trashed_at` meta and sort on that.
	 *
	 * @since 0.1.0
	 *
	 * @param int $limit  Max attachments to return (positive int).
	 * @param int $offset Offset for pagination (zero or positive).
	 *
	 * @return array<int> Attachment IDs.
	 */
	public function list_trashed( int $limit = 20, int $offset = 0 ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => max( 1, $limit ),
				'offset'         => max( 0, $offset ),
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'meta_query'     => array(  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => META_BACKUP,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Count attachments that currently have a trash backup.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	public function count_trashed(): int {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'meta_query'     => array(  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => META_BACKUP,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Purge trash backups older than the retention window.
	 *
	 * Iterates every attachment carrying a `_tri_backup` record, parses
	 * its `trashed_at` timestamp, and purges those older than
	 * `$retention_days`. A retention of 0 (or negative) means "never
	 * auto-purge" and returns immediately with an empty report.
	 *
	 * Records whose `trashed_at` can't be parsed are left untouched — we
	 * never purge on an ambiguous age.
	 *
	 * @since 0.6.0
	 *
	 * @param int  $retention_days Age threshold in days; 0 disables purging.
	 * @param bool $dry_run        When true, report what would be purged
	 *                             without deleting anything.
	 *
	 * @return array<string, mixed> Report: `{examined, purged, purged_ids}`.
	 */
	public function purge_expired( int $retention_days, bool $dry_run = false ): array {
		$report = array(
			'examined'   => 0,
			'purged'     => 0,
			'purged_ids' => array(),
		);

		if ( $retention_days > 0 ) {
			$cutoff = time() - ( $retention_days * DAY_IN_SECONDS );

			foreach ( $this->all_trashed_ids() as $attachment_id ) {
				$backup = $this->get_backup( $attachment_id );

				if ( ! is_null( $backup ) ) {
					++$report['examined'];

					$trashed_ts = $this->parse_trashed_at( (string) ( $backup['trashed_at'] ?? '' ) );

					if ( ! is_null( $trashed_ts ) && $trashed_ts < $cutoff ) {
						if ( ! $dry_run ) {
							$this->purge( $attachment_id );
						}

						++$report['purged'];
						$report['purged_ids'][] = $attachment_id;
					}
				}
			}
		}

		return $report;
	}

	/**
	 * Every attachment ID that currently carries a `_tri_backup` record.
	 *
	 * Unbounded by design — the retention purge must see the whole trash
	 * set in one pass. The result is a flat list of ints, so even a large
	 * trash holds a modest memory footprint; the per-record backup arrays
	 * are only loaded one at a time by the caller.
	 *
	 * @since 0.6.0
	 *
	 * @return array<int> Attachment IDs.
	 */
	private function all_trashed_ids(): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => META_BACKUP,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Parse a `trashed_at` string back into a Unix timestamp.
	 *
	 * Backups store the trash time as a readable `Y-m-d H:i:s T` string in
	 * the site timezone (see `now_formatted()`). The trailing timezone
	 * abbreviation makes the value unambiguous, so the epoch is exact
	 * regardless of later timezone changes. Returns null when the value is
	 * empty or unparseable so callers can skip it rather than guess.
	 *
	 * @since 0.6.0
	 *
	 * @param string $value Stored `trashed_at` string.
	 *
	 * @return int|null Unix timestamp, or null when it can't be parsed.
	 */
	private function parse_trashed_at( string $value ): ?int {
		$result = null;

		if ( '' !== $value ) {
			$parsed = \DateTime::createFromFormat( 'Y-m-d H:i:s T', $value, wp_timezone() );

			if ( false !== $parsed ) {
				$result = $parsed->getTimestamp();
			}
		}

		return $result;
	}

	/**
	 * Compute the trash path for a given attachment + original basename.
	 *
	 * Uses GMT for the year/month bucket so timezone changes don't
	 * fragment the trash directory layout. The {id}-{timestamp} prefix
	 * makes the path unique across re-backups of the same attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $basename      Original file basename.
	 *
	 * @return string Absolute path under the trash directory.
	 */
	private function trash_path( int $attachment_id, string $basename ): string {
		$upload_dir = wp_upload_dir();
		$now        = time();
		$year       = gmdate( 'Y', $now );
		$month      = gmdate( 'm', $now );

		return trailingslashit( $upload_dir['basedir'] )
			. self::TRASH_DIRNAME . '/' . $year . '/' . $month . '/'
			. $attachment_id . '-' . $now . '-' . $basename;
	}

	/**
	 * Absolute path to the `tri-trash` directory root.
	 *
	 * @since 0.7.0
	 *
	 * @return string
	 */
	private function trash_root(): string {
		$upload_dir = wp_upload_dir();

		return trailingslashit( (string) ( $upload_dir['basedir'] ?? '' ) ) . self::TRASH_DIRNAME;
	}

	/**
	 * Recursively remove a directory tree, files first.
	 *
	 * Refuses to act unless the target is the `tri-trash` root — a guard
	 * against ever recursing outside the plugin's own directory.
	 *
	 * @since 0.7.0
	 *
	 * @param string $dir Directory to remove (must be the trash root).
	 *
	 * @return bool True if the root directory was removed.
	 */
	private function remove_directory_tree( string $dir ): bool {
		if ( '' === $dir || ! is_dir( $dir ) || self::TRASH_DIRNAME !== basename( $dir ) ) {
			return false;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				$this->remove_dir( $item->getPathname() );
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		return $this->remove_dir( $dir );
	}

	/**
	 * Walk up from a directory removing empty ancestors, bounded to the
	 * `tri-trash` root so a purge never leaves an empty year/month tree.
	 *
	 * @since 0.7.0
	 *
	 * @param string $dir Directory to start pruning from.
	 *
	 * @return void
	 */
	private function prune_empty_dirs( string $dir ): void {
		$root    = $this->trash_root();
		$current = $dir;

		while ( '' !== $current
			&& ( $current === $root || 0 === strpos( $current, trailingslashit( $root ) ) )
			&& is_dir( $current )
			&& $this->is_dir_empty( $current ) ) {
			$parent = dirname( $current );
			$this->remove_dir( $current );

			if ( $current === $root ) {
				break;
			}

			$current = $parent;
		}
	}

	/**
	 * Whether a directory contains no entries beyond `.` and `..`.
	 *
	 * @since 0.7.0
	 *
	 * @param string $dir Directory to test.
	 *
	 * @return bool
	 */
	private function is_dir_empty( string $dir ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable dir simply reports "not empty" so we leave it alone.
		$entries = @scandir( $dir );

		return is_array( $entries ) && count( $entries ) <= 2;
	}

	/**
	 * Remove a single (expected-empty) directory.
	 *
	 * @since 0.7.0
	 *
	 * @param string $dir Directory to remove.
	 *
	 * @return bool
	 */
	private function remove_dir( string $dir ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- $dir is strictly within the plugin's tri-trash directory; a failed rmdir (non-empty / perms) is non-fatal and simply leaves the dir in place.
		return @rmdir( $dir );
	}

	/**
	 * Replay backed-up derivative files from trash to their original
	 * upload-tree paths.
	 *
	 * Reads the M11+ `derivatives` map on the backup record (basename
	 * keyed → `{trash_path, orig_path}`) and renames each one back into
	 * place. Missing or invalid entries are skipped silently — restore
	 * is best-effort for derivatives, since the parent file (which is
	 * what content references most often hit) has already been put back
	 * by the caller.
	 *
	 * Pre-M11 backup records have no `derivatives` field; the loop is a
	 * no-op for those.
	 *
	 * @since 0.5.0
	 *
	 * @param array<string, mixed> $backup Backup record.
	 *
	 * @return void
	 */
	private function restore_derivatives( array $backup ): void {
		$derivatives = isset( $backup['derivatives'] ) && is_array( $backup['derivatives'] )
			? $backup['derivatives']
			: array();

		foreach ( $derivatives as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$trash_path = (string) ( $entry['trash_path'] ?? '' );
			$orig_path  = (string) ( $entry['orig_path'] ?? '' );

			if ( '' === $trash_path || '' === $orig_path || ! file_exists( $trash_path ) ) {
				continue;
			}

			wp_mkdir_p( dirname( $orig_path ) );

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Both paths are under uploads/; a failure is logged and the other derivatives carry on.
			if ( ! @rename( $trash_path, $orig_path ) ) {
				log_error( sprintf( 'Trash_Manager: could not restore derivative %s to %s.', $trash_path, $orig_path ) );
			}
		}
	}

	/**
	 * Delete the attachment's current file, its intermediate sizes and any unscaled original.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	private function delete_current_image_files( int $attachment_id ): void {
		$current_file = (string) get_attached_file( $attachment_id );
		$metadata     = wp_get_attachment_metadata( $attachment_id );

		if ( '' !== $current_file && file_exists( $current_file ) ) {
			wp_delete_file( $current_file );

			if ( is_array( $metadata ) ) {
				delete_intermediate_files( $current_file, $metadata );
			}
		}
	}
}
