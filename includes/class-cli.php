<?php
/**
 * CLI class.
 *
 * @package Tidy_Resize_Images
 * @since 0.5.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * The top-level `wp tidy-images` command: caps, scan, process, protect, unprotect, restore.
 *
 * @since 0.5.0
 */
class CLI {

	/**
	 * Show detected GD / Imagick capabilities for image processing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images caps
	 *     wp tidy-images caps --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args (unused).
	 * @param array<string, string> $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function caps( array $args, array $assoc_args ): void {
		unset( $args );

		$caps    = Plugin::instance()->get_capabilities();
		$summary = $caps->get_summary();
		$format  = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$rows = array(
			array(
				'mime'    => '(extension)',
				'gd'      => $summary['gd'] ? 'yes' : 'no',
				'imagick' => $summary['imagick'] ? 'yes' : 'no',
				'any'     => ( $summary['gd'] || $summary['imagick'] ) ? 'yes' : 'no',
			),
		);

		foreach ( $summary['formats'] as $mime => $support ) {
			$rows[] = array(
				'mime'    => (string) $mime,
				'gd'      => $support['gd'] ? 'yes' : 'no',
				'imagick' => $support['imagick'] ? 'yes' : 'no',
				'any'     => ( $support['gd'] || $support['imagick'] ) ? 'yes' : 'no',
			);
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'mime', 'gd', 'imagick', 'any' ) );
	}

	/**
	 * List the images a bulk run would process, and count the ones it leaves out.
	 *
	 * Protected and processed images are not counted.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Maximum number of candidates to list.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--left-out=<reason>]
	 * : List the images left out for this reason instead.
	 * ---
	 * options:
	 *   - excluded_mime
	 *   - excluded_folder
	 *   - skip_memo_match
	 *   - source_unreadable
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images scan
	 *     wp tidy-images scan --limit=50 --format=json
	 *     wp tidy-images scan --format=count
	 *     wp tidy-images scan --format=ids
	 *     wp tidy-images scan --left-out=source_unreadable --limit=500 --format=ids
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args (unused).
	 * @param array<string, string> $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function scan( array $args, array $assoc_args ): void {
		unset( $args );

		$limit          = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 10;
		$format         = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$bulk_processor = Plugin::instance()->get_bulk_processor();
		$left_out       = isset( $assoc_args['left-out'] ) ? (string) $assoc_args['left-out'] : '';
		$left_out_count = 'ids' === $format || ( 'count' === $format && '' === $left_out ) ? array() : $bulk_processor->count_left_out();
		$total          = '' === $left_out ? $bulk_processor->count_candidates() : ( $left_out_count[ $left_out ] ?? 0 );
		$ids            = array();

		if ( 'count' !== $format ) {
			$ids = '' === $left_out ? $bulk_processor->find_candidates( 0, $limit ) : $bulk_processor->find_left_out( $left_out, $limit );
		}

		if ( 'count' === $format ) {
			\WP_CLI::log( (string) $total );
		} elseif ( 'ids' === $format ) {
			\WP_CLI::log( implode( ' ', $ids ) );
		} else {
			$rows = array();

			\WP_CLI::log( sprintf( '%s: %d (showing first %d)', '' === $left_out ? 'Total candidates' : "Left out, {$left_out}", $total, count( $ids ) ) );

			foreach ( '' === $left_out ? array_filter( $left_out_count ) : array() as $reason => $reason_count ) {
				\WP_CLI::log( sprintf( 'Left out, %s: %d', $reason, $reason_count ) );
			}

			foreach ( $ids as $id ) {
				$file  = (string) get_attached_file( $id );
				$bytes = file_exists( $file ) ? (int) filesize( $file ) : 0;

				$rows[] = array(
					'id'    => $id,
					'title' => (string) get_the_title( $id ),
					'mime'  => (string) get_post_mime_type( $id ),
					'bytes' => $bytes,
					'file'  => '' !== $file ? basename( $file ) : '',
				);
			}

			\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'title', 'mime', 'bytes', 'file' ) );
		}
	}

	/**
	 * Mark one or more attachments as protected (do-not-touch).
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more attachment IDs.
	 *
	 * [--dry-run]
	 * : Report what would change without changing it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images protect 1234
	 *     wp tidy-images protect 1234 1235 1236 --dry-run
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function protect( array $args, array $assoc_args ): void {
		$this->set_protection( $args, true, (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) );
	}

	/**
	 * Clear the protected (do-not-touch) flag from one or more attachments.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more attachment IDs.
	 *
	 * [--dry-run]
	 * : Report what would change without changing it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images unprotect 1234
	 *     wp tidy-images unprotect 1234 1235 1236 --dry-run
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function unprotect( array $args, array $assoc_args ): void {
		$this->set_protection( $args, false, (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) );
	}

	/**
	 * Process one or more attachments — or `--all` candidates from the scan.
	 *
	 * Mutating by default. Use `--dry-run` for a preview, or omit with the
	 * site's dry-run setting turned on to inherit it.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more attachment IDs.
	 *
	 * [--all]
	 * : Process every candidate from the bulk scan, batched.
	 *
	 * [--dry-run]
	 * : Plan the work without mutating files or DB.
	 *
	 * [--no-dry-run]
	 * : Force mutation even if the site setting has dry-run enabled.
	 *
	 * [--limit=<limit>]
	 * : Total cap on attachments processed in this --all run.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--batch-size=<batch>]
	 * : Per-batch size when looping in --all mode.
	 * ---
	 * default: 20
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images process 1234
	 *     wp tidy-images process 1234 1235 --dry-run
	 *     wp tidy-images process --all --limit=100
	 *     wp tidy-images process --all --dry-run
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function process( array $args, array $assoc_args ): void {
		$is_all     = ! empty( $assoc_args['all'] );
		$is_dry_run = $this->resolve_dry_run( $assoc_args );

		if ( $is_all && ! empty( $args ) ) {
			\WP_CLI::error( 'Pass either explicit IDs or --all, not both.' );
		} elseif ( $is_all ) {
			$this->process_all( $assoc_args, $is_dry_run );
		} elseif ( ! empty( $args ) ) {
			$this->process_ids( $args, $is_dry_run );
		} else {
			\WP_CLI::error( 'Provide one or more attachment IDs, or use --all.' );
		}
	}

	/**
	 * Restore attachments to the files they had before the plugin processed them.
	 *
	 * URL rewrites from a format conversion are reversed. Every ID is attempted; problems are
	 * listed and the command fails at the end if any ID could not be restored.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more attachment IDs.
	 *
	 * [--dry-run]
	 * : Report which attachments would be restored without restoring them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images restore 1234
	 *     wp tidy-images restore 1234 1235 --dry-run
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function restore( array $args, array $assoc_args ): void {
		$is_dry_run     = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$trash_manager  = Plugin::instance()->get_trash_manager();
		$restored_count = 0;
		$problems       = array();

		foreach ( $args as $raw_id ) {
			$id = absint( $raw_id );

			if ( 'attachment' !== get_post_type( $id ) ) {
				$problems[] = sprintf( '%s: not an attachment.', $raw_id );
			} elseif ( is_null( $trash_manager->get_backup( $id ) ) ) {
				$problems[] = sprintf( '#%d %s: no backup record.', $id, get_the_title( $id ) );
			} elseif ( $is_dry_run ) {
				\WP_CLI::log( sprintf( 'Would restore #%d %s', $id, get_the_title( $id ) ) );
				++$restored_count;
			} elseif ( $trash_manager->restore( $id ) ) {
				\WP_CLI::log( sprintf( 'Restored #%d %s', $id, get_the_title( $id ) ) );
				++$restored_count;
			} else {
				$problems[] = sprintf( '#%d %s: restore failed; see the PHP error log.', $id, get_the_title( $id ) );
			}
		}

		$this->finish( $is_dry_run ? 'Would restore' : 'Restored', $restored_count, $problems, $is_dry_run );
	}

	/**
	 * Set or clear the protected flag on attachments, listing any ID that isn't one.
	 *
	 * @since 0.5.0
	 *
	 * @param array<int, string> $ids           Positional args.
	 * @param bool               $is_protecting True to protect, false to unprotect.
	 * @param bool               $is_dry_run    Report without changing anything.
	 */
	private function set_protection( array $ids, bool $is_protecting, bool $is_dry_run ): void {
		$verb          = $is_protecting ? 'Protected' : 'Unprotected';
		$changed_count = 0;
		$problems      = array();

		if ( $is_dry_run ) {
			$verb = $is_protecting ? 'Would protect' : 'Would unprotect';
		}

		foreach ( $ids as $raw_id ) {
			$id = absint( $raw_id );

			if ( 'attachment' !== get_post_type( $id ) ) {
				$problems[] = sprintf( '%s: not an attachment.', $raw_id );
			} else {
				if ( $is_dry_run ) {
					// Report only.
				} elseif ( $is_protecting ) {
					update_post_meta( $id, META_PROTECTED, '1' );
				} else {
					delete_post_meta( $id, META_PROTECTED );
				}

				\WP_CLI::log( sprintf( '%s #%d %s', $verb, $id, get_the_title( $id ) ) );
				++$changed_count;
			}
		}

		$this->finish( $verb, $changed_count, $problems, $is_dry_run );
	}

	/**
	 * End a multi-ID command: list every problem and fail if there were any, otherwise report success.
	 *
	 * @since 2.0.0
	 *
	 * @param string            $verb       Past-tense verb for the summary, e.g. 'Restored'.
	 * @param int               $done_count Attachments the command acted on.
	 * @param array<int,string> $problems   One line per ID that was skipped or failed.
	 * @param bool              $is_dry_run True when nothing was changed.
	 */
	private function finish( string $verb, int $done_count, array $problems, bool $is_dry_run ): void {
		$summary = sprintf( '%s %d attachment(s)%s.', $verb, $done_count, $is_dry_run ? ' (dry run)' : '' );

		foreach ( $problems as $problem ) {
			\WP_CLI::warning( $problem );
		}

		if ( empty( $problems ) ) {
			\WP_CLI::success( $summary );
		} else {
			\WP_CLI::error( sprintf( '%s %d problem(s), listed above.', $summary, count( $problems ) ) );
		}
	}

	/**
	 * Process explicit attachment IDs, reporting each result and listing IDs that aren't attachments.
	 *
	 * @since 0.5.0
	 *
	 * @param array<int, string> $ids        Positional args.
	 * @param bool               $is_dry_run Plan-only flag.
	 */
	private function process_ids( array $ids, bool $is_dry_run ): void {
		$processor = Plugin::instance()->get_attachment_processor();
		$totals    = array(
			'committed' => 0,
			'discarded' => 0,
			'skipped'   => 0,
			'errored'   => 0,
			'planned'   => 0,
		);
		$saved     = 0;
		$problems  = array();

		foreach ( $ids as $raw_id ) {
			$id = absint( $raw_id );

			if ( 'attachment' !== get_post_type( $id ) ) {
				$problems[] = sprintf( '%s: not an attachment.', $raw_id );
				continue;
			}

			$result           = $processor->process( $id, $is_dry_run );
			$action           = (string) $result['action'];
			$derivative_count = (int) ( $result['derivatives_renamed'] ?? 0 );
			$saved           += (int) ( $result['savings_bytes'] ?? 0 );

			if ( isset( $totals[ $action ] ) ) {
				++$totals[ $action ];
			}

			\WP_CLI::log(
				sprintf(
					'#%d %s -> %s (%s) saved=%d%s',
					$id,
					get_the_title( $id ),
					$action,
					(string) $result['reason'],
					(int) ( $result['savings_bytes'] ?? 0 ),
					$derivative_count > 0 ? sprintf( ' derivatives=+%d', $derivative_count ) : ''
				)
			);

			if ( ! empty( $result['error'] ) ) {
				\WP_CLI::log( sprintf( '    error: %s', (string) $result['error'] ) );
			}
		}

		foreach ( $problems as $problem ) {
			\WP_CLI::warning( $problem );
		}

		\WP_CLI::success(
			sprintf(
				'Processed %d ID(s): committed=%d discarded=%d skipped=%d errored=%d planned=%d bytes_saved=%d%s%s',
				array_sum( $totals ),
				$totals['committed'],
				$totals['discarded'],
				$totals['skipped'],
				$totals['errored'],
				$totals['planned'],
				$saved,
				empty( $problems ) ? '' : sprintf( ' not_attachments=%d', count( $problems ) ),
				$is_dry_run ? ' (dry-run)' : ''
			)
		);
	}

	/**
	 * Loop Bulk_Processor::run_batch until exhausted (or --limit reached).
	 *
	 * Cursor pagination matches the admin AJAX runner and the cron callback
	 * so resuming behaviour is identical across the three callers.
	 *
	 * @since 0.5.0
	 *
	 * @param array<string, string> $assoc_args Associative args.
	 * @param bool                  $is_dry_run Plan-only flag.
	 *
	 * @return void
	 */
	private function process_all( array $assoc_args, bool $is_dry_run ): void {
		$total_cap  = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 0;
		$batch_size = isset( $assoc_args['batch-size'] ) ? max( 1, (int) $assoc_args['batch-size'] ) : CRON_BATCH_SIZE;

		$bulk_processor = Plugin::instance()->get_bulk_processor();
		$cursor         = 0;
		$processed      = 0;
		$totals         = array(
			'examined' => 0,
			'changed'  => 0,
			'skipped'  => 0,
			'errored'  => 0,
		);
		$saved          = 0;

		\WP_CLI::log(
			sprintf(
				'Bulk-processing candidates (batch=%d, total cap=%s)%s',
				$batch_size,
				$total_cap > 0 ? (string) $total_cap : 'no limit',
				$is_dry_run ? ' [dry-run]' : ''
			)
		);

		while ( true ) {
			$this_batch = $batch_size;

			if ( $total_cap > 0 ) {
				$remaining  = $total_cap - $processed;
				$this_batch = min( $batch_size, $remaining );
			}

			if ( $this_batch <= 0 ) {
				break;
			}

			$result = $bulk_processor->run_batch( $cursor, $this_batch, $is_dry_run );

			$totals['examined'] += (int) $result['attachments_examined'];
			$totals['changed']  += (int) $result['attachments_changed'];
			$totals['skipped']  += (int) $result['attachments_skipped'];
			$totals['errored']  += (int) $result['attachments_errored'];
			$saved              += (int) $result['bytes_saved'];
			$processed          += (int) $result['attachments_examined'];

			foreach ( $result['log'] as $entry ) {
				\WP_CLI::log(
					sprintf(
						'  #%d %s -> %s (%s) saved=%d',
						(int) $entry['id'],
						(string) $entry['title'],
						(string) $entry['action'],
						(string) $entry['reason'],
						(int) ( $entry['savings_bytes'] ?? 0 )
					)
				);

				if ( ! empty( $entry['error'] ) ) {
					\WP_CLI::log( sprintf( '    error: %s', (string) $entry['error'] ) );
				}
			}

			if ( ! empty( $result['done'] ) || 0 === (int) $result['attachments_examined'] ) {
				break;
			}

			$cursor = (int) $result['last_cursor'];
		}

		\WP_CLI::success(
			sprintf(
				'Bulk done: examined=%d changed=%d skipped=%d errored=%d bytes_saved=%d%s',
				$totals['examined'],
				$totals['changed'],
				$totals['skipped'],
				$totals['errored'],
				$saved,
				$is_dry_run ? ' (dry-run)' : ''
			)
		);
	}

	/**
	 * Determine the dry-run flag for this invocation.
	 *
	 * Precedence: explicit `--dry-run` / `--no-dry-run` on the command
	 * line > site setting. WP-CLI's `[--dry-run]` synopsis with the
	 * accompanying `[--no-dry-run]` documents one flag — `--no-dry-run`
	 * sets `$assoc_args['dry-run'] = false`, not a separate key — so
	 * we read the value rather than just checking existence.
	 *
	 * @since 0.5.0
	 *
	 * @param array<string, mixed> $assoc_args Associative args.
	 *
	 * @return bool
	 */
	private function resolve_dry_run( array $assoc_args ): bool {
		$flag = \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', null );

		return is_null( $flag ) ? Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_DRY_RUN ) : (bool) $flag;
	}
}
