<?php
declare(strict_types=1);

namespace S3Media;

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
		if ( Config::use_local() ) {
			return $this->local_request( $method, $key, $body, $headers );
		}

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

		return array( 'ok' => $code >= 200 && $code < 300, 'code' => $code, 'error' => '', 'headers' => $out, 'body' => (string) wp_remote_retrieve_body( $response ) );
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
	/**
	 * Read-only connection probe.
	 *
	 * A signed GET of a key that cannot exist: the S3 error code tells whether
	 * the endpoint, the signature, the bucket and the key access are fine.
	 *
	 * @return array{ok:bool,code:int,s3_code:string,message:string}
	 */
	public function test_connection(): array {
		$result = $this->request( 'GET', Config::prefix() . '__connection-test__' );
		$code   = $result['code'];
		$s3     = '';

		if ( ! empty( $result['body'] ) && preg_match( '#<Code>([^<]+)</Code>#', (string) $result['body'], $m ) ) {
			$s3 = (string) $m[1];
		}

		if ( 200 === $code ) {
			return array( 'ok' => true, 'code' => $code, 's3_code' => '', 'message' => 'S3 принял подписанный запрос, ключ-проба существует (HTTP 200).' );
		}

		if ( 404 === $code && 'NoSuchBucket' === $s3 ) {
			return array( 'ok' => false, 'code' => $code, 's3_code' => $s3, 'message' => 'S3 принял запрос, но bucket не найден: проверьте S3M_BUCKET и S3M_REGION.' );
		}

		if ( 404 === $code && in_array( $s3, array( 'NoSuchKey', '' ), true ) ) {
			return array( 'ok' => true, 'code' => $code, 's3_code' => $s3, 'message' => 'S3 принял подписанный запрос (HTTP 404, NoSuchKey): ключ-проба отсутствует - это нормально. Endpoint, регион и подпись верны; осталось проверить загрузкой.' );
		}

		if ( 403 === $code ) {
			return array( 'ok' => false, 'code' => $code, 's3_code' => $s3, 'message' => sprintf( 'S3 ответил 403 %s: подпись проверена, но доступа к объекту нет - проверьте права ключа и политику bucket.', $s3 ) );
		}

		if ( '' !== $s3 ) {
			if ( 'SignatureDoesNotMatch' === $s3 ) {
				return array( 'ok' => false, 'code' => $code, 's3_code' => $s3, 'message' => 'S3 ответил SignatureDoesNotMatch: проверьте S3M_SECRET_KEY.' );
			}
			if ( 'AuthorizationHeaderMalformed' === $s3 ) {
				return array( 'ok' => false, 'code' => $code, 's3_code' => $s3, 'message' => 'S3 ответил AuthorizationHeaderMalformed: вероятно неверный S3M_REGION.' );
			}

			return array( 'ok' => false, 'code' => $code, 's3_code' => $s3, 'message' => sprintf( 'S3 ответил HTTP %d %s.', $code, $s3 ) );
		}

		return array( 'ok' => false, 'code' => $code, 's3_code' => '', 'message' => sprintf( 'Ответ HTTP %d %s - это не ошибка S3. Проверьте S3M_ENDPOINT.', $code, $result['error'] ) );
	}

	/**
	 * S3M_USE_LOCAL mock: same four operations on uploads/s3/<key>.
	 *
	 * @return array{ok:bool,code:int,error:string,headers:array<string,string>,body:string}
	 */
	private function local_request( string $method, string $key, string $body, array $headers ): array {
		$path = Config::local_dir() . '/' . ltrim( $key, '/' );

		if ( 'PUT' === $method ) {
			wp_mkdir_p( dirname( $path ) );
			$ok = false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local mock storage.
			return array( 'ok' => $ok, 'code' => $ok ? 200 : 500, 'error' => $ok ? '' : 'mock write failed', 'headers' => array(), 'body' => '' );
		}

		if ( 'HEAD' === $method || 'GET' === $method ) {
			if ( ! is_file( $path ) ) {
				return array( 'ok' => false, 'code' => 404, 'error' => '', 'headers' => array(), 'body' => '<Code>NoSuchKey</Code>' );
			}

			$type = wp_check_filetype( $path ); $mime = (string) ( $type['type'] ?? 'application/octet-stream' );

			return array( 'ok' => true, 'code' => 200, 'error' => '', 'headers' => array( 'content-type' => $mime, 'content-length' => (string) filesize( $path ), 'etag' => '' ), 'body' => 'GET' === $method ? (string) file_get_contents( $path ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local mock storage.
		}

		if ( 'DELETE' === $method ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
			return array( 'ok' => true, 'code' => 204, 'error' => '', 'headers' => array(), 'body' => '' );
		}

		return array( 'ok' => false, 'code' => 400, 'error' => 'unsupported method', 'headers' => array(), 'body' => '' );
	}
}
