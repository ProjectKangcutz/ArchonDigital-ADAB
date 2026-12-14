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

final class OpenAiProvider implements ProviderInterface, TextGenerationInterface {

	public const ID            = 'openai';
	public const DEFAULT_MODEL = 'gpt-6.2-sol';
	public const PRESET_MODELS = array(
		'gpt-6.2-sol',
		'gpt-6.2-astra',
	);
	private const BASE_URL      = 'https://api.openai.com/v1/models/';
	private const RESPONSES_URL = 'https://api.openai.com/v1/responses';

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

	public function generate(
		string $api_key,
		string $model,
		array $prompt_payload,
		int $timeout_seconds = ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS
	): GenerationResult {
		$trimmed_key      = trim( $api_key );
		$normalized_model = $model !== '' ? $this->normalize_model( $model ) : self::DEFAULT_MODEL;

		if ( $trimmed_key === '' ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				null,
				null,
				0,
				0,
				'',
				'missing_key',
				__( 'No OpenAI API key is configured.', 'archondigital-autoblog' )
			);
		}

		if ( ! $this->is_valid_model_format( $normalized_model ) ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				null,
				null,
				0,
				0,
				'',
				'invalid_model',
				__( 'Invalid OpenAI model identifier format.', 'archondigital-autoblog' )
			);
		}

		$instructions = isset( $prompt_payload['system'] ) ? (string) $prompt_payload['system'] : '';
		$input        = isset( $prompt_payload['user'] ) ? (string) $prompt_payload['user'] : '';
		$max_tokens   = isset( $prompt_payload['max_output_tokens'] ) ? max( 512, (int) $prompt_payload['max_output_tokens'] ) : 3500;

		// Deliberately omit `temperature` and other legacy sampling parameters
		// that may be rejected by GPT-6.2 / reasoning models on Responses API.
		$body_payload = array(
			'model'             => $normalized_model,
			'instructions'      => $instructions,
			'input'             => $input,
			'max_output_tokens' => $max_tokens,
		);

		if ( ! empty( $prompt_payload['json_schema'] ) && is_array( $prompt_payload['json_schema'] ) ) {
			$body_payload['text'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'name'   => 'adab_article_draft',
					'strict' => true,
					'schema' => self::strict_json_schema( $prompt_payload['json_schema'] ),
				),
			);
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $trimmed_key,
		);

		try {
			$response = $this->transport->post_json( self::RESPONSES_URL, $headers, $body_payload, $timeout_seconds );
		} catch ( ProviderException $e ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				null,
				null,
				$e->http_status(),
				0,
				'',
				$e->error_code(),
				$e->getMessage()
			);
		}

		$status   = $response['status'];
		$duration = $response['duration_ms'];
		$body     = $response['body'];

		if ( $status !== 200 ) {
			return $this->map_http_failure( $normalized_model, $status, $duration );
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				null,
				null,
				$status,
				$duration,
				'',
				'invalid_response',
				__( 'OpenAI API returned an unreadable JSON payload.', 'archondigital-autoblog' )
			);
		}

		$usage      = isset( $decoded['usage'] ) && is_array( $decoded['usage'] ) ? $decoded['usage'] : array();
		$tokens_in  = isset( $usage['input_tokens'] ) && is_numeric( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : null;
		$tokens_out = isset( $usage['output_tokens'] ) && is_numeric( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : null;

		$resp_status = isset( $decoded['status'] ) ? strtolower( (string) $decoded['status'] ) : '';
		if ( $resp_status === 'incomplete' ) {
			$reason = isset( $decoded['incomplete_details']['reason'] ) ? strtolower( (string) $decoded['incomplete_details']['reason'] ) : '';
			if ( $reason === 'content_filter' ) {
				return new GenerationResult(
					false,
					self::ID,
					$normalized_model,
					'',
					$tokens_in,
					$tokens_out,
					$status,
					$duration,
					'safety',
					'safety_blocked',
					__( 'OpenAI stopped generation due to content safety filtering.', 'archondigital-autoblog' )
				);
			}
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				$tokens_in,
				$tokens_out,
				$status,
				$duration,
				'incomplete',
				'truncated_output',
				__( 'OpenAI response was incomplete (likely reached max_output_tokens).', 'archondigital-autoblog' )
			);
		}

		if ( $resp_status === 'failed' || ! empty( $decoded['error'] ) ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				$tokens_in,
				$tokens_out,
				$status,
				$duration,
				'failed',
				'provider_failed',
				__( 'OpenAI reported an unsuccessful response status.', 'archondigital-autoblog' )
			);
		}

		$output_items = isset( $decoded['output'] ) && is_array( $decoded['output'] ) ? $decoded['output'] : array();
		$text         = '';

		// Iterate all output items (reasoning items may precede message items).
		foreach ( $output_items as $item ) {
			if ( ! is_array( $item ) || ( $item['type'] ?? '' ) !== 'message' ) {
				continue;
			}
			$contents = isset( $item['content'] ) && is_array( $item['content'] ) ? $item['content'] : array();
			foreach ( $contents as $part ) {
				if ( ! is_array( $part ) ) {
					continue;
				}
				$part_type = isset( $part['type'] ) ? (string) $part['type'] : '';
				if ( $part_type === 'refusal' ) {
					return new GenerationResult(
						false,
						self::ID,
						$normalized_model,
						'',
						$tokens_in,
						$tokens_out,
						$status,
						$duration,
						'refusal',
						'model_refusal',
						__( 'OpenAI model declined the generation request (refusal).', 'archondigital-autoblog' )
					);
				}
				if ( $part_type === 'output_text' && isset( $part['text'] ) && is_string( $part['text'] ) ) {
					$text .= $part['text'];
				}
			}
		}

		$text = trim( $text );
		if ( $text === '' ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				$tokens_in,
				$tokens_out,
				$status,
				$duration,
				$resp_status,
				'empty_output',
				__( 'OpenAI Responses API returned no output text message.', 'archondigital-autoblog' )
			);
		}

		return new GenerationResult(
			true,
			self::ID,
			$normalized_model,
			$text,
			$tokens_in,
			$tokens_out,
			$status,
			$duration,
			'stop',
			'',
			__( 'OpenAI article generation completed.', 'archondigital-autoblog' )
		);
	}

	/**
	 * Recursively strip JSON Schema validation keywords unsupported by OpenAI
	 * Responses API `text.format` with `strict: true` (e.g., minItems/maxItems).
	 *
	 * @param array<string,mixed> $schema
	 * @return array<string,mixed>
	 */
	public static function strict_json_schema( array $schema ): array {
		$unsupported = array(
			'minItems',
			'maxItems',
			'uniqueItems',
			'minLength',
			'maxLength',
			'pattern',
			'minimum',
			'maximum',
			'exclusiveMinimum',
			'exclusiveMaximum',
			'multipleOf',
			'format',
		);

		$out = array();
		foreach ( $schema as $key => $value ) {
			if ( in_array( (string) $key, $unsupported, true ) ) {
				continue;
			}
			if ( $key === 'properties' && is_array( $value ) ) {
				$props = array();
				foreach ( $value as $prop_name => $prop_schema ) {
					$props[ $prop_name ] = is_array( $prop_schema )
						? self::strict_json_schema( $prop_schema )
						: $prop_schema;
				}
				$out['properties'] = $props;
				continue;
			}
			if ( $key === 'items' && is_array( $value ) ) {
				$out['items'] = self::strict_json_schema( $value );
				continue;
			}
			if ( $key === 'anyOf' && is_array( $value ) ) {
				$out['anyOf'] = array_map(
					static function ( $branch ) {
						return is_array( $branch ) ? self::strict_json_schema( $branch ) : $branch;
					},
					$value
				);
				continue;
			}
			$out[ $key ] = $value;
		}

		return $out;
	}

	private function map_http_failure( string $model, int $status, int $duration ): GenerationResult {
		if ( $status >= 300 && $status < 400 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'unexpected_redirect', sprintf( __( 'OpenAI API returned an unexpected redirect (HTTP %d).', 'archondigital-autoblog' ), $status ) );
		}
		if ( $status === 400 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'bad_request', __( 'OpenAI API rejected the generation request (HTTP 400). Verify model and structured output support.', 'archondigital-autoblog' ) );
		}
		if ( $status === 401 || $status === 403 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'auth_failed', sprintf( __( 'OpenAI authentication or permission check failed (HTTP %d).', 'archondigital-autoblog' ), $status ) );
		}
		if ( $status === 404 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'model_not_found', sprintf( __( 'OpenAI model "%s" was not found or is unavailable (HTTP 404).', 'archondigital-autoblog' ), $model ) );
		}
		if ( $status === 429 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'rate_limited', __( 'OpenAI API rate limit or quota exceeded (HTTP 429).', 'archondigital-autoblog' ) );
		}
		if ( $status >= 500 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'server_error', sprintf( __( 'OpenAI API service error (HTTP %d).', 'archondigital-autoblog' ), $status ) );
		}
		return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'http_error', sprintf( __( 'Unexpected OpenAI API HTTP status (%d).', 'archondigital-autoblog' ), $status ) );
	}
}
