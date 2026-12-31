<?php
/**
 * Menu and navigation checks of the crawl: on German pages every link of a
 * classic menu or navigation block points into German or to an English
 * stand-in, never to a German draft; German pages show the German menu
 * version (classic theme) or the German navigation post (block theme), and
 * English pages link into English only.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

/**
 * Same-site paths of the menu and navigation links of a page.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $body  Page markup.
 * @return list<string>
 */
function sitechorus_lab_menu_links( SiteChorusLabCrawl $crawl, string $body ): array {
	preg_match_all( '#<li\b[^>]*class="([^"]*\b(?:menu-item|wp-block-navigation-item)\b[^"]*)"[^>]*>\s*<a\b[^>]*href="([^"]+)"#', $body, $matches, PREG_SET_ORDER );

	$paths = array();

	foreach ( $matches as list( , $classes, $href ) ) {
		// The language switcher's entries link to other languages by design; checks/switcher.php checks them.
		if ( str_contains( ' ' . $classes . ' ', ' lang-item ' ) ) {
			continue;
		}

		$path = $crawl->path_of( html_entity_decode( $href, ENT_QUOTES ) );

		if ( null !== $path ) {
			$paths[] = $path;
		}
	}

	return array_values( array_unique( $paths ) );
}

/**
 * Crawled HTML pages that answered 200, by path.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array<string,string> Path => body.
 */
function sitechorus_lab_html_pages( SiteChorusLabCrawl $crawl ): array {
	$pages = array();

	foreach ( $crawl->responses() as $path => $response ) {
		if ( 200 === $response['status'] && str_contains( $response['type'], 'text/html' ) ) {
			$pages[ $path ] = $response['body'];
		}
	}

	return $pages;
}

return array(
	'menu links per language'        => static function ( SiteChorusLabCrawl $crawl ): array {
		$menus     = (array) ( $crawl->manifest()['menus'] ?? array() );
		$stand_ins = array_map( 'strval', (array) ( $menus['stand_ins'] ?? array() ) );
		$drafts    = array_map( 'strval', (array) ( $menus['drafts'] ?? array() ) );
		$problems  = array();
		$checked   = 0;

		foreach ( sitechorus_lab_html_pages( $crawl ) as $path => $body ) {
			$german = str_starts_with( $path, '/de/' ) || '/de' === $path;

			foreach ( sitechorus_lab_menu_links( $crawl, $body ) as $link ) {
				++$checked;

				if ( in_array( $link, $drafts, true ) ) {
					$problems[] = "{$path} links to the German draft {$link} in a menu.";
				} elseif ( $german && ! str_starts_with( $link, '/de/' ) && ! in_array( $link, $stand_ins, true ) ) {
					$problems[] = "{$path} links to {$link} in a menu, which is neither German nor an English stand-in.";
				} elseif ( ! $german && ( str_starts_with( $link, '/de/' ) || str_starts_with( $link, '/fr/' ) ) ) {
					$problems[] = "{$path} links to {$link} in a menu, which is not English.";
				}
			}
		}

		if ( 0 === $checked ) {
			$problems[] = 'No menu or navigation links were found on any page.';
		}

		return array_values( array_unique( $problems ) );
	},

	'german menus show german links' => static function ( SiteChorusLabCrawl $crawl ): array {
		// Only the bilingual lab has German menus under /de/; the market lab checks its menus in checks/market-pages.php.
		if ( ! array_key_exists( 'menus', $crawl->manifest() ) ) {
			return array();
		}

		$menus    = (array) $crawl->manifest()['menus'];
		$problems = array();

		foreach ( array( '/de/', '/de/blog/', '/de/ueber-uns/team/' ) as $path ) {
			$response = $crawl->fetch( $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			$links = sitechorus_lab_menu_links( $crawl, $response['body'] );

			foreach ( (array) ( $menus['german_links'] ?? array() ) as $expected ) {
				if ( ! in_array( (string) $expected, $links, true ) ) {
					$problems[] = "The menus of {$path} do not link to {$expected}.";
				}
			}

			foreach ( (array) ( $menus['german_texts'] ?? array() ) as $text ) {
				if ( ! str_contains( $response['body'], (string) $text ) ) {
					$problems[] = "The menus of {$path} do not show \"{$text}\".";
				}
			}

			// Classic menus: the German version's items, never the main menu's.
			foreach ( (array) ( $menus['german_items'] ?? array() ) as $item ) {
				if ( ! str_contains( $response['body'], 'id="menu-item-' . (int) $item . '"' ) ) {
					$problems[] = "{$path} does not show item {$item} of the German menu version.";
				}
			}

			foreach ( (array) ( $menus['main_items'] ?? array() ) as $item ) {
				if ( str_contains( $response['body'], 'id="menu-item-' . (int) $item . '"' ) ) {
					$problems[] = "{$path} shows item {$item} of the main menu instead of the German version.";
				}
			}
		}//end foreach

		$english = $crawl->fetch( '/' );

		foreach ( (array) ( $menus['main_items'] ?? array() ) as $item ) {
			if ( ! str_contains( $english['body'], 'id="menu-item-' . (int) $item . '"' ) ) {
				$problems[] = "/ does not show item {$item} of the main menu.";
			}
		}

		return array_values( array_unique( $problems ) );
	},
);
