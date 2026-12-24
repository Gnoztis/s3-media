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
		add_action( 'init', array( self::class, 'maybe_run' ), 35 );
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
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			'posts_per_page' => $limit > 0 ? $limit * 4 : -1,
			'meta_query'     => array(
				array(
					'key'     => Config::META_KEY,
					'compare' => 'NOT EXISTS',
				),
			),
		);

		$out = array();

		foreach ( get_posts( $args ) as $id ) {
			$id     = (int) $id;
			$parent = (int) wp_get_post_parent_id( $id );

			// post_mime_type in WP_Query is an exact match: 'image' matches nothing.
			// Filter the image MIME here, after an unfiltered ID query.
			if ( $parent > 0 && 'post' === get_post_type( $parent ) && str_starts_with( (string) get_post_mime_type( $id ), 'image/' ) ) {
				$out[] = $id;
			}

			if ( $limit > 0 && count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}
}
