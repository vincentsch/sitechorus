<?php
/**
 * The site title and tagline per language (parity item 8), as the theme
 * prints them in the header (`bloginfo()`); The SEO Framework's titles are
 * compared in seo-head.php.
 *
 * @package SiteChorus\Tools
 */

return array(
	'site-texts' => array(
		'items'  => array( '8' ),
		'reuse'  => 'http',
		'fields' => array( 'site_title', 'site_description' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();
			$english  = $comparison->page( 'after', '/' )['site_title'] ?? '';
			$german   = $comparison->page( 'after', SiteChorusParityComparison::GERMAN )['site_title'] ?? '';

			if ( '' === $german || $german === $english ) {
				$problems[] = 'after the move: the German home shows the site title "' . $german . '", the English one "' . $english . '"';
			}

			return array(
				'evidence' => 'site title "' . $english . '" and "' . $german . '"',
				'problems' => $problems,
			);
		},
	),
);
