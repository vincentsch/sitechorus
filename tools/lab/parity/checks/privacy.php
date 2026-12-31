<?php
/**
 * No cookie for anonymous visitors and no browser-language redirect
 * (parity item 13): no response sets a cookie after the move (Polylang's
 * `pll_language` cookie is gone), and `/` asked with
 * `Accept-Language: de` answers as before, without a redirect.
 *
 * @package SiteChorus\Tools
 */

return array(
	'privacy' => array(
		'items'  => array( '13' ),
		'reuse'  => 'http',
		'fields' => array( 'cookies', '@probe' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();

			foreach ( $comparison->pages( 'after' ) as $path => $page ) {
				if ( array() !== ( $page['cookies'] ?? array() ) ) {
					$problems[] = 'after the move: ' . $path . ' sets ' . implode( ', ', $page['cookies'] );
				}
			}

			$probe = $comparison->after['probes']['accept_language_de'] ?? array();

			if ( 200 !== ( $probe['status'] ?? 0 ) || '' !== ( $probe['location'] ?? '' ) || array() !== ( $probe['cookies'] ?? array() ) ) {
				$problems[] = 'after the move: / with Accept-Language: de answers ' . json_encode( $probe );
			}

			return array(
				'evidence' => count( $comparison->pages( 'after' ) ) . ' responses without cookies; / with Accept-Language: de answers ' . ( $probe['status'] ?? '?' ) . ' without a redirect',
				'problems' => $problems,
			);
		},
	),
);
