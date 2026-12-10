<?php
/**
 * Registry of supported Stage 4 BYOK research provider adapters.
 *
 * Isolated from ProviderRegistry (LLM adapters).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

use ArchonDigital\AutoBlog\Providers\HttpTransport;

defined( 'ABSPATH' ) || exit;

final class ResearchProviderRegistry {

	/** @var array<string,ResearchProviderInterface> */
	private $providers = array();

	public function __construct( ?HttpTransport $transport = null ) {
		$transport = $transport ?? new HttpTransport();

		$adapters = array(
			new TavilyProvider( $transport ),
		);

		foreach ( $adapters as $adapter ) {
			$this->providers[ $adapter->id() ] = $adapter;
		}
	}

	/**
	 * @return array<string,ResearchProviderInterface>
	 */
	public function all(): array {
		return $this->providers;
	}

	public function get( string $id ): ?ResearchProviderInterface {
		return $this->providers[ $id ] ?? null;
	}

	public function has( string $id ): bool {
		return isset( $this->providers[ $id ] );
	}

	/**
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->providers );
	}
}
