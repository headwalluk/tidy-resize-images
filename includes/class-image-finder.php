<?php
/**
 * Image_Finder class.
 *
 * @package Tidy_Resize_Images
 * @since 2.1.0
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

/**
 * Finds image attachments by ID, by the posts that use them, by uploader, date, format,
 * size and processing state.
 *
 * How "used by a post" is resolved is described in docs/developers/internals.md,
 * "Finding images".
 *
 * @since 2.1.0
 */
class Image_Finder {

	/**
	 * States find() can filter on.
	 *
	 * @var array<int,string>
	 */
	public const STATES = array( 'unprocessed', 'processed', 'protected', 'unprotected', 'has_backup', 'skip_memo', 'candidate' );

	/**
	 * Blocks whose attributes hold attachment IDs, and the attributes that do.
	 *
	 * @var array<string,array<int,string>>
	 */
	private const MEDIA_BLOCK_ATTRIBUTES = array(
		'image'      => array( 'id' ),
		'cover'      => array( 'id' ),
		'media-text' => array( 'mediaId' ),
		'gallery'    => array( 'ids' ),
	);

	/**
	 * Find image attachments matching the criteria, in ID order.
	 *
	 * Criteria keys, all optional: ids, used_by_post_ids, author_id, uploaded_after and
	 * uploaded_before (Unix timestamps), mime_types, min_bytes, min_longest_edge, states,
	 * limit, offset.
	 *
	 * @since 2.1.0
	 * @param array<string,mixed> $criteria Criteria.
	 * @return array{ids: array<int,int>, total: int, is_truncated: bool, used_by: array<int,array<int,int>>}
	 */
	public function find( array $criteria ): array {
		$limit       = max( 1, (int) ( $criteria['limit'] ?? ABILITIES_FIND_LIMIT_DEFAULT ) );
		$offset      = max( 0, (int) ( $criteria['offset'] ?? 0 ) );
		$used_by     = array();
		$restrict_to = null;

		if ( ! empty( $criteria['ids'] ) ) {
			$restrict_to = array_map( 'intval', (array) $criteria['ids'] );
		}

		if ( ! empty( $criteria['used_by_post_ids'] ) ) {
			$used_by     = $this->find_used_by( array_map( 'intval', (array) $criteria['used_by_post_ids'] ) );
			$referenced  = array_keys( $used_by );
			$restrict_to = is_null( $restrict_to ) ? $referenced : array_values( array_intersect( $restrict_to, $referenced ) );
		}

		$has_size_filter = ! empty( $criteria['min_bytes'] ) || ! empty( $criteria['min_longest_edge'] );
		$result          = array(
			'ids'          => array(),
			'total'        => 0,
			'is_truncated' => false,
			'used_by'      => array(),
		);

		if ( is_array( $restrict_to ) && empty( $restrict_to ) ) {
			// Nothing can match.
		} else {
			$query_args = $this->build_query_args( $criteria, $restrict_to );

			if ( $has_size_filter ) {
				$query_args['posts_per_page'] = IMAGE_FINDER_SIZE_SCAN_MAX;
				$query                        = new \WP_Query( $query_args );
				$matching_ids                 = $this->filter_by_size( array_map( 'intval', $query->posts ), (int) ( $criteria['min_bytes'] ?? 0 ), (int) ( $criteria['min_longest_edge'] ?? 0 ) );
				$result['ids']                = array_slice( $matching_ids, $offset, $limit );
				$result['total']              = count( $matching_ids );
				$result['is_truncated']       = (int) $query->found_posts > IMAGE_FINDER_SIZE_SCAN_MAX;
			} else {
				$query_args['posts_per_page'] = $limit;
				$query_args['offset']         = $offset;
				$query                        = new \WP_Query( $query_args );
				$result['ids']                = array_map( 'intval', $query->posts );
				$result['total']              = (int) $query->found_posts;
			}

			$result['used_by'] = array_intersect_key( $used_by, array_flip( $result['ids'] ) );
		}

		return $result;
	}

	/**
	 * Find the attachments the given posts use, mapped to the posts that use each one.
	 *
	 * @since 2.1.0
	 * @param array<int,int> $post_ids Post IDs, of any post type.
	 * @return array<int,array<int,int>> Post IDs keyed by attachment ID; not yet checked to be images.
	 */
	public function find_used_by( array $post_ids ): array {
		$used_by = array();

		foreach ( array_slice( array_unique( array_filter( $post_ids ) ), 0, ABILITIES_USED_BY_POSTS_MAX ) as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			foreach ( $this->find_attachments_of_post( $post ) as $attachment_id ) {
				$used_by[ $attachment_id ][] = $post->ID;
			}
		}

		ksort( $used_by );

		return $used_by;
	}

	/**
	 * Collect the attachment IDs one post uses: featured, attached, gallery and content references.
	 *
	 * @since 2.1.0
	 * @param \WP_Post $post Post.
	 * @return array<int,int>
	 */
	private function find_attachments_of_post( \WP_Post $post ): array {
		$ids = array( (int) get_post_thumbnail_id( $post ) );

		$attached = get_children(
			array(
				'post_parent'    => $post->ID,
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'fields'         => 'ids',
			)
		);
		$ids      = array_merge( $ids, array_map( 'intval', $attached ) );

		// WooCommerce product gallery: a comma-separated list of attachment IDs.
		$gallery = get_post_meta( $post->ID, '_product_image_gallery', true );

		if ( is_string( $gallery ) && '' !== $gallery ) {
			$ids = array_merge( $ids, array_map( 'intval', explode( ',', $gallery ) ) );
		}

		$elementor_data = get_post_meta( $post->ID, '_elementor_data', true );
		$sources        = array( (string) $post->post_content, is_string( $elementor_data ) ? $elementor_data : '' );

		foreach ( $sources as $source ) {
			$ids = array_merge( $ids, $this->find_ids_in_content( $source ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Find attachment IDs referenced in post content or builder data.
	 *
	 * @since 2.1.0
	 * @param string $content Post content or Elementor data.
	 * @return array<int,int>
	 */
	private function find_ids_in_content( string $content ): array {
		$ids = array();

		if ( '' !== $content ) {
			// Classic editor and core image markup.
			preg_match_all( '/\bwp-image-(\d+)\b/', $content, $matches );
			$ids = array_merge( $ids, $matches[1] );

			preg_match_all( '/\bdata-id="(\d+)"/', $content, $matches );
			$ids = array_merge( $ids, $matches[1] );

			preg_match_all( '/\[gallery[^\]]*\bids="([\d,\s]+)"/', $content, $matches );
			foreach ( $matches[1] as $id_list ) {
				$ids = array_merge( $ids, explode( ',', $id_list ) );
			}

			$ids = array_merge( $ids, $this->find_ids_in_blocks( $content ) );

			// Elementor image controls store the URL and then the attachment ID.
			preg_match_all( '/\{"url":"[^"]*","id":(\d+)/', $content, $matches );
			$ids = array_merge( $ids, $matches[1] );

			$ids = array_merge( $ids, $this->find_ids_by_upload_url( $content ) );
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Find attachment IDs in the attributes of core media blocks.
	 *
	 * @since 2.1.0
	 * @param string $content Post content.
	 * @return array<int,int>
	 */
	private function find_ids_in_blocks( string $content ): array {
		$ids = array();

		preg_match_all( '/<!--\s+wp:(image|cover|media-text|gallery)\s+(\{.*?\})\s+\/?-->/s', $content, $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$attributes = json_decode( $match[2], true );

			if ( ! is_array( $attributes ) ) {
				continue;
			}

			foreach ( self::MEDIA_BLOCK_ATTRIBUTES[ $match[1] ] as $attribute ) {
				$value = $attributes[ $attribute ] ?? null;
				$ids   = array_merge( $ids, is_array( $value ) ? $value : array( $value ) );
			}
		}

		return array_map( 'intval', array_filter( $ids, 'is_numeric' ) );
	}

	/**
	 * Map upload URLs in content, raw or JSON-escaped, to attachment IDs.
	 *
	 * Size and -scaled suffixes are removed first, since attachment_url_to_postid() only
	 * knows the main file. At most IMAGE_FINDER_CONTENT_URLS_MAX distinct URLs are looked up.
	 *
	 * @since 2.1.0
	 * @param string $content Post content or builder data.
	 * @return array<int,int>
	 */
	private function find_ids_by_upload_url( string $content ): array {
		$ids         = array();
		$base_url    = (string) wp_get_upload_dir()['baseurl'];
		$base_scheme = (string) wp_parse_url( $base_url, PHP_URL_SCHEME );
		$base_path   = (string) preg_replace( '#^https?:#i', '', $base_url );
		$pattern     = '#(?:https?:)?' . preg_quote( $base_path, '#' ) . '/[^"\'\s<>()\\\\]+?\.(?:jpe?g|png|gif|webp|avif|heic)\b#i';

		preg_match_all( $pattern, str_replace( '\\/', '/', $content ), $matches );

		foreach ( array_slice( array_unique( $matches[0] ), 0, IMAGE_FINDER_CONTENT_URLS_MAX ) as $url ) {
			$main_url      = (string) preg_replace( '/(?:-\d+x\d+|-scaled)+(\.[a-z0-9]+)$/i', '$1', $url );
			$main_url      = str_starts_with( $main_url, '//' ) ? $base_scheme . ':' . $main_url : $main_url;
			$attachment_id = attachment_url_to_postid( $main_url );

			if ( $attachment_id > 0 ) {
				$ids[] = $attachment_id;
			}
		}

		return $ids;
	}

	/**
	 * Build the WP_Query arguments for every criterion except size.
	 *
	 * @since 2.1.0
	 * @param array<string,mixed> $criteria    Criteria.
	 * @param ?array<int,int>     $restrict_to Only these IDs, or null for any.
	 * @return array<string,mixed>
	 */
	private function build_query_args( array $criteria, ?array $restrict_to ): array {
		$mime_types = array_values( array_intersect( (array) ( $criteria['mime_types'] ?? array() ), Plugin::instance()->get_settings()->get_known_image_mimes() ) );
		$query_args = array(
			'post_type'        => 'attachment',
			'post_status'      => 'inherit',
			'post_mime_type'   => empty( $mime_types ) ? 'image' : $mime_types,
			'fields'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => false,
			'suppress_filters' => true,
		);

		if ( is_array( $restrict_to ) ) {
			$query_args['post__in'] = $restrict_to;
		}

		if ( ! empty( $criteria['author_id'] ) ) {
			$query_args['author'] = (int) $criteria['author_id'];
		}

		$date_clause = array(
			'column'    => 'post_date_gmt',
			'inclusive' => true,
		);

		if ( ! empty( $criteria['uploaded_after'] ) ) {
			$date_clause['after'] = gmdate( 'Y-m-d H:i:s', (int) $criteria['uploaded_after'] );
		}

		if ( ! empty( $criteria['uploaded_before'] ) ) {
			$date_clause['before'] = gmdate( 'Y-m-d H:i:s', (int) $criteria['uploaded_before'] );
		}

		if ( count( $date_clause ) > 2 ) {
			$query_args['date_query'] = array( $date_clause );
		}

		$meta_query = $this->build_state_meta_query( (array) ( $criteria['states'] ?? array() ) );

		if ( ! empty( $meta_query ) ) {
			$query_args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- State lives in post meta; there is nowhere else to filter on it.
		}

		return $query_args;
	}

	/**
	 * Build the meta query for the requested states; every state must hold.
	 *
	 * @since 2.1.0
	 * @param array<int,string> $states States from self::STATES.
	 * @return array<int|string,mixed>
	 */
	private function build_state_meta_query( array $states ): array {
		$clauses     = array();
		$unprotected = array(
			'relation' => 'OR',
			array(
				'key'     => META_PROTECTED,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => META_PROTECTED,
				'value'   => UNPROTECTED_META_VALUES,
				'compare' => 'IN',
			),
		);

		foreach ( array_unique( $states ) as $state ) {
			if ( 'processed' === $state ) {
				$clauses[] = array(
					'key'     => META_PROCESSED_AT,
					'compare' => 'EXISTS',
				);
			} elseif ( 'unprocessed' === $state ) {
				$clauses[] = array(
					'key'     => META_PROCESSED_AT,
					'compare' => 'NOT EXISTS',
				);
			} elseif ( 'protected' === $state ) {
				$clauses[] = array(
					'key'     => META_PROTECTED,
					'value'   => UNPROTECTED_META_VALUES,
					'compare' => 'NOT IN',
				);
			} elseif ( 'unprotected' === $state ) {
				$clauses[] = $unprotected;
			} elseif ( 'has_backup' === $state ) {
				$clauses[] = array(
					'key'     => META_BACKUP,
					'compare' => 'EXISTS',
				);
			} elseif ( 'skip_memo' === $state ) {
				$clauses[] = array(
					'key'     => META_CONVERSION_SKIPPED,
					'compare' => 'EXISTS',
				);
			} elseif ( 'candidate' === $state ) {
				$clauses[] = array(
					'key'     => META_PROCESSED_AT,
					'compare' => 'NOT EXISTS',
				);
				$clauses[] = $unprotected;
			} else {
				// Unknown states are rejected by the ability's input schema.
			}
		}

		if ( count( $clauses ) > 1 ) {
			$clauses['relation'] = 'AND';
		}

		return $clauses;
	}

	/**
	 * Keep the attachments at least $min_bytes in size and $min_longest_edge on their longest side.
	 *
	 * A zero threshold is ignored.
	 *
	 * @since 2.1.0
	 * @param array<int,int> $ids              Attachment IDs.
	 * @param int            $min_bytes        Minimum file size in bytes, or 0.
	 * @param int            $min_longest_edge Minimum longest edge in pixels, or 0.
	 * @return array<int,int>
	 */
	private function filter_by_size( array $ids, int $min_bytes, int $min_longest_edge ): array {
		update_meta_cache( 'post', $ids );

		return array_values(
			array_filter(
				$ids,
				function ( int $id ) use ( $min_bytes, $min_longest_edge ): bool {
					$metadata     = wp_get_attachment_metadata( $id );
					$metadata     = is_array( $metadata ) ? $metadata : array();
					$longest_edge = max( (int) ( $metadata['width'] ?? 0 ), (int) ( $metadata['height'] ?? 0 ) );
					$bytes        = get_attachment_bytes( $id, $metadata );

					return $bytes >= $min_bytes && $longest_edge >= $min_longest_edge;
				}
			)
		);
	}
}
