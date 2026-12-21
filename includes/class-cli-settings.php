<?php
/**
 * `wp tidy-images settings` command.
 *
 * @package Tidy_Resize_Images
 * @since 0.5.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Read and write plugin settings, by short key (`max_edge`) or option name (`tri_limits_max_edge`).
 *
 * @since 0.5.0
 */
class CLI_Settings {

	/**
	 * Short key for each setting, keyed by option name.
	 *
	 * @since 2.0.0
	 * @var array<string,string>
	 */
	private const SHORT_KEYS = array(
		OPTION_LIMITS_MAX_EDGE                 => 'max_edge',
		OPTION_LIMITS_MAX_BYTES                => 'max_bytes',
		OPTION_FORMAT_LOSSY_TARGET             => 'lossy_target',
		OPTION_FORMAT_LOSSY_QUALITY            => 'lossy_quality',
		OPTION_FORMAT_ALPHA_TARGET             => 'alpha_target',
		OPTION_FORMAT_ALPHA_QUALITY            => 'alpha_quality',
		OPTION_FORMAT_JPEG_QUALITY             => 'jpeg_quality',
		OPTION_BEHAVIOUR_DRY_RUN               => 'dry_run',
		OPTION_BEHAVIOUR_STRIP_EXIF            => 'strip_exif',
		OPTION_BEHAVIOUR_BACKUP_ORIGINALS      => 'backup_originals',
		OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS  => 'trash_retention_days',
		OPTION_BEHAVIOUR_EXCLUDED_MIMES        => 'excluded_mimes',
		OPTION_BEHAVIOUR_SR_POSTS              => 'sr_posts',
		OPTION_BEHAVIOUR_SR_POSTMETA           => 'sr_postmeta',
		OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL => 'delete_data_on_uninstall',
		OPTION_BEHAVIOUR_ABILITIES_ENABLED     => 'abilities_enabled',
		OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX   => 'abilities_batch_max',
		OPTION_BEHAVIOUR_EXCLUDED_FOLDERS      => 'excluded_folders',
		OPTION_BEHAVIOUR_ABILITIES_FOLDERS     => 'abilities_excluded_folders',
	);

	/**
	 * Get one or all plugin settings.
	 *
	 * ## OPTIONS
	 *
	 * [<key>]
	 * : Setting key (short form like `max_edge`, or full like
	 * `tri_limits_max_edge`). Omit to list every setting.
	 *
	 * [--format=<format>]
	 * : Output format when listing every setting.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images settings get
	 *     wp tidy-images settings get max_edge
	 *     wp tidy-images settings get --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function get( array $args, array $assoc_args ): void {
		$settings = Plugin::instance()->get_settings();

		if ( ! empty( $args[0] ) ) {
			$option_name = $this->resolve_key( (string) $args[0] );
			\WP_CLI::log( $this->render_value( $settings->get_any( $option_name ) ) );
		} else {
			$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
			$rows   = array();

			foreach ( $settings->get_keys() as $option_name ) {
				$rows[] = array(
					'key'   => self::SHORT_KEYS[ $option_name ],
					'opt'   => $option_name,
					'value' => $this->render_value( $settings->get_any( $option_name ) ),
				);
			}

			\WP_CLI\Utils\format_items( $format, $rows, array( 'key', 'opt', 'value' ) );
		}
	}

	/**
	 * Set a plugin setting.
	 *
	 * The value is validated exactly as the admin settings page validates
	 * it. An invalid value is rejected and nothing is stored.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Setting key (short form like `max_edge`, or full like
	 * `tri_limits_max_edge`).
	 *
	 * <value>
	 * : New value. For arrays (e.g. excluded_mimes) pass a comma-separated
	 * list (e.g. `image/svg+xml,image/gif`).
	 *
	 * [--dry-run]
	 * : Validate the value and report it without storing it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tidy-images settings set max_edge 2560
	 *     wp tidy-images settings set lossy_target image/webp
	 *     wp tidy-images settings set strip_exif true
	 *     wp tidy-images settings set excluded_mimes image/svg+xml,image/gif
	 *     wp tidy-images settings set excluded_folders brand-assets,2024/05
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function set( array $args, array $assoc_args ): void {
		if ( count( $args ) < 2 ) {
			\WP_CLI::error( 'Usage: wp tidy-images settings set <key> <value>' );
		}

		$option_name = $this->resolve_key( (string) $args[0] );
		$short_key   = self::SHORT_KEYS[ $option_name ];
		$is_dry_run  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$prepared    = $this->prepare_value( $option_name, (string) $args[1] );
		$stored      = Plugin::instance()->get_settings()->save( $option_name, $prepared, $is_dry_run );

		if ( null === $stored ) {
			\WP_CLI::error( sprintf( "'%s' is not a valid value for %s; nothing was changed.", $args[1], $short_key ) );
		}

		if ( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS === $option_name ) {
			if ( count( $stored ) < count( array_unique( $prepared ) ) ) {
				\WP_CLI::warning( 'Some entries were left out: a folder must be inside uploads, and listed once.' );
			}

			foreach ( get_missing_folders( $stored ) as $missing_folder ) {
				\WP_CLI::warning( sprintf( "There is no '%s' folder in uploads.", $missing_folder ) );
			}
		} elseif ( is_array( $prepared ) && is_array( $stored ) ) {
			foreach ( array_diff( $prepared, $stored ) as $dropped ) {
				\WP_CLI::warning( sprintf( "'%s' is not a known image MIME type; left out.", $dropped ) );
			}
		} else {
			// A single value has nothing to drop.
		}

		$message = sprintf( '%s = %s', $short_key, $this->render_value( $stored ) );

		if ( $is_dry_run ) {
			\WP_CLI::log( 'Dry run: ' . $message );
		} else {
			\WP_CLI::success( $message );
		}
	}

	/**
	 * Resolve a short key or option name to the option name; an unknown key ends the command.
	 *
	 * @since 0.5.0
	 * @param string $key Short key or option name.
	 * @return string
	 */
	private function resolve_key( string $key ): string {
		$option_name = array_search( $key, self::SHORT_KEYS, true );

		if ( false === $option_name && array_key_exists( $key, self::SHORT_KEYS ) ) {
			$option_name = $key;
		}

		if ( false === $option_name ) {
			\WP_CLI::error( sprintf( "Unknown settings key '%s'. Known keys: %s", $key, implode( ', ', self::SHORT_KEYS ) ) );
		}

		return $option_name;
	}

	/**
	 * Turn a CLI string into the shape the setting takes; array settings are comma-separated.
	 *
	 * @since 0.5.0
	 * @param string $option_name Option name.
	 * @param string $raw         Value as typed.
	 * @return mixed
	 */
	private function prepare_value( string $option_name, string $raw ): mixed {
		$value = $raw;

		if ( in_array( $option_name, array( OPTION_BEHAVIOUR_EXCLUDED_MIMES, OPTION_BEHAVIOUR_EXCLUDED_FOLDERS ), true ) ) {
			$parts = array_map( 'trim', explode( ',', $raw ) );
			$value = array_values( array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
		}

		return $value;
	}

	/**
	 * Render a setting for output: scalars as strings, arrays as JSON.
	 *
	 * @since 2.0.0
	 * @param mixed $value Setting value.
	 * @return string
	 */
	private function render_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}
}
