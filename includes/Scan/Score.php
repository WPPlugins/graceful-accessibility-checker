<?php
/**
 * Accessibility score (automated checks only).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

defined( 'ABSPATH' ) || exit;

/**
 * Score = max(0, 100 - weighted open violations), with diminishing returns per rule.
 */
final class Score {

	/**
	 * Impact weights.
	 *
	 * @return array<string, float>
	 */
	public static function weights(): array {
		$defaults = array(
			'critical' => 10.0,
			'serious'  => 5.0,
			'moderate' => 2.0,
			'minor'    => 1.0,
		);

		/**
		 * Filters the score weights per impact.
		 *
		 * @param array<string, float> $weights Weights.
		 */
		$weights = apply_filters( 'graceac_score_weights', $defaults );
		if ( ! is_array( $weights ) ) {
			return $defaults;
		}
		$out = array();
		foreach ( $defaults as $impact => $default ) {
			$out[ $impact ] = isset( $weights[ $impact ] ) && is_numeric( $weights[ $impact ] ) ? max( 0.0, (float) $weights[ $impact ] ) : $default;
		}
		return $out;
	}

	/**
	 * Compute a score from open violations.
	 *
	 * @param array<int, array{rule_id:string, impact:string}> $violations Open, non-ignored violations.
	 * @return int 0-100.
	 */
	public static function compute( array $violations ): int {
		$weights = self::weights();
		$by_rule = array();
		foreach ( $violations as $v ) {
			$rule = (string) $v['rule_id'];
			$w    = $weights[ (string) $v['impact'] ] ?? $weights['minor'];
			if ( ! isset( $by_rule[ $rule ] ) ) {
				$by_rule[ $rule ] = array(
					'weight' => $w,
					'count'  => 0,
				);
			}
			// Use the highest impact seen for the rule.
			$by_rule[ $rule ]['weight'] = max( $by_rule[ $rule ]['weight'], $w );
			++$by_rule[ $rule ]['count'];
		}
		$penalty = 0.0;
		foreach ( $by_rule as $r ) {
			$rule_penalty = $r['weight'] * ( 1 + 0.25 * ( $r['count'] - 1 ) );
			$penalty     += min( 20.0, $rule_penalty );
		}
		return (int) max( 0, min( 100, (int) round( 100 - $penalty ) ) );
	}
}
