<?php
/**
 * Market page checks of the crawl, on the market labs (the manifest's
 * `market` section; other labs skip them). What holds for a market page
 * holds for the archives German (Austria) shows of German terms and for
 * the price comparison pages both languages have:
 *
 * - every market page answers 200 at its address under `/at/` with
 *   `<html lang="de-AT">`, a self canonical, `og:url` at itself (required
 *   with an SEO plugin) and the hreflang links `de` (the German page's own
 *   address), `de-AT` (itself) and `x-default` (the German page's own
 *   address), and the German page lists the same set; later pages of a
 *   split page answer 200 in German (Austria) with a self canonical;
 * - every ordinary post, the categories that hold only those and the
 *   left-out German imprint under `/at/` are a 301 to their own address;
 * - German (Austria)'s sitemaps list every market page and its own page
 *   exactly once at their addresses under `/at/` (market pages with the
 *   alternates of their hreflang set, none under The SEO Framework), and
 *   nothing that stays at the root, nothing outside `/at/` and nothing that
 *   does not answer 200 or is `noindex`; German's sitemaps list each
 *   market page's German page once at its own address, with the market page
 *   among its alternates, no address under `/at/`, and never a page of
 *   German (Austria)'s own as an alternate. Under The SEO Framework, whose
 *   own sitemap has no terms, no sitemap lists one, and the price
 *   comparison pages stand in WordPress's sitemaps, with alternates and
 *   nothing beside them;
 * - menus under `/at/` link the market pages at `/at/` and the ordinary
 *   posts and categories at their own addresses, never a market page's
 *   root address or another address under `/at/`; German pages' menus
 *   never link into `/at/`;
 * - the hidden German (Switzerland) answers 404 and appears in no page's
 *   hreflang links or switcher (links to it are found by the address
 *   checks through the manifest's `hidden`).
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * The manifest's market section, empty on other labs.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array<string,mixed>
 */
$sitechorus_market_of = static fn ( SiteChorusLabCrawl $crawl ): array => (array) ( $crawl->manifest()['market'] ?? array() );

/**
 * Pairs of the manifest, address under `/at/` => the German page's own.
 *
 * @param array<string,mixed> $market Manifest's market section.
 * @param string              ...$of  `pages`, `terms` (archives), `routes` (price comparison pages).
 * @return array<string,string>
 */
$sitechorus_market_pairs = static fn ( array $market, string ...$of ): array => array_map( 'strval', array_merge( ...array_map( static fn ( string $key ): array => (array) ( $market[ $key ] ?? array() ), $of ) ) );

/**
 * What a page's head says: `<html lang>`, hreflang links (language =>
 * path, sorted), `x-default`, canonical addresses, `og:url` and `noindex`.
 *
 * @param string             $body  Page markup.
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array{lang:string,hreflang:array<string,string>,x_default:?string,canonical:list<string>,og_url:list<string>,noindex:bool}
 */
$sitechorus_market_head = static function ( string $body, SiteChorusLabCrawl $crawl ): array {
	$links = array();
	$x     = null;

	preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $body, $found, PREG_SET_ORDER );

	foreach ( $found as $match ) {
		$path = (string) $crawl->path_of( $match[2] );

		if ( 'x-default' === $match[1] ) {
			$x = $path;
		} else {
			$links[ $match[1] ] = $path;
		}
	}

	ksort( $links );
	preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $body, $canonicals );
	preg_match_all( "#<meta\s+property=[\"']og:url[\"']\s+content=[\"']([^\"']*)[\"']#", $body, $og_urls );

	return array(
		'lang'      => 1 === preg_match( '#<html\b[^>]*\blang="([^"]+)"#', $body, $lang ) ? $lang[1] : '',
		'hreflang'  => $links,
		'x_default' => $x,
		'canonical' => array_map( static fn ( string $url ): string => (string) $crawl->path_of( $url ), $canonicals[1] ),
		'og_url'    => array_map( static fn ( string $url ): string => (string) $crawl->path_of( $url ), $og_urls[1] ),
		'noindex'   => 1 === preg_match( "#<meta name=[\"']robots[\"'] content=[\"'][^\"']*noindex#", $body ),
	);
};

/**
 * The hreflang set a market page and its German page list: the German
 * page's own address in the main language, the market address in the
 * market language, sorted like the head's.
 *
 * @param array<string,mixed> $market Manifest's market section.
 * @param string              $at     Market address.
 * @param string              $root   The German page's own address.
 * @return array<string,string>
 */
$sitechorus_market_set = static function ( array $market, string $at, string $root ): array {
	$set = array(
		(string) $market['hreflang']['main']   => $root,
		(string) $market['hreflang']['market'] => $at,
	);

	ksort( $set );

	return $set;
};

/**
 * Every entry of a language's sitemaps, duplicates kept: path, alternates
 * (hreflang => path, `x-default` included, sorted) and the sitemap that
 * lists it; or the problem when a sitemap does not answer.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $index Path of the sitemap index (or of the only sitemap).
 * @return list<array{path:string,alternates:array<string,string>,sitemap:string}>|string
 */
$sitechorus_market_sitemap = static function ( SiteChorusLabCrawl $crawl, string $index ) {
	$response = $crawl->fetch( $index );

	if ( 200 !== $response['status'] ) {
		return "The sitemap index {$index} answers {$response['status']}.";
	}

	// A sitemap that is a list of addresses itself (The SEO Framework's) is its only child.
	if ( str_contains( $response['body'], '<urlset' ) ) {
		$children = array( $index );
	} else {
		preg_match_all( '#<sitemap>\s*<loc>\s*([^<]+?)\s*</loc>#', $response['body'], $found );
		$children = array_map( static fn ( string $url ): string => (string) $crawl->path_of( html_entity_decode( $url ) ), $found[1] );
	}

	$entries = array();

	foreach ( $children as $child ) {
		$sitemap = $crawl->fetch( $child );

		if ( 200 !== $sitemap['status'] ) {
			return "The sitemap {$child} answers {$sitemap['status']}.";
		}

		preg_match_all( '#<url>(.*?)</url>#s', $sitemap['body'], $urls );

		foreach ( $urls[1] as $url ) {
			preg_match( '#<loc>\s*([^<]+?)\s*</loc>#', $url, $loc );
			preg_match_all( '#<xhtml:link rel="alternate" hreflang="([^"]+)" href="([^"]+)"\s*/>#', $url, $alternates, PREG_SET_ORDER );

			$links = array();

			foreach ( $alternates as $alternate ) {
				$links[ $alternate[1] ] = (string) $crawl->path_of( html_entity_decode( $alternate[2] ) );
			}

			ksort( $links );

			$entries[] = array(
				'path'       => (string) $crawl->path_of( html_entity_decode( $loc[1] ?? '' ) ),
				'alternates' => $links,
				'sitemap'    => $child,
			);
		}
	}//end foreach

	return $entries;
};

/**
 * Same-site paths of the menu and navigation links of a page, without the
 * language switcher's entries.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $body  Page markup.
 * @return list<string>
 */
$sitechorus_market_menu_links = static function ( SiteChorusLabCrawl $crawl, string $body ): array {
	preg_match_all( '#<li\b[^>]*class="([^"]*\b(?:menu-item|wp-block-navigation-item)\b[^"]*)"[^>]*>\s*<a\b[^>]*href="([^"]+)"#', $body, $matches, PREG_SET_ORDER );

	$paths = array();

	foreach ( $matches as list( , $classes, $href ) ) {
		$path = str_contains( ' ' . $classes . ' ', ' lang-item ' ) ? null : $crawl->path_of( html_entity_decode( $href, ENT_QUOTES ) );

		if ( null !== $path ) {
			$paths[] = $path;
		}
	}

	return array_values( array_unique( $paths ) );
};

/**
 * Crawled HTML pages that answered 200, by path.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array<string,string> Path => body.
 */
$sitechorus_market_pages = static function ( SiteChorusLabCrawl $crawl ): array {
	$pages = array();

	foreach ( $crawl->responses() as $path => $response ) {
		if ( 200 === $response['status'] && str_contains( $response['type'], 'text/html' ) ) {
			$pages[ (string) $path ] = $response['body'];
		}
	}

	return $pages;
};

return array(
	'market pages answer under /at/'      => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_of, $sitechorus_market_pairs, $sitechorus_market_head, $sitechorus_market_set ): array {
		$market = $sitechorus_market_of( $crawl );

		if ( array() === $market ) {
			return array();
		}

		$plugin   = isset( $crawl->manifest()['seo']['plugin'] );
		$language = (string) $market['language'];
		$problems = array();

		foreach ( $sitechorus_market_pairs( $market, 'pages', 'terms', 'routes' ) as $at => $root ) {
			$response = $crawl->fetch( $at );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$at} answers {$response['status']}" . ( '' !== $response['location'] ? " to {$response['location']}" : '' ) . ' instead of 200.';
				continue;
			}

			$head     = $sitechorus_market_head( $response['body'], $crawl );
			$expected = $sitechorus_market_set( $market, $at, $root );

			if ( $language !== $head['lang'] ) {
				$problems[] = "{$at} has <html lang=\"{$head['lang']}\"> instead of {$language}.";
			}

			if ( array( $at ) !== $head['canonical'] ) {
				$problems[] = "{$at} has the canonical addresses " . json_encode( $head['canonical'] ) . ' instead of itself.';
			}

			// WordPress alone prints no og:url; an SEO plugin must print the market address.
			if ( array( $at ) !== $head['og_url'] && ( $plugin || array() !== $head['og_url'] ) ) {
				$problems[] = "{$at} has og:url " . json_encode( $head['og_url'] ) . ' instead of itself.';
			}

			if ( $head['noindex'] ) {
				$problems[] = "{$at} is noindex.";
			}

			if ( $expected !== $head['hreflang'] || $root !== $head['x_default'] ) {
				$problems[] = "{$at} lists the hreflang links " . json_encode( $head['hreflang'] ) . ' with x-default ' . json_encode( $head['x_default'] ) . ' instead of ' . json_encode( $expected ) . " with x-default {$root}.";
			}

			$original = $crawl->fetch( $root );

			if ( 200 !== $original['status'] ) {
				$problems[] = "{$root}, the own address of the market page {$at}, answers {$original['status']}.";
				continue;
			}

			$other = $sitechorus_market_head( $original['body'], $crawl );

			if ( $expected !== $other['hreflang'] || $root !== $other['x_default'] ) {
				$problems[] = "{$root} lists the hreflang links " . json_encode( $other['hreflang'] ) . ' with x-default ' . json_encode( $other['x_default'] ) . ', not the set of its market page ' . json_encode( $expected ) . " with x-default {$root}.";
			}
		}//end foreach

		// Later pages of a page split with a page break.
		foreach ( (array) ( $market['paginated'] ?? array() ) as $at => $root ) {
			$at       = (string) $at;
			$response = $crawl->fetch( $at );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$at} answers {$response['status']} instead of 200.";
				continue;
			}

			$head = $sitechorus_market_head( $response['body'], $crawl );

			if ( $language !== $head['lang'] ) {
				$problems[] = "{$at} has <html lang=\"{$head['lang']}\"> instead of {$language}.";
			}

			if ( array( $at ) !== $head['canonical'] ) {
				$problems[] = "{$at} has the canonical addresses " . json_encode( $head['canonical'] ) . ' instead of itself.';
			}
		}

		return $problems;
	},

	'ordinary posts leave /at/'           => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_of ): array {
		$market   = $sitechorus_market_of( $crawl );
		$empty    = array_map( 'strval', (array) ( $market['empty_archives'] ?? array() ) );
		$problems = array();

		foreach ( (array) ( $market['left_out'] ?? array() ) as $at => $root ) {
			$response = $crawl->fetch( (string) $at );
			$expected = $crawl->site() . $root;
			// An archive that lists nothing the market shows yet redirects for now only.
			$status = in_array( (string) $at, $empty, true ) ? 302 : 301;

			if ( $status !== $response['status'] || $expected !== $response['location'] ) {
				$problems[] = "{$at} answers {$response['status']}" . ( '' !== $response['location'] ? " to {$response['location']}" : '' ) . " instead of a {$status} to {$expected}.";
			} elseif ( 200 !== $crawl->fetch( (string) $root )['status'] ) {
				$problems[] = "{$root}, where {$at} redirects, does not answer 200.";
			}
		}

		return $problems;
	},

	'market sitemaps'                     => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_of, $sitechorus_market_pairs, $sitechorus_market_head, $sitechorus_market_set, $sitechorus_market_sitemap ): array {
		$market = $sitechorus_market_of( $crawl );

		if ( array() === $market ) {
			return array();
		}

		$prefix    = (string) $market['prefix'];
		$sitemaps  = (array) $market['sitemaps'];
		$of_routes = (array) $market['route_sitemaps'];
		$own_terms = array_map( 'strval', (array) ( $market['own_terms'] ?? array() ) );
		$own       = array_merge( array_map( 'strval', (array) ( $market['own'] ?? array() ) ), $own_terms );
		$left_out  = array_map( 'strval', (array) ( $market['left_out'] ?? array() ) );
		$routes    = $sitechorus_market_pairs( $market, 'routes' );
		$terms     = $sitechorus_market_pairs( $market, 'terms' );
		$unlisted  = (bool) ( $market['sitemap_terms'] ?? true ) ? array() : array_merge( array_keys( $terms ), array_values( $terms ), $own_terms );
		$expected  = array(
			'market' => array(),
			'main'   => array(),
		);
		$problems  = array();

		// What each language's sitemaps list once: address => the index that lists it, and the alternates it has there.
		foreach ( array(
			array( $sitechorus_market_pairs( $market, 'pages', 'terms' ), $sitemaps, (bool) ( $market['sitemap_alternates'] ?? true ) ),
			array( $routes, $of_routes, true ),
		) as list( $pairs, $indexes, $alternates ) ) {
			foreach ( $pairs as $at => $root ) {
				$links = $alternates ? $sitechorus_market_set( $market, $at, $root ) + array( 'x-default' => $root ) : array();
				ksort( $links );

				$expected['market'][ $at ] = array( (string) $indexes['market'], $links );
				$expected['main'][ $root ] = array( (string) $indexes['main'], $links );
			}
		}

		foreach ( $own as $path ) {
			$expected['market'][ $path ] = array( (string) $sitemaps['market'], array() );
		}

		foreach ( (array) ( $market['main_routes'] ?? array() ) as $path ) {
			$expected['main'][ (string) $path ] = array( (string) $of_routes['main'], array() );
		}

		foreach ( $expected as $language => $paths ) {
			$listed = array();

			foreach ( array_unique( array( (string) $sitemaps[ $language ], (string) $of_routes[ $language ] ) ) as $index ) {
				$entries = $sitechorus_market_sitemap( $crawl, $index );

				if ( is_string( $entries ) ) {
					$problems[] = $entries;
					continue;
				}

				foreach ( $entries as $entry ) {
					$listed[ $entry['path'] ][] = array( $index, $entry['alternates'] );
				}
			}

			foreach ( array_diff_key( $paths, array_flip( $unlisted ) ) as $path => list( $index, $links ) ) {
				$count = count( $listed[ $path ] ?? array() );

				if ( 1 !== $count ) {
					$problems[] = "The sitemaps of {$index} list {$path} {$count} times instead of once.";
				}

				foreach ( $listed[ $path ] ?? array() as list( $found_in, $found ) ) {
					if ( $found_in !== $index ) {
						$problems[] = "The sitemaps of {$found_in} list {$path}, which belongs to those of {$index}.";
					} elseif ( $links !== $found ) {
						$problems[] = "The sitemaps of {$index} give {$path} the alternates " . json_encode( $found ) . ' instead of ' . json_encode( $links ) . '.';
					}
				}
			}

			foreach ( $listed as $path => $entries ) {
				$path   = (string) $path;
				$index  = $entries[0][0];
				$routed = $index !== (string) $sitemaps[ $language ];

				if ( $routed && ( $paths[ $path ][0] ?? '' ) !== $index ) {
					$problems[] = "The sitemaps of {$index} list {$path}, which is no price comparison page.";
				}

				if ( in_array( $path, $unlisted, true ) ) {
					$problems[] = "The sitemaps of {$index} list {$path}, a term, which the plugin's own sitemap has none of.";
				}

				if ( 'market' === $language && ( isset( $left_out[ $path ] ) || in_array( $path, $left_out, true ) ) ) {
					$problems[] = "The sitemaps of {$index} list {$path}, which stays at its German address.";
					continue;
				}

				if ( str_starts_with( $path, $prefix ) !== ( 'market' === $language ) ) {
					$problems[] = "The sitemaps of {$index} list {$path}, which is " . ( 'market' === $language ? 'not ' : '' ) . "an address under {$prefix}.";
					continue;
				}

				foreach ( array_intersect( array_merge( ...array_column( $entries, 1 ) ), array_diff( $own, array( $path ) ) ) as $alternate ) {
					$problems[] = "The sitemaps of {$index} give {$path} the alternate {$alternate}, which has no other version.";
				}

				if ( 'market' !== $language ) {
					continue;
				}

				$response = $crawl->fetch( $path );

				if ( 200 !== $response['status'] ) {
					$problems[] = "The sitemaps of {$index} list {$path}, which answers {$response['status']}.";
				} elseif ( $sitechorus_market_head( $response['body'], $crawl )['noindex'] ) {
					$problems[] = "The sitemaps of {$index} list {$path}, which is noindex.";
				}
			}//end foreach
		}//end foreach

		return $problems;
	},

	'market menus'                        => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_of, $sitechorus_market_pairs, $sitechorus_market_menu_links, $sitechorus_market_pages ): array {
		$market = $sitechorus_market_of( $crawl );

		if ( array() === $market ) {
			return array();
		}

		$prefix   = (string) $market['prefix'];
		$menus    = (array) ( $market['menus'] ?? array() );
		$shown    = $sitechorus_market_pairs( $market, 'pages', 'terms', 'routes' );
		$roots    = array_values( $shown );
		$allowed  = array_merge( array_keys( $shown ), array_map( 'strval', (array) ( $market['own'] ?? array() ) ), array_map( 'strval', array_keys( (array) ( $market['archives'] ?? array() ) ) ) );
		$problems = array();

		foreach ( (array) ( $menus['pages'] ?? array() ) as $page ) {
			$response = $crawl->fetch( (string) $page );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$page} answers {$response['status']}.";
				continue;
			}

			$links = $sitechorus_market_menu_links( $crawl, $response['body'] );

			foreach ( array_merge( (array) ( $menus['market_links'] ?? array() ), (array) ( $menus['root_links'] ?? array() ) ) as $expected ) {
				if ( ! in_array( (string) $expected, $links, true ) ) {
					$problems[] = "The menus of {$page} do not link to {$expected}.";
				}
			}

			foreach ( (array) ( $menus['absent'] ?? array() ) as $absent ) {
				if ( in_array( (string) $absent, $links, true ) ) {
					$problems[] = "The menus of {$page} link to {$absent}, which German (Austria) leaves out.";
				}
			}
		}//end foreach

		foreach ( $sitechorus_market_pages( $crawl ) as $path => $body ) {
			$in_market = str_starts_with( $path, $prefix );

			foreach ( $sitechorus_market_menu_links( $crawl, $body ) as $link ) {
				if ( $in_market && in_array( $link, $roots, true ) ) {
					$problems[] = "{$path} links to {$link} in a menu, the own address of a market page, instead of its address under {$prefix}.";
				} elseif ( $in_market && str_starts_with( $link, $prefix ) && ! in_array( $link, $allowed, true ) ) {
					$problems[] = "{$path} links to {$link} in a menu, which is neither a market page nor a page of German (Austria).";
				} elseif ( ! $in_market && str_starts_with( $link, $prefix ) ) {
					$problems[] = "{$path} links to {$link} in a menu, an address of German (Austria) on a German page.";
				}
			}
		}

		return array_values( array_unique( $problems ) );
	},

	'hidden market language stays hidden' => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_of, $sitechorus_market_pages ): array {
		$hidden = (array) ( $sitechorus_market_of( $crawl )['hidden'] ?? array() );

		if ( array() === $hidden ) {
			return array();
		}

		$problems = array();

		foreach ( (array) $hidden['paths'] as $path ) {
			$response = $crawl->fetch( (string) $path );

			if ( 404 !== $response['status'] ) {
				$problems[] = "{$path}, in the hidden German (Switzerland), answers {$response['status']} instead of 404.";
			}
		}

		foreach ( $sitechorus_market_pages( $crawl ) as $path => $body ) {
			if ( 1 === preg_match( '#hreflang="' . preg_quote( (string) $hidden['hreflang'], '#' ) . '"#i', $body ) ) {
				$problems[] = "{$path} names the hidden German (Switzerland) in an hreflang attribute.";
			}

			if ( str_contains( $body, 'lang-item-' . $hidden['edition'] ) ) {
				$problems[] = "{$path} shows the hidden German (Switzerland) in its switcher.";
			}
		}

		return $problems;
	},
);
