<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Clearfy Pro local avatars on S3.
 *
 * Clearfy stores the avatar as a normal attachment (user meta
 * clearfy_local_avatar_id) and its URL (clearfy_local_avatar_url). When the
 * Clearfy option "local_avatars" is on:
 *   - a non-WebP avatar is converted to WebP (new attachment, WP image editor);
 *   - the attachment is registered and uploaded to S3 via the public storage API;
 *   - the stored avatar URL is replaced with the S3 URL.
 * Existing avatars are processed once in the background (50 per request).
 */
final class Avatars {

	private static bool $busy = false;

	public static function register(): void {
		add_action( 'updated_user_meta', array( self::class, 'on_user_meta' ), 10, 4 );
		add_action( 'added_user_meta', array( self::class, 'on_user_meta' ), 10, 4 );
		add_action( 'init', array( self::class, 'migrate_existing' ), 50 );
		add_action( 'init', array( self::class, 'migrate_clearfy_default' ), 55 );
		add_filter( 'get_avatar_url', array( self::class, 'filter_avatar_url' ), 99, 3 );
		// Clearfy sets $args['url'] in pre_get_avatar_data and WordPress returns early
		// (get_avatar_url filter is not called then): map the final data instead.
		add_filter( 'get_avatar_data', array( self::class, 'filter_avatar_data' ), 99, 2 );
	}

	/**
	 * Core returns early when pre_get_avatar_data has set url (Clearfy does), so
	 * get_avatar_url never fires: map the URL of the final avatar data array.
	 *
	 * @param array $args        Avatar data.
	 * @param mixed $id_or_email User identifier.
	 * @return array
	 */
	public static function filter_avatar_data( $args, $id_or_email = null ): array {
		$args = is_array( $args ) ? $args : array();

		if ( ! empty( $args['url'] ) && is_string( $args['url'] ) ) {
			$args['url'] = self::filter_avatar_url( $args['url'], $id_or_email, $args );
		}

		if ( ! empty( $args['srcset'] ) && is_string( $args['srcset'] ) && function_exists( 's3m_storage' ) ) {
			$args['srcset'] = preg_replace_callback( '#https?://[^\s,]+#', static function ( array $mm ) use ( $id_or_email ): string {
				return self::filter_avatar_url( $mm[0], $id_or_email, array() );
			}, $args['srcset'] );
		}

		return $args;
	}

		/**
	 * Another attachment with the same uploads path may already be on S3 (a
	 * duplicated conversion created a second, broken attachment): use its URL.
	 */
	private static function sibling_url( string $url ): string {
		global $wpdb;

		$up   = wp_get_upload_dir();
		$base = trailingslashit( (string) ( $up['baseurl'] ?? '' ) );

		if ( '' === $base || 0 !== strpos( $url, $base ) ) {
			return '';
		}

		$rel     = ltrim( substr( $url, strlen( $base ) ), '/' );
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s", $rel ) );
		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return '';
		}

		foreach ( (array) $ids as $id ) {
			$u = $storage->get_remote_url( (int) $id, 'full' );

			if ( ! $u ) {
				$u = $storage->get_remote_url( (int) $id, 'thumbnail' );
			}

			if ( is_string( $u ) && '' !== $u ) {
				return $u;
			}
		}

		return '';
	}

	/** Clearfy's default-avatar URL setting follows the file to S3. */
	private static function sync_clearfy_default( string $old, string $new ): void {
		$o = get_option( 'clearfy_option', array() );

		if ( ! is_array( $o ) || empty( $o['disable_gravatar_avatar_url'] ) || $o['disable_gravatar_avatar_url'] !== $old ) {
			return;
		}

		$o['disable_gravatar_avatar_url'] = $new;
		update_option( 'clearfy_option', $o );
	}

	/**
	 * Clearfy's default-avatar URL setting (disable_gravatar_avatar_url): move the
	 * local file it points to into S3 and replace the setting value.
	 */
	public static function migrate_clearfy_default(): void {
		$o = get_option( 'clearfy_option', array() );

		if ( ! is_array( $o ) || empty( $o['disable_gravatar_avatar_url'] ) || ! is_string( $o['disable_gravatar_avatar_url'] ) ) {
			return;
		}

		$old = $o['disable_gravatar_avatar_url'];
		$up  = wp_get_upload_dir();
		$base = trailingslashit( (string) ( $up['baseurl'] ?? '' ) );

		if ( '' === $base || 0 !== strpos( $old, $base ) ) {
			return;
		}

		$u = self::map_local_upload( $old );

		if ( '' !== $u ) {
			self::sync_clearfy_default( $old, $u );
		}
	}

	/**
	 * Any avatar URL that points into uploads (default avatar, avatar.jpg.webp
	 * sidecar, etc.): serve it from S3 via the generic Files mapping / offload.
	 */
	public static function map_local_upload( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$up   = wp_get_upload_dir();
		$base = trailingslashit( (string) ( $up['baseurl'] ?? '' ) );
		$dir  = trailingslashit( (string) ( $up['basedir'] ?? '' ) );

		if ( '' === $base || 0 !== strpos( $url, $base ) ) {
			return '';
		}

		$path = $dir . ltrim( substr( $url, strlen( $base ) ), '/' );
		$u    = Files::url( $path );

		if ( '' !== $u ) {
			self::sync_clearfy_default( $url, $u );
			return $u;
		}

		if ( is_file( $path ) ) {
			$r = Files::offload_file( $path );
			$u = (string) ( $r['url'] ?? '' );

			if ( '' !== $u ) {
				self::sync_clearfy_default( $url, $u );
			}

			return $u;
		}

		// The local file is gone but an attachment with this path is uploaded to S3.
		$rel = ltrim( substr( $url, strlen( $base ) ), '/' );
		$r2  = Redirects::resolve_upload_url( $rel );

		if ( '' !== $r2 ) {
			self::sync_clearfy_default( $url, $r2 );
			return $r2;
		}

		return '';
	}

/**
	 * Clearfy keeps its own avatar URL in user meta (clearfy_local_avatar_url).
	 * When that URL is still the local uploads URL, map it to the S3 URL of the
	 * same attachment (the avatar files are already offloaded).
	 *
	 * @param string $url         Avatar URL.
	 * @param mixed  $id_or_email User id, email, WP_User or WP_Post.
	 * @param array  $args        Args.
	 * @return string
	 */
	public static function filter_avatar_url( $url, $id_or_email = null, $args = array() ): string {
		if ( ! is_string( $url ) || '' === $url || ! self::enabled() ) {
			return (string) $url;
		}

		$uid = 0;

		if ( is_numeric( $id_or_email ) ) {
			$uid = (int) $id_or_email;
		} elseif ( $id_or_email instanceof \WP_User ) {
			$uid = (int) $id_or_email->ID;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$uid = (int) $id_or_email->post_author;
		} elseif ( is_string( $id_or_email ) && '' !== $id_or_email ) {
			$u = get_user_by( 'email', $id_or_email );
			if ( $u instanceof \WP_User ) {
				$uid = (int) $u->ID;
			} else {
				$u = get_user_by( 'login', $id_or_email );
				if ( $u instanceof \WP_User ) {
					$uid = (int) $u->ID;
				}
			}
		}

		if ( 0 === strpos( $url, 'data:' ) ) {
			return $url;
		}

		if ( $uid <= 0 ) {
			$g = self::map_local_upload( $url );

			return '' !== $g ? $g : $url;
		}

		$att = (int) get_user_meta( $uid, 'clearfy_local_avatar_id', true );

		if ( $att <= 0 ) {
			$g = self::map_local_upload( $url );

			return '' !== $g ? $g : $url;
		}

		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			return $url;
		}

		$mapped = $storage->map_url( $att, $url );

		if ( is_string( $mapped ) && $mapped !== $url && false === strpos( $mapped, '/wp-content/uploads/' ) ) {
			return $mapped;
		}

		// The requested size may not exist in S3 (only the thumbnail was uploaded):
		// fall back to the S3 thumbnail instead of a dead local URL.
		$thumb = $storage->get_remote_url( $att, 'thumbnail' );

		if ( is_string( $thumb ) && '' !== $thumb ) {
			return $thumb;
		}

		$sib = self::sibling_url( $url );

		if ( '' !== $sib ) {
			return $sib;
		}

		$g = self::map_local_upload( $url );

		return '' !== $g ? $g : $url;
	}

	/**
	 * Option "local_avatars" of Clearfy Pro is on.
	 */
	public static function enabled(): bool {
		$o = get_option( 'clearfy_option', array() );

		if ( ! is_array( $o ) ) {
			return false;
		}

		return isset( $o['local_avatars'] ) && 'on' === $o['local_avatars'];
	}

	public static function clearfy_active(): bool {
		return function_exists( 'clearfy_get_option' ) || false !== get_option( 'clearfy_option', false );
	}

	/**
	 * @param int    $meta_id   Meta row id.
	 * @param int    $user_id   User id.
	 * @param string $meta_key  Key.
	 * @param mixed  $meta_value Value.
	 */
	public static function on_user_meta( $meta_id, $user_id, $meta_key, $meta_value ): void {
		if ( 'clearfy_local_avatar_id' === $meta_key ) {
			self::handle( (int) $user_id, (int) $meta_value );
		} elseif ( 'clearfy_local_avatar_url' === $meta_key ) {
			self::map_url_meta( (int) $user_id, (string) $meta_value );
		}
	}

	/**
	 * @param int    $user_id User id.
	 * @param string $url     Stored avatar URL.
	 */
	private static function map_url_meta( int $user_id, string $url ): void {
		if ( self::$busy || '' === $url || ! self::enabled() || ! Config::is_configured() ) {
			return;
		}

		$att_id = (int) get_user_meta( $user_id, 'clearfy_local_avatar_id', true );
		$storage = Plugin::instance()->storage();

		if ( $att_id <= 0 || null === $storage ) {
			return;
		}

		$mapped = $storage->map_url( $att_id, $url );

		if ( $mapped !== $url ) {
			self::$busy = true;
			update_user_meta( $user_id, 'clearfy_local_avatar_url', $mapped );
			self::$busy = false;
		}
	}

	/**
	 * Converts the avatar to WebP when needed, offloads it and stores the S3 URL.
	 */
	public static function handle( int $user_id, int $media_id ): void {
		if ( self::$busy || $user_id <= 0 || $media_id <= 0 || ! self::enabled() || ! Config::is_configured() || ! Config::enabled() ) {
			return;
		}

		$post = get_post( $media_id );

		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! str_starts_with( (string) $post->post_mime_type, 'image/' ) ) {
			return;
		}

		self::$busy = true;

		try {
			if ( 'image/webp' !== (string) $post->post_mime_type ) {
				$new = self::convert_to_webp( $media_id );

				if ( ! is_wp_error( $new ) && $new > 0 ) {
					$media_id = (int) $new;
					update_user_meta( $user_id, 'clearfy_local_avatar_id', $media_id );
				} elseif ( is_wp_error( $new ) ) {
					// Cannot convert: leave the local avatar as is.
					self::$busy = false;
					return;
				}
			}

			$storage = Plugin::instance()->storage();

			if ( null === $storage ) {
				self::$busy = false;
				return;
			}

			$storage->register_attachment( $media_id, array( 'source' => 'clearfy-avatar' ) );
			$storage->offload_attachment( $media_id, array( 'async' => false ) );

			$url = (string) wp_get_attachment_url( $media_id );
			$s3  = $storage->map_url( $media_id, $url );

			if ( '' !== $s3 ) {
				update_user_meta( $user_id, 'clearfy_local_avatar_url', $s3 );
			}
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * @return int|\WP_Error New WebP attachment ID.
	 */
	private static function convert_to_webp( int $media_id ) {
		$cached = (int) get_post_meta( $media_id, '_s3m_webp_avatar_id', true );

		if ( $cached > 0 && get_post( $cached ) ) {
			return $cached;
		}

		$lock = 's3m_avatar_conv_' . $media_id;

		if ( get_transient( $lock ) ) {
			return new \WP_Error( 's3m_avatar', 'conversion is already running' );
		}

		set_transient( $lock, 1, 60 );

		$file = get_attached_file( $media_id );

		if ( ! $file || ! is_readable( $file ) ) {
			delete_transient( $lock );
			return new \WP_Error( 's3m_avatar', 'no local file' );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$editor = wp_get_image_editor( $file );

		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$editor->set_quality( 85 );
		$target = preg_replace( '~\.[^.]+$~', '.webp', $file );
		$saved  = $editor->save( $target );

		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_readable( (string) $saved['path'] ) ) {
			return new \WP_Error( 's3m_avatar', 'webp save failed' );
		}

		$new = wp_insert_attachment( array(
			'post_mime_type' => 'image/webp',
			'post_title'     => get_the_title( $media_id ),
			'post_status'    => 'inherit',
			'post_author'    => (int) get_post_field( 'post_author', $media_id ),
		), (string) $saved['path'] );

		if ( is_wp_error( $new ) || ! $new ) {
			return is_wp_error( $new ) ? $new : new \WP_Error( 's3m_avatar', 'insert failed' );
		}

		$meta = wp_generate_attachment_metadata( (int) $new, (string) $saved['path'] );
		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( (int) $new, $meta );
		}
		update_post_meta( (int) $new, '_wp_attachment_image_alt', get_post_meta( $media_id, '_wp_attachment_image_alt', true ) );
		update_post_meta( $media_id, '_s3m_webp_avatar_id', (int) $new );
		delete_transient( $lock );

		return (int) $new;
	}

	/**
	 * One-time background pass for avatars that existed before this feature.
	 */
	public static function migrate_existing(): void {
		if ( get_option( 's3m_avatars_migrated' ) || ! self::enabled() || ! Config::enabled() || ! Config::is_configured() ) {
			return;
		}

		$users = get_users( array(
			'meta_key' => 'clearfy_local_avatar_id',
			'meta_compare' => 'EXISTS',
			'number'   => 50,
			'fields'   => 'ID',
		) );

		foreach ( (array) $users as $uid ) {
			$att = (int) get_user_meta( (int) $uid, 'clearfy_local_avatar_id', true );
			if ( $att > 0 ) {
				self::handle( (int) $uid, $att );
			}
		}

		if ( count( $users ) < 50 ) {
			update_option( 's3m_avatars_migrated', '1', false );
		}
	}
}
