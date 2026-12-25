<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Wires the pieces together.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	private ?Storage $storage = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function boot(): void {
		$plugin = self::instance();
		$plugin->storage = new Storage();

		Config::cleanup();
		Queue::register();
		Backfill::register();
		Urls::register();
		Admin::register();
		Media_Library::register();
		Avatars::register();
		Experts::register();
		Redirects::register();
		Repair::register();
		File_Scan::register();
		Dedupe::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 's3-media', Cli::class );
		}

		// A new upload: metadata has just been generated, so every size exists.
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'on_metadata' ), 10, 2 );
		// WordPress deletes an attachment: the S3 objects must not stay orphans.
		add_action( 'delete_attachment', array( self::class, 'on_delete' ), 10, 1 );
	}

	/**
	 * @param mixed $metadata Metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function on_metadata( $metadata, $attachment_id ) {
		$plugin = self::instance();

		if ( null === $plugin->storage || ! Config::enabled() || ! Config::is_configured() ) {
			return $metadata;
		}

		$mime = (string) get_post_mime_type( (int) $attachment_id );

		$parent = (int) wp_get_post_parent_id( (int) $attachment_id );

		// Only images that belong to a post (featured or uploaded into it).
		// Pages, other post types and unattached library files are not touched.
		if ( $parent > 0 && 'post' === get_post_type( $parent ) && str_starts_with( $mime, 'image/' ) ) {
			$snap = $plugin->storage->register_attachment( (int) $attachment_id, array(
				'source'   => 'upload',
				'metadata' => is_array( $metadata ) ? $metadata : null,
			) );

			// New uploads (Media, REST, the automatic generator): upload right away so
			// the generation does not sit in the queue until the next cron tick.
			if ( 'queued' === ( $snap['status'] ?? '' ) && $plugin->storage->is_available() ) {
				$plugin->storage->offload_attachment( (int) $attachment_id, array( 'async' => false ) );
			}
		}

		return $metadata;
	}

	public static function on_delete( $attachment_id ): void {
		$plugin = self::instance();

		if ( null === $plugin->storage ) {
			return;
		}

		$plugin->storage->delete_attachment( (int) $attachment_id );
	}

	public static function activate(): void {
		Queue::activate();
		Queue::ensure_scheduled();
	}

	public static function deactivate(): void {
		// Local URLs come back on their own: filters are only added while the
		// plugin is active. Queued jobs stay in the table for the next activation.
		Queue::deactivate();
	}

	public function storage(): ?Storage {
		return $this->storage;
	}
}
