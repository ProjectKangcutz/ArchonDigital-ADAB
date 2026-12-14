<?php
/**
 * Isolated Stage 7 test runner for ArchonDigital AutoBlog.
 *
 * Usage:
 *   php tests/run-stage7.php
 *
 * Exit codes: 0 = all pass, 1 = failures, 2 = environment unusable.
 *
 * @package ArchonDigital\AutoBlog
 */

if ( php_sapi_name() !== 'cli' ) {
	exit;
}

require_once __DIR__ . '/bootstrap.php';

final class TestRunner {

	/** @var int */
	public $passed = 0;
	/** @var int */
	public $failed = 0;
	/** @var string[] */
	public $failures = array();
	/** @var string */
	private $suite = '';

	public function suite( string $name ): void {
		$this->suite = $name;
		echo "\n== {$name} ==\n";
	}

	public function assert( bool $condition, string $name ): void {
		if ( $condition ) {
			$this->passed++;
			echo "  PASS  {$name}\n";
		} else {
			$this->failed++;
			$this->failures[] = "[{$this->suite}] {$name}";
			echo "  FAIL  {$name}\n";
		}
	}

	/** @param mixed $expected @param mixed $actual */
	public function assert_same( $expected, $actual, string $name ): void {
		$this->assert(
			$expected === $actual,
			$name . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
		);
	}

	public function summary(): int {
		echo "\n----------------------------------------\n";
		echo "Passed: {$this->passed}  Failed: {$this->failed}\n";
		foreach ( $this->failures as $failure ) {
			echo "  FAILED: {$failure}\n";
		}
		return $this->failed === 0 ? 0 : 1;
	}
}

echo "ArchonDigital AutoBlog — Stage 7 isolated test suite\n";
echo 'PHP ' . PHP_VERSION . ' | WordPress ' . get_bloginfo( 'version' ) . "\n";

$runner = new TestRunner();

require __DIR__ . '/unit/16-seo.php';

exit( $runner->summary() );
