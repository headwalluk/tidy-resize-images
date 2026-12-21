<?php
/**
 * Plugin constants.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Product name, passed into admin text untranslated.
 *
 * @since 2.0.0
 */
const PLUGIN_NAME = 'Tidy Resize Images';

/**
 * Shorter names: the admin menu label, and the name used inside sentences.
 *
 * @since 2.0.0
 */
const PLUGIN_MENU_NAME  = 'Tidy Images';
const PLUGIN_SHORT_NAME = 'Tidy';

/**
 * Admin pages.
 *
 * @since 0.1.0
 */
const ADMIN_MENU_SLUG  = 'tidy-resize-images';
const ADMIN_CAPABILITY = 'manage_options';

/**
 * GitHub repository the updater checks for releases.
 *
 * @since 2.0.0
 */
const UPDATER_GITHUB_REPO = 'headwalluk/tidy-resize-images';

/**
 * Seconds to wait for another request to finish changing image files.
 *
 * @since 2.1.2
 */
const FILE_LOCK_TIMEOUT = 30;

/**
 * Times to pick another file name when one is taken between the check and the move.
 *
 * @since 2.1.2
 */
const MAX_PUBLISH_ATTEMPTS = 3;

/**
 * Highest number tried when looking for a free file name.
 *
 * @since 2.1.2
 */
const MAX_NAME_ATTEMPTS = 500;

/**
 * Prefixes every option and post meta key carries; uninstall.php finds data by them.
 *
 * @since 2.0.0
 */
const OPTION_PREFIX = 'tri_';
const META_PREFIX   = '_tri_';

/**
 * Settings options, and the Settings API group they are registered in.
 *
 * @since 0.1.0
 */
const SETTINGS_GROUP                         = 'tri_options';
const OPTION_LIMITS_MAX_EDGE                 = 'tri_limits_max_edge';
const OPTION_LIMITS_MAX_BYTES                = 'tri_limits_max_bytes';
const OPTION_FORMAT_LOSSY_TARGET             = 'tri_format_lossy_target';
const OPTION_FORMAT_LOSSY_QUALITY            = 'tri_format_lossy_quality';
const OPTION_FORMAT_ALPHA_TARGET             = 'tri_format_alpha_target';
const OPTION_FORMAT_ALPHA_QUALITY            = 'tri_format_alpha_quality';
const OPTION_FORMAT_JPEG_QUALITY             = 'tri_format_jpeg_quality';
const OPTION_BEHAVIOUR_DRY_RUN               = 'tri_behaviour_dry_run';
const OPTION_BEHAVIOUR_STRIP_EXIF            = 'tri_behaviour_strip_exif';
const OPTION_BEHAVIOUR_BACKUP_ORIGINALS      = 'tri_behaviour_backup_originals';
const OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS  = 'tri_behaviour_trash_retention_days';
const OPTION_BEHAVIOUR_EXCLUDED_MIMES        = 'tri_behaviour_excluded_mimes';
const OPTION_BEHAVIOUR_SR_POSTS              = 'tri_behaviour_sr_posts';
const OPTION_BEHAVIOUR_SR_POSTMETA           = 'tri_behaviour_sr_postmeta';
const OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL = 'tri_behaviour_delete_data_on_uninstall';
const OPTION_BEHAVIOUR_ABILITIES_ENABLED     = 'tri_behaviour_abilities_enabled';
const OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX   = 'tri_behaviour_abilities_batch_max';
const OPTION_BEHAVIOUR_EXCLUDED_FOLDERS      = 'tri_behaviour_excluded_folders';
const OPTION_BEHAVIOUR_ABILITIES_FOLDERS     = 'tri_behaviour_abilities_excluded_folders';

/**
 * Internal state options, read and written directly rather than through Settings.
 *
 * @since 2.0.0
 */
const OPTION_VERSION     = 'tri_version';
const OPTION_BULK_CURSOR = 'tri_bulk_cursor';

/**
 * Post meta keys on attachments.
 *
 * @since 0.1.0
 */
const META_PROTECTED          = '_tri_protected';
const META_PROCESSED_AT       = '_tri_processed_at';
const META_PROCESSING_LOG     = '_tri_processing_log';
const META_BACKUP             = '_tri_backup';
const META_CONVERSION_SKIPPED = '_tri_conversion_skipped';
const META_FAILED_AT          = '_tri_failed_at';

/**
 * Media Library list column key, bulk action slugs, and the query args that carry a bulk result.
 *
 * @since 2.0.0
 */
const MEDIA_COLUMN_KEY      = 'tri_tidy';
const BULK_ACTION_PROTECT   = 'tri_protect';
const BULK_ACTION_UNPROTECT = 'tri_unprotect';
const QUERY_ARG_BULK_ACTION = 'tri_bulk';
const QUERY_ARG_BULK_COUNT  = 'tri_count';

/**
 * Abilities API: category, ability names, capability and per-call bounds.
 *
 * Ability names and their input and output fields are public contracts.
 *
 * @since 2.1.0
 */
const ABILITY_CATEGORY              = 'tidy-resize-images';
const ABILITY_GET_CAPABILITIES      = 'tidy-resize-images/get-capabilities';
const ABILITY_GET_CONFIGURATION     = 'tidy-resize-images/get-configuration';
const ABILITY_FIND_IMAGES           = 'tidy-resize-images/find-images';
const ABILITY_GET_IMAGE_STATUS      = 'tidy-resize-images/get-image-status';
const ABILITY_PLAN_IMAGES           = 'tidy-resize-images/plan-images';
const ABILITY_PROCESS_IMAGES        = 'tidy-resize-images/process-images';
const ABILITY_PROTECT_IMAGES        = 'tidy-resize-images/protect-images';
const ABILITY_UNPROTECT_IMAGES      = 'tidy-resize-images/unprotect-images';
const ABILITY_RESTORE_IMAGES        = 'tidy-resize-images/restore-images';
const ABILITIES_DEFAULT_CAPABILITY  = ADMIN_CAPABILITY;
const ABILITIES_FIND_LIMIT_DEFAULT  = 50;
const ABILITIES_FIND_LIMIT_MAX      = 200;
const ABILITIES_USED_BY_POSTS_MAX   = 100;
const ABILITIES_PLAN_MAX            = 50;
const ABILITIES_PROTECT_MAX         = 100;
const ABILITIES_LOG_ENTRIES_MAX     = 5;
const IMAGE_FINDER_SIZE_SCAN_MAX    = 2000;
const IMAGE_FINDER_CONTENT_URLS_MAX = 200;

/**
 * Image MIME types.
 *
 * @since 0.1.0
 */
const MIME_JPEG = 'image/jpeg';
const MIME_PNG  = 'image/png';
const MIME_WEBP = 'image/webp';
const MIME_AVIF = 'image/avif';
const MIME_GIF  = 'image/gif';
const MIME_HEIC = 'image/heic';
const MIME_SVG  = 'image/svg+xml';

/**
 * Values of META_PROTECTED that mean "not protected"; any other stored value protects the image.
 *
 * @since 2.0.0
 */
const UNPROTECTED_META_VALUES = array( '', '0', 'false', 'no', 'off' );

/**
 * Format of the date strings 1.x stored; 2.0 stores Unix timestamps and still reads these.
 *
 * @since 2.0.0
 */
const STORED_TIME_FORMAT_1X = 'Y-m-d H:i:s T';

/**
 * Setting defaults.
 *
 * @since 0.1.0
 */
const DEFAULT_MAX_EDGE                 = 2560;
const DEFAULT_MAX_BYTES                = 512 * KB_IN_BYTES;
const DEFAULT_LOSSY_TARGET             = 'image/webp';
const DEFAULT_LOSSY_QUALITY            = 80;
const DEFAULT_ALPHA_TARGET             = 'image/webp';
const DEFAULT_ALPHA_QUALITY            = 85;
const DEFAULT_JPEG_QUALITY             = 82;
const DEFAULT_DRY_RUN                  = false;
const DEFAULT_STRIP_EXIF               = true;
const DEFAULT_BACKUP_ORIGINALS         = true;
const DEFAULT_TRASH_RETENTION_DAYS     = 30;
const DEFAULT_EXCLUDED_MIMES           = array( MIME_SVG, MIME_GIF );
const DEFAULT_SR_POSTS                 = true;
const DEFAULT_SR_POSTMETA              = true;
const DEFAULT_DELETE_DATA_ON_UNINSTALL = false;
const DEFAULT_ABILITIES_ENABLED        = false;
const DEFAULT_ABILITIES_BATCH_MAX      = 10;
const DEFAULT_EXCLUDED_FOLDERS         = array();
const DEFAULT_ABILITIES_FOLDERS        = false;

/**
 * Setting bounds; an out-of-range value takes the default.
 *
 * @since 0.1.0
 */
const EDGE_MIN                 = 100;
const EDGE_MAX                 = 10000;
const BYTES_MIN                = KB_IN_BYTES;
const BYTES_MAX                = 10 * MB_IN_BYTES;
const QUALITY_MIN              = 1;
const QUALITY_MAX              = 100;
const TRASH_RETENTION_DAYS_MIN = 0; // 0 = never auto-purge.
const TRASH_RETENTION_DAYS_MAX = 365;
const ABILITIES_BATCH_MIN      = 1;
const ABILITIES_BATCH_MAX      = 50;

/**
 * Cron hooks, and how many attachments a daily bulk run processes.
 *
 * @since 0.1.0
 */
const CRON_HOOK_BULK  = 'tri_bulk_cron';
const CRON_HOOK_TRASH = 'tri_trash_cron';
const CRON_BATCH_SIZE = 20;

/**
 * How long bulk and cron runs leave out an image whose file was missing or unreadable, in days.
 *
 * @since 2.4.0
 */
const FAILED_RETRY_DAYS = 30;

/**
 * Reasons an unprocessed image is left out of bulk and cron runs, as results and WP-CLI report them.
 *
 * @since 2.4.0
 */
const REASON_EXCLUDED_MIME     = 'excluded_mime';
const REASON_EXCLUDED_FOLDER   = 'excluded_folder';
const REASON_SKIP_MEMO         = 'skip_memo_match';
const REASON_SOURCE_UNREADABLE = 'source_unreadable';

/**
 * How many attachments a trial live run on the Bulk page processes before stopping.
 *
 * @since 0.6.0
 */
const TRIAL_BATCH_SIZE = 20;

/**
 * Batch sizes for the admin AJAX drivers: Bulk page steps and Trash bulk restores.
 *
 * @since 2.0.0
 */
const BULK_STEP_SIZE          = 5;
const BULK_STEP_SIZE_MAX      = 50;
const TRASH_RESTORE_BATCH     = 5;
const TRASH_RESTORE_BATCH_MAX = 25;
const TRASH_PAGE_SIZE         = 20;

/**
 * Recurrence of both cron events.
 *
 * @since 2.0.0
 */
const CRON_RECURRENCE = 'daily';

/**
 * Script and style handles. The 1.x handles stay registered as aliases until 3.0.0.
 *
 * @since 2.0.0
 */
const HANDLE_ADMIN                    = 'tidy-resize-images-admin';
const HANDLE_MEDIA_LIBRARY            = 'tidy-resize-images-media-library';
const HANDLE_ADMIN_DEPRECATED         = 'tri-admin';
const HANDLE_MEDIA_LIBRARY_DEPRECATED = 'tri-media-library';

/**
 * Nonce actions. The per-attachment ones take the attachment ID as a suffix.
 *
 * @since 2.0.0
 */
const NONCE_BULK                  = 'tri_bulk_action';
const NONCE_TRASH_BULK            = 'tri_trash_bulk_action';
const NONCE_TRASH_ACTION          = 'tri_trash_action_';
const NONCE_MEDIA_LIBRARY         = 'tri_media_library';
const NONCE_ATTACHMENT_META       = 'tri_attachment_meta_';
const NONCE_ATTACHMENT_META_FIELD = 'tri_attachment_nonce';

/**
 * Image plugins that overlap with this one; never deactivated, only reported in a notice.
 *
 * @since 0.1.0
 */
const CONFLICTING_PLUGINS = array(
	'imsanity/imsanity.php'                         => 'Imsanity',
	'ewww-image-optimizer/ewww-image-optimizer.php' => 'EWWW Image Optimizer',
	'shortpixel-image-optimiser/wp-shortpixel.php'  => 'ShortPixel Image Optimizer',
	'wp-smushit/wp-smush.php'                       => 'Smush',
	'optimole-wp/optimole-wp.php'                   => 'Optimole',
	'resmushit-image-optimizer/resmushit.php'       => 'reSmush.it',
	'tiny-compress-images/tiny-compress-images.php' => 'TinyPNG (Compress JPEG & PNG)',
	'webp-converter-for-media/webp-converter-for-media.php' => 'Converter for Media',
);
