<?php
/**
 * Trash_Manager class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Backs up originals before they are changed, and restores or purges them.
 *
 * Backups live in wp-content/uploads/tri-trash/; the record is the _tri_backup meta. See
 * docs/developers/internals.md, "Trash".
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

					$record = array(
						'path'             => $trash_path,
						'orig_path'        => $current_file,
						'orig_basename'    => $basename,
						'mime'             => is_array( $size ) ? ( $size['mime'] ?? '' ) : '',
						'bytes'            => $bytes,
						'width'            => is_array( $size ) ? (int) ( $size[0] ?? 0 ) : 0,
						'height'           => is_array( $size ) ? (int) ( $size[1] ?? 0 ) : 0,
						'trashed_at'       => time(),
						'filename_changed' => false,
					);

					$success = (bool) update_post_meta( $attachment_id, META_BACKUP, $record );

					// A copy with no record could never be restored or purged.
					if ( ! $success ) {
						wp_delete_file( $trash_path );
						log_error( sprintf( 'Trash_Manager: could not save the backup record of attachment %d.', $attachment_id ) );
					}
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
	 * Add the size files and metadata a change will replace to an existing backup record.
	 *
	 * The whole metadata is kept so restore() can put back sizes the theme no longer registers.
	 * A record that already has them, or that holds an earlier version of the image, is left as it is.
	 *
	 * @since 0.5.0
	 *
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $orig_metadata Metadata before the change.
	 *
	 * @return bool False when a size that exists could not be copied, or there is no record.
	 */
	public function backup_derivatives( int $attachment_id, array $orig_metadata ): bool {
		$success      = false;
		$existing     = $this->get_backup( $attachment_id );
		$current_file = (string) get_attached_file( $attachment_id );

		if ( is_null( $existing ) || '' === $current_file ) {
			log_error( sprintf( 'Trash_Manager: cannot back up derivatives of attachment %d: it has no backup record or no attached file.', $attachment_id ) );
		} elseif ( isset( $existing['metadata'] ) || ! $this->is_backup_of_file( $existing, $current_file ) ) {
			$success = true;
		} else {
			$derivatives = array();
			$success     = true;

			foreach ( array_diff( get_attachment_file_paths( $current_file, $orig_metadata ), array( $current_file ) ) as $orig_path ) {
				if ( ! is_file( $orig_path ) ) {
					continue;
				}

				$basename   = basename( $orig_path );
				$trash_path = $this->trash_path( $attachment_id, $basename );

				if ( ! $this->copy_file( $orig_path, $trash_path ) ) {
					$success = false;
					log_error( sprintf( 'Trash_Manager: could not back up derivative %s of attachment %d.', $orig_path, $attachment_id ) );
					break;
				}

				$derivatives[ $basename ] = array(
					'trash_path' => $trash_path,
					'orig_path'  => $orig_path,
				);
			}

			if ( $success ) {
				$existing['metadata']    = $orig_metadata;
				$existing['derivatives'] = $derivatives;
				$success                 = (bool) update_post_meta( $attachment_id, META_BACKUP, $existing );
			}

			// Copies with no record could never be purged.
			if ( ! $success ) {
				array_map( 'wp_delete_file', array_column( $derivatives, 'trash_path' ) );
			}
		}

		return $success;
	}

	/**
	 * Check whether a backup record was made from the file as it is now, not from an earlier version.
	 *
	 * @since 2.1.2
	 * @param array<string, mixed> $backup       Backup record.
	 * @param string               $current_file Absolute path of the attached file.
	 * @return bool
	 */
	private function is_backup_of_file( array $backup, string $current_file ): bool {
		$trash_path = (string) ( $backup['path'] ?? '' );

		return ( $backup['orig_path'] ?? '' ) === $current_file
			&& is_file( $trash_path )
			&& is_file( $current_file )
			&& md5_file( $trash_path ) === md5_file( $current_file );
	}

	/**
	 * Copy a file, creating the directory; a partial copy is removed.
	 *
	 * @since 2.1.2
	 * @param string $source_path Absolute source path.
	 * @param string $target_path Absolute target path.
	 * @return bool True when the whole file was copied.
	 */
	private function copy_file( string $source_path, string $target_path ): bool {
		wp_mkdir_p( dirname( $target_path ) );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Every caller logs a failed copy.
		$is_copied = @copy( $source_path, $target_path ) && filesize( $source_path ) === filesize( $target_path );

		if ( ! $is_copied && is_file( $target_path ) ) {
			wp_delete_file( $target_path );
		}

		return $is_copied;
	}

	/**
	 * Restore an attachment's original file, metadata and URLs, and make it a candidate again.
	 *
	 * The processing log is kept. See docs/developers/internals.md, "Trash".
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return bool True on success; on failure the current files and the backup are kept.
	 */
	public function restore( int $attachment_id ): bool {
		$success = false;

		if ( ! acquire_file_lock() ) {
			log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: another request was still changing images after %d seconds.', $attachment_id, FILE_LOCK_TIMEOUT ) );
		} else {
			try {
				// Another request may have changed this attachment while we waited.
				wp_cache_delete( $attachment_id, 'post_meta' );

				$success = $this->restore_unlocked( $attachment_id );
			} finally {
				release_file_lock();
			}
		}

		return $success;
	}

	/**
	 * Check a restore can go ahead, then run it; restore() holds the lock.
	 *
	 * @since 2.1.2
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	private function restore_unlocked( int $attachment_id ): bool {
		$success          = false;
		$backup           = $this->get_backup( $attachment_id );
		$trash_path       = (string) ( $backup['path'] ?? '' );
		$orig_path        = (string) ( $backup['orig_path'] ?? '' );
		$conflicting_path = is_null( $backup ) ? '' : $this->find_restore_conflict( $attachment_id, $backup );

		if ( is_null( $backup ) ) {
			log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: it has no backup record.', $attachment_id ) );
		} elseif ( '' !== $conflicting_path ) {
			log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: another image now uses %s. The backup is kept.', $attachment_id, $conflicting_path ) );
		} elseif ( '' === $orig_path || ! is_file( $trash_path ) ) {
			log_error( sprintf( 'Trash_Manager: cannot restore attachment %d: the backed-up file %s is missing.', $attachment_id, $trash_path ) );
		} else {
			$current_file = (string) get_attached_file( $attachment_id );
			$current_meta = wp_get_attachment_metadata( $attachment_id );
			$current_meta = is_array( $current_meta ) ? $current_meta : array();

			if ( ! $this->put_back_files( $backup, get_attachment_file_paths( $current_file, $current_meta ) ) ) {
				log_error( sprintf( 'Trash_Manager: restore of attachment %d failed: its files could not be copied back to %s. The current image and the backup are kept.', $attachment_id, dirname( $orig_path ) ) );
			} else {
				$this->finish_restore( $attachment_id, $backup, $current_file, $current_meta );
				$success = true;
			}
		}

		return $success;
	}

	/**
	 * Copy the backed-up files to their original paths, the main file last.
	 *
	 * Each is first copied beside its target, so a full disk or a read-only directory is found
	 * before any file is replaced.
	 *
	 * @since 2.1.2
	 * @param array<string, mixed> $backup        Backup record.
	 * @param array<int, string>   $current_paths The attachment's current files.
	 * @return bool False when any file could not be put back.
	 */
	private function put_back_files( array $backup, array $current_paths ): bool {
		$targets       = $this->get_restore_targets( $backup );
		$staged_paths  = array();
		$placed_paths  = array();
		$is_successful = true;

		foreach ( $targets as $orig_path => $trash_path ) {
			if ( '' === $trash_path || ! is_file( $trash_path ) ) {
				// finish_restore() regenerates a size that has no backup file.
				continue;
			}

			$staged_path = dirname( $orig_path ) . '/' . uniqid( 'tri-restore-', true ) . '.tmp';

			if ( ! $this->copy_file( $trash_path, $staged_path ) ) {
				$is_successful = false;
				break;
			}

			$staged_paths[ $orig_path ] = $staged_path;
		}

		foreach ( $is_successful ? array_reverse( $staged_paths, true ) : array() as $orig_path => $staged_path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- A rename within one directory; the caller logs a failure.
			if ( ! @rename( $staged_path, $orig_path ) ) {
				$is_successful = false;
				break;
			}

			$placed_paths[] = $orig_path;
		}

		if ( ! $is_successful ) {
			foreach ( array_merge( array_values( $staged_paths ), array_diff( $placed_paths, $current_paths ) ) as $path ) {
				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}

		return $is_successful;
	}

	/**
	 * Point the attachment at its restored files, remove the replaced ones, and drop the backup.
	 *
	 * @since 2.1.2
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $backup        Backup record.
	 * @param string               $current_file  The file being replaced.
	 * @param array<string, mixed> $current_meta  Its metadata.
	 */
	private function finish_restore( int $attachment_id, array $backup, string $current_file, array $current_meta ): void {
		$orig_path = (string) $backup['orig_path'];

		delete_attachment_files( $attachment_id, $current_file, $current_meta, array_keys( $this->get_restore_targets( $backup ) ) );
		update_attached_file( $attachment_id, $orig_path );

		if ( isset( $backup['metadata'] ) && is_array( $backup['metadata'] ) ) {
			// Regenerating would drop sizes the theme no longer registers.
			$metadata = $this->repair_missing_sizes( $attachment_id, $backup );
		} else {
			if ( ! function_exists( 'wp_create_image_subsizes' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}

			// wp_generate_attachment_metadata() would fire the filter Upload_Handler processes
			// new uploads on, and convert the image again.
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

		// The processor's URL rewrite in reverse; unchanged names make no pairs.
		if ( is_array( $metadata ) ) {
			$scope = Plugin::instance()->get_settings()->get_search_replace_scope();
			Plugin::instance()->get_search_replace()->rewrite_attachment_rename( $attachment_id, $current_meta, $metadata, $scope, false );
		}

		$this->purge( $attachment_id );

		// Without these the restored image would stay out of every later bulk run.
		delete_post_meta( $attachment_id, META_PROCESSED_AT );
		Plugin::instance()->get_skip_memo()->clear( $attachment_id );
	}

	/**
	 * Regenerate sizes the old metadata lists but the backup lacked; one that can't be made is dropped.
	 *
	 * @since 2.1.2
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $backup        Backup record, its main file already restored.
	 * @return array<string, mixed> Metadata that lists only files that exist.
	 */
	private function repair_missing_sizes( int $attachment_id, array $backup ): array {
		$metadata  = $backup['metadata'];
		$orig_path = (string) $backup['orig_path'];
		$base_dir  = trailingslashit( dirname( $orig_path ) );
		$rules     = Plugin::instance()->get_settings()->get_processing_rules();
		$processor = new Image_Processor();

		foreach ( is_array( $metadata['sizes'] ?? null ) ? $metadata['sizes'] : array() as $size_key => $size ) {
			$size_path = $base_dir . (string) ( $size['file'] ?? '' );

			if ( is_file( $size_path ) ) {
				continue;
			}

			$mime  = (string) ( $size['mime-type'] ?? $backup['mime'] ?? '' );
			$error = empty( $size['file'] ) ? 'It has no file name.' : $processor->write_derivative(
				array(
					'width'       => (int) ( $size['width'] ?? 0 ),
					'height'      => (int) ( $size['height'] ?? 0 ),
					'target_mime' => $mime,
					'quality'     => MIME_JPEG === $mime ? $rules['jpeg_quality'] : $rules['lossy_quality'],
					'strip_exif'  => false,
				),
				$orig_path,
				$size_path
			);

			if ( '' !== $error ) {
				unset( $metadata['sizes'][ $size_key ] );
				log_error( sprintf( 'Trash_Manager: size %s of attachment %d was not in the backup and could not be regenerated. %s', $size_key, $attachment_id, $error ) );
			}
		}

		if ( ! empty( $metadata['original_image'] ) && ! is_file( $base_dir . $metadata['original_image'] ) ) {
			log_error( sprintf( 'Trash_Manager: the unscaled original %s of attachment %d was not in the backup.', $metadata['original_image'], $attachment_id ) );
			unset( $metadata['original_image'] );
		}

		return $metadata;
	}

	/**
	 * Map each path a restore fills to its backup file, main file first; '' when a size has none.
	 *
	 * @since 2.1.2
	 * @param array<string, mixed> $backup Backup record.
	 * @return array<string, string>
	 */
	private function get_restore_targets( array $backup ): array {
		$orig_path = (string) ( $backup['orig_path'] ?? '' );
		$metadata  = is_array( $backup['metadata'] ?? null ) ? $backup['metadata'] : array();
		$targets   = array_fill_keys( get_attachment_file_paths( $orig_path, $metadata ), '' );

		foreach ( is_array( $backup['derivatives'] ?? null ) ? $backup['derivatives'] : array() as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['orig_path'] ) ) {
				$targets[ (string) $entry['orig_path'] ] = (string) ( $entry['trash_path'] ?? '' );
			}
		}

		$targets[ $orig_path ] = (string) ( $backup['path'] ?? '' );

		return $targets;
	}

	/**
	 * Find a path a restore would fill that belongs to another image; '' when there is none.
	 *
	 * @since 2.1.2
	 * @param int                  $attachment_id Attachment being restored.
	 * @param array<string, mixed> $backup        Its backup record.
	 * @return string
	 */
	private function find_restore_conflict( int $attachment_id, array $backup ): string {
		$targets          = $this->get_restore_targets( $backup );
		$metadata         = wp_get_attachment_metadata( $attachment_id );
		$own_paths        = get_attachment_file_paths( (string) get_attached_file( $attachment_id ), is_array( $metadata ) ? $metadata : array() );
		$used_paths       = get_paths_used_by_others( array_keys( $targets ), $attachment_id );
		$conflicting_path = '';

		foreach ( $targets as $orig_path => $trash_path ) {
			// A leftover nobody uses is harmless when it is identical to the backup.
			$is_other_file = is_file( $orig_path ) && is_file( $trash_path )
				&& ! in_array( $orig_path, $own_paths, true )
				&& md5_file( $orig_path ) !== md5_file( $trash_path );

			if ( $is_other_file || in_array( $orig_path, $used_paths, true ) ) {
				$conflicting_path = $orig_path;
				break;
			}
		}

		return $conflicting_path;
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
	 * Clear every backup record and remove the whole tri-trash directory, orphaned files included.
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
	 * List attachment IDs that have a backup, newest upload first.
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
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Backups are found by their meta key, which is indexed.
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
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Backups are found by their meta key, which is indexed.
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
	 * Purge backups older than the retention window; 0 days purges nothing.
	 *
	 * A record whose date cannot be read is left alone.
	 *
	 * @since 0.6.0
	 *
	 * @param int  $retention_days Age threshold in days; 0 disables purging.
	 * @param bool $is_dry_run        When true, report what would be purged
	 *                             without deleting anything.
	 *
	 * @return array<string, mixed> Report: `{examined, purged, purged_ids}`.
	 */
	public function purge_expired( int $retention_days, bool $is_dry_run = false ): array {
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

					$trashed_at = parse_stored_time( $backup['trashed_at'] ?? null );

					if ( ! is_null( $trashed_at ) && $trashed_at < $cutoff ) {
						if ( ! $is_dry_run ) {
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
	 * Get every attachment ID that has a backup, unpaged, for the retention purge.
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
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Backups are found by their meta key, which is indexed.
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
}
