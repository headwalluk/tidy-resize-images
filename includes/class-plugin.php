<?php
/**
 * Main plugin orchestrator.
 *
 * @package Tidy_Resize_Images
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
	 * Lazy-loaded admin hooks collaborator.
	 *
	 * Owns admin menu registration and admin_notices rendering.
	 *
	 * @var Admin_Hooks|null
	 */
	private ?Admin_Hooks $admin_hooks = null;

	/**
	 * Settings instance; created on first use by get_settings().
	 *
	 * @var Settings|null
	 */
	private ?Settings $settings = null;

	/**
	 * Lazy-loaded upload handler collaborator.
	 *
	 * Registers globally (not is_admin()-gated) — uploads can come from
	 * the front-end too.
	 *
	 * @var Upload_Handler|null
	 */
	private ?Upload_Handler $upload_handler = null;

	/**
	 * Lazy-loaded media-library hooks collaborator.
	 *
	 * Owns the upload.php list-table column and (in M8b) the row actions
	 * + AJAX endpoints for protect/unprotect/optimize/restore.
	 *
	 * @var Media_Library_Hooks|null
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
	 * Register all WordPress hooks.
	 *
	 * Front-end runs only the textdomain loader. Admin-only collaborators
	 * are wired inside the is_admin() branch to keep front-end overhead
	 * minimal.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function run(): void {
		$settings = $this->get_settings();

		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Settings: reload validated values after any write.
		add_action( 'added_option', array( $settings, 'flush_cache' ) );
		add_action( 'updated_option', array( $settings, 'flush_cache' ) );
		add_action( 'deleted_option', array( $settings, 'flush_cache' ) );

		// Upload handler must register globally — uploads can originate from
		// front-end forms (REST endpoints, plugin upload widgets, etc.).
		$this->get_upload_handler()->register_hooks();

		// Cron callbacks registered globally — cron events can fire in any
		// context, not just admin requests.
		add_action( CRON_HOOK_BULK, __NAMESPACE__ . '\\run_bulk_cron' );
		add_action( CRON_HOOK_TRASH, __NAMESPACE__ . '\\run_trash_retention_cron' );

		// Self-heal the trash-retention schedule for installs upgraded in
		// place — plugin updates don't re-fire the activation hook, so a
		// site that predates this event would otherwise never schedule it.
		if ( ! wp_next_scheduled( CRON_HOOK_TRASH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', CRON_HOOK_TRASH );
		}

		// WP-CLI commands. Cheap conditional means the registration cost is
		// zero for web requests.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			CLI::register();
		}

		if ( is_admin() ) {
			$admin_hooks   = $this->get_admin_hooks();
			$media_library = $this->get_media_library_hooks();

			// Defaults for must-use installs, where the activation hook never fires.
			add_action( 'admin_init', array( $this, 'check_first_run' ), 1 );
			add_action( 'admin_init', array( $settings, 'register_settings' ) );
			add_action( 'admin_menu', array( $admin_hooks, 'register_menu' ) );
			add_action( 'admin_notices', array( $admin_hooks, 'render_notices' ) );
			add_action( 'admin_enqueue_scripts', array( $admin_hooks, 'enqueue_assets' ) );
			add_action( 'admin_post_tri_trash_restore', array( $admin_hooks, 'handle_trash_restore' ) );
			add_action( 'admin_post_tri_trash_restore_protect', array( $admin_hooks, 'handle_trash_restore_protect' ) );
			add_action( 'admin_post_tri_trash_purge', array( $admin_hooks, 'handle_trash_purge' ) );
			add_action( 'wp_ajax_tri_bulk_count', array( $admin_hooks, 'ajax_bulk_count' ) );
			add_action( 'wp_ajax_tri_bulk_step', array( $admin_hooks, 'ajax_bulk_step' ) );
			add_action( 'wp_ajax_tri_trash_bulk_restore', array( $admin_hooks, 'ajax_trash_bulk_restore' ) );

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
	 * Get (and lazily instantiate) the Admin_Hooks collaborator.
	 *
	 * @since 0.1.0
	 *
	 * @return Admin_Hooks
	 */
	public function get_admin_hooks(): Admin_Hooks {
		if ( is_null( $this->admin_hooks ) ) {
			$this->admin_hooks = new Admin_Hooks();
		}

		return $this->admin_hooks;
	}

	/**
	 * Get (and lazily instantiate) the Settings collaborator.
	 *
	 * @since 0.1.0
	 *
	 * @return Settings
	 */
	public function get_settings(): Settings {
		if ( is_null( $this->settings ) ) {
			$this->settings = new Settings();
		}

		return $this->settings;
	}

	/**
	 * Get (and lazily instantiate) the Upload_Handler collaborator.
	 *
	 * @since 0.1.0
	 *
	 * @return Upload_Handler
	 */
	public function get_upload_handler(): Upload_Handler {
		if ( is_null( $this->upload_handler ) ) {
			$this->upload_handler = new Upload_Handler();
		}

		return $this->upload_handler;
	}

	/**
	 * Get (and lazily instantiate) the Media_Library_Hooks collaborator.
	 *
	 * @since 0.2.0
	 *
	 * @return Media_Library_Hooks
	 */
	public function get_media_library_hooks(): Media_Library_Hooks {
		if ( is_null( $this->media_library_hooks ) ) {
			$this->media_library_hooks = new Media_Library_Hooks();
		}

		return $this->media_library_hooks;
	}
}
