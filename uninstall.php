<?php
/**
 * Uninstaller.
 *
 * Runs when the plugin is deleted from the Plugins screen, not on deactivation. Deletes
 * nothing unless the "Delete all plugin data" setting is on, and never deletes the
 * backed-up originals in wp-content/uploads/tri-trash/.
 *
 * @package Tidy_Resize_Images
 * @since 0.6.0
 */

namespace Tidy_Resize_Images;

defined( 'WP_UNINSTALL_PLUGIN' ) || die();

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/includes/class-github-updater.php';

/**
 * Delete the current site's options, post meta and updater cache, if the site opted in.
 *
 * @since 0.6.0
 */
function uninstall_site(): void {
	global $wpdb;

	wp_clear_scheduled_hook( CRON_HOOK_BULK );
	wp_clear_scheduled_hook( CRON_HOOK_TRASH );

	$is_delete_data = (bool) filter_var(
		get_option( OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL, DEFAULT_DELETE_DATA_ON_UNINSTALL ),
		FILTER_VALIDATE_BOOLEAN
	);

	if ( $is_delete_data ) {
		// Keys are found by prefix so data from older versions goes too; each is then
		// deleted through the WordPress API so object caches are cleared with it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off prefix lookup at uninstall; there is no API for it.
		$meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( META_PREFIX ) . '%'
			)
		);

		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( OPTION_PREFIX ) . '%'
			)
		);
		// phpcs:enable

		foreach ( $meta_keys as $meta_key ) {
			delete_post_meta_by_key( $meta_key );
		}

		foreach ( $option_names as $option_name ) {
			delete_option( $option_name );
		}

		Github_Updater::delete_cache( basename( __DIR__ ) );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $tri_site_id ) {
		switch_to_blog( (int) $tri_site_id );
		uninstall_site();
		restore_current_blog();
	}
} else {
	uninstall_site();
}
