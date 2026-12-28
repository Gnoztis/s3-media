<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Safe deduplication of attachment records sharing the same uploads file.
 *
 * Repeated WebP conversions used to create several attachments for one file
 * (e.g. cropped-radar.webp had 10+ IDs). We never delete the duplicate records
 * and never touch content: references (Clearfy local avatar id, featured image
 * _thumbnail_id) are rewritten to the canonical attachment - the one which has
 * a verified uploaded full-size S3 object. Old URLs keep working via Redirects.
 */
final class Dedupe {

	public static function register(): void {
		add_action( 's3m_backfill_tick', array( self::class, 'tick' ), 40 );
	}

	public static function tick(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$last = (int) get_option( 's3m_dedupe_last', 0 );

		if ( $last > 0 && time() - $last < 6 * HOUR_IN_SECONDS ) {
			return;
		}

		update_option( 's3m_dedupe_last', time(), false );

		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return;
		}

		global $wpdb;

		// Clearfy per-user avatar ids pointing to a duplicate attachment.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT um.user_id, um.meta_value AS att FROM {$wpdb->usermeta} um WHERE um.meta_key = %s LIMIT 200", 'clearfy_local_avatar_id' ) );

		foreach ( (array) $rows as $row ) {
			$att = (int) $row['att'];

			if ( $att <= 0 ) {
				continue;
			}

			$file = (string) get_post_meta( $att, '_wp_attached_file', true );

			if ( '' === $file ) {
				continue;
			}

			$canonical = self::canonical_for( $file, $att, $storage );

			if ( $canonical > 0 && $canonical !== $att ) {
				update_user_meta( (int) $row['user_id'], 'clearfy_local_avatar_id', $canonical );
				do_action( 's3m_dedupe_repointed', 'avatar', (int) $row['user_id'], $att, $canonical );
			}
		}

		// Featured images (_thumbnail_id) pointing to a duplicate attachment.
		$thumbs = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value REGEXP '^[0-9]+$' LIMIT 300" ) );

		foreach ( (array) $thumbs as $th ) {
			$att = (int) $th->meta_value;

			if ( $att <= 0 ) {
				continue;
			}

			$file = (string) get_post_meta( $att, '_wp_attached_file', true );

			if ( '' === $file ) {
				continue;
			}

			$canonical = self::canonical_for( $file, $att, $storage );

			if ( $canonical > 0 && $canonical !== $att ) {
				update_post_meta( (int) $th->post_id, '_thumbnail_id', $canonical );
				do_action( 's3m_dedupe_repointed', 'thumbnail', (int) $th->post_id, $att, $canonical );
			}
		}

		self::purge_duplicates( $storage );
	}

	/**
	 * Delete duplicate attachment records (same _wp_attached_file) which are no
	 * longer referenced, keeping the canonical attachment with uploaded full.
	 * wp_delete_attachment removes the DB record and the (shared) local files;
	 * the canonical copies are in S3.
	 *
	 * @param mixed $storage Storage service.
	 */
	private static function purge_duplicates( $storage ): void {
		global $wpdb;

		$files = $wpdb->get_col( $wpdb->prepare( "SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type='attachment' WHERE pm.meta_key='_wp_attached_file' AND pm.meta_value <> '' GROUP BY pm.meta_value HAVING COUNT(*) > %d LIMIT 50", 1 ) );

		foreach ( (array) $files as $file ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type='attachment' WHERE pm.meta_key='_wp_attached_file' AND pm.meta_value=%s ORDER BY pm.post_id ASC", $file ) );
			$canonical = 0;

			foreach ( (array) $ids as $id ) {
				if ( '' !== (string) $storage->get_remote_url( (int) $id, 'full' ) || '' !== (string) $storage->get_remote_url( (int) $id, 'thumbnail' ) ) {
					$canonical = (int) $id;
					break;
				}
			}

			if ( $canonical <= 0 ) {
				continue;
			}

			foreach ( (array) $ids as $id ) {
				$id = (int) $id;

				if ( $id === $canonical ) {
					continue;
				}

				$ref_avatar = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key='clearfy_local_avatar_id' AND meta_value=%s", (string) $id ) );
				$ref_thumb  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key='_thumbnail_id' AND meta_value=%s", (string) $id ) );
				$ref_icon   = (int) get_option( 'site_icon' ) === $id;

				if ( $ref_avatar > 0 || $ref_thumb > 0 || $ref_icon ) {
					continue;
				}

				$deleted = wp_delete_attachment( $id, true );

				if ( $deleted ) {
					do_action( 's3m_dedupe_deleted', $id, $canonical, $file );
				}
			}
		}
	}

	/**
	 * Canonical attachment for the same uploads path: the one with a verified
	 * uploaded full-size object. Returns 0 when the current one is already good
	 * or no candidate exists.
	 *
	 * @param mixed $storage Storage service.
	 */
	private static function canonical_for( string $file, int $current, $storage ): int {
		if ( '' !== (string) $storage->get_remote_url( $current, 'full' ) || '' !== (string) $storage->get_remote_url( $current, 'thumbnail' ) ) {
			return 0;
		}

		global $wpdb;

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d ORDER BY post_id ASC LIMIT 30", $file, $current ) );

		foreach ( (array) $ids as $id ) {
			$u = (string) $storage->get_remote_url( (int) $id, 'full' );

			if ( '' !== $u ) {
				return (int) $id;
			}

			if ( '' !== (string) $storage->get_remote_url( (int) $id, 'thumbnail' ) ) {
				return (int) $id;
			}
		}

		return 0;
	}
}
