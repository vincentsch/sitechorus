<?php
/**
 * Search engine checks of the crawl: hreflang sets are reciprocal and list
 * only pages that answer 200, x-default follows the setting, indexable
 * pages carry a self canonical and `noindex` pages none, each language's
 * sitemap lists exactly the fixtures' entries with their alternates,
 * robots.txt lists every live language's sitemap, stand-ins, archives
 * without content of their own and the hidden language stay out of search
 * engines, and `wp sitechorus seo alternates` (the code behind
 * `GET /seo/alternates`) agrees with the head of every crawled page and
 * tells the pages a site serves from its own rewrite rules from others.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * What a page's head tells search engines.
 *
 * @param array{status:int,location:string,cookies:list<string>,type:string,body:string} $response Response.
 * @param SiteChorusLabCrawl                                                               $crawl    Crawl.
 * @return array{hreflang:array<string,string>,x_default:?string,canonical:list<string>,noindex:bool}
 */
$sitechorus_head = static function ( array $response, SiteChorusLabCrawl $crawl ): array {
	$body  = $response['body'];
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

	preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $body, $canonicals );
	$noindex = 1 === preg_match( "#<meta name=[\"']robots[\"'] content=[\"'][^\"']*noindex#", $body );

	return array(
		'hreflang'  => $links,
		'x_default' => $x,
		'canonical' => array_map( static fn ( string $url ): string => (string) $crawl->path_of( $url ), $canonicals[1] ),
		'noindex'   => $noindex,
	);
};

/**
 * Paths of the HTML pages that answered 200.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return list<string>
 */
$sitechorus_pages = static function ( SiteChorusLabCrawl $crawl ): array {
	$pages = array();

	foreach ( $crawl->responses() as $path => $response ) {
		if ( 200 === $response['status'] && str_contains( $response['type'], 'html' ) ) {
			$pages[] = (string) $path;
		}
	}

	return $pages;
};

/**
 * The entries of a language's sitemaps: address path => alternates (language => path).
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $index Path of the sitemap index.
 * @return array<string,array<string,string>>|string Entries, or the problem.
 */
$sitechorus_sitemap = static function ( SiteChorusLabCrawl $crawl, string $index ) {
	$response = $crawl->fetch( $index );

	if ( 200 !== $response['status'] ) {
		return "The sitemap index {$index} answers {$response['status']}.";
	}

	preg_match_all( '#<sitemap>\s*<loc>\s*([^<]+?)\s*</loc>#', $response['body'], $children );
	$entries = array();

	// A sitemap that is a list of addresses itself (The SEO Framework's) is its only child.
	$children = str_contains( $response['body'], '<urlset' ) ? array( 1 => array( $crawl->site() . $index ) ) : $children;

	foreach ( $children[1] as $child ) {
		$path  = (string) $crawl->path_of( html_entity_decode( $child ) );
		$child = $crawl->fetch( $path );

		if ( 200 !== $child['status'] ) {
			return "The sitemap {$path} answers {$child['status']}.";
		}

		preg_match_all( '#<url>(.*?)</url>#s', $child['body'], $urls );

		foreach ( $urls[1] as $url ) {
			preg_match( '#<loc>\s*([^<]+?)\s*</loc>#', $url, $loc );
			preg_match_all( '#<xhtml:link rel="alternate" hreflang="([^"]+)" href="([^"]+)"\s*/>#', $url, $alternates, PREG_SET_ORDER );

			$links = array();

			foreach ( $alternates as $alternate ) {
				$links[ $alternate[1] ] = (string) $crawl->path_of( html_entity_decode( $alternate[2] ) );
			}

			$entries[ (string) $crawl->path_of( html_entity_decode( $loc[1] ?? '' ) ) ] = $links;
		}
	}//end foreach

	return $entries;
};

return array(
	'hreflang sets'            => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_head, $sitechorus_pages ): array {
		$seo      = (array) ( $crawl->manifest()['seo'] ?? array() );
		$hidden   = (array) ( $crawl->manifest()['hidden'] ?? array() );
		$x_lang   = (string) ( $seo['x_default'] ?? 'en' );
		$problems = array();

		foreach ( array_keys( (array) ( $seo['hreflang'] ?? array() ) ) as $path ) {
			$crawl->fetch( (string) $path );
		}

		foreach ( $sitechorus_pages( $crawl ) as $page ) {
			$head = $sitechorus_head( $crawl->fetch( $page ), $crawl );
			$set  = $head['hreflang'];

			if ( array() === $set ) {
				if ( null !== $head['x_default'] ) {
					$problems[] = "{$page} has an x-default link without hreflang links.";
				}

				continue;
			}

			if ( ! in_array( explode( '#', $page )[0], $set, true ) ) {
				$problems[] = "{$page} has hreflang links without one to itself.";
			}

			foreach ( $set as $language => $path ) {
				foreach ( $hidden as $prefix ) {
					if ( str_starts_with( $path, (string) $prefix ) ) {
						$problems[] = "{$page} lists {$path}, in a hidden language.";
					}
				}

				$response = $crawl->fetch( $path );

				if ( 200 !== $response['status'] ) {
					$problems[] = "{$page} lists {$path} ({$language}), which answers {$response['status']}.";
					continue;
				}

				$other = $sitechorus_head( $response, $crawl );

				if ( $other['hreflang'] !== $set ) {
					$problems[] = "{$page} and {$path} list different hreflang links: " . json_encode( $set ) . ' and ' . json_encode( $other['hreflang'] ) . '.';
				}

				if ( $other['noindex'] ) {
					$problems[] = "{$page} lists {$path}, which is noindex.";
				}
			}//end foreach

			$expected_x = $set[ $x_lang ] ?? null;

			if ( $head['x_default'] !== $expected_x ) {
				$problems[] = "{$page} has x-default " . json_encode( $head['x_default'] ) . ' instead of ' . json_encode( $expected_x ) . '.';
			}
		}//end foreach

		foreach ( (array) ( $seo['hreflang'] ?? array() ) as $path => $expected ) {
			$response = $crawl->fetch( (string) $path );
			$found    = $sitechorus_head( $response, $crawl )['hreflang'];

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
			} elseif ( (array) $expected !== $found ) {
				$problems[] = "{$path} lists the hreflang links " . json_encode( $found ) . ' instead of ' . json_encode( $expected ) . '.';
			}
		}

		return array_values( array_unique( $problems ) );
	},

	'canonical addresses'      => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_head, $sitechorus_pages ): array {
		$problems = array();

		$expected = (array) ( $crawl->manifest()['seo']['canonical'] ?? array() );

		foreach ( array_keys( $expected ) as $path ) {
			$crawl->fetch( (string) $path );
		}

		foreach ( $sitechorus_pages( $crawl ) as $page ) {
			$head = $sitechorus_head( $crawl->fetch( $page ), $crawl );

			// Pages with a canonical address of their own in the manifest are checked against it below.
			if ( array_key_exists( $page, $expected ) && ! $head['noindex'] ) {
				continue;
			}

			// The SEO plugin's own canonical address on a static front page's later pages: one, in the page's language.
			if ( in_array( $page, (array) ( $crawl->manifest()['seo']['plugin']['own_canonical'] ?? array() ), true ) ) {
				if ( 1 !== count( $head['canonical'] ) && ! $head['noindex'] ) {
					$problems[] = "{$page} has the canonical addresses " . json_encode( $head['canonical'] ) . ' instead of one.';
				}

				continue;
			}

			if ( $head['noindex'] ) {
				if ( array() !== $head['canonical'] ) {
					$problems[] = "{$page} is noindex but has the canonical address " . implode( ', ', $head['canonical'] ) . '.';
				}
			} elseif ( array( $page ) !== $head['canonical'] ) {
				$problems[] = "{$page} has the canonical addresses " . json_encode( $head['canonical'] ) . ' instead of itself.';
			}
		}//end foreach

		foreach ( $expected as $path => $canonical ) {
			$found = $sitechorus_head( $crawl->fetch( (string) $path ), $crawl )['canonical'];

			if ( array( $canonical ) !== $found ) {
				$problems[] = "{$path} has the canonical addresses " . json_encode( $found ) . " instead of {$canonical}.";
			}
		}

		return $problems;
	},

	'sitemaps per language'    => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_head, $sitechorus_sitemap ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['seo']['sitemaps'] ?? array() ) as $index => $expected ) {
			$entries = $sitechorus_sitemap( $crawl, (string) $index );

			// An SEO plugin may answer an index without any sitemap with a 404 (Yoast SEO does).
			if ( is_string( $entries ) && array() === (array) $expected && isset( $crawl->manifest()['seo']['plugin'] ) && 404 === $crawl->fetch( (string) $index )['status'] ) {
				continue;
			}

			if ( is_string( $entries ) ) {
				$problems[] = $entries;
				continue;
			}

			$listed = array_keys( $entries );
			sort( $listed );

			foreach ( array_diff( (array) $expected, $listed ) as $missing ) {
				$problems[] = "{$index} does not list {$missing}.";
			}

			foreach ( array_diff( $listed, (array) $expected ) as $extra ) {
				$problems[] = "{$index} lists {$extra}, which it should not.";
			}

			// The alternates of each entry are the hreflang links of its page.
			foreach ( $entries as $path => $alternates ) {
				$response = $crawl->fetch( $path );

				if ( 200 !== $response['status'] ) {
					$problems[] = "{$index} lists {$path}, which answers {$response['status']}.";
					continue;
				}

				$head = $sitechorus_head( $response, $crawl );
				$x    = $alternates['x-default'] ?? null;
				unset( $alternates['x-default'] );

				if ( $head['noindex'] ) {
					$problems[] = "{$index} lists {$path}, which is noindex.";
				}

				// The SEO Framework's sitemaps have no filter for an entry's markup, so no alternates; the head's links stand.
				if ( false === ( $crawl->manifest()['seo']['plugin']['sitemap_alternates'] ?? true ) ) {
					if ( array() !== $alternates || null !== $x ) {
						$problems[] = "{$index} gives {$path} alternates, which this sitemap cannot have.";
					}

					continue;
				}

				if ( $alternates !== $head['hreflang'] || $x !== $head['x_default'] ) {
					$problems[] = "{$index} gives {$path} the alternates " . json_encode( $alternates ) . ' but the page lists ' . json_encode( $head['hreflang'] ) . '.';
				}
			}//end foreach
		}//end foreach

		return $problems;
	},

	'robots.txt'               => static function ( SiteChorusLabCrawl $crawl ): array {
		$response = $crawl->fetch( '/robots.txt' );
		$problems = array();

		if ( 200 !== $response['status'] ) {
			return array( "robots.txt answers {$response['status']}." );
		}

		foreach ( (array) ( $crawl->manifest()['seo']['robots'] ?? array() ) as $path ) {
			if ( ! str_contains( $response['body'], 'Sitemap: ' . $crawl->site() . $path ) ) {
				$problems[] = "robots.txt does not list the sitemap {$path}.";
			}
		}

		foreach ( (array) ( $crawl->manifest()['hidden'] ?? array() ) as $prefix ) {
			if ( str_contains( $response['body'], $crawl->site() . $prefix ) ) {
				$problems[] = "robots.txt lists a sitemap of the hidden language {$prefix}.";
			}
		}

		return $problems;
	},

	'kept out of search'       => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_head, $sitechorus_sitemap ): array {
		$seo      = (array) ( $crawl->manifest()['seo'] ?? array() );
		$problems = array();
		$listed   = array();

		foreach ( array_keys( (array) ( $seo['sitemaps'] ?? array() ) ) as $index ) {
			$entries = $sitechorus_sitemap( $crawl, (string) $index );
			$listed  = array_merge( $listed, is_array( $entries ) ? array_keys( $entries ) : array() );
		}

		foreach ( (array) ( $seo['noindex'] ?? array() ) as $path ) {
			$response = $crawl->fetch( (string) $path );
			$head     = $sitechorus_head( $response, $crawl );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			if ( ! $head['noindex'] ) {
				$problems[] = "{$path} is not noindex.";
			}

			if ( array() !== $head['hreflang'] || array() !== $head['canonical'] ) {
				$problems[] = "{$path} is noindex but has hreflang links or a canonical address.";
			}

			if ( in_array( (string) $path, $listed, true ) ) {
				$problems[] = "{$path} is noindex but listed in a sitemap.";
			}

			foreach ( $crawl->responses() as $page => $other ) {
				if ( 200 === $other['status'] && str_contains( $other['type'], 'html' ) && in_array( (string) $path, $sitechorus_head( $other, $crawl )['hreflang'], true ) ) {
					$problems[] = "{$page} lists {$path}, which is noindex, in its hreflang links.";
				}
			}
		}//end foreach

		foreach ( (array) ( $seo['hidden'] ?? array() ) as $path ) {
			$response = $crawl->fetch( (string) $path );

			if ( 404 !== $response['status'] ) {
				$problems[] = "{$path}, in the hidden language, answers {$response['status']} instead of 404.";
			}
		}

		return array_values( array_unique( $problems ) );
	},

	'API agrees with the head' => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_head, $sitechorus_pages ): array {
		$command = (string) getenv( 'SITECHORUS_CRAWL_WP' );

		if ( '' === $command ) {
			return array( 'SITECHORUS_CRAWL_WP is not set, so the API cannot be asked about the crawled pages.' );
		}

		$pages = $sitechorus_pages( $crawl );
		$urls  = array_map( static fn ( string $page ): string => $crawl->site() . $page, $pages );
		$out   = shell_exec( $command . ' sitechorus seo alternates ' . implode( ' ', array_map( 'escapeshellarg', $urls ) ) . ' 2>/dev/null' );
		$json  = is_string( $out ) ? json_decode( substr( $out, (int) strpos( $out, '{' ) ), true ) : null;

		if ( ! is_array( $json ) || ! is_array( $json['pages'] ?? null ) || count( $json['pages'] ) !== count( $pages ) ) {
			return array( 'wp sitechorus seo alternates did not report on every crawled page: ' . substr( (string) $out, 0, 300 ) );
		}

		$problems = array();
		// With an SEO plugin its own `noindex` (such as for date archives) is printed too.
		$plugin = isset( $crawl->manifest()['seo']['plugin'] );
		$routes = (array) ( $crawl->manifest()['routes'] ?? array() );

		foreach ( $json['pages'] as $index => $report ) {
			$page = $pages[ $index ];
			$head = $sitechorus_head( $crawl->fetch( $page ), $crawl );

			if ( isset( $report['error'] ) ) {
				$problems[] = "The API does not report on {$page}: " . ( $report['error']['message'] ?? '' );
				continue;
			}

			$links = array();

			foreach ( (array) $report['alternates'] as $alternate ) {
				$links[ $alternate['hreflang'] ] = (string) $crawl->path_of( $alternate['url'] );
			}

			$canonical = null === $report['canonical'] ? array() : array( (string) $crawl->path_of( $report['canonical'] ) );
			$x_default = null === $report['x_default'] ? null : (string) $crawl->path_of( $report['x_default'] );
			$noindex   = ! $report['indexable'] && in_array( $report['reason'], array_merge( array( 'stand_in', 'no_own_content', 'hidden_edition', 'search' ), $plugin ? array( 'seo_plugin' ) : array() ), true );

			if ( $links !== $head['hreflang'] || $x_default !== $head['x_default'] ) {
				$problems[] = "For {$page} the API reports the hreflang links " . json_encode( $links ) . ' but the page lists ' . json_encode( $head['hreflang'] ) . '.';
			}

			if ( $canonical !== $head['canonical'] && ! in_array( $page, (array) ( $crawl->manifest()['seo']['plugin']['own_canonical'] ?? array() ), true ) ) {
				$problems[] = "For {$page} the API reports the canonical address " . json_encode( $canonical ) . ' but the page has ' . json_encode( $head['canonical'] ) . '.';
			}

			if ( $noindex !== $head['noindex'] ) {
				$problems[] = "For {$page} the API reports " . json_encode( array( $report['indexable'], $report['reason'] ) ) . ' but the page is ' . ( $head['noindex'] ? '' : 'not ' ) . 'noindex.';
			}

			if ( in_array( $page, $routes, true ) !== ( 'route' === $report['request'] ) ) {
				$problems[] = "For {$page} the API reports the request type {$report['request']}.";
			}

			$has_links = array() !== $links;

			if ( $has_links !== $report['hreflang'] ) {
				$problems[] = "For {$page} the API's hreflang answer does not match its links.";
			}

			if ( in_array( $report['request'], array( 'date', 'search' ), true ) && 'request_type' !== $report['hreflang_reason'] ) {
				$problems[] = "For {$page} ({$report['request']}) the API does not say that the request type keeps it out of hreflang.";
			}

			if ( $report['page'] > 1 && ( 'paginated' !== $report['hreflang_reason'] && 'request_type' !== $report['hreflang_reason'] ) ) {
				$problems[] = "For {$page} (page {$report['page']}) the API does not say that later pages stay out of hreflang.";
			}

			if ( in_array( $report['request'], array( 'author', 'date' ), true ) || $report['page'] > 1 ) {
				// Later pages of a stand-in (another language's posts page shown in place) stay stand-ins.
				if ( ! $report['indexable'] && ! in_array( $report['reason'], array_merge( array( 'no_own_content', 'blog_not_public', 'stand_in' ), $plugin ? array( 'seo_plugin' ) : array() ), true ) ) {
					$problems[] = "The API calls {$page} non-indexable ({$report['reason']}).";
				}
			}
		}//end foreach

		return $problems;
	},
);
