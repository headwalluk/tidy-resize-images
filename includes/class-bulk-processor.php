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
	 * Count the unprocessed, unprotected images a bulk run leaves out, by reason.
	 *
	 * An image with more than one reason is counted under the first, so the counts add up.
	 *
	 * @since 2.4.0
	 * @return array<string,int> Every REASON_* constant, with its count.
	 */
	public function count_left_out(): array {
		global $wpdb;

		$counts = array();

		foreach ( array_keys( $this->get_left_out_conditions() ) as $reason ) {
			$where = $this->get_left_out_where( $reason );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk scan over posts and meta; $where is prepared.
			$counts[ $reason ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where}" );
		}

		return $counts;
	}

	/**
	 * Find the IDs of images a bulk run leaves out for one reason, in ID order.
	 *
	 * @since 2.4.0
	 * @param string $reason One of the REASON_* constants.
	 * @param int    $limit  Most IDs to return.
	 * @return array<int,int>
	 */
	public function find_left_out( string $reason, int $limit ): array {
		global $wpdb;

		$where = $this->get_left_out_where( $reason );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk scan over posts and meta; $where is prepared.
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
	 * Build the prepared WHERE clause for candidates: pending images after $cursor that nothing leaves out.
	 *
	 * @since 2.0.0
	 * @param int $cursor Largest ID already processed; 0 for all.
	 * @return string
	 */
	private function get_candidate_where( int $cursor ): string {
		return $this->get_pending_where( $cursor ) . $this->negate( $this->get_left_out_conditions() );
	}

	/**
	 * Build the prepared WHERE clause for the images left out for one reason, and none listed before it.
	 *
	 * @since 2.4.0
	 * @param string $reason One of the REASON_* constants.
	 * @return string
	 */
	private function get_left_out_where( string $reason ): string {
		$conditions = $this->get_left_out_conditions();
		$position   = (int) array_search( $reason, array_keys( $conditions ), true );

		return $this->get_pending_where( 0 ) . $this->negate( array_slice( $conditions, 0, $position, true ) ) . " AND {$conditions[ $reason ]}";
	}

	/**
	 * Join conditions as SQL that rules each of them out.
	 *
	 * @since 2.4.0
	 * @param array<string,string> $conditions Prepared conditions.
	 * @return string
	 */
	private function negate( array $conditions ): string {
		return implode( '', array_map( static fn( string $condition ): string => " AND NOT {$condition}", $conditions ) );
	}

	/**
	 * Build a prepared condition for each reason a pending image is left out.
	 *
	 * The skip memo's hash is matched inside its serialized record, so a changed setting re-admits the image.
	 *
	 * @since 2.4.0
	 * @return array<string,string> Keyed by REASON_* constant.
	 */
	private function get_left_out_conditions(): array {
		global $wpdb;

		$settings      = Plugin::instance()->get_settings();
		$rules         = $settings->get_processing_rules();
		$mimes         = $rules['excluded_mimes'];
		$path_patterns = array_map( static fn( string $folder ): string => $wpdb->esc_like( $folder ) . '/%', $settings->get_array( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS ) );
		$meta_exists   = "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} reason_meta WHERE reason_meta.post_id = p.ID AND reason_meta.meta_key = %s AND ";

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- The joined parts are fixed SQL and lists of %s placeholders, filled from the replacements.
		$mime_condition   = empty( $mimes ) ? '( 1 = 0 )' : $wpdb->prepare( 'p.post_mime_type IN ( ' . implode( ', ', array_fill( 0, count( $mimes ), '%s' ) ) . ' )', $mimes );
		$folder_condition = empty( $path_patterns ) ? '( 1 = 0 )' : $wpdb->prepare(
			$meta_exists . '( ' . implode( ' OR ', array_fill( 0, count( $path_patterns ), 'reason_meta.meta_value LIKE %s' ) ) . ' ) )',
			array_merge( array( '_wp_attached_file' ), $path_patterns )
		);

		return array(
			REASON_EXCLUDED_MIME     => "( {$mime_condition} )",
			REASON_EXCLUDED_FOLDER   => $folder_condition,
			REASON_SKIP_MEMO         => $wpdb->prepare(
				$meta_exists . 'reason_meta.meta_value LIKE %s )',
				META_CONVERSION_SKIPPED,
				'%' . $wpdb->esc_like( '"settings_hash";s:40:"' . get_rules_hash( $rules ) . '"' ) . '%'
			),
			REASON_SOURCE_UNREADABLE => $wpdb->prepare(
				$meta_exists . 'CAST( reason_meta.meta_value AS UNSIGNED ) > %d )',
				META_FAILED_AT,
				time() - FAILED_RETRY_DAYS * DAY_IN_SECONDS
			),
		);
		// phpcs:enable
	}

	/**
	 * Build the prepared WHERE clause for pending images: unprotected and unprocessed, after $cursor.
	 *
	 * @since 2.4.0
	 * @param int $cursor Largest ID already processed; 0 for all.
	 * @return string
	 */
	private function get_pending_where( int $cursor ): string {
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
