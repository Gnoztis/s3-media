<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Expert Review: expert avatars are plain URLs in the plugin option
 * expert-review-settings -> experts.list (JSON), not attachments.
 *
 * This filter maps such a local uploads URL to S3: an already uploaded file
 * (s3m_files) or an on-demand offload via Files::offload_file(). So the expert
 * picker/settings and the frontend output get the S3 URL.
 */
final class Experts {

	public const OPTION = 'expert-review-settings';

	public static function register(): void {
		add_filter( 'option_' . self::OPTION, array( self::class, 'filter_option' ), 10, 2 );
	}

	/**
	 * @param mixed  $value  Option value.
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function filter_option( $value, $option = '' ) {
		if ( ! is_array( $value ) || empty( $value['experts.list'] ) ) {
			return $value;
		}

		$was_string = is_string( $value['experts.list'] );
		$list       = $was_string ? json_decode( $value['experts.list'], true ) : $value['experts.list'];

		if ( ! is_array( $list ) ) {
			return $value;
		}

		$changed = false;

		foreach ( $list as $i => $expert ) {
			if ( is_array( $expert ) && ! empty( $expert['avatar'] ) && is_string( $expert['avatar'] ) ) {
				$new = self::map_url( $expert['avatar'] );

				if ( '' !== $new && $new !== $expert['avatar'] ) {
					$list[ $i ]['avatar'] = $new;
					$changed              = true;
				}
			}
		}

		if ( $changed ) {
			$value['experts.list'] = $was_string ? (string) wp_json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : $list;
		}

		return $value;
	}

	private static function map_url( string $url ): string {
		$up   = wp_get_upload_dir();
		$base = trailingslashit( (string) ( $up['baseurl'] ?? '' ) );
		$dir  = trailingslashit( (string) ( $up['basedir'] ?? '' ) );

		if ( '' === $base || 0 !== strpos( $url, $base ) ) {
			return '';
		}

		$path = $dir . ltrim( substr( $url, strlen( $base ) ), '/' );
		$u    = Files::url( $path );

		if ( '' !== $u ) {
			return $u;
		}

		if ( is_file( $path ) && Config::enabled() && Config::is_configured() ) {
			$r = Files::offload_file( $path );
			return (string) ( $r['url'] ?? '' );
		}

		// Attachment-backed URL whose local file was moved: use the _s3m mapping.
		$rel = ltrim( substr( $url, strlen( $base ) ), '/' );
		return Redirects::resolve_upload_url( $rel );
	}
}
