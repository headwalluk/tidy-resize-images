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
			OPTION_BEHAVIOUR_EXCLUDED_FOLDERS      => DEFAULT_EXCLUDED_FOLDERS,
			OPTION_BEHAVIOUR_ABILITIES_FOLDERS     => DEFAULT_ABILITIES_FOLDERS,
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
 * Check whether an attachment's file is in an excluded folder or one of its subfolders.
 *
 * Matches as Bulk_Processor's query does: on the stored relative path, whatever its case.
 *
 * @since 2.4.0
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function is_in_excluded_folder( int $attachment_id ): bool {
	$relative_path = mb_strtolower( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
	$is_excluded   = false;

	foreach ( Plugin::instance()->get_settings()->get_array( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS ) as $folder ) {
		if ( str_starts_with( $relative_path, mb_strtolower( $folder ) . '/' ) ) {
			$is_excluded = true;
			break;
		}
	}

	return $is_excluded;
}

/**
 * Get the folders that don't exist in the uploads directory, which are probably mistyped.
 *
 * @since 2.4.0
 * @param array<int,string> $folders Paths relative to the uploads directory.
 * @return array<int,string>
 */
function get_missing_folders( array $folders ): array {
	$uploads_dir = trailingslashit( wp_get_upload_dir()['basedir'] );

	return array_values( array_filter( $folders, static fn( string $folder ): bool => ! is_dir( $uploads_dir . $folder ) ) );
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
 * Get the Trash page's search, order and page number from the request, leaving out defaults.
 *
 * @since 2.3.0
 * @return array{s?: string, order?: string, paged?: int}
 */
function get_trash_view_args(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view of the list; nothing is changed.
	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$order  = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
	$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
	// phpcs:enable

	return array_filter(
		array(
			's'     => $search,
			'order' => 'asc' === $order ? 'asc' : '',
			'paged' => $paged > 1 ? $paged : 0,
		),
		static fn( $value ) => '' !== $value && 0 !== $value
	);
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
 * Get the destination path for a processed image, numbered when the name is taken or shared.
 *
 * See docs/developers/internals.md, "File names".
 *
 * @since 2.1.2
 * @param int                 $attachment_id Attachment being processed.
 * @param string              $source_path   Its current file.
 * @param string              $target_mime   Target MIME type.
 * @param array<string,mixed> $metadata      Its current metadata.
 * @return string Absolute path, or '' when no free name was found.
 */
function get_available_final_path( int $attachment_id, string $source_path, string $target_mime, array $metadata ): string {
	$base_path    = compute_final_path( $source_path, $target_mime );
	$own_paths    = get_attachment_file_paths( $source_path, $metadata );
	$shared_paths = get_paths_used_by_others( $own_paths, $attachment_id );
	$final_path   = $base_path;

	if ( $base_path !== $source_path || ! empty( $shared_paths ) ) {
		$pathinfo   = pathinfo( $base_path );
		$own_names  = array_map( 'basename', array_diff( $own_paths, $shared_paths ) );
		$file_names = array_diff( (array) scandir( $pathinfo['dirname'] ), $own_names );
		$suffix     = 0;

		while ( $suffix <= MAX_NAME_ATTEMPTS && is_image_path_taken( $attachment_id, $final_path, $file_names ) ) {
			++$suffix;
			$final_path = sprintf( '%s/%s-%d.%s', $pathinfo['dirname'], $pathinfo['filename'], $suffix, $pathinfo['extension'] );
		}

		if ( $suffix > MAX_NAME_ATTEMPTS ) {
			$final_path = '';
		}
	}

	return $final_path;
}

/**
 * Check whether a path, or a file WordPress would name after it, belongs to another image.
 *
 * @since 2.1.2
 * @param int               $attachment_id Attachment that wants the path.
 * @param string            $path          Path to check.
 * @param array<int,string> $file_names    Names of the other files in the path's directory.
 * @return bool
 */
function is_image_path_taken( int $attachment_id, string $path, array $file_names ): bool {
	$family_pattern = sprintf( '/^%s-(\d+x\d+|scaled|rotated)\.%s$/i', preg_quote( pathinfo( $path, PATHINFO_FILENAME ), '/' ), preg_quote( pathinfo( $path, PATHINFO_EXTENSION ), '/' ) );

	return file_exists( $path )
		|| ! empty( preg_grep( $family_pattern, $file_names ) )
		|| ! empty( get_paths_used_by_others( array( $path ), $attachment_id ) );
}

/**
 * List every file an attachment owns: the main file, its sizes and the unscaled original.
 *
 * @since 2.1.2
 * @param string              $main_path Absolute path of the attached file.
 * @param array<string,mixed> $metadata  Attachment metadata.
 * @return array<int,string> Absolute paths, whether or not the files exist.
 */
function get_attachment_file_paths( string $main_path, array $metadata ): array {
	$base_dir = trailingslashit( dirname( $main_path ) );
	$names    = array_column( is_array( $metadata['sizes'] ?? null ) ? $metadata['sizes'] : array(), 'file' );
	$names[]  = $metadata['original_image'] ?? '';
	$paths    = array( $main_path );

	foreach ( $names as $name ) {
		if ( is_string( $name ) && '' !== $name ) {
			$paths[] = $base_dir . $name;
		}
	}

	return array_values( array_unique( $paths ) );
}

/**
 * Find which paths other attachments use, as a main file, a size or an unscaled original.
 *
 * Matches the records, so a file missing from the disk counts. If the lookup fails, every path
 * is returned, so callers leave the files alone.
 *
 * @since 2.1.2
 * @param array<int,string> $paths         Absolute paths.
 * @param int               $attachment_id Attachment to leave out.
 * @return array<int,string> The paths in use.
 */
function get_paths_used_by_others( array $paths, int $attachment_id ): array {
	global $wpdb;

	$used_paths = array();

	if ( ! empty( $paths ) ) {
		$attached_patterns = array();
		$metadata_patterns = array();

		foreach ( array_unique( array_map( 'basename', $paths ) ) as $name ) {
			$attached_patterns[] = '%' . $wpdb->esc_like( $name );
			// Serialised metadata has a double quote after each file name.
			$metadata_patterns[] = '%' . $wpdb->esc_like( $name . '"' ) . '%';
		}

		$name_clause = implode( ' OR ', array_fill( 0, count( $attached_patterns ), 'pm.meta_value LIKE %s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks up post meta by value, which has no API; a cached answer could be stale.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The interpolated parts are lists of %s placeholders, filled from the array of replacements.
		$other_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
				WHERE pm.post_id <> %d
				AND (
					( pm.meta_key = '_wp_attached_file' AND ( {$name_clause} ) )
					OR ( pm.meta_key = '_wp_attachment_metadata' AND ( {$name_clause} ) )
				)",
				array_merge( array( $attachment_id ), $attached_patterns, $metadata_patterns )
			)
		);
		// phpcs:enable

		if ( '' !== $wpdb->last_error ) {
			log_error( sprintf( 'Could not check which files other attachments use, so they are treated as in use. %s', $wpdb->last_error ) );
			$used_paths = $paths;
		} else {
			$other_paths = array();

			foreach ( $other_ids as $other_id ) {
				$other_file  = (string) get_attached_file( (int) $other_id, true );
				$other_meta  = wp_get_attachment_metadata( (int) $other_id, true );
				$other_paths = array_merge( $other_paths, get_attachment_file_paths( $other_file, is_array( $other_meta ) ? $other_meta : array() ) );
			}

			// The query ignores case and directory; comparing whole paths settles both.
			$used_paths = array_diff( $paths, exclude_paths( $paths, $other_paths ) );
		}
	}

	return array_values( array_unique( $used_paths ) );
}

/**
 * Remove paths from a list, treating different spellings of one path as the same.
 *
 * @since 2.1.2
 * @param array<int,string> $paths          Absolute paths.
 * @param array<int,string> $excluded_paths Absolute paths to take out.
 * @return array<int,string>
 */
function exclude_paths( array $paths, array $excluded_paths ): array {
	$excluded_keys = array_map( __NAMESPACE__ . '\\get_path_key', $excluded_paths );

	return array_values( array_filter( $paths, static fn( string $path ): bool => ! in_array( get_path_key( $path ), $excluded_keys, true ) ) );
}

/**
 * Get one spelling for a path, with symlinks, `.` and doubled slashes in its directory resolved.
 *
 * @since 2.1.2
 * @param string $path Absolute path; the file needn't exist.
 * @return string
 */
function get_path_key( string $path ): string {
	$directory      = dirname( $path );
	$real_directory = realpath( $directory );

	return ( false === $real_directory ? wp_normalize_path( $directory ) : $real_directory ) . '/' . basename( $path );
}

/**
 * Move a file into place; unless replacing, only when nothing has the name at that moment.
 *
 * The file takes its permissions from the target directory, as WordPress's own uploads do.
 *
 * @since 2.1.2
 * @param string $source_path  Absolute path of the finished file.
 * @param string $target_path  Absolute path to move it to.
 * @param bool   $is_replacing True when the target is the attachment's own file.
 * @return bool
 */
function publish_file( string $source_path, string $target_path, bool $is_replacing ): bool {
	$is_published = false;
	$is_ready     = $is_replacing;

	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Both paths are under uploads/, WP_Filesystem has no exclusive create, and callers report a failure.
	if ( ! $is_replacing ) {
		// Mode 'x' fails if the file exists, so an empty file claims the name for the rename.
		$handle   = @fopen( $target_path, 'x' );
		$is_ready = false !== $handle;

		if ( $is_ready ) {
			fclose( $handle );
		}
	}

	if ( $is_ready ) {
		$directory_mode = @fileperms( dirname( $target_path ) );

		// A temp file made in /tmp is world-writable, because WordPress copies its directory's mode.
		if ( false === $directory_mode || ! @chmod( $source_path, $directory_mode & 0666 ) ) {
			log_error( sprintf( 'Could not set the permissions of %s before moving it to %s.', $source_path, $target_path ) );
		}

		$is_published = @rename( $source_path, $target_path );

		if ( ! $is_published && ! $is_replacing ) {
			wp_delete_file( $target_path );
		}
	}
	// phpcs:enable

	return $is_published;
}

/**
 * Take the site-wide lock that keeps two requests from changing image files at once.
 *
 * Waits up to FILE_LOCK_TIMEOUT seconds. The database drops the lock if the request dies.
 *
 * @since 2.1.2
 * @return string Why the lock could not be taken, or '' when it was.
 */
function acquire_file_lock(): string {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database lock has no API, and caching it would defeat it.
	$lock_result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', get_file_lock_name(), FILE_LOCK_TIMEOUT ) );
	$error       = '';

	if ( '0' === (string) $lock_result ) {
		$error = sprintf( 'Another request was still changing images after %d seconds.', FILE_LOCK_TIMEOUT );
	} elseif ( '1' !== (string) $lock_result ) {
		$error = trim( 'The database could not provide a lock. ' . $wpdb->last_error );
	} else {
		// Locked.
	}

	return $error;
}

/**
 * Check this request still holds the lock, and take it again if a database reconnect lost it.
 *
 * @since 2.1.2
 * @return string Why the lock could not be taken, or '' when it is held.
 */
function renew_file_lock(): string {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database lock has no API.
	$is_held = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK( %s ) = CONNECTION_ID()', get_file_lock_name() ) );

	return $is_held ? '' : acquire_file_lock();
}

/**
 * Release the lock taken by acquire_file_lock().
 *
 * @since 2.1.2
 */
function release_file_lock(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database lock has no API.
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', get_file_lock_name() ) );
}

/**
 * Get the lock's name: unique to this site on the database server, and under MySQL's 64 characters.
 *
 * @since 2.1.2
 * @return string
 */
function get_file_lock_name(): string {
	global $wpdb;

	return 'tri_files_' . md5( DB_NAME . $wpdb->prefix );
}

/**
 * Map a MIME type to its file extension; '' for types the plugin doesn't write.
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
 * Delete an attachment's files, except those to keep and those another attachment uses.
 *
 * @since 2.1.2
 * @param int                 $attachment_id Attachment that owns the files.
 * @param string              $main_path     Absolute path of its main file.
 * @param array<string,mixed> $metadata      Metadata listing its sizes.
 * @param array<int,string>   $keep_paths    Absolute paths to leave alone.
 */
function delete_attachment_files( int $attachment_id, string $main_path, array $metadata, array $keep_paths ): void {
	$paths = exclude_paths( get_attachment_file_paths( $main_path, $metadata ), $keep_paths );

	foreach ( array_diff( $paths, get_paths_used_by_others( $paths, $attachment_id ) ) as $path ) {
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}

/**
 * Cron callback: process the next CRON_BATCH_SIZE candidates, honouring the dry-run setting.
 *
 * Carries on from the last run and starts again at the end, so images that are examined but never
 * marked processed can't hold up the rest.
 *
 * @since 0.1.0
 *
 * @return void
 */
function run_bulk_cron(): void {
	$dry_run = Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_DRY_RUN );

	$cursor = absint( get_option( OPTION_BULK_CURSOR, 0 ) );
	$result = Plugin::instance()->get_bulk_processor()->run_batch( $cursor, CRON_BATCH_SIZE, $dry_run );

	if ( 'busy' === ( end( $result['log'] )['reason'] ?? '' ) ) {
		// Try the same image again next time.
		$next_cursor = max( $cursor, (int) $result['last_cursor'] );
	} else {
		$next_cursor = $result['done'] ? 0 : (int) $result['last_cursor'];
	}

	update_option( OPTION_BULK_CURSOR, $next_cursor, false );
}

/**
 * Cron callback: purge backups past the retention setting, whatever the dry-run setting says.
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
