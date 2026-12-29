<?php
/**
 * LLM Utility helpers.
 *
 * @package NaanoAIWebsiteBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Naano_LLM_Utils {

	/**
	 * Disable PHP timeouts for long-running LLM requests.
	 * Must be called at the start of each adapter's send() method only —
	 * NOT in a constructor, on init, or in any globally-bound hook. Each
	 * LLM call needs the extended runtime; nothing else does.
	 *
	 * LLM completion calls routinely take 60–600 seconds (token-by-token
	 * generation of multi-thousand-token HTML payloads). Without raising
	 * the limit below, the request would die mid-stream and leave a
	 * partial response we can't recover.
	 *
	 * Only set_time_limit(0) is used here. We previously also called
	 * ini_set() for max_execution_time / max_input_time / default_socket_timeout,
	 * but:
	 *   - set_time_limit(0) already covers wall-clock execution time;
	 *   - max_input_time is only consulted during request parsing
	 *     (before this code ever runs), so setting it at runtime is a
	 *     no-op;
	 *   - default_socket_timeout affects PHP stream functions only, not
	 *     wp_remote_post() / cURL which is what our adapters use.
	 * Removing the ini_set() calls keeps this plugin compliant with the
	 * WordPress.org guideline against altering PHP runtime defaults.
	 */
	public static function prepare_long_running_request(): void {
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 0 );

		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}

		if ( session_id() ) {
			session_write_close();
		}
	}

	/**
	 * Default arguments shared by every wp_remote_post() call to an LLM
	 * provider. Adapter classes merge their endpoint-specific headers
	 * and bodies on top of this.
	 *
	 * @param int $timeout Per-request timeout in seconds.
	 * @return array<string,mixed>
	 */
	public static function default_request_args( int $timeout = 600 ): array {
		return [
			'method'      => 'POST',
			'timeout'     => $timeout,
			'redirection' => 5,
			'httpversion' => '1.1',
			'blocking'    => true,
			'sslverify'   => true,
			'data_format' => 'body',
		];
	}

	/**
	 * Minimal JSON/HTTP request helper using cURL (needed for provider
	 * endpoints that are not POST-only or that require multipart uploads).
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $url     Endpoint URL.
	 * @param array       $headers Header lines.
	 * @param string|null $body    Optional raw body.
	 * @param int         $timeout Timeout in seconds.
	 * @return array{code:int,body:string,json:mixed}
	 * @throws RuntimeException On cURL failure.
	 */
	public static function curl_request(
		string $method,
		string $url,
		array $headers = [],
		?string $body = null,
		int $timeout = 600
	): array {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new RuntimeException( 'The PHP cURL extension is required.' );
		}

		$ch = curl_init( $url );
		if ( ! is_resource( $ch ) && ! ( $ch instanceof CurlHandle ) ) {
			throw new RuntimeException( 'Could not initialize cURL.' );
		}

		$options = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => strtoupper( $method ),
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_HTTPHEADER     => $headers,
		];
		if ( null !== $body ) {
			$options[ CURLOPT_POSTFIELDS ] = $body;
		}
		curl_setopt_array( $ch, $options );

		$response = curl_exec( $ch );
		$errno    = curl_errno( $ch );
		$error    = curl_error( $ch );
		$code     = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );

		if ( false === $response || $errno ) {
			throw new RuntimeException( 'HTTP request failed: ' . esc_html( $error ) );
		}

		$raw  = (string) $response;
		$json = json_decode( $raw, true );

		return [
			'code' => $code,
			'body' => $raw,
			'json' => $json,
		];
	}

	/**
	 * Upload a multipart/form-data request with file parts.
	 *
	 * @param string $url     Endpoint URL.
	 * @param array  $headers Header lines (Content-Type is added automatically).
	 * @param array  $fields  Plain form fields name => value.
	 * @param array  $files   List of ['field'=>..., 'path'=>..., 'filename'=>..., 'mime'=>...].
	 * @param int    $timeout Timeout in seconds.
	 * @return array{code:int,body:string,json:mixed}
	 * @throws RuntimeException On file/read/cURL failure.
	 */
	public static function post_multipart(
		string $url,
		array $headers,
		array $fields = [],
		array $files = [],
		int $timeout = 600
	): array {
		$boundary = 'naano-' . bin2hex( random_bytes( 16 ) );
		$eol      = "\r\n";
		$body     = '';

		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . str_replace( '"', '', (string) $name ) . '"' . $eol . $eol;
			$body .= (string) $value . $eol;
		}

		foreach ( $files as $file ) {
			$path = (string) ( $file['path'] ?? '' );
			if ( $path === '' || ! is_file( $path ) ) {
				throw new RuntimeException( 'Skill bundle file is missing.' );
			}
			$contents = @file_get_contents( $path );
			if ( ! is_string( $contents ) ) {
				throw new RuntimeException( 'Could not read skill bundle file.' );
			}
			$field    = (string) ( $file['field'] ?? 'files' );
			$filename = str_replace( '"', '', (string) ( $file['filename'] ?? basename( $path ) ) );
			$mime     = (string) ( $file['mime'] ?? 'application/octet-stream' );

			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . '"' . $eol;
			$body .= 'Content-Type: ' . $mime . $eol . $eol;
			$body .= $contents . $eol;
		}

		$body .= '--' . $boundary . '--' . $eol;

		$headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
		$headers[] = 'Content-Length: ' . strlen( $body );

		return self::curl_request( 'POST', $url, $headers, $body, $timeout );
	}
}
