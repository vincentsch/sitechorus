<?php
/**
 * Medians and ranges for the comparison benchmark's command line scripts.
 *
 * @package SiteChorus\Tools
 */

/**
 * Medians and ranges.
 */
final class SiteChorusBenchStats {

	/**
	 * Median, lowest and highest of a list of numbers.
	 *
	 * @param list<float|int> $values Values.
	 * @return array{median:float,min:float,max:float,n:int}
	 */
	public static function summary( array $values ): array {
		sort( $values );
		$count  = count( $values );
		$middle = intdiv( $count, 2 );

		if ( 0 === $count ) {
			return array(
				'median' => 0.0,
				'min'    => 0.0,
				'max'    => 0.0,
				'n'      => 0,
			);
		}

		return array(
			'median' => (float) ( 0 === $count % 2 ? ( $values[ $middle - 1 ] + $values[ $middle ] ) / 2 : $values[ $middle ] ),
			'min'    => (float) $values[0],
			'max'    => (float) $values[ $count - 1 ],
			'n'      => $count,
		);
	}
}
