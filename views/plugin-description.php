<?php
/**
 * Plugin Description Template
 *
 * Printed by Github_Updater in the "View details" panel, which allows only basic HTML.
 *
 * @package Tidy_Resize_Images
 * @since 2.3.0
 */

namespace Tidy_Resize_Images;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

$tri_docs_url = 'https://github.com/' . UPDATER_GITHUB_REPO . '/tree/main/docs';

printf(
	'<p>%s</p>',
	esc_html(
		sprintf(
			/* translators: %s: the plugin's name, Tidy Resize Images */
			__( '%s keeps the Media Library lean. It shrinks images that are too large, converts unsuitable formats and recompresses bloated files, both for new uploads and for everything already in the library. Every original is backed up first, so any change can be undone.', 'tidy-resize-images' ),
			PLUGIN_NAME
		)
	)
);

printf( '<h4>%s</h4>', esc_html__( 'What it does', 'tidy-resize-images' ) );

$tri_features = array(
	sprintf(
		/* translators: %d: number of pixels */
		__( 'Resizes images so the longest edge is no more than %d pixels. You can change the limit.', 'tidy-resize-images' ),
		DEFAULT_MAX_EDGE
	),
	__( 'Converts PNG, JPEG, HEIC and static GIF images to WebP, or to AVIF where the server supports it.', 'tidy-resize-images' ),
	__( 'Never makes a file bigger. If the new file would be larger, it is thrown away and the original stays.', 'tidy-resize-images' ),
	__( 'Updates the links in your posts and post meta when a file is renamed, including page builder content.', 'tidy-resize-images' ),
	__( 'Restores any original from the Trash page while its backup is kept.', 'tidy-resize-images' ),
	__( 'Leaves an image alone when you mark it "do not touch".', 'tidy-resize-images' ),
	__( 'Leaves whole upload folders out of bulk runs, the daily job and new uploads, if you list them in the settings.', 'tidy-resize-images' ),
	__( 'Includes WP-CLI commands for everything the admin screens do.', 'tidy-resize-images' ),
);

echo '<ul>';
foreach ( $tri_features as $tri_feature ) {
	printf( '<li>%s</li>', esc_html( $tri_feature ) );
}
echo '</ul>';

printf( '<h4>%s</h4>', esc_html__( 'Before you start', 'tidy-resize-images' ) );

$tri_warnings = array(
	__( 'New uploads are processed as they arrive, and a daily job works through existing images. To see what would change first, turn on dry run in the settings.', 'tidy-resize-images' ),
	__( 'Mark logos and brand artwork "do not touch" before a bulk run.', 'tidy-resize-images' ),
	__( 'Links stored outside posts and post meta are not updated. An image used only in a theme or plugin setting, such as a default sharing image, should be marked "do not touch" too.', 'tidy-resize-images' ),
	sprintf(
		/* translators: %d: number of days */
		_n( 'Backups are deleted after %d day, unless you change the setting.', 'Backups are deleted after %d days, unless you change the setting.', DEFAULT_TRASH_RETENTION_DAYS, 'tidy-resize-images' ),
		DEFAULT_TRASH_RETENTION_DAYS
	),
	__( 'Turn off other image optimizers, so images are not processed twice.', 'tidy-resize-images' ),
);

echo '<ul>';
foreach ( $tri_warnings as $tri_warning ) {
	printf( '<li>%s</li>', esc_html( $tri_warning ) );
}
echo '</ul>';

printf( '<p><a href="%s">%s</a></p>', esc_url( $tri_docs_url ), esc_html__( 'Read the documentation', 'tidy-resize-images' ) );
