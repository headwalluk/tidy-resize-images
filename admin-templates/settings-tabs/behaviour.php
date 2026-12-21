<?php
/**
 * Settings page, Behaviour tab: dry run, metadata stripping, backups, trash retention, excluded types, search-replace scope and uninstall.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

$tri_settings       = Plugin::instance()->get_settings();
$tri_is_dry_run     = $tri_settings->get_bool( OPTION_BEHAVIOUR_DRY_RUN );
$tri_is_strip_exif  = $tri_settings->get_bool( OPTION_BEHAVIOUR_STRIP_EXIF );
$tri_is_backup      = $tri_settings->get_bool( OPTION_BEHAVIOUR_BACKUP_ORIGINALS );
$tri_retention_days = $tri_settings->get_int( OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS );
$tri_excluded_mimes = $tri_settings->get_array( OPTION_BEHAVIOUR_EXCLUDED_MIMES );
$tri_is_sr_posts    = $tri_settings->get_bool( OPTION_BEHAVIOUR_SR_POSTS );
$tri_is_sr_postmeta = $tri_settings->get_bool( OPTION_BEHAVIOUR_SR_POSTMETA );
$tri_is_delete_data = $tri_settings->get_bool( OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL );
$tri_is_abilities   = $tri_settings->get_bool( OPTION_BEHAVIOUR_ABILITIES_ENABLED );
$tri_batch_max      = $tri_settings->get_int( OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX );
$tri_folders        = $tri_settings->get_array( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS );
$tri_is_ai_folders  = $tri_settings->get_bool( OPTION_BEHAVIOUR_ABILITIES_FOLDERS );

/**
 * Friendly display label for a MIME type used in the excluded-MIMEs list.
 *
 * @param string $mime MIME type.
 *
 * @return string
 */
$tri_mime_friendly = static function ( string $mime ): string {
	$labels = array(
		MIME_JPEG => 'JPEG',
		MIME_PNG  => 'PNG',
		MIME_WEBP => 'WebP',
		MIME_AVIF => 'AVIF',
		MIME_GIF  => 'GIF',
		MIME_HEIC => 'HEIC',
		MIME_SVG  => 'SVG',
	);

	return $labels[ $mime ] ?? $mime;
};

printf(
	'<h2>%s</h2><p class="tidy-resize-images-help">%s</p>',
	esc_html__( 'Behaviour', 'tidy-resize-images' ),
	esc_html__( 'Operational toggles that apply to every processing path (upload-time, bulk, WP-CLI).', 'tidy-resize-images' )
);

echo '<table class="form-table" role="presentation"><tbody>';

// --- Dry-run --------------------------------------------------------------.
printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'Dry-run mode', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_DRY_RUN ),
	checked( $tri_is_dry_run, true, false ),
	esc_html__( 'Plan but do not modify anything', 'tidy-resize-images' ),
	esc_html__( 'When enabled, every code path produces a report of what it would do without writing files or updating the database. Useful for previewing a bulk run before committing.', 'tidy-resize-images' )
);

// --- Strip EXIF -----------------------------------------------------------.
printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'Strip EXIF metadata', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_STRIP_EXIF ),
	checked( $tri_is_strip_exif, true, false ),
	esc_html__( 'Remove EXIF / XMP / IPTC on encode', 'tidy-resize-images' ),
	esc_html__( 'Drops camera metadata (timestamps, GPS, device info) and authoring metadata from re-encoded images. Recommended for public sites — modest size savings and removes accidental information disclosure.', 'tidy-resize-images' )
);

// --- Backup originals -----------------------------------------------------.
printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'Backup originals to Trash', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_BACKUP_ORIGINALS ),
	checked( $tri_is_backup, true, false ),
	esc_html__( 'Keep a restorable copy of every modified original', 'tidy-resize-images' ),
	esc_html__( 'Originals are moved to wp-content/uploads/tri-trash/ and can be restored from the Trash admin page or via WP-CLI. Highly recommended — disabling this means modifications are irreversible.', 'tidy-resize-images' )
);

// --- Trash retention ------------------------------------------------------.
printf(
	'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input name="%1$s" id="%1$s" type="number" min="%3$d" max="%4$d" step="1" value="%5$d" class="small-text" /> %6$s<p class="description">%7$s</p></td></tr>',
	esc_attr( OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS ),
	esc_html__( 'Trash retention', 'tidy-resize-images' ),
	esc_attr( (string) TRASH_RETENTION_DAYS_MIN ),
	esc_attr( (string) TRASH_RETENTION_DAYS_MAX ),
	esc_attr( (string) $tri_retention_days ),
	esc_html__( 'days', 'tidy-resize-images' ),
	esc_html__( 'Trashed originals are auto-purged after this many days by a daily background task. Set to 0 to keep originals indefinitely (purge manually from the Trash page).', 'tidy-resize-images' )
);

// --- Excluded MIMEs -------------------------------------------------------.
$tri_mime_checkboxes = '';

foreach ( $tri_settings->get_known_image_mimes() as $tri_mime ) {
	$tri_is_excluded      = in_array( $tri_mime, $tri_excluded_mimes, true );
	$tri_mime_checkboxes .= sprintf(
		'<label class="tidy-resize-images-checkbox-row"><input type="checkbox" name="%1$s[]" value="%2$s"%3$s /> <code>%2$s</code> &nbsp; %4$s</label>',
		esc_attr( OPTION_BEHAVIOUR_EXCLUDED_MIMES ),
		esc_attr( $tri_mime ),
		checked( $tri_is_excluded, true, false ),
		esc_html( call_user_func( $tri_mime_friendly, $tri_mime ) )
	);
}

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_mime_checkboxes is built from per-piece esc_*() calls above.
printf(
	'<tr><th scope="row">%1$s</th><td><fieldset>%2$s</fieldset><p class="description">%3$s</p></td></tr>',
	esc_html__( 'Always skip these MIME types', 'tidy-resize-images' ),
	$tri_mime_checkboxes,
	esc_html__( 'The image processor will refuse to touch sources of these MIME types regardless of other settings. Defaults: SVG and GIF (vector and animated formats are out of v1 scope).', 'tidy-resize-images' )
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

// --- Excluded folders -----------------------------------------------------.
$tri_missing_folders = get_missing_folders( $tri_folders );
$tri_missing_html    = empty( $tri_missing_folders ) ? '' : sprintf(
	'<p class="tidy-resize-images-warning-note"><strong>%s</strong> %s</p>',
	esc_html__( 'Not found in the uploads folder:', 'tidy-resize-images' ),
	esc_html( implode( ', ', $tri_missing_folders ) )
);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_missing_html is escaped above.
printf(
	'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea name="%1$s" id="%1$s" rows="4" class="large-text code" placeholder="%3$s">%4$s</textarea>%5$s<p class="description">%6$s</p></td></tr>',
	esc_attr( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS ),
	esc_html__( 'Excluded folders', 'tidy-resize-images' ),
	esc_attr( "brand-assets\n2024/05" ),
	esc_textarea( implode( "\n", $tri_folders ) ),
	$tri_missing_html,
	esc_html__( 'Folders inside wp-content/uploads, one per line. Bulk runs, the daily background task and new uploads leave them alone, along with their subfolders. An image you choose yourself, with Optimize Now or by its ID in WP-CLI, is still processed.', 'tidy-resize-images' )
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

// --- Search-replace scope -------------------------------------------------.
$tri_sr_html = sprintf(
	'<label class="tidy-resize-images-checkbox-row"><input type="checkbox" name="%1$s" value="1"%2$s /> <code>wp_posts.post_content</code> &nbsp; %3$s</label>'
	. '<label class="tidy-resize-images-checkbox-row"><input type="checkbox" name="%4$s" value="1"%5$s /> <code>wp_postmeta.meta_value</code> &nbsp; %6$s</label>',
	esc_attr( OPTION_BEHAVIOUR_SR_POSTS ),
	checked( $tri_is_sr_posts, true, false ),
	esc_html__( 'rewrite raw + JSON-escaped URLs in post body content', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_SR_POSTMETA ),
	checked( $tri_is_sr_postmeta, true, false ),
	esc_html__( 'rewrite serialised + JSON meta values (Elementor, ACF, etc.)', 'tidy-resize-images' )
);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_sr_html is built from per-piece esc_*() calls above.
printf(
	'<tr><th scope="row">%1$s</th><td><fieldset>%2$s</fieldset><p class="description">%3$s</p></td></tr>',
	esc_html__( 'Search-replace scope', 'tidy-resize-images' ),
	$tri_sr_html,
	esc_html__( 'When the processor renames a file (e.g. PNG → WebP), references in these tables are rewritten. Disable a scope only if you know references will be updated by another mechanism. wp_options and multisite tables are out of v1 scope.', 'tidy-resize-images' )
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

// --- AI agents (Abilities API) ---------------------------------------------.
printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'AI agents', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_ABILITIES_ENABLED ),
	checked( $tri_is_abilities, true, false ),
	esc_html__( 'Allow AI agents (Abilities API)', 'tidy-resize-images' ),
	esc_html__( 'Lets an administrator\'s AI agent, connected over the REST API or MCP, find images, preview and run conversions, and protect or restore images. It cannot purge the trash or change these settings. Live conversions need "Backup originals to Trash" on.', 'tidy-resize-images' )
);

printf(
	'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input name="%1$s" id="%1$s" type="number" min="%3$d" max="%4$d" step="1" value="%5$d" class="small-text" /> %6$s<p class="description">%7$s</p></td></tr>',
	esc_attr( OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX ),
	esc_html__( 'AI agent batch size', 'tidy-resize-images' ),
	esc_attr( (string) ABILITIES_BATCH_MIN ),
	esc_attr( (string) ABILITIES_BATCH_MAX ),
	esc_attr( (string) $tri_batch_max ),
	esc_html_x( 'images per call', 'unit after a number field', 'tidy-resize-images' ),
	esc_html__( 'The most images an AI agent may convert or restore in one request. Keep it small enough to finish within your server\'s request time limit.', 'tidy-resize-images' )
);

printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'AI agents and excluded folders', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_ABILITIES_FOLDERS ),
	checked( $tri_is_ai_folders, true, false ),
	esc_html__( 'Let AI agents process specific images in excluded folders', 'tidy-resize-images' ),
	esc_html__( 'When this is off, an agent that asks for an image in an excluded folder is told why it was skipped. Turn it on if you want your agent to be able to choose individual images there, as you can.', 'tidy-resize-images' )
);

// --- Delete data on uninstall ---------------------------------------------.
printf(
	'<tr><th scope="row">%1$s</th><td><label><input name="%2$s" id="%2$s" type="checkbox" value="1"%3$s /> %4$s</label><p class="description">%5$s</p></td></tr>',
	esc_html__( 'Uninstall', 'tidy-resize-images' ),
	esc_attr( OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL ),
	checked( $tri_is_delete_data, true, false ),
	esc_html__( 'Delete all plugin data when the plugin is deleted', 'tidy-resize-images' ),
	esc_html__( 'Removes the settings and the per-image records (protection flags, processing logs, backup records). Backed-up originals in wp-content/uploads/tri-trash/ are never deleted; purge them from the Trash page first if you want them gone. Leave this off to keep everything for a reinstall.', 'tidy-resize-images' )
);

echo '</tbody></table>';
