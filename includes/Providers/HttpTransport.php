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

	public const DEFAULT_TEST_TIMEOUT = 15;
	public const MIN_TIMEOUT          = 5;
	public const MAX_TEST_TIMEOUT     = 30;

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
	 * @throws ProviderException On transport failure or WP_Error.
	 */
	public function get( string $url, array $headers = array(), int $timeout_seconds = self::DEFAULT_TEST_TIMEOUT ): array {
		$timeout = max( self::MIN_TIMEOUT, min( self::MAX_TEST_TIMEOUT, $timeout_seconds ) );

		$args = array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		$start    = microtime( true );
		$response = $this->sender !== null
			? call_user_func( $this->sender, $url, $args )
			: wp_safe_remote_get( $url, $args );
		$elapsed  = (int) round( ( microtime( true ) - $start ) * 1000 );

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

		$body = isset( $response['body'] ) && is_string( $response['body'] )
			? $response['body']
			: ( function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '' );

		return array(
			'status'      => $status,
			'body'        => $body,
			'duration_ms' => max( 0, $elapsed ),
		);
	}
}
