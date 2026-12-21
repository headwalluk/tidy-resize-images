<?php
/**
 * Bulk page: dry-run, trial and live runs, driven in batches over AJAX by tidy-resize-images-admin.js.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
	wp_die( esc_html__( 'You do not have permission to view this page.', 'tidy-resize-images' ) );
}

$tri_bulk_processor = Plugin::instance()->get_bulk_processor();
$tri_candidates     = $tri_bulk_processor->count_candidates();
$tri_settings       = Plugin::instance()->get_settings();
$tri_is_dry_run     = $tri_settings->get_bool( OPTION_BEHAVIOUR_DRY_RUN );
$tri_is_backup      = $tri_settings->get_bool( OPTION_BEHAVIOUR_BACKUP_ORIGINALS );

// --- Page heading + intro ------------------------------------------------.

printf(
	'<div class="wrap tidy-resize-images-bulk"><h1>%s</h1>',
	/* translators: %s: the plugin's menu name, Tidy Images */
	esc_html( sprintf( __( '%s — Bulk', 'tidy-resize-images' ), PLUGIN_MENU_NAME ) )
);

printf(
	'<p class="tidy-resize-images-help">%s</p>',
	esc_html__( 'Process existing attachments in your Media Library. The runner scans for image attachments that are not protected and have not previously been touched by this plugin, then resizes / converts / recompresses them according to your Settings.', 'tidy-resize-images' )
);

// --- Pre-run warning -----------------------------------------------------.

printf(
	'<div class="notice notice-warning inline"><p><strong>%1$s</strong> %2$s</p></div>',
	esc_html__( 'Before running:', 'tidy-resize-images' ),
	esc_html__( 'mark logos and brand artwork as "do not touch" using the Protect row action in the Media Library. Auto mode applies the same compression rules to every attachment regardless of visual sensitivity. Always run a dry-run first to preview decisions.', 'tidy-resize-images' )
);

// --- Status panel --------------------------------------------------------.

printf(
	'<div class="tidy-resize-images-bulk-status">'
	. '<p><strong>%1$s</strong> <span class="tidy-resize-images-bulk-candidate-count">%2$d</span></p>'
	. '<p class="tidy-resize-images-help">%3$s</p>'
	. '<p>%4$s <code>%5$s</code> &nbsp; %6$s <code>%7$s</code></p>'
	. '</div>',
	esc_html__( 'Candidates ready to process:', 'tidy-resize-images' ),
	(int) $tri_candidates,
	esc_html__( 'Excludes attachments marked "do not touch" and those previously processed by this plugin.', 'tidy-resize-images' ),
	esc_html__( 'Dry-run setting:', 'tidy-resize-images' ),
	esc_html( $tri_is_dry_run ? __( 'on (use "Run dry" only)', 'tidy-resize-images' ) : __( 'off', 'tidy-resize-images' ) ),
	esc_html__( 'Backup originals:', 'tidy-resize-images' ),
	esc_html( $tri_is_backup ? __( 'enabled', 'tidy-resize-images' ) : __( 'disabled — modifications will be irreversible', 'tidy-resize-images' ) )
);

// --- Images left out ------------------------------------------------------.

$tri_left_out      = array_filter( $tri_bulk_processor->count_left_out() );
$tri_left_out_html = '';

foreach ( $tri_left_out as $tri_reason => $tri_reason_count ) {
	switch ( $tri_reason ) {
		case REASON_EXCLUDED_MIME:
			/* translators: %s: number of images. */
			$tri_reason_text = _n( '%s image of a type you always skip', '%s images of a type you always skip', $tri_reason_count, 'tidy-resize-images' );
			break;
		case REASON_EXCLUDED_FOLDER:
			/* translators: %s: number of images. */
			$tri_reason_text = _n( '%s image in an excluded folder', '%s images in excluded folders', $tri_reason_count, 'tidy-resize-images' );
			break;
		case REASON_SKIP_MEMO:
			/* translators: %s: number of images. */
			$tri_reason_text = _n( '%s image that came out larger when converted, until you change a quality or size setting', '%s images that came out larger when converted, until you change a quality or size setting', $tri_reason_count, 'tidy-resize-images' );
			break;
		default:
			/* translators: %s: number of images. */
			$tri_reason_text = _n( '%s image whose file is missing or cannot be read', '%s images whose files are missing or cannot be read', $tri_reason_count, 'tidy-resize-images' );
			break;
	}

	$tri_left_out_html .= sprintf( '<li>%s</li>', esc_html( sprintf( $tri_reason_text, number_format_i18n( $tri_reason_count ) ) ) );
}

if ( '' !== $tri_left_out_html ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_left_out_html is escaped above.
	printf( '<p>%s</p><ul class="ul-disc">%s</ul>', esc_html__( 'Also not processed, and not counted above:', 'tidy-resize-images' ), $tri_left_out_html );
}

// --- Action buttons ------------------------------------------------------.

printf(
	'<p class="tidy-resize-images-bulk-actions">'
	. '<button type="button" class="button tidy-resize-images-bulk-start" data-mode="dry"%1$s>%2$s</button> '
	. '<button type="button" class="button tidy-resize-images-bulk-start" data-mode="trial" data-cap="%5$d"%1$s>%6$s</button> '
	. '<button type="button" class="button button-primary tidy-resize-images-bulk-start" data-mode="live"%1$s>%3$s</button> '
	. '<button type="button" class="button tidy-resize-images-bulk-stop" disabled>%4$s</button>'
	. '</p>',
	0 === (int) $tri_candidates ? ' disabled' : '',
	esc_html__( 'Run dry (preview)', 'tidy-resize-images' ),
	esc_html__( 'Run live (modify files)', 'tidy-resize-images' ),
	esc_html__( 'Stop', 'tidy-resize-images' ),
	(int) TRIAL_BATCH_SIZE,
	sprintf(
		/* translators: %d: number of images processed in a trial run. */
		esc_html__( 'Run a trial (live, first %d)', 'tidy-resize-images' ),
		(int) TRIAL_BATCH_SIZE
	)
);

printf(
	'<p class="tidy-resize-images-help tidy-resize-images-bulk-trial-help">%s</p>',
	sprintf(
		/* translators: %d: number of images processed in a trial run. */
		esc_html__( 'Nervous about a full run? A trial modifies just the first %d candidates so you can check the results. Originals go to Trash (unless backups are disabled), so you can Bulk-Restore them and adjust your Settings before committing to the full pass.', 'tidy-resize-images' ),
		(int) TRIAL_BATCH_SIZE
	)
);

// --- Progress + totals ---------------------------------------------------.

printf(
	'<div class="tidy-resize-images-bulk-progress">'
	. '<p class="tidy-resize-images-bulk-status-line">%1$s</p>'
	. '<div class="tidy-resize-images-progress-track">'
	. '<div class="tidy-resize-images-bulk-bar tidy-resize-images-progress-bar"></div>'
	. '</div>'
	. '<table class="tidy-resize-images-cap-table tidy-resize-images-bulk-totals">'
	. '<tbody>'
	. '<tr><td>%2$s</td><td><strong class="tidy-resize-images-bulk-examined">0</strong></td></tr>'
	. '<tr><td>%3$s</td><td><strong class="tidy-resize-images-bulk-changed">0</strong></td></tr>'
	. '<tr><td>%4$s</td><td><strong class="tidy-resize-images-bulk-skipped">0</strong></td></tr>'
	. '<tr><td>%5$s</td><td><strong class="tidy-resize-images-bulk-errored">0</strong></td></tr>'
	. '<tr><td>%6$s</td><td><strong class="tidy-resize-images-bulk-saved">0 B</strong></td></tr>'
	. '</tbody></table>'
	. '</div>',
	esc_html__( 'Idle. Press a Run button to begin.', 'tidy-resize-images' ),
	esc_html__( 'Examined', 'tidy-resize-images' ),
	esc_html__( 'Changed', 'tidy-resize-images' ),
	esc_html__( 'Skipped (planned / discarded / memo)', 'tidy-resize-images' ),
	esc_html_x( 'Errored', 'progress counter label; number of images that failed', 'tidy-resize-images' ),
	esc_html__( 'Bytes saved', 'tidy-resize-images' )
);

// --- Log table -----------------------------------------------------------.

printf(
	'<h3 class="tidy-resize-images-section-heading">%1$s</h3>'
	. '<table class="wp-list-table widefat striped tidy-resize-images-bulk-log">'
	. '<thead><tr>'
	. '<th>%2$s</th>'
	. '<th>%3$s</th>'
	. '<th>%4$s</th>'
	. '<th>%5$s</th>'
	. '<th>%6$s</th>'
	. '</tr></thead>'
	. '<tbody></tbody>'
	. '</table>',
	esc_html__( 'Log', 'tidy-resize-images' ),
	esc_html__( 'ID', 'tidy-resize-images' ),
	esc_html__( 'Title', 'tidy-resize-images' ),
	esc_html__( 'Action', 'tidy-resize-images' ),
	esc_html__( 'Reason', 'tidy-resize-images' ),
	esc_html_x( 'Saved', 'table column heading; amount of disk space saved', 'tidy-resize-images' )
);

echo '</div>';
