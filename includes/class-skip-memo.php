<?php
/**
 * Skip_Memo class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Remembers images whose conversion came out larger, so later runs skip them.
 *
 * A memo holds the rules hash it was made under and is ignored once the hash changes. See
 * docs/developers/internals.md, "Skip memo".
 *
 * @since 0.1.0
 */
class Skip_Memo {

	/**
	 * Get the memo for an attachment, or null if none.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, META_CONVERSION_SKIPPED, true );

		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * Whether we should skip processing this attachment under the current
	 * settings hash.
	 *
	 * Returns true only when a memo exists AND its recorded settings hash
	 * matches the current one — any settings change invalidates and we
	 * re-attempt.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $current_hash  Settings hash for the current ruleset.
	 *
	 * @return bool
	 */
	public function should_skip( int $attachment_id, string $current_hash ): bool {
		$memo = $this->get( $attachment_id );

		return ! is_null( $memo )
			&& isset( $memo['settings_hash'] )
			&& $memo['settings_hash'] === $current_hash;
	}

	/**
	 * Record a skip after a `result_larger_than_source` discard.
	 *
	 * Overwrites any existing memo (which is correct — newer attempt
	 * with newer settings supersedes the old marker).
	 *
	 * @since 0.1.0
	 *
	 * @param int    $attachment_id    Attachment post ID.
	 * @param string $attempted_target MIME we tried to convert to (e.g. 'image/webp').
	 * @param string $current_hash     Settings hash for the ruleset that was in effect.
	 *
	 * @return void
	 */
	public function record( int $attachment_id, string $attempted_target, string $current_hash ): void {
		update_post_meta(
			$attachment_id,
			META_CONVERSION_SKIPPED,
			array(
				'reason'           => 'result_larger_than_source',
				'attempted_target' => $attempted_target,
				'attempted_at'     => time(),
				'settings_hash'    => $current_hash,
			)
		);
	}

	/**
	 * Clear any recorded memo for an attachment.
	 *
	 * Settings-change invalidation is automatic via hash comparison, so
	 * this is rarely needed. Useful for explicit "reset and re-process"
	 * operator actions.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 *
	 * @return void
	 */
	public function clear( int $attachment_id ): void {
		delete_post_meta( $attachment_id, META_CONVERSION_SKIPPED );
	}
}
