<?php
/**
 * Attachment Processor: shared end-to-end commit pipeline used by
 * Upload_Handler, Bulk_Processor, and the M8 "Optimize Now" row action.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Attachment Processor.
 *
 * Single shared `process()` entry point owns the destructive flow:
 *
 *   1. Guard checks (protected, source readable, skip-memo)
 *   2. Plan via Image_Processor
 *   3. Dry-run short-circuit (returns Result with action='planned')
 *   4. Backup original to trash (if enabled)
 *   5. Execute transformation to a temp file
 *   6. Discard if result was larger than source (records skip-memo)
 *   7. Swap temp file into place, delete stale intermediates
 *   8. Regenerate WP intermediate sizes for the new file
 *   9. Search-replace DB references when filename changed
 *  10. Append `_tri_processed_at` + `_tri_processing_log` meta
 *
 * Callers may pass an optional `$orig_metadata` so Upload_Handler can hand
 * in the metadata WP just generated (which is in flight inside the
 * `wp_generate_attachment_metadata` filter and not yet saved to postmeta).
 * Bulk_Processor and "Optimize Now" pass null and we fetch via
 * `wp_get_attachment_metadata()`.
 *
 * Returns a single Result shape regardless of outcome — callers map to
 * whatever surface they need (filter return, log row, AJAX response).
 *
 * Search-replace runs unconditionally on filename changes. For a fresh
 * upload there are no DB references yet so the queries are no-ops; the
 * cost buys a uniform contract for third-party hooks.
 *
 * Re-entry guard: `wp_create_image_subsizes()` fires the
 * `wp_generate_attachment_metadata` filter that Upload_Handler hooks. We
 * set a per-request static flag while regenerating so the upload handler
 * can detect and skip self-induced recursion.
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

		if ( 'errored' === $result['action'] ) {
			log_error( sprintf( 'Attachment_Processor: attachment %d errored (%s). %s', $id, $result['reason'], $result['error'] ) );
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
		$processor   = new Image_Processor();
		$plan        = $processor->plan( $context['current_file'], $context['rules'] );
		$source_meta = isset( $plan['source_meta'] ) && is_array( $plan['source_meta'] ) ? $plan['source_meta'] : array();

		$result['source_mime'] = (string) ( $source_meta['mime'] ?? '' );
		$result['target_mime'] = (string) ( $plan['target_mime'] ?? '' );
		$result['quality']     = (int) ( $plan['quality'] ?? 0 );
		$result['reason']      = (string) ( $plan['reason'] ?? '' );

		if ( 'skip' === ( $plan['action'] ?? 'skip' ) ) {
			$result['action'] = 'skipped';
			$this->record_log( $id, $result );
		} elseif ( $is_dry_run ) {
			// A dry run is a preview, so it leaves no entry in the processing log.
			$result['action'] = 'planned';
		} elseif ( $context['is_backup_enabled'] && ! Plugin::instance()->get_trash_manager()->backup( $id ) ) {
			$result['action'] = 'errored';
			$result['reason'] = 'backup_failed';
			$this->record_log( $id, $result );
		} else {
			$result = $this->execute_plan( $context, $processor, $plan, $result );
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
		$id            = (int) $context['id'];
		$trash_manager = Plugin::instance()->get_trash_manager();
		$exec          = $processor->execute( $plan, $context['current_file'] );

		if ( ! $exec['success'] ) {
			if ( $context['is_backup_enabled'] ) {
				$trash_manager->purge( $id );
			}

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

				if ( $context['is_backup_enabled'] ) {
					$trash_manager->purge( $id );
				}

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
		$output_path         = (string) $exec['output_path'];
		$output_mime         = (string) ( $exec['output_meta']['mime'] ?? $plan['target_mime'] ?? '' );
		$source_mime         = (string) ( $plan['source_meta']['mime'] ?? '' );
		$final_path          = compute_final_path( $current_file, $output_mime );
		$is_filename_changed = ( $output_mime !== $source_mime );
		$trash_manager       = Plugin::instance()->get_trash_manager();

		// Back up the old derivatives before they are deleted, so restore() can put them back.
		if ( $is_filename_changed && $is_backup_enabled ) {
			$trash_manager->backup_derivatives( $id, $orig_metadata );
		}

		delete_intermediate_files( $current_file, $orig_metadata );

		if ( $current_file !== $final_path && file_exists( $current_file ) ) {
			wp_delete_file( $current_file );
		}

		if ( $output_path !== $final_path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Both paths are under uploads/; a failure is caught by the file_exists() check below.
			@rename( $output_path, $final_path );
		}

		if ( ! file_exists( $final_path ) ) {
			$result['action'] = 'errored';
			$result['reason'] = 'swap_failed';
			$result['error']  = sprintf( 'Could not move %s to %s.', $output_path, $final_path );
			$this->record_log( $id, $result );
		} else {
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

			// Sizes in the old metadata that are no longer registered would 404 after a rename.
			$derivatives_renamed = 0;

			if ( $is_filename_changed && ! empty( $orig_metadata['sizes'] ) && ! empty( $new_meta ) ) {
				$gap_result          = $this->fill_orphan_derivatives( $final_path, $output_mime, $plan, $orig_metadata, $new_meta );
				$new_meta            = $gap_result['new_meta'];
				$derivatives_renamed = $gap_result['count'];

				if ( $gap_result['count'] > 0 ) {
					wp_update_attachment_metadata( $id, $new_meta );
				}
			}

			if ( $is_filename_changed && ! empty( $orig_metadata ) && ! empty( $new_meta ) ) {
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
	 * Regenerate orphan derivative sizes that wp_create_image_subsizes
	 * dropped because the size key is no longer registered.
	 *
	 * Iterates the OLD metadata snapshot (not the currently-registered
	 * size list) — that's the entire point: themes that registered odd
	 * sizes (`696x461`, `534x462`) and have since deregistered them
	 * still have content references to those filenames. Without this
	 * step those references would 404 after a format conversion.
	 *
	 * For each old size_key not present in the new metadata:
	 *   1. Compute the expected new basename (old basename with new ext).
	 *   2. Regenerate the file at the old recorded width × height via
	 *      `Image_Processor::execute_derivative()`. Hard-cropped from
	 *      centre; old metadata has no crop offset.
	 *   3. Move the temp output into the uploads directory.
	 *   4. Inject a new entry into `$new_meta['sizes'][$size_key]` so
	 *      `Search_Replace::rewrite_attachment_rename()` pairs the URL
	 *      rewrite correctly.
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
		$new_ext    = mime_to_extension( $output_mime );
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

			$new_basename = swap_extension( $old_basename, $new_ext );
			$new_path     = $base_dir . $new_basename;

			$spec = array(
				'width'       => $width,
				'height'      => $height,
				'target_mime' => $output_mime,
				'quality'     => $quality,
				'strip_exif'  => $strip_exif,
			);

			$exec = $processor->execute_derivative( $spec, $final_path );

			if ( ! $exec['success'] ) {
				log_error( sprintf( 'Attachment_Processor: could not regenerate size %s (%s) as %s; links to it will break. %s', $size_key, $old_basename, $new_basename, (string) $exec['error'] ) );
				continue;
			}

			$tmp_output = (string) $exec['output_path'];

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Both paths are under uploads/; a failure is caught by the file_exists() check.
			if ( ! @rename( $tmp_output, $new_path ) || ! file_exists( $new_path ) ) {
				log_error( sprintf( 'Attachment_Processor: could not move regenerated size %s to %s; links to it will break.', $size_key, $new_path ) );

				if ( file_exists( $tmp_output ) ) {
					wp_delete_file( $tmp_output );
				}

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
	 * Attempt a source-format recompress fallback after a primary
	 * `convert` plan was discarded for being larger than the source.
	 *
	 * Returns an array `{ exec, plan }` on a successful fallback (caller
	 * uses these as the canonical exec/plan from here on), or null when
	 * either no fallback is applicable (`recompress_plan()` returned
	 * null) or the fallback itself failed / also produced a larger
	 * result.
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
