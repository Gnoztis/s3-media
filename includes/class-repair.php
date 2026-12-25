<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Repair generations that were marked uploaded while the full-size object was
 * skipped: build_objects() silently omits unreadable files, so if the full file
 * was not readable at registration time the generation contained only sizes.
 * Later the full file can exist locally again (or always existed) and stays
 * local while the attachment is "uploaded". This tick adds the missing object
 * to the active generation and queues the upload again.
 */
final class Repair {

	public static function register(): void {
		add_action( 's3m_backfill_tick', array( self::class, 'tick' ), 20 );
	}

	public static function tick(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		global $wpdb;

		$limit = (int) apply_filters( 's3m_repair_per_tick', 20 );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s ORDER BY post_id DESC LIMIT %d", Config::META_KEY, '%"status";s:8:"uploaded";%', $limit ) );
		$up    = wp_get_upload_dir();
		$basedir = trailingslashit( (string) ( $up['basedir'] ?? '' ) );

		foreach ( (array) $ids as $id ) {
			$id   = (int) $id;
			$meta = get_post_meta( $id, Config::META_KEY, true );

			if ( ! is_array( $meta ) || empty( $meta['active_generation'] ) || empty( $meta['generations'] ) ) {
				continue;
			}

			$file = (string) get_post_meta( $id, '_wp_attached_file', true );

			if ( '' === $file ) {
				continue;
			}

			$abs = $basedir . $file;

			if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
				continue;
			}

			$gen = (string) $meta['active_generation'];

			if ( empty( $meta['generations'][ $gen ] ) ) {
				continue;
			}

			$record  = $meta['generations'][ $gen ];
			$objects = is_array( $record['objects'] ?? null ) ? $record['objects'] : array();
			$found   = null;

			foreach ( $objects as $i => $object ) {
				if ( (string) ( $object['relative'] ?? '' ) === $file ) {
					$found = $i;
					break;
				}
			}

			if ( null !== $found && ! empty( $objects[ $found ]['uploaded'] ) ) {
				continue;
			}

			if ( null === $found ) {
				$mime    = (string) get_post_mime_type( $id );
				$objects[] = array(
					'relative' => $file,
					'file'     => $abs,
					'key'      => Config::prefix() . dirname( $file ) . '/' . $id . '/' . $gen . '/' . basename( $file ),
					'mime'     => $mime,
					'bytes'    => (int) filesize( $abs ),
					'sha256'   => (string) hash_file( 'sha256', $abs ),
					'uploaded' => false,
				);
			} else {
				$objects[ $found ]['uploaded'] = false;
				unset( $objects[ $found ]['uploaded_at'] );
			}

			$record['objects']    = $objects;
			$record['status']     = 'queued';
			$record['last_error'] = '';
			$meta['generations'][ $gen ] = $record;
			$meta['status']       = 'queued';
			$meta['last_error']   = '';

			update_post_meta( $id, Config::META_KEY, $meta );
			Queue::enqueue( $id, $gen, 'upload' );
		}
	}
}
