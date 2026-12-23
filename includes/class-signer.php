<?php
declare(strict_types=1);

namespace Wp1275\S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * AWS Signature Version 4 for S3 (path-style, single-chunk payload).
 *
 * Written here on purpose: the plugin must stay self-contained (no Composer,
 * no vendor directory), and the only operations it needs are PUT / HEAD / GET /
 * DELETE of one object.
 */
final class Signer {

	/**
	 * Signs a request and returns every header that must be sent.
	 *
	 * @param string               $method      HTTP method.
	 * @param string               $url         Full URL (path-style).
	 * @param array<string,string> $headers     Extra headers (Content-Type, ...).
	 * @param string               $body        Request body, '' for HEAD/GET/DELETE.
	 * @param string               $access_key  Access key id.
	 * @param string               $secret_key  Secret access key.
	 * @param string               $region      Region.
	 * @param int|null             $now         Unix timestamp, null = time().
	 * @return array<string,string>
	 */
	public static function sign(
		string $method,
		string $url,
		array $headers,
		string $body,
		string $access_key,
		string $secret_key,
		string $region,
		?int $now = null
	): array {
		$now        = $now ?? time();
		$amz_date   = gmdate( 'Ymd\THis\Z', $now );
		$date_stamp = gmdate( 'Ymd', $now );

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $headers;
		}

		$host       = (string) $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$path       = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		$query      = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		$payload    = hash( 'sha256', $body );
		$normalized = array();

		foreach ( $headers as $name => $value ) {
			$normalized[ strtolower( (string) $name ) ] = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
		}

		$normalized['host']                 = $host;
		$normalized['x-amz-content-sha256'] = $payload;
		$normalized['x-amz-date']           = $amz_date;

		ksort( $normalized );
		$canonical_headers = '';
		$signed_headers    = array();

		foreach ( $normalized as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
			$signed_headers[]   = $name;
		}

		$signed   = implode( ';', $signed_headers );
		$query_c  = self::canonical_query( $query );
		$request  = strtoupper( $method ) . "\n" . self::canonical_uri( $path ) . "\n" . $query_c . "\n" . $canonical_headers . "\n" . $signed . "\n" . $payload;
		$scope    = $date_stamp . '/' . $region . '/s3/aws4_request';
		$to_sign  = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $request );

		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', 's3', $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $to_sign, $k_signing );

		$normalized['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $access_key . '/' . $scope
			. ', SignedHeaders=' . $signed . ', Signature=' . $signature;

		// The transport takes header names as given; keep the caller's spelling
		// for the ones we added, and send host from the URL itself.
		unset( $normalized['host'] );

		return $normalized;
	}

	/**
	 * S3 canonical URI: every segment percent-encoded once, slashes kept.
	 */
	private static function canonical_uri( string $path ): string {
		$segments = explode( '/', $path );
		$out      = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$out[] = rawurlencode( rawurldecode( $segment ) );
		}

		return '/' . implode( '/', $out );
	}

	private static function canonical_query( string $query ): string {
		if ( '' === $query ) {
			return '';
		}

		$pairs = array();

		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$kv      = explode( '=', $pair, 2 );
			$key     = rawurlencode( rawurldecode( $kv[0] ) );
			$value   = rawurlencode( rawurldecode( $kv[1] ?? '' ) );
			$pairs[] = array( $key, $value );
		}

		usort( $pairs, static function ( array $a, array $b ): int {
			return $a[0] === $b[0] ? strcmp( $a[1], $b[1] ) : strcmp( $a[0], $b[0] );
		} );

		return implode( '&', array_map( static function ( array $p ): string {
			return $p[0] . '=' . $p[1];
		}, $pairs ) );
	}
}
