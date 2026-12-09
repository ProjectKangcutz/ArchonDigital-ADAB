<?php
/**
 * Central entitlement registry (Free / Premium).
 *
 * Edition resolution (highest priority first):
 *  1. Explicit constructor argument (used by tests / internal checks).
 *  2. ADAB_EDITION constant (wp-config.php, internal testing only).
 *  3. `adab_edition` filter.
 *  4. 'free' (safe default).
 *
 * Entitlement is not implementation: `entitled()` reports what an edition
 * may use; `is_implemented()` reports what actually exists in this stage.
 * Premium features are registered here so later stages can light them up
 * centrally without scattering edition checks across classes. There is
 * deliberately no license server or activation system in Stage 1.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Features;

defined( 'ABSPATH' ) || exit;

final class FeatureManager {

	public const EDITION_FREE = 'free';
	public const EDITION_PREMIUM = 'premium';

	/**
	 * Feature registry: feature => minimum edition + first stage shipping it.
	 */
	private const FEATURES = array(
		'basic_dashboard'        => array( 'min' => self::EDITION_FREE, 'stage' => 1 ),
		// Recognized centrally; implemented in later stages.
		'keyword_research'       => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'article_generation'     => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'source_research'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'image_retrieval'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'ai_image_generation'    => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'publishing_workflow'    => array( 'min' => self::EDITION_PREMIUM, 'stage' => 2 ),
		'bulk_generation'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 3 ),
		'batch_processing'       => array( 'min' => self::EDITION_PREMIUM, 'stage' => 3 ),
		'advanced_queue'         => array( 'min' => self::EDITION_PREMIUM, 'stage' => 3 ),
		'scheduling_automation'  => array( 'min' => self::EDITION_PREMIUM, 'stage' => 3 ),
		'adsense_optimization'   => array( 'min' => self::EDITION_PREMIUM, 'stage' => 3 ),
	);

	/** @var string */
	private $edition;

	public function __construct( ?string $edition = null ) {
		$edition = $edition !== null ? $edition : self::resolve_edition_from_config();
		$edition = strtolower( trim( (string) $edition ) );
		$this->edition = in_array( $edition, array( self::EDITION_FREE, self::EDITION_PREMIUM ), true )
			? $edition
			: self::EDITION_FREE;
	}

	private static function resolve_edition_from_config(): string {
		if ( defined( 'ADAB_EDITION' ) && is_string( ADAB_EDITION ) && ADAB_EDITION !== '' ) {
			return ADAB_EDITION;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'adab_edition', self::EDITION_FREE );
			if ( is_string( $filtered ) ) {
				return $filtered;
			}
		}
		return self::EDITION_FREE;
	}

	public function edition(): string {
		return $this->edition;
	}

	public function is_premium(): bool {
		return $this->edition === self::EDITION_PREMIUM;
	}

	/**
	 * Whether the current edition is entitled to a feature.
	 * Unknown features are never entitled.
	 */
	public function entitled( string $feature ): bool {
		if ( ! isset( self::FEATURES[ $feature ] ) ) {
			return false;
		}
		if ( self::FEATURES[ $feature ]['min'] === self::EDITION_FREE ) {
			return true;
		}
		return $this->is_premium();
	}

	/**
	 * Whether the feature is actually implemented in this codebase stage.
	 * Stage 1 implements only the basic dashboard.
	 */
	public function is_implemented( string $feature ): bool {
		return isset( self::FEATURES[ $feature ] )
			&& self::FEATURES[ $feature ]['stage'] <= 1;
	}

	/**
	 * @return array<string,array{min:string,stage:int}>
	 */
	public static function registry(): array {
		return self::FEATURES;
	}
}
