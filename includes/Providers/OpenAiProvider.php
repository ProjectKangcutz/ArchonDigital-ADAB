<?php
/**
 * OpenAI BYOK provider adapter (Stage 2).
 *
 * Verifies API key and model metadata access via:
 *   GET https://api.openai.com/v1/models/{model}
 * with the key supplied exclusively in the `Authorization: Bearer` header.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class OpenAiProvider implements ProviderInterface {

	public const ID            = 'openai';
	public const DEFAULT_MODEL = 'gpt-6.2-sol';
	public const PRESET_MODELS = array(
		'gpt-6.2-sol',
		'gpt-6.2-astra',
	);
	private const BASE_URL     = 'https://api.openai.com/v1/models/';

	/** @var HttpTransport */
	private $transport;

	public function __construct( ?HttpTransport $transport = null ) {
		$this->transport = $transport ?? new HttpTransport();
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'OpenAI', 'archondigital-autoblog' );
	}

	public function default_model(): string {
		return self::DEFAULT_MODEL;
	}

	/**
	 * @return string[]
	 */
	public function preset_models(): array {
		return self::PRESET_MODELS;
	}

	public function normalize_model( string $model ): string {
		return trim( $model );
	}

	public function is_valid_model_format( string $model ): bool {
		$clean = $this->normalize_model( $model );
		if ( $clean === '' || strlen( $clean ) > 128 ) {
			return false;
		}
		return (bool) preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}$/', $clean );
	}

	public function test_connection( string $api_key, string $model, int $timeout_seconds = HttpTransport::DEFAULT_TEST_TIMEOUT ): ConnectionTestResult {
		$trimmed_key      = trim( $api_key );
		$normalized_model = $model !== '' ? $this->normalize_model( $model ) : self::DEFAULT_MODEL;

		if ( $trimmed_key === '' ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				0,
				0,
				__( 'No OpenAI API key is configured or provided.', 'archondigital-autoblog' ),
				'missing_key'
			);
		}

		if ( ! $this->is_valid_model_format( $normalized_model ) ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				0,
				0,
				__( 'Invalid OpenAI model identifier format.', 'archondigital-autoblog' ),
				'invalid_model'
			);
		}

		$url     = self::BASE_URL . rawurlencode( $normalized_model );
		$headers = array(
			'Authorization' => 'Bearer ' . $trimmed_key,
			'Accept'        => 'application/json',
		);

		try {
			$response = $this->transport->get( $url, $headers, $timeout_seconds );
		} catch ( ProviderException $e ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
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
			if ( $body !== '' ) {
				$decoded = json_decode( $body, true );
				if ( ! is_array( $decoded ) ) {
					return new ConnectionTestResult(
						false,
						self::ID,
						$normalized_model,
						$status,
						$duration,
						__( 'OpenAI API returned HTTP 200 with an unreadable JSON payload.', 'archondigital-autoblog' ),
						'invalid_response'
					);
				}
			}

			return new ConnectionTestResult(
				true,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				sprintf(
					/* translators: %s: normalized OpenAI model identifier */
					__( 'Connection verified: OpenAI credential and model metadata (%s) are accessible. Generation, billing, and quota are not verified by this check.', 'archondigital-autoblog' ),
					$normalized_model
				)
			);
		}

		if ( $status >= 300 && $status < 400 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'OpenAI API endpoint returned an unexpected redirect (HTTP %d).', 'archondigital-autoblog' ),
					$status
				),
				'unexpected_redirect'
			);
		}

		if ( $status === 400 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				__( 'OpenAI API rejected the request (HTTP 400). Verify the model identifier.', 'archondigital-autoblog' ),
				'bad_request'
			);
		}

		if ( $status === 401 || $status === 403 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'OpenAI authentication or permission check failed (HTTP %d). Verify your API key.', 'archondigital-autoblog' ),
					$status
				),
				'auth_failed'
			);
		}

		if ( $status === 404 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				sprintf(
					/* translators: %s: normalized OpenAI model identifier */
					__( 'OpenAI model "%s" was not found or is unavailable for this account (HTTP 404).', 'archondigital-autoblog' ),
					$normalized_model
				),
				'model_not_found'
			);
		}

		if ( $status === 429 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				__( 'OpenAI API rate limit or quota exceeded (HTTP 429).', 'archondigital-autoblog' ),
				'rate_limited'
			);
		}

		if ( $status >= 500 ) {
			return new ConnectionTestResult(
				false,
				self::ID,
				$normalized_model,
				$status,
				$duration,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'OpenAI API service error (HTTP %d).', 'archondigital-autoblog' ),
					$status
				),
				'server_error'
			);
		}

		return new ConnectionTestResult(
			false,
			self::ID,
			$normalized_model,
			$status,
			$duration,
			sprintf(
				/* translators: %d: HTTP status code */
				__( 'Unexpected OpenAI API HTTP status (%d).', 'archondigital-autoblog' ),
				$status
			),
			'http_error'
		);
	}
}
