<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Uploads leftovers (Modern Minify .webp sidecars, fonts, PDFs and other files
 * which are neither an attachment original nor a registered size). Scans
 * uploads by a sorted relative-path cursor and enqueues file jobs into the
 * shared s3m_jobs queue (operation "file", generation = md5 of the path). The
 * worker uploads them via Files::offload_file(); so the Queue status and the
 * worker failure/retry logic cover them too.
 */
final class File_Scan {

	public const JOBS_OPTION = 's3m_file_jobs';

	public static function register(): void {
		add_action( 's3m_backfill_tick', array( self::class, 'tick' ), 30 );
	}

	public static function tick(): void {
		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		// One scan round per 12 hours: the cursor is empty between rounds.
		if ( '' === (string) get_option( 's3m_filescan_cursor', '' ) && time() < (int) get_option( 's3m_filescan_next_round', 0 ) ) {
			return;
		}

		// Watermark: do not grow the queue faster than the worker drains it.
		$qc = Queue::counts();

		if ( ( (int) $qc['queued'] + (int) $qc['running'] ) >= (int) apply_filters( 's3m_filescan_queue_watermark', 30 ) ) {
			return;
		}

		$up      = wp_get_upload_dir();
		$basedir = trailingslashit( (string) ( $up['basedir'] ?? '' ) );

		if ( '' === $basedir || ! is_dir( $basedir ) ) {
			return;
		}

		// Repair entries whose path lost dots (old map bug): find the real file by dotless name
		// and retry its failed job.
		global $wpdb;

		$jobs_fix = get_option( self::JOBS_OPTION, array() );

		if ( is_array( $jobs_fix ) ) {
			foreach ( $jobs_fix as $h => $r ) {
				if ( is_string( $r ) && '' !== $r && ! is_file( $basedir . $r ) && false === strpos( basename( $r ), '.' ) ) {
					$dir = dirname( $basedir . $r );
					$want = str_replace( '.', '', basename( $r ) );
					$real = '';

					foreach ( (array) @scandir( $dir ) as $fn ) {
						if ( str_replace( '.', '', (string) $fn ) === $want ) {
							$real = dirname( $r ) . '/' . $fn;
							break;
						}
					}

					if ( '' !== $real ) {
						$jobs_fix[ $h ] = $real;
						$wpdb->update( Queue::table(), array( 'status' => 'queued', 'attempts' => 0, 'next_at' => time(), 'last_error' => '' ), array( 'generation' => $h, 'operation' => 'file', 'status' => 'failed' ) );
					}
				}
			}

			update_option( self::JOBS_OPTION, $jobs_fix, false );
		}

		self::repair_dotless_file_map();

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

		$cursor   = (string) get_option( 's3m_filescan_cursor', '' );
		$limit    = (int) apply_filters( 's3m_filescan_per_tick', 200 );
		$queued   = 0;
		$checked  = 0;
		$jobs     = get_option( self::JOBS_OPTION, array() );
		$jobs     = is_array( $jobs ) ? $jobs : array();

		foreach ( $files as $rel ) {
			if ( '' !== $cursor && strcmp( $rel, $cursor ) <= 0 ) {
				continue;
			}

			$cursor = $rel;
			$checked++;
			$path = $basedir . $rel;

			if ( self::is_attachment_file( $rel ) ) {
				if ( $checked >= 4000 ) {
					break;
				}
				continue;
			}

			if ( '' !== Files::url( $path ) ) {
				if ( $checked >= 4000 ) {
					break;
				}
				continue;
			}

			$hash = md5( $rel );

			if ( isset( $jobs[ $hash ] ) ) {
				continue;
			}

			$jobs[ $hash ] = $rel;
			Queue::enqueue( 0, $hash, 'file' );
			$queued++;

			if ( $queued >= $limit || $checked >= 4000 ) {
				break;
			}
		}

		update_option( self::JOBS_OPTION, $jobs, false );
		update_option( 's3m_filescan_cursor', $cursor, false );

		if ( count( $files ) > 0 && $cursor === $files[ count( $files ) - 1 ] ) {
			delete_option( 's3m_filescan_cursor' );
			update_option( 's3m_filescan_next_round', time() + 12 * HOUR_IN_SECONDS, false );
		}
	}

	/**
	 * Worker callback for one file job.
	 *
	 * @param object $job Queue row.
	 * @return array{ok:bool,retry:bool,error:string}
	 */
	public static function run_job( object $job ): array {
		$hash  = (string) ( $job->generation ?? '' );
		$jobs  = get_option( self::JOBS_OPTION, array() );
		$jobs  = is_array( $jobs ) ? $jobs : array();
		$rel   = isset( $jobs[ $hash ] ) ? (string) $jobs[ $hash ] : '';
		$up    = wp_get_upload_dir();
		$path  = trailingslashit( (string) ( $up['basedir'] ?? '' ) ) . $rel;

		if ( '' === $rel || ! is_file( $path ) ) {
			unset( $jobs[ $hash ] );
			update_option( self::JOBS_OPTION, $jobs, false );
			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		if ( '' !== Files::url( $path ) ) {
			unset( $jobs[ $hash ] );
			update_option( self::JOBS_OPTION, $jobs, false );
			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		$r = Files::offload_file( $path );

		if ( ! empty( $r['url'] ) ) {
			unset( $jobs[ $hash ] );
			update_option( self::JOBS_OPTION, $jobs, false );
			update_option( 's3m_filescan_done', (int) get_option( 's3m_filescan_done', 0 ) + 1, false );
			do_action( 's3m_filescan_offloaded', $rel, $r );
			self::prune_empty_dirs( dirname( $path ) );
			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		return array( 'ok' => false, 'retry' => true, 'error' => (string) ( $r['error'] ?? 'file upload failed' ) );
	}

	/** Remove empty uploads subfolders after a file was moved (never the uploads root). */
	private static function prune_empty_dirs( string $dir ): void {
		$up   = wp_get_upload_dir();
		$root = rtrim( str_replace( '\\', '/', (string) ( $up['basedir'] ?? '' ) ), '/' );
		$dir  = rtrim( str_replace( '\\', '/', $dir ), '/' );

		while ( '' !== $dir && $dir !== $root && str_starts_with( $dir, $root . '/' ) ) {
			if ( ! is_dir( $dir ) || is_link( $dir ) ) {
				return;
			}

			$items = @scandir( $dir );

			if ( ! is_array( $items ) || count( array_diff( $items, array( '.', '..' ) ) ) > 0 ) {
				return;
			}

			if ( ! @rmdir( $dir ) ) {
				return;
			}

			$dir = dirname( $dir );
		}
	}

	/**
	 * Original attachment or one of its generated sizes -> handled by the
	 * attachment generation mapping, not by the generic Files mapping.
	 */
	private static $attached_files = null;
	private static $size_names = null;

	/** Uploaded Files-map entries whose path lost dots: alias them to the real _wp_attached_file path. */
	private static function repair_dotless_file_map(): void {
		$map = get_option( Files::OPTION, array() );

		if ( ! is_array( $map ) || array() === $map ) {
			return;
		}

		global $wpdb;
		$changed = false;

		foreach ( $map as $rel => $entry ) {
			$rel = (string) $rel;

			if ( '' === $rel || false !== strpos( basename( $rel ), '.' ) ) {
				continue;
			}

			if ( 'uploaded' !== ( $entry['status'] ?? '' ) ) {
				continue;
			}

			$cand = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND REPLACE(meta_value,'.','')=%s LIMIT 1", str_replace( '.', '', $rel ) ) );

			if ( is_string( $cand ) && '' !== $cand && $cand !== $rel && ! isset( $map[ $cand ] ) ) {
				$map[ $cand ] = $entry;
				unset( $map[ $rel ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			update_option( Files::OPTION, $map, false );
		}
	}

	/** Load attached-file paths and attachment size basenames once per request/tick. */
	private static function load_attachment_names(): void {
		if ( null !== self::$attached_files ) {
			return;
		}

		global $wpdb;
		self::$attached_files = array();
		self::$size_names = array();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", '_wp_attached_file', '_wp_attachment_metadata' ) );

		foreach ( (array) $rows as $row ) {
			if ( '_wp_attached_file' === $row->meta_key ) {
				self::$attached_files[ (string) $row->meta_value ] = (int) $row->post_id;
				continue;
			}

			$m = maybe_unserialize( $row->meta_value );

			if ( ! is_array( $m ) ) {
				continue;
			}

			foreach ( (array) ( $m['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) ) {
					self::$size_names[ basename( (string) $size['file'] ) ] = true;
				}
			}

			if ( ! empty( $m['original_image'] ) ) {
				self::$size_names[ basename( (string) $m['original_image'] ) ] = true;
			}
		}
	}

	/**
	 * Original attachment or one of its generated sizes -> handled by the
	 * attachment generation mapping, not by the generic Files mapping.
	 */
	private static function is_attachment_file( string $rel ): bool {
		self::load_attachment_names();

		if ( isset( self::$attached_files[ $rel ] ) ) {
			// Image attachments and their sizes are handled by the _s3m generation mapping.
			// Other attachments (txt, yaml, pdf, archives...) go through the Files mapping.
			return str_starts_with( (string) get_post_mime_type( self::$attached_files[ $rel ] ), 'image/' );
		}

		return isset( self::$size_names[ basename( $rel ) ] );
	}
}
