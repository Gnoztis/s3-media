<?php
declare(strict_types=1);

namespace Wp1275\S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WP-CLI: wp s3-media <command>.
 */
final class Cli {

	/**
	 * Status of one attachment or the queue.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Attachment ID. Without it the queue counts are printed.
	 *
	 * [--format=<format>]
	 * : table|json.
	 */
	public function status( $args, $assoc ) {
		$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table';

		if ( empty( $args[0] ) ) {
			\WP_CLI::line( wp_json_encode( Queue::counts() ) );
			return;
		}

		$snapshot = $this->storage()->status( (int) $args[0] );

		\WP_CLI::line( 'json' === $format ? wp_json_encode( $snapshot ) : wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Offload one attachment, or start a limited backfill.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Attachment ID.
	 *
	 * [--all]
	 * : Walk all image attachments.
	 *
	 * [--dry-run]
	 * : Count only, write nothing (default for --all).
	 *
	 * [--apply]
	 * : Really queue the backfill.
	 *
	 * [--limit=<n>]
	 * : How many attachments per run (default 20).
	 *
	 * [--sleep=<s>]
	 * : Seconds between queued attachments (default 1).
	 */
	public function offload( $args, $assoc ) {
		$storage = $this->storage();

		if ( empty( $args[0] ) && empty( $assoc['all'] ) ) {
			\WP_CLI::error( 'Укажите ID вложения или --all.' );
		}

		if ( empty( $assoc['all'] ) ) {
			$snapshot = $storage->offload_attachment( (int) $args[0], array( 'async' => false ) );
			\WP_CLI::line( wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

			if ( 'uploaded' !== $snapshot['status'] ) {
				\WP_CLI::error( 'Offload не завершён: ' . (string) $snapshot['error'] );
			}
			\WP_CLI::success( 'uploaded' );
			return;
		}

		$limit  = max( 1, (int) ( $assoc['limit'] ?? 20 ) );
		$sleep  = max( 0, (int) ( $assoc['sleep'] ?? 1 ) );
		$apply  = ! empty( $assoc['apply'] ) && empty( $assoc['dry-run'] );

		$ids = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => array(
				array(
					'key'     => Config::META_KEY,
					'compare' => 'NOT EXISTS',
				),
			),
		) );

		$count = count( $ids );

		if ( ! $apply ) {
			\WP_CLI::line( wp_json_encode( array( 'dry_run' => true, 'would_register' => $count, 'limit' => $limit ) ) );
			return;
		}

		$done = 0;

		foreach ( $ids as $id ) {
			$snapshot = $storage->offload_attachment( (int) $id, array( 'async' => true ) );
			\WP_CLI::line( $id . ' ' . (string) $snapshot['status'] );
			$done++;

			if ( $sleep > 0 ) {
				sleep( $sleep );
			}
		}

		\WP_CLI::success( 'queued: ' . $done );
	}

	/**
	 * Re-checks the uploaded objects of an attachment with HEAD.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 */
	public function verify( $args, $assoc ) {
		$storage = $this->storage();
		$id      = (int) ( $args[0] ?? 0 );

		if ( $id <= 0 ) {
			\WP_CLI::error( 'Укажите ID вложения.' );
		}

		$snapshot = $storage->status( $id );

		if ( 'uploaded' !== $snapshot['status'] ) {
			\WP_CLI::error( 'Не uploaded: ' . (string) $snapshot['status'] );
		}

		$client = S3_Client::from_config();

		if ( ! $client ) {
			\WP_CLI::error( 'Ключи S3 не заданы.' );
		}

		$meta    = get_post_meta( $id, Config::META_KEY, true );
		$gen     = (string) $snapshot['generation'];
		$record  = is_array( $meta ) ? ( $meta['generations'][ $gen ] ?? array() ) : array();
		$failed  = 0;

		foreach ( (array) ( $record['objects'] ?? array() ) as $object ) {
			$head = $client->head_object( (string) $object['key'] );

			if ( empty( $head['ok'] ) ) {
				\WP_CLI::warning( 'нет объекта ' . (string) $object['key'] );
				$failed++;
			}
		}

		if ( $failed > 0 ) {
			\WP_CLI::error( 'verify: не подтверждено объектов ' . $failed );
		}

		\WP_CLI::success( 'verify: все объекты отвечают' );
	}

	/**
	 * Re-queues failed jobs.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 */
	public function retry( $args, $assoc ) {
		$id = (int) ( $args[0] ?? 0 );

		if ( $id <= 0 ) {
			\WP_CLI::error( 'Укажите ID вложения.' );
		}

		$changed = Queue::retry( $id );

		if ( $changed < 1 ) {
			\WP_CLI::warning( 'Нет заданий для повтора.' );
		}

		$snapshot = $this->storage()->offload_attachment( $id, array( 'async' => false ) );

		\WP_CLI::line( wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		if ( 'uploaded' !== $snapshot['status'] ) {
			\WP_CLI::error( 'Повтор не завершён.' );
		}
	}

	/**
	 * Deletes the S3 objects of an attachment.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 */
	public function delete( $args, $assoc ) {
		$id = (int) ( $args[0] ?? 0 );

		if ( $id <= 0 ) {
			\WP_CLI::error( 'Укажите ID вложения.' );
		}

		$snapshot = $this->storage()->delete_attachment( $id );

		\WP_CLI::line( wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		if ( in_array( $snapshot['status'], array( 'delete_failed', 's3_unavailable' ), true ) ) {
			\WP_CLI::error( 'Удаление не завершено: ' . (string) $snapshot['status'] );
		}
	}

	/**
	 * New generation from the current local files.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 */
	public function replace( $args, $assoc ) {
		$id = (int) ( $args[0] ?? 0 );

		if ( $id <= 0 ) {
			\WP_CLI::error( 'Укажите ID вложения.' );
		}

		$snapshot = $this->storage()->replace_attachment( $id, array( 'async' => false ) );

		\WP_CLI::line( wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		if ( 'uploaded' !== $snapshot['status'] ) {
			\WP_CLI::error( 'Новая generation не подтверждена.' );
		}
	}

	private function storage(): Storage {
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			\WP_CLI::error( 'Хранилище S3 Media недоступно.' );
		}

		return $storage;
	}
}
