<?php
/**
 * Plugin Name:       Tidy Resize Images
 * Plugin URI:        https://headwall-hosting.com/plugins/tidy-resize-images/
 * Description:       Keep the WordPress Media Library lean. Resize oversized uploads, convert unsuitable formats, and recompress bloated files — with originals safely backed up to a Trash directory, dry-run preview, and full WP-CLI control.
 * Version:           2.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Paul Faulkner
 * Author URI:        https://headwall-hosting.com/a-web-guys-blog/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tidy-resize-images
 * Domain Path:       /languages
 *
 * @package Tidy_Resize_Images
 */

defined( 'ABSPATH' ) || die();

define( 'TRI_PLUGIN_FILE', __FILE__ );
define( 'TRI_PLUGIN_VERSION', '2.1.0' );
define( 'TRI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TRI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once TRI_PLUGIN_DIR . 'constants.php';
require_once TRI_PLUGIN_DIR . 'functions-private.php';
require_once TRI_PLUGIN_DIR . 'includes/class-plugin.php';
require_once TRI_PLUGIN_DIR . 'includes/class-admin-hooks.php';
require_once TRI_PLUGIN_DIR . 'includes/class-settings.php';
require_once TRI_PLUGIN_DIR . 'includes/class-capabilities.php';
require_once TRI_PLUGIN_DIR . 'includes/class-image-library.php';
require_once TRI_PLUGIN_DIR . 'includes/class-image-processor.php';
require_once TRI_PLUGIN_DIR . 'includes/class-skip-memo.php';
require_once TRI_PLUGIN_DIR . 'includes/class-trash-manager.php';
require_once TRI_PLUGIN_DIR . 'includes/class-search-replace.php';
require_once TRI_PLUGIN_DIR . 'includes/class-attachment-processor.php';
require_once TRI_PLUGIN_DIR . 'includes/class-upload-handler.php';
require_once TRI_PLUGIN_DIR . 'includes/class-bulk-processor.php';
require_once TRI_PLUGIN_DIR . 'includes/class-media-library-hooks.php';
require_once TRI_PLUGIN_DIR . 'includes/class-image-finder.php';
require_once TRI_PLUGIN_DIR . 'includes/class-abilities.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once TRI_PLUGIN_DIR . 'includes/class-cli.php';
	require_once TRI_PLUGIN_DIR . 'includes/class-cli-trash.php';
	require_once TRI_PLUGIN_DIR . 'includes/class-cli-settings.php';
	WP_CLI::add_command( 'tidy-images', 'Tidy_Resize_Images\\CLI' );
	WP_CLI::add_command( 'tidy-images trash', 'Tidy_Resize_Images\\CLI_Trash' );
	WP_CLI::add_command( 'tidy-images settings', 'Tidy_Resize_Images\\CLI_Settings' );
}

// GitHub updates: admin, cron and WP-CLI only.
if ( is_admin() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	require_once TRI_PLUGIN_DIR . 'includes/class-github-updater.php';
	new Tidy_Resize_Images\Github_Updater( TRI_PLUGIN_FILE, Tidy_Resize_Images\UPDATER_GITHUB_REPO, TRI_PLUGIN_VERSION, 'tri_updater_enabled' );
}

/**
 * Write default settings and schedule the daily cron events.
 *
 * Activation doesn't fire for must-use installs; Plugin::check_first_run() covers those.
 *
 * @since 0.1.0
 */
function tri_plugin_activate(): void {
	Tidy_Resize_Images\write_default_settings();

	foreach ( array( Tidy_Resize_Images\CRON_HOOK_BULK, Tidy_Resize_Images\CRON_HOOK_TRASH ) as $tri_cron_hook ) {
		if ( ! wp_next_scheduled( $tri_cron_hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, Tidy_Resize_Images\CRON_RECURRENCE, $tri_cron_hook );
		}
	}
}

/**
 * Clear the scheduled cron events.
 *
 * @since 0.1.0
 */
function tri_plugin_deactivate(): void {
	wp_clear_scheduled_hook( Tidy_Resize_Images\CRON_HOOK_BULK );
	wp_clear_scheduled_hook( Tidy_Resize_Images\CRON_HOOK_TRASH );
}

register_activation_hook( __FILE__, 'tri_plugin_activate' );
register_deactivation_hook( __FILE__, 'tri_plugin_deactivate' );

/**
 * Start the plugin.
 *
 * @since 0.1.0
 */
function tri_plugin_run(): void {
	Tidy_Resize_Images\Plugin::instance()->run();
}
tri_plugin_run();
