<?php
/**
 * Admin_Hooks class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * The admin pages (Settings, Bulk, Trash), their notices and assets, the Trash page's
 * admin-post actions, and the Bulk and Trash AJAX handlers.
 *
 * @since 0.1.0
 */
class Admin_Hooks {

	/**
	 * Submenu slug for the Trash admin page.
	 */
	private const TRASH_MENU_SLUG = ADMIN_MENU_SLUG . '-trash';

	/**
	 * Submenu slug for the Bulk admin page.
	 */
	private const BULK_MENU_SLUG = ADMIN_MENU_SLUG . '-bulk';

	/**
	 * Hook suffixes of the plugin's pages, as register_menu() got them from WordPress.
	 *
	 * WordPress builds them from the parent's menu title, not its slug, so they can't be assumed.
	 *
	 * @var array<string, string> Keys: 'settings' | 'bulk' | 'trash'.
	 */
	private array $hook_suffixes = array(
		'settings' => '',
		'bulk'     => '',
		'trash'    => '',
	);

	/**
	 * Register the top-level admin menu entry.
	 *
	 * Hooked to admin_menu by Plugin::run().
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_menu_page(
			PLUGIN_NAME,
			PLUGIN_MENU_NAME,
			ADMIN_CAPABILITY,
			ADMIN_MENU_SLUG,
			array( $this, 'render_settings_page' ),
			$this->get_menu_icon(),
			80
		);

		// First submenu reuses the parent slug to override WordPress's
		// auto-created duplicate entry — gives us a meaningful "Settings"
		// label instead of repeating the parent's "Tidy Images".
		$this->hook_suffixes['settings'] = (string) add_submenu_page(
			ADMIN_MENU_SLUG,
			/* translators: %s: the plugin's name, Tidy Resize Images */
			sprintf( __( '%s — Settings', 'tidy-resize-images' ), PLUGIN_NAME ),
			__( 'Settings', 'tidy-resize-images' ),
			ADMIN_CAPABILITY,
			ADMIN_MENU_SLUG,
			array( $this, 'render_settings_page' )
		);

		$this->hook_suffixes['bulk'] = (string) add_submenu_page(
			ADMIN_MENU_SLUG,
			/* translators: %s: the plugin's menu name, Tidy Images */
			sprintf( __( '%s — Bulk', 'tidy-resize-images' ), PLUGIN_MENU_NAME ),
			_x( 'Bulk', 'admin menu label; page for processing many images at once', 'tidy-resize-images' ),
			ADMIN_CAPABILITY,
			self::BULK_MENU_SLUG,
			array( $this, 'render_bulk_page' )
		);

		$this->hook_suffixes['trash'] = (string) add_submenu_page(
			ADMIN_MENU_SLUG,
			/* translators: %s: the plugin's menu name, Tidy Images */
			sprintf( __( '%s — Trash', 'tidy-resize-images' ), PLUGIN_MENU_NAME ),
			_x( 'Trash', 'noun; admin menu label for the store of backed-up original images', 'tidy-resize-images' ),
			ADMIN_CAPABILITY,
			self::TRASH_MENU_SLUG,
			array( $this, 'render_trash_page' )
		);
	}

	/**
	 * Get the menu icon as a data URI, which WordPress recolours to match the admin colour scheme.
	 *
	 * @since 2.3.0
	 * @return string A Dashicon name when the file can't be read.
	 */
	private function get_menu_icon(): string {
		$icon_path = TRI_PLUGIN_DIR . 'assets/menu-icon.svg';
		$svg       = is_readable( $icon_path ) ? (string) file_get_contents( $icon_path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress recolours only base64 SVG icons.
		return '' === $svg ? 'dashicons-format-image' : 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Render the settings page by including its template.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function render_settings_page(): void {
		require TRI_PLUGIN_DIR . 'admin-templates/settings-page.php';
	}

	/**
	 * Render the Trash page by including its template.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function render_trash_page(): void {
		require TRI_PLUGIN_DIR . 'admin-templates/trash-page.php';
	}

	/**
	 * Render the Bulk page by including its template.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function render_bulk_page(): void {
		require TRI_PLUGIN_DIR . 'admin-templates/bulk-page.php';
	}

	/**
	 * Restore an original from its Trash page link, then go back to the page with a notice.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function handle_trash_restore(): void {
		$attachment_id = $this->verify_trash_action_request();
		$is_restored   = Plugin::instance()->get_trash_manager()->restore( $attachment_id );

		$this->redirect_to_trash_page( $is_restored ? 'restored' : 'restore_failed' );
	}

	/**
	 * Restore an original and protect it, so later runs leave it alone.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function handle_trash_restore_protect(): void {
		$attachment_id = $this->verify_trash_action_request();
		$is_restored   = Plugin::instance()->get_trash_manager()->restore( $attachment_id );

		if ( $is_restored ) {
			update_post_meta( $attachment_id, META_PROTECTED, '1' );
		}

		$this->redirect_to_trash_page( $is_restored ? 'restored_protected' : 'restore_failed' );
	}

	/**
	 * Handle the `tri_trash_purge` admin-post action.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function handle_trash_purge(): void {
		$attachment_id = $this->verify_trash_action_request();
		$is_purged     = Plugin::instance()->get_trash_manager()->purge( $attachment_id );

		$this->redirect_to_trash_page( $is_purged ? 'purged' : 'purge_failed' );
	}

	/**
	 * AJAX: return the candidate count for a bulk run.
	 *
	 * Used by the bulk admin page to show the upfront total.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function ajax_bulk_count(): void {
		check_ajax_referer( NONCE_BULK, 'nonce' );

		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'tidy-resize-images' ) ), 403 );
		}

		$bulk_processor = Plugin::instance()->get_bulk_processor();

		wp_send_json_success( array( 'count' => $bulk_processor->count_candidates() ) );
	}

	/**
	 * AJAX: process one batch and return the Result; the page calls it until `done` is true.
	 *
	 * Reads `cursor` (largest ID already processed), `limit` and `dry_run` from POST.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function ajax_bulk_step(): void {
		check_ajax_referer( NONCE_BULK, 'nonce' );

		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'tidy-resize-images' ) ), 403 );
		}

		$cursor  = isset( $_POST['cursor'] ) ? absint( wp_unslash( $_POST['cursor'] ) ) : 0;
		$limit   = isset( $_POST['limit'] ) ? max( 1, min( BULK_STEP_SIZE_MAX, absint( wp_unslash( $_POST['limit'] ) ) ) ) : BULK_STEP_SIZE;
		$dry_run = ! empty( $_POST['dry_run'] );

		$bulk_processor = Plugin::instance()->get_bulk_processor();
		$result         = $bulk_processor->run_batch( $cursor, $limit, $dry_run );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: restore one batch of originals and return how many succeeded and failed.
	 *
	 * Reads `ids[]` from POST, and `protect` (1 to protect each restored image).
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function ajax_trash_bulk_restore(): void {
		check_ajax_referer( NONCE_TRASH_BULK, 'nonce' );

		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'tidy-resize-images' ) ), 403 );
		}

		$raw_ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		$protect = isset( $_POST['protect'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['protect'] ) );

		$ids = array_slice(
			array_values( array_unique( array_filter( $raw_ids ) ) ),
			0,
			TRASH_RESTORE_BATCH_MAX
		);

		$restored = 0;
		$failed   = 0;

		foreach ( $ids as $attachment_id ) {
			if ( Plugin::instance()->get_trash_manager()->restore( $attachment_id ) ) {
				if ( $protect ) {
					update_post_meta( $attachment_id, META_PROTECTED, '1' );
				}

				++$restored;
			} else {
				++$failed;
			}
		}

		wp_send_json_success(
			array(
				'restored' => $restored,
				'failed'   => $failed,
			)
		);
	}

	/**
	 * Validate a Trash-page action request and return the attachment ID.
	 *
	 * Aborts with `wp_die()` on any failure (missing capability, missing
	 * attachment ID, bad nonce). On success returns the verified
	 * attachment ID.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	private function verify_trash_action_request(): int {
		if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'tidy-resize-images' ), 403 );
		}

		$attachment_id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce action includes this ID, so it is read first; verified below.

		if ( 0 === $attachment_id ) {
			wp_die( esc_html__( 'Missing attachment ID.', 'tidy-resize-images' ), 400 );
		}

		if ( ! verify_admin_action_nonce( NONCE_TRASH_ACTION . $attachment_id ) ) {
			wp_die( esc_html__( 'Security check failed. Refresh the Trash page and try again.', 'tidy-resize-images' ), 403 );
		}

		return $attachment_id;
	}

	/**
	 * Redirect back to the Trash admin page with a notice query param.
	 *
	 * @since 0.1.0
	 *
	 * @param string $notice Notice slug consumed by the Trash template
	 *                       (e.g. 'restored', 'purged').
	 *
	 * @return void
	 */
	private function redirect_to_trash_page( string $notice ): void {
		// Go back to the same search, order and page the action was fired from.
		$query_args = array_merge( get_trash_view_args(), array( 'tri_notice' => $notice ) );

		wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query_args ) ), admin_url( 'admin.php?page=' . self::TRASH_MENU_SLUG ) ) );
		exit();
	}

	/**
	 * Enqueue the admin CSS and JS on the plugin's own pages only.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( mixed $hook_suffix ): void {
		$is_plugin_page = is_string( $hook_suffix ) && '' !== $hook_suffix && in_array( $hook_suffix, $this->hook_suffixes, true );

		if ( $is_plugin_page ) {
			wp_enqueue_style( HANDLE_ADMIN, get_asset_url( 'assets/admin/tri-admin.css' ), array(), TRI_PLUGIN_VERSION );

			wp_enqueue_script( HANDLE_ADMIN, get_asset_url( 'assets/admin/tri-admin.js' ), array(), TRI_PLUGIN_VERSION, true );
			register_handle_alias( HANDLE_ADMIN_DEPRECATED, HANDLE_ADMIN );

			// The bulk page needs the AJAX nonce + endpoint URL.
			if ( $this->hook_suffixes['bulk'] === $hook_suffix ) {
				wp_localize_script(
					HANDLE_ADMIN,
					'triBulk',
					array(
						'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
						'nonce'    => wp_create_nonce( NONCE_BULK ),
						'stepSize' => BULK_STEP_SIZE,
						'i18n'     => array(
							'starting'     => __( 'Starting…', 'tidy-resize-images' ),
							'processing'   => __( 'Processing…', 'tidy-resize-images' ),
							'done'         => __( 'Done.', 'tidy-resize-images' ),
							'stopped'      => __( 'Stopped.', 'tidy-resize-images' ),
							'errored'      => __( 'Error.', 'tidy-resize-images' ),
							'noCandidates' => __( 'No attachments need processing.', 'tidy-resize-images' ),
							'confirmLive'  => __(
								'Run a LIVE bulk processing pass? Originals will be backed up to Trash unless you have disabled backups in Settings → Behaviour.',
								'tidy-resize-images'
							),
							/* translators: %d: number of images in the trial batch. */
							'confirmTrial' => __(
								'Run a live trial on up to %d images? Originals are backed up to Trash (unless you disabled backups), so you can review the results — and Bulk-Restore them — before running the full pass.',
								'tidy-resize-images'
							),
							'trialDone'    => __(
								'Trial complete. Review the results below, then run the full pass — or restore these from Trash and adjust your Settings first.',
								'tidy-resize-images'
							),
						),
					)
				);
			}

			// The trash page needs the bulk-restore nonce + endpoint URL.
			if ( $this->hook_suffixes['trash'] === $hook_suffix ) {
				wp_localize_script(
					HANDLE_ADMIN,
					'triTrash',
					array(
						'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
						'nonce'     => wp_create_nonce( NONCE_TRASH_BULK ),
						'batchSize' => TRASH_RESTORE_BATCH,
						'i18n'      => array(
							'restoring'             => __( 'Restoring…', 'tidy-resize-images' ),
							'none'                  => __( 'Select at least one row first.', 'tidy-resize-images' ),
							/* translators: %d: number of selected attachments. */
							'confirmRestore'        => __( 'Restore the selected originals? Number selected: %d. Their optimised versions will be discarded.', 'tidy-resize-images' ),
							// The script fills in the count (%1$d); only the name is replaced here.
							'confirmRestoreProtect' => str_replace(
								'%2$s',
								PLUGIN_SHORT_NAME,
								/* translators: 1: number of selected attachments. 2: the plugin's short name, Tidy */
								__( 'Restore the selected originals and mark them do-not-touch? Number selected: %1$d. Their optimised versions will be discarded and %2$s will skip them on future runs.', 'tidy-resize-images' )
							),
						),
					)
				);
			}
		}
	}

	/**
	 * Render admin notices for this plugin.
	 *
	 * Currently renders only the conflict notice (when competing image
	 * plugins are active). Hooked to admin_notices by Plugin::run().
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function render_notices(): void {
		$conflicts = get_active_conflicts();

		if ( ! empty( $conflicts ) ) {
			require TRI_PLUGIN_DIR . 'admin-templates/conflict-notice.php';
		}
	}
}
