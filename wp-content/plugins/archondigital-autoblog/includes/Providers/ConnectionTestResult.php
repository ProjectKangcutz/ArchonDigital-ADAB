<?php
/**
 * Immutable result DTO for server-side provider connection tests.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class ConnectionTestResult {

	public readonly bool $ok;
	public readonly string $provider;
	public readonly string $model;
	public readonly int $http_status;
	public readonly int $duration_ms;
	public readonly string $message;
	public readonly string $error_code;

	public function __construct(
		bool $ok,
		string $provider,
		string $model,
		int $http_status,
		int $duration_ms,
		string $message,
		string $error_code = ''
	) {
		$this->ok          = $ok;
		$this->provider    = $provider;
		$this->model       = $model;
		$this->http_status = $http_status;
		$this->duration_ms = max( 0, $duration_ms );
		$this->message     = $message;
		$this->error_code  = $error_code;
	}
}
