<?php
/**
 * Contract for Stage 2 BYOK AI provider adapters.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

interface ProviderInterface {

	/**
	 * Stable machine identifier (e.g. 'gemini', 'openai').
	 */
	public function id(): string;

	/**
	 * Human-readable provider label for admin UI.
	 */
	public function label(): string;

	/**
	 * Default model identifier for initial configuration.
	 */
	public function default_model(): string;

	/**
	 * Preset model identifiers verified for Stage 2 initial selection.
	 *
	 * @return string[]
	 */
	public function preset_models(): array;

	/**
	 * Validate model identifier format (preset or custom).
	 */
	public function is_valid_model_format( string $model ): bool;

	/**
	 * Normalize user-supplied model identifier.
	 */
	public function normalize_model( string $model ): string;

	/**
	 * Verify credential and model metadata access against the provider API.
	 *
	 * Must not emit API keys in URLs, logs, or returned messages.
	 */
	public function test_connection( string $api_key, string $model, int $timeout_seconds = HttpTransport::DEFAULT_TEST_TIMEOUT ): ConnectionTestResult;
}
