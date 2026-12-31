<?php
/**
 * What the move corrects is there ("Fixed by the move"): `x-default` in
 * every hreflang set that has one, `og:locale:alternate` on pages with a
 * translation, and the German home's own title and description. German
 * listings keep listing only German posts (the import's default content
 * policy `hide`, "Leave it out"); query-filtering.php compares them.
 *
 * @package SiteChorus\Tools
 */

return array(
	'fixed-by-the-move' => array(
		'items'  => array( 'fixed' ),
		'reuse'  => 'http',
		'fields' => array(),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();
			$found    = array(
				'x-default'           => 0,
				'og:locale:alternate' => 0,
			);

			foreach ( $comparison->pages( 'after' ) as $path => $page ) {
				$path = (string) $path;

				if ( array() !== ( $page['hreflang'] ?? array() ) ) {
					if ( isset( $page['hreflang']['x-default'] ) ) {
						++$found['x-default'];
					} else {
						$problems[] = 'after the move: ' . $path . ' has hreflang links without x-default';
					}

					if ( array() !== ( $page['og_locale_alternate'] ?? array() ) ) {
						++$found['og:locale:alternate'];
					} else {
						$problems[] = 'after the move: ' . $path . ' has a translation but no og:locale:alternate';
					}
				}
			}//end foreach

			$english = $comparison->page( 'after', '/' );
			$german  = $comparison->page( 'after', SiteChorusParityComparison::GERMAN );

			if ( null === $german || null === $english || $german['title'] === $english['title'] || $german['description'] === $english['description'] ) {
				$problems[] = 'after the move: the German home has the English title or description';
			}

			return array(
				'evidence' => sprintf( 'x-default on %d pages, og:locale:alternate on %d, German home title "%s"', $found['x-default'], $found['og:locale:alternate'], $german['title'] ?? '' ),
				'problems' => $problems,
			);
		},
	),
);
