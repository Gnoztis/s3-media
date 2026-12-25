<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Rewrites public attachment URLs to S3 - only for an uploaded, verified
 * generation. Everywhere else the local WordPress URL is returned untouched.
 *
 * _wp_attached_file / _wp_attachment_metadata are never changed: the editor,
 * image tools and WordPress itself keep reading local paths.
 */
final class Urls {

	public static function register(): void {
		if ( ! Config::enabled() ) {
			return;
		}

		add_filter( 'wp_get_attachment_url', array( self::class, 'attachment_url' ), 10, 2 );
		add_filter( 'wp_get_attachment_image_src', array( self::class, 'image_src' ), 10, 2 );
		add_filter( 'wp_calculate_image_srcset', array( self::class, 'srcset' ), 10, 5 );
		add_filter( 'rest_prepare_attachment', array( self::class, 'rest_prepare' ), 10, 2 );
	}

	private static function map( int $attachment_id, string $url ): string {
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return $url;
		}

		$mapped = $storage->map_url( $attachment_id, $url );

		if ( $mapped !== $url ) {
			return $mapped;
		}

		// Requested size object is missing: use the best uploaded S3 size instead of a
		// local 404. Prefer large sizes (a 150x150 thumbnail would blur 800px images).
		$snap = $storage->status( $attachment_id );
		$urls = is_array( $snap['remote_urls_by_size'] ?? null ) ? $snap['remote_urls_by_size'] : array();

		foreach ( array( 'full', 'large', 'medium_large', 'medium', 'thumbnail' ) as $s ) {
			if ( ! empty( $urls[ $s ] ) ) {
				return (string) $urls[ $s ];
			}
		}

		// Non-image attachments (txt/yaml/pdf) are migrated via the generic Files mapping.
		$rel = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( '' !== $rel ) {
			$up  = wp_get_upload_dir();
			$furl = Files::url( trailingslashit( (string) ( $up['basedir'] ?? '' ) ) . $rel );

			if ( '' !== $furl ) {
				return $furl;
			}
		}

		return $url;
	}

	/**
	 * @param string|false $url URL.
	 * @param int          $attachment_id Attachment ID.
	 * @return string|false
	 */
	public static function attachment_url( $url, $attachment_id ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		return self::map( (int) $attachment_id, $url );
	}

	/**
	 * @param array|false $image [url, width, height, is_intermediate].
	 * @param int         $attachment_id Attachment ID.
	 * @return array|false
	 */
	public static function image_src( $image, $attachment_id ) {
		if ( ! is_array( $image ) || empty( $image[0] ) || ! is_string( $image[0] ) ) {
			return $image;
		}

		$image[0] = self::map( (int) $attachment_id, $image[0] );

		return $image;
	}

	/**
	 * @param array $sources   Srcset sources.
	 * @param mixed $size      Size.
	 * @param mixed $image_src Image URL.
	 * @param mixed $image_meta Image meta.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public static function srcset( $sources, $size, $image_src, $image_meta, $attachment_id ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}

		foreach ( $sources as $key => $source ) {
			if ( is_array( $source ) && ! empty( $source['url'] ) && is_string( $source['url'] ) ) {
				$sources[ $key ]['url'] = self::map( (int) $attachment_id, $source['url'] );
			}
		}

		return $sources;
	}

	/**
	 * REST /wp/v2/media: source_url and every media_details size URL.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post           $post     Attachment post.
	 * @return \WP_REST_Response
	 */
	public static function rest_prepare( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) ) {
			return $response;
		}

		$id = (int) $post->ID;

		if ( ! empty( $data['source_url'] ) && is_string( $data['source_url'] ) ) {
			$data['source_url'] = self::map( $id, $data['source_url'] );
		}

		if ( ! empty( $data['media_details']['sizes'] ) && is_array( $data['media_details']['sizes'] ) ) {
			foreach ( $data['media_details']['sizes'] as $name => $size ) {
				if ( is_array( $size ) && ! empty( $size['source_url'] ) && is_string( $size['source_url'] ) ) {
					$data['media_details']['sizes'][ $name ]['source_url'] = self::map( $id, $size['source_url'] );
				}
			}
		}

		if ( ! empty( $data['media_details']['file'] ) && is_string( $data['media_details']['file'] ) ) {
			// media_details.file stays the local relative path on purpose.
			$data['media_details']['file'] = $data['media_details']['file'];
		}

		$response->set_data( $data );

		return $response;
	}
}
