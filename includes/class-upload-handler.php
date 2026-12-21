<?php
/**
 * Upload_Handler class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Processes new uploads: lowers WordPress's big-image threshold to max_edge, and runs
 * Attachment_Processor once WordPress has generated the upload's metadata.
 *
 * @since 0.1.0
 */
class Upload_Handler {

	/**
	 * Lower WordPress's big-image threshold to max_edge when that is smaller.
	 *
	 * A threshold another plugin has turned off (false or 0) is left off, and WordPress's own applies
	 * in an excluded folder.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $threshold     Threshold in pixels, or false when scaling is off.
	 * @param mixed $image_size    Image width and height; unused.
	 * @param mixed $file          Image path; unused.
	 * @param mixed $attachment_id Attachment post ID.
	 *
	 * @return mixed
	 */
	public function filter_big_image_threshold( mixed $threshold, mixed $image_size = null, mixed $file = '', mixed $attachment_id = 0 ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Required by the filter's signature.
		$result      = $threshold;
		$is_excluded = is_numeric( $attachment_id ) && is_in_excluded_folder( (int) $attachment_id );

		if ( ! $is_excluded && is_numeric( $threshold ) && (int) $threshold > 0 ) {
			$max_edge = Plugin::instance()->get_settings()->get_int( OPTION_LIMITS_MAX_EDGE );
			$result   = min( (int) $threshold, $max_edge );
		}

		return $result;
	}

	/**
	 * Process a new upload once WordPress has generated its metadata; returns the new metadata on a commit.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $metadata      Generated attachment metadata.
	 * @param mixed $attachment_id Attachment post ID.
	 * @param mixed $context       'create' for a new upload, 'update' for a regeneration.
	 *
	 * @return mixed
	 */
	public function process_after_metadata( mixed $metadata, mixed $attachment_id = 0, mixed $context = '' ): mixed {
		$result = $metadata;

		if ( is_array( $metadata ) && is_numeric( $attachment_id ) && $this->should_process( (int) $attachment_id, $context ) ) {
			$process_result = Plugin::instance()->get_attachment_processor()->process( (int) $attachment_id, false, $metadata );
			$post_swap_meta = $process_result['output_meta'] ?? array();

			if ( 'committed' === $process_result['action'] && is_array( $post_swap_meta ) && ! empty( $post_swap_meta ) ) {
				$result = $post_swap_meta;
			}
		}

		return $result;
	}

	/**
	 * Check whether a new upload should be processed now.
	 *
	 * Only 'create' counts: 'update' is a regeneration, ours included, and processing it
	 * would loop. is_running() is true while Attachment_Processor regenerates sizes itself.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $attachment_id Attachment post ID.
	 * @param mixed $context       Filter context.
	 *
	 * @return bool
	 */
	private function should_process( int $attachment_id, mixed $context ): bool {
		$settings = Plugin::instance()->get_settings();

		return 'create' === $context
			&& $attachment_id > 0
			&& ! Plugin::instance()->get_attachment_processor()->is_running()
			&& ! $settings->get_bool( OPTION_BEHAVIOUR_DRY_RUN )
			&& ! is_in_excluded_folder( $attachment_id );
	}
}
