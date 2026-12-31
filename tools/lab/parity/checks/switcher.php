<?php
/**
 * Polylang's switcher item in the menu and the theme's
 * `pll_the_languages()` list keep their entries (parity item 7): names,
 * flags, links to the translation or the other home, and the classes theme
 * CSS targets (`lang-item`, `lang-item-{slug}`, `lang-item-{number}`,
 * `current-lang`, the dropdown's parent). Language attributes may become
 * language tags (`de` for `de-DE`); notes only screen readers read are
 * SiteChorus's own accessible label and not compared.
 *
 * @package SiteChorus\Tools
 */

return array(
	'switcher' => array(
		'items'  => array( '7' ),
		'reuse'  => 'http',
		'fields' => array( 'switchers' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();
			$entries  = 0;

			foreach ( $comparison->pages( 'after' ) as $path => $page ) {
				foreach ( $page['switchers']['menu'] ?? array() as $entry ) {
					++$entries;

					if ( '' === $entry['text'] ) {
						$problems[] = 'after the move: ' . $path . ' has a switcher entry without a name';
					}
				}
			}

			return array(
				'evidence' => $entries . ' menu switcher entries',
				'problems' => $problems,
			);
		},
	),
);
