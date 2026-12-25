<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Public storage service (API 1.0) of S3 Media.
 *
 * WordPress attachment meta stays untouched: _wp_attached_file and
 * _wp_attachment_metadata keep pointing at the local upload. This service keeps
 * its own mapping in _s3m (generation -> objects -> S3 keys) and
 * only a verified, complete generation may switch public URLs to S3.
 */
final class Storage {

	/**
	 * @param int   $attachment_id Attachment ID.
	 * @param array $args          {post_id?,source?,idempotency_key?,metadata_hash?}
	 * @return array<string,mixed>
	 */
	public function register_attachment( int $attachment_id, array $args = array() ): array {
		$post = get_post( $attachment_id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return $this->error_snapshot( $attachment_id, 'not_attachment' );
		}

		$meta = $this->meta( $attachment_id );

		if ( ! empty( $meta['generations'] ) && ! empty( $meta['active_generation'] ) ) {
			return $this->snapshot( $attachment_id );
		}

		// wp_generate_attachment_metadata filter runs before WordPress saves the
		// metadata: use the array passed in, otherwise the sizes list would be empty
		// and only the original file would go to S3.
		$objects = $this->build_objects( $attachment_id, is_array( $args['metadata'] ?? null ) ? $args['metadata'] : null );

		if ( array() === $objects ) {
			$meta = array(
				'schema_version' => Config::SCHEMA,
				'status'         => 'missing',
				'generations'    => array(),
				'last_error'     => 'no image files found for this attachment',
				'updated_at'     => time(),
			);
			$this->save_meta( $attachment_id, $meta );

			return $this->error_snapshot( $attachment_id, 'no_files' );
		}

		$generation = $this->next_generation();
		$record     = array(
			'generation' => $generation,
			'status'     => 'local_only',
			'objects'    => $this->mark_pending( $objects ),
			'created_at' => time(),
			'attempts'   => 0,
			'last_error' => '',
		);

		$meta = array(
			'schema_version'    => Config::SCHEMA,
			'status'            => 'local_only',
			'generations'       => array( $generation => $record ),
			'active_generation' => null,
			'previous_generation' => null,
			'created_by'        => 's3m',
			'source'            => sanitize_key( (string) ( $args['source'] ?? '' ) ),
			'idempotency_key'   => sanitize_text_field( (string) ( $args['idempotency_key'] ?? '' ) ),
			'updated_at'        => time(),
		);

		$this->save_meta( $attachment_id, $meta );

		if ( Config::enabled() && Config::is_configured() ) {
			$this->queue_upload( $attachment_id, $generation, $meta );
		}

		do_action( 's3m_registered', $attachment_id, $this->snapshot( $attachment_id ) );

		return $this->snapshot( $attachment_id );
	}

	/**
	 * @param int   $attachment_id Attachment ID.
	 * @param array $args          {async?:bool,force?:bool}
	 * @return array<string,mixed>
	 */
	public function offload_attachment( int $attachment_id, array $args = array() ): array {
		if ( ! $this->is_available() ) {
			return $this->error_snapshot( $attachment_id, 's3_unavailable' );
		}

		$meta = $this->meta( $attachment_id );

		if ( empty( $meta['generations'] ) ) {
			$this->register_attachment( $attachment_id, array( 'source' => 'offload' ) );
			$meta = $this->meta( $attachment_id );
		}

		$generation = (string) ( $meta['active_generation'] ?? '' );
		$record     = $generation !== '' ? ( $meta['generations'][ $generation ] ?? null ) : null;

		if ( ! is_array( $record ) ) {
			$generation = (string) array_key_last( $meta['generations'] );
			$record     = $meta['generations'][ $generation ] ?? null;
		}

		if ( ! is_array( $record ) ) {
			return $this->error_snapshot( $attachment_id, 'not_registered' );
		}

		$force = ! empty( $args['force'] );

		if ( 'uploaded' === ( $record['status'] ?? '' ) && ! $force ) {
			return $this->snapshot( $attachment_id );
		}

		if ( $force ) {
			$record['objects'] = $this->mark_pending( $record['objects'] ?? array() );
		}

		$record['status']     = 'queued';
		$record['last_error'] = '';
		$meta['generations'][ $generation ] = $record;
		$meta['status']       = 'queued';
		$meta['last_error']   = '';
		$this->save_meta( $attachment_id, $meta );

		Queue::enqueue( $attachment_id, $generation, 'upload' );

		$async = array_key_exists( 'async', $args ) ? (bool) $args['async'] : true;

		if ( ! $async ) {
			Queue::run_for_attachment( $attachment_id, 'upload' );
		}

		return $this->snapshot( $attachment_id );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function status( int $attachment_id ): array {
		return $this->snapshot( $attachment_id );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function wait_for_offload( int $attachment_id, int $timeout_seconds = 0 ): array {
		$timeout = max( 0, min( 120, $timeout_seconds ) );

		$snapshot = $this->snapshot( $attachment_id );

		if ( 0 === $timeout || in_array( $snapshot['status'], array( 'uploaded', 'deleted', 'local_only' ), true ) ) {
			return $snapshot;
		}

		$deadline = microtime( true ) + $timeout;

		while ( microtime( true ) < $deadline ) {
			Queue::run_for_attachment( $attachment_id, 'upload' );
			$snapshot = $this->snapshot( $attachment_id );

			if ( 'uploaded' === $snapshot['status'] ) {
				return $snapshot;
			}

			$meta = $this->meta( $attachment_id );
			$gen  = (string) ( $meta['active_generation'] ?? array_key_last( $meta['generations'] ?? array() ) );
			$rec  = $meta['generations'][ $gen ] ?? array();

			if ( 'failed' === ( $rec['status'] ?? '' ) && (int) ( $rec['attempts'] ?? 0 ) >= Queue::MAX_ATTEMPTS ) {
				return $snapshot;
			}

			usleep( 300000 );
		}

		return $this->snapshot( $attachment_id );
	}

	/**
	 * New generation from the current local files; the old one keeps serving
	 * until the new one is uploaded and verified.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $args          {async?:bool}
	 * @return array<string,mixed>
	 */
	public function replace_attachment( int $attachment_id, array $args = array() ): array {
		$meta = $this->meta( $attachment_id );

		if ( empty( $meta['generations'] ) ) {
			return $this->error_snapshot( $attachment_id, 'not_registered' );
		}

		$objects = $this->build_objects( $attachment_id );

		if ( array() === $objects ) {
			return $this->error_snapshot( $attachment_id, 'no_files' );
		}

		$generation = $this->next_generation();
		$old        = (string) ( $meta['active_generation'] ?? '' );

		$meta['generations'][ $generation ] = array(
			'generation' => $generation,
			'status'     => 'queued',
			'objects'    => $this->mark_pending( $objects ),
			'created_at' => time(),
			'attempts'   => 0,
			'last_error' => '',
			'previous'   => $old,
		);
		$meta['pending_generation'] = $generation;
		$this->save_meta( $attachment_id, $meta );

		if ( ! $this->is_available() ) {
			return $this->snapshot( $attachment_id );
		}

		Queue::enqueue( $attachment_id, $generation, 'upload' );

		$async = array_key_exists( 'async', $args ) ? (bool) $args['async'] : true;

		if ( ! $async ) {
			Queue::run_for_attachment( $attachment_id, 'upload' );
		}

		$after = $this->meta( $attachment_id );

		if ( 'uploaded' === ( $after['generations'][ $generation ]['status'] ?? '' ) && '' !== $old ) {
			$after['previous_generation'] = $old;
			$after['generations'][ $old ]['status'] = 'retired';
			$this->save_meta( $attachment_id, $after );
			Queue::enqueue( $attachment_id, $old, 'delete' );
			do_action( 's3m_replaced', $attachment_id, $old, $this->snapshot( $attachment_id ) );
		}

		return $this->snapshot( $attachment_id );
	}

	/**
	 * @param int   $attachment_id Attachment ID.
	 * @param array $args          {generation?:string,async?:bool}
	 * @return array<string,mixed>
	 */
	public function delete_attachment( int $attachment_id, array $args = array() ): array {
		$meta = $this->meta( $attachment_id );

		if ( empty( $meta['generations'] ) ) {
			return $this->snapshot( $attachment_id );
		}

		$only     = (string) ( $args['generation'] ?? '' );
		$client   = S3_Client::from_config();
		$failed   = false;
		$error    = '';
		$deleted  = array();

		if ( null === $client ) {
			return $this->error_snapshot( $attachment_id, 's3_unavailable' );
		}

		foreach ( $meta['generations'] as $generation => $record ) {
			if ( '' !== $only && $generation !== $only ) {
				continue;
			}

			if ( in_array( $record['status'] ?? '', array( 'deleted', 'local_only', 'queued' ), true ) ) {
				if ( 'queued' === ( $record['status'] ?? '' ) ) {
					Queue::enqueue( $attachment_id, (string) $generation, 'delete' );
				}
				continue;
			}

			$all_ok = true;

			foreach ( (array) ( $record['objects'] ?? array() ) as $object ) {
				if ( empty( $object['uploaded'] ) ) {
					continue;
				}

				$key = (string) ( $object['key'] ?? '' );

				if ( '' === $key ) {
					continue;
				}

				$result = $client->delete_object( $key );

				if ( empty( $result['ok'] ) ) {
					$all_ok = false;
					$error  = (string) $result['error'];
					break;
				}

				$deleted[] = $key;
			}

			if ( $all_ok ) {
				$meta['generations'][ $generation ]['status']     = 'deleted';
				$meta['generations'][ $generation ]['deleted_at'] = time();

				if ( ( $meta['active_generation'] ?? '' ) === $generation ) {
					$meta['active_generation'] = null;
					$meta['status']            = 'deleted';
				}
			} else {
				$failed = true;
				$meta['generations'][ $generation ]['status']     = 'delete_failed';
				$meta['generations'][ $generation ]['last_error'] = $error;
				Queue::enqueue( $attachment_id, (string) $generation, 'delete' );
			}
		}

		$meta['updated_at'] = time();
		$this->save_meta( $attachment_id, $meta );

		if ( $failed ) {
			return $this->snapshot( $attachment_id );
		}

		do_action( 's3m_deleted', $attachment_id, $this->snapshot( $attachment_id ) );

		$snapshot                  = $this->snapshot( $attachment_id );
		$snapshot['deleted_keys']  = $deleted;

		return $snapshot;
	}

	/**
	 * @param string $size full|thumbnail|medium|...|any registered size name.
	 */
	public function get_remote_url( int $attachment_id, string $size = 'full' ): ?string {
		$meta = $this->meta( $attachment_id );
		$gen  = (string) ( $meta['active_generation'] ?? '' );

		if ( '' === $gen || 'uploaded' !== ( $meta['generations'][ $gen ]['status'] ?? '' ) ) {
			return null;
		}

		$record = $meta['generations'][ $gen ];

		if ( ! $this->generation_complete( $record ) ) {
			return null;
		}

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( 'full' !== $size ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			$sizes    = is_array( $metadata ) && isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();

			if ( isset( $sizes[ $size ]['file'] ) ) {
				$file = dirname( $file ) . '/' . (string) $sizes[ $size ]['file'];
			}
		}

		$basename = basename( $file );

		foreach ( (array) $record['objects'] as $object ) {
			if ( ( $object['relative'] ?? '' ) !== '' && basename( (string) $object['relative'] ) === $basename && ! empty( $object['uploaded'] ) ) {
				return Config::public_url( (string) $object['key'] );
			}
		}

		return null;
	}

	public function is_available(): bool {
		return Config::enabled() && Config::is_configured();
	}

	/**
	 * Maps a local uploads URL of this attachment to its verified S3 URL.
	 */
	public function map_url( int $attachment_id, string $url ): string {
		$remote = $this->get_remote_url( $attachment_id, $this->size_from_url( $attachment_id, $url ) );

		return $remote ?? $url;
	}

	/**
	 * Size name whose local file equals this URL, or 'full'.
	 */
	public function size_from_url( int $attachment_id, string $url ): string {
		$basename = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		if ( '' === $basename ) {
			return 'full';
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$sizes    = is_array( $metadata ) && isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();

		foreach ( $sizes as $name => $size ) {
			if ( isset( $size['file'] ) && basename( (string) $size['file'] ) === $basename ) {
				return (string) $name;
			}
		}

		return 'full';
	}

	/**
	 * Runs one queue row. Called by Queue only.
	 *
	 * @param object $job Row.
	 * @return array{ok:bool,retry:bool,error:string}
	 */
	public function run_job( object $job ): array {
		$operation = (string) ( $job->operation ?? 'upload' );

		if ( 'file' === $operation ) {
			return File_Scan::run_job( $job );
		}

		if ( 'delete' === $operation ) {
			return $this->run_delete_job( $job );
		}

		return $this->run_upload_job( $job );
	}

	/**
	 * @param object $job Row.
	 * @return array{ok:bool,retry:bool,error:string}
	 */
	private function run_upload_job( object $job ): array {
		$attachment_id = (int) $job->attachment_id;
		$generation    = (string) $job->generation;
		$meta          = $this->meta( $attachment_id );

		if ( ! isset( $meta['generations'][ $generation ] ) ) {
			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		$client = S3_Client::from_config();

		if ( null === $client ) {
			return array( 'ok' => false, 'retry' => false, 'error' => 'S3 key is not configured' );
		}

		$record = $meta['generations'][ $generation ];
		$record['status']     = 'uploading';
		$record['attempts']   = (int) ( $record['attempts'] ?? 0 ) + 1;
		$meta['generations'][ $generation ] = $record;
		$meta['status'] = 'uploading';
		$this->save_meta( $attachment_id, $meta );

		$error = '';

		foreach ( (array) $record['objects'] as $index => $object ) {
			if ( ! empty( $object['uploaded'] ) ) {
				continue;
			}

			$file  = (string) ( $object['file'] ?? '' );
			$key   = (string) ( $object['key'] ?? '' );
			$mime  = (string) ( $object['mime'] ?? '' );
			$bytes = (int) ( $object['bytes'] ?? 0 );

			if ( ! is_readable( $file ) ) {
				// The file is gone locally (e.g. removed earlier) - skip this size
				// instead of failing the whole generation forever.
				$meta['generations'][ $generation ]['objects'][ $index ]['missing'] = true;
				$this->save_meta( $attachment_id, $meta );
				continue;
			}

			if ( (int) filesize( $file ) !== $bytes ) {
				$bytes = (int) filesize( $file );
			}

			$put = $client->put_object( $key, $file, $mime );

			if ( empty( $put['ok'] ) ) {
				$error = 'PUT ' . basename( $file ) . ': HTTP ' . (int) $put['code'] . ' ' . $put['error'];
				break;
			}

			$head = $client->head_object( $key );

			if ( empty( $head['ok'] ) || 200 !== (int) $head['code'] ) {
				$error = 'verify ' . basename( $file ) . ': HEAD HTTP ' . (int) $head['code'];
				break;
			}

			$length = (int) ( $head['headers']['content-length'] ?? -1 );
			$type   = strtolower( (string) ( $head['headers']['content-type'] ?? '' ) );

			if ( $length !== $bytes ) {
				$error = 'verify ' . basename( $file ) . ': size ' . $length . ' != ' . $bytes;
				break;
			}

			if ( '' !== $mime && ! str_starts_with( $type, strtolower( $mime ) ) ) {
				$error = 'verify ' . basename( $file ) . ': content-type ' . $type;
				break;
			}

			$meta['generations'][ $generation ]['objects'][ $index ]['uploaded']    = true;
			$meta['generations'][ $generation ]['objects'][ $index ]['uploaded_at'] = time();

			// Save after each verified object: a restart continues from here.
			$this->save_meta( $attachment_id, $meta );
		}

		$record = $meta['generations'][ $generation ];

		if ( '' !== $error ) {
			$meta['generations'][ $generation ]['status']     = 'failed';
			$meta['generations'][ $generation ]['last_error'] = sanitize_text_field( $error );
			$meta['status']     = 'failed';
			$meta['last_error'] = sanitize_text_field( $error );
			$meta['updated_at'] = time();
			$this->save_meta( $attachment_id, $meta );

			do_action( 's3m_offload_failed', $attachment_id, $this->snapshot( $attachment_id ) );

			return array( 'ok' => false, 'retry' => true, 'error' => $error );
		}

		$all_missing = true;
		foreach ( (array) $record['objects'] as $object ) {
			if ( empty( $object['missing'] ) ) {
				$all_missing = false;
				break;
			}
		}

		if ( $all_missing ) {
			// No local file of the generation exists anymore: nothing can be uploaded.
			// Terminal state, so the automatic backfill stops selecting it.
			$meta['generations'][ $generation ]['status']     = 'missing';
			$meta['generations'][ $generation ]['last_error'] = 'local files are missing';
			$meta['status']     = 'missing';
			$meta['last_error'] = 'local files are missing';
			$this->save_meta( $attachment_id, $meta );

			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		if ( ! $this->generation_complete( $record ) ) {
			$error = 'generation is incomplete after upload';

			$meta['generations'][ $generation ]['status']     = 'failed';
			$meta['generations'][ $generation ]['last_error'] = $error;
			$meta['status']     = 'failed';
			$meta['last_error'] = $error;
			$this->save_meta( $attachment_id, $meta );

			return array( 'ok' => false, 'retry' => true, 'error' => $error );
		}

		$now = time();

		$meta['generations'][ $generation ]['status']        = 'uploaded';
		$meta['generations'][ $generation ]['uploaded_at']   = $now;
		$meta['generations'][ $generation ]['verified_at']   = $now;
		$meta['generations'][ $generation ]['last_error']    = '';

		$previous = (string) ( $meta['active_generation'] ?? '' );

		$meta['active_generation'] = $generation;
		$meta['status']            = 'uploaded';
		$meta['last_error']        = '';
		$meta['updated_at']        = $now;

		if ( '' !== $previous && $previous !== $generation && 'retired' !== ( $meta['generations'][ $previous ]['status'] ?? '' ) ) {
			$meta['previous_generation'] = $previous;
			$meta['generations'][ $previous ]['status'] = 'retired';
			Queue::enqueue( $attachment_id, $previous, 'delete' );
		}

		$this->save_meta( $attachment_id, $meta );

		// Every object of this generation is uploaded and verified: the local copy
		// is no longer needed and is removed (S3M_DELETE_LOCAL=false keeps it).
		if ( Config::delete_local() ) {
			$this->delete_local_files( $attachment_id, $generation );
		}

		do_action( 's3m_offload_completed', $attachment_id, $this->snapshot( $attachment_id ) );

		return array( 'ok' => true, 'retry' => false, 'error' => '' );
	}

	/**
	 * @param object $job Row.
	 * @return array{ok:bool,retry:bool,error:string}
	 */
	private function run_delete_job( object $job ): array {
		$attachment_id = (int) $job->attachment_id;
		$generation    = (string) $job->generation;
		$meta          = $this->meta( $attachment_id );
		$client        = S3_Client::from_config();

		if ( null === $client ) {
			return array( 'ok' => false, 'retry' => false, 'error' => 'S3 key is not configured' );
		}

		if ( ! isset( $meta['generations'][ $generation ] ) ) {
			return array( 'ok' => true, 'retry' => false, 'error' => '' );
		}

		$error = '';

		foreach ( (array) ( $meta['generations'][ $generation ]['objects'] ?? array() ) as $object ) {
			if ( empty( $object['uploaded'] ) ) {
				continue;
			}

			$result = $client->delete_object( (string) $object['key'] );

			if ( empty( $result['ok'] ) ) {
				$error = 'DELETE ' . basename( (string) $object['key'] ) . ': HTTP ' . (int) $result['code'];
				break;
			}
		}

		if ( '' !== $error ) {
			$meta['generations'][ $generation ]['status']     = 'delete_failed';
			$meta['generations'][ $generation ]['last_error'] = $error;
			$this->save_meta( $attachment_id, $meta );

			return array( 'ok' => false, 'retry' => true, 'error' => $error );
		}

		$meta['generations'][ $generation ]['status']     = 'deleted';
		$meta['generations'][ $generation ]['deleted_at'] = time();

		if ( ( $meta['active_generation'] ?? '' ) === $generation ) {
			$meta['active_generation'] = null;
			$meta['status']            = 'deleted';
		}

		$this->save_meta( $attachment_id, $meta );

		do_action( 's3m_deleted', $attachment_id, $this->snapshot( $attachment_id ) );

		return array( 'ok' => true, 'retry' => false, 'error' => '' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function snapshot( int $attachment_id ): array {
		$meta = $this->meta( $attachment_id );
		$gen  = (string) ( $meta['active_generation'] ?? '' );

		if ( '' === $gen && ! empty( $meta['generations'] ) ) {
			$gen = (string) array_key_last( $meta['generations'] );
		}

		$record   = is_array( $meta['generations'][ $gen ] ?? null ) ? $meta['generations'][ $gen ] : array();
		$objects  = is_array( $record['objects'] ?? null ) ? $record['objects'] : array();
		$uploaded = 0;

		foreach ( $objects as $object ) {
			if ( ! empty( $object['uploaded'] ) ) {
				$uploaded++;
			}
		}

		$status = (string) ( $meta['status'] ?? 'local_only' );

		if ( '' === $gen ) {
			$status = 'local_only';
		} elseif ( 'uploaded' === ( $record['status'] ?? '' ) && ! $this->generation_complete( $record ) ) {
			$status = 'failed';
		} elseif ( '' !== ( $record['status'] ?? '' ) && 'uploaded' !== $status ) {
			$status = (string) $record['status'];
		}

		$remote_full  = $this->get_remote_url( $attachment_id, 'full' );
		$remote_urls  = array();

		foreach ( $objects as $object ) {
			if ( ! empty( $object['uploaded'] ) ) {
				$remote_urls[ basename( (string) $object['relative'] ) ] = Config::public_url( (string) $object['key'] );
			}
		}

		return array(
			'attachment_id'   => $attachment_id,
			'status'          => $status,
			'generation'      => $gen,
			'uploaded_count'  => $uploaded,
			'total_count'     => count( $objects ),
			'remote_url'      => $remote_full,
			'remote_urls_by_size' => $remote_urls,
			'error'           => (string) ( $meta['last_error'] ?? '' ),
			'attempts'        => (int) ( $record['attempts'] ?? 0 ),
			'updated_at'      => (int) ( $meta['updated_at'] ?? 0 ),
			'api_version'     => Config::API_VERSION,
		);
	}

	/**
	 * Removes the local original and sizes of a verified generation.
	 * Attachment metadata and _wp_attached_file stay: URLs come from S3.
	 */
	private function delete_local_files( int $attachment_id, string $generation ): void {
		$meta = $this->meta( $attachment_id );
		$record = $meta['generations'][ $generation ] ?? null;

		if ( ! is_array( $record ) ) {
			return;
		}

		foreach ( (array) ( $record['objects'] ?? array() ) as $object ) {
			$file = (string) ( $object['file'] ?? '' );

			if ( '' !== $file && is_file( $file ) ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the verified S3 object is the only copy now.
			}
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function meta( int $attachment_id ): array {
		$meta = get_post_meta( $attachment_id, Config::META_KEY, true );

		if ( ! is_array( $meta ) ) {
			return array();
		}

		return $meta;
	}

	/**
	 * @param array<string,mixed> $meta Meta value.
	 */
	private function save_meta( int $attachment_id, array $meta ): void {
		$meta['updated_at'] = time();

		update_post_meta( $attachment_id, Config::META_KEY, $meta );
	}

	/**
	 * Every real file of the generation: original, all sizes, original_image.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function build_objects( int $attachment_id, ?array $metadata = null ): array {
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( '' === $file ) {
			return array();
		}

		$uploads = wp_get_upload_dir();
		$basedir = (string) ( $uploads['basedir'] ?? '' );

		if ( '' === $basedir ) {
			return array();
		}

		$mime = (string) get_post_mime_type( $attachment_id );

		if ( ! str_starts_with( $mime, 'image/' ) ) {
			return array();
		}

		if ( null === $metadata ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
		}

		$older = array();

		if ( is_array( $metadata ) ) {
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( ! is_array( $size ) || empty( $size['file'] ) ) {
					continue;
				}
				$older[] = array(
					'relative' => $this->normalize_relative( dirname( $file ) . '/' . (string) $size['file'] ),
					'mime'     => (string) ( $size['mime_type'] ?? $mime ),
				);
			}

			if ( ! empty( $metadata['original_image'] ) ) {
				$older[] = array(
					'relative' => $this->normalize_relative( dirname( $file ) . '/' . (string) $metadata['original_image'] ),
					'mime'     => $mime,
				);
			}
		}

		$older[] = array( 'relative' => $this->normalize_relative( $file ), 'mime' => $mime );

		$seen    = array();
		$objects = array();
		$gen     = $this->peek_generation();

		foreach ( $older as $item ) {
			$relative = $item['relative'];

			if ( '' === $relative || isset( $seen[ $relative ] ) || str_contains( $relative, '..' ) ) {
				continue;
			}

			$seen[ $relative ] = true;
			$absolute          = $basedir . '/' . $relative;

			if ( ! is_readable( $absolute ) || ! is_file( $absolute ) ) {
				continue;
			}

			$dir = dirname( $relative );
			$key = Config::prefix() . $dir . '/' . $attachment_id . '/' . $gen . '/' . basename( $relative );

			$objects[] = array(
				'relative' => $relative,
				'file'     => $absolute,
				'key'      => $key,
				'mime'     => (string) $item['mime'],
				'bytes'    => (int) filesize( $absolute ),
				'sha256'   => (string) hash_file( 'sha256', $absolute ),
				'uploaded' => false,
			);
		}

		return $objects;
	}

	private function normalize_relative( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );
		$path = ltrim( (string) $path, '/' );

		// Only "YYYY/MM/name" inside uploads: no absolute paths, no traversal.
		if ( ! preg_match( '#^[0-9]{4}/[0-9]{2}/[^/]+(?:/[^/]+)*$#', $path ) ) {
			return '';
		}

		return $path;
	}

	/**
	 * @param array<int,array<string,mixed>> $objects Objects.
	 * @return array<int,array<string,mixed>>
	 */
	private function mark_pending( array $objects ): array {
		foreach ( $objects as $i => $object ) {
			$objects[ $i ]['uploaded'] = false;
			unset( $objects[ $i ]['uploaded_at'] );
		}

		return $objects;
	}

	/**
	 * A generation is complete only when every listed file is uploaded.
	 *
	 * @param array<string,mixed> $record Generation record.
	 */
	private function generation_complete( array $record ): bool {
		$objects = is_array( $record['objects'] ?? null ) ? $record['objects'] : array();

		if ( array() === $objects ) {
			return false;
		}

		$checked = 0;

		foreach ( $objects as $object ) {
			if ( ! empty( $object['missing'] ) ) {
				continue;
			}
			$checked++;
			if ( empty( $object['uploaded'] ) ) {
				return false;
			}
		}

		return $checked > 0;
	}

	private function peek_generation(): string {
		$seq = (int) get_option( 's3m_gen_seq', 0 );

		return 'g' . ( $seq + 1 );
	}

	private function next_generation(): string {
		$seq = (int) get_option( 's3m_gen_seq', 0 ) + 1;
		update_option( 's3m_gen_seq', $seq, false );

		return 'g' . $seq;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function error_snapshot( int $attachment_id, string $code ): array {
		$snapshot = $this->snapshot( $attachment_id );

		$snapshot['error'] = $code;

		return $snapshot;
	}

	/**
	 * Puts the newest generation in the queue.
	 *
	 * @param array<string,mixed> $meta Meta (changed in place).
	 */
	private function queue_upload( int $attachment_id, string $generation, array $meta ): void {
		$meta['generations'][ $generation ]['status'] = 'queued';
		$meta['status'] = 'queued';
		$this->save_meta( $attachment_id, $meta );
		Queue::enqueue( $attachment_id, $generation, 'upload' );
	}

	/** Offloads a file outside the Media Library (CSS/JS cache, WebP sidecar, font, avatar). Synchronous. */
	public function offload_file( string $path, string $mime = '' ): array {
		return Files::offload_file( $path, $mime );
	}

	/** Public URL of an already uploaded file, or empty while it is local. */
	public function file_url( string $path ): string {
		return Files::url( $path );
	}

	/** Deletes the S3 object of a file and its mapping entry. */
	public function delete_file( string $path ): bool {
		return Files::delete_file( $path );
	}
}
