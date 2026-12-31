<?php
/**
 * The SEO Framework's sitemaps (parity item 11): `/de/sitemap.xml` lists the
 * same German entries as before and `/sitemap.xml` the same English ones,
 * and `robots.txt` names the same sitemaps.
 *
 * @package SiteChorus\Tools
 */

return array(
	'tsf-sitemaps' => array(
		'items'  => array( '11' ),
		'reuse'  => 'http',
		'fields' => array( 'entries', 'sitemaps' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();
			$counts   = array();

			foreach ( array( '/sitemap.xml', '/de/sitemap.xml' ) as $path ) {
				$page = $comparison->page( 'after', $path );

				if ( null === $page || 200 !== $page['status'] || array() === ( $page['entries'] ?? array() ) ) {
					$problems[] = 'after the move: ' . $path . ' lists nothing';
					continue;
				}

				$counts[] = $path . ' ' . count( $page['entries'] ) . ' entries';

				foreach ( $page['entries'] as $entry ) {
					if ( str_starts_with( (string) $entry, SiteChorusParityComparison::GERMAN ) !== ( '/de/sitemap.xml' === $path ) ) {
						$problems[] = 'after the move: ' . $path . ' lists ' . $entry . ', an address of the other language';
					}
				}
			}

			$robots = $comparison->page( 'after', '/robots.txt' );

			foreach ( array( '/sitemap.xml', '/de/sitemap.xml' ) as $path ) {
				if ( ! in_array( $path, (array) ( $robots['sitemaps'] ?? array() ), true ) ) {
					$problems[] = 'after the move: robots.txt does not name ' . $path;
				}
			}

			return array(
				'evidence' => implode( ', ', $counts ),
				'problems' => $problems,
			);
		},
	),
);
