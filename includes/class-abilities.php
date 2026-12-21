<?php
/**
 * Abilities class.
 *
 * @package Tidy_Resize_Images
 * @since 2.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Registers and runs the plugin's abilities, so an AI agent can find images and convert,
 * protect or restore them over the REST API or MCP.
 *
 * Off unless the "Allow AI agents" setting is on. Trash purges and settings writes are
 * deliberately not exposed. See docs/developers/abilities.md.
 *
 * @since 2.1.0
 */
class Abilities {

	/**
	 * Check whether the abilities are switched on in the settings.
	 *
	 * @since 2.1.0
	 * @return bool
	 */
	public function is_enabled(): bool {
		return Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_ABILITIES_ENABLED );
	}

	/**
	 * Register the plugin's ability category.
	 *
	 * @since 2.1.0
	 */
	public function register_category(): void {
		if ( ! $this->is_enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			ABILITY_CATEGORY,
			array(
				'label'       => PLUGIN_NAME,
				'description' => __( 'Find Media Library images and resize, convert or recompress them, with originals backed up and restorable.', 'tidy-resize-images' ),
			)
		);
	}

	/**
	 * Register every ability.
	 *
	 * @since 2.1.0
	 */
	public function register_abilities(): void {
		if ( ! $this->is_enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$batch_max = Plugin::instance()->get_settings()->get_int( OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX );

		$this->register(
			ABILITY_GET_CAPABILITIES,
			__( 'Get image format support', 'tidy-resize-images' ),
			__( 'Lists which image formats this server can read and write with GD and Imagick. A format with is_supported false cannot be a conversion target here; AVIF and HEIC support varies by host.', 'tidy-resize-images' ),
			null,
			$this->get_capabilities_schema(),
			'get_capabilities',
			$this->get_read_only_meta()
		);

		$this->register(
			ABILITY_GET_CONFIGURATION,
			__( 'Get the conversion settings', 'tidy-resize-images' ),
			__( 'Returns how images are converted: maximum longest edge, lossy and alpha target formats and qualities, JPEG quality, metadata stripping, excluded formats, whether originals are backed up, the site dry-run setting, trash retention and the most images one call may process. Agents can read these settings but not change them.', 'tidy-resize-images' ),
			null,
			$this->get_configuration_schema(),
			'get_configuration',
			$this->get_read_only_meta()
		);

		$this->register(
			ABILITY_FIND_IMAGES,
			__( 'Find images', 'tidy-resize-images' ),
			__( 'Searches the Media Library for images. Every filter is optional and they combine (AND). used_by_post_ids finds the images a set of posts, pages or products use: featured image, attached images, images in the content (block editor, classic editor, Elementor) and WooCommerce product galleries; use other tools to choose those posts, for example the products in a category. Results are in ID order, paged with limit and offset; total counts every match. Use the returned IDs with plan-images and process-images.', 'tidy-resize-images' ),
			$this->get_find_input_schema(),
			array(
				'type'       => 'object',
				'properties' => array(
					'total'        => array(
						'type'        => 'integer',
						'description' => __( 'How many images matched, before limit and offset.', 'tidy-resize-images' ),
					),
					'offset'       => array( 'type' => 'integer' ),
					'is_truncated' => array(
						'type'        => 'boolean',
						'description' => __( 'True when a size filter was used and more images matched the other filters than could be checked; narrow the search to see them all.', 'tidy-resize-images' ),
					),
					'images'       => array(
						'type'  => 'array',
						'items' => $this->get_image_schema(),
					),
				),
			),
			'find_images',
			$this->get_read_only_meta()
		);

		$this->register(
			ABILITY_GET_IMAGE_STATUS,
			__( 'Get an image\'s status', 'tidy-resize-images' ),
			__( 'Returns one image in detail: its file, size and state, its recent processing history, its backed-up original if there is one, and why it is skipped if a previous conversion came out larger.', 'tidy-resize-images' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			$this->get_image_status_schema(),
			'get_image_status',
			$this->get_read_only_meta()
		);

		$this->register(
			ABILITY_PLAN_IMAGES,
			__( 'Preview conversions', 'tidy-resize-images' ),
			__( 'For each image, reports what process-images would do (target format, quality and reason, or why it would be skipped) without changing anything.', 'tidy-resize-images' ),
			$this->get_ids_input_schema( ABILITIES_PLAN_MAX, false ),
			$this->get_batch_result_schema(),
			'plan_images',
			$this->get_read_only_meta()
		);

		$this->register(
			ABILITY_PROCESS_IMAGES,
			__( 'Convert images', 'tidy-resize-images' ),
			sprintf(
				/* translators: %d: the most images one call may process */
				__( 'Resizes, converts or recompresses up to %d images per call, backing up each original first so it can be restored. Runs as a dry run unless dry_run is false. A conversion that would make the file larger is discarded and the image is skipped on later runs. Protected images are skipped. Live runs are refused while backups are turned off. Call again with the next IDs for more.', 'tidy-resize-images' ),
				$batch_max
			),
			$this->get_ids_input_schema( $batch_max, true ),
			$this->get_batch_result_schema(),
			'process_images',
			$this->get_write_meta( true, false )
		);

		$this->register(
			ABILITY_PROTECT_IMAGES,
			__( 'Protect images', 'tidy-resize-images' ),
			__( 'Marks images do-not-touch, such as logos and brand artwork, so no conversion ever changes them.', 'tidy-resize-images' ),
			$this->get_ids_input_schema( ABILITIES_PROTECT_MAX, false ),
			$this->get_batch_result_schema(),
			'protect_images',
			$this->get_write_meta( false, true )
		);

		$this->register(
			ABILITY_UNPROTECT_IMAGES,
			__( 'Unprotect images', 'tidy-resize-images' ),
			__( 'Clears the do-not-touch mark, so the images can be converted again.', 'tidy-resize-images' ),
			$this->get_ids_input_schema( ABILITIES_PROTECT_MAX, false ),
			$this->get_batch_result_schema(),
			'unprotect_images',
			$this->get_write_meta( false, true )
		);

		$this->register(
			ABILITY_RESTORE_IMAGES,
			__( 'Restore original images', 'tidy-resize-images' ),
			sprintf(
				/* translators: %d: the most images one call may restore */
				__( 'Undoes a conversion: puts up to %d backed-up originals back, with their URLs in posts, and discards the converted files. Runs as a dry run unless dry_run is false. A restored image becomes a candidate for conversion again; protect it to stop that.', 'tidy-resize-images' ),
				$batch_max
			),
			$this->get_ids_input_schema( $batch_max, true ),
			$this->get_batch_result_schema(),
			'restore_images',
			$this->get_write_meta( true, false )
		);
	}

	/**
	 * Check that the current user may run the abilities.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input; unused.
	 * @return bool|\WP_Error
	 */
	public function check_permission( mixed $input = null ): bool|\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by the permission_callback signature.
		/**
		 * Filter the capability a user needs to run the plugin's abilities.
		 *
		 * @since 2.1.0
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		$capability = apply_filters( 'tri_abilities_capability', ABILITIES_DEFAULT_CAPABILITY );
		$capability = is_string( $capability ) && '' !== $capability ? $capability : ABILITIES_DEFAULT_CAPABILITY;

		return current_user_can( $capability )
			? true
			: new \WP_Error(
				'tri_ability_forbidden',
				sprintf(
					/* translators: %s: the plugin's name, Tidy Resize Images */
					__( 'You are not allowed to use %s.', 'tidy-resize-images' ),
					PLUGIN_NAME
				),
				array( 'status' => rest_authorization_required_code() )
			);
	}

	/**
	 * List image format support.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input; unused.
	 * @return array<string,mixed>
	 */
	public function get_capabilities( mixed $input = null ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by the execute_callback signature.
		$capabilities = Plugin::instance()->get_capabilities();
		$summary      = $capabilities->get_summary();
		$formats      = array();

		foreach ( (array) ( $summary['formats'] ?? array() ) as $mime => $support ) {
			$formats[] = array(
				'mime'         => (string) $mime,
				'gd'           => ! empty( $support['gd'] ),
				'imagick'      => ! empty( $support['imagick'] ),
				'is_supported' => $capabilities->is_supported( (string) $mime ),
			);
		}

		return array(
			'gd'      => ! empty( $summary['gd'] ),
			'imagick' => ! empty( $summary['imagick'] ),
			'formats' => $formats,
		);
	}

	/**
	 * Return the conversion settings.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input; unused.
	 * @return array<string,mixed>
	 */
	public function get_configuration( mixed $input = null ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by the execute_callback signature.
		$settings = Plugin::instance()->get_settings();
		$rules    = $settings->get_processing_rules();

		return array(
			'max_longest_edge'             => (int) $rules['max_edge'],
			'lossy_target'                 => (string) $rules['lossy_target'],
			'lossy_quality'                => (int) $rules['lossy_quality'],
			'alpha_target'                 => (string) $rules['alpha_target'],
			'alpha_quality'                => (int) $rules['alpha_quality'],
			'jpeg_quality'                 => (int) $rules['jpeg_quality'],
			'strip_metadata'               => (bool) $rules['strip_exif'],
			'excluded_mime_types'          => array_values( (array) $rules['excluded_mimes'] ),
			'excluded_folders'             => $settings->get_array( OPTION_BEHAVIOUR_EXCLUDED_FOLDERS ),
			'can_process_excluded_folders' => $this->can_process_excluded_folders(),
			'is_backup_enabled'            => $settings->get_bool( OPTION_BEHAVIOUR_BACKUP_ORIGINALS ),
			'is_site_dry_run'              => $settings->get_bool( OPTION_BEHAVIOUR_DRY_RUN ),
			'trash_retention_days'         => $settings->get_int( OPTION_BEHAVIOUR_TRASH_RETENTION_DAYS ),
			'rewrites_post_urls'           => $settings->get_bool( OPTION_BEHAVIOUR_SR_POSTS ),
			'rewrites_meta_urls'           => $settings->get_bool( OPTION_BEHAVIOUR_SR_POSTMETA ),
			'batch_max'                    => $settings->get_int( OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX ),
		);
	}

	/**
	 * Find images matching the input filters.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function find_images( mixed $input = null ): array|\WP_Error {
		$input    = is_array( $input ) ? $input : array();
		$criteria = $this->build_find_criteria( $input );
		$result   = $criteria;

		if ( ! is_wp_error( $criteria ) ) {
			$found  = Plugin::instance()->get_image_finder()->find( $criteria );
			$images = array();

			foreach ( $found['ids'] as $id ) {
				$images[] = $this->get_image_record( $id, $found['used_by'][ $id ] ?? array() );
			}

			$result = array(
				'total'        => $found['total'],
				'offset'       => (int) $criteria['offset'],
				'is_truncated' => $found['is_truncated'],
				'images'       => $images,
			);
		}

		return $result;
	}

	/**
	 * Return one image in detail.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get_image_status( mixed $input = null ): array|\WP_Error {
		$id   = is_array( $input ) ? absint( $input['id'] ?? 0 ) : 0;
		$post = get_post( $id );

		if ( ! is_image_attachment( $post ) ) {
			$result = new \WP_Error( 'tri_image_not_found', __( 'No image attachment has that ID.', 'tidy-resize-images' ), array( 'status' => 404 ) );
		} else {
			$backup = Plugin::instance()->get_trash_manager()->get_backup( $id );
			$memo   = Plugin::instance()->get_skip_memo()->get( $id );
			$log    = get_post_meta( $id, META_PROCESSING_LOG, true );
			$result = $this->get_image_record( $id );

			$result['history'] = array();

			foreach ( array_slice( is_array( $log ) ? $log : array(), 0, ABILITIES_LOG_ENTRIES_MAX ) as $entry ) {
				$result['history'][] = array(
					'at'            => format_iso8601( $entry['at'] ?? null ),
					'action'        => (string) ( $entry['action'] ?? '' ),
					'reason'        => (string) ( $entry['reason'] ?? '' ),
					'source_mime'   => (string) ( $entry['source_mime'] ?? '' ),
					'target_mime'   => (string) ( $entry['target_mime'] ?? '' ),
					'savings_bytes' => (int) ( $entry['savings_bytes'] ?? 0 ),
				);
			}

			$result['original'] = is_null( $backup ) ? null : array(
				'mime'             => (string) ( $backup['mime'] ?? '' ),
				'bytes'            => (int) ( $backup['bytes'] ?? 0 ),
				'width'            => (int) ( $backup['width'] ?? 0 ),
				'height'           => (int) ( $backup['height'] ?? 0 ),
				'file'             => (string) ( $backup['orig_basename'] ?? '' ),
				'backed_up_at'     => format_iso8601( $backup['trashed_at'] ?? null ),
				'filename_changed' => ! empty( $backup['filename_changed'] ),
			);

			$result['skip_memo'] = is_null( $memo ) ? null : array(
				'reason'           => (string) ( $memo['reason'] ?? '' ),
				'attempted_target' => (string) ( $memo['attempted_target'] ?? '' ),
				'attempted_at'     => format_iso8601( $memo['attempted_at'] ?? null ),
			);
		}

		return $result;
	}

	/**
	 * Report what processing would do to each image, changing nothing.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>
	 */
	public function plan_images( mixed $input = null ): array {
		return $this->run_processor( $this->get_input_ids( $input ), true );
	}

	/**
	 * Process images, or plan them when dry_run is not false.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function process_images( mixed $input = null ): array|\WP_Error {
		$ids        = $this->get_input_ids( $input );
		$is_dry_run = $this->is_dry_run( $input );
		$result     = $this->check_batch_size( $ids );

		if ( is_wp_error( $result ) ) {
			// Too many IDs for one call.
		} elseif ( ! $is_dry_run && ! Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_BACKUP_ORIGINALS ) ) {
			$result = new \WP_Error( 'tri_backups_disabled', __( 'Live conversions are refused while "Backup originals to Trash" is off, so every change stays restorable. Ask an administrator to turn backups on, or run with dry_run true.', 'tidy-resize-images' ), array( 'status' => 409 ) );
		} else {
			$result = $this->run_processor( $ids, $is_dry_run );
		}

		return $result;
	}

	/**
	 * Mark images do-not-touch.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>
	 */
	public function protect_images( mixed $input = null ): array {
		return $this->set_protection( $this->get_input_ids( $input ), true );
	}

	/**
	 * Clear the do-not-touch mark.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>
	 */
	public function unprotect_images( mixed $input = null ): array {
		return $this->set_protection( $this->get_input_ids( $input ), false );
	}

	/**
	 * Restore originals from the trash, or report what would be restored when dry_run is not false.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function restore_images( mixed $input = null ): array|\WP_Error {
		$ids        = $this->get_input_ids( $input );
		$is_dry_run = $this->is_dry_run( $input );
		$result     = $this->check_batch_size( $ids );

		if ( ! is_wp_error( $result ) ) {
			$trash_manager = Plugin::instance()->get_trash_manager();
			$rows          = array();

			foreach ( $ids as $id ) {
				if ( ! is_image_attachment( get_post( $id ) ) ) {
					$rows[] = $this->make_row( $id, 'skipped', 'not_an_image' );
				} elseif ( is_null( $trash_manager->get_backup( $id ) ) ) {
					$rows[] = $this->make_row( $id, 'skipped', 'no_backup' );
				} elseif ( $is_dry_run ) {
					$rows[] = $this->make_row( $id, 'planned', 'would_restore' );
				} elseif ( $trash_manager->restore( $id ) ) {
					$rows[] = $this->make_row( $id, 'restored', 'restored' );
				} else {
					$rows[] = $this->make_row( $id, 'errored', 'restore_failed', __( 'The restore failed; the reason is in the PHP error log.', 'tidy-resize-images' ) );
				}
			}

			$result = $this->summarise( $rows, $is_dry_run );
		}

		return $result;
	}

	/**
	 * Register one ability with the shared category, permission and meta.
	 *
	 * @since 2.1.0
	 * @param string               $name          Ability name.
	 * @param string               $label         Label.
	 * @param string               $description   Description for the agent.
	 * @param ?array<string,mixed> $input_schema  Input schema, or null for none.
	 * @param array<string,mixed>  $output_schema Output schema.
	 * @param string               $method        Method of this class that runs it.
	 * @param array<string,mixed>  $meta          Meta.
	 */
	private function register( string $name, string $label, string $description, ?array $input_schema, array $output_schema, string $method, array $meta ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => ABILITY_CATEGORY,
			'output_schema'       => $output_schema,
			'execute_callback'    => array( $this, $method ),
			'permission_callback' => array( $this, 'check_permission' ),
			'meta'                => $meta,
		);

		if ( ! is_null( $input_schema ) ) {
			$args['input_schema'] = $input_schema;
		}

		wp_register_ability( $name, $args );
	}

	/**
	 * Turn find-images input into Image_Finder criteria, resolving the user and dates.
	 *
	 * @since 2.1.0
	 * @param array<string,mixed> $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function build_find_criteria( array $input ): array|\WP_Error {
		$criteria = array(
			'ids'              => array_map( 'absint', (array) ( $input['ids'] ?? array() ) ),
			'used_by_post_ids' => array_map( 'absint', (array) ( $input['used_by_post_ids'] ?? array() ) ),
			'mime_types'       => (array) ( $input['mime_types'] ?? array() ),
			'min_bytes'        => absint( $input['min_bytes'] ?? 0 ),
			'min_longest_edge' => absint( $input['min_longest_edge'] ?? 0 ),
			'states'           => (array) ( $input['states'] ?? array() ),
			'limit'            => absint( $input['limit'] ?? ABILITIES_FIND_LIMIT_DEFAULT ),
			'offset'           => absint( $input['offset'] ?? 0 ),
		);
		$result   = $criteria;

		if ( isset( $input['uploaded_by'] ) ) {
			$user = $this->find_user( $input['uploaded_by'] );

			if ( $user instanceof \WP_User ) {
				$criteria['author_id'] = $user->ID;
				$result                = $criteria;
			} else {
				$result = new \WP_Error( 'tri_user_not_found', __( 'No user matches uploaded_by. Give a user ID, login name or email address.', 'tidy-resize-images' ), array( 'status' => 404 ) );
			}
		}

		foreach ( array( 'uploaded_after', 'uploaded_before' ) as $date_field ) {
			if ( is_wp_error( $result ) || ! isset( $input[ $date_field ] ) ) {
				continue;
			}

			$timestamp = rest_parse_date( (string) $input[ $date_field ] );

			if ( false === $timestamp ) {
				$result = new \WP_Error(
					'tri_invalid_date',
					/* translators: %s: input field name, uploaded_after or uploaded_before */
					sprintf( __( '%s must be an ISO 8601 date and time, such as 2026-11-17T00:00:00Z.', 'tidy-resize-images' ), $date_field ),
					array( 'status' => 400 )
				);
			} else {
				$criteria[ $date_field ] = $timestamp;
				$result                  = $criteria;
			}
		}

		return $result;
	}

	/**
	 * Find a user by ID, login name or email address.
	 *
	 * @since 2.1.0
	 * @param mixed $identifier User ID, login or email.
	 * @return ?\WP_User
	 */
	private function find_user( mixed $identifier ): ?\WP_User {
		$user = false;

		if ( is_int( $identifier ) || ( is_string( $identifier ) && ctype_digit( $identifier ) ) ) {
			$user = get_user_by( 'id', (int) $identifier );
		} elseif ( is_string( $identifier ) && is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		} elseif ( is_string( $identifier ) && '' !== $identifier ) {
			$user = get_user_by( 'login', $identifier );
		} else {
			// Not an identifier.
		}

		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * Run Attachment_Processor over the IDs and summarise the results.
	 *
	 * @since 2.1.0
	 * @param array<int,int> $ids        Attachment IDs.
	 * @param bool           $is_dry_run Plan without changing anything.
	 * @return array<string,mixed>
	 */
	private function run_processor( array $ids, bool $is_dry_run ): array {
		$processor = Plugin::instance()->get_attachment_processor();
		$rows      = array();

		foreach ( $ids as $id ) {
			if ( ! is_image_attachment( get_post( $id ) ) ) {
				$rows[] = $this->make_row( $id, 'skipped', 'not_an_image' );
			} elseif ( is_in_excluded_folder( $id ) && ! $this->can_process_excluded_folders( $id ) ) {
				$rows[] = $this->make_row( $id, 'skipped', REASON_EXCLUDED_FOLDER );
			} else {
				$processed = $processor->process( $id, $is_dry_run );
				$row       = $this->make_row( $id, (string) $processed['action'], (string) $processed['reason'], (string) $processed['error'] );

				$row['source_mime']     = (string) $processed['source_mime'];
				$row['target_mime']     = (string) $processed['target_mime'];
				$row['quality']         = (int) $processed['quality'];
				$row['savings_bytes']   = (int) $processed['savings_bytes'];
				$row['savings_percent'] = (float) $processed['savings_percent'];
				$rows[]                 = $row;
			}
		}

		return $this->summarise( $rows, $is_dry_run );
	}

	/**
	 * Check whether agents may process images in excluded folders.
	 *
	 * @since 2.4.0
	 * @param int $attachment_id Image asked for, or 0 for the general answer.
	 * @return bool
	 */
	private function can_process_excluded_folders( int $attachment_id = 0 ): bool {
		/**
		 * Filter whether AI agents may process an image in an excluded folder.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $can_process   The operator's setting; false by default.
		 * @param int  $attachment_id Image asked for, or 0 when an agent reads the configuration.
		 */
		$can_process = apply_filters( 'tri_abilities_can_process_excluded_folders', Plugin::instance()->get_settings()->get_bool( OPTION_BEHAVIOUR_ABILITIES_FOLDERS ), $attachment_id );

		// Anything that isn't recognisably true refuses.
		return is_scalar( $can_process ) && filter_var( $can_process, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Set or clear the protected flag on each image.
	 *
	 * @since 2.1.0
	 * @param array<int,int> $ids           Attachment IDs.
	 * @param bool           $is_protecting True to protect, false to unprotect.
	 * @return array<string,mixed>
	 */
	private function set_protection( array $ids, bool $is_protecting ): array {
		$rows = array();

		foreach ( $ids as $id ) {
			if ( ! is_image_attachment( get_post( $id ) ) ) {
				$rows[] = $this->make_row( $id, 'skipped', 'not_an_image' );
			} elseif ( is_attachment_protected( $id ) === $is_protecting ) {
				$rows[] = $this->make_row( $id, 'skipped', $is_protecting ? 'already_protected' : 'not_protected' );
			} else {
				if ( $is_protecting ) {
					update_post_meta( $id, META_PROTECTED, '1' );
				} else {
					delete_post_meta( $id, META_PROTECTED );
				}

				$rows[] = $this->make_row( $id, $is_protecting ? 'protected' : 'unprotected', $is_protecting ? 'protected' : 'unprotected' );
			}
		}

		return $this->summarise( $rows, false );
	}

	/**
	 * Refuse a batch larger than the operator's setting.
	 *
	 * @since 2.1.0
	 * @param array<int,int> $ids Attachment IDs.
	 * @return true|\WP_Error
	 */
	private function check_batch_size( array $ids ): true|\WP_Error {
		$batch_max = Plugin::instance()->get_settings()->get_int( OPTION_BEHAVIOUR_ABILITIES_BATCH_MAX );

		return count( $ids ) <= $batch_max
			? true
			: new \WP_Error(
				'tri_batch_too_large',
				/* translators: %d: the most images one call may handle */
				sprintf( __( 'At most %d images per call. Split the IDs into smaller batches.', 'tidy-resize-images' ), $batch_max ),
				array( 'status' => 400 )
			);
	}

	/**
	 * Build one result row.
	 *
	 * @since 2.1.0
	 * @param int    $id     Attachment ID.
	 * @param string $action What happened.
	 * @param string $reason Why.
	 * @param string $error  Error message, if any.
	 * @return array<string,mixed>
	 */
	private function make_row( int $id, string $action, string $reason, string $error = '' ): array {
		return array(
			'id'     => $id,
			'title'  => (string) get_the_title( $id ),
			'action' => $action,
			'reason' => $reason,
			'error'  => $error,
		);
	}

	/**
	 * Wrap result rows with a count per action and the bytes saved.
	 *
	 * @since 2.1.0
	 * @param array<int,array<string,mixed>> $rows       Result rows.
	 * @param bool                           $is_dry_run Whether nothing was changed.
	 * @return array<string,mixed>
	 */
	private function summarise( array $rows, bool $is_dry_run ): array {
		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ $row['action'] ] = ( $counts[ $row['action'] ] ?? 0 ) + 1;
		}

		return array(
			'dry_run'     => $is_dry_run,
			'counts'      => (object) $counts,
			'bytes_saved' => $is_dry_run ? 0 : (int) array_sum( array_column( $rows, 'savings_bytes' ) ),
			'results'     => $rows,
		);
	}

	/**
	 * Build the record find-images and get-image-status return for one image.
	 *
	 * @since 2.1.0
	 * @param int            $id      Attachment ID.
	 * @param array<int,int> $used_by IDs of the requested posts that use the image.
	 * @return array<string,mixed>
	 */
	private function get_image_record( int $id, array $used_by = array() ): array {
		$post         = get_post( $id );
		$metadata     = wp_get_attachment_metadata( $id );
		$metadata     = is_array( $metadata ) ? $metadata : array();
		$file         = (string) get_attached_file( $id );
		$processed_at = get_post_meta( $id, META_PROCESSED_AT, true );
		$is_protected = is_attachment_protected( $id );
		$is_processed = '' !== $processed_at;

		return array(
			'id'                    => $id,
			'title'                 => (string) get_the_title( $id ),
			'file'                  => basename( $file ),
			'url'                   => (string) wp_get_attachment_url( $id ),
			'mime'                  => (string) get_post_mime_type( $id ),
			'width'                 => (int) ( $metadata['width'] ?? 0 ),
			'height'                => (int) ( $metadata['height'] ?? 0 ),
			'bytes'                 => get_attachment_bytes( $id, $metadata ),
			'uploaded'              => $post instanceof \WP_Post ? gmdate( 'c', (int) strtotime( $post->post_date_gmt . ' UTC' ) ) : '',
			'author_id'             => $post instanceof \WP_Post ? (int) $post->post_author : 0,
			'is_protected'          => $is_protected,
			'is_processed'          => $is_processed,
			'processed_at'          => $is_processed ? format_iso8601( $processed_at ) : null,
			'has_backup'            => ! is_null( Plugin::instance()->get_trash_manager()->get_backup( $id ) ),
			'has_skip_memo'         => ! is_null( Plugin::instance()->get_skip_memo()->get( $id ) ),
			'is_candidate'          => ! $is_protected && ! $is_processed,
			'is_in_excluded_folder' => is_in_excluded_folder( $id ),
			'used_by'               => array_values( array_map( 'intval', $used_by ) ),
		);
	}

	/**
	 * Read the ids input as a list of distinct positive integers.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return array<int,int>
	 */
	private function get_input_ids( mixed $input ): array {
		$ids = is_array( $input ) && is_array( $input['ids'] ?? null ) ? $input['ids'] : array();

		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Read the dry_run input; anything but an explicit false is a dry run.
	 *
	 * @since 2.1.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	private function is_dry_run( mixed $input ): bool {
		return ! ( is_array( $input ) && array_key_exists( 'dry_run', $input ) && false === filter_var( $input['dry_run'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) );
	}

	/**
	 * Build the meta for a read-only ability.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_read_only_meta(): array {
		return $this->get_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * Build the meta for an ability that changes things.
	 *
	 * @since 2.1.0
	 * @param bool $is_destructive Whether it replaces or discards files.
	 * @param bool $is_idempotent  Whether repeating it has no further effect.
	 * @return array<string,mixed>
	 */
	private function get_write_meta( bool $is_destructive, bool $is_idempotent ): array {
		return $this->get_meta(
			array(
				'readonly'    => false,
				'destructive' => $is_destructive,
				'idempotent'  => $is_idempotent,
			)
		);
	}

	/**
	 * Build ability meta: annotations, REST, and public for MCP.
	 *
	 * The `public` flag is read by WordPress 7.1+, `mcp` by the MCP adapter on any version.
	 *
	 * @since 2.1.0
	 * @param array<string,bool> $annotations Annotations.
	 * @return array<string,mixed>
	 */
	private function get_meta( array $annotations ): array {
		return array(
			'annotations'  => $annotations,
			'show_in_rest' => true,
			'public'       => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}

	/**
	 * Build the input schema for abilities that take a list of image IDs.
	 *
	 * @since 2.1.0
	 * @param int  $max_items      Most IDs per call.
	 * @param bool $has_dry_run    Whether the ability takes dry_run.
	 * @return array<string,mixed>
	 */
	private function get_ids_input_schema( int $max_items, bool $has_dry_run ): array {
		$properties = array(
			'ids' => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => $max_items,
				'uniqueItems' => true,
				'description' => __( 'Attachment IDs, as find-images returns them.', 'tidy-resize-images' ),
			),
		);

		if ( $has_dry_run ) {
			$properties['dry_run'] = array(
				'type'        => 'boolean',
				'default'     => true,
				'description' => __( 'True (the default) reports what would happen without changing anything. Pass false to make the change.', 'tidy-resize-images' ),
			);
		}

		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array( 'ids' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Build the find-images input schema.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_find_input_schema(): array {
		$id_list = array(
			'type'  => 'array',
			'items' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'ids'              => array_merge( $id_list, array( 'description' => __( 'Only these attachment IDs.', 'tidy-resize-images' ) ) ),
				'used_by_post_ids' => array_merge(
					$id_list,
					array(
						'maxItems'    => ABILITIES_USED_BY_POSTS_MAX,
						'description' => __( 'Only images these posts, pages or products use. Each result lists which of these posts use it.', 'tidy-resize-images' ),
					)
				),
				'uploaded_by'      => array(
					'type'        => array( 'integer', 'string' ),
					'description' => __( 'Only images uploaded by this user: an ID, login name or email address.', 'tidy-resize-images' ),
				),
				'uploaded_after'   => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only images uploaded at or after this ISO 8601 date and time.', 'tidy-resize-images' ),
				),
				'uploaded_before'  => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only images uploaded at or before this ISO 8601 date and time.', 'tidy-resize-images' ),
				),
				'mime_types'       => array(
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => Plugin::instance()->get_settings()->get_known_image_mimes(),
					),
					'description' => __( 'Only these formats, such as image/png.', 'tidy-resize-images' ),
				),
				'min_bytes'        => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Only files at least this many bytes.', 'tidy-resize-images' ),
				),
				'min_longest_edge' => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Only images at least this many pixels on their longest side.', 'tidy-resize-images' ),
				),
				'states'           => array(
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => Image_Finder::STATES,
					),
					'description' => __( 'Only images in every one of these states. candidate: not yet processed and not protected, what a bulk run would pick. skip_memo: a previous conversion came out larger, so it is skipped.', 'tidy-resize-images' ),
				),
				'limit'            => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => ABILITIES_FIND_LIMIT_MAX,
					'default' => ABILITIES_FIND_LIMIT_DEFAULT,
				),
				'offset'           => array(
					'type'    => 'integer',
					'minimum' => 0,
					'default' => 0,
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Build the schema for one image record.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_image_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'                    => array( 'type' => 'integer' ),
				'title'                 => array( 'type' => 'string' ),
				'file'                  => array( 'type' => 'string' ),
				'url'                   => array( 'type' => 'string' ),
				'mime'                  => array( 'type' => 'string' ),
				'width'                 => array( 'type' => 'integer' ),
				'height'                => array( 'type' => 'integer' ),
				'bytes'                 => array( 'type' => 'integer' ),
				'uploaded'              => array(
					'type'        => 'string',
					'description' => __( 'Upload date and time, ISO 8601 in UTC.', 'tidy-resize-images' ),
				),
				'author_id'             => array( 'type' => 'integer' ),
				'is_protected'          => array( 'type' => 'boolean' ),
				'is_processed'          => array( 'type' => 'boolean' ),
				'processed_at'          => array( 'type' => array( 'string', 'null' ) ),
				'has_backup'            => array(
					'type'        => 'boolean',
					'description' => __( 'The original is in the trash and restore-images can put it back.', 'tidy-resize-images' ),
				),
				'has_skip_memo'         => array( 'type' => 'boolean' ),
				'is_candidate'          => array(
					'type'        => 'boolean',
					'description' => __( 'Not yet processed and not protected.', 'tidy-resize-images' ),
				),
				'is_in_excluded_folder' => array(
					'type'        => 'boolean',
					'description' => __( 'In a folder the site leaves out of automatic runs. process-images skips it unless get-configuration reports can_process_excluded_folders as true.', 'tidy-resize-images' ),
				),
				'used_by'               => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
			),
		);
	}

	/**
	 * Build the get-image-status output schema: an image record with history, original and memo.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_image_status_schema(): array {
		$schema = $this->get_image_schema();

		$schema['properties']['history']   = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'at'            => array( 'type' => array( 'string', 'null' ) ),
					'action'        => array( 'type' => 'string' ),
					'reason'        => array( 'type' => 'string' ),
					'source_mime'   => array( 'type' => 'string' ),
					'target_mime'   => array( 'type' => 'string' ),
					'savings_bytes' => array( 'type' => 'integer' ),
				),
			),
		);
		$schema['properties']['original']  = array(
			'type'       => array( 'object', 'null' ),
			'properties' => array(
				'mime'             => array( 'type' => 'string' ),
				'bytes'            => array( 'type' => 'integer' ),
				'width'            => array( 'type' => 'integer' ),
				'height'           => array( 'type' => 'integer' ),
				'file'             => array( 'type' => 'string' ),
				'backed_up_at'     => array( 'type' => array( 'string', 'null' ) ),
				'filename_changed' => array( 'type' => 'boolean' ),
			),
		);
		$schema['properties']['skip_memo'] = array(
			'type'       => array( 'object', 'null' ),
			'properties' => array(
				'reason'           => array( 'type' => 'string' ),
				'attempted_target' => array( 'type' => 'string' ),
				'attempted_at'     => array( 'type' => array( 'string', 'null' ) ),
			),
		);

		return $schema;
	}

	/**
	 * Build the output schema shared by the batch abilities.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_batch_result_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'dry_run'     => array( 'type' => 'boolean' ),
				'counts'      => array(
					'type'                 => 'object',
					'description'          => __( 'How many images ended with each action.', 'tidy-resize-images' ),
					'additionalProperties' => array( 'type' => 'integer' ),
				),
				'bytes_saved' => array( 'type' => 'integer' ),
				'results'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'              => array( 'type' => 'integer' ),
							'title'           => array( 'type' => 'string' ),
							'action'          => array(
								'type'        => 'string',
								'description' => __( 'committed (converted), discarded (came out larger), planned (dry run), skipped, errored, protected, unprotected or restored.', 'tidy-resize-images' ),
							),
							'reason'          => array( 'type' => 'string' ),
							'error'           => array( 'type' => 'string' ),
							'source_mime'     => array( 'type' => 'string' ),
							'target_mime'     => array( 'type' => 'string' ),
							'quality'         => array( 'type' => 'integer' ),
							'savings_bytes'   => array( 'type' => 'integer' ),
							'savings_percent' => array( 'type' => 'number' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Build the get-capabilities output schema.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_capabilities_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'gd'      => array( 'type' => 'boolean' ),
				'imagick' => array( 'type' => 'boolean' ),
				'formats' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'mime'         => array( 'type' => 'string' ),
							'gd'           => array( 'type' => 'boolean' ),
							'imagick'      => array( 'type' => 'boolean' ),
							'is_supported' => array( 'type' => 'boolean' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Build the get-configuration output schema.
	 *
	 * @since 2.1.0
	 * @return array<string,mixed>
	 */
	private function get_configuration_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'max_longest_edge'             => array( 'type' => 'integer' ),
				'lossy_target'                 => array( 'type' => 'string' ),
				'lossy_quality'                => array( 'type' => 'integer' ),
				'alpha_target'                 => array( 'type' => 'string' ),
				'alpha_quality'                => array( 'type' => 'integer' ),
				'jpeg_quality'                 => array( 'type' => 'integer' ),
				'strip_metadata'               => array( 'type' => 'boolean' ),
				'excluded_mime_types'          => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'excluded_folders'             => array(
					'type'        => 'array',
					'description' => __( 'Upload folders left out of automatic runs, with their subfolders.', 'tidy-resize-images' ),
					'items'       => array( 'type' => 'string' ),
				),
				'can_process_excluded_folders' => array(
					'type'        => 'boolean',
					'description' => __( 'Whether process-images may convert images in those folders. When false they are skipped with the reason excluded_folder; ask the site\'s administrator rather than looking for a way round it.', 'tidy-resize-images' ),
				),
				'is_backup_enabled'            => array( 'type' => 'boolean' ),
				'is_site_dry_run'              => array(
					'type'        => 'boolean',
					'description' => __( 'The site\'s dry-run setting, for uploads and bulk runs. Abilities ignore it: they follow their own dry_run input.', 'tidy-resize-images' ),
				),
				'trash_retention_days'         => array( 'type' => 'integer' ),
				'rewrites_post_urls'           => array( 'type' => 'boolean' ),
				'rewrites_meta_urls'           => array( 'type' => 'boolean' ),
				'batch_max'                    => array(
					'type'        => 'integer',
					'description' => __( 'The most images process-images or restore-images accepts per call.', 'tidy-resize-images' ),
				),
			),
		);
	}
}
