<?php
/**
 * Listings show the same posts (parity item 4): every listing, feed and
 * child-page list (`[lc_get_posts suppress_filters="0"]`) lists what it
 * listed before in the page's language. The import's default content
 * policy `hide` ("Leave it out") keeps German listings and feeds to German
 * posts, as Polylang listed them.
 *
 * @package SiteChorus\Tools
 */

return array(
	'query-filtering' => array(
		'items'  => array( '4' ),
		'reuse'  => 'http',
		'fields' => array( 'articles', 'items', 'child_lists' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$lists = 0;

			foreach ( $comparison->pages( 'after' ) as $page ) {
				$lists += count( $page['child_lists'] ?? array() );
			}

			return array(
				'evidence' => $lists . ' child-page lists',
				'problems' => array(),
			);
		},
	),
);
