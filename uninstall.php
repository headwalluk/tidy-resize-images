<?php
/**
 * Uninstall routine for Tidy Resize Images.
 *
 * Runs only when the operator deletes the plugin from the Plugins screen
 * (or via `wp plugin uninstall`). Removes every option and post-meta key
 * the plugin created, and clears its scheduled cron events.
 *
 * Deliberately NOT removed: the backed-up originals under
 * `wp-content/uploads/tri-trash/`. Those are the operator's source
 * images — deleting the plugin must never destroy the one copy of a file
 * we were trusted to safeguard. Originals are purged explicitly from the
 * Trash page (or by removing the directory) before or after uninstalling.
 *
 * WordPress loads only this file during uninstall — not the plugin
 * bootstrap — so we pull in `constants.php` for the option/meta key names
 * rather than hard-coding (and risking drift from) their literals.
 *
 * @package Tidy_Resize_Images
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || die();

require_once __DIR__ . '/constants.php';

/**
 * Remove all plugin options, post meta, and scheduled events for the
 * current site.
 *
 * @since 0.6.0
 *
 * @return void
 */
function tri_uninstall_cleanup_site() {
	$options = array(
		\Tidy_Resize_Images\OPT_LIMITS_MAX_EDGE,
		\Tidy_Resize_Images\OPT_LIMITS_MAX_BYTES,
		\Tidy_Resize_Images\OPT_FORMAT_LOSSY_TARGET,
		\Tidy_Resize_Images\OPT_FORMAT_LOSSY_QUALITY,
		\Tidy_Resize_Images\OPT_FORMAT_ALPHA_TARGET,
		\Tidy_Resize_Images\OPT_FORMAT_ALPHA_QUALITY,
		\Tidy_Resize_Images\OPT_FORMAT_JPEG_QUALITY,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_DRY_RUN,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_STRIP_EXIF,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_BACKUP_ORIGINALS,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_TRASH_RETENTION_DAYS,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_EXCLUDED_MIMES,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_SR_POSTS,
		\Tidy_Resize_Images\OPT_BEHAVIOUR_SR_POSTMETA,
		\Tidy_Resize_Images\OPT_DB_VERSION,
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	$meta_keys = array(
		\Tidy_Resize_Images\META_PROTECTED,
		\Tidy_Resize_Images\META_PROCESSED_AT,
		\Tidy_Resize_Images\META_PROCESSING_LOG,
		\Tidy_Resize_Images\META_BACKUP,
		\Tidy_Resize_Images\META_CONVERSION_SKIPPED,
	);

	foreach ( $meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	wp_clear_scheduled_hook( \Tidy_Resize_Images\TRI_BULK_CRON_HOOK );
	wp_clear_scheduled_hook( \Tidy_Resize_Images\TRI_TRASH_CRON_HOOK );
}

if ( is_multisite() ) {
	$tri_site_ids = get_sites( array( 'fields' => 'ids' ) );

	foreach ( $tri_site_ids as $tri_site_id ) {
		switch_to_blog( (int) $tri_site_id );
		tri_uninstall_cleanup_site();
		restore_current_blog();
	}
} else {
	tri_uninstall_cleanup_site();
}
