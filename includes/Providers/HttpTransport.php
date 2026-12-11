<?php
/**
 * Hardened WordPress HTTP transport wrapper for Stage 2 provider calls.
 *
 * Uses wp_safe_remote_get() with redirects disabled (redirection => 0)
 * and TLS verification enforced (sslverify => true) so API keys sent in
 * headers are never forwarded to another host on HTTP 30x redirects.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class HttpTransport {

	public const DEFAULT_TEST_TIMEOUT       = 15;
	public const MIN_TIMEOUT                = 5;
	public const MAX_TEST_TIMEOUT           = 30;
	public const DEFAULT_GENERATION_TIMEOUT = 30;
	public const MAX_GENERATION_TIMEOUT     = 120;
	public const MAX_RESPONSE_BYTES         = 2097152; // 2 MiB hard cap.

	/** @var callable|null Optional test sender: fn(string $url, array $args): array|\WP_Error */
	private $sender;

	public function __construct( ?callable $sender = null ) {
		$this->sender = $sender;
	}

	/**
	 * Perform a bounded HTTPS GET request without following redirects.
	 *
	 * @param string               $url             Target HTTPS URL (must not contain secrets).
	 * @param array<string,string> $headers         Request headers (authentication lives here).
	 * @param int                  $timeout_seconds Requested timeout (clamped to 5..30s).
	 * @return array{status:int,body:string,duration_ms:int}
	 * @throws ProviderException On insecure URL, oversized response, transport failure, or WP_Error.
	 */
	public function get( string $url, array $headers = array(), int $timeout_seconds = self::DEFAULT_TEST_TIMEOUT ): array {
		if ( stripos( $url, 'https://' ) !== 0 ) {
			throw new ProviderException(
				'insecure_url',
				__( 'Provider endpoints must use HTTPS.', 'archondigital-autoblog' )
			);
		}

		$timeout = max( self::MIN_TIMEOUT, min( self::MAX_TEST_TIMEOUT, $timeout_seconds ) );

		$args = array(
			'method'              => 'GET',
			'timeout'             => $timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
			'headers'             => $headers,
		);

		$start    = microtime( true );
		$response = $this->sender !== null
			? call_user_func( $this->sender, $url, $args )
			: wp_safe_remote_get( $url, $args );
		$elapsed  = (int) round( ( microtime( true ) - $start ) * 1000 );

		return $this->normalize_response( $response, $elapsed );
	}

	/**
	 * Perform a single bounded HTTPS POST JSON request without following redirects or retrying.
	 *
	 * @param string               $url             Target HTTPS URL (must not contain secrets).
	 * @param array<string,string> $headers         Request headers (authentication lives here).
	 * @param array<string,mixed>  $payload         JSON-encodable request body.
	 * @param int                  $timeout_seconds Requested timeout (clamped to 5..120s).
	 * @return array{status:int,body:string,duration_ms:int}
	 * @throws ProviderException On encoding/transport failure, oversized response, or WP_Error.
	 */
	public function post_json(
		string $url,
		array $headers,
		array $payload,
		int $timeout_seconds = self::DEFAULT_GENERATION_TIMEOUT
	): array {
		if ( stripos( $url, 'https://' ) !== 0 ) {
			throw new ProviderException(
				'insecure_url',
				__( 'Provider endpoints must use HTTPS.', 'archondigital-autoblog' )
			);
		}

		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) || $encoded === '' ) {
			throw new ProviderException(
				'encoding_error',
				__( 'Failed to encode provider generation request payload.', 'archondigital-autoblog' )
			);
		}

		$clamped_timeout = $timeout_seconds <= 0
			? self::DEFAULT_GENERATION_TIMEOUT
			: max( self::MIN_TIMEOUT, min( self::MAX_GENERATION_TIMEOUT, $timeout_seconds ) );

		$merged_headers                 = $headers;
		$merged_headers['Content-Type'] = 'application/json';
		$merged_headers['Accept']       = 'application/json';

		$args = array(
			'method'              => 'POST',
			'timeout'             => $clamped_timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
			'headers'             => $merged_headers,
			'body'                => $encoded,
		);

		$start    = microtime( true );
		$response = $this->sender !== null
			? call_user_func( $this->sender, $url, $args )
			: wp_safe_remote_post( $url, $args );
		$elapsed  = (int) round( ( microtime( true ) - $start ) * 1000 );

		return $this->normalize_response( $response, $elapsed );
	}

	/**
	 * @param mixed $response
	 * @return array{status:int,body:string,duration_ms:int}
	 * @throws ProviderException
	 */
	private function normalize_response( $response, int $elapsed ): array {
		if ( is_wp_error( $response ) ) {
			throw new ProviderException(
				'network_error',
				__( 'Unable to reach provider API endpoint. Check outbound network connectivity or timeout settings.', 'archondigital-autoblog' )
			);
		}

		if ( ! is_array( $response ) ) {
			throw new ProviderException(
				'network_error',
				__( 'Unexpected response type from HTTP transport.', 'archondigital-autoblog' )
			);
		}

		$status = isset( $response['response']['code'] )
			? (int) $response['response']['code']
			: ( function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0 );

		$content_length = 0;
		if ( function_exists( 'wp_remote_retrieve_header' ) ) {
			$raw_len = wp_remote_retrieve_header( $response, 'content-length' );
			if ( is_string( $raw_len ) && is_numeric( trim( $raw_len ) ) ) {
				$content_length = (int) trim( $raw_len );
			}
		} elseif ( isset( $response['headers']['content-length'] ) && is_numeric( $response['headers']['content-length'] ) ) {
			$content_length = (int) $response['headers']['content-length'];
		}

		if ( $content_length > self::MAX_RESPONSE_BYTES ) {
			throw new ProviderException(
				'response_too_large',
				__( 'Provider API response exceeded the maximum allowed size (2 MiB).', 'archondigital-autoblog' ),
				$status
			);
		}

		$body = isset( $response['body'] ) && is_string( $response['body'] )
			? $response['body']
			: ( function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '' );

		if ( strlen( $body ) > self::MAX_RESPONSE_BYTES ) {
			throw new ProviderException(
				'response_too_large',
				__( 'Provider API response exceeded the maximum allowed size (2 MiB).', 'archondigital-autoblog' ),
				$status
			);
		}

		return array(
			'status'      => $status,
			'body'        => $body,
			'duration_ms' => max( 0, $elapsed ),
		);
	}
}
