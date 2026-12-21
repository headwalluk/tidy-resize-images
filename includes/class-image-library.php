<?php
/**
 * Image_Library class.
 *
 * @package Tidy_Resize_Images
 * @since 0.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

// phpcs:disable WordPress.WP.AlternativeFunctions -- Format sniffing reads raw header bytes, which WP_Filesystem is not for.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Each read's result is checked.

/**
 * Reads, resizes and encodes one image file through WP_Image_Editor, using GD, Imagick or
 * the file's own headers for what the editor doesn't expose: alpha and animation detection,
 * and converting to sRGB before stripping metadata.
 *
 * @since 0.1.0
 */
class Image_Library {

	/**
	 * Bundled sRGB profile, relative to the plugin directory.
	 *
	 * Target for the colour-space transform applied before metadata stripping.
	 * See `assets/icc/README.md` for provenance and why it ships with the
	 * plugin rather than being read from the host.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const SRGB_PROFILE_RELPATH = 'assets/icc/sRGB2014.icc';

	/**
	 * Path to the source image on disk.
	 *
	 * @var string
	 */
	private string $source_path;

	/**
	 * Lazy-loaded WP_Image_Editor instance (Imagick or GD backend).
	 *
	 * Stored as object|null; null means not yet loaded. A WP_Error encountered
	 * during instantiation is recorded in $last_error.
	 *
	 * @var object|null
	 */
	private ?object $editor = null;

	/**
	 * Memoised metadata (populated by get_meta()).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $meta = null;

	/**
	 * Last error encountered. Cleared at the start of each public call.
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $last_error = null;

	/**
	 * Capability detector (injected for testability).
	 *
	 * @var Capabilities
	 */
	private Capabilities $caps;

	/**
	 * Quality of the encode in progress; read by filter_quality().
	 *
	 * @since 2.1.3
	 * @var int
	 */
	private int $encode_quality = 0;

	/**
	 * Constructor.
	 *
	 * Does NOT load the image — loading is deferred until the first call
	 * that needs it. This lets get_meta() do cheap header inspection
	 * without paying the full decode cost.
	 *
	 * @since 0.1.0
	 *
	 * @param string            $source_path Absolute path to the source image.
	 * @param Capabilities|null $caps        Optional capability detector.
	 */
	public function __construct( string $source_path, ?Capabilities $caps = null ) {
		$this->source_path = $source_path;
		$this->caps        = $caps ?? Plugin::instance()->get_capabilities();
	}

	/**
	 * Get the most recent error, if any.
	 *
	 * @since 0.1.0
	 *
	 * @return \WP_Error|null
	 */
	public function get_last_error(): ?\WP_Error {
		return $this->last_error;
	}

	/**
	 * Probe metadata without performing a full decode.
	 *
	 * Returned shape:
	 *   array(
	 *     'mime'        => string,  // e.g. 'image/png'
	 *     'width'       => int,
	 *     'height'      => int,
	 *     'bytes'       => int,
	 *     'has_alpha'   => bool,
	 *     'is_animated' => bool,
	 *   )
	 *
	 * Returns an empty array on failure; check get_last_error().
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_meta(): array {
		$this->last_error = null;

		if ( is_null( $this->meta ) ) {
			if ( ! is_readable( $this->source_path ) ) {
				$this->last_error = new \WP_Error(
					'tri_unreadable_source',
					sprintf(
						/* translators: %s: file path */
						__( 'Source image is not readable: %s', 'tidy-resize-images' ),
						$this->source_path
					)
				);
				$this->meta = array();
			} else {
				$size = wp_getimagesize( $this->source_path );

				if ( false === $size ) {
					$this->last_error = new \WP_Error(
						'tri_invalid_image',
						sprintf(
							/* translators: %s: file path */
							__( 'File is not a recognised image: %s', 'tidy-resize-images' ),
							$this->source_path
						)
					);
					$this->meta = array();
				} else {
					$mime  = $size['mime'] ?? '';
					$bytes = filesize( $this->source_path );

					$this->meta = array(
						'mime'        => $mime,
						'width'       => (int) ( $size[0] ?? 0 ),
						'height'      => (int) ( $size[1] ?? 0 ),
						'bytes'       => is_int( $bytes ) ? $bytes : 0,
						'has_alpha'   => $this->detect_alpha( $mime ),
						'is_animated' => $this->detect_animated( $mime ),
					);
				}
			}
		}

		return $this->meta;
	}

	/**
	 * Resize the image so its longest edge does not exceed $max_edge.
	 *
	 * Proportional. No-op (returns true) if the image is already within
	 * the limit. The transform is held in memory and persisted only when
	 * encode() is called.
	 *
	 * @since 0.1.0
	 *
	 * @param int $max_edge Maximum longest-edge dimension in pixels.
	 *
	 * @return bool True on success (including no-op), false on failure.
	 */
	public function resize( int $max_edge ): bool {
		$this->last_error = null;
		$success          = false;

		$meta   = $this->get_meta();
		$editor = $this->get_editor();

		if ( ! empty( $meta ) && ! is_null( $editor ) ) {
			$longest = max( $meta['width'], $meta['height'] );

			if ( $longest <= $max_edge ) {
				$success = true;
			} else {
				$target_w = $meta['width'];
				$target_h = $meta['height'];

				if ( $meta['width'] >= $meta['height'] ) {
					$target_w = $max_edge;
					$target_h = 0; // 0 = preserve aspect ratio.
				} else {
					$target_w = 0;
					$target_h = $max_edge;
				}

				$result = $editor->resize( $target_w, $target_h, false );

				if ( is_wp_error( $result ) ) {
					$this->last_error = $result;
				} else {
					$success = true;
				}
			}
		}

		return $success;
	}

	/**
	 * Resize to exact dimensions, cropping from the centre; true when already that size.
	 *
	 * @since 0.5.0
	 *
	 * @param int $width  Target width in px.
	 * @param int $height Target height in px.
	 *
	 * @return bool
	 */
	public function resize_to_dims( int $width, int $height ): bool {
		$this->last_error = null;
		$success          = false;

		$meta   = $this->get_meta();
		$editor = $this->get_editor();

		if ( ! empty( $meta ) && ! is_null( $editor ) ) {
			if ( $meta['width'] === $width && $meta['height'] === $height ) {
				$success = true;
			} else {
				$result = $editor->resize( $width, $height, true );

				if ( is_wp_error( $result ) ) {
					$this->last_error = $result;
				} else {
					$success = true;
				}
			}
		}

		return $success;
	}

	/**
	 * Encode the (possibly resized) image to $tmp_path; returns the path, or an empty string on failure.
	 *
	 * With $strip_exif, first rotates to the EXIF orientation, converts to sRGB and strips metadata,
	 * so the pixels are compressed only once.
	 *
	 * @since 0.1.0
	 *
	 * @param string $target_mime e.g. 'image/webp'.
	 * @param int    $quality     1-100 (encoder-specific interpretation).
	 * @param bool   $strip_exif  Whether to convert to sRGB and strip metadata before the encode.
	 * @param string $tmp_path    Absolute destination path.
	 *
	 * @return string Path written, or empty string on failure.
	 */
	public function encode( string $target_mime, int $quality, bool $strip_exif, string $tmp_path ): string {
		$this->last_error = null;
		$written          = '';

		$editor = $this->get_editor();

		if ( ! is_null( $editor ) ) {
			$is_strip_failed = $strip_exif && ! $this->normalise_profile_and_strip_metadata( $editor );
			$result          = $this->save_at_quality( $editor, $target_mime, $quality, $tmp_path );

			if ( is_wp_error( $result ) ) {
				$this->last_error = $result;
			} elseif ( ! is_array( $result ) || empty( $result['path'] ) ) {
				$this->last_error = new \WP_Error(
					'tri_encode_failed',
					__( 'Image editor returned no path.', 'tidy-resize-images' )
				);
			} else {
				$written = (string) $result['path'];

				if ( $is_strip_failed ) {
					// The encoded file is kept; normalise_profile_and_strip_metadata() has logged why.
					$this->last_error = new \WP_Error(
						'tri_strip_exif_failed',
						__( 'Encoded successfully but EXIF strip failed.', 'tidy-resize-images' ),
						array( 'path' => $written )
					);
				}
			}
		}

		return $written;
	}

	/**
	 * Save through the editor at exactly $quality.
	 *
	 * When the format changes, WP_Image_Editor::save() replaces the quality set on the editor with
	 * the filtered WordPress default, so the quality is also supplied through those filters.
	 *
	 * @since 2.1.3
	 *
	 * @param \WP_Image_Editor $editor      Editor holding the image.
	 * @param string           $target_mime e.g. 'image/webp'.
	 * @param int              $quality     1-100.
	 * @param string           $tmp_path    Absolute destination path.
	 *
	 * @return mixed What WP_Image_Editor::save() returned: an array, or WP_Error.
	 */
	private function save_at_quality( \WP_Image_Editor $editor, string $target_mime, int $quality, string $tmp_path ): mixed {
		if ( MIME_WEBP !== $target_mime && MIME_WEBP === ( $this->get_meta()['mime'] ?? '' ) ) {
			// The editor forces quality 100 for a lossless WebP source, whatever format it is saving to.
			( function (): void {
				$this->mime_type = MIME_PNG;
			} )->call( $editor );
		}

		$this->encode_quality = $quality;
		$quality_filter       = array( $this, 'filter_quality' );

		add_filter( 'wp_editor_set_quality', $quality_filter, PHP_INT_MAX );
		add_filter( 'jpeg_quality', $quality_filter, PHP_INT_MAX );

		try {
			$editor->set_quality( $quality );
			$result = $editor->save( $tmp_path, $target_mime );
		} finally {
			remove_filter( 'wp_editor_set_quality', $quality_filter, PHP_INT_MAX );
			remove_filter( 'jpeg_quality', $quality_filter, PHP_INT_MAX );
		}

		return $result;
	}

	/**
	 * Return the quality of the encode in progress; hooked only while save_at_quality() runs.
	 *
	 * @since 2.1.3
	 *
	 * @return int
	 */
	public function filter_quality(): int {
		return $this->encode_quality;
	}

	/**
	 * Release any held image resources.
	 *
	 * Safe to call multiple times.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function close(): void {
		$this->editor = null;
		$this->meta   = null;
	}

	/**
	 * Get (or lazily instantiate) the WP_Image_Editor for the source file.
	 *
	 * Records any error in $last_error and returns null on failure.
	 *
	 * @since 0.1.0
	 *
	 * @return object|null WP_Image_Editor subclass instance, or null on failure.
	 */
	private function get_editor(): ?object {
		if ( is_null( $this->editor ) ) {
			$candidate = wp_get_image_editor( $this->source_path );

			if ( is_wp_error( $candidate ) ) {
				$this->last_error = $candidate;
			} else {
				$this->editor = $candidate;
			}
		}

		return $this->editor;
	}

	/**
	 * Check for an alpha channel, from the file header where the format allows it, else with Imagick.
	 *
	 * @since 0.1.0
	 *
	 * @param string $mime MIME type of the source.
	 *
	 * @return bool
	 */
	private function detect_alpha( string $mime ): bool {
		$result = false;

		switch ( $mime ) {
			case MIME_JPEG:
				$result = false;
				break;
			case MIME_PNG:
				$result = $this->png_has_alpha( $this->source_path );
				break;
			case MIME_WEBP:
				$result = $this->webp_has_alpha( $this->source_path );
				break;
			case MIME_AVIF:
			case MIME_HEIC:
				$result = $this->imagick_has_alpha( $this->source_path );
				break;
			case MIME_GIF:
				// Static GIFs may have 1-bit transparency; treat as alpha for safety.
				$result = $this->gif_has_transparency( $this->source_path );
				break;
			default:
				$result = false;
		}

		return $result;
	}

	/**
	 * Detect whether the source is a multi-frame image (animated GIF / WebP).
	 *
	 * @since 0.1.0
	 *
	 * @param string $mime MIME type of the source.
	 *
	 * @return bool
	 */
	private function detect_animated( string $mime ): bool {
		$result = false;

		switch ( $mime ) {
			case MIME_GIF:
				$result = $this->gif_is_animated( $this->source_path );
				break;
			case MIME_WEBP:
				$result = $this->webp_is_animated( $this->source_path );
				break;
			default:
				$result = false;
		}

		return $result;
	}

	/**
	 * Check the PNG IHDR chunk for an alpha-bearing colour type.
	 *
	 * IHDR layout: signature(8) + length(4) + 'IHDR'(4) + width(4) + height(4)
	 *            + bit_depth(1) + colour_type(1).
	 *
	 * Colour types 4 and 6 carry an alpha channel.
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the PNG file.
	 *
	 * @return bool
	 */
	private function png_has_alpha( string $path ): bool {
		$result = false;
		$handle = @fopen( $path, 'rb' );

		if ( false !== $handle ) {
			$header = fread( $handle, 26 );
			fclose( $handle );

			if ( false !== $header && strlen( $header ) >= 26 ) {
				$colour_type = ord( $header[25] );
				$result      = ( 4 === $colour_type || 6 === $colour_type );
			}
		}

		return $result;
	}

	/**
	 * Check the WebP VP8X header for the alpha bit.
	 *
	 * Returns false for VP8 (lossy without alpha) and VP8L (lossless;
	 * always carries alpha but small files).
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the WebP file.
	 *
	 * @return bool
	 */
	private function webp_has_alpha( string $path ): bool {
		$result = false;
		$handle = @fopen( $path, 'rb' );

		if ( false !== $handle ) {
			$header = fread( $handle, 30 );
			fclose( $handle );

			if ( false !== $header && strlen( $header ) >= 30 ) {
				$chunk = substr( $header, 12, 4 );

				if ( 'VP8X' === $chunk ) {
					$flags  = ord( $header[20] );
					$result = (bool) ( $flags & 0x10 );
				} elseif ( 'VP8L' === $chunk ) {
					$result = true;
				} else {
					// VP8: lossy, no alpha.
				}
			}
		}

		return $result;
	}

	/**
	 * Check whether a GIF is animated: two or more Graphic Control Extension blocks (0x21 0xF9).
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the GIF file.
	 *
	 * @return bool
	 */
	private function gif_is_animated( string $path ): bool {
		$result   = false;
		$contents = @file_get_contents( $path );

		if ( false !== $contents ) {
			$frame_count = 0;
			$length      = strlen( $contents );
			$byte_index  = 0;

			while ( $byte_index < $length - 1 && $frame_count < 2 ) {
				if ( 0x21 === ord( $contents[ $byte_index ] ) && 0xF9 === ord( $contents[ $byte_index + 1 ] ) ) {
					++$frame_count;
				}

				++$byte_index;
			}

			$result = $frame_count >= 2;
		}

		return $result;
	}

	/**
	 * Check whether a static GIF declares transparency; false positives are possible.
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the GIF file.
	 *
	 * @return bool
	 */
	private function gif_has_transparency( string $path ): bool {
		$result   = false;
		$contents = @file_get_contents( $path );

		if ( false !== $contents ) {
			$length     = strlen( $contents );
			$byte_index = 0;

			while ( $byte_index < $length - 3 && ! $result ) {
				if ( 0x21 === ord( $contents[ $byte_index ] )
					&& 0xF9 === ord( $contents[ $byte_index + 1 ] )
					&& 0x04 === ord( $contents[ $byte_index + 2 ] )
				) {
					$packed = ord( $contents[ $byte_index + 3 ] );
					$result = (bool) ( $packed & 0x01 );
				}

				++$byte_index;
			}
		}

		return $result;
	}

	/**
	 * Check whether a WebP file is animated (VP8X header anim bit).
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the WebP file.
	 *
	 * @return bool
	 */
	private function webp_is_animated( string $path ): bool {
		$result = false;
		$handle = @fopen( $path, 'rb' );

		if ( false !== $handle ) {
			$header = fread( $handle, 30 );
			fclose( $handle );

			if ( false !== $header && strlen( $header ) >= 30 ) {
				$chunk = substr( $header, 12, 4 );

				if ( 'VP8X' === $chunk ) {
					$flags  = ord( $header[20] );
					$result = (bool) ( $flags & 0x02 );
				}
			}
		}

		return $result;
	}

	/**
	 * Use Imagick to detect alpha when format-specific parsers don't fit
	 * (currently AVIF and HEIC).
	 *
	 * @since 0.1.0
	 *
	 * @param string $path Path to the image file.
	 *
	 * @return bool
	 */
	private function imagick_has_alpha( string $path ): bool {
		$result = false;

		if ( $this->caps->has_imagick() ) {
			try {
				$imagick = new \Imagick();
				$imagick->pingImage( $path );
				$result = (bool) $imagick->getImageAlphaChannel();
				$imagick->clear();
			} catch ( \ImagickException $exception ) {
				log_error( sprintf( 'Image_Library: Imagick could not read the alpha channel of %s; treating it as opaque. %s', $path, $exception->getMessage() ) );
				$result = false;
			}
		}

		return $result;
	}

	/**
	 * Rotate to the EXIF orientation, convert to sRGB, then strip metadata, on the editor's open image.
	 *
	 * If the conversion fails the original ICC profile is put back. Untagged images aren't converted.
	 * See docs/developers/internals.md, "Colour profiles".
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Image_Editor $editor Editor holding the image.
	 *
	 * @return bool True on success, including for GD, which never writes metadata.
	 */
	private function normalise_profile_and_strip_metadata( \WP_Image_Editor $editor ): bool {
		$success = true;
		$rotated = $editor->maybe_exif_rotate();

		if ( is_wp_error( $rotated ) ) {
			// Stripping would remove the orientation tag and leave the image sideways.
			log_error( sprintf( 'Image_Library: could not rotate %s, so its metadata is kept. %s', $this->source_path, $rotated->get_error_message() ) );
			$success = false;
		} elseif ( $editor instanceof \WP_Image_Editor_Imagick ) {
			try {
				// The editor has no accessor for its Imagick object.
				$imagick = ( fn(): \Imagick => $this->image )->call( $editor );

				$profiles     = $imagick->getImageProfiles( 'icc', true );
				$source_icc   = (string) ( $profiles['icc'] ?? '' );
				$is_converted = false;

				if ( '' !== $source_icc ) {
					$is_converted = $this->convert_to_srgb( $imagick );
				}

				$imagick->stripImage();

				// stripImage() drops the ICC profile too; an unconverted image needs its own back.
				if ( '' !== $source_icc && ! $is_converted ) {
					$imagick->profileImage( 'icc', $source_icc );
				}
			} catch ( \ImagickException $exception ) {
				log_error( sprintf( 'Image_Library: could not convert to sRGB or strip metadata from %s. %s', $this->source_path, $exception->getMessage() ) );
				$success = false;
			}
		} elseif ( ! $editor instanceof \WP_Image_Editor_GD ) {
			log_error( sprintf( 'Image_Library: cannot strip metadata from %s with the image editor %s.', $this->source_path, get_class( $editor ) ) );
			$success = false;
		} else {
			// GD writes pixels only.
		}

		return $success;
	}

	/**
	 * Convert the pixels of an image that carries an ICC profile to sRGB, with the bundled profile.
	 *
	 * @since 1.0.0
	 *
	 * @param \Imagick $imagick Open image, carrying an ICC profile.
	 *
	 * @return bool True when the pixels are now sRGB.
	 */
	private function convert_to_srgb( \Imagick $imagick ): bool {
		$is_converted = false;
		$profile_path = TRI_PLUGIN_DIR . self::SRGB_PROFILE_RELPATH;

		if ( is_readable( $profile_path ) ) {
			$srgb_blob = file_get_contents( $profile_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a small binary asset shipped inside the plugin; WP_Filesystem is for credentialed access to user-writable paths.

			if ( false !== $srgb_blob && '' !== $srgb_blob ) {
				try {
					$imagick->profileImage( 'icc', $srgb_blob );
					$is_converted = true;
				} catch ( \ImagickException $exception ) {
					log_error( sprintf( 'Image_Library: sRGB conversion failed; keeping the source profile. %s', $exception->getMessage() ) );
					$is_converted = false;
				}
			} else {
				log_error( sprintf( 'Image_Library: could not read the bundled sRGB profile at %s.', $profile_path ) );
			}
		} else {
			log_error( sprintf( 'Image_Library: the bundled sRGB profile is missing from %s.', $profile_path ) );
		}

		return $is_converted;
	}
}
