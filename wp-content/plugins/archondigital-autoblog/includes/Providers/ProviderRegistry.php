<?php
/**
 * Registry of supported Stage 2 BYOK provider adapters.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Providers;

defined( 'ABSPATH' ) || exit;

final class ProviderRegistry {

	/** @var array<string,ProviderInterface> */
	private $providers = array();

	public function __construct( ?HttpTransport $transport = null ) {
		$transport = $transport ?? new HttpTransport();

		$adapters = array(
			new GeminiProvider( $transport ),
			new OpenAiProvider( $transport ),
		);

		foreach ( $adapters as $adapter ) {
			$this->providers[ $adapter->id() ] = $adapter;
		}
	}

	/**
	 * @return array<string,ProviderInterface>
	 */
	public function all(): array {
		return $this->providers;
	}

	public function get( string $id ): ?ProviderInterface {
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
