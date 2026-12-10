<?php
/**
 * Contract for server-side BYOK web research provider adapters (Stage 4).
 *
 * Kept strictly separated from LLM ProviderInterface / TextGenerationInterface
 * so research providers never collide with active LLM provider selection.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

use ArchonDigital\AutoBlog\Providers\ConnectionTestResult;

defined( 'ABSPATH' ) || exit;

interface ResearchProviderInterface {

	public function id(): string;

	public function label(): string;

	/**
	 * Verify API key validity without spending search credits.
	 */
	public function test_connection( string $api_key, int $timeout_seconds = 30 ): ConnectionTestResult;

	/**
	 * Execute a single bounded web research query with 0 automatic retries.
	 */
	public function search( string $api_key, ResearchRequest $request, int $timeout_seconds = 30 ): ResearchResult;
}
