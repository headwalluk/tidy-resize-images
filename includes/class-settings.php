<?php
/**
 * Settings class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Plugin settings: typed, validated reads, writes, and Settings API registration.
 *
 * @since 0.1.0
 */
class Settings {

	/**
	 * Validated settings for this request, keyed by option name; null until loaded.
	 *
	 * @since 2.0.0
	 * @var ?array<string,mixed>
	 */
	private ?array $values = null;

	/**
	 * Validation rules, keyed by option name; null until first built.
	 *
	 * @since 2.0.0
	 * @var ?array<string,array{type: string, validate: callable, sanitize: string}>
	 */
	private ?array $rules = null;

	/**
	 * Invalid-value messages already logged this request, as keys; survives flush_cache().
	 *
	 * @since 2.0.0
	 * @var array<string,true>
	 */
	private array $logged_errors = array();

	/**
	 * Get a string setting.
	 *
	 * @since 2.0.0
	 * @param string $key Option name, an OPTION_* constant.
	 * @return string
	 * @throws \LogicException When $key is not a string setting.
	 */
	public function get_string( string $key ): string {
		$value = $this->get_value( $key );

		if ( ! is_string( $value ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not a string setting.', esc_html( $key ) ) );
		}

		return $value;
	}

	/**
	 * Get an integer setting.
	 *
	 * @since 2.0.0
	 * @param string $key Option name, an OPTION_* constant.
	 * @return int
	 * @throws \LogicException When $key is not an integer setting.
	 */
	public function get_int( string $key ): int {
		$value = $this->get_value( $key );

		if ( ! is_int( $value ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not an integer setting.', esc_html( $key ) ) );
		}

		return $value;
	}

	/**
	 * Get a boolean setting.
	 *
	 * @since 2.0.0
	 * @param string $key Option name, an OPTION_* constant.
	 * @return bool
	 * @throws \LogicException When $key is not a boolean setting.
	 */
	public function get_bool( string $key ): bool {
		$value = $this->get_value( $key );

		if ( ! is_bool( $value ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not a boolean setting.', esc_html( $key ) ) );
		}

		return $value;
	}

	/**
	 * Get an array setting.
	 *
	 * @since 2.0.0
	 * @param string $key Option name, an OPTION_* constant.
	 * @return array
	 * @throws \LogicException When $key is not an array setting.
	 */
	public function get_array( string $key ): array {
		$value = $this->get_value( $key );

		if ( ! is_array( $value ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not an array setting.', esc_html( $key ) ) );
		}

		return $value;
	}

	/**
	 * Get a setting whatever its type, for listing every setting.
	 *
	 * @since 2.0.0
	 * @param string $key Option name, an OPTION_* constant.
	 * @return mixed
	 */
	public function get_any( string $key ): mixed {
		return $this->get_value( $key );
	}

	/**
	 * Get every setting's option name.
	 *
	 * @since 2.0.0
	 * @return array<int,string>
	 */
	public function get_keys(): array {
		return array_keys( $this->get_rules() );
	}

	/**
	 * Get the search-replace scope from the posts and postmeta settings.
	 *
	 * @since 0.1.0
	 * @return array{posts: bool, postmeta: bool}
	 */
	public function get_search_replace_scope(): array {
		return array(
			'posts'    => $this->get_bool( OPTION_BEHAVIOUR_SR_POSTS ),
			'postmeta' => $this->get_bool( OPTION_BEHAVIOUR_SR_POSTMETA ),
		);
	}

	/**
	 * Get the rules Image_Processor works from: the format, quality and exclusion settings.
	 *
	 * @since 0.1.0
	 * @return array{max_edge: int, lossy_target: string, lossy_quality: int, alpha_target: string, alpha_quality: int, jpeg_quality: int, strip_exif: bool, excluded_mimes: array<int,string>}
	 */
	public function get_processing_rules(): array {
		return array(
			'max_edge'       => $this->get_int( OPTION_LIMITS_MAX_EDGE ),
			'lossy_target'   => $this->get_string( OPTION_FORMAT_LOSSY_TARGET ),
			'lossy_quality'  => $this->get_int( OPTION_FORMAT_LOSSY_QUALITY ),
			'alpha_target'   => $this->get_string( OPTION_FORMAT_ALPHA_TARGET ),
			'alpha_quality'  => $this->get_int( OPTION_FORMAT_ALPHA_QUALITY ),
			'jpeg_quality'   => $this->get_int( OPTION_FORMAT_JPEG_QUALITY ),
			'strip_exif'     => $this->get_bool( OPTION_BEHAVIOUR_STRIP_EXIF ),
			'excluded_mimes' => $this->get_array( OPTION_BEHAVIOUR_EXCLUDED_MIMES ),
		);
	}

	/**
	 * Get the MIME types the lossy target may be.
	 *
	 * @since 0.1.0
	 * @return array<int,string>
	 */
	public function get_lossy_target_mimes(): array {
		return array( MIME_WEBP, MIME_AVIF );
	}

	/**
	 * Get the MIME types the alpha-preserving target may be; PNG keeps alpha sources as they are.
	 *
	 * @since 0.1.0
	 * @return array<int,string>
	 */
	public function get_alpha_target_mimes(): array {
		return array( MIME_WEBP, MIME_AVIF, MIME_PNG );
	}

	/**
	 * Get the MIME types the excluded list may hold.
	 *
	 * @since 0.1.0
	 * @return array<int,string>
	 */
	public function get_known_image_mimes(): array {
		return array( MIME_JPEG, MIME_PNG, MIME_WEBP, MIME_AVIF, MIME_GIF, MIME_HEIC, MIME_SVG );
	}

	/**
	 * Validate and store one setting.
	 *
	 * @since 2.0.0
	 * @param string $key   Option name, an OPTION_* constant.
	 * @param mixed  $value Value to store.
	 * @param bool   $is_dry_run True to validate without storing.
	 * @return mixed The value stored, or null when it is not valid.
	 * @throws \LogicException When $key is not a setting.
	 */
	public function save( string $key, mixed $value, bool $is_dry_run = false ): mixed {
		$rules = $this->get_rules();

		if ( ! array_key_exists( $key, $rules ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not a setting.', esc_html( $key ) ) );
		}

		$validated = ( $rules[ $key ]['validate'] )( $value );

		if ( null !== $validated && ! $is_dry_run ) {
			update_option( $key, $validated );
		}

		return $validated;
	}

	/**
	 * Drop the loaded settings when one of them is added, updated or deleted.
	 *
	 * @since 2.0.0
	 * @param mixed $option_name Name of the option that changed.
	 */
	public function flush_cache( mixed $option_name ): void {
		if ( is_string( $option_name ) && array_key_exists( $option_name, $this->get_rules() ) ) {
			$this->values = null;
		}
	}

	/**
	 * Register every setting with the Settings API.
	 *
	 * @since 0.1.0
	 */
	public function register_settings(): void {
		$defaults = get_default_settings();

		foreach ( $this->get_rules() as $key => $rule ) {
			register_setting(
				SETTINGS_GROUP,
				$key,
				array(
					'type'              => $rule['type'],
					'sanitize_callback' => array( $this, $rule['sanitize'] ),
					'default'           => $defaults[ $key ],
				)
			);
		}
	}

	/**
	 * Sanitize the maximum edge setting.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_max_edge( mixed $value ): int {
		return $this->validate_range( $value, EDGE_MIN, EDGE_MAX ) ?? DEFAULT_MAX_EDGE;
	}

	/**
	 * Sanitize the maximum file size setting, in bytes.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_max_bytes( mixed $value ): int {
		return $this->validate_range( $value, BYTES_MIN, BYTES_MAX ) ?? DEFAULT_MAX_BYTES;
	}

	/**
	 * Sanitize the lossy quality setting.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_lossy_quality( mixed $value ): int {
		return $this->validate_range( $value, QUALITY_MIN, QUALITY_MAX ) ?? DEFAULT_LOSSY_QUALITY;
	}

	/**
	 * Sanitize the alpha quality setting.
	 *
	 * @since 2.0.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_alpha_quality( mixed $value ): int {
		return $this->validate_range( $value, QUALITY_MIN, QUALITY_MAX ) ?? DEFAULT_ALPHA_QUALITY;
	}

	/**
	 * Sanitize the JPEG quality setting.
	 *
	 * @since 2.0.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_jpeg_quality( mixed $value ): int {
		return $this->validate_range( $value, QUALITY_MIN, QUALITY_MAX ) ?? DEFAULT_JPEG_QUALITY;
	}

	/**
	 * Sanitize the lossy target MIME type.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_lossy_target( mixed $value ): string {
		return $this->validate_choice( $value, $this->get_lossy_target_mimes() ) ?? DEFAULT_LOSSY_TARGET;
	}

	/**
	 * Sanitize the alpha-preserving target MIME type.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_alpha_target( mixed $value ): string {
		return $this->validate_choice( $value, $this->get_alpha_target_mimes() ) ?? DEFAULT_ALPHA_TARGET;
	}

	/**
	 * Sanitize the trash retention setting, in days.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_trash_retention_days( mixed $value ): int {
		return $this->validate_range( $value, TRASH_RETENTION_DAYS_MIN, TRASH_RETENTION_DAYS_MAX ) ?? DEFAULT_TRASH_RETENTION_DAYS;
	}

	/**
	 * Sanitize the most images an agent may process or restore in one call.
	 *
	 * @since 2.1.0
	 * @param mixed $value Input value.
	 * @return int
	 */
	public function sanitize_abilities_batch_max( mixed $value ): int {
		return $this->validate_range( $value, ABILITIES_BATCH_MIN, ABILITIES_BATCH_MAX ) ?? DEFAULT_ABILITIES_BATCH_MAX;
	}

	/**
	 * Sanitize the excluded MIME types; no boxes ticked saves an empty list.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return array<int,string>
	 */
	public function sanitize_mime_list( mixed $value ): array {
		return $this->validate_mime_list( $value ) ?? array();
	}

	/**
	 * Sanitize the excluded folders, from the settings page's text box or a list.
	 *
	 * @since 2.4.0
	 * @param mixed $value Input value.
	 * @return array<int,string>
	 */
	public function sanitize_folder_list( mixed $value ): array {
		return $this->validate_folder_list( $value ) ?? array();
	}

	/**
	 * Sanitize a checkbox setting; an unticked box is absent from the form, so saves as false.
	 *
	 * @since 0.1.0
	 * @param mixed $value Input value.
	 * @return bool
	 */
	public function sanitize_checkbox( mixed $value ): bool {
		return $this->validate_boolean( $value ) ?? false;
	}

	/**
	 * Get one validated setting, loading them all on first use.
	 *
	 * @since 2.0.0
	 * @param string $key Option name.
	 * @return mixed
	 * @throws \LogicException When $key is not a setting.
	 */
	private function get_value( string $key ): mixed {
		$values = $this->load();

		if ( ! array_key_exists( $key, $values ) ) {
			throw new \LogicException( sprintf( 'Tidy Resize Images: %s is not a setting.', esc_html( $key ) ) );
		}

		return $values[ $key ];
	}

	/**
	 * Read and validate every setting; an invalid stored value takes the default and is logged.
	 *
	 * @since 2.0.0
	 * @return array<string,mixed>
	 */
	private function load(): array {
		if ( null === $this->values ) {
			$defaults = get_default_settings();
			$values   = array();

			foreach ( $this->get_rules() as $key => $rule ) {
				// A null default marks a missing option: get_option() never returns null for a stored one.
				$stored = get_option( $key, null );
				$value  = $defaults[ $key ];

				if ( null !== $stored ) {
					$validated = ( $rule['validate'] )( $stored );

					if ( null === $validated ) {
						$this->log_error_once(
							sprintf(
								'%s: stored value %s is not valid; using the default %s.',
								$key,
								wp_json_encode( $stored ),
								wp_json_encode( $value )
							)
						);
					} else {
						$value = $validated;
					}
				}

				$values[ $key ] = $value;
			}

			$this->values = $values;
		}

		return $this->values;
	}

	/**
	 * Get the validation rules for every setting, keyed by option name.
	 *
	 * 'validate' returns the cleaned value, or null when the value is not valid.
	 * 'sanitize' names the method register_setting() calls on save.
	 *
	 * @since 2.0.0
	 * @return array<string,array{type: string, validate: callable, sanitize: string}>
	 */
	private function get_rules(): array {
		if ( null === $this->rules ) {
			$validate_boolean = fn( mixed $value ): ?bool => $this->validate_boolean( $value );
			$validate_quality = fn( mixed $value ): ?int => $this->validate_range( $value, QUALITY_MIN, QUALITY_MAX );

			$this->rules = array(
				OPTION_LIMITS_MAX_EDGE                 => array(
					'type'     => 'integer',
					'validate' => fn( mixed $value ): ?int => $this->validate_range( $value, EDGE_MIN, EDGE_MAX ),
					'sanitize' => 'sanitize_max_edge',
				),
				OPTION_LIMITS_MAX_BYTES                => array(
					'type'     => 'integer',
					'validate' => fn( mixed $value ): ?int => $this->validate_range( $value, BYTES_MIN, BYTES_MAX ),
					'sanitize' => 'sanitize_max_bytes',
				),
				OPTION_FORMAT_LOSSY_TARGET             => array(
					'type'     => 'string',
					'validate' => fn( mixed $value ): ?string => $this->validate_choice( $value, $this->get_lossy_target_mimes() ),
					'sanitize' => 'sanitize_lossy_target',
				),
				OPTION_FORMAT_LOSSY_QUALITY            => array(
					'type'     => 'integer',
					'validate' => $validate_quality,
					'sanitize' => 'sanitize_lossy_quality',
				),
				OPTION_FORMAT_ALPHA_TARGET             => array(
					'type'     => 'string',
					'validate' => fn( mixed $value ): ?string => $this->validate_choice( $value, $this->get_alpha_target_mimes() ),
					'sanitize' => 'sanitize_alpha_target',
				),
				OPTION_FORMAT_ALPHA_QUALITY            => array(
					'type'     => 'integer',
					'validate' => $validate_quality,
					'sanitize' => 'sanitize_alpha_quality',
				),
				OPTION_FORMAT_JPEG_QUALITY             => array(
					'type'     => 'integer',
					'validate' => $validate_quality,
					'sanitize' => 'sanitize_jpeg_quality',
				),
				OPTION_BEHAVIOUR_DRY_RUN               => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_STRIP_EXIF            => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_BACKUP_ORIGINALS      => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS  => array(
					'type'     => 'integer',
					'validate' => fn( mixed $value ): ?int => $this->validate_range( $value, TRASH_RETENTION_DAYS_MIN, TRASH_RETENTION_DAYS_MAX ),
					'sanitize' => 'sanitize_trash_retention_days',
				),
				OPTION_BEHAVIOUR_EXCLUDED_MIMES        => array(
					'type'     => 'array',
					'validate' => fn( mixed $value ): ?array => $this->validate_mime_list( $value ),
					'sanitize' => 'sanitize_mime_list',
				),
				OPTION_BEHAVIOUR_SR_POSTS              => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_SR_POSTMETA           => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_DELETE_DATA_UNINSTALL => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_ABILITIES_ENABLED     => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
				OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX   => array(
					'type'     => 'integer',
					'validate' => fn( mixed $value ): ?int => $this->validate_range( $value, ABILITIES_BATCH_MIN, ABILITIES_BATCH_MAX ),
					'sanitize' => 'sanitize_abilities_batch_max',
				),
				OPTION_BEHAVIOUR_EXCLUDED_FOLDERS      => array(
					'type'     => 'array',
					'validate' => fn( mixed $value ): ?array => $this->validate_folder_list( $value ),
					'sanitize' => 'sanitize_folder_list',
				),
				OPTION_BEHAVIOUR_ABILITIES_FOLDERS     => array(
					'type'     => 'boolean',
					'validate' => $validate_boolean,
					'sanitize' => 'sanitize_checkbox',
				),
			);
		}

		return $this->rules;
	}

	/**
	 * Validate an integer within a range; numeric strings are accepted.
	 *
	 * @since 2.0.0
	 * @param mixed $value   Value to check.
	 * @param int   $minimum Lowest accepted value.
	 * @param int   $maximum Highest accepted value.
	 * @return ?int The integer, or null if it is not an integer in range.
	 */
	private function validate_range( mixed $value, int $minimum, int $maximum ): ?int {
		$number = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => $minimum,
					'max_range' => $maximum,
				),
			)
		);

		return false === $number ? null : $number;
	}

	/**
	 * Validate a boolean; '1', 'yes', 'on', 'true' and their opposites are accepted.
	 *
	 * @since 2.0.0
	 * @param mixed $value Value to check.
	 * @return ?bool The boolean, or null if the value is not recognisably one.
	 */
	private function validate_boolean( mixed $value ): ?bool {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	/**
	 * Validate a string against a list of allowed values.
	 *
	 * @since 2.0.0
	 * @param mixed             $value   Value to check.
	 * @param array<int,string> $choices Allowed values.
	 * @return ?string The value, or null if it is not one of $choices.
	 */
	private function validate_choice( mixed $value, array $choices ): ?string {
		return is_string( $value ) && in_array( $value, $choices, true ) ? $value : null;
	}

	/**
	 * Validate a list of MIME types, keeping only known image types.
	 *
	 * @since 2.0.0
	 * @param mixed $value Value to check.
	 * @return ?array<int,string> The surviving types, or null if the value is not an array.
	 */
	private function validate_mime_list( mixed $value ): ?array {
		$mimes = null;

		if ( is_array( $value ) ) {
			$strings = array_filter( $value, 'is_string' );
			$mimes   = array_values( array_unique( array_intersect( $strings, $this->get_known_image_mimes() ) ) );
		}

		return $mimes;
	}

	/**
	 * Validate a list of folders, as paths relative to the uploads directory.
	 *
	 * A pasted URL or full path to a folder in uploads is shortened. The uploads directory itself, and
	 * paths containing "..", are left out.
	 *
	 * @since 2.4.0
	 * @param mixed $value Array of paths, or text with one per line.
	 * @return ?array<int,string> The folders, or null if the value is neither.
	 */
	private function validate_folder_list( mixed $value ): ?array {
		$lines   = is_string( $value ) ? preg_split( '/[\r\n]+/', $value ) : $value;
		$folders = null;

		if ( is_array( $lines ) ) {
			$folders     = array();
			$upload_dir  = wp_get_upload_dir();
			$upload_path = (string) wp_parse_url( $upload_dir['baseurl'], PHP_URL_PATH );
			$prefixes    = array_map( fn( string $prefix ): string => $this->clean_path( $prefix ) . '/', array( $upload_dir['baseurl'], $upload_dir['basedir'], $upload_path ) );

			foreach ( array_filter( $lines, 'is_string' ) as $line ) {
				$folder = $this->clean_path( $line ) . '/';

				foreach ( $prefixes as $prefix ) {
					if ( '/' !== $prefix && str_starts_with( $folder, $prefix ) ) {
						$folder = substr( $folder, strlen( $prefix ) );
						break;
					}
				}

				$folder = rtrim( $folder, '/' );

				if ( '' !== $folder && ! in_array( '..', explode( '/', $folder ), true ) ) {
					$folders[] = $folder;
				}
			}

			$folders = array_values( array_unique( $folders ) );
		}

		return $folders;
	}

	/**
	 * Tidy a path or URL: forward slashes, no scheme, control characters, "." segments or slashes at the ends.
	 *
	 * @since 2.4.0
	 * @param string $path Path or URL.
	 * @return string
	 */
	private function clean_path( string $path ): string {
		$path     = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $path ) );
		$path     = (string) preg_replace( '#^https?://#i', '', trim( str_replace( '\\', '/', $path ) ) );
		$segments = array_filter( array_map( 'trim', explode( '/', $path ) ), static fn( string $segment ): bool => '' !== $segment && '.' !== $segment );

		return implode( '/', $segments );
	}

	/**
	 * Log a settings problem unless the same message was already logged this request.
	 *
	 * @since 2.0.0
	 * @param string $message Message to log.
	 */
	private function log_error_once( string $message ): void {
		if ( ! array_key_exists( $message, $this->logged_errors ) ) {
			$this->logged_errors[ $message ] = true;
			log_error( 'Settings: ' . $message );
		}
	}
}
