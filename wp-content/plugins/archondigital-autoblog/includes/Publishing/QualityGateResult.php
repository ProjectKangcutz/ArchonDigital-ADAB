<?php
/**
 * Immutable structured result DTO returned by QualityGate::evaluate().
 *
 * Indicates strictly technical and editorial-policy readiness (never factual
 * verification).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Publishing;

defined( 'ABSPATH' ) || exit;

final class QualityGateResult {

	/** @var bool */
	public $passed;

	/** @var array<int,array{code:string,message:string}> */
	public $failed_checks;

	/** @var array<int,array{code:string,message:string}> */
	public $warnings;

	/** @var string UTC timestamp */
	public $checked_at;

	/** @var string */
	public $policy_version;

	/**
	 * @param array<int,array{code:string,message:string}> $failed_checks
	 * @param array<int,array{code:string,message:string}> $warnings
	 */
	public function __construct(
		bool $passed,
		array $failed_checks,
		array $warnings,
		string $checked_at,
		string $policy_version
	) {
		$this->passed         = $passed;
		$this->failed_checks  = array_values( $failed_checks );
		$this->warnings       = array_values( $warnings );
		$this->checked_at     = $checked_at;
		$this->policy_version = $policy_version;
	}

	/**
	 * @return array{
	 *   passed:bool,
	 *   failed_checks:array<int,array{code:string,message:string}>,
	 *   warnings:array<int,array{code:string,message:string}>,
	 *   checked_at:string,
	 *   policy_version:string
	 * }
	 */
	public function to_array(): array {
		return array(
			'passed'         => $this->passed,
			'failed_checks'  => $this->failed_checks,
			'warnings'       => $this->warnings,
			'checked_at'     => $this->checked_at,
			'policy_version' => $this->policy_version,
		);
	}

	public function first_error_code(): string {
		if ( empty( $this->failed_checks ) ) {
			return '';
		}
		return (string) ( $this->failed_checks[0]['code'] ?? 'quality_gate_failed' );
	}

	public function summary_message(): string {
		if ( $this->passed ) {
			return __( 'All technical and policy Quality Gate checks passed.', 'archondigital-autoblog' );
		}
		$messages = array();
		foreach ( $this->failed_checks as $check ) {
			if ( ! empty( $check['message'] ) ) {
				$messages[] = (string) $check['message'];
			}
		}
		return implode( ' ', $messages );
	}
}
