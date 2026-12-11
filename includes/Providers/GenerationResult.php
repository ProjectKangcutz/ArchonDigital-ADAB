<?php
/**
 * Immutable DTO for Stage 3 provider text generation responses.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class GenerationResult {

	public readonly bool $ok;
	public readonly string $provider;
	public readonly string $model;
	public readonly string $raw_text;
	public readonly ?int $tokens_in;
	public readonly ?int $tokens_out;
	public readonly int $http_status;
	public readonly int $duration_ms;
	public readonly string $finish_reason;
	public readonly string $error_code;
	public readonly string $message;
	public readonly string $upstream_status;
	public readonly string $error_detail;

	public function __construct(
		bool $ok,
		string $provider,
		string $model,
		string $raw_text = '',
		?int $tokens_in = null,
		?int $tokens_out = null,
		int $http_status = 0,
		int $duration_ms = 0,
		string $finish_reason = '',
		string $error_code = '',
		string $message = '',
		string $upstream_status = '',
		string $error_detail = ''
	) {
		$this->ok              = $ok;
		$this->provider        = $provider;
		$this->model           = $model;
		$this->raw_text        = $raw_text;
		$this->tokens_in       = $tokens_in;
		$this->tokens_out      = $tokens_out;
		$this->http_status     = $http_status;
		$this->duration_ms     = max( 0, $duration_ms );
		$this->finish_reason   = $finish_reason;
		$this->error_code      = $error_code;
		$this->message         = $message;
		$this->upstream_status = $upstream_status;
		$this->error_detail    = $error_detail;
	}
}
