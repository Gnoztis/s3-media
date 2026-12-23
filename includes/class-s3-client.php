<?php
declare(strict_types=1);

namespace Wp1275\S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The four S3 operations the plugin needs, signed with SigV4.
 *
 * No credentials ever appear in a returned array or a log line.
 */
final class S3_Client {

	public function __construct(
		private string $access_key,
		private string $secret_key,
		private string $region,
		private string $endpoint,
		private string $bucket
	) {}

	public static function from_config(): ?self {
		if ( ! Config::is_configured() ) {
			return null;
		}

		return new self(
			Config::access_key(),
			Config::secret_key(),
			Config::region(),
			Config::endpoint(),
			Config::bucket()
		);
	}

	/**
	 * @return array{ok:bool,code:int,error:string,headers:array<string,string>}
	 */
	private function request( string $method, string $key, string $body = '', array $headers = array() ): array {
		$url = Config::public_url( $key );

		$signed = Signer::sign( $method, $url, $headers, $body, $this->access_key, $this->secret_key, $this->region );

		$response = wp_remote_request( $url, array(
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => $signed,
			'body'        => '' === $body ? null : $body,
			'sslverify'   => true,
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'code' => 0, 'error' => 'network: ' . $response->get_error_message(), 'headers' => array() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$out  = array();

		foreach ( array( 'content-type', 'content-length', 'etag', 'x-amz-version-id' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );

			if ( is_array( $value ) ) {
				$value = reset( $value );
			}

			$out[ $name ] = (string) $value;
		}

		return array( 'ok' => $code >= 200 && $code < 300, 'code' => $code, 'error' => '', 'headers' => $out );
	}

	/**
	 * @return array{ok:bool,code:int,error:string,headers:array<string,string>}
	 */
	public function put_object( string $key, string $file, string $mime ): array {
		if ( ! is_readable( $file ) ) {
			return array( 'ok' => false, 'code' => 0, 'error' => 'file is not readable: ' . basename( $file ), 'headers' => array() );
		}

		$body = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, not a remote URL.

		if ( false === $body ) {
			return array( 'ok' => false, 'code' => 0, 'error' => 'file could not be read: ' . basename( $file ), 'headers' => array() );
		}

		return $this->request(
			'PUT',
			$key,
			$body,
			array(
				'Content-Type'  => $mime,
				'Cache-Control' => 'public, max-age=31536000, immutable',
			)
		);
	}

	/**
	 * @return array{ok:bool,code:int,error:string,headers:array<string,string>}
	 */
	public function head_object( string $key ): array {
		return $this->request( 'HEAD', $key );
	}

	/**
	 * @return array{ok:bool,code:int,error:string,headers:array<string,string>}
	 */
	public function delete_object( string $key ): array {
		$result = $this->request( 'DELETE', $key );

		// A missing object already is the state a delete asks for.
		if ( 404 === $result['code'] ) {
			$result['ok'] = true;
		}

		return $result;
	}

	/**
	 * A harmless signed request used by the settings page connection test.
	 *
	 * @return array{ok:bool,code:int,error:string}
	 */
	public function test_connection(): array {
		$result = $this->head_object( Config::prefix() . '__connection-test__' );

		// 403/404 both prove that the endpoint answered and the request was
		// signed: an unsigned or wrongly signed request would be 403 too, so
		// say exactly what was seen instead of a binary "connected".
		return array(
			'ok'    => 200 === $result['code'] || 404 === $result['code'],
			'code'  => $result['code'],
			'error' => $result['error'],
		);
	}
}
