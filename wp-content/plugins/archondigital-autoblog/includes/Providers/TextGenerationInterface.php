<?php
/**
 * Contract for Stage 3 single-article text generation adapters.
 *
 * Kept separate from ProviderInterface so Stage 2 connection-test contracts
 * remain intact and backward compatible.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

interface TextGenerationInterface {

	/**
	 * Execute a single non-retried generation request against the provider API.
	 *
	 * @param string $api_key         Decrypted server-side API key (never persisted/logged).
	 * @param string $model           Normalized model identifier.
	 * @param array{
	 *   system:string,
	 *   user:string,
	 *   max_output_tokens:int,
	 *   json_schema?:array<string,mixed>
	 * } $prompt_payload
	 * @param int    $timeout_seconds Configured timeout (5..120s).
	 */
	public function generate(
		string $api_key,
		string $model,
		array $prompt_payload,
		int $timeout_seconds = ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS
	): GenerationResult;
}
