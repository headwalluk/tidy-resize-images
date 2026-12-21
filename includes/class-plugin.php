<?php
/**
 * Plugin class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Plugin orchestrator: wires every hook and owns the shared instances.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Single instance of the class.
	 *
	 * @since 2.0.0
	 * @var ?Plugin
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings; created on first use.
	 *
	 * @var ?Settings
	 */
	private ?Settings $settings = null;

	/**
	 * GD and Imagick capability detection; created on first use.
	 *
	 * @var ?Capabilities
	 */
	private ?Capabilities $capabilities = null;

	/**
	 * Backup, restore and purge of originals; created on first use.
	 *
	 * @var ?Trash_Manager
	 */
	private ?Trash_Manager $trash_manager = null;

	/**
	 * Memo of conversions that would grow the file; created on first use.
	 *
	 * @var ?Skip_Memo
	 */
	private ?Skip_Memo $skip_memo = null;

	/**
	 * URL rewriting in posts and post meta; created on first use.
	 *
	 * @var ?Search_Replace
	 */
	private ?Search_Replace $search_replace = null;

	/**
	 * Processes one attachment end to end; created on first use.
	 *
	 * @var ?Attachment_Processor
	 */
	private ?Attachment_Processor $attachment_processor = null;

	/**
	 * Candidate query and batch runner; created on first use.
	 *
	 * @var ?Bulk_Processor
	 */
	private ?Bulk_Processor $bulk_processor = null;

	/**
	 * Media Library search for the abilities; created on first use.
	 *
	 * @var ?Image_Finder
	 */
	private ?Image_Finder $image_finder = null;

	/**
	 * Abilities API registration and callbacks; created on first use.
	 *
	 * @var ?Abilities
	 */
	private ?Abilities $abilities = null;

	/**
	 * Upload pipeline callbacks; created on first use.
	 *
	 * @var ?Upload_Handler
	 */
	private ?Upload_Handler $upload_handler = null;

	/**
	 * Admin menu, pages, notices and handlers; created on first use.
	 *
	 * @var ?Admin_Hooks
	 */
	private ?Admin_Hooks $admin_hooks = null;

	/**
	 * Media Library column, actions and meta box; created on first use.
	 *
	 * @var ?Media_Library_Hooks
	 */
	private ?Media_Library_Hooks $media_library_hooks = null;

	/**
	 * Get the single instance of the class.
	 *
	 * @since 2.0.0
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register every hook the plugin uses.
	 *
	 * @since 0.1.0
	 */
	public function run(): void {
		$settings       = $this->get_settings();
		$upload_handler = $this->get_upload_handler();

		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Settings: reload validated values after any write.
		add_action( 'added_option', array( $settings, 'flush_cache' ) );
		add_action( 'updated_option', array( $settings, 'flush_cache' ) );
		add_action( 'deleted_option', array( $settings, 'flush_cache' ) );

		// Uploads: on every request, since uploads also arrive through REST and front-end forms.
		add_filter( 'big_image_size_threshold', array( $upload_handler, 'filter_big_image_threshold' ), 10, 4 );
		add_filter( 'wp_generate_attachment_metadata', array( $upload_handler, 'process_after_metadata' ), 10, 3 );

		// Cron: callbacks on every request, since cron runs in any context.
		add_action( CRON_HOOK_BULK, __NAMESPACE__ . '\\run_bulk_cron' );
		add_action( CRON_HOOK_TRASH, __NAMESPACE__ . '\\run_trash_retention_cron' );

		// Abilities API: registered only when the "Allow AI agents" setting is on.
		add_action( 'wp_abilities_api_categories_init', array( $this->get_abilities(), 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this->get_abilities(), 'register_abilities' ) );

		// Updates don't re-run activation, so a site upgraded from before the trash cron existed schedules it here.
		if ( ! wp_next_scheduled( CRON_HOOK_TRASH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, CRON_RECURRENCE, CRON_HOOK_TRASH );
		}

		if ( is_admin() ) {
			$admin_hooks   = $this->get_admin_hooks();
			$media_library = $this->get_media_library_hooks();

			// Settings page and first-run defaults, which must-use installs need.
			add_action( 'admin_init', array( $this, 'check_first_run' ), 1 );
			add_action( 'admin_init', array( $settings, 'register_settings' ) );

			// Admin pages, notices and assets.
			add_action( 'admin_menu', array( $admin_hooks, 'register_menu' ) );
			add_action( 'admin_notices', array( $admin_hooks, 'render_notices' ) );
			add_action( 'admin_enqueue_scripts', array( $admin_hooks, 'enqueue_assets' ) );

			// Trash page actions and the Bulk page's AJAX driver.
			add_action( 'admin_post_tri_trash_restore', array( $admin_hooks, 'handle_trash_restore' ) );
			add_action( 'admin_post_tri_trash_restore_protect', array( $admin_hooks, 'handle_trash_restore_protect' ) );
			add_action( 'admin_post_tri_trash_purge', array( $admin_hooks, 'handle_trash_purge' ) );
			add_action( 'wp_ajax_tri_bulk_count', array( $admin_hooks, 'ajax_bulk_count' ) );
			add_action( 'wp_ajax_tri_bulk_step', array( $admin_hooks, 'ajax_bulk_step' ) );
			add_action( 'wp_ajax_tri_trash_bulk_restore', array( $admin_hooks, 'ajax_trash_bulk_restore' ) );

			// Media Library: list column, row and bulk actions, grid field, meta box, AJAX.
			add_filter( 'manage_upload_columns', array( $media_library, 'register_columns' ) );
			add_action( 'manage_media_custom_column', array( $media_library, 'render_column' ), 10, 2 );
			add_filter( 'media_row_actions', array( $media_library, 'register_row_actions' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( $media_library, 'enqueue_assets' ) );
			add_action( 'wp_ajax_tri_set_protected', array( $media_library, 'ajax_set_protected' ) );
			add_action( 'wp_ajax_tri_optimize_now', array( $media_library, 'ajax_optimize_now' ) );
			add_action( 'wp_ajax_tri_restore_original', array( $media_library, 'ajax_restore_original' ) );
			add_action( 'add_meta_boxes_attachment', array( $media_library, 'register_meta_box' ) );
			add_action( 'edit_attachment', array( $media_library, 'save_meta_box' ) );
			add_filter( 'attachment_fields_to_edit', array( $media_library, 'add_grid_mode_field' ), 10, 2 );
			add_filter( 'attachment_fields_to_save', array( $media_library, 'save_grid_mode_field' ), 10, 2 );
			add_filter( 'bulk_actions-upload', array( $media_library, 'register_bulk_actions' ) );
			add_filter( 'handle_bulk_actions-upload', array( $media_library, 'handle_bulk_actions' ), 10, 3 );
			add_action( 'admin_notices', array( $media_library, 'render_bulk_notices' ) );
		}
	}

	/**
	 * Load the plugin's translations.
	 *
	 * @since 0.1.0
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'tidy-resize-images', false, dirname( TRI_PLUGIN_BASENAME ) . '/languages' );
	}

	/**
	 * Write defaults on the first admin request after install, and record version changes.
	 *
	 * @since 2.0.0
	 */
	public function check_first_run(): void {
		$stored_version = get_option( OPTION_VERSION );

		if ( false === $stored_version ) {
			write_default_settings();
		} elseif ( TRI_PLUGIN_VERSION !== $stored_version ) {
			update_option( OPTION_VERSION, TRI_PLUGIN_VERSION );
		} else {
			// Stored version is already current.
		}
	}

	/**
	 * Get the settings instance.
	 *
	 * @since 0.1.0
	 * @return Settings
	 */
	public function get_settings(): Settings {
		if ( null === $this->settings ) {
			$this->settings = new Settings();
		}

		return $this->settings;
	}

	/**
	 * Get the capability detector.
	 *
	 * @since 2.0.0
	 * @return Capabilities
	 */
	public function get_capabilities(): Capabilities {
		if ( null === $this->capabilities ) {
			$this->capabilities = new Capabilities();
		}

		return $this->capabilities;
	}

	/**
	 * Get the trash manager.
	 *
	 * @since 2.0.0
	 * @return Trash_Manager
	 */
	public function get_trash_manager(): Trash_Manager {
		if ( null === $this->trash_manager ) {
			$this->trash_manager = new Trash_Manager();
		}

		return $this->trash_manager;
	}

	/**
	 * Get the skip memo.
	 *
	 * @since 2.0.0
	 * @return Skip_Memo
	 */
	public function get_skip_memo(): Skip_Memo {
		if ( null === $this->skip_memo ) {
			$this->skip_memo = new Skip_Memo();
		}

		return $this->skip_memo;
	}

	/**
	 * Get the search-replace service.
	 *
	 * @since 2.0.0
	 * @return Search_Replace
	 */
	public function get_search_replace(): Search_Replace {
		if ( null === $this->search_replace ) {
			$this->search_replace = new Search_Replace();
		}

		return $this->search_replace;
	}

	/**
	 * Get the attachment processor.
	 *
	 * @since 2.0.0
	 * @return Attachment_Processor
	 */
	public function get_attachment_processor(): Attachment_Processor {
		if ( null === $this->attachment_processor ) {
			$this->attachment_processor = new Attachment_Processor();
		}

		return $this->attachment_processor;
	}

	/**
	 * Get the bulk processor.
	 *
	 * @since 2.0.0
	 * @return Bulk_Processor
	 */
	public function get_bulk_processor(): Bulk_Processor {
		if ( null === $this->bulk_processor ) {
			$this->bulk_processor = new Bulk_Processor();
		}

		return $this->bulk_processor;
	}

	/**
	 * Get the image finder.
	 *
	 * @since 2.1.0
	 * @return Image_Finder
	 */
	public function get_image_finder(): Image_Finder {
		if ( null === $this->image_finder ) {
			$this->image_finder = new Image_Finder();
		}

		return $this->image_finder;
	}

	/**
	 * Get the abilities.
	 *
	 * @since 2.1.0
	 * @return Abilities
	 */
	public function get_abilities(): Abilities {
		if ( null === $this->abilities ) {
			$this->abilities = new Abilities();
		}

		return $this->abilities;
	}

	/**
	 * Get the upload handler.
	 *
	 * @since 0.1.0
	 * @return Upload_Handler
	 */
	public function get_upload_handler(): Upload_Handler {
		if ( null === $this->upload_handler ) {
			$this->upload_handler = new Upload_Handler();
		}

		return $this->upload_handler;
	}

	/**
	 * Get the admin hooks.
	 *
	 * @since 0.1.0
	 * @return Admin_Hooks
	 */
	public function get_admin_hooks(): Admin_Hooks {
		if ( null === $this->admin_hooks ) {
			$this->admin_hooks = new Admin_Hooks();
		}

		return $this->admin_hooks;
	}

	/**
	 * Get the Media Library hooks.
	 *
	 * @since 0.2.0
	 * @return Media_Library_Hooks
	 */
	public function get_media_library_hooks(): Media_Library_Hooks {
		if ( null === $this->media_library_hooks ) {
			$this->media_library_hooks = new Media_Library_Hooks();
		}

		return $this->media_library_hooks;
	}
}
