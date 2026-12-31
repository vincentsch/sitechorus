<?php
/**
 * SEO plugin checks of the crawl, on the labs seeded with `--seo` (the
 * manifest's `seo.plugin`): each language's home has its own title and
 * description from the plugin, posts show their translated SEO titles,
 * every page has exactly one robots tag and at most one canonical
 * address, and the Open Graph locales are the page's language and the
 * languages of its hreflang links. The plugin's sitemaps, `robots.txt`,
 * canonicals and `noindex` pages are checked by the search engine checks
 * with the plugin's expectations.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * Locales of the lab's languages, by language tag.
 */
$sitechorus_locales = array(
	'en'    => 'en_US',
	'de'    => 'de_DE',
	'de-AT' => 'de_AT',
	'nl'    => 'nl_NL',
);

/**
 * Paths of the HTML pages that answered 200.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return list<string>
 */
$sitechorus_html_pages = static function ( SiteChorusLabCrawl $crawl ): array {
	$pages = array();

	foreach ( $crawl->responses() as $path => $response ) {
		if ( 200 === $response['status'] && str_contains( $response['type'], 'html' ) ) {
			$pages[] = (string) $path;
		}
	}

	return $pages;
};

/**
 * The value of a meta tag of a page, or null.
 *
 * @param string $body      Page.
 * @param string $attribute `name` or `property`.
 * @param string $name      Its value.
 * @return list<string>
 */
$sitechorus_meta = static function ( string $body, string $attribute, string $name ): array {
	preg_match_all( '#<meta\s+' . $attribute . '=["\']' . preg_quote( $name, '#' ) . '["\']\s+content=["\']([^"\']*)["\']#', $body, $found );

	return array_map( static fn ( string $value ): string => html_entity_decode( $value, ENT_QUOTES ), $found[1] );
};

if ( ! function_exists( 'sitechorus_crawl_title' ) ) {
	/**
	 * The document title of a page.
	 *
	 * @param string $body Page.
	 * @return string
	 */
	function sitechorus_crawl_title( string $body ): string {
		return 1 === preg_match( '#<title>(.*?)</title>#s', $body, $found ) ? html_entity_decode( $found[1], ENT_QUOTES ) : '';
	}
}

return array(
	'homepage texts per language' => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_meta ): array {
		$plugin = $crawl->manifest()['seo']['plugin'] ?? null;

		if ( ! is_array( $plugin ) ) {
			return array();
		}

		$problems = array();

		foreach ( (array) $plugin['homes'] as $path => $expected ) {
			$response = $crawl->fetch( (string) $path );
			$title    = sitechorus_crawl_title( $response['body'] );

			if ( ! str_contains( $title, (string) $expected['title'] ) ) {
				$problems[] = "{$path} has the title " . json_encode( $title ) . ' instead of one with ' . json_encode( $expected['title'] ) . '.';
			}

			if ( array( $expected['description'] ) !== $sitechorus_meta( $response['body'], 'name', 'description' ) ) {
				$problems[] = "{$path} has the descriptions " . json_encode( $sitechorus_meta( $response['body'], 'name', 'description' ) ) . ' instead of ' . json_encode( $expected['description'] ) . '.';
			}
		}

		foreach ( (array) $plugin['titles'] as $path => $expected ) {
			$title = sitechorus_crawl_title( $crawl->fetch( (string) $path )['body'] );

			if ( ! str_contains( $title, (string) $expected ) || str_contains( $title, '%' ) ) {
				$problems[] = "{$path} has the title " . json_encode( $title ) . ' instead of one with ' . json_encode( $expected ) . ' and its variables replaced.';
			}
		}

		return $problems;
	},

	'WebSite schema per language' => static function ( SiteChorusLabCrawl $crawl ): array {
		$plugin = $crawl->manifest()['seo']['plugin'] ?? null;

		if ( ! is_array( $plugin ) ) {
			return array();
		}

		$problems = array();

		foreach ( array_keys( (array) $plugin['homes'] ) as $path ) {
			$body     = $crawl->fetch( (string) $path )['body'];
			$language = 1 === preg_match( '#<meta http-equiv="content-language" content="([^"]+)"#', $body, $found ) ? $found[1] : '';
			$website  = null;

			preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#s', $body, $scripts );

			foreach ( $scripts[1] as $script ) {
				$data = json_decode( html_entity_decode( $script ), true );

				foreach ( (array) ( $data['@graph'] ?? array( $data ) ) as $entity ) {
					if ( is_array( $entity ) && in_array( 'WebSite', (array) ( $entity['@type'] ?? array() ), true ) ) {
						$website = $entity;
					}
				}
			}

			if ( null === $website ) {
				$problems[] = "{$path} has no WebSite schema.";
				continue;
			}

			// With or without the trailing slash (Rank Math leaves it off).
			if ( rtrim( (string) $crawl->path_of( rtrim( (string) ( $website['url'] ?? '' ), '/' ) . '/' ), '/' ) !== rtrim( $path, '/' ) ) {
				$problems[] = "{$path} has a WebSite schema for " . json_encode( $website['url'] ?? null ) . '.';
			}

			if ( isset( $website['inLanguage'] ) && $website['inLanguage'] !== $language ) {
				$problems[] = "{$path} has a WebSite schema in " . json_encode( $website['inLanguage'] ) . " instead of {$language}.";
			}
		}//end foreach

		return $problems;
	},

	'one robots tag per page'     => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_html_pages ): array {
		if ( ! isset( $crawl->manifest()['seo']['plugin'] ) ) {
			return array();
		}

		$problems = array();

		foreach ( $sitechorus_html_pages( $crawl ) as $page ) {
			$body   = $crawl->fetch( $page )['body'];
			$robots = preg_match_all( '#<meta\s+name=["\']robots["\']#', $body );
			$canons = preg_match_all( '#<link\s+rel=["\']canonical["\']#', $body );

			if ( 1 !== $robots ) {
				$problems[] = "{$page} has {$robots} robots tags instead of one.";
			}

			if ( $canons > 1 ) {
				$problems[] = "{$page} has {$canons} canonical addresses.";
			}
		}

		return $problems;
	},

	'Open Graph locales'          => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_html_pages, $sitechorus_meta, $sitechorus_locales ): array {
		if ( ! isset( $crawl->manifest()['seo']['plugin'] ) ) {
			return array();
		}

		$problems = array();

		foreach ( $sitechorus_html_pages( $crawl ) as $page ) {
			$body = $crawl->fetch( $page )['body'];

			preg_match_all( '#<link rel="alternate" hreflang="([^"]+)"#', $body, $hreflang );
			$languages = array_values( array_diff( $hreflang[1], array( 'x-default' ) ) );

			if ( array() === $languages ) {
				continue;
			}

			$language   = 1 === preg_match( '#<meta http-equiv="content-language" content="([^"]+)"#', $body, $found ) ? $found[1] : '';
			$locale     = $sitechorus_meta( $body, 'property', 'og:locale' );
			$alternates = $sitechorus_meta( $body, 'property', 'og:locale:alternate' );
			$expected   = array();

			foreach ( $languages as $other ) {
				if ( $other !== $language ) {
					$expected[] = $sitechorus_locales[ $other ] ?? $other;
				}
			}

			sort( $alternates );
			sort( $expected );

			if ( array( $sitechorus_locales[ $language ] ?? $language ) !== $locale ) {
				$problems[] = "{$page} has og:locale " . json_encode( $locale ) . " instead of the {$language} locale, once.";
			}

			if ( $expected !== $alternates ) {
				$problems[] = "{$page} has og:locale:alternate " . json_encode( $alternates ) . ' instead of ' . json_encode( $expected ) . '.';
			}
		}//end foreach

		return $problems;
	},
);
