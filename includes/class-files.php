<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Generic files outside the Media Library (minified CSS/JS, WebP sidecars,
 * fonts, avatars). The mapping lives in the s3m_files option:
 * relative uploads path => [key, status, mime, sha256, bytes, error].
 *
 * Upload is synchronous: PUT -> HEAD verify -> local file removed. On failure
 * the local file stays and the status is failed.
 */
final class Files {

	public const OPTION = 's3m_files';

	/**
	 * @return array<string,mixed>
	 */
	private static function map(): array {
		$map = get_option( self::OPTION, array() );

		return is_array( $map ) ? $map : array();
	}

	/**
	 * Relative path inside uploads, or '' when the file is elsewhere.
	 */
	private static function relative( string $path ): string {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) );
		$real    = realpath( $path );
		$base_r  = realpath( $base );

		if ( false !== $real && false !== $base_r && 0 === strpos( $real, trailingslashit( $base_r ) ) ) {
			return ltrim( substr( $real, strlen( trailingslashit( $base_r ) ) ), '/' );
		}

		// The local file may already be deleted (uploaded to S3): resolve the
		// relative path lexically, otherwise Files::url() can never find the map.
		$lex = ltrim( str_replace( '\\', '/', $path ), '/' );
		$b   = trailingslashit( rtrim( str_replace( '\\', '/', $base ), '/' ) );

		if ( str_starts_with( $lex, $b ) ) {
			return ltrim( substr( $lex, strlen( $b ) ), '/' );
		}

		return '';
	}

	/**
	 * @param string $path Absolute path inside uploads.
	 * @param string $mime MIME type (optional).
	 * @return array{status:string,url:string,key:string,error:string}
	 */
	public static function offload_file( string $path, string $mime = '' ): array {
		$rel = self::relative( $path );

		if ( '' === $rel ) {
			return array( 'status' => 'failed', 'url' => '', 'key' => '', 'error' => 'outside uploads' );
		}

		$map = self::map();

		if ( isset( $map[ $rel ]['status'] ) && 'uploaded' === $map[ $rel ]['status'] ) {
			return array( 'status' => 'uploaded', 'url' => Config::public_url( (string) $map[ $rel ]['key'] ), 'key' => (string) $map[ $rel ]['key'], 'error' => '' );
		}

		if ( ! Config::enabled() || ! Config::is_configured() ) {
			return array( 'status' => 'local_only', 'url' => '', 'key' => '', 'error' => 'S3 is not available' );
		}

		$client = S3_Client::from_config();

		if ( null === $client || ! is_file( $path ) ) {
			return array( 'status' => 'failed', 'url' => '', 'key' => '', 'error' => 'no client or file' );
		}

		$key = Config::prefix() . $rel;
		$size = (int) filesize( $path );

		if ( '' === $mime ) {
			$t    = wp_check_filetype( $path );
			$mime = (string) ( $t['type'] ?? 'application/octet-stream' );
		}

		$put = $client->put_object( $key, $path, $mime );

		if ( empty( $put['ok'] ) ) {
			$map[ $rel ] = array( 'key' => $key, 'status' => 'failed', 'mime' => $mime, 'error' => 'PUT HTTP ' . (int) $put['code'] );
			update_option( self::OPTION, $map, false );

			return array( 'status' => 'failed', 'url' => '', 'key' => $key, 'error' => 'PUT HTTP ' . (int) $put['code'] );
		}

		$head = $client->head_object( $key );

		if ( empty( $head['ok'] ) || 200 !== (int) $head['code'] || (int) ( $head['headers']['content-length'] ?? -1 ) !== $size ) {
			$map[ $rel ] = array( 'key' => $key, 'status' => 'failed', 'mime' => $mime, 'error' => 'verify failed' );
			update_option( self::OPTION, $map, false );

			return array( 'status' => 'failed', 'url' => '', 'key' => $key, 'error' => 'verify failed' );
		}

		$map[ $rel ] = array(
			'key'     => $key,
			'status'  => 'uploaded',
			'mime'    => $mime,
			'sha256'  => (string) hash_file( 'sha256', $path ),
			'bytes'   => $size,
			'updated_at' => time(),
		);
		update_option( self::OPTION, $map, false );

		if ( Config::delete_local() ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- verified S3 copy exists.
		}

		return array( 'status' => 'uploaded', 'url' => Config::public_url( $key ), 'key' => $key, 'error' => '' );
	}

	/**
	 * Public URL of an already uploaded file, or '' when it is local.
	 */
	public static function url( string $path ): string {
		$rel = self::relative( $path );
		$map = self::map();

		if ( '' !== $rel && isset( $map[ $rel ]['status'] ) && 'uploaded' === $map[ $rel ]['status'] ) {
			return Config::public_url( (string) $map[ $rel ]['key'] );
		}

		return '';
	}

	/**
	 * Removes the S3 object (if any) and the mapping entry.
	 */
	public static function delete_file( string $path ): bool {
		$rel = self::relative( $path );

		if ( '' === $rel ) {
			return false;
		}

		$map = self::map();

		if ( ! isset( $map[ $rel ] ) ) {
			return true;
		}

		$client = S3_Client::from_config();

		if ( null !== $client && ! empty( $map[ $rel ]['key'] ) ) {
			$client->delete_object( (string) $map[ $rel ]['key'] );
		}

		unset( $map[ $rel ] );
		update_option( self::OPTION, $map, false );

		return true;
	}
}
