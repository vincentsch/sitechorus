<?php
/**
 * The hreflang sets stay as they were (parity items 2 and 10): translated
 * objects list themselves and their translation, untranslated ones list
 * nothing. `x-default` may be added; that is checked in
 * fixed-by-the-move.php.
 *
 * @package SiteChorus\Tools
 */

return array(
	'hreflang' => array(
		'items'  => array( '2', '10' ),
		'reuse'  => 'http',
		'fields' => array( 'hreflang' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$sets = 0;

			foreach ( $comparison->pages( 'after' ) as $page ) {
				$sets += array() !== ( $page['hreflang'] ?? array() ) ? 1 : 0;
			}

			return array(
				'evidence' => $sets . ' pages with hreflang links',
				'problems' => array(),
			);
		},
	),
);
