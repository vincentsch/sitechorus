<?php
/**
 * Every address answers as before: the same status, the same redirect
 * target, the same page behind it (parity items 1 and 3: English at the
 * root, German at /de/, the German front page and posts page, the bases
 * `c` and `t`, the same slug under different parents, feeds, the 301 for a
 * wrong prefix). With the lab's manifest, its fixture addresses must answer
 * as the manifest says.
 *
 * @package SiteChorus\Tools
 */

return array(
	'addresses' => array(
		'items'  => array( '1', '3' ),
		'reuse'  => 'http',
		'fields' => array( '@address', 'status', 'location', 'kind', 'post_id', 'types' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$expected = $comparison->manifest['expected_addresses'] ?? array();
			$problems = array();

			foreach ( is_array( $expected ) ? $expected : array() as $path => $answer ) {
				foreach ( array( 'before', 'after' ) as $which ) {
					$page = $comparison->page( $which, (string) $path );
					$got  = null === $page ? 'not reached' : $page['status'] . ( '' !== $page['location'] ? ' ' . $page['location'] : '' );

					if ( $got !== $answer ) {
						$problems[] = sprintf( '%s %s answers %s, expected %s', $which, $path, $got, $answer );
					}
				}
			}

			return array(
				'evidence' => is_array( $expected ) && array() !== $expected ? count( $expected ) . ' fixture addresses as expected' : '',
				'problems' => $problems,
			);
		},
	),
);
