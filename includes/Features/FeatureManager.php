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
	 * Feature registry: feature => minimum edition, shipping stage, and
	 * explicit implementation flag.
	 */
	private const FEATURES = array(
		'basic_dashboard'        => array( 'min' => self::EDITION_FREE, 'stage' => 1, 'implemented' => true ),
		'article_generation'     => array( 'min' => self::EDITION_FREE, 'stage' => 3, 'implemented' => true ),
		'keyword_research'       => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => true ),
		'source_research'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => true ),
		// Recognized centrally; implemented in later stages.
		'image_retrieval'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => false ),
		'ai_image_generation'    => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => false ),
		'publishing_workflow'    => array( 'min' => self::EDITION_PREMIUM, 'stage' => 6, 'implemented' => true ),
		'bulk_generation'        => array( 'min' => self::EDITION_PREMIUM, 'stage' => 5, 'implemented' => true ),
		'batch_processing'       => array( 'min' => self::EDITION_PREMIUM, 'stage' => 5, 'implemented' => true ),
		'advanced_queue'         => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => false ),
		'scheduling_automation'     => array( 'min' => self::EDITION_PREMIUM, 'stage' => 6, 'implemented' => true ),
		'adsense_optimization'      => array( 'min' => self::EDITION_PREMIUM, 'stage' => 4, 'implemented' => false ),
		// Stage 7: SEO Optimization & Content Intelligence.
		'basic_seo_analysis'        => array( 'min' => self::EDITION_FREE, 'stage' => 7, 'implemented' => true ),
		'readability_analysis'      => array( 'min' => self::EDITION_FREE, 'stage' => 7, 'implemented' => true ),
		'content_quality_score'     => array( 'min' => self::EDITION_FREE, 'stage' => 7, 'implemented' => true ),
		'seo_metadata_integration'  => array( 'min' => self::EDITION_FREE, 'stage' => 7, 'implemented' => true ),
		'ai_seo_recommendations'    => array( 'min' => self::EDITION_PREMIUM, 'stage' => 7, 'implemented' => true ),
		'advanced_internal_linking' => array( 'min' => self::EDITION_PREMIUM, 'stage' => 7, 'implemented' => true ),
		'seo_analysis_history'      => array( 'min' => self::EDITION_PREMIUM, 'stage' => 7, 'implemented' => true ),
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
	 * Stage 3 implements basic_dashboard and single-draft article_generation.
	 */
	public function is_implemented( string $feature ): bool {
		return isset( self::FEATURES[ $feature ]['implemented'] )
			&& self::FEATURES[ $feature ]['implemented'] === true;
	}

	/**
	 * Whether a feature is both entitled for the active edition and implemented.
	 */
	public function is_available( string $feature ): bool {
		return $this->entitled( $feature ) && $this->is_implemented( $feature );
	}

	/**
	 * @return array<string,array{min:string,stage:int,implemented:bool}>
	 */
	public static function registry(): array {
		return self::FEATURES;
	}
}
