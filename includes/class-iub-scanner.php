<?php
/**
 * Finds image attachments larger than a byte limit.
 *
 * @package img-under-100kb
 */

defined( 'ABSPATH' ) || exit;

class IUB_Scanner {

	/**
	 * Safety cap: never examine more attachments than this per scan.
	 */
	const MAX_SCAN = 5000;

	/**
	 * Scan the media library and return every JPEG/PNG/WebP attachment
	 * whose full-size file is larger than $limit_bytes.
	 *
	 * @param int $limit_bytes Size limit in bytes.
	 * @return array[] List of image descriptors.
	 */
	public static function find_oversized( $limit_bytes ) {
		$items = [];
		$page  = 1;
		$done  = false;

		while ( ! $done ) {
			$query = new WP_Query( [
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => [ 'image/jpeg', 'image/png', 'image/webp' ],
				'posts_per_page' => 200,
				'paged'          => $page,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			] );

			$ids = $query->posts;

			foreach ( $ids as $id ) {
				$file = get_attached_file( $id );
				if ( ! $file || ! is_file( $file ) ) {
					continue;
				}

				clearstatcache( true, $file );
				$size = (int) filesize( $file );
				if ( $size <= $limit_bytes ) {
					continue;
				}

				$info  = @getimagesize( $file );
				$thumb = wp_get_attachment_image_src( $id, 'thumbnail' );

				$items[] = [
					'id'         => (int) $id,
					'title'      => get_the_title( $id ) ?: __( '(no title)', 'img-under-100kb' ),
					'url'        => wp_get_attachment_url( $id ),
					'thumb'      => $thumb ? $thumb[0] : wp_get_attachment_url( $id ),
					'mime'       => (string) get_post_mime_type( $id ),
					'size'       => $size,
					'width'      => is_array( $info ) ? (int) $info[0] : 0,
					'height'     => is_array( $info ) ? (int) $info[1] : 0,
					'has_backup' => (bool) get_post_meta( $id, IUB_Engine::META_BACKUP, true ),
				];

				if ( count( $items ) >= self::MAX_SCAN ) {
					$done = true;
					break;
				}
			}

			if ( count( $ids ) < 200 || $done ) {
				$done = true;
			} else {
				$page++;
			}
		}

		return $items;
	}
}