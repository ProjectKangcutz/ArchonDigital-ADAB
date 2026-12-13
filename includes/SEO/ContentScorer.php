<?php
/**
 * Normalized Weighted Content Scorer for Stage 7.
 *
 * Weights (total 100):
 * - On-Page SEO:          35
 * - Content Structure:    20
 * - Readability:          20
 * - Content Completeness: 15
 * - Internal Linking:     10
 *
 * Unavailable categories (0 applicable checks) are marked `unavailable` and
 * excluded from the denominator so missing external/optional features never
 * distort scores or turn into fake passes. Critical failures are always
 * surfaced independently of the overall numerical score.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\SEO;

defined( 'ABSPATH' ) || exit;

final class ContentScorer {

	public const CATEGORY_WEIGHTS = array(
		SEOAnalyzer::CAT_ON_PAGE_SEO          => 35.0,
		SEOAnalyzer::CAT_CONTENT_STRUCTURE    => 20.0,
		SEOAnalyzer::CAT_READABILITY          => 20.0,
		SEOAnalyzer::CAT_CONTENT_COMPLETENESS => 15.0,
		SEOAnalyzer::CAT_INTERNAL_LINKING     => 10.0,
	);

	/**
	 * @param SEOCheckResult[] $checks
	 * @return array{
	 *   overall_score:?float,
	 *   classification:string,
	 *   category_scores:array<string,array<string,mixed>>,
	 *   critical_failures:array<int,array<string,mixed>>,
	 *   applicable_weight:float
	 * }
	 */
	public function score( array $checks ): array {
		$buckets = array();
		foreach ( self::CATEGORY_WEIGHTS as $cat => $weight ) {
			$buckets[ $cat ] = array(
				'score'      => 0.0,
				'max_score'  => 0.0,
				'weight'     => $weight,
				'check_count'=> 0,
			);
		}

		$critical_failures = array();

		foreach ( $checks as $check ) {
			if ( ! ( $check instanceof SEOCheckResult ) ) {
				continue;
			}
			if ( $check->is_critical_failure() ) {
				$critical_failures[] = array(
					'check_id'       => $check->check_id,
					'label'          => $check->label,
					'category'       => $check->category,
					'message'        => $check->message,
					'recommendation' => $check->recommendation,
				);
			}
			if ( ! $check->is_applicable() ) {
				continue;
			}
			if ( ! isset( $buckets[ $check->category ] ) ) {
				continue;
			}
			$buckets[ $check->category ]['score']       += $check->score;
			$buckets[ $check->category ]['max_score']   += $check->max_score;
			$buckets[ $check->category ]['check_count'] += 1;
		}

		$category_scores   = array();
		$weighted_sum      = 0.0;
		$applicable_weight = 0.0;

		foreach ( $buckets as $cat => $data ) {
			if ( $data['check_count'] === 0 || $data['max_score'] <= 0.0 ) {
				$category_scores[ $cat ] = array(
					'category'    => $cat,
					'available'   => false,
					'status'      => 'unavailable',
					'score'       => null,
					'max_score'   => 0.0,
					'percentage'  => null,
					'weight'      => $data['weight'],
					'check_count' => 0,
				);
				continue;
			}

			$pct               = round( max( 0.0, min( 100.0, ( $data['score'] / $data['max_score'] ) * 100.0 ) ), 2 );
			$weighted_sum     += ( $pct * $data['weight'] );
			$applicable_weight += $data['weight'];

			$category_scores[ $cat ] = array(
				'category'    => $cat,
				'available'   => true,
				'status'      => 'available',
				'score'       => round( $data['score'], 2 ),
				'max_score'   => round( $data['max_score'], 2 ),
				'percentage'  => $pct,
				'weight'      => $data['weight'],
				'check_count' => $data['check_count'],
			);
		}

		if ( $applicable_weight <= 0.0 ) {
			return array(
				'overall_score'     => null,
				'classification'    => 'Unavailable',
				'category_scores'   => $category_scores,
				'critical_failures' => $critical_failures,
				'applicable_weight' => 0.0,
			);
		}

		$overall = round( max( 0.0, min( 100.0, $weighted_sum / $applicable_weight ) ), 2 );

		return array(
			'overall_score'     => $overall,
			'classification'    => self::classify( $overall ),
			'category_scores'   => $category_scores,
			'critical_failures' => $critical_failures,
			'applicable_weight' => round( $applicable_weight, 2 ),
		);
	}

	public static function classify( ?float $score ): string {
		if ( $score === null ) {
			return 'Unavailable';
		}
		if ( $score >= 90.0 ) {
			return 'Excellent';
		}
		if ( $score >= 75.0 ) {
			return 'Good';
		}
		if ( $score >= 60.0 ) {
			return 'Needs Improvement';
		}
		return 'Poor';
	}
}
