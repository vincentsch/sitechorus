<?php
/**
 * Switcher checks of the crawl: every page shows the language switcher
 * with its current language marked; every switcher link answers 200 in
 * its language, matches the page's hreflang link for that language when
 * there is one, and never leads to the hidden language or to a draft; the
 * fixture pages link where the manifest says; and no page loads the
 * suggestion bar while it is off.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

/**
 * The switcher entries of a page: each `lang-item` list item's language,
 * whether it is the current one, and its link's path and `hreflang`.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $body  Page markup.
 * @return list<array{edition:string,current:bool,path:string|null,hreflang:string,lang:string}>
 */
function sitechorus_lab_switcher_entries( SiteChorusLabCrawl $crawl, string $body ): array {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $body );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	$xpath   = new DOMXPath( $document );
	$entries = array();

	foreach ( $xpath->query( "//li[contains(concat(' ', normalize-space(@class), ' '), ' lang-item ')]" ) as $item ) {
		if ( ! $item instanceof DOMElement || 1 !== preg_match( '/\blang-item-([a-z0-9-]+)\b/', $item->getAttribute( 'class' ), $match ) ) {
			continue;
		}

		$found = $xpath->query( './a | ./span', $item );
		$link  = false === $found ? null : $found->item( 0 );

		if ( ! $link instanceof DOMElement ) {
			continue;
		}

		$href      = $link->getAttribute( 'href' );
		$entries[] = array(
			'edition'  => $match[1],
			'current'  => str_contains( ' ' . $item->getAttribute( 'class' ) . ' ', ' current-lang ' ),
			'path'     => '' === $href ? null : $crawl->path_of( $href ),
			'hreflang' => $link->getAttribute( 'hreflang' ),
			'lang'     => $link->getAttribute( 'lang' ),
		);
	}//end foreach

	return $entries;
}

/**
 * The page's hreflang links, language => path.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $body  Page markup.
 * @return array<string,string>
 */
function sitechorus_lab_switcher_hreflang( SiteChorusLabCrawl $crawl, string $body ): array {
	preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $body, $found, PREG_SET_ORDER );

	$links = array();

	foreach ( $found as $match ) {
		$path = $crawl->path_of( html_entity_decode( $match[2], ENT_QUOTES ) );

		if ( null !== $path && 'x-default' !== $match[1] ) {
			$links[ $match[1] ] = $path;
		}
	}

	return $links;
}

/**
 * The language of a page's `<html>` element.
 *
 * @param string $body Page markup.
 * @return string
 */
function sitechorus_lab_switcher_page_language( string $body ): string {
	return 1 === preg_match( '#<html\b[^>]*\blang="([^"]+)"#', $body, $match ) ? strtolower( $match[1] ) : '';
}

/**
 * Crawled HTML pages that answered 200, by path.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array<string,string> Path => body.
 */
function sitechorus_lab_switcher_pages( SiteChorusLabCrawl $crawl ): array {
	$pages = array();

	foreach ( $crawl->responses() as $path => $response ) {
		if ( 200 === $response['status'] && str_contains( $response['type'], 'text/html' ) ) {
			$pages[ $path ] = $response['body'];
		}
	}

	return $pages;
}

return array(
	'switcher on every page'                  => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( sitechorus_lab_switcher_pages( $crawl ) as $path => $body ) {
			$entries  = sitechorus_lab_switcher_entries( $crawl, $body );
			$language = sitechorus_lab_switcher_page_language( $body );
			$current  = array_filter( $entries, static fn ( array $entry ): bool => $entry['current'] );

			if ( array() === $entries ) {
				$problems[] = "{$path} shows no language switcher.";
				continue;
			}

			if ( array() === $current ) {
				$problems[] = "{$path} marks no current language in its switcher.";
			}

			foreach ( $current as $entry ) {
				if ( '' !== $language && ! str_starts_with( $language, $entry['edition'] ) ) {
					$problems[] = "{$path} is in {$language} but its switcher marks {$entry['edition']} as current.";
				}
			}

			foreach ( $entries as $entry ) {
				if ( 'fr' === $entry['edition'] ) {
					$problems[] = "{$path} shows the hidden language in its switcher.";
				}
			}
		}//end foreach

		return array_values( array_unique( $problems ) );
	},

	'switcher links answer in their language' => static function ( SiteChorusLabCrawl $crawl ): array {
		$drafts   = array_map( 'strval', (array) ( $crawl->manifest()['menus']['drafts'] ?? array() ) );
		$problems = array();
		$checked  = 0;

		foreach ( sitechorus_lab_switcher_pages( $crawl ) as $path => $body ) {
			$hreflang = sitechorus_lab_switcher_hreflang( $crawl, $body );

			foreach ( sitechorus_lab_switcher_entries( $crawl, $body ) as $entry ) {
				if ( null === $entry['path'] || '' === $entry['hreflang'] ) {
					continue;
				}

				++$checked;
				$target = $entry['path'];

				if ( str_starts_with( $target, '/fr/' ) || in_array( $target, $drafts, true ) ) {
					$problems[] = "{$path} links to {$target} in its switcher, which visitors cannot see.";
					continue;
				}

				if ( isset( $hreflang[ $entry['hreflang'] ] ) && $hreflang[ $entry['hreflang'] ] !== $target ) {
					$problems[] = "{$path} links to {$target} for {$entry['hreflang']} in its switcher, but to {$hreflang[ $entry['hreflang'] ]} in its hreflang links.";
				}

				$response = $crawl->fetch( $target );

				if ( 200 !== $response['status'] ) {
					$problems[] = "{$path} links to {$target} in its switcher, which answers {$response['status']}.";
				} elseif ( ! str_starts_with( sitechorus_lab_switcher_page_language( $response['body'] ), strtolower( $entry['hreflang'] ) ) ) {
					$problems[] = "{$path} links to {$target} for {$entry['hreflang']} in its switcher, but that page is in " . sitechorus_lab_switcher_page_language( $response['body'] ) . '.';
				}
			}//end foreach
		}//end foreach

		if ( 0 === $checked ) {
			$problems[] = 'No switcher links were found on any page.';
		}

		return array_values( array_unique( $problems ) );
	},

	'switcher targets of the fixtures'        => static function ( SiteChorusLabCrawl $crawl ): array {
		$expected = (array) ( $crawl->manifest()['switcher'] ?? array() );
		$problems = array();

		foreach ( (array) ( $expected['pages'] ?? array() ) as $path => $links ) {
			$response = $crawl->fetch( (string) $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			$found     = array();
			$languages = array();

			foreach ( sitechorus_lab_switcher_entries( $crawl, $response['body'] ) as $entry ) {
				$languages[ $entry['edition'] ] = true;

				if ( null !== $entry['path'] && '' !== $entry['hreflang'] ) {
					$found[ $entry['edition'] ] = $entry['path'];
				}
			}

			foreach ( (array) $links as $edition => $target ) {
				if ( ( $found[ $edition ] ?? null ) !== $target ) {
					$problems[] = "The switcher of {$path} links to " . ( $found[ $edition ] ?? 'nothing' ) . " for {$edition}, not to {$target}.";
				}
			}

			foreach ( (array) ( $expected['languages'] ?? array() ) as $edition ) {
				if ( ! isset( $languages[ $edition ] ) ) {
					$problems[] = "The switcher of {$path} leaves out {$edition}.";
				}
			}
		}//end foreach

		return $problems;
	},

	'suggestion bar loads only when on'       => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( sitechorus_lab_switcher_pages( $crawl ) as $path => $body ) {
			if ( str_contains( $body, 'assets/build/suggestion.js' ) || str_contains( $body, 'sitechorus-suggest-data' ) ) {
				$problems[] = "{$path} loads the suggestion bar, which is off.";
			}

			if ( ! str_contains( $body, 'assets/build/switcher.css' ) ) {
				$problems[] = "{$path} shows a switcher without its stylesheet.";
			}
		}

		return $problems;
	},
);
