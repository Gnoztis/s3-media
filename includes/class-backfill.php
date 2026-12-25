<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Automatic backfill of images that belong to posts.
 *
 * Only attachments whose parent is a post of type "post" take part: featured
 * images and images uploaded into a post. Images of pages, other post types,
 * unattached media library items are not touched (yet).
 *
 * Runs by itself on WP-Cron: every tick registers a small batch of candidates
 * (mapping + queue); the normal queue worker uploads and verifies them.
 */
final class Backfill {

	public const HOOK = 's3m_backfill_tick';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'auto_step' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	/**
	 * WP-Cron fallback: if the scheduled tick is overdue (cron is not running on
	 * the site, loopback is blocked, external cron is late), run it inline. A
	 * transient lock keeps it to one tick per minute.
	 */
	public static function maybe_run(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$next = wp_next_scheduled( self::HOOK );

		if ( $next && $next > time() ) {
			return;
		}

		if ( get_transient( 's3m_backfill_lock' ) ) {
			return;
		}

		set_transient( 's3m_backfill_lock', 1, 60 );
		self::auto_step();
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( time() + 60, self::HOOK );
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, Config::CRON_SCHEDULE, self::HOOK );
		}
	}

	/**
	 * One automatic tick: registers up to s3m_backfill_per_tick candidates.
	 * Does nothing while S3 is disabled or not configured.
	 */
	public static function auto_step(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$limit = max( 1, min( 100, (int) apply_filters( 's3m_backfill_per_tick', 20 ) ) );

		$r = self::apply( $limit );

		update_option( 's3m_backfill_last', array( 'time' => time(), 'limit' => $limit, 'queued' => (int) $r['queued'], 'left' => (int) $r['left'] ), false );
	}

	/**
	 * Images attached to posts only.
	 *
	 * @return array{total:int,registered:int,candidates:int}
	 */
	public static function stats(): array {
		global $wpdb;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p INNER JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent AND parent.post_type = %s
				 WHERE p.post_type='attachment' AND p.post_status='inherit' AND p.post_mime_type LIKE %s",
				'post',
				'image/%'
			)
		);

		$registered = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent AND parent.post_type = %s
				 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type='attachment' AND p.post_status='inherit' AND p.post_mime_type LIKE %s",
				'post',
				Config::META_KEY,
				'image/%'
			)
		);

		$not_uploaded = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent AND parent.post_type = %s
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type='attachment' AND p.post_status='inherit' AND p.post_mime_type LIKE %s
				 AND ( m.meta_id IS NULL OR m.meta_value NOT LIKE %s AND m.meta_value NOT LIKE %s )",
				'post',
				Config::META_KEY,
				'image/%',
				'%"status";s:8:"uploaded";%', '%"status";s:7:"missing";%'
			)
		);

		return array(
			'total'      => $total,
			'registered' => $registered,
			'candidates' => max( 0, $not_uploaded ),
		);
	}

	/**
	 * @param int $limit Max attachments to look at; 0 = all.
	 * @return array{candidates:int,bytes:int}
	 */
	public static function dry_run( int $limit = 0 ): array {
		$ids     = self::candidate_ids( $limit );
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
			$id   = (int) $id;
			$meta = get_post_meta( $id, Config::META_KEY, true );

			if ( ! is_array( $meta ) || empty( $meta['generations'] ) ) {
				$snap = $storage->register_attachment( $id, array( 'source' => 'backfill' ) );
			} else {
				// Already registered but not uploaded (local_only / queued / failed): push it again.
				$snap = $storage->offload_attachment( $id, array( 'async' => true, 'force' => true ) );
			}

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
		global $wpdb;

		$max = $limit > 0 ? $limit : 100000;

		// Not uploaded yet: no _s3m meta, or meta exists but its status is not uploaded
		// (local_only, queued, failed - e.g. a lost queue job). Same joins as stats().
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent AND parent.post_type = %s
			 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			 WHERE p.post_type='attachment' AND p.post_status='inherit' AND p.post_mime_type LIKE %s
			 AND ( m.meta_id IS NULL OR m.meta_value NOT LIKE %s AND m.meta_value NOT LIKE %s )
			 ORDER BY p.ID ASC LIMIT %d",
			'post',
			Config::META_KEY,
			'image/%',
			'%"status";s:8:"uploaded";%', '%"status";s:7:"missing";%',
			$max
		) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * What candidate_ids() sees right now (for the Diagnostics tab).
	 *
	 * @return array<int,int>
	 */
	public static function sample(): array {
		return array_slice( self::candidate_ids( 5 ), 0, 5 );
	}
}
