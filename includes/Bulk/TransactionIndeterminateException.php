<?php
/**
 * Exception thrown when an InnoDB transaction enters the `indeterminate`
 * terminal state (START TRANSACTION failure, ROLLBACK failure, or COMMIT
 * outcome ambiguity). Callers MUST stop further mutations on the poisoned
 * connection and defer state resolution to idempotent recovery.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Bulk;

defined( 'ABSPATH' ) || exit;

final class TransactionIndeterminateException extends \RuntimeException {

	/** @var string */
	private $tx_state;

	/** @var string */
	private $phase;

	public function __construct(
		string $message,
		string $phase = 'commit',
		string $tx_state = BatchTxExecutor::STATE_INDETERMINATE,
		?\Throwable $previous = null
	) {
		parent::__construct( $message, 0, $previous );
		$this->phase    = $phase;
		$this->tx_state = $tx_state;
	}

	public function tx_state(): string {
		return $this->tx_state;
	}

	public function phase(): string {
		return $this->phase;
	}
}
