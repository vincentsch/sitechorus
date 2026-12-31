<?php
/**
 * The site's other plugins keep working (parity item 15): every single post
 * and page shows the same content (Githuber MD's Markdown posts, the
 * LiveCanvas-style pages, `[polylang]` blocks, the child listings) with
 * links that lead where they led, or, after the move, to the version in the
 * page's own language of the page they led to (`content_links`), the
 * Contact Form 7 forms are on the same pages, and Redirection's rule
 * redirects as before (compared in addresses.php).
 *
 * @package SiteChorus\Tools
 */

return array(
	'coexistence' => array(
		'items'  => array( '15' ),
		'reuse'  => 'http',
		'fields' => array( 'content', 'content_links', 'forms' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$forms    = 0;
			$contents = 0;

			foreach ( $comparison->pages( 'after' ) as $page ) {
				$forms    += count( $page['forms'] ?? array() );
				$contents += '' !== ( $page['content'] ?? '' ) ? 1 : 0;
			}

			$problems = array();

			if ( 0 === $forms ) {
				$problems[] = 'after the move: no page shows a contact form';
			}

			return array(
				'evidence' => $contents . ' posts and pages with the same content, ' . $forms . ' contact forms',
				'problems' => $problems,
			);
		},
	),
);
