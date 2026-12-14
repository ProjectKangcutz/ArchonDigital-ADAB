<?php
/**
 * Google Gemini BYOK provider adapter (Stage 2).
 *
 * Verifies API key and model metadata access via:
 *   GET https://generativelanguage.googleapis.com/v1beta/models/{model}
 * with the key supplied exclusively in the `x-goog-api-key` request header.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class GeminiProvider implements ProviderInterface, TextGenerationInterface {

	public const ID            = 'gemini';
	public const DEFAULT_MODEL = 'gemini-3.8-flash';
	public const PRESET_MODELS = array(
		'gemini-3.8-flash',
		'gemini-3.5-flash-lite',
	);
	private const BASE_URL     = 'https://generativelanguage.googleapis.com/v1beta/models/';

	/** @var HttpTransport */
	private $transport;

	public function __construct( ?HttpTransport $transport = null ) {
		$this->transport = $transport ?? new HttpTransport();
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Google Gemini', 'archondigital-autoblog' );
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
		$clean = trim( $model );
		if ( stripos( $clean, 'models/' ) === 0 ) {
			$clean = substr( $clean, 7 );
		}
		return trim( $clean );
	}

	public function is_valid_model_format( string $model ): bool {
		$clean = $this->normalize_model( $model );
		if ( $clean === '' || strlen( $clean ) > 128 ) {
			return false;
		}
		return (bool) preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/', $clean );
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
				__( 'No Gemini API key is configured or provided.', 'archondigital-autoblog' ),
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
				__( 'Invalid Gemini model identifier format.', 'archondigital-autoblog' ),
				'invalid_model'
			);
		}

		$url     = self::BASE_URL . rawurlencode( $normalized_model );
		$headers = array(
			'x-goog-api-key' => $trimmed_key,
			'Accept'         => 'application/json',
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
						__( 'Gemini API returned HTTP 200 with an unreadable JSON payload.', 'archondigital-autoblog' ),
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
					/* translators: %s: normalized Gemini model identifier */
					__( 'Connection verified: Gemini credential and model metadata (%s) are accessible. Generation, billing, and quota are not verified by this check.', 'archondigital-autoblog' ),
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
					__( 'Gemini API endpoint returned an unexpected redirect (HTTP %d).', 'archondigital-autoblog' ),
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
				__( 'Gemini API rejected the request (HTTP 400). Verify the model identifier.', 'archondigital-autoblog' ),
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
					__( 'Gemini authentication or permission check failed (HTTP %d). Verify your API key.', 'archondigital-autoblog' ),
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
					/* translators: %s: normalized Gemini model identifier */
					__( 'Gemini model "%s" was not found or is unavailable for this account (HTTP 404).', 'archondigital-autoblog' ),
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
				__( 'Gemini API rate limit or quota exceeded (HTTP 429).', 'archondigital-autoblog' ),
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
					__( 'Gemini API service error (HTTP %d).', 'archondigital-autoblog' ),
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
				__( 'Unexpected Gemini API HTTP status (%d).', 'archondigital-autoblog' ),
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
				__( 'No Gemini API key is configured.', 'archondigital-autoblog' )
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
				__( 'Invalid Gemini model identifier format.', 'archondigital-autoblog' )
			);
		}

		$system_text = isset( $prompt_payload['system'] ) ? (string) $prompt_payload['system'] : '';
		$user_text   = isset( $prompt_payload['user'] ) ? (string) $prompt_payload['user'] : '';
		$max_tokens  = isset( $prompt_payload['max_output_tokens'] ) ? max( 512, (int) $prompt_payload['max_output_tokens'] ) : 3500;

		$generation_config = array(
			'maxOutputTokens'  => $max_tokens,
			'responseMimeType' => 'application/json',
		);

		if ( ! empty( $prompt_payload['json_schema'] ) && is_array( $prompt_payload['json_schema'] ) ) {
			$generation_config['responseJsonSchema'] = $prompt_payload['json_schema'];
		}

		$body_payload = array(
			'systemInstruction' => array(
				'parts' => array(
					array( 'text' => $system_text ),
				),
			),
			'contents'          => array(
				array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $user_text ),
					),
				),
			),
			'generationConfig'  => $generation_config,
		);

		$url     = self::BASE_URL . rawurlencode( $normalized_model ) . ':generateContent';
		$headers = array(
			'x-goog-api-key' => $trimmed_key,
		);

		try {
			$response = $this->transport->post_json( $url, $headers, $body_payload, $timeout_seconds );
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
			return $this->map_http_failure( $normalized_model, $status, $duration, $body );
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
				__( 'Gemini API returned an unreadable JSON payload.', 'archondigital-autoblog' )
			);
		}

		$usage      = isset( $decoded['usageMetadata'] ) && is_array( $decoded['usageMetadata'] ) ? $decoded['usageMetadata'] : array();
		$tokens_in  = isset( $usage['promptTokenCount'] ) && is_numeric( $usage['promptTokenCount'] ) ? (int) $usage['promptTokenCount'] : null;
		$tokens_out = isset( $usage['candidatesTokenCount'] ) && is_numeric( $usage['candidatesTokenCount'] ) ? (int) $usage['candidatesTokenCount'] : null;

		if ( ! empty( $decoded['promptFeedback']['blockReason'] ) ) {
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
				__( 'Gemini blocked the generation prompt due to safety policy.', 'archondigital-autoblog' )
			);
		}

		$candidate = isset( $decoded['candidates'][0] ) && is_array( $decoded['candidates'][0] ) ? $decoded['candidates'][0] : null;
		if ( $candidate === null ) {
			return new GenerationResult(
				false,
				self::ID,
				$normalized_model,
				'',
				$tokens_in,
				$tokens_out,
				$status,
				$duration,
				'',
				'invalid_response',
				__( 'Gemini API returned no generation candidate.', 'archondigital-autoblog' )
			);
		}

		$finish_reason = isset( $candidate['finishReason'] ) ? strtoupper( (string) $candidate['finishReason'] ) : '';
		$blocked_reasons = array( 'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII' );
		if ( in_array( $finish_reason, $blocked_reasons, true ) ) {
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
				__( 'Gemini stopped generation due to safety or content policy.', 'archondigital-autoblog' )
			);
		}

		if ( $finish_reason === 'MAX_TOKENS' ) {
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
				__( 'Gemini output was truncated because it reached the maximum output token budget.', 'archondigital-autoblog' )
			);
		}

		$parts = isset( $candidate['content']['parts'] ) && is_array( $candidate['content']['parts'] ) ? $candidate['content']['parts'] : array();
		$text  = '';
		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			if ( ! empty( $part['thought'] ) ) {
				continue;
			}
			if ( isset( $part['text'] ) && is_string( $part['text'] ) ) {
				$text .= $part['text'];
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
				strtolower( $finish_reason ),
				'empty_output',
				__( 'Gemini API returned an empty generation payload.', 'archondigital-autoblog' )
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
			$finish_reason !== '' ? strtolower( $finish_reason ) : 'stop',
			'',
			__( 'Gemini article generation completed.', 'archondigital-autoblog' )
		);
	}

	private function map_http_failure( string $model, int $status, int $duration, string $body = '' ): GenerationResult {
		list( $upstream_status, $error_detail ) = $this->extract_safe_error_diagnostics( $body );

		if ( $status >= 300 && $status < 400 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'unexpected_redirect', sprintf( __( 'Gemini API returned an unexpected redirect (HTTP %d).', 'archondigital-autoblog' ), $status ), $upstream_status, $error_detail );
		}
		if ( $status === 400 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'bad_request', __( 'Gemini API rejected the generation request (HTTP 400). Verify model parameter support.', 'archondigital-autoblog' ), $upstream_status, $error_detail );
		}
		if ( $status === 401 || $status === 403 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'auth_failed', sprintf( __( 'Gemini authentication or permission check failed (HTTP %d).', 'archondigital-autoblog' ), $status ), $upstream_status, $error_detail );
		}
		if ( $status === 404 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'model_not_found', sprintf( __( 'Gemini model "%s" was not found or is unavailable (HTTP 404).', 'archondigital-autoblog' ), $model ), $upstream_status, $error_detail );
		}
		if ( $status === 429 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'rate_limited', __( 'Gemini API rate limit or quota exceeded (HTTP 429).', 'archondigital-autoblog' ), $upstream_status, $error_detail );
		}
		if ( $status >= 500 ) {
			return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'server_error', sprintf( __( 'Gemini API service error (HTTP %d).', 'archondigital-autoblog' ), $status ), $upstream_status, $error_detail );
		}
		return new GenerationResult( false, self::ID, $model, '', null, null, $status, $duration, '', 'http_error', sprintf( __( 'Unexpected Gemini API HTTP status (%d).', 'archondigital-autoblog' ), $status ), $upstream_status, $error_detail );
	}

	/**
	 * Extract allowlisted, secret-free diagnostic fields (`error.status` and a
	 * bounded, sanitized summary of `error.message`) from non-200 Gemini JSON
	 * responses. Non-JSON or malformed payloads yield empty strings without error.
	 *
	 * @return array{0:string,1:string}
	 */
	private function extract_safe_error_diagnostics( string $body ): array {
		if ( trim( $body ) === '' ) {
			return array( '', '' );
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['error'] ) || ! is_array( $decoded['error'] ) ) {
			return array( '', '' );
		}

		$err             = $decoded['error'];
		$upstream_status = '';
		if ( isset( $err['status'] ) && is_string( $err['status'] ) ) {
			$clean_status    = preg_replace( '/[^A-Za-z0-9_-]/', '', trim( $err['status'] ) );
			$upstream_status = is_string( $clean_status ) ? substr( $clean_status, 0, 64 ) : '';
		}

		$error_detail = '';
		if ( isset( $err['message'] ) && is_string( $err['message'] ) ) {
			$raw_msg = function_exists( 'wp_strip_all_tags' )
				? wp_strip_all_tags( $err['message'] )
				: strip_tags( $err['message'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$clean_msg = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $raw_msg );
			$clean_msg = is_string( $clean_msg ) ? preg_replace( '/\s+/', ' ', trim( $clean_msg ) ) : '';
			if ( is_string( $clean_msg ) && $clean_msg !== '' ) {
				$clean_msg    = preg_replace( '/(?:x-goog-api-key|x-api-key|authorization)\s*[:=]\s*(?:(?:Bearer|Basic|Token)\s+)?\S+/i', '[redacted]', $clean_msg );
				$clean_msg    = preg_replace( '/\bBearer\s+\S+/i', '[redacted]', (string) $clean_msg );
				$clean_msg    = preg_replace( '/(?<![A-Za-z0-9_-])(?:api[_-]?key|token)\s*[:=]\s*\S+/i', '[redacted]', (string) $clean_msg );
				$clean_msg    = preg_replace( '/(?:AIza|sk-|tvly-)[A-Za-z0-9_-]{8,}/', '[redacted]', (string) $clean_msg );
				$clean_msg    = trim( (string) $clean_msg );
				$error_detail = function_exists( 'mb_substr' )
					? mb_substr( $clean_msg, 0, 200, 'UTF-8' )
					: substr( $clean_msg, 0, 200 );
			}
		}

		return array( $upstream_status, $error_detail );
	}
}
