<?php
/**
 * Trash page: backed-up originals, with Restore, Restore & protect and Purge per row and a bulk restore.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

if ( ! current_user_can( ADMIN_CAPABILITY ) ) {
	wp_die( esc_html__( 'You do not have permission to view this page.', 'tidy-resize-images' ) );
}

$tri_trash_manager = Plugin::instance()->get_trash_manager();
$tri_view_args     = get_trash_view_args();
$tri_search        = $tri_view_args['s'] ?? '';
$tri_order         = $tri_view_args['order'] ?? 'desc';
$tri_total         = $tri_trash_manager->count_trashed();
$tri_found         = '' === $tri_search ? $tri_total : $tri_trash_manager->count_trashed( $tri_search );
$tri_total_pages   = max( 1, (int) ceil( $tri_found / TRASH_PAGE_SIZE ) );

// Restoring or purging the last row of the last page leaves that page empty, so show the one before.
$tri_paged = min( $tri_view_args['paged'] ?? 1, $tri_total_pages );
$tri_ids   = $tri_trash_manager->list_trashed( TRASH_PAGE_SIZE, ( $tri_paged - 1 ) * TRASH_PAGE_SIZE, $tri_search, $tri_order );

$tri_base_url = admin_url( 'admin.php?page=' . ADMIN_MENU_SLUG . '-trash' );

// --- Page heading ---------------------------------------------------------.

printf(
	'<div class="wrap tidy-resize-images-trash"><h1>%s</h1>',
	/* translators: %s: the plugin's menu name, Tidy Images */
	esc_html( sprintf( __( '%s — Trash', 'tidy-resize-images' ), PLUGIN_MENU_NAME ) )
);

// --- Result-of-last-action notice (set by the admin-post handlers) -------.

$tri_notice = isset( $_GET['tri_notice'] ) ? sanitize_key( wp_unslash( $_GET['tri_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-shot read-only flash.

if ( '' !== $tri_notice ) {
	$tri_notice_text = '';
	$tri_notice_type = 'success';

	switch ( $tri_notice ) {
		case 'restored':
			/* translators: %s: the plugin's short name, Tidy */
			$tri_notice_text = sprintf( __( 'Original restored. %s will treat this image as a fresh candidate on the next bulk run.', 'tidy-resize-images' ), PLUGIN_SHORT_NAME );
			break;
		case 'restored_protected':
			/* translators: %s: the plugin's short name, Tidy */
			$tri_notice_text = sprintf( __( 'Original restored and marked do-not-touch. %s will skip this image on future runs.', 'tidy-resize-images' ), PLUGIN_SHORT_NAME );
			break;
		case 'restore_failed':
			$tri_notice_text = __( 'Restore failed — see the error log.', 'tidy-resize-images' );
			$tri_notice_type = 'error';
			break;
		case 'bulk_restored':
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flash counts set by the bulk-restore driver.
			$tri_restored = isset( $_GET['tri_restored'] ) ? absint( $_GET['tri_restored'] ) : 0;
			$tri_failed   = isset( $_GET['tri_failed'] ) ? absint( $_GET['tri_failed'] ) : 0;
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			$tri_notice_text = sprintf(
				/* translators: %d: number of originals restored. */
				_n( '%d original restored.', '%d originals restored.', $tri_restored, 'tidy-resize-images' ),
				$tri_restored
			);

			if ( $tri_failed > 0 ) {
				$tri_notice_type  = 'warning';
				$tri_notice_text .= ' ' . sprintf(
					/* translators: %d: number of attachments that could not be restored. */
					_n( '%d could not be restored — see the error log.', '%d could not be restored — see the error log.', $tri_failed, 'tidy-resize-images' ),
					$tri_failed
				);
			}
			break;
		case 'purge_failed':
			$tri_notice_text = __( 'The backup was not purged; the reason is in the PHP error log.', 'tidy-resize-images' );
			$tri_notice_type = 'error';
			break;

		case 'purged':
			$tri_notice_text = __( 'Backup purged.', 'tidy-resize-images' );
			break;
		default:
			// An unknown notice slug shows nothing.
			break;
	}

	if ( '' !== $tri_notice_text ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $tri_notice_type ),
			esc_html( $tri_notice_text )
		);
	}
}

// --- Empty state ---------------------------------------------------------.

if ( 0 === $tri_total ) {
	printf(
		'<div class="notice notice-info inline"><p>%s</p></div></div>',
		esc_html__( 'No trashed images. Originals will appear here when the bulk processor or upload handler modifies an image.', 'tidy-resize-images' )
	);
	return;
}

// --- Search and count -----------------------------------------------------.

if ( '' === $tri_search ) {
	$tri_count_text = sprintf(
		/* translators: %s: number of images. */
		_n( '%s image', '%s images', $tri_total, 'tidy-resize-images' ),
		number_format_i18n( $tri_total )
	);
	$tri_clear_html = '';
} else {
	$tri_count_text = sprintf(
		/* translators: 1: number of images that match the search. 2: number of images in the trash. */
		_n( '%1$s of %2$s image', '%1$s of %2$s images', $tri_total, 'tidy-resize-images' ),
		number_format_i18n( $tri_found ),
		number_format_i18n( $tri_total )
	);
	$tri_clear_html = sprintf(
		' <a href="%s">%s</a>',
		esc_url( 'asc' === $tri_order ? add_query_arg( 'order', 'asc', $tri_base_url ) : $tri_base_url ),
		esc_html_x( 'Clear search', 'verb; link that removes the search and lists everything', 'tidy-resize-images' )
	);
}

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_clear_html is escaped above.
printf(
	'<form method="get" action="%1$s" class="tidy-resize-images-trash-search">'
	. '<input type="hidden" name="page" value="%2$s" />%3$s'
	. '<span class="tidy-resize-images-trash-count">%4$s%5$s</span>'
	. '<label class="screen-reader-text" for="tidy-resize-images-trash-search-input">%6$s</label>'
	. '<input type="search" id="tidy-resize-images-trash-search-input" name="s" value="%7$s" placeholder="%8$s" /> '
	. '<button type="submit" class="button">%6$s</button>'
	. '</form>',
	esc_url( admin_url( 'admin.php' ) ),
	esc_attr( ADMIN_MENU_SLUG . '-trash' ),
	'asc' === $tri_order ? '<input type="hidden" name="order" value="asc" />' : '',
	esc_html( $tri_count_text ),
	$tri_clear_html,
	esc_html__( 'Search images', 'tidy-resize-images' ),
	esc_attr( $tri_search ),
	esc_attr__( 'Title, filename or ID', 'tidy-resize-images' )
);
// phpcs:enable

if ( 0 === $tri_found ) {
	printf(
		'<div class="notice notice-info inline"><p>%s</p></div></div>',
		/* translators: %s: the text searched for. */
		esc_html( sprintf( __( 'No trashed images match "%s".', 'tidy-resize-images' ), $tri_search ) )
	);
	return;
}

// --- Table of trashed attachments ----------------------------------------.

$tri_rows_html = '';

foreach ( $tri_ids as $tri_id ) {
	$tri_backup = $tri_trash_manager->get_backup( $tri_id );

	if ( is_null( $tri_backup ) ) {
		continue;
	}

	$tri_post = get_post( $tri_id );

	if ( is_null( $tri_post ) ) {
		continue;
	}

	$tri_current_path   = (string) get_attached_file( $tri_id );
	$tri_current_size   = ( '' !== $tri_current_path && file_exists( $tri_current_path ) ) ? filesize( $tri_current_path ) : 0;
	$tri_current_bytes  = is_int( $tri_current_size ) ? $tri_current_size : 0;
	$tri_current_meta   = wp_get_attachment_metadata( $tri_id );
	$tri_current_width  = isset( $tri_current_meta['width'] ) ? (int) $tri_current_meta['width'] : 0;
	$tri_current_height = isset( $tri_current_meta['height'] ) ? (int) $tri_current_meta['height'] : 0;
	$tri_current_mime   = (string) get_post_mime_type( $tri_id );

	$tri_orig_bytes  = (int) ( $tri_backup['bytes'] ?? 0 );
	$tri_orig_width  = (int) ( $tri_backup['width'] ?? 0 );
	$tri_orig_height = (int) ( $tri_backup['height'] ?? 0 );
	$tri_orig_mime   = (string) ( $tri_backup['mime'] ?? '' );
	$tri_trashed_at  = format_stored_time( $tri_backup['trashed_at'] ?? '' );

	$tri_savings_bytes = $tri_orig_bytes - $tri_current_bytes;
	$tri_savings_pct   = $tri_orig_bytes > 0 ? round( ( $tri_savings_bytes / $tri_orig_bytes ) * 100, 1 ) : 0.0;

	$tri_is_filename_changed = ! empty( $tri_backup['filename_changed'] );
	$tri_has_backup_file     = $tri_trash_manager->has_backup_file( $tri_backup );
	$tri_warning_html        = '';

	if ( ! $tri_has_backup_file ) {
		$tri_warning_html = sprintf(
			'<p class="tidy-resize-images-help tidy-resize-images-warning-note"><strong>%s</strong> %s<br /><code>%s</code></p>',
			esc_html__( 'Cannot be restored.', 'tidy-resize-images' ),
			esc_html__( 'The original is not where this backup record says it is. If the site has moved, look for the file before you remove the record.', 'tidy-resize-images' ),
			esc_html( (string) ( $tri_backup['path'] ?? '' ) )
		);
	} elseif ( $tri_is_filename_changed ) {
		$tri_warning_html = sprintf(
			'<p class="tidy-resize-images-help tidy-resize-images-warning-note"><strong>%s</strong> %s</p>',
			esc_html__( 'Filename changed.', 'tidy-resize-images' ),
			esc_html__( 'The processor renamed this file during conversion. Restoring puts the original file back and reverses the URL rewrites across your configured search-replace scope (Settings → Behaviour). References stored outside that scope, if any, may still point at the converted filename.', 'tidy-resize-images' )
		);
	} else {
		// Nothing to warn about.
	}

	$tri_thumb = wp_get_attachment_image( $tri_id, array( 60, 60 ), true );

	// No checkbox without a backup file: a bulk restore could only fail.
	$tri_row_cb = ! $tri_has_backup_file ? '' : sprintf(
		'<input type="checkbox" class="tidy-resize-images-trash-cb" value="%1$d" aria-label="%2$s" />',
		(int) $tri_id,
		esc_attr(
			sprintf(
				/* translators: %s: attachment title. */
				__( 'Select %s', 'tidy-resize-images' ),
				get_the_title( $tri_id )
			)
		)
	);

	// Each action carries the search, order and page, so its handler can come back to them.
	$tri_action_args = array_map( 'rawurlencode', array_map( 'strval', array_merge( $tri_view_args, array( 'attachment_id' => $tri_id ) ) ) );
	$tri_action_url  = add_query_arg( $tri_action_args, admin_url( 'admin-post.php' ) );

	$tri_purge_url = wp_nonce_url( add_query_arg( 'action', 'tri_trash_purge', $tri_action_url ), NONCE_TRASH_ACTION . $tri_id );

	if ( $tri_has_backup_file ) {
		$tri_restore_html = sprintf(
			'<a href="%1$s" class="button" title="%2$s">%3$s</a> <a href="%4$s" class="button" title="%5$s">%6$s</a> ',
			esc_url( wp_nonce_url( add_query_arg( 'action', 'tri_trash_restore', $tri_action_url ), NONCE_TRASH_ACTION . $tri_id ) ),
			/* translators: %s: the plugin's short name, Tidy */
			esc_attr( sprintf( __( 'Put the original file back. %s will treat this attachment as a fresh candidate on the next bulk run.', 'tidy-resize-images' ), PLUGIN_SHORT_NAME ) ),
			esc_html__( 'Restore', 'tidy-resize-images' ),
			esc_url( wp_nonce_url( add_query_arg( 'action', 'tri_trash_restore_protect', $tri_action_url ), NONCE_TRASH_ACTION . $tri_id ) ),
			/* translators: %s: the plugin's short name, Tidy */
			esc_attr( sprintf( __( 'Put the original file back AND mark this attachment do-not-touch so %s never modifies it again.', 'tidy-resize-images' ), PLUGIN_SHORT_NAME ) ),
			esc_html__( 'Restore & protect', 'tidy-resize-images' )
		);
		$tri_purge_label   = _x( 'Purge', 'verb; button label, permanently delete a backup file', 'tidy-resize-images' );
		$tri_purge_confirm = __( 'Permanently delete this backup? Cannot be undone.', 'tidy-resize-images' );
	} else {
		$tri_restore_html  = '';
		$tri_purge_label   = _x( 'Remove record', 'verb; button label, delete the record of a backup file that is missing', 'tidy-resize-images' );
		$tri_purge_confirm = __( 'Remove this backup record? The image on your site stays as it is. Cannot be undone.', 'tidy-resize-images' );
	}

	$tri_edit_url = (string) get_edit_post_link( $tri_id );

	$tri_rows_html .= sprintf(
		'<tr>'
		. '<th scope="row" class="check-column">%20$s</th>'
		. '<td>%1$s</td>'
		. '<td><a href="%2$s">%3$s</a><br /><span class="tidy-resize-images-help">ID %4$d</span>%5$s</td>'
		. '<td><code>%6$s</code><br />%7$d × %8$d<br />%9$s</td>'
		. '<td><code>%10$s</code><br />%11$d × %12$d<br />%13$s</td>'
		. '<td>%14$s<br /><span class="tidy-resize-images-help">%15$s</span></td>'
		. '<td>%16$s</td>'
		. '<td>'
		. '%17$s<a href="%18$s" class="button tidy-resize-images-confirm" data-confirm="%19$s">%21$s</a>'
		. '</td>'
		. '</tr>',
		$tri_thumb,                                                                             // 1: pre-escaped.
		esc_url( $tri_edit_url ),                                                               // 2.
		esc_html( get_the_title( $tri_id ) ),                                                   // 3.
		(int) $tri_id,                                                                          // 4.
		$tri_warning_html,                                                                      // 5: pre-escaped.
		esc_html( $tri_orig_mime ),                                                             // 6.
		$tri_orig_width,                                                                            // 7.
		$tri_orig_height,                                                                            // 8.
		esc_html( size_format( $tri_orig_bytes ) ),                                             // 9.
		esc_html( $tri_current_mime ),                                                          // 10.
		$tri_current_width,                                                                         // 11.
		$tri_current_height,                                                                         // 12.
		esc_html( size_format( $tri_current_bytes ) ),                                          // 13.
		esc_html( size_format( max( 0, $tri_savings_bytes ) ) ),                                // 14.
		esc_html(
			sprintf(
				/* translators: %s: signed percentage like "40.6%" or "-3.2%" */
				__( '(%s%%)', 'tidy-resize-images' ),
				number_format( $tri_savings_pct, 1 )
			)
		),                                                                                      // 15.
		esc_html( $tri_trashed_at ),                                                            // 16.
		$tri_restore_html,                                                                      // 17: pre-escaped.
		esc_url( $tri_purge_url ),                                                              // 18.
		esc_attr( $tri_purge_confirm ),                                                         // 19.
		$tri_row_cb,                                                                            // 20: pre-escaped.
		esc_html( $tri_purge_label )                                                            // 21.
	);
}

// --- Bulk-restore toolbar -------------------------------------------------.
//
// Buttons start disabled and are enabled by the JS driver once at least one
// row checkbox is ticked. The progress bar is revealed while a batched
// restore is in flight.

printf(
	'<div class="tidy-resize-images-trash-bulkbar">'
	. '<button type="button" class="button tidy-resize-images-trash-bulk-restore" data-protect="0" disabled>%1$s</button> '
	. '<button type="button" class="button tidy-resize-images-trash-bulk-restore" data-protect="1" disabled>%2$s</button>'
	. '<span class="tidy-resize-images-trash-bulk-status"></span>'
	. '<div class="tidy-resize-images-trash-bulk-progress" hidden>'
	. '<div class="tidy-resize-images-trash-bulk-bar"></div>'
	. '</div>'
	. '</div>',
	esc_html__( 'Restore selected', 'tidy-resize-images' ),
	esc_html__( 'Restore & protect selected', 'tidy-resize-images' )
);

$tri_selectall_cb = sprintf(
	'<input type="checkbox" class="tidy-resize-images-trash-cb-all" aria-label="%s" />',
	esc_attr__( 'Select all rows on this page', 'tidy-resize-images' )
);

// The date header links to the opposite order, from the first page, with core's list-table markup.
$tri_sort_args = array(
	's'     => '' === $tri_search ? false : rawurlencode( $tri_search ),
	'order' => 'asc' === $tri_order ? false : 'asc',
);
$tri_date_head = sprintf(
	'<th scope="col" class="manage-column sorted %1$s" aria-sort="%2$s"><a href="%3$s"><span>%4$s</span><span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span></a></th>',
	esc_attr( $tri_order ),
	'asc' === $tri_order ? 'ascending' : 'descending',
	esc_url( add_query_arg( $tri_sort_args, $tri_base_url ) ),
	esc_html_x( 'Trashed at', 'table column heading; date and time the file was moved to the trash', 'tidy-resize-images' )
);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_rows_html, $tri_date_head and $tri_selectall_cb assembled from per-piece esc_*() calls above.
printf(
	'<table class="wp-list-table widefat striped tidy-resize-images-trash-table"><thead><tr>'
	. '<td class="manage-column check-column">%9$s</td>'
	. '<th class="tidy-resize-images-column-narrow">%1$s</th>'
	. '<th>%2$s</th>'
	. '<th>%3$s</th>'
	. '<th>%4$s</th>'
	. '<th>%5$s</th>'
	. '%6$s'
	. '<th>%7$s</th>'
	. '</tr></thead><tbody>%8$s</tbody></table>',
	esc_html__( 'Thumbnail', 'tidy-resize-images' ),
	esc_html__( 'Attachment', 'tidy-resize-images' ),
	esc_html__( 'Original', 'tidy-resize-images' ),
	esc_html__( 'Current', 'tidy-resize-images' ),
	esc_html_x( 'Saved', 'table column heading; amount of disk space saved', 'tidy-resize-images' ),
	$tri_date_head,
	esc_html_x( 'Actions', 'table column heading; buttons that act on the row', 'tidy-resize-images' ),
	$tri_rows_html,
	$tri_selectall_cb
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

// --- Pagination -----------------------------------------------------------.

if ( $tri_total_pages > 1 ) {
	// paginate_links() copies the current URL's arguments; a result notice must not follow to the next page.
	$_SERVER['REQUEST_URI'] = remove_query_arg( array( 'tri_notice', 'tri_restored', 'tri_failed' ) );

	$tri_page_links = paginate_links(
		array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $tri_paged,
			'total'     => $tri_total_pages,
			'prev_text' => '&laquo;',
			'next_text' => '&raquo;',
			'type'      => 'array',
		)
	);

	// Links become core .button elements; the current page is a primary button; the dots stay as text.
	$tri_pagination_html = '';
	foreach ( (array) $tri_page_links as $tri_page_link ) {
		$tri_page_link = (string) $tri_page_link;

		if ( str_contains( $tri_page_link, 'page-numbers current' ) ) {
			$tri_page_link = str_replace( 'class="page-numbers current"', 'class="button button-primary page-numbers current"', $tri_page_link );
		} elseif ( str_contains( $tri_page_link, 'page-numbers dots' ) ) {
			// Dots keep their plain styling.
		} else {
			$tri_page_link = str_replace( 'class="', 'class="button ', $tri_page_link );
		}

		$tri_pagination_html .= $tri_page_link;
	}

	if ( ! empty( $tri_pagination_html ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links output is WP-escaped.
		printf( '<div class="tablenav tidy-resize-images-trash-pager"><div class="tablenav-pages">%s</div></div>', $tri_pagination_html );
	}
}

echo '</div>';
