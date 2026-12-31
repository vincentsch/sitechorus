<?php
/**
 * Checks of what German (Austria) has instead of a market page, on the
 * market labs (the manifest's `market` section; other labs skip them):
 *
 * - an adapted version shows its own text at the address its market page
 *   had, and its original keeps the German one. It stands among the
 *   manifest's market pages, so `market-pages.php` checks the rest: the
 *   same hreflang links on both, and one entry at its address in German
 *   (Austria)'s sitemaps;
 * - a page written in German (Austria) that has no other version, and the
 *   archive of a term that has none, answer 200 in German (Austria), with
 *   themselves as their canonical address and no hreflang links;
 * - where such a page or term has the same slug as a German one, each shows
 *   its own text at its own address: the German one is no market page there.
 *   `market-pages.php` checks that no sitemap names the two as versions of
 *   each other;
 * - posts that are each other's equivalent are separate pages: no hreflang
 *   link of any page and no alternate in any sitemap names one of them.
 *   That the switcher leads from one to the other is checked with the other
 *   switcher targets, in `switcher.php`.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * The hreflang links of a page, or the alternates of a sitemap's entries:
 * every path they name, `x-default` included.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $body  Markup of a page or a sitemap.
 * @return list<string>
 */
$sitechorus_market_alternates = static function ( SiteChorusLabCrawl $crawl, string $body ): array {
	preg_match_all( '#<(?:xhtml:)?link rel="alternate" hreflang="[^"]+" href="([^"]+)"#', $body, $found );

	return array_values( array_unique( array_map( static fn ( string $url ): string => (string) $crawl->path_of( html_entity_decode( $url ) ), $found[1] ) ) );
};

/**
 * What is wrong with pairs of a page in German (Austria) and a German one:
 * each must show its own texts and none of the other's.
 *
 * @param SiteChorusLabCrawl        $crawl Crawl.
 * @param list<array<string,mixed>> $pairs `path` and `original` (the two addresses), `texts` (what only `path` shows) and `replaced` (what only `original` shows).
 * @return list<string>
 */
$sitechorus_market_texts = static function ( SiteChorusLabCrawl $crawl, array $pairs ): array {
	$problems = array();

	foreach ( $pairs as $pair ) {
		$pages = array(
			(string) $pair['path']     => array( (array) $pair['texts'], (array) $pair['replaced'] ),
			(string) $pair['original'] => array( (array) $pair['replaced'], (array) $pair['texts'] ),
		);

		foreach ( $pages as $path => list( $texts, $absent ) ) {
			$response = $crawl->fetch( $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			foreach ( $texts as $text ) {
				if ( ! str_contains( $response['body'], (string) $text ) ) {
					$problems[] = "{$path} does not show \"{$text}\".";
				}
			}

			foreach ( $absent as $text ) {
				if ( str_contains( $response['body'], (string) $text ) ) {
					$problems[] = "{$path} shows \"{$text}\", the text of the other page.";
				}
			}
		}
	}//end foreach

	return $problems;
};

return array(
	'adapted versions show their text' => static fn ( SiteChorusLabCrawl $crawl ): array => $sitechorus_market_texts( $crawl, (array) ( $crawl->manifest()['market']['adapted'] ?? array() ) ),

	'pages with the same slug'         => static fn ( SiteChorusLabCrawl $crawl ): array => $sitechorus_market_texts( $crawl, (array) ( $crawl->manifest()['market']['same_slug'] ?? array() ) ),

	'pages kept in one language'       => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_alternates ): array {
		$market   = (array) ( $crawl->manifest()['market'] ?? array() );
		$problems = array();

		foreach ( array_merge( (array) ( $market['own'] ?? array() ), (array) ( $market['own_terms'] ?? array() ) ) as $path ) {
			$path     = (string) $path;
			$response = $crawl->fetch( $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			$language = 1 === preg_match( '#<html\b[^>]*\blang="([^"]+)"#', $response['body'], $match ) ? $match[1] : '';

			if ( $market['language'] !== $language ) {
				$problems[] = "{$path} has <html lang=\"{$language}\"> instead of {$market['language']}.";
			}

			preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $response['body'], $canonicals );
			$canonical = array_map( static fn ( string $url ): string => (string) $crawl->path_of( $url ), $canonicals[1] );

			if ( array( $path ) !== $canonical ) {
				$problems[] = "{$path} has the canonical addresses " . json_encode( $canonical ) . ' instead of itself.';
			}

			$alternates = $sitechorus_market_alternates( $crawl, $response['body'] );

			if ( array() !== $alternates ) {
				$problems[] = "{$path}, which has no other version, lists the hreflang links " . json_encode( $alternates ) . '.';
			}
		}//end foreach

		return $problems;
	},

	'equivalents stay out of hreflang' => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_alternates ): array {
		$equivalents = array_map( 'strval', array_merge( ...array_map( 'array_values', array_values( (array) ( $crawl->manifest()['market']['equivalents'] ?? array() ) ) ) ) );
		$problems    = array();

		if ( array() === $equivalents ) {
			return array();
		}

		foreach ( $equivalents as $path ) {
			$status = $crawl->fetch( $path )['status'];

			if ( 200 !== $status ) {
				$problems[] = "{$path} answers {$status}.";
			}
		}

		// Pages and sitemaps alike: the crawl fetched every sitemap it found from the start addresses.
		foreach ( $crawl->responses() as $page => $response ) {
			foreach ( array_intersect( $sitechorus_market_alternates( $crawl, $response['body'] ), $equivalents ) as $path ) {
				$problems[] = "{$page} names {$path}, whose equivalent is another page and no version of it, as a version in another language.";
			}
		}

		return $problems;
	},
);
