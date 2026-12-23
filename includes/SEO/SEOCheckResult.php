<?php
/**
 * Immutable DTO representing a single deterministic SEO or readability check.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class SEOCheckResult {

	public const STATUS_PASS           = 'pass';
	public const STATUS_WARNING        = 'warning';
	public const STATUS_FAIL           = 'fail';
	public const STATUS_NOT_APPLICABLE = 'not_applicable';

	public const VALID_STATUSES = array(
		self::STATUS_PASS,
		self::STATUS_WARNING,
		self::STATUS_FAIL,
		self::STATUS_NOT_APPLICABLE,
	);

	public readonly string $check_id;
	public readonly string $label;
	public readonly string $category;
	public readonly string $status;
	public readonly float $score;
	public readonly float $max_score;
	public readonly bool $critical;
	public readonly string $message;
	public readonly string $recommendation;

	/** @var array<string,mixed> */
	public readonly array $evidence;

	/**
	 * @param array<string,mixed> $evidence
	 */
	public function __construct(
		string $check_id,
		string $label,
		string $category,
		string $status,
		float $score,
		float $max_score,
		bool $critical = false,
		string $message = '',
		string $recommendation = '',
		array $evidence = array()
	) {
		$clean_status = in_array( $status, self::VALID_STATUSES, true )
			? $status
			: self::STATUS_NOT_APPLICABLE;

		$clean_max   = max( 0.0, $max_score );
		$clean_score = $clean_status === self::STATUS_NOT_APPLICABLE
			? 0.0
			: max( 0.0, min( $clean_max > 0.0 ? $clean_max : $score, $score ) );

		$this->check_id       = sanitize_key( $check_id );
		$this->label          = $label;
		$this->category       = sanitize_key( $category );
		$this->status         = $clean_status;
		$this->score          = round( $clean_score, 2 );
		$this->max_score      = round( $clean_max, 2 );
		$this->critical       = $critical;
		$this->message        = $message;
		$this->recommendation = $recommendation;
		$this->evidence       = $evidence;
	}

	public function is_applicable(): bool {
		return $this->status !== self::STATUS_NOT_APPLICABLE && $this->max_score > 0.0;
	}

	public function is_critical_failure(): bool {
		return $this->critical && $this->status === self::STATUS_FAIL;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'check_id'       => $this->check_id,
			'label'          => $this->label,
			'category'       => $this->category,
			'status'         => $this->status,
			'score'          => $this->score,
			'max_score'      => $this->max_score,
			'critical'       => $this->critical,
			'message'        => $this->message,
			'recommendation' => $this->recommendation,
			'evidence'       => $this->evidence,
		);
	}
}
