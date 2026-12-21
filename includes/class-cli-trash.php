<?php
/**
 * CLI_Trash class.
 *
 * @package Tidy_Resize_Images
 * @since 0.5.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * The `wp tidy-images trash` command: list and purge backups.
 *
 * @since 0.5.0
 */
class CLI_Trash {

	/**
	 * List attachments that currently have a trash backup record, most recently trashed first.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Max records to return.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--offset=<offset>]
	 * : Pagination offset.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--search=<text>]
	 * : Only list images whose title, filename or original filename contains this, or with this ID.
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
	 *     wp tidy-images trash list
	 *     wp tidy-images trash list --format=ids
	 *     wp tidy-images trash list --limit=200 --format=json
	 *     wp tidy-images trash list --search=banner
	 *
	 * @subcommand list
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args (unused).
	 * @param array<string, string> $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$limit  = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 50;
		$offset = isset( $assoc_args['offset'] ) ? max( 0, (int) $assoc_args['offset'] ) : 0;
		$search = isset( $assoc_args['search'] ) ? (string) $assoc_args['search'] : '';
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$trash_manager = Plugin::instance()->get_trash_manager();

		if ( 'count' === $format ) {
			\WP_CLI::log( (string) $trash_manager->count_trashed( $search ) );
		} elseif ( 'ids' === $format ) {
			\WP_CLI::log( implode( ' ', $trash_manager->list_trashed( $limit, $offset, $search ) ) );
		} else {
			$rows = array();

			foreach ( $trash_manager->list_trashed( $limit, $offset, $search ) as $id ) {
				$backup = $trash_manager->get_backup( $id );

				if ( is_null( $backup ) ) {
					continue;
				}

				$rows[] = array(
					'id'               => $id,
					'title'            => (string) get_the_title( $id ),
					'orig_basename'    => (string) ( $backup['orig_basename'] ?? '' ),
					'mime'             => (string) ( $backup['mime'] ?? '' ),
					'bytes'            => (int) ( $backup['bytes'] ?? 0 ),
					'trashed_at'       => format_stored_time( $backup['trashed_at'] ?? '', STORED_TIME_FORMAT_1X ),
					'filename_changed' => ! empty( $backup['filename_changed'] ) ? 'yes' : 'no',
				);
			}

			\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'title', 'orig_basename', 'mime', 'bytes', 'trashed_at', 'filename_changed' ) );
		}
	}

	/**
	 * Purge trash backups: delete the backed-up originals, so they can no longer be restored.
	 *
	 * `--all` also removes orphaned files from the trash directory and asks for confirmation
	 * unless `--yes` is given. Every ID is attempted, and any ID without a backup is listed.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs whose backups to purge.
	 *
	 * [--all]
	 * : Purge every backup and empty the trash directory.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt for --all.
	 *
	 * [--dry-run]
	 * : Report what would be purged without deleting anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images trash purge 1234 1235
	 *     wp tidy-images trash purge --all --dry-run
	 *     wp tidy-images trash purge --all --yes
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function purge( array $args, array $assoc_args ): void {
		$is_all        = ! empty( $assoc_args['all'] );
		$is_dry_run    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$trash_manager = Plugin::instance()->get_trash_manager();

		if ( $is_all && ! empty( $args ) ) {
			\WP_CLI::error( 'Pass either attachment IDs or --all, not both.' );
		} elseif ( $is_all && $is_dry_run ) {
			\WP_CLI::success( sprintf( 'Would purge %d backup record(s) and empty the trash directory (dry run).', $trash_manager->count_trashed() ) );
		} elseif ( $is_all ) {
			\WP_CLI::confirm( sprintf( 'Purge all %d backup record(s)? The originals cannot be restored afterwards.', $trash_manager->count_trashed() ), $assoc_args );
			$report = $trash_manager->empty_trash();

			if ( '' !== $report['error'] ) {
				\WP_CLI::error( sprintf( 'Nothing was purged. %s', $report['error'] ) );
			}

			\WP_CLI::success( sprintf( 'Purged %d backup record(s); trash directory %s.', (int) $report['records'], ! empty( $report['dir_removed'] ) ? 'removed' : 'was already clear' ) );
		} elseif ( ! empty( $args ) ) {
			$this->purge_ids( $args, $is_dry_run );
		} else {
			\WP_CLI::error( 'Provide one or more attachment IDs, or use --all.' );
		}
	}

	/**
	 * Purge the backups of the given attachments, listing every ID that has none.
	 *
	 * @since 2.0.0
	 *
	 * @param array<int, string> $ids        Positional args.
	 * @param bool               $is_dry_run Report without deleting anything.
	 */
	private function purge_ids( array $ids, bool $is_dry_run ): void {
		$trash_manager = Plugin::instance()->get_trash_manager();
		$purged_count  = 0;
		$problems      = array();

		foreach ( $ids as $raw_id ) {
			$id = absint( $raw_id );

			if ( is_null( $trash_manager->get_backup( $id ) ) ) {
				$problems[] = sprintf( '%s: no backup record.', $raw_id );
			} elseif ( ! $is_dry_run && ! $trash_manager->purge( $id ) ) {
				$problems[] = sprintf( '%s: not purged; the reason is in the PHP error log.', $raw_id );
			} else {
				\WP_CLI::log( sprintf( '%s #%d %s', $is_dry_run ? 'Would purge' : 'Purged', $id, get_the_title( $id ) ) );
				++$purged_count;
			}
		}

		foreach ( $problems as $problem ) {
			\WP_CLI::warning( $problem );
		}

		$summary = sprintf( '%s %d backup(s)%s.', $is_dry_run ? 'Would purge' : 'Purged', $purged_count, $is_dry_run ? ' (dry run)' : '' );

		if ( empty( $problems ) ) {
			\WP_CLI::success( $summary );
		} else {
			\WP_CLI::error( sprintf( '%s %d problem(s), listed above.', $summary, count( $problems ) ) );
		}
	}
}
