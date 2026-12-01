<?php
/**
 * Media Library list-mode hooks: custom column, row actions, AJAX handlers.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Media Library Hooks.
 *
 * Surfaces this plugin's per-attachment state inside the standard
 * `upload.php` list view: a "Tidy" column with up-to-four state icons,
 * plus three row actions (Protect/Unprotect, Optimize Now, Restore
 * Original). Grid mode is intentionally unsupported in v1 — see the M8
 * grid-mode note in the project tracker.
 *
 * State icons rendered in the column:
 *
 *   - lock     (protected)              from META_PROTECTED
 *   - yes-alt  (processed)              from META_PROCESSED_AT
 *   - backup   (original is in trash)   from META_BACKUP
 *   - warning  (conversion skipped)     from META_CONVERSION_SKIPPED
 *
 * Each icon carries a `title` attribute (tooltip on hover) and
 * `aria-label` for accessibility.
 *
 * Row actions surface only when applicable:
 *
 *   - Protect / Unprotect    — always on image attachments.
 *   - Optimize Now           — hidden on protected attachments (per the
 *                              M8a kickoff: protection is "hands off,
 *                              including manual"; operator must
 *                              Unprotect first).
 *   - Restore Original       — only when META_BACKUP exists.
 *
 * AJAX endpoints are nonce-checked against `tri_media_library` and
 * capability-gated to ADMIN_CAPABILITY. Each returns a fresh
 * `column_html` so the JS handler can update the row's Tidy cell
 * without a full page reload.
 *
 * @since 0.2.0
 */
class Media_Library_Hooks {

	/**
	 * Insert the Tidy column before the date column, or at the end when there is none.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $columns Column labels keyed by column key.
	 *
	 * @return mixed
	 */
	public function register_columns( mixed $columns ): mixed {
		$result = $columns;

		if ( is_array( $columns ) ) {
			$label  = __( 'Tidy', 'tidy-resize-images' );
			$result = array();

			foreach ( $columns as $key => $column_label ) {
				if ( 'date' === $key ) {
					$result[ MEDIA_COLUMN_KEY ] = $label;
				}

				$result[ $key ] = $column_label;
			}

			if ( ! array_key_exists( MEDIA_COLUMN_KEY, $result ) ) {
				$result[ MEDIA_COLUMN_KEY ] = $label;
			}
		}

		return $result;
	}

	/**
	 * Render the Tidy column cell for a row.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $column  Column key being rendered.
	 * @param mixed $post_id Attachment post ID.
	 */
	public function render_column( mixed $column, mixed $post_id ): void {
		if ( MEDIA_COLUMN_KEY === $column && is_numeric( $post_id ) ) {
			echo $this->column_html_for( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- column_html_for() returns escaped HTML.
		}
	}

	/**
	 * Build the Tidy column cell for an attachment; the AJAX handlers return it after a change.
	 *
	 * @since 0.2.0
	 *
	 * @param int $post_id Attachment post ID.
	 *
	 * @return string Escaped HTML.
	 */
	public function column_html_for( int $post_id ): string {
		$icons = $this->state_icons( $post_id );

		return '' === $icons ? '<span class="tri-tidy-empty" aria-hidden="true">—</span>' : $icons;
	}

	/**
	 * Build the icon block for a single attachment, or '' if no state is set.
	 *
	 * Order is fixed (protected → processed → backup → skipped) so the
	 * column reads consistently across rows.
	 *
	 * @since 0.2.0
	 *
	 * @param int $post_id Attachment post ID.
	 *
	 * @return string Pre-escaped HTML fragment, or empty string.
	 */
	private function state_icons( int $post_id ): string {
		$out = '';

		if ( is_attachment_protected( $post_id ) ) {
			$out .= $this->flag_icon(
				'lock',
				__( 'Protected — Tidy will never modify this file.', 'tidy-resize-images' )
			);
		}

		$processed_at = format_stored_time( get_post_meta( $post_id, META_PROCESSED_AT, true ) );

		if ( '' !== $processed_at ) {
			$out .= $this->flag_icon(
				'yes-alt',
				/* translators: %s: date and time, in the site's format */
				sprintf( __( 'Processed by Tidy on %s.', 'tidy-resize-images' ), $processed_at )
			);
		}

		if ( ! is_null( Plugin::instance()->get_trash_manager()->get_backup( $post_id ) ) ) {
			$out .= $this->flag_icon(
				'backup',
				__( 'Original is in the Tidy trash and can be restored.', 'tidy-resize-images' )
			);
		}

		$skip = Plugin::instance()->get_skip_memo()->get( $post_id );

		if ( ! is_null( $skip ) ) {
			$reason = (string) ( $skip['reason'] ?? '' );
			$target = (string) ( $skip['attempted_target'] ?? '' );

			if ( '' !== $target ) {
				$tooltip = sprintf(
					/* translators: 1: target MIME e.g. image/webp, 2: machine reason */
					__( 'Tidy tried to convert this to %1$s but the result was no smaller (%2$s). It will be skipped on future runs unless settings change.', 'tidy-resize-images' ),
					$target,
					$reason
				);
			} else {
				$tooltip = __( 'Tidy will skip this attachment on future runs (a previous attempt produced no benefit).', 'tidy-resize-images' );
			}

			$out .= $this->flag_icon( 'warning', $tooltip );
		}

		return $out;
	}

	/**
	 * Add Optimize Now, Protect or Unprotect, and Restore Original to image rows.
	 *
	 * Optimize Now is hidden on protected images; Restore Original shows only when there is a
	 * backup. The AJAX handlers check capability again before changing anything.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $actions Row action links keyed by slug.
	 * @param mixed $post    Attachment the row is for.
	 *
	 * @return mixed
	 */
	public function register_row_actions( mixed $actions, mixed $post = null ): mixed {
		if ( is_array( $actions ) && is_image_attachment( $post ) && current_user_can( ADMIN_CAPABILITY ) ) {
			$is_protected = is_attachment_protected( $post->ID );
			$has_backup   = ! is_null( Plugin::instance()->get_trash_manager()->get_backup( $post->ID ) );

			if ( ! $is_protected ) {
				$actions['tri_optimize'] = $this->row_action_link( $post->ID, 'optimize', __( 'Optimize Now', 'tidy-resize-images' ) );
			}

			$protect_label          = $is_protected ? __( 'Unprotect', 'tidy-resize-images' ) : __( 'Protect', 'tidy-resize-images' );
			$actions['tri_protect'] = $this->row_action_link( $post->ID, 'protect', $protect_label );

			if ( $has_backup ) {
				$actions['tri_restore'] = $this->row_action_link( $post->ID, 'restore', __( 'Restore Original', 'tidy-resize-images' ) );
			}
		}

		return $actions;
	}

	/**
	 * Add Protect and Unprotect to the Media Library bulk actions.
	 *
	 * Bulk Optimize lives on the Bulk page; see docs/developers/internals.md, "Bulk actions".
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $actions Bulk action labels keyed by slug.
	 *
	 * @return mixed
	 */
	public function register_bulk_actions( mixed $actions ): mixed {
		if ( is_array( $actions ) && current_user_can( ADMIN_CAPABILITY ) ) {
			$actions[ BULK_ACTION_PROTECT ]   = __( 'Tidy: Protect', 'tidy-resize-images' );
			$actions[ BULK_ACTION_UNPROTECT ] = __( 'Tidy: Unprotect', 'tidy-resize-images' );
		}

		return $actions;
	}

	/**
	 * Protect or unprotect the selected images, and add the count to the redirect for the notice.
	 *
	 * Non-images are skipped.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $sendback Redirect URL.
	 * @param mixed $action   Bulk action slug.
	 * @param mixed $ids      Selected post IDs.
	 *
	 * @return mixed Redirect URL.
	 */
	public function handle_bulk_actions( mixed $sendback, mixed $action = '', mixed $ids = array() ): mixed {
		$result        = $sendback;
		$is_ours       = BULK_ACTION_PROTECT === $action || BULK_ACTION_UNPROTECT === $action;
		$changed_count = 0;

		if ( $is_ours && is_string( $sendback ) && is_array( $ids ) && current_user_can( ADMIN_CAPABILITY ) ) {
			foreach ( $ids as $id ) {
				$post = is_numeric( $id ) ? get_post( (int) $id ) : null;

				if ( ! is_image_attachment( $post ) ) {
					continue;
				}

				if ( BULK_ACTION_PROTECT === $action ) {
					update_post_meta( $post->ID, META_PROTECTED, '1' );
				} else {
					delete_post_meta( $post->ID, META_PROTECTED );
				}

				++$changed_count;
			}

			$result = add_query_arg(
				array(
					QUERY_ARG_BULK_ACTION => $action,
					QUERY_ARG_BULK_COUNT  => $changed_count,
				),
				$sendback
			);
		}

		return $result;
	}

	/**
	 * Show the result of a Protect or Unprotect bulk action on the Media Library screen.
	 *
	 * @since 0.3.0
	 */
	public function render_bulk_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only flash from this plugin's own redirect.
		$action = isset( $_GET[ QUERY_ARG_BULK_ACTION ] ) ? sanitize_key( wp_unslash( $_GET[ QUERY_ARG_BULK_ACTION ] ) ) : '';
		$count  = isset( $_GET[ QUERY_ARG_BULK_COUNT ] ) ? absint( $_GET[ QUERY_ARG_BULK_COUNT ] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$message = '';

		if ( ! $screen instanceof \WP_Screen || 'upload' !== $screen->id ) {
			// Not the Media Library screen.
		} elseif ( BULK_ACTION_PROTECT === $action ) {
			/* translators: %d: number of attachments protected */
			$message = sprintf( _n( '%d attachment marked as protected by Tidy.', '%d attachments marked as protected by Tidy.', $count, 'tidy-resize-images' ), $count );
		} elseif ( BULK_ACTION_UNPROTECT === $action ) {
			/* translators: %d: number of attachments unprotected */
			$message = sprintf( _n( '%d attachment unprotected.', '%d attachments unprotected.', $count, 'tidy-resize-images' ), $count );
		} else {
			// No bulk action of this plugin's just ran.
		}

		if ( '' !== $message ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * Register the "Tidy" meta box on the attachment edit screen.
	 *
	 * Hook: `add_meta_boxes_attachment`. Renders a compact panel in the
	 * sidebar containing the protection toggle and a preview of the last
	 * five processing-log entries.
	 *
	 * @since 0.3.0
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		add_meta_box(
			'tri_attachment',
			__( 'Tidy Resize Images', 'tidy-resize-images' ),
			array( $this, 'render_meta_box' ),
			'attachment',
			'side',
			'default'
		);
	}

	/**
	 * Render the attachment-edit meta box.
	 *
	 * Two pieces:
	 *   - Protection toggle (checkbox; saved by `save_meta_box`).
	 *   - Up to five most-recent entries from `_tri_processing_log`,
	 *     formatted human-readably.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $post WP_Post for the attachment being edited.
	 */
	public function render_meta_box( mixed $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$is_protected = is_attachment_protected( $post->ID );

		wp_nonce_field( NONCE_ATTACHMENT_META . $post->ID, NONCE_ATTACHMENT_META_FIELD );

		printf(
			'<p><label><input type="checkbox" name="tri_protected" value="1"%1$s /> %2$s</label></p>',
			checked( $is_protected, true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() returns ' checked="checked"' or ''.
			esc_html__( 'Protected — Tidy will never modify this file.', 'tidy-resize-images' )
		);

		$log_raw = get_post_meta( $post->ID, META_PROCESSING_LOG, true );
		$log     = is_array( $log_raw ) ? $log_raw : array();

		printf(
			'<h4 style="margin-top:1em;">%s</h4>',
			esc_html__( 'Recent activity', 'tidy-resize-images' )
		);

		if ( empty( $log ) ) {
			printf(
				'<p class="tri-help" style="color:#666;">%s</p>',
				esc_html__( 'No Tidy activity yet for this attachment.', 'tidy-resize-images' )
			);
		} else {
			echo '<ul class="tri-processing-log" style="margin-top:0;font-size:12px;">';

			foreach ( $log as $entry ) {
				if ( is_array( $entry ) ) {
					echo $this->format_log_entry( $entry ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_log_entry() returns pre-escaped HTML.
				}
			}

			echo '</ul>';
		}
	}

	/**
	 * Add the Protect checkbox to the attachment details modal opened from the grid view.
	 *
	 * Meta boxes only show on the classic edit screen. A hidden marker field tells
	 * save_grid_mode_field() that this form included the checkbox, since an unticked box
	 * posts nothing.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $form_fields Fields keyed by slug.
	 * @param mixed $post        Attachment being edited.
	 *
	 * @return mixed
	 */
	public function add_grid_mode_field( mixed $form_fields, mixed $post = null ): mixed {
		if ( is_array( $form_fields ) && is_image_attachment( $post ) && current_user_can( ADMIN_CAPABILITY ) ) {
			$form_fields['tri_protected'] = array(
				'label' => __( 'Tidy: Protect', 'tidy-resize-images' ),
				'input' => 'html',
				'html'  => sprintf(
					'<input type="hidden" name="attachments[%1$d][tri_protected_present]" value="1" />'
					. '<label><input type="checkbox" name="attachments[%1$d][tri_protected]" id="attachments-%1$d-tri_protected" value="1"%2$s /> %3$s</label>',
					(int) $post->ID,
					checked( is_attachment_protected( $post->ID ), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() returns ' checked="checked"' or ''.
					esc_html__( 'Tidy will never modify this file.', 'tidy-resize-images' )
				),
				'helps' => __( 'Marks the attachment as do-not-touch. Bulk runs and the upload handler will skip it.', 'tidy-resize-images' ),
			);
		}

		return $form_fields;
	}

	/**
	 * Save the grid-view Protect checkbox; the post array passes through unchanged.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $post       Post array, with ID.
	 * @param mixed $attachment Submitted attachment fields.
	 *
	 * @return mixed
	 */
	public function save_grid_mode_field( mixed $post, mixed $attachment = array() ): mixed {
		$post_object = is_array( $post ) && isset( $post['ID'] ) && is_numeric( $post['ID'] ) ? get_post( (int) $post['ID'] ) : null;
		$is_ours     = is_array( $attachment ) && ! empty( $attachment['tri_protected_present'] );

		if ( $is_ours && is_image_attachment( $post_object ) && current_user_can( ADMIN_CAPABILITY ) ) {
			if ( ! empty( $attachment['tri_protected'] ) ) {
				update_post_meta( $post_object->ID, META_PROTECTED, '1' );
			} else {
				delete_post_meta( $post_object->ID, META_PROTECTED );
			}
		}

		return $post;
	}

	/**
	 * Save the attachment edit-screen meta-box fields.
	 *
	 * Hook: `edit_attachment`. Verifies our nonce + capability before
	 * mutating the protection meta. Other plugins' fields are unaffected
	 * by this handler.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $attachment_id Attachment post ID.
	 */
	public function save_meta_box( mixed $attachment_id ): void {
		$attachment_id = is_numeric( $attachment_id ) ? (int) $attachment_id : 0;

		if ( $attachment_id <= 0 ) {
			return;
		}

		if ( ! verify_page_nonce( NONCE_ATTACHMENT_META . $attachment_id, NONCE_ATTACHMENT_META_FIELD ) ) {
			return;
		}

		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			return;
		}

		$is_protected = ! empty( $_POST['tri_protected'] );

		if ( $is_protected ) {
			update_post_meta( $attachment_id, META_PROTECTED, '1' );
		} else {
			delete_post_meta( $attachment_id, META_PROTECTED );
		}
	}

	/**
	 * Format a single processing-log entry as an `<li>` for the meta box.
	 *
	 * Action labels are translated; reasons stay as machine strings to
	 * keep the surface compact (and because the operator-relevant
	 * machine reasons — `result_larger_than_source`, `excluded_mime`,
	 * `gif_animated` — read fine without translation).
	 *
	 * @since 0.3.0
	 *
	 * @param array<string, mixed> $entry Log entry.
	 *
	 * @return string Pre-escaped HTML fragment.
	 */
	private function format_log_entry( array $entry ): string {
		$logged_at = format_stored_time( $entry['at'] ?? '' );
		$action    = (string) ( $entry['action'] ?? '' );
		$reason    = (string) ( $entry['reason'] ?? '' );
		$source    = (string) ( $entry['source_mime'] ?? '' );
		$target    = (string) ( $entry['target_mime'] ?? '' );
		$bytes     = (int) ( $entry['savings_bytes'] ?? 0 );
		$percent   = (float) ( $entry['savings_percent'] ?? 0 );

		$action_label = $action;

		switch ( $action ) {
			case 'committed':
				$action_label = __( 'Optimised', 'tidy-resize-images' );
				break;
			case 'discarded':
				$action_label = __( 'Discarded', 'tidy-resize-images' );
				break;
			case 'skipped':
				$action_label = __( 'Skipped', 'tidy-resize-images' );
				break;
			case 'errored':
				$action_label = __( 'Error', 'tidy-resize-images' );
				break;
			case 'planned':
				$action_label = __( 'Planned (dry-run)', 'tidy-resize-images' );
				break;
			default:
				// An unknown action shows as stored.
				break;
		}

		$detail_parts = array();

		if ( '' !== $source && '' !== $target && $source !== $target ) {
			$detail_parts[] = sprintf( '%s → %s', $source, $target );
		} elseif ( '' !== $target ) {
			$detail_parts[] = $target;
		} else {
			// No format information to show.
		}

		if ( $bytes > 0 ) {
			$detail_parts[] = sprintf(
				/* translators: 1: human-readable bytes saved, 2: percentage */
				__( 'saved %1$s (%2$s%%)', 'tidy-resize-images' ),
				size_format( $bytes ),
				number_format( $percent, 1 )
			);
		} elseif ( '' !== $reason && 'committed' !== $reason ) {
			$detail_parts[] = $reason;
		} else {
			// Nothing saved and no reason worth showing.
		}

		$detail = ! empty( $detail_parts ) ? implode( ', ', $detail_parts ) : '';

		return sprintf(
			'<li style="margin-bottom:0.6em;border-left:3px solid %1$s;padding-left:6px;">'
			. '<strong>%2$s</strong>'
			. '<br /><span style="color:#555;">%3$s</span>'
			. ( '' !== $detail ? '<br /><span style="color:#666;font-style:italic;">%4$s</span>' : '%4$s' )
			. '</li>',
			esc_attr( $this->log_entry_colour( $action ) ),
			esc_html( $action_label ),
			esc_html( $logged_at ),
			esc_html( $detail )
		);
	}

	/**
	 * Pick a left-border colour for a log entry based on its action.
	 *
	 * @since 0.3.0
	 *
	 * @param string $action Log entry action.
	 *
	 * @return string CSS colour value.
	 */
	private function log_entry_colour( string $action ): string {
		$colour = '#999';

		switch ( $action ) {
			case 'committed':
				$colour = '#46b450';
				break;
			case 'discarded':
				$colour = '#dba617';
				break;
			case 'errored':
				$colour = '#d63638';
				break;
			case 'planned':
				$colour = '#2271b1';
				break;
			default:
				// Skipped and unknown actions stay grey.
				break;
		}

		return $colour;
	}

	/**
	 * AJAX: toggle the `_tri_protected` meta on an attachment.
	 *
	 * Returns the new state plus the freshly-rendered Tidy column HTML so
	 * the JS handler can swap both the row-action label and the column
	 * cell without a full page refresh.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function ajax_set_protected(): void {
		$post_id          = $this->verify_ajax_request();
		$is_now_protected = ! is_attachment_protected( $post_id );

		if ( $is_now_protected ) {
			update_post_meta( $post_id, META_PROTECTED, '1' );
		} else {
			delete_post_meta( $post_id, META_PROTECTED );
		}

		wp_send_json_success(
			array(
				'protected'   => $is_now_protected,
				'label'       => $is_now_protected
					? __( 'Unprotect', 'tidy-resize-images' )
					: __( 'Protect', 'tidy-resize-images' ),
				'column_html' => $this->column_html_for( $post_id ),
			)
		);
	}

	/**
	 * AJAX: run Attachment_Processor against a single attachment.
	 *
	 * Always live (per the M8a kickoff Q5: a single deliberate click on
	 * "Optimize Now" ignores the global dry-run setting). The protected
	 * check is duplicated here as defense in depth — the row-actions
	 * filter hides the link, but a determined caller could still POST
	 * the AJAX action.
	 *
	 * @since 0.3.0
	 *
	 * @return void
	 */
	public function ajax_optimize_now(): void {
		$post_id = $this->verify_ajax_request();

		if ( is_attachment_protected( $post_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'This attachment is protected. Unprotect it first to optimise.', 'tidy-resize-images' ),
				),
				409
			);
		}

		$processor = Plugin::instance()->get_attachment_processor();
		$result    = $processor->process( $post_id, false );

		wp_send_json_success(
			array(
				'attachment_action' => (string) $result['action'],
				'reason'            => (string) $result['reason'],
				'savings_bytes'     => (int) $result['savings_bytes'],
				'savings_percent'   => (float) $result['savings_percent'],
				'column_html'       => $this->column_html_for( $post_id ),
			)
		);
	}

	/**
	 * AJAX: restore an attachment's original from the trash.
	 *
	 * Delegates to `Trash_Manager::restore()` which (since v0.3.0) also
	 * clears `_tri_processed_at` and `_tri_conversion_skipped` so the
	 * restored attachment is eligible for subsequent bulk runs.
	 *
	 * @since 0.3.0
	 *
	 * @return void
	 */
	public function ajax_restore_original(): void {
		$post_id = $this->verify_ajax_request();

		if ( is_null( Plugin::instance()->get_trash_manager()->get_backup( $post_id ) ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No backup is available for this attachment.', 'tidy-resize-images' ),
				),
				409
			);
		}

		if ( ! Plugin::instance()->get_trash_manager()->restore( $post_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Restore failed. The original file may be missing from the trash directory.', 'tidy-resize-images' ),
				),
				500
			);
		}

		wp_send_json_success(
			array(
				'column_html' => $this->column_html_for( $post_id ),
			)
		);
	}

	/**
	 * Enqueue the Media Library script and styles on upload.php only.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( mixed $hook_suffix ): void {
		if ( 'upload.php' === $hook_suffix ) {
			wp_enqueue_style( 'tri-media-library', get_asset_url( 'assets/admin/tri-media-library.css' ), array( 'dashicons' ), TRI_PLUGIN_VERSION );
			wp_enqueue_script( 'tri-media-library', get_asset_url( 'assets/admin/tri-media-library.js' ), array(), TRI_PLUGIN_VERSION, true );

			wp_localize_script(
				'tri-media-library',
				'triMediaLibrary',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( NONCE_MEDIA_LIBRARY ),
					'i18n'    => array(
						'failed'      => __( 'Tidy could not complete that action. Please refresh the page and try again.', 'tidy-resize-images' ),
						'optimizeNow' => __( 'Optimize Now', 'tidy-resize-images' ),
					),
				)
			);
		}
	}


	/**
	 * Verify nonce + capability + post ID for a row-action AJAX request.
	 *
	 * On any validation failure, sends a JSON error response and dies via
	 * `wp_send_json_error()`. On success returns the validated post ID.
	 *
	 * @since 0.3.0
	 *
	 * @return int
	 */
	private function verify_ajax_request(): int {
		check_ajax_referer( NONCE_MEDIA_LIBRARY, 'nonce' );

		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'tidy-resize-images' ) ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;

		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Missing attachment ID.', 'tidy-resize-images' ) ), 400 );
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Attachment not found.', 'tidy-resize-images' ) ), 404 );
		}

		return $post_id;
	}

	/**
	 * Build a row-action `<a>` element for the given action type.
	 *
	 * Class is generic (`tri-row-action`) so the JS click delegate matches
	 * all three; `data-tri-action` carries the action type which the JS
	 * maps to a wp_ajax action name.
	 *
	 * @since 0.3.0
	 *
	 * @param int    $post_id     Attachment post ID.
	 * @param string $action_type One of: 'protect', 'optimize', 'restore'.
	 * @param string $label       Translated link text.
	 *
	 * @return string Pre-escaped HTML.
	 */
	private function row_action_link( int $post_id, string $action_type, string $label ): string {
		return sprintf(
			'<a href="#" class="tri-row-action" data-tri-action="%1$s" data-attachment-id="%2$d">%3$s</a>',
			esc_attr( $action_type ),
			$post_id,
			esc_html( $label )
		);
	}

	/**
	 * Render a single dashicon as a tooltipped flag inside the Tidy column.
	 *
	 * Wrapped in a span so the column can flow icons inline. CSS styling
	 * is intentionally minimal — relies on WordPress's built-in
	 * `.dashicons` rules so we don't have to enqueue anything just for
	 * this column to render.
	 *
	 * @since 0.2.0
	 *
	 * @param string $dashicon Dashicon name (e.g. 'lock', 'yes-alt').
	 * @param string $tooltip  Translated tooltip text.
	 *
	 * @return string Pre-escaped HTML fragment.
	 */
	private function flag_icon( string $dashicon, string $tooltip ): string {
		return sprintf(
			'<span class="tri-tidy-flag dashicons dashicons-%1$s" title="%2$s" aria-label="%2$s"></span>',
			esc_attr( $dashicon ),
			esc_attr( $tooltip )
		);
	}
}
