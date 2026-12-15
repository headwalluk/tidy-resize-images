<?php
/**
 * Bulk processor: scan and process the existing Media Library in batches.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Finds unprocessed, unprotected image attachments and runs them through Attachment_Processor
 * in ID-ordered batches, for the Bulk page, the daily cron and `wp tidy-images process`.
 *
 * @since 0.1.0
 */
class Bulk_Processor {

	/**
	 * Count the attachments a bulk run would process.
	 *
	 * @since 0.1.0
	 * @return int
	 */
	public function count_candidates(): int {
		global $wpdb;

		$where = $this->get_candidate_where( 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk scan over posts and meta; $where is built by $wpdb->prepare() in get_candidate_where().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where}" );
	}

	/**
	 * Find the IDs of attachments a bulk run would process, after $cursor, in ID order.
	 *
	 * @since 0.1.0
	 * @param int $cursor Largest ID already processed.
	 * @param int $limit  Most IDs to return.
	 * @return array<int,int>
	 */
	public function find_candidates( int $cursor, int $limit ): array {
		global $wpdb;

		$where = $this->get_candidate_where( $cursor );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk scan over posts and meta; $where is built by $wpdb->prepare() in get_candidate_where().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.ID ASC LIMIT %d", $limit ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Process up to `$limit` attachments with `ID > $cursor`.
	 *
	 * Returns a Result with totals, the cursor for the next batch, and a
	 * per-attachment log.
	 *
	 * Result shape:
	 *   array(
	 *     'attachments_examined' => int,
	 *     'attachments_changed'  => int,
	 *     'attachments_skipped'  => int,
	 *     'attachments_errored'  => int,
	 *     'bytes_saved'          => int,
	 *     'last_cursor'          => int,
	 *     'done'                 => bool,
	 *     'log'                  => array<array{
	 *                                  id: int, title: string, action: string,
	 *                                  reason: string, savings_bytes: int,
	 *                                  savings_percent?: float, target_mime?: string,
	 *                                  quality?: int, error?: string,
	 *                                }>,
	 *   )
	 *
	 * @since 0.1.0
	 *
	 * @param int  $cursor  Largest ID already processed; this batch starts at ID > $cursor.
	 * @param int  $limit   Max attachments to process this call.
	 * @param bool $is_dry_run When true, plan without mutating.
	 *
	 * @return array<string, mixed>
	 */
	public function run_batch( int $cursor, int $limit, bool $is_dry_run ): array {
		$result    = $this->empty_result();
		$ids       = $this->find_candidates( $cursor, $limit );
		$processor = Plugin::instance()->get_attachment_processor();

		$is_busy = false;

		foreach ( $ids as $id ) {
			$process_result  = $processor->process( $id, $is_dry_run );
			$log_entry       = $this->log_entry_from_result( $id, $process_result );
			$result['log'][] = $log_entry;

			switch ( $log_entry['action'] ) {
				case 'committed':
					++$result['attachments_changed'];
					$result['bytes_saved'] += (int) ( $log_entry['savings_bytes'] ?? 0 );
					break;
				case 'errored':
					++$result['attachments_errored'];
					break;
				case 'skipped':
				case 'discarded':
				case 'planned':
				default:
					++$result['attachments_skipped'];
					break;
			}

			// Each image would wait for the same lock, so end the run. The cursor stays before this
			// image, and it is still a candidate.
			if ( 'busy' === $log_entry['reason'] ) {
				$is_busy = true;
				break;
			}

			$result['last_cursor'] = $id;
		}

		$result['attachments_examined'] = count( $result['log'] );
		$result['done']                 = $is_busy || count( $ids ) < $limit;

		return $result;
	}

	/**
	 * Build the prepared WHERE clause for candidates: unprotected, unprocessed images after $cursor.
	 *
	 * @since 2.0.0
	 * @param int $cursor Largest ID already processed; 0 for all.
	 * @return string
	 */
	private function get_candidate_where( int $cursor ): string {
		global $wpdb;

		$unprotected_placeholders = implode( ', ', array_fill( 0, count( UNPROTECTED_META_VALUES ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $unprotected_placeholders is a list of %s placeholders, filled from the array of replacements.
		$where = $wpdb->prepare(
			"p.post_type = 'attachment'
			AND p.post_status = 'inherit'
			AND p.post_mime_type LIKE %s
			AND p.ID > %d
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} protected_meta
				WHERE protected_meta.post_id = p.ID
				AND protected_meta.meta_key = %s
				AND LOWER( TRIM( protected_meta.meta_value ) ) NOT IN ( {$unprotected_placeholders} )
			)
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} processed_meta
				WHERE processed_meta.post_id = p.ID
				AND processed_meta.meta_key = %s
			)",
			array_merge(
				array( $wpdb->esc_like( 'image/' ) . '%', $cursor, META_PROTECTED ),
				UNPROTECTED_META_VALUES,
				array( META_PROCESSED_AT )
			)
		);
		// phpcs:enable

		return $where;
	}

	/**
	 * Map an Attachment_Processor Result to the row shape the Bulk page's script reads.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $id     Attachment post ID.
	 * @param array<string, mixed> $result Result from Attachment_Processor::process().
	 *
	 * @return array<string, mixed>
	 */
	private function log_entry_from_result( int $id, array $result ): array {
		$title = (string) get_the_title( $id );

		if ( '' === $title ) {
			/* translators: %d: attachment ID */
			$title = sprintf( __( 'Attachment %d', 'tidy-resize-images' ), $id );
		}

		return array(
			'id'                  => $id,
			'title'               => $title,
			'action'              => (string) $result['action'],
			'reason'              => (string) $result['reason'],
			'savings_bytes'       => (int) ( $result['savings_bytes'] ?? 0 ),
			'savings_percent'     => (float) ( $result['savings_percent'] ?? 0.0 ),
			'target_mime'         => (string) ( $result['target_mime'] ?? '' ),
			'quality'             => (int) ( $result['quality'] ?? 0 ),
			'derivatives_renamed' => (int) ( $result['derivatives_renamed'] ?? 0 ),
			'error'               => (string) ( $result['error'] ?? '' ),
		);
	}

	/**
	 * Build an empty Result with default zeros.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	private function empty_result(): array {
		return array(
			'attachments_examined' => 0,
			'attachments_changed'  => 0,
			'attachments_skipped'  => 0,
			'attachments_errored'  => 0,
			'bytes_saved'          => 0,
			'last_cursor'          => 0,
			'done'                 => false,
			'log'                  => array(),
		);
	}
}
