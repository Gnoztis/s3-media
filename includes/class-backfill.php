<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Web backfill: registers existing image attachments for offload in batches.
 *
 * Nothing runs automatically: the admin sees the counts and bytes first, then
 * presses the button. Registration only builds the mapping and queues uploads;
 * the normal queue worker does the S3 work with its usual retry rules.
 */
final class Backfill {

	/**
	 * @return array{total:int,registered:int,candidates:int}
	 */
	public static function stats(): array {
		global $wpdb;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE %s", 'image/%' )
		);

		$registered = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type='attachment' AND p.post_status='inherit' AND p.post_mime_type LIKE 'image/%'",
				Config::META_KEY
			)
		);

		return array(
			'total'      => $total,
			'registered' => $registered,
			'candidates' => max( 0, $total - $registered ),
		);
	}

	/**
	 * @param int $limit Max attachments to look at; 0 = all.
	 * @return array{candidates:int,bytes:int}
	 */
	public static function dry_run( int $limit = 0 ): array {
		$ids = self::candidate_ids( $limit );
		$uploads = wp_get_upload_dir();
		$bytes   = 0;

		foreach ( $ids as $id ) {
			$file = (string) get_post_meta( (int) $id, '_wp_attached_file', true );

			if ( '' !== $file ) {
				$path = trailingslashit( (string) $uploads['basedir'] ) . $file;

				if ( is_readable( $path ) ) {
					$bytes += (int) filesize( $path );
				}
			}
		}

		return array( 'candidates' => count( $ids ), 'bytes' => $bytes );
	}

	/**
	 * Registers up to $limit candidates and queues their upload.
	 *
	 * @return array{queued:int,left:int}
	 */
	public static function apply( int $limit = 50 ): array {
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return array( 'queued' => 0, 'left' => 0 );
		}

		$ids   = self::candidate_ids( $limit );
		$added = 0;

		foreach ( $ids as $id ) {
			$snap = $storage->register_attachment( (int) $id, array( 'source' => 'backfill' ) );

			if ( in_array( $snap['status'] ?? '', array( 'queued', 'local_only' ), true ) ) {
				$added++;
			}
		}

		$stats = self::stats();

		return array( 'queued' => $added, 'left' => $stats['candidates'] );
	}

	/**
	 * @return int[]
	 */
	private static function candidate_ids( int $limit ): array {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			'posts_per_page' => $limit > 0 ? $limit : -1,
			'meta_query'     => array(
				array(
					'key'     => Config::META_KEY,
					'compare' => 'NOT EXISTS',
				),
			),
		);

		return array_map( 'intval', get_posts( $args ) );
	}
}
