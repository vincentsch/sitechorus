<?php
/**
 * Code written for Polylang gets the same answers (parity items 2 and 5):
 * the fixture theme prints what `pll_current_language()`,
 * `pll_default_language()`, `pll_languages_list()`,
 * `pll_get_post_translations()`, `pll_get_post_language()`, `pll_get_post()`,
 * `pll_get_term_translations()`, `pll_get_term_language()`, `pll__()`,
 * `pll_home_url()`, `pll_the_languages()` and listings with `'lang' => ''`
 * and `'lang' => 'en'` answered on each page. Lab only: it needs the
 * fixture theme.
 *
 * @package SiteChorus\Tools
 */

return array(
	'polylang-functions' => array(
		'items'  => array( '2', '5' ),
		'reuse'  => 'lab',
		'fields' => array( 'answers' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$pages    = 0;
			$problems = array();

			foreach ( $comparison->pages( 'after' ) as $path => $page ) {
				if ( 'html' === ( $page['kind'] ?? '' ) && 200 === $page['status'] ) {
					++$pages;

					if ( array() === ( $page['answers'] ?? array() ) && array() !== ( $comparison->page( 'before', (string) $path )['answers'] ?? array() ) ) {
						$problems[] = 'after the move: ' . $path . ' has no answers';
					}
				}
			}

			return array(
				'evidence' => 'the theme\'s answers on ' . $pages . ' pages',
				'problems' => $problems,
			);
		},
	),
);
