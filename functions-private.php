<?php
/**
 * Helper functions private to the plugin.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Get every setting's default, keyed by option name.
 *
 * @since 2.0.0
 * @return array<string,mixed>
 */
function get_default_settings(): array {
	static $default_settings = null;

	if ( null === $default_settings ) {
		$default_settings = array(
			OPTION_LIMITS_MAX_EDGE                 => DEFAULT_MAX_EDGE,
			OPTION_LIMITS_MAX_BYTES                => DEFAULT_MAX_BYTES,
			OPTION_FORMAT_LOSSY_TARGET             => DEFAULT_LOSSY_TARGET,
			OPTION_FORMAT_LOSSY_QUALITY            => DEFAULT_LOSSY_QUALITY,
			OPTION_FORMAT_ALPHA_TARGET             => DEFAULT_ALPHA_TARGET,
			OPTION_FORMAT_ALPHA_QUALITY            => DEFAULT_ALPHA_QUALITY,
			OPTION_FORMAT_JPEG_QUALITY             => DEFAULT_JPEG_QUALITY,
			OPTION_BEHAVIOUR_DRY_RUN               => DEFAULT_DRY_RUN,
			OPTION_BEHAVIOUR_STRIP_EXIF            => DEFAULT_STRIP_EXIF,
			OPTION_BEHAVIOUR_BACKUP_ORIGINALS      => DEFAULT_BACKUP_ORIGINALS,
			OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS  => DEFAULT_TRASH_RETENTION_DAYS,
			OPTION_BEHAVIOUR_EXCLUDED_MIMES        => DEFAULT_EXCLUDED_MIMES,
			OPTION_BEHAVIOUR_SR_POSTS              => DEFAULT_SR_POSTS,
			OPTION_BEHAVIOUR_SR_POSTMETA           => DEFAULT_SR_POSTMETA,
			OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL => DEFAULT_DELETE_DATA_ON_UNINSTALL,
			OPTION_BEHAVIOUR_ABILITIES_ENABLED     => DEFAULT_ABILITIES_ENABLED,
			OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX   => DEFAULT_ABILITIES_BATCH_MAX,
		);
	}

	return $default_settings;
}

/**
 * Write every missing setting's default and record the plugin version.
 *
 * @since 2.0.0
 */
function write_default_settings(): void {
	foreach ( get_default_settings() as $key => $value ) {
		if ( false === get_option( $key ) ) {
			add_option( $key, $value );
		}
	}

	update_option( OPTION_VERSION, TRI_PLUGIN_VERSION );
}

/**
 * Log routine flow tracing; written only when WP_DEBUG is on.
 *
 * @since 2.0.0
 * @param string $message Message to log.
 */
function log( string $message ): void {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		error_log( __NAMESPACE__ . ': ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Flow tracing under WP_DEBUG only.
	}
}

/**
 * Log a failure; always written, whatever WP_DEBUG says.
 *
 * @since 2.0.0
 * @param string $message Message to log.
 */
function log_error( string $message ): void {
	error_log( __NAMESPACE__ . ' [error]: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Failures log unconditionally.
}

/**
 * Check the nonce posted with a form.
 *
 * A namespaced function rather than a method, so phpcs.xml can declare it to the
 * NonceVerification sniff.
 *
 * @since 2.0.0
 * @param string $action Nonce action name.
 * @param string $field  POST field holding the nonce.
 * @return bool True when a valid nonce for $action was posted.
 */
function verify_page_nonce( string $action, string $field = '_wpnonce' ): bool {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised on the same line.
	$nonce = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';

	return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
}

/**
 * Check the nonce on an admin action link; the GET counterpart of verify_page_nonce().
 *
 * @since 2.0.0
 * @param string $action Nonce action name.
 * @return bool True when a valid nonce for $action was supplied.
 */
function verify_admin_action_nonce( string $action ): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised on the same line.
	$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

	return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
}

/**
 * Hash the processing rules that change encoded output, so Skip_Memo can tell when a memo is stale.
 *
 * Leaves out excluded_mimes, which decides whether an image is processed, not how it is encoded.
 * See docs/developers/internals.md, "Skip memo".
 *
 * @since 0.1.0
 * @param array<string,mixed> $rules Processing rules, as Settings::get_processing_rules() returns them.
 * @return string SHA-1 hex digest.
 */
function get_rules_hash( array $rules ): string {
	$relevant = array(
		'max_edge'      => (int) ( $rules['max_edge'] ?? 0 ),
		'lossy_target'  => (string) ( $rules['lossy_target'] ?? '' ),
		'lossy_quality' => (int) ( $rules['lossy_quality'] ?? 0 ),
		'alpha_target'  => (string) ( $rules['alpha_target'] ?? '' ),
		'alpha_quality' => (int) ( $rules['alpha_quality'] ?? 0 ),
		'jpeg_quality'  => (int) ( $rules['jpeg_quality'] ?? 0 ),
		'strip_exif'    => (bool) ( $rules['strip_exif'] ?? false ),
	);

	return sha1( (string) wp_json_encode( $relevant ) );
}

/**
 * Check whether an attachment is marked do-not-touch; unrecognised values count as protected.
 *
 * @since 2.0.0
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function is_attachment_protected( int $attachment_id ): bool {
	$value = get_post_meta( $attachment_id, META_PROTECTED, true );

	return ! is_scalar( $value ) || ! in_array( strtolower( trim( (string) $value ) ), UNPROTECTED_META_VALUES, true );
}

/**
 * Check whether a value is an image attachment post.
 *
 * @since 2.0.0
 * @param mixed $post Value to check.
 * @return bool
 */
function is_image_attachment( mixed $post ): bool {
	return $post instanceof \WP_Post
		&& 'attachment' === $post->post_type
		&& str_starts_with( (string) $post->post_mime_type, 'image/' );
}

/**
 * Get the URL of a plugin asset, forced to https on an https request.
 *
 * The plugins_url() scheme comes from siteurl, so behind a TLS-terminating proxy that doesn't
 * set HTTPS it returns http URLs, which browsers block as mixed content.
 *
 * @since 2.0.0
 * @param string $relative_path Path from the plugin root, e.g. 'assets/admin/tri-admin.js'.
 * @return string
 */
function get_asset_url( string $relative_path ): string {
	$url = plugins_url( $relative_path, TRI_PLUGIN_FILE );

	return is_ssl() ? set_url_scheme( $url, 'https' ) : $url;
}

/**
 * Get an attachment's file size in bytes, from its metadata or else from the file.
 *
 * @since 2.1.0
 * @param int                 $attachment_id Attachment post ID.
 * @param array<string,mixed> $metadata      The attachment's metadata, if already loaded.
 * @return int 0 when the file is missing.
 */
function get_attachment_bytes( int $attachment_id, array $metadata = array() ): int {
	$bytes = (int) ( $metadata['filesize'] ?? 0 );

	if ( 0 === $bytes ) {
		$file      = (string) get_attached_file( $attachment_id );
		$file_size = '' !== $file && file_exists( $file ) ? filesize( $file ) : false;
		$bytes     = is_int( $file_size ) ? $file_size : 0;
	}

	return $bytes;
}

/**
 * Register a deprecated script and style handle as an alias that loads the current one.
 *
 * @since 2.0.0
 * @param string $deprecated_handle Old handle.
 * @param string $handle            Current handle.
 */
function register_handle_alias( string $deprecated_handle, string $handle ): void {
	wp_register_script( $deprecated_handle, false, array( $handle ), TRI_PLUGIN_VERSION, true );
	wp_register_style( $deprecated_handle, false, array( $handle ), TRI_PLUGIN_VERSION );
}

/**
 * Read a stored date as a Unix timestamp: a timestamp, or the formatted string 1.x stored.
 *
 * @since 2.0.0
 * @param mixed $value Stored date.
 * @return ?int The timestamp, or null when the value isn't a date.
 */
function parse_stored_time( mixed $value ): ?int {
	$timestamp = null;

	if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
		$timestamp = (int) $value;
	} elseif ( is_string( $value ) && '' !== $value ) {
		$parsed    = \DateTime::createFromFormat( STORED_TIME_FORMAT_1X, $value, wp_timezone() );
		$timestamp = false === $parsed ? null : $parsed->getTimestamp();
	} else {
		// Not a date.
	}

	return $timestamp;
}

/**
 * Format a stored date as ISO 8601 in UTC, for the abilities; null when it isn't a date.
 *
 * @since 2.1.0
 * @param mixed $value Stored date.
 * @return ?string
 */
function format_iso8601( mixed $value ): ?string {
	$timestamp = parse_stored_time( $value );

	return is_null( $timestamp ) ? null : gmdate( 'c', $timestamp );
}

/**
 * Format a stored date for display; an unreadable value is shown as stored.
 *
 * @since 2.0.0
 * @param mixed  $value  Stored date.
 * @param string $format Date format; the site's date and time formats when empty.
 * @return string
 */
function format_stored_time( mixed $value, string $format = '' ): string {
	$timestamp = parse_stored_time( $value );

	if ( '' === $format ) {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	}

	return is_null( $timestamp ) ? ( is_scalar( $value ) ? (string) $value : '' ) : (string) wp_date( $format, $timestamp );
}

/**
 * Swap a source path's extension to match the target MIME; unchanged when it already does.
 *
 * Says nothing about whether the path is free; see get_available_final_path().
 *
 * @since 0.2.0
 *
 * @param string $source_path Current attached-file path.
 * @param string $target_mime Target MIME type.
 *
 * @return string
 */
function compute_final_path( string $source_path, string $target_mime ): string {
	$target_extension  = mime_to_extension( $target_mime );
	$pathinfo          = pathinfo( $source_path );
	$current_extension = strtolower( $pathinfo['extension'] ?? '' );
	$is_same_extension = $current_extension === $target_extension
		|| ( 'jpg' === $target_extension && 'jpeg' === $current_extension );

	return '' === $target_extension || $is_same_extension
		? $source_path
		: $pathinfo['dirname'] . '/' . $pathinfo['filename'] . '.' . $target_extension;
}

/**
 * Get the destination path for a processed image, numbered when another image has the name.
 *
 * See docs/developers/internals.md, "File names".
 *
 * @since 2.1.2
 * @param int                 $attachment_id Attachment being processed.
 * @param string              $source_path   Its current file.
 * @param string              $target_mime   Target MIME type.
 * @param array<string,mixed> $metadata      Its current metadata; its own size files don't count as taken.
 * @return string
 */
function get_available_final_path( int $attachment_id, string $source_path, string $target_mime, array $metadata ): string {
	$base_path  = compute_final_path( $source_path, $target_mime );
	$final_path = $base_path;

	if ( $base_path !== $source_path ) {
		$pathinfo   = pathinfo( $base_path );
		$own_sizes  = array_column( is_array( $metadata['sizes'] ?? null ) ? $metadata['sizes'] : array(), 'file' );
		$file_names = array_diff( (array) scandir( $pathinfo['dirname'] ), $own_sizes );
		$suffix     = 0;

		while ( is_image_path_taken( $attachment_id, $final_path, $file_names ) ) {
			++$suffix;
			$final_path = sprintf( '%s/%s-%d.%s', $pathinfo['dirname'], $pathinfo['filename'], $suffix, $pathinfo['extension'] );
		}
	}

	return $final_path;
}

/**
 * Check whether a path, or a size file WordPress would name after it, belongs to another image.
 *
 * @since 2.1.2
 * @param int               $attachment_id Attachment that wants the path.
 * @param string            $path          Path to check.
 * @param array<int,string> $file_names    Names of the other files in the path's directory.
 * @return bool
 */
function is_image_path_taken( int $attachment_id, string $path, array $file_names ): bool {
	$size_pattern = sprintf( '/^%s-\d+x\d+\.%s$/i', preg_quote( pathinfo( $path, PATHINFO_FILENAME ), '/' ), preg_quote( pathinfo( $path, PATHINFO_EXTENSION ), '/' ) );

	return file_exists( $path )
		|| ! empty( preg_grep( $size_pattern, $file_names ) )
		|| is_file_used_by_another_attachment( $path, $attachment_id );
}

/**
 * Check whether another attachment's attached file is this path, whether or not the file exists.
 *
 * @since 2.1.2
 * @param string $path          Absolute path.
 * @param int    $attachment_id Attachment to leave out.
 * @return bool
 */
function is_file_used_by_another_attachment( string $path, int $attachment_id ): bool {
	global $wpdb;

	// BINARY: the column's collation ignores case, but file names don't.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks up post meta by value, which has no API; a cached answer could be stale.
	$other_id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND BINARY meta_value = %s AND post_id <> %d LIMIT 1",
			_wp_relative_upload_path( $path ),
			$attachment_id
		)
	);

	return ! is_null( $other_id );
}

/**
 * Map a MIME type to the file extension we use on disk.
 *
 * Returns an empty string for MIMEs we don't write — callers fall back
 * to leaving the path unchanged.
 *
 * @since 0.5.0
 *
 * @param string $mime e.g. 'image/webp'.
 *
 * @return string e.g. 'webp', or '' if unmapped.
 */
function mime_to_extension( string $mime ): string {
	$ext_map = array(
		MIME_JPEG => 'jpg',
		MIME_PNG  => 'png',
		MIME_WEBP => 'webp',
		MIME_AVIF => 'avif',
		MIME_GIF  => 'gif',
	);

	return (string) ( $ext_map[ $mime ] ?? '' );
}

/**
 * Delete WP-generated intermediate-size files referenced by a metadata
 * array, plus the WP-core `original_image` (the unscaled rotation kept
 * by `big_image_size_threshold`) when present.
 *
 * Used before regenerating intermediates after a source-file swap — the
 * old sub-sizes were derived from the previous source (potentially wrong
 * format and/or dimensions) and are now stale.
 *
 * @since 0.2.0
 *
 * @param string               $source_path Current source file path
 *                                          (provides the intermediates' directory).
 * @param array<string, mixed> $metadata    WP-generated metadata.
 *
 * @return void
 */
function delete_intermediate_files( string $source_path, array $metadata ): void {
	$base_dir = trailingslashit( dirname( $source_path ) );

	if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
		foreach ( $metadata['sizes'] as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$intermediate = $base_dir . $size['file'];

				if ( file_exists( $intermediate ) ) {
					wp_delete_file( $intermediate );
				}
			}
		}
	}

	if ( ! empty( $metadata['original_image'] ) ) {
		$original_image = $base_dir . $metadata['original_image'];

		if ( file_exists( $original_image ) ) {
			wp_delete_file( $original_image );
		}
	}
}

/**
 * Cron callback: process a small batch of attachments.
 *
 * Called daily by WordPress's cron system (registered in the entry-point
 * file's activation hook). Bounded by CRON_BATCH_SIZE so a single
 * tick can't run away with server resources — large libraries process
 * incrementally over many days.
 *
 * Honours the operator's dry-run setting: if dry-run is on, the cron
 * runs without mutating. The expectation is that operators turn off
 * dry-run when they're ready for the cron to do real work.
 *
 * @since 0.1.0
 *
 * @return void
 */
function run_bulk_cron(): void {
	$dry_run = Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_DRY_RUN );

	$bulk_processor = Plugin::instance()->get_bulk_processor();
	$bulk_processor->run_batch( 0, CRON_BATCH_SIZE, $dry_run );
}

/**
 * Cron callback: purge trash backups past their retention window.
 *
 * Reads the operator's trash-retention setting (in days). A value of 0
 * means "keep originals forever" and the callback is a no-op. Scheduled
 * daily alongside the bulk cron in the entry-point activation hook.
 *
 * Unlike the bulk cron this ignores the dry-run setting: dry-run governs
 * image *mutation*, and deleting an aged backup is not an image
 * mutation. Operators disable auto-purge by setting the retention to 0,
 * not by leaving dry-run on.
 *
 * @since 0.6.0
 *
 * @return void
 */
function run_trash_retention_cron(): void {
	$retention = Plugin::instance()->get_settings()->get_int( OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS );

	Plugin::instance()->get_trash_manager()->purge_expired( $retention, false );
}

/**
 * Get the subset of CONFLICTING_PLUGINS that are currently active.
 *
 * Result is memoised on a global for the duration of the request, since
 * the active-plugin list is stable within a single page load.
 *
 * @since 0.1.0
 *
 * @return array<string, string> plugin_path => display_name
 */
function get_active_conflicts(): array {
	global $tri_active_conflicting_plugins;

	if ( is_null( $tri_active_conflicting_plugins ) ) {
		$tri_active_conflicting_plugins = array();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( CONFLICTING_PLUGINS as $plugin_path => $plugin_name ) {
			if ( is_plugin_active( $plugin_path ) ) {
				$tri_active_conflicting_plugins[ $plugin_path ] = $plugin_name;
			}
		}
	}

	return $tri_active_conflicting_plugins;
}
