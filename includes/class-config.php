<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Settings of S3 Media. The plugin is universal: endpoint, region, bucket and
 * prefix are set on the settings page; nothing is tied to one provider or site.
 *
 * Secrets never live in the database: only the two constants in wp-config.php
 * (or the two filters) hold them. Everything here can be printed in the admin.
 */
final class Config {

	public const OPTION     = 's3m_settings';
	public const API_VERSION = '1.0';
	public const SCHEMA     = 1;
	public const META_KEY   = '_s3m';
	public const CRON_HOOK     = 's3m_worker';
	public const CRON_SCHEDULE = 's3m_minute';

	/**
	 * @return array{enabled:bool,endpoint:string,region:string,bucket:string,prefix:string,access_key:string,secret_key:string}
	 */
	public static function defaults(): array {
		return array(
			'enabled'    => false,
			'endpoint'   => '',
			'region'     => '',
			'bucket'     => '',
			'prefix'     => '',
			'access_key' => '',
			'secret_key' => '',
		);
	}

	/**
	 * @return array{enabled:bool,endpoint:string,region:string,bucket:string,prefix:string}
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
		$value = (string) self::settings()['endpoint'];
		$value = (string) apply_filters( 's3m_endpoint', $value );

		return untrailingslashit( trim( $value ) );
	}

	public static function region(): string {
		return trim( (string) apply_filters( 's3m_region', (string) self::settings()['region'] ) );
	}

	public static function bucket(): string {
		return trim( (string) apply_filters( 's3m_bucket', (string) self::settings()['bucket'] ) );
	}

	/**
	 * Optional key prefix inside the bucket, e.g. "media/" or "site/wp-media/".
	 * Empty means the bucket root. Leading slash dropped, ".." refused.
	 */
	public static function prefix(): string {
		$value = (string) self::settings()['prefix'];
		$value = (string) apply_filters( 's3m_prefix', $value );
		$value = ltrim( trim( $value ), '/' );

		if ( str_contains( $value, '..' ) ) {
			return '';
		}

		return '' === $value ? '' : rtrim( $value, '/' ) . '/';
	}

	public static function access_key(): string {
		if ( defined( 'S3M_ACCESS_KEY' ) ) {
			return trim( (string) S3M_ACCESS_KEY );
		}

		return trim( (string) apply_filters( 's3m_access_key', (string) self::settings()['access_key'] ) );
	}

	public static function secret_key(): string {
		if ( defined( 'S3M_SECRET_KEY' ) ) {
			return trim( (string) S3M_SECRET_KEY );
		}

		return trim( (string) apply_filters( 's3m_secret_key', (string) self::settings()['secret_key'] ) );
	}

	public static function is_configured(): bool {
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

		return self::bucket_url() . '/' . $encoded;
	}

	public static function register_settings(): void {
		add_action( 'admin_init', static function (): void {
			register_setting(
				's3m_settings_group',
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
	 * @return array{enabled:bool,endpoint:string,region:string,bucket:string,prefix:string}
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		$endpoint = esc_url_raw( trim( (string) ( $input['endpoint'] ?? '' ) ), array( 'https', 'http' ) );
		$region   = preg_replace( '/[^a-zA-Z0-9\-_]/', '', (string) ( $input['region'] ?? '' ) );
		$bucket   = preg_replace( '/[^a-zA-Z0-9._\-]/', '', (string) ( $input['bucket'] ?? '' ) );
		$prefix   = preg_replace( '#[^a-zA-Z0-9._\-/]#', '', (string) ( $input['prefix'] ?? '' ) );

		$prefix = trim( (string) $prefix, '/' );
		$prefix = str_contains( $prefix, '..' ) ? '' : $prefix;

		$old = get_option( self::OPTION, array() );
		$old = is_array( $old ) ? $old : array();

		$access = sanitize_text_field( (string) ( $input['access_key'] ?? '' ) );
		$secret = sanitize_text_field( (string) ( $input['secret_key'] ?? '' ) );

		// An empty secret field means "keep the saved one": the form never prints it.
		if ( '' === $secret && ! empty( $input['clear_secret'] ) ) {
			$secret = '';
		} elseif ( '' === $secret ) {
			$secret = (string) ( $old['secret_key'] ?? '' );
		}

		return array(
			'enabled'    => ! empty( $input['enabled'] ),
			'endpoint'   => untrailingslashit( (string) $endpoint ),
			'region'     => (string) $region,
			'bucket'     => (string) $bucket,
			'prefix'     => '' === $prefix ? '' : $prefix . '/',
			'access_key' => $access,
			'secret_key' => $secret,
		);
	}

	/**
	 * How long wait_for_offload() waits when the caller passed 30 (the default
	 * used by consumers). Kept as a filter so a site can change it.
	 */
	public static function wait_timeout(): int {
		return max( 1, min( 120, (int) apply_filters( 's3m_wait_timeout', 30 ) ) );
	}
}
