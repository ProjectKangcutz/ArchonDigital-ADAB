<?php
/**
 * Immutable DTO representing the normalized result of a research provider search.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchResult {

	public readonly bool $ok;
	public readonly string $provider;
	public readonly string $query;
	/** @var ResearchSourceItem[] */
	public readonly array $sources;
	public readonly ?float $credits_used;
	public readonly int $http_status;
	public readonly int $duration_ms;
	public readonly string $error_code;
	public readonly string $message;
	public readonly ?string $request_id;

	/**
	 * @param ResearchSourceItem[] $sources
	 */
	public function __construct(
		bool $ok,
		string $provider,
		string $query,
		array $sources,
		?float $credits_used,
		int $http_status,
		int $duration_ms,
		string $error_code,
		string $message,
		?string $request_id = null
	) {
		$this->ok           = $ok;
		$this->provider     = $provider;
		$this->query        = $query;
		$this->sources      = $sources;
		$this->credits_used = $credits_used;
		$this->http_status  = $http_status;
		$this->duration_ms  = max( 0, $duration_ms );
		$this->error_code   = $error_code;
		$this->message      = $message;
		$this->request_id   = $request_id;
	}
}
