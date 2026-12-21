<?php
/**
 * Attachment_Processor class.
 *
 * @package Tidy_Resize_Images
 * @since 0.2.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Processes one attachment end to end, for uploads, bulk runs, the CLI and Optimize Now.
 *
 * In order: guards (protected, readable, skip memo), plan, stop for a dry run, back up,
 * encode, discard a larger result (recording a skip memo), swap the file in, regenerate
 * sizes, rewrite URLs when the filename changed, and record the result. is_running() is
 * true while sizes regenerate, so Upload_Handler ignores that metadata filter call.
 *
 * @since 0.2.0
 */
class Attachment_Processor {

	/**
	 * Maximum entries kept in `_tri_processing_log` (most-recent-first).
	 */
	private const LOG_LIMIT = 5;

	/**
	 * Re-entry guard, set true while we are mid-flight inside
	 * `wp_create_image_subsizes()`. Per-request; concurrent requests have
	 * independent flags.
	 *
	 * @var bool
	 */
	private bool $is_running = false;

	/**
	 * Public guard accessor — Upload_Handler::should_process() consults this
	 * to avoid double-processing the just-swapped file.
	 *
	 * @since 0.2.0
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return $this->is_running;
	}

	/**
	 * Process an attachment end-to-end and return a single Result.
	 *
	 * Result shape:
	 *
	 *   array(
	 *     'id'              => int,
	 *     'action'          => 'committed' | 'discarded' | 'skipped' | 'errored' | 'planned',
	 *     'reason'          => string,
	 *     'source_mime'     => string,
	 *     'target_mime'     => string,
	 *     'quality'         => int,
	 *     'savings_bytes'   => int,
	 *     'savings_percent' => float,
	 *     'output_meta'     => array,    // post-swap WP metadata; empty unless action='committed'
	 *     'error'           => string,
	 *   )
	 *
	 * @since 0.2.0
	 *
	 * @param int                       $id            Attachment post ID.
	 * @param bool                      $is_dry_run    Plan without mutating.
	 * @param array<string, mixed>|null $orig_metadata Optional pre-swap
	 *                                                 metadata. If null the
	 *                                                 method fetches via
	 *                                                 wp_get_attachment_metadata().
	 *
	 * @return array<string, mixed>
	 */
	public function process( int $id, bool $is_dry_run, ?array $orig_metadata = null ): array {
		$result       = $this->empty_result( $id );
		$processed_at = get_post_meta( $id, META_PROCESSED_AT, true );
		$lock_error   = $is_dry_run ? '' : acquire_file_lock();

		if ( $is_dry_run ) {
			$result = $this->process_unlocked( $id, true, $orig_metadata, $result );
		} elseif ( '' !== $lock_error ) {
			$result['action'] = 'errored';
			$result['reason'] = 'busy';
			$result['error']  = $lock_error;
		} else {
			try {
				// Another request may have changed this attachment while we waited.
				wp_cache_delete( $id, 'post_meta' );

				if ( get_post_meta( $id, META_PROCESSED_AT, true ) !== $processed_at ) {
					$result['action'] = 'skipped';
					$result['reason'] = 'already_processed';
				} else {
					$result = $this->process_unlocked( $id, false, $orig_metadata, $result );
					$this->record_failure( $id, (string) $result['reason'] );
				}
			} finally {
				release_file_lock();
			}
		}

		if ( 'errored' === $result['action'] || '' !== $result['error'] ) {
			log_error( sprintf( 'Attachment_Processor: attachment %d %s (%s). %s', $id, $result['action'], $result['reason'], $result['error'] ) );
		}

		return $result;
	}

	/**
	 * Mark an image whose file is missing or unreadable, so bulk runs leave it out; any other result clears the mark.
	 *
	 * @since 2.4.0
	 * @param int    $id     Attachment post ID.
	 * @param string $reason Reason from the result.
	 */
	private function record_failure( int $id, string $reason ): void {
		if ( REASON_SOURCE_UNREADABLE === $reason ) {
			update_post_meta( $id, META_FAILED_AT, time() );
		} elseif ( 'busy' !== $reason ) {
			delete_post_meta( $id, META_FAILED_AT );
		} else {
			// Another request had the image; nothing was learned about its file.
		}
	}

	/**
	 * Check the attachment can be processed, then plan and run it; process() holds the lock.
	 *
	 * @since 2.1.2
	 *
	 * @param int                       $id            Attachment post ID.
	 * @param bool                      $is_dry_run    Plan without changing anything.
	 * @param array<string, mixed>|null $orig_metadata Pre-swap metadata, or null to fetch it.
	 * @param array<string, mixed>      $result        Empty result.
	 *
	 * @return array<string, mixed>
	 */
	private function process_unlocked( int $id, bool $is_dry_run, ?array $orig_metadata, array $result ): array {
		$current_file = (string) get_attached_file( $id );
		$settings     = Plugin::instance()->get_settings();
		$rules        = $settings->get_processing_rules();
		$hash         = get_rules_hash( $rules );

		if ( is_attachment_protected( $id ) ) {
			$result['action'] = 'skipped';
			$result['reason'] = 'protected';
		} elseif ( '' === $current_file || ! file_exists( $current_file ) ) {
			$result['action'] = 'errored';
			$result['reason'] = 'source_unreadable';
			$result['error']  = '' === $current_file
				? 'No file is recorded for this attachment.'
				: sprintf( 'File not found: %s', _wp_relative_upload_path( $current_file ) );
		} elseif ( Plugin::instance()->get_skip_memo()->should_skip( $id, $hash ) ) {
			$result['action'] = 'skipped';
			$result['reason'] = 'skip_memo_match';
		} else {
			$context = array(
				'id'                => $id,
				'current_file'      => $current_file,
				'rules'             => $rules,
				'hash'              => $hash,
				'is_backup_enabled' => $settings->get_bool( OPTION_BEHAVIOUR_BACKUP_ORIGINALS ),
				'orig_metadata'     => $orig_metadata,
			);

			$result = $this->plan_and_run( $context, $is_dry_run, $result );
		}

		return $result;
	}

	/**
	 * Plan the change, then stop at a skip or a dry run, or back up and run it.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $context    Attachment ID, file, rules, hash, backup setting and metadata.
	 * @param bool                 $is_dry_run Plan without changing anything.
	 * @param array<string, mixed> $result     Result so far.
	 *
	 * @return array<string, mixed>
	 */
	private function plan_and_run( array $context, bool $is_dry_run, array $result ): array {
		$id          = (int) $context['id'];
		$trash       = Plugin::instance()->get_trash_manager();
		$processor   = new Image_Processor();
		$plan        = $processor->plan( $context['current_file'], $context['rules'] );
		$source_meta = isset( $plan['source_meta'] ) && is_array( $plan['source_meta'] ) ? $plan['source_meta'] : array();

		$result['source_mime'] = (string) ( $source_meta['mime'] ?? '' );
		$result['target_mime'] = (string) ( $plan['target_mime'] ?? '' );
		$result['quality']     = (int) ( $plan['quality'] ?? 0 );
		$result['reason']      = (string) ( $plan['reason'] ?? '' );

		if ( 'skip' === ( $plan['action'] ?? 'skip' ) ) {
			$result['action'] = 'skipped';

			if ( 'source_unreadable' === $result['reason'] ) {
				$result['error'] = sprintf( 'Could not read the file as an image: %s', _wp_relative_upload_path( $context['current_file'] ) );
			}

			$this->record_log( $id, $result );
		} elseif ( $is_dry_run ) {
			// A dry run is a preview, so it leaves no entry in the processing log.
			$result['action'] = 'planned';
		} elseif ( $context['is_backup_enabled'] && ! $trash->backup( $id ) ) {
			$result['action'] = 'errored';
			$result['reason'] = 'backup_failed';
			$result['error']  = sprintf( 'Could not copy the original to the trash: %s', _wp_relative_upload_path( $context['current_file'] ) );
			$this->record_log( $id, $result );
		} else {
			$result = $this->execute_plan( $context, $processor, $plan, $result );

			if ( $context['is_backup_enabled'] && 'committed' !== $result['action'] ) {
				$trash->purge_if_unchanged( $id );
			}
		}

		return $result;
	}

	/**
	 * Encode the image, falling back to a source-format recompress, and commit or discard the result.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $context   Attachment ID, file, rules, hash, backup setting and metadata.
	 * @param Image_Processor      $processor Processor that made the plan.
	 * @param array<string, mixed> $plan      Image_Processor::plan() result.
	 * @param array<string, mixed> $result    Result so far.
	 *
	 * @return array<string, mixed>
	 */
	private function execute_plan( array $context, Image_Processor $processor, array $plan, array $result ): array {
		$id   = (int) $context['id'];
		$exec = $processor->execute( $plan, $context['current_file'] );

		if ( ! $exec['success'] ) {
			$result['action'] = 'errored';
			$result['reason'] = 'execute_failed';
			$result['error']  = (string) ( $exec['error'] ?? '' );
			$this->record_log( $id, $result );
		} else {
			if ( ! $exec['committed'] ) {
				// The conversion came out larger; a recompress in the source format often wins for JPEGs.
				$fallback = $this->try_recompress_fallback( $processor, $plan, $context['rules'], $context['current_file'] );

				if ( ! is_null( $fallback ) ) {
					$exec                  = $fallback['exec'];
					$plan                  = $fallback['plan'];
					$result['target_mime'] = (string) $plan['target_mime'];
					$result['quality']     = (int) $plan['quality'];
				}
			}

			if ( ! $exec['committed'] ) {
				Plugin::instance()->get_skip_memo()->record( $id, (string) ( $plan['target_mime'] ?? '' ), $context['hash'] );

				$result['action']        = 'discarded';
				$result['reason']        = 'result_larger_than_source';
				$result['savings_bytes'] = (int) ( $exec['savings_bytes'] ?? 0 );
				$this->record_log( $id, $result );
			} else {
				// Upload_Handler passes in-flight metadata, which isn't saved to post meta yet.
				$orig_metadata = $context['orig_metadata'];

				if ( is_null( $orig_metadata ) ) {
					$fetched       = wp_get_attachment_metadata( $id );
					$orig_metadata = is_array( $fetched ) ? $fetched : array();
				}

				$result = $this->commit( $id, $context['current_file'], $exec, $plan, $orig_metadata, $context['is_backup_enabled'], $result );
			}
		}

		return $result;
	}

	/**
	 * Swap the file in, regenerate intermediates, rewrite URLs and record the change.
	 *
	 * Nothing is deleted until the new file is in place and the old ones are backed up, nor while
	 * another attachment uses it.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $id                Attachment post ID.
	 * @param string               $current_file      Path of the source file.
	 * @param array<string, mixed> $exec              Image_Processor::execute() result.
	 * @param array<string, mixed> $plan              Image_Processor::plan() result.
	 * @param array<string, mixed> $orig_metadata     Pre-swap metadata.
	 * @param bool                 $is_backup_enabled Operator's backup setting.
	 * @param array<string, mixed> $result            Pre-populated Result.
	 *
	 * @return array<string, mixed>
	 */
	private function commit( int $id, string $current_file, array $exec, array $plan, array $orig_metadata, bool $is_backup_enabled, array $result ): array {
		$output_path   = (string) $exec['output_path'];
		$output_mime   = (string) ( $exec['output_meta']['mime'] ?? $plan['target_mime'] ?? '' );
		$source_mime   = (string) ( $plan['source_meta']['mime'] ?? '' );
		$trash_manager = Plugin::instance()->get_trash_manager();
		$final_path    = '';
		$lock_error    = renew_file_lock();

		// Encoding can outlast the database connection, and the lock goes with it.
		wp_cache_delete( $id, 'post_meta' );

		if ( '' !== $lock_error || (string) get_attached_file( $id ) !== $current_file || ! is_file( $current_file ) ) {
			$result['reason'] = 'busy';
			$result['error']  = '' !== $lock_error ? $lock_error : 'Another request changed this image while it was being converted.';
		} elseif ( $is_backup_enabled && ! $trash_manager->backup_derivatives( $id, $orig_metadata ) ) {
			$result['reason'] = 'backup_failed';
			$result['error']  = sprintf( 'Could not copy every size file to the trash: %s', _wp_relative_upload_path( $current_file ) );
		} else {
			$final_path = $this->publish_output( $id, $current_file, $output_path, $output_mime, $orig_metadata );

			if ( '' === $final_path ) {
				$result['reason'] = 'swap_failed';
				$result['error']  = sprintf( 'Could not move the converted file into %s.', dirname( $current_file ) );
			}
		}

		$is_filename_changed = $output_mime !== $source_mime || $final_path !== $current_file;

		if ( '' === $final_path ) {
			wp_delete_file( $output_path );

			$result['action'] = 'errored';
			$this->record_log( $id, $result );
		} else {
			// Old metadata can name a file that was missing until the move above filled it.
			delete_attachment_files( $id, $current_file, $orig_metadata, array( $final_path ) );

			update_attached_file( $id, $final_path );

			if ( $is_filename_changed ) {
				wp_update_post(
					array(
						'ID'             => $id,
						'post_mime_type' => $output_mime,
					)
				);

				$backup = $is_backup_enabled ? $trash_manager->get_backup( $id ) : null;

				if ( ! is_null( $backup ) ) {
					$backup['filename_changed'] = true;
					update_post_meta( $id, META_BACKUP, $backup );
				}
			}

			if ( ! function_exists( 'wp_create_image_subsizes' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}

			// Upload_Handler checks is_running() so the regenerate below doesn't re-process the new file.
			$this->is_running = true;
			$new_meta         = wp_create_image_subsizes( $final_path, $id );
			$this->is_running = false;

			if ( ! is_array( $new_meta ) ) {
				$new_meta = array();
			}

			// Sizes in the old metadata that are no longer registered would 404.
			$derivatives_renamed = 0;

			if ( ! empty( $orig_metadata['sizes'] ) && ! empty( $new_meta ) ) {
				$gap_result          = $this->fill_orphan_derivatives( $final_path, $output_mime, $plan, $orig_metadata, $new_meta );
				$new_meta            = $gap_result['new_meta'];
				$derivatives_renamed = $gap_result['count'];

				if ( $gap_result['count'] > 0 ) {
					wp_update_attachment_metadata( $id, $new_meta );
				}
			}

			// A size's name can change even when the main file's doesn't; unchanged names make no pairs.
			if ( ! empty( $orig_metadata ) && ! empty( $new_meta ) ) {
				$scope = Plugin::instance()->get_settings()->get_search_replace_scope();
				Plugin::instance()->get_search_replace()->rewrite_attachment_rename( $id, $orig_metadata, $new_meta, $scope, false );
			}

			update_post_meta( $id, META_PROCESSED_AT, time() );

			$result['action']              = 'committed';
			$result['reason']              = 'committed';
			$result['savings_bytes']       = (int) ( $exec['savings_bytes'] ?? 0 );
			$result['savings_percent']     = (float) ( $exec['savings_percent'] ?? 0.0 );
			$result['output_meta']         = $new_meta;
			$result['derivatives_renamed'] = $derivatives_renamed;

			$this->record_log( $id, $result );
		}

		return $result;
	}

	/**
	 * Move the converted file to a free name, picking another if that one is taken first.
	 *
	 * @since 2.1.2
	 *
	 * @param int                  $id            Attachment post ID.
	 * @param string               $current_file  Path of the source file.
	 * @param string               $output_path   Path of the converted temp file.
	 * @param string               $output_mime   Its MIME type.
	 * @param array<string, mixed> $orig_metadata Pre-swap metadata.
	 *
	 * @return string Path it was moved to, or '' on failure.
	 */
	private function publish_output( int $id, string $current_file, string $output_path, string $output_mime, array $orig_metadata ): string {
		$published_path = '';

		for ( $attempt = 1; $attempt <= MAX_PUBLISH_ATTEMPTS; $attempt++ ) {
			$candidate_path = get_available_final_path( $id, $current_file, $output_mime, $orig_metadata );

			if ( '' !== $candidate_path && publish_file( $output_path, $candidate_path, $candidate_path === $current_file ) ) {
				$published_path = $candidate_path;
				break;
			}
		}

		return $published_path;
	}

	/**
	 * Regenerate sizes in the old metadata that the theme no longer registers, so links to them survive.
	 *
	 * Each is cropped from the centre, since metadata holds no crop offset, and added to $new_meta so
	 * the URL rewrite pairs it with the old name. Links to one that can't be made, such as a size
	 * larger than the new image, go to the full-size file instead.
	 *
	 * @since 0.5.0
	 *
	 * @param string               $final_path    Absolute path to the renamed parent.
	 * @param string               $output_mime   Target MIME (e.g. 'image/webp').
	 * @param array<string, mixed> $plan          Plan from Image_Processor (for quality + strip_exif).
	 * @param array<string, mixed> $orig_metadata Pre-rename metadata snapshot.
	 * @param array<string, mixed> $new_meta      Post-rename metadata from wp_create_image_subsizes.
	 *
	 * @return array{new_meta: array<string, mixed>, count: int}
	 */
	private function fill_orphan_derivatives( string $final_path, string $output_mime, array $plan, array $orig_metadata, array $new_meta ): array {
		$base_dir   = trailingslashit( dirname( $final_path ) );
		$new_stem   = pathinfo( $final_path, PATHINFO_FILENAME );
		$new_ext    = pathinfo( $final_path, PATHINFO_EXTENSION );
		$count      = 0;
		$processor  = new Image_Processor();
		$strip_exif = (bool) ( $plan['strip_exif'] ?? false );
		$quality    = (int) ( $plan['quality'] ?? 0 );

		$new_sizes = isset( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ? $new_meta['sizes'] : array();

		foreach ( $orig_metadata['sizes'] as $size_key => $old_size ) {
			if ( isset( $new_sizes[ $size_key ] ) ) {
				continue;
			}

			$old_basename = (string) ( $old_size['file'] ?? '' );
			$width        = (int) ( $old_size['width'] ?? 0 );
			$height       = (int) ( $old_size['height'] ?? 0 );

			if ( '' === $old_basename || $width <= 0 || $height <= 0 ) {
				continue;
			}

			$new_basename = sprintf( '%s-%dx%d.%s', $new_stem, $width, $height, $new_ext );
			$new_path     = $base_dir . $new_basename;
			$spec         = array(
				'width'       => $width,
				'height'      => $height,
				'target_mime' => $output_mime,
				'quality'     => $quality,
				'strip_exif'  => $strip_exif,
			);

			if ( in_array( $new_basename, array_column( $new_meta['sizes'] ?? array(), 'file' ), true ) ) {
				// Another size has the same dimensions, so they share the file.
				$error = '';
			} elseif ( file_exists( $new_path ) ) {
				$error = 'Another image has that file name.';
			} else {
				$error = $processor->write_derivative( $spec, $final_path, $new_path );
			}

			if ( '' !== $error ) {
				log_error( sprintf( 'Attachment_Processor: could not regenerate size %s (%s) as %s; links to it now use the full-size image. %s', $size_key, $old_basename, $new_basename, $error ) );
				continue;
			}

			$bytes_raw = filesize( $new_path );

			$new_meta['sizes'][ $size_key ] = array(
				'file'      => $new_basename,
				'width'     => $width,
				'height'    => $height,
				'mime-type' => $output_mime,
				'filesize'  => is_int( $bytes_raw ) ? $bytes_raw : 0,
			);

			++$count;
		}

		return array(
			'new_meta' => $new_meta,
			'count'    => $count,
		);
	}

	/**
	 * Recompress in the source format after a conversion came out larger; null when that is no smaller either.
	 *
	 * @since 0.4.0
	 *
	 * @param Image_Processor      $processor    Shared processor instance.
	 * @param array<string, mixed> $plan         Original (primary) plan.
	 * @param array<string, mixed> $rules        Ruleset.
	 * @param string               $current_file Source file path.
	 *
	 * @return array{exec: array<string, mixed>, plan: array<string, mixed>}|null
	 */
	private function try_recompress_fallback( Image_Processor $processor, array $plan, array $rules, string $current_file ): ?array {
		$fallback      = null;
		$fallback_plan = $processor->recompress_plan( $plan, $rules );

		if ( ! is_null( $fallback_plan ) ) {
			$fallback_exec = $processor->execute( $fallback_plan, $current_file );

			if ( $fallback_exec['success'] && $fallback_exec['committed'] ) {
				$fallback = array(
					'exec' => $fallback_exec,
					'plan' => $fallback_plan,
				);
			} else {
				// execute() removes its own temp file when the result is larger; this covers anything else.
				$temp_output_path = (string) ( $fallback_exec['output_path'] ?? '' );

				if ( '' !== $temp_output_path && file_exists( $temp_output_path ) ) {
					wp_delete_file( $temp_output_path );
				}
			}
		}

		return $fallback;
	}

	/**
	 * Append a Result summary to `_tri_processing_log` (newest first).
	 *
	 * Capped at LOG_LIMIT entries to bound postmeta size. Dry-run callers
	 * skip this method — a planned action is a preview, not a real event.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $id     Attachment post ID.
	 * @param array<string, mixed> $result Result whose action/reason/savings
	 *                                     are being recorded.
	 *
	 * @return void
	 */
	private function record_log( int $id, array $result ): void {
		$entry = array(
			'at'                  => time(),
			'action'              => (string) $result['action'],
			'reason'              => (string) $result['reason'],
			'source_mime'         => (string) $result['source_mime'],
			'target_mime'         => (string) $result['target_mime'],
			'savings_bytes'       => (int) $result['savings_bytes'],
			'savings_percent'     => (float) $result['savings_percent'],
			'derivatives_renamed' => (int) ( $result['derivatives_renamed'] ?? 0 ),
		);

		$existing = get_post_meta( $id, META_PROCESSING_LOG, true );
		$log      = is_array( $existing ) ? $existing : array();

		array_unshift( $log, $entry );

		if ( count( $log ) > self::LOG_LIMIT ) {
			$log = array_slice( $log, 0, self::LOG_LIMIT );
		}

		update_post_meta( $id, META_PROCESSING_LOG, $log );
	}

	/**
	 * Build an empty Result with default zero values.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id Attachment post ID.
	 *
	 * @return array<string, mixed>
	 */
	private function empty_result( int $id ): array {
		return array(
			'id'                  => $id,
			'action'              => 'skipped',
			'reason'              => '',
			'source_mime'         => '',
			'target_mime'         => '',
			'quality'             => 0,
			'savings_bytes'       => 0,
			'savings_percent'     => 0.0,
			'derivatives_renamed' => 0,
			'output_meta'         => array(),
			'error'               => '',
		);
	}
}
