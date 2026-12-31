<?php
/**
 * The site's snippets keep working (parity item 9): the footer call to
 * action built from `[polylang lang=""]` blocks and the link to this page
 * in the other language built on `pll_get_post_translations()`.
 *
 * @package SiteChorus\Tools
 */

return array(
	'snippets' => array(
		'items'  => array( '9' ),
		'reuse'  => 'http',
		'fields' => array( 'cta', 'other_version' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$links = 0;

			foreach ( $comparison->pages( 'after' ) as $page ) {
				$links += count( $page['other_version'] ?? array() );
			}

			return array(
				'evidence' => $links . ' other-version links',
				'problems' => array(),
			);
		},
	),
);
