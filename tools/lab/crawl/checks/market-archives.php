<?php
/**
 * Checks of the archives and the price comparison pages of the market labs
 * (the manifest's `market` section; other labs skip them):
 *
 * - the archive of each kind of mills lists exactly its products: a German
 *   one at their own addresses, an Austrian one, whether it is Austria's own
 *   version of the term or a market page, the same products at those of
 *   their market pages. Of the two terms that share a slug, each lists its
 *   own product only;
 * - the price comparison pages (`/preisvergleich/<slug>/`), which the demo
 *   module serves from a rewrite rule of its own, name their mill, and a
 *   market whose shops do not sell a mill answers 404, as does one the
 *   catalog has not and every one in the hidden German (Switzerland).
 *
 * That both answer at their addresses with the right head, in the right
 * sitemaps and menus, is checked in `market-pages.php`, where the switcher
 * leads in `switcher.php`, the offers in `market-offers.php`, and what the
 * API reports in `search-engines.php`.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

return array(
	'archives list their products' => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['market']['term_lists'] ?? array() ) as $archive => $expected ) {
			$response = $crawl->fetch( (string) $archive );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$archive} answers {$response['status']}.";
				continue;
			}

			// Both themes link the title of each entry of a list.
			preg_match_all( '#<h[1-6]\b[^>]*class="[^"]*\b(?:wp-block-post-title|entry-title)\b[^"]*"[^>]*>\s*<a\b[^>]*href="([^"]+)"#', $response['body'], $titles );

			$listed   = array_map( static fn ( string $url ): string => (string) $crawl->path_of( $url ), $titles[1] );
			$expected = array_map( 'strval', (array) $expected );
			sort( $listed );
			sort( $expected );

			if ( $expected !== $listed ) {
				$problems[] = "{$archive} lists " . json_encode( $listed ) . ' instead of ' . json_encode( $expected ) . '.';
			}
		}//end foreach

		return $problems;
	},

	'price comparison pages'       => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['routes'] ?? array() ) as $path ) {
			$response = $crawl->fetch( (string) $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
			} elseif ( ! str_contains( $response['body'], '<h1>Preisvergleich: ' ) ) {
				$problems[] = "{$path} does not name its mill.";
			}
		}

		foreach ( (array) ( $crawl->manifest()['market']['absent_routes'] ?? array() ) as $path ) {
			$status = $crawl->fetch( (string) $path )['status'];

			if ( 404 !== $status ) {
				$problems[] = "{$path}, which no shop of its market sells, answers {$status} instead of 404.";
			}
		}

		return $problems;
	},
);
