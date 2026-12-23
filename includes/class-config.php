<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Configuration of S3 Media comes from wp-config.php only.
 *
 * No option, no option page write: the plugin does not depend on the database
 * for its settings. Every value is a constant, with a filter as the alternate
 * source for a mu-plugin. See README.md for the full setup example.
 */
final class Config {

	public const API_VERSION = '1.0';
	public const SCHEMA      = 1;
	public const META_KEY    = '_s3m';
	public const CRON_HOOK     = 's3m_worker';
	public const CRON_SCHEDULE = 's3m_minute';

	/** The option written by 0.2.0-0.4.0; removed by cleanup(). */
	private const LEGACY_OPTION = 's3m_settings';

	public static function enabled(): bool {
		$value = defined( 'S3M_ENABLED' ) ? (bool) S3M_ENABLED : false;

		return (bool) apply_filters( 's3m_enabled', $value );
	}

	public static function endpoint(): string {
		$value = defined( 'S3M_ENDPOINT' ) ? (string) S3M_ENDPOINT : '';
		$value = (string) apply_filters( 's3m_endpoint', $value );

		return untrailingslashit( trim( $value ) );
	}

	public static function region(): string {
		$value = defined( 'S3M_REGION' ) ? (string) S3M_REGION : '';

		return trim( (string) apply_filters( 's3m_region', $value ) );
	}

	public static function bucket(): string {
		$value = defined( 'S3M_BUCKET' ) ? (string) S3M_BUCKET : '';

		return trim( (string) apply_filters( 's3m_bucket', $value ) );
	}

	/**
	 * Optional key prefix inside the bucket, e.g. "media/" or "site/wp-media/".
	 * Empty means the bucket root. Leading slash dropped, ".." refused.
	 */
	public static function prefix(): string {
		$value = defined( 'S3M_PREFIX' ) ? (string) S3M_PREFIX : '';
		$value = (string) apply_filters( 's3m_prefix', $value );
		$value = ltrim( trim( $value ), '/' );

		if ( str_contains( $value, '..' ) ) {
			return '';
		}

		return '' === $value ? '' : rtrim( $value, '/' ) . '/';
	}

	/** Optional public base URL (CDN, nginx origin): keys stay the same, only the URL changes. */
	public static function public_base(): string {
		$value = defined( 'S3M_PUBLIC_URL' ) ? (string) S3M_PUBLIC_URL : '';

		return untrailingslashit( trim( (string) apply_filters( 's3m_public_url', $value ) ) );
	}

	/**
	 * Development mock: objects go to uploads/s3/ instead of the real S3, no network.
	 */
	public static function use_local(): bool {
		return defined( 'S3M_USE_LOCAL' ) && S3M_USE_LOCAL;
	}

	public static function local_dir(): string {
		$uploads = wp_get_upload_dir();

		return trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 's3';
	}

	public static function access_key(): string {
		if ( defined( 'S3M_ACCESS_KEY' ) ) {
			return trim( (string) S3M_ACCESS_KEY );
		}

		return trim( (string) apply_filters( 's3m_access_key', '' ) );
	}

	public static function secret_key(): string {
		if ( defined( 'S3M_SECRET_KEY' ) ) {
			return trim( (string) S3M_SECRET_KEY );
		}

		return trim( (string) apply_filters( 's3m_secret_key', '' ) );
	}

	public static function is_configured(): bool {
		if ( self::use_local() ) {
			return true;
		}

		return '' !== self::endpoint() && '' !== self::region() && '' !== self::bucket() && '' !== self::access_key() && '' !== self::secret_key();
	}

	public static function bucket_url(): string {
		$endpoint = self::endpoint();

		return '' === $endpoint ? '' : $endpoint . '/' . rawurlencode( self::bucket() );
	}

	/**
	 * Public URL of an object key (path-style).
	 */
	public static function public_url( string $key ): string {
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $key, '/' ) ) ) );

		if ( self::use_local() ) {
			$uploads = wp_get_upload_dir();

			return trailingslashit( (string) ( $uploads['baseurl'] ?? '' ) ) . 's3/' . $encoded;
		}

		$base = self::public_base();

		if ( '' !== $base ) {
			return $base . '/' . $encoded;
		}

		return self::bucket_url() . '/' . $encoded;
	}

	/**
	 * Removes the option older versions saved settings into: settings live in
	 * wp-config.php now and must not remain in the database.
	 */
	public static function cleanup(): void {
		if ( false !== get_option( self::LEGACY_OPTION, false ) ) {
			delete_option( self::LEGACY_OPTION );
		}
	}

	/**
	 * Whether verified local files are removed after the upload.
	 *
	 * Default true: the site keeps no local copy of new or migrated media.
	 * Set S3M_DELETE_LOCAL to false (or filter s3m_delete_local) to keep them.
	 */
	public static function delete_local(): bool {
		$value = defined( 'S3M_DELETE_LOCAL' ) ? (bool) S3M_DELETE_LOCAL : true;

		return (bool) apply_filters( 's3m_delete_local', $value );
	}

	/**
	 * How long wait_for_offload() waits when the caller passed 30 (the default
	 * used by consumers). Kept as a filter so a site can change it.
	 */
	public static function wait_timeout(): int {
		return max( 1, min( 120, (int) apply_filters( 's3m_wait_timeout', 30 ) ) );
	}
}
