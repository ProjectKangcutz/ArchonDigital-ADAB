<?php
/**
 * Tavily BYOK Web Research provider adapter (Stage 4).
 *
 * Connection test:
 *   GET https://api.tavily.com/usage
 *   (0 search credits spent; key sent strictly via Authorization: Bearer header)
 *
 * Web search:
 *   POST https://api.tavily.com/search
 *   - Enforces search_depth (basic default; advanced bounded), max_results 1..8,
 *     include_answer=false, include_images=false, include_raw_content=false,
 *     include_usage=true, no auto_parameters, 0 automatic retries.
 *   - Never sends API key in URL, logs, or exceptions.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Providers\ConnectionTestResult;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderException;

defined( 'ABSPATH' ) || exit;

final class TavilyProvider implements ResearchProviderInterface {

	public const ID                  = 'tavily';
	public const USAGE_URL           = 'https://api.tavily.com/usage';
	public const SEARCH_URL          = 'https://api.tavily.com/search';
	public const DEFAULT_TIMEOUT     = 30;
	public const MIN_TIMEOUT         = 5;
	public const MAX_TIMEOUT         = 60;
	public const TEST_MAX_TIMEOUT    = 30;

	/** @var HttpTransport */
	private $transport;

	public function __construct( ?HttpTransport $transport = null ) {
		$this->transport = $transport ?? new HttpTransport();
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Tavily Web Search', 'archondigital-autoblog' );
	}

	public static function sanitize_timeout( int $seconds ): int {
		if ( $seconds <= 0 ) {
			return self::DEFAULT_TIMEOUT;
		}
		return max( self::MIN_TIMEOUT, min( self::MAX_TIMEOUT, $seconds ) );
	}

	public function test_connection( string $api_key, int $timeout_seconds = self::DEFAULT_TIMEOUT ): ConnectionTestResult {
		$trimmed_key = trim( $api_key );
		if ( $trimmed_key === '' ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				'',
				0,
				0,
				__( 'No Tavily API key is configured or provided.', 'archondigital-autoblog' ),
				'missing_key'
			);
		}

		$timeout = max( self::MIN_TIMEOUT, min( self::TEST_MAX_TIMEOUT, $timeout_seconds ) );
		$headers = array(
			'Authorization' => 'Bearer ' . $trimmed_key,
			'Accept'        => 'application/json',
		);

		try {
			$response = $this->transport->get( self::USAGE_URL, $headers, $timeout );
		} catch ( ProviderException $e ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				'',
				$e->http_status(),
				0,
				$e->getMessage(),
				$e->error_code()
			);
		}

		$status   = $response['status'];
		$duration = $response['duration_ms'];
		$body     = $response['body'];

		if ( $status === 200 ) {
			$decoded = json_decode( $body, true );
			if ( ! is_array( $decoded ) || ( ! isset( $decoded['key'] ) && ! isset( $decoded['account'] ) ) ) {
				return new ConnectionTestResult(
					false,
					self::ID,
					'',
					$status,
					$duration,
					__( 'Tavily /usage endpoint returned HTTP 200 with an invalid JSON structure.', 'archondigital-autoblog' ),
					'invalid_response'
				);
			}

			return new ConnectionTestResult(
				true,
				self::ID,
				'',
				$status,
				$duration,
				__( 'Connection verified: Tavily API key is valid (checked via /usage without spending search credits).', 'archondigital-autoblog' )
			);
		}

		list( $err_code, $err_msg ) = $this->map_http_error( $status );
		return new ConnectionTestResult(
			false,
			self::ID,
			'',
			$status,
			$duration,
			$err_msg,
			$err_code
		);
	}

	public function search( string $api_key, ResearchRequest $request, int $timeout_seconds = self::DEFAULT_TIMEOUT ): ResearchResult {
		$trimmed_key = trim( $api_key );
		if ( $trimmed_key === '' ) {
			return new ResearchResult(
				false,
				self::ID,
				$request->query,
				array(),
				null,
				0,
				0,
				'missing_key',
				__( 'No Tavily API key is configured.', 'archondigital-autoblog' )
			);
		}

		$timeout = self::sanitize_timeout( $timeout_seconds );
		$payload = $this->build_search_payload( $request );
		$headers = array(
			'Authorization' => 'Bearer ' . $trimmed_key,
		);

		try {
			$response = $this->transport->post_json( self::SEARCH_URL, $headers, $payload, $timeout );
		} catch ( ProviderException $e ) {
			return new ResearchResult(
				false,
				self::ID,
				$request->query,
				array(),
				null,
				$e->http_status(),
				0,
				$e->error_code(),
				$e->getMessage()
			);
		}

		$status   = $response['status'];
		$duration = $response['duration_ms'];
		$body     = $response['body'];

		if ( $status !== 200 ) {
			list( $err_code, $err_msg ) = $this->map_http_error( $status );
			return new ResearchResult(
				false,
				self::ID,
				$request->query,
				array(),
				null,
				$status,
				$duration,
				$err_code,
				$err_msg
			);
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['results'] ) || ! is_array( $decoded['results'] ) ) {
			return new ResearchResult(
				false,
				self::ID,
				$request->query,
				array(),
				null,
				$status,
				$duration,
				'invalid_response',
				__( 'Tavily API returned an invalid or unreadable JSON payload.', 'archondigital-autoblog' )
			);
		}

		$credits = ( isset( $decoded['usage']['credits'] ) && is_numeric( $decoded['usage']['credits'] ) )
			? (float) $decoded['usage']['credits']
			: null;

		$request_id = ( isset( $decoded['request_id'] ) && is_string( $decoded['request_id'] ) && trim( $decoded['request_id'] ) !== '' )
			? substr( trim( $decoded['request_id'] ), 0, 128 )
			: null;

		$fetched_at = function_exists( 'current_time' )
			? Database::now_utc()
			: gmdate( 'Y-m-d H:i:s' );

		$items = array();
		foreach ( $decoded['results'] as $raw_item ) {
			if ( ! is_array( $raw_item ) ) {
				continue;
			}
			$url = isset( $raw_item['url'] ) && is_string( $raw_item['url'] ) ? trim( $raw_item['url'] ) : '';
			if ( $url === '' ) {
				continue;
			}

			$title   = isset( $raw_item['title'] ) && is_string( $raw_item['title'] ) ? $raw_item['title'] : '';
			$snippet = isset( $raw_item['content'] ) && is_string( $raw_item['content'] ) ? $raw_item['content'] : '';
			$host    = function_exists( 'wp_parse_url' )
				? (string) wp_parse_url( $url, PHP_URL_HOST )
				: (string) parse_url( $url, PHP_URL_HOST );
			$domain  = strtolower( trim( $host ) );

			$score = ( isset( $raw_item['score'] ) && is_numeric( $raw_item['score'] ) )
				? max( 0.0, min( 1.0, (float) $raw_item['score'] ) )
				: null;

			$published = ( isset( $raw_item['published_date'] ) && is_string( $raw_item['published_date'] ) && trim( $raw_item['published_date'] ) !== '' )
				? trim( $raw_item['published_date'] )
				: null;

			$items[] = new ResearchSourceItem(
				$url,
				$title,
				$snippet,
				$domain,
				$score,
				$published,
				null, // include_raw_content is strictly false.
				self::ID,
				'',
				'',
				$fetched_at
			);

			if ( count( $items ) >= $request->max_results ) {
				break;
			}
		}

		return new ResearchResult(
			true,
			self::ID,
			$request->query,
			$items,
			$credits,
			$status,
			$duration,
			'',
			__( 'Tavily web research search completed.', 'archondigital-autoblog' ),
			$request_id
		);
	}

	/**
	 * Build strictly whitelisted Tavily /search payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build_search_payload( ResearchRequest $request ): array {
		$payload = array(
			'query'               => $request->query,
			'search_depth'        => $request->search_depth,
			'topic'               => $request->topic,
			'max_results'         => $request->max_results,
			'include_answer'      => false,
			'include_images'      => false,
			'include_raw_content' => false,
			'include_usage'       => true,
		);

		if ( $request->search_depth === 'advanced' && $request->chunks_per_source !== null ) {
			$payload['chunks_per_source'] = $request->chunks_per_source;
		}
		if ( $request->time_range !== null ) {
			$payload['time_range'] = $request->time_range;
		}
		if ( ! empty( $request->include_domains ) ) {
			$payload['include_domains'] = $request->include_domains;
		}
		if ( ! empty( $request->exclude_domains ) ) {
			$payload['exclude_domains'] = $request->exclude_domains;
		}

		return $payload;
	}

	/**
	 * @return array{0:string,1:string} [error_code, safe_message]
	 */
	private function map_http_error( int $status ): array {
		if ( $status >= 300 && $status < 400 ) {
			return array(
				'unexpected_redirect',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Tavily API returned an unexpected redirect (HTTP %d).', 'archondigital-autoblog' ),
					$status
				),
			);
		}
		if ( $status === 400 ) {
			return array(
				'bad_request',
				__( 'Tavily API rejected the search request (HTTP 400). Verify search parameters.', 'archondigital-autoblog' ),
			);
		}
		if ( $status === 401 || $status === 403 ) {
			return array(
				'auth_failed',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Tavily authentication or permission check failed (HTTP %d). Verify your API key.', 'archondigital-autoblog' ),
					$status
				),
			);
		}
		if ( $status === 429 ) {
			return array(
				'rate_limited',
				__( 'Tavily API rate limit exceeded (HTTP 429). Please wait before retrying.', 'archondigital-autoblog' ),
			);
		}
		if ( $status === 432 ) {
			return array(
				'plan_limit_exceeded',
				__( 'Tavily account plan limit exceeded (HTTP 432).', 'archondigital-autoblog' ),
			);
		}
		if ( $status === 433 ) {
			return array(
				'payg_limit_exceeded',
				__( 'Tavily pay-as-you-go credit limit exceeded (HTTP 433).', 'archondigital-autoblog' ),
			);
		}
		if ( $status >= 500 ) {
			return array(
				'server_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Tavily API service error (HTTP %d).', 'archondigital-autoblog' ),
					$status
				),
			);
		}

		return array(
			'http_error',
			sprintf(
				/* translators: %d: HTTP status code */
				__( 'Unexpected Tavily API HTTP status (%d).', 'archondigital-autoblog' ),
				$status
			),
		);
	}
}
