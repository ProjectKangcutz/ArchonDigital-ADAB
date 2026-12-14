<?php
/**
 * Structured, secret-safe exception for provider configuration and API errors.
 *
 * Callers must never pass raw API keys, request headers, or unredacted
 * upstream response bodies into the exception message.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

class ProviderException extends \RuntimeException {

	/** @var string */
	private $error_code;

	/** @var int */
	private $http_status;

	public function __construct(
		string $error_code,
		string $message,
		int $http_status = 0,
		?\Throwable $previous = null
	) {
		parent::__construct( $message, $http_status, $previous );
		$this->error_code  = $error_code;
		$this->http_status = $http_status;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function http_status(): int {
		return $this->http_status;
	}
}
