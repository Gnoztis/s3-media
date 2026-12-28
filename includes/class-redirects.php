<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * 301 for old local upload URLs whose file was moved to S3.
 *
 * Only when the request ends in WordPress' 404 (nginx passes missing uploads to
 * index.php), GET/HEAD, the path is inside uploads, and the exact relative path
 * exists in our mapping with a verified S3 object (status uploaded).
 *
 * If the requested size was never uploaded (status "missing"), the verified full
 * object of the same attachment is used instead. The query string is kept.
 * Nothing is redirected by filename guessing. Disable with filter s3m_redirect_404.
 */
final class Redirects {

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_redirect' ), 1 );
	}

	public static function maybe_redirect(): void {
		if ( ! Config::enabled() || ! is_404() ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		if ( '' === $path ) {
			return;
		}

		$path   = ltrim( rawurldecode( $path ), '/' );
		$up     = wp_get_upload_dir();
		$base_p = ltrim( (string) wp_parse_url( (string) ( $up['baseurl'] ?? '' ), PHP_URL_PATH ), '/' );
		$base_p = rtrim( $base_p, '/' ) . '/';

		if ( '' === $base_p || 0 !== strpos( $path, $base_p ) ) {
			return;
		}

		$rel = substr( $path, strlen( $base_p ) );

		if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
			return;
		}

		$target = self::target_for( $rel );

		if ( '' === $target ) {
			return;
		}

		/** Allow disabling the redirect without deactivating the plugin. */
		if ( ! apply_filters( 's3m_redirect_404', true, $rel, $target ) ) {
			return;
		}

		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );

		if ( '' !== $query ) {
			$target .= ( false === strpos( $target, '?' ) ? '?' : '&' ) . $query;
		}

		// Never redirect to the same URL (loop guard).
		if ( wp_parse_url( $target, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST )
			&& ltrim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' ) === $path ) {
			return;
		}

		wp_redirect( $target, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is built by Config::public_url from a verified mapping key.
		exit;
	}

	/**
	 * @param string $rel Relative path inside uploads.
	 */
	/** Public wrapper: S3 URL for an uploads-relative path, or empty. */
	public static function resolve_upload_url( string $rel ): string {
		return self::target_for( $rel );
	}

	private static function target_for( string $rel ): string {
		$up = wp_get_upload_dir();

		// Modern Minify WebP sidecar: old URL ends with .webp, the attachment/S3 object is the original file without it.
		if ( preg_match( '~/[^/]+\.(jpe?g|png|gif)\.webp$~i', $rel ) ) {
			$base = substr( $rel, 0, -5 );
			$orig = self::target_for( $base );

			if ( '' !== $orig ) {
				return $orig;
			}

			// The original may still be local (not migrated yet): redirect the old
			// sidecar URL to it, the image stays visible instead of a 404.
			if ( is_file( trailingslashit( (string) $up['basedir'] ) . $base ) ) {
				return trailingslashit( (string) $up['baseurl'] ) . $base;
			}
		}

		// Generic files (Modern Minify cache/fonts/sidecars, Expert Review, default avatar).
		$uploads = wp_get_upload_dir();
		$path    = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . $rel;
		$url     = Files::url( $path );

		if ( '' !== $url ) {
			return $url;
		}

		// Attachments: find the _s3m meta containing this exact relative path.
		global $wpdb;
		$needle = '%' . $wpdb->esc_like( $rel ) . '%';
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s LIMIT 20", Config::META_KEY, $needle ) );

		foreach ( (array) $ids as $id ) {
			$id   = (int) $id;
			$meta = get_post_meta( $id, Config::META_KEY, true );

			if ( ! is_array( $meta ) || empty( $meta['generations'] ) ) {
				continue;
			}

			$full_url = '';
			$any_url  = '';
			$missing  = false;
			$full_rel = (string) get_post_meta( $id, '_wp_attached_file', true );

			foreach ( (array) $meta['generations'] as $record ) {
				foreach ( (array) ( $record['objects'] ?? array() ) as $object ) {
					$o_rel = (string) ( $object['relative'] ?? '' );
					$ok    = ! empty( $object['uploaded'] ) && ! empty( $object['key'] );

					if ( $o_rel === $rel && $ok ) {
						return Config::public_url( (string) $object['key'] );
					}

					if ( $o_rel === $rel && ! $ok ) {
						$missing = true;
					}

					if ( $o_rel === $full_rel && $ok ) {
						$full_url = Config::public_url( (string) $object['key'] );
					}

					if ( $ok && $o_rel !== $rel ) {
						$cand = Config::public_url( (string) $object['key'] );

						if ( false !== strpos( $o_rel, '-150x150' ) ) {
							$any_url = $cand;
						} elseif ( '' === $any_url ) {
							$any_url = $cand;
						}
					}
				}
			}

			// Missing size of an uploaded attachment: redirect to its full S3 object.
			if ( $missing && '' !== $full_url ) {
				return $full_url;
			}

			// Full object is missing too: use any verified uploaded object of this attachment
			// (the 150x150 thumbnail is preferred) so the old URL does not answer 404.
			if ( $missing && '' !== $any_url ) {
				return $any_url;
			}
		}

		// Same file name in another attachment (duplicates, converted copies): use its S3 object.
		$name = basename( $rel );

		if ( '' !== $name ) {
			$like = '%/' . $wpdb->esc_like( $name );
			$same = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value LIKE %s LIMIT 20", $like ) );

			foreach ( (array) $same as $sid ) {
				$sm = get_post_meta( (int) $sid, Config::META_KEY, true );

				if ( ! is_array( $sm ) || empty( $sm['generations'] ) ) {
					continue;
				}

				foreach ( (array) $sm['generations'] as $sr ) {
					foreach ( (array) ( $sr['objects'] ?? array() ) as $so ) {
						if ( ! empty( $so['uploaded'] ) && ! empty( $so['key'] ) ) {
							// Prefer the same relative path (same size), otherwise the first uploaded object.
							if ( (string) ( $so['relative'] ?? '' ) === $rel ) {
								return Config::public_url( (string) $so['key'] );
							}
						}
					}
				}
			}
		}

		return '';
	}
}
