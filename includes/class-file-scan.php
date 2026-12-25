<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Uploads leftovers (Modern Minify .webp sidecars, fonts and other files which
 * are neither an attachment original nor a registered size) are not covered by
 * the attachment backfill. This tick walks uploads and offloads them via the
 * generic Files mapping, 20 files per tick, by a sorted relative-path cursor.
 */
final class File_Scan {

	public static function register(): void {
		add_action( 's3m_backfill_tick', array( self::class, 'tick' ), 30 );
	}

	public static function tick(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$up      = wp_get_upload_dir();
		$basedir = trailingslashit( (string) ( $up['basedir'] ?? '' ) );

		if ( '' === $basedir || ! is_dir( $basedir ) ) {
			return;
		}

		$files = array();

		try {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $basedir, \FilesystemIterator::SKIP_DOTS ) );

			foreach ( $iterator as $info ) {
				if ( ! $info->isFile() ) {
					continue;
				}

				$rel = ltrim( str_replace( '\\', '/', substr( (string) $info->getPathname(), strlen( $basedir ) ) ), '/' );

				if ( '' === $rel || '.' === $rel[0] ) {
					continue;
				}

				$files[] = $rel;
			}
		} catch ( \Throwable $e ) {
			return;
		}

		sort( $files, SORT_STRING );

		$cursor  = (string) get_option( 's3m_filescan_cursor', '' );
		$checked = 0;
		$limit   = (int) apply_filters( 's3m_filescan_per_tick', 500 );

		foreach ( $files as $rel ) {
			if ( '' !== $cursor && strcmp( $rel, $cursor ) <= 0 ) {
				continue;
			}

			$cursor = $rel;
			$path   = $basedir . $rel;
			$checked++;

			if ( self::is_attachment_file( $rel ) ) {
				if ( $checked >= 2000 ) {
					break;
				}
				continue;
			}

			if ( '' !== Files::url( $path ) ) {
				if ( $checked >= $limit ) {
					break;
				}
				continue;
			}

			$r = Files::offload_file( $path );

			if ( ! empty( $r['url'] ) ) {
				update_option( 's3m_filescan_done', (int) get_option( 's3m_filescan_done', 0 ) + 1, false );
				do_action( 's3m_filescan_offloaded', $rel, $r );
			}

			if ( $checked >= $limit ) {
				break;
			}
		}

		update_option( 's3m_filescan_cursor', $cursor, false );

		if ( count( $files ) > 0 && $cursor === $files[ count( $files ) - 1 ] ) {
			delete_option( 's3m_filescan_cursor' );
		}
	}

	/**
	 * Original attachment or one of its generated sizes -> handled by the
	 * attachment generation mapping, not by the generic Files mapping.
	 */
	private static function is_attachment_file( string $rel ): bool {
		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $rel ) );

		if ( $found ) {
			return true;
		}

		$base = basename( $rel );
		$like = '%' . $wpdb->esc_like( $base ) . '%';
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND meta_value LIKE %s LIMIT 1", $like ) );

		return (bool) $found;
	}
}
