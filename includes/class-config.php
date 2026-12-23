<?php
declare(strict_types=1);

namespace Wp1275\S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Settings and deployment constants of 1275 S3 Media.
 *
 * Secrets never live in the database: only the two constants in wp-config.php
 * (or the two filters) hold them. Everything here can be printed in the admin.
 */
final class Config {

	public const OPTION        = 'wp1275_s3_media_settings';
	public const API_VERSION   = '1.0';
	public const SCHEMA        = 1;
	public const META_KEY      = '_wp1275_s3_media';
	public const DEFAULT_HOST  = 'https://s3.regru.cloud';
	public const DEFAULT_REGION = 'us-east-1';
	public const DEFAULT_BUCKET = 's3-1275';
	public const DEFAULT_PREFIX = 'wp-media/';
	public const CRON_HOOK     = 'wp1275_s3_media_worker';
	public const CRON_SCHEDULE = 'wp1275_s3_media_minute';

	/**
	 * @return array{enabled:bool}
	 */
	public static function defaults(): array {
		return array( 'enabled' => false );
	}

	/**
	 * @return array{enabled:bool}
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( self::defaults(), $stored );
	}

	public static function enabled(): bool {
		return ! empty( self::settings()['enabled'] );
	}

	public static function endpoint(): string {
		$value = defined( 'WP1275_S3_MEDIA_ENDPOINT' ) ? (string) WP1275_S3_MEDIA_ENDPOINT : self::DEFAULT_HOST;
		$value = (string) apply_filters( 'wp1275_s3_media_endpoint', $value );

		return untrailingslashit( $value );
	}

	public static function region(): string {
		$value = defined( 'WP1275_S3_MEDIA_REGION' ) ? (string) WP1275_S3_MEDIA_REGION : self::DEFAULT_REGION;

		return (string) apply_filters( 'wp1275_s3_media_region', $value );
	}

	public static function bucket(): string {
		$value = defined( 'WP1275_S3_MEDIA_BUCKET' ) ? (string) WP1275_S3_MEDIA_BUCKET : self::DEFAULT_BUCKET;

		return (string) apply_filters( 'wp1275_s3_media_bucket', $value );
	}

	/**
	 * Prefix inside the bucket. Only wp-media/ (with one trailing slash) is
	 * allowed: pdf/ and image/ belong to other products and are never touched.
	 */
	public static function prefix(): string {
		$value = defined( 'WP1275_S3_MEDIA_PREFIX' ) ? (string) WP1275_S3_MEDIA_PREFIX : self::DEFAULT_PREFIX;
		$value = (string) apply_filters( 'wp1275_s3_media_prefix', $value );
		$value = ltrim( trim( $value ), '/' );

		if ( '' === $value || ! str_starts_with( $value, 'wp-media/' ) ) {
			$value = self::DEFAULT_PREFIX;
		}

		return rtrim( $value, '/' ) . '/';
	}

	public static function access_key(): string {
		if ( defined( 'WP1275_S3_MEDIA_ACCESS_KEY' ) ) {
			return trim( (string) WP1275_S3_MEDIA_ACCESS_KEY );
		}

		return trim( (string) apply_filters( 'wp1275_s3_media_access_key', '' ) );
	}

	public static function secret_key(): string {
		if ( defined( 'WP1275_S3_MEDIA_SECRET_KEY' ) ) {
			return trim( (string) WP1275_S3_MEDIA_SECRET_KEY );
		}

		return trim( (string) apply_filters( 'wp1275_s3_media_secret_key', '' ) );
	}

	public static function is_configured(): bool {
		return '' !== self::access_key() && '' !== self::secret_key();
	}

	public static function bucket_url(): string {
		return self::endpoint() . '/' . rawurlencode( self::bucket() );
	}

	/**
	 * Public URL of an object key (path-style).
	 */
	public static function public_url( string $key ): string {
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $key, '/' ) ) ) );

		return self::bucket_url() . '/' . $encoded;
	}

	public static function register_settings(): void {
		add_action( 'admin_init', static function (): void {
			register_setting(
				'wp1275_s3_media_settings',
				self::OPTION,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( self::class, 'sanitize' ),
					'default'           => self::defaults(),
				)
			);
		} );
	}

	/**
	 * @param mixed $input Raw value from options.php.
	 * @return array{enabled:bool}
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		return array( 'enabled' => ! empty( $input['enabled'] ) );
	}

	/**
	 * How long wait_for_offload() waits when the caller passed 30 (the default
	 * used by Cover Studio). Kept as a constant so a site can filter it.
	 */
	public static function wait_timeout(): int {
		return max( 1, min( 120, (int) apply_filters( 'wp1275_s3_media_wait_timeout', 30 ) ) );
	}
}
