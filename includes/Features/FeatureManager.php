<?php
/**
 * Central entitlement & implementation registry (Free / Premium).
 *
 * Stage 8A refactor:
 * - All entitlement decisions delegate exclusively to EntitlementResolver.
 * - Production bypasses (ADAB_EDITION constant, `adab_edition` filter, and
 *   string `'premium'` constructor overrides) are removed.
 * - `entitled()` reports what the resolved license/trial permits;
 *   `is_implemented()` reports what actually exists in this plugin stage;
 *   `is_available()` strictly enforces `entitled() && is_implemented()`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Features;

use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseStatus;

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
		// Stage 9.10: Prompt Studio & Approval Workflow (bulk handoff remains gated by bulk_generation/batch_processing).
		'prompt_studio'             => array( 'min' => self::EDITION_FREE, 'stage' => 9, 'implemented' => true ),
	);

	/** @var EntitlementResolver */
	private $resolver;

	/** @var array<string,mixed> */
	private $resolved;

	public function __construct( ?EntitlementResolver $resolver = null ) {
		if ( $resolver !== null && $resolver->is_test_fixture() && ! EntitlementResolver::can_create_test_fixture() ) {
			$resolver = EntitlementResolver::from_repository();
		}
		$this->resolver = $resolver ?? EntitlementResolver::from_repository();
		$this->resolved = $this->resolver->resolve();
	}

	public function edition(): string {
		return ( $this->resolved['edition'] ?? self::EDITION_FREE ) === self::EDITION_PREMIUM
			? self::EDITION_PREMIUM
			: self::EDITION_FREE;
	}

	public function is_premium(): bool {
		return ! empty( $this->resolved['is_premium'] );
	}

	public function license_status(): string {
		return isset( $this->resolved['status'] ) && is_string( $this->resolved['status'] )
			? $this->resolved['status']
			: LicenseStatus::FREE;
	}

	public function license_type(): string {
		return isset( $this->resolved['license_type'] ) && is_string( $this->resolved['license_type'] )
			? $this->resolved['license_type']
			: LicenseStatus::TYPE_FREE;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function entitlement_summary(): array {
		return $this->resolved;
	}

	/**
	 * Whether the resolved license entitlement grants access to a feature.
	 * Unknown features are never entitled.
	 */
	public function entitled( string $feature ): bool {
		if ( ! isset( self::FEATURES[ $feature ] ) ) {
			return false;
		}
		if ( self::FEATURES[ $feature ]['min'] === self::EDITION_FREE ) {
			return true;
		}
		return ! empty( $this->resolved['entitled_features'][ $feature ] );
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
