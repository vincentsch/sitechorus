<?php
/**
 * The recorder behind tools/lab/parity/record.php.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM properties.

/**
 * Records what visitors and search engines see on a site, over HTTP only and
 * read-only: it starts from both homes, both sitemaps, `robots.txt` (and the
 * sitemaps it lists) and any extra addresses, follows every same-site link
 * (anchors, alternate links, sitemap entries), fetches each address once
 * without cookies and without following redirects, and keeps per address
 * the facts the parity checks compare. Admin, login, REST and file
 * addresses are never fetched. It also asks `/` once with
 * `Accept-Language: de`, to see whether the site redirects by browser
 * language.
 *
 * Markup between `<!--parity-helpers-->` and `<!--/parity-helpers-->` (the
 * lab's SiteChorus answers, printed only after the move) is kept apart in
 * `helpers` and taken out before anything else is read, so it never counts
 * as a difference.
 */
final class SiteChorusParityRecorder {

	/**
	 * Most addresses fetched in one recording.
	 */
	public const LIMIT = 800;

	/**
	 * Paths that are never fetched: the admin, logins, REST, XML-RPC, files.
	 */
	private const SKIPPED = '#^/(?:[a-z0-9-]+/)?(?:wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-content|wp-includes|wp-signup\.php|wp-activate\.php)(?:/|$|\?)#';

	/**
	 * Language prefixes whose home and sitemap the recording starts from.
	 *
	 * @var list<string>
	 */
	private array $prefixes;

	/**
	 * Recorded pages by path.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $pages = array();

	/**
	 * Create the recorder.
	 *
	 * @param string   $site     Site address without a trailing slash.
	 * @param string[] $extra    More paths to start from.
	 * @phpstan-param list<string> $extra
	 * @param string[] $prefixes Language prefixes besides the root, such as `/de/`.
	 * @phpstan-param list<string> $prefixes
	 */
	public function __construct( private readonly string $site, private readonly array $extra = array(), array $prefixes = array( '/de/' ) ) {
		$this->prefixes = $prefixes;
	}

	/**
	 * Record the site.
	 *
	 * @return array{site:string,pages:array<string,array<string,mixed>>,probes:array<string,mixed>}
	 */
	public function record(): array {
		$queue = array( '/', '/robots.txt', '/sitemap.xml' );

		foreach ( $this->prefixes as $prefix ) {
			$queue[] = $prefix;
			$queue[] = $prefix . 'sitemap.xml';
		}

		$queue   = array_merge( $queue, $this->extra );
		$seen    = array();
		$fetched = 0;

		while ( array() !== $queue && $fetched < self::LIMIT ) {
			$path = (string) array_shift( $queue );

			if ( isset( $seen[ $path ] ) ) {
				continue;
			}

			$seen[ $path ] = true;
			++$fetched;
			$response = $this->fetch( $path );
			$page     = $this->read( $path, $response );
			$next     = $page['links'];

			unset( $page['links'] );
			$this->pages[ $path ] = $page;

			if ( '' !== $page['location'] ) {
				$target = $this->path_of( $page['location'] );

				if ( null !== $target ) {
					$next[] = $target;
				}
			}

			foreach ( $next as $link ) {
				if ( ! isset( $seen[ $link ] ) ) {
					$queue[] = $link;
				}
			}
		}//end while

		ksort( $this->pages );
		$browser = $this->fetch( '/', array( 'Accept-Language: de-DE,de;q=0.9' ) );

		return array(
			'site'   => $this->site,
			'pages'  => $this->pages,
			'probes' => array(
				'accept_language_de' => array(
					'status'   => $browser['status'],
					'location' => $this->relative( $browser['location'] ),
					'cookies'  => $browser['cookies'],
				),
				'limit_reached'      => $fetched >= self::LIMIT,
			),
		);
	}

	/**
	 * Fetch a path once, without cookies and without following redirects.
	 *
	 * @param string   $path    Path with query string.
	 * @param string[] $headers Request headers.
	 * @phpstan-param list<string> $headers
	 * @return array{status:int,location:string,cookies:list<string>,type:string,body:string}
	 */
	public function fetch( string $path, array $headers = array() ): array {
		$found  = array();
		$handle = curl_init( $this->site . $path );

		curl_setopt_array(
			$handle,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$found ): int {
					$parts = explode( ':', $line, 2 );

					if ( isset( $parts[1] ) ) {
						$found[] = array( strtolower( trim( $parts[0] ) ), trim( $parts[1] ) );
					}

					return strlen( $line );
				},
			)
		);

		$body   = curl_exec( $handle );
		$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );

		$location = '';
		$cookies  = array();
		$type     = '';

		foreach ( $found as list( $name, $value ) ) {
			if ( 'location' === $name ) {
				$location = $value;
			} elseif ( 'set-cookie' === $name ) {
				$cookies[] = trim( explode( '=', $value, 2 )[0] );
			} elseif ( 'content-type' === $name ) {
				$type = $value;
			}
		}

		sort( $cookies );

		return array(
			'status'   => $status,
			'location' => $location,
			'cookies'  => array_values( array_unique( $cookies ) ),
			'type'     => $type,
			'body'     => is_string( $body ) ? $body : '',
		);
	}

	/**
	 * The facts of one response, with the same-site links to follow.
	 *
	 * @param string                                                                         $path     Path.
	 * @param array{status:int,location:string,cookies:list<string>,type:string,body:string} $response Response.
	 * @return array<string,mixed>
	 */
	private function read( string $path, array $response ): array {
		$page = array(
			'status'   => $response['status'],
			'location' => $this->relative( $response['location'] ),
			'cookies'  => $response['cookies'],
			'kind'     => 'other',
			'links'    => array(),
		);

		if ( 200 !== $response['status'] ) {
			return $page;
		}

		$body = $response['body'];

		if ( '/robots.txt' === $path ) {
			preg_match_all( '#^\s*Sitemap:\s*(\S+)#mi', $body, $matches );
			$sitemaps         = array_map( array( $this, 'relative' ), $matches[1] );
			$page['kind']     = 'robots';
			$page['sitemaps'] = $sitemaps;
			$page['links']    = array_values( array_filter( array_map( array( $this, 'path_of' ), $matches[1] ) ) );

			return $page;
		}

		if ( str_contains( $response['type'], 'xml' ) && ( str_contains( $body, '<urlset' ) || str_contains( $body, '<sitemapindex' ) ) ) {
			preg_match_all( '#<loc>\s*([^<]+?)\s*</loc>#i', $body, $matches );
			$locs = array_map( fn ( string $url ): string => $this->relative( html_entity_decode( $url, ENT_QUOTES | ENT_XML1 ) ), $matches[1] );
			sort( $locs );
			$page['kind']    = 'sitemap';
			$page['entries'] = $locs;
			$page['links']   = $this->paths( $matches[1] );

			return $page;
		}

		if ( str_contains( $response['type'], 'rss' ) || str_contains( $response['type'], 'atom' ) || ( str_contains( $response['type'], 'xml' ) && str_contains( $body, '<rss' ) ) ) {
			preg_match( '#<language>\s*([^<]*?)\s*</language>#i', $body, $language );
			preg_match_all( '#<item>.*?<guid[^>]*>\s*([^<]+?)\s*</guid>#is', $body, $items );
			$page['kind']     = 'feed';
			$page['language'] = $language[1] ?? '';
			$page['items']    = array_map( array( $this, 'post_id_of_guid' ), $items[1] );

			return $page;
		}

		if ( ! str_contains( $response['type'], 'html' ) ) {
			return $page;
		}

		$helpers = '';

		if ( preg_match_all( '#<!--parity-helpers-->(.*?)<!--/parity-helpers-->#s', $body, $found ) ) {
			$helpers = implode( "\n", $found[1] );
			$body    = (string) preg_replace( '#<!--parity-helpers-->.*?<!--/parity-helpers-->#s', '', $body );
		}

		return array_merge( $page, $this->read_html( $body ), array( 'helpers' => $helpers ) );
	}

	/**
	 * The facts of an HTML page.
	 *
	 * @param string $html Page.
	 * @return array<string,mixed>
	 */
	private function read_html( string $html ): array {
		$document = self::document( $html );
		$xpath    = new DOMXPath( $document );
		$first    = static function ( string $query ) use ( $xpath ): ?DOMElement {
			$node = $xpath->query( $query )->item( 0 );

			return $node instanceof DOMElement ? $node : null;
		};

		$hreflang = array();

		foreach ( $xpath->query( '//head/link[@rel="alternate"][@hreflang]' ) as $link ) {
			if ( $link instanceof DOMElement ) {
				$hreflang[ $link->getAttribute( 'hreflang' ) ] = $this->relative( $link->getAttribute( 'href' ) );
			}
		}

		ksort( $hreflang );

		$alternates = array();

		foreach ( $xpath->query( '//meta[@property="og:locale:alternate"]' ) as $meta ) {
			if ( $meta instanceof DOMElement ) {
				$alternates[] = $meta->getAttribute( 'content' );
			}
		}

		sort( $alternates );

		$body_classes = explode( ' ', (string) $first( '//body' )?->getAttribute( 'class' ) );
		$post_id      = 0;

		foreach ( $body_classes as $class ) {
			if ( preg_match( '#^(?:postid|page-id)-(\d+)$#', $class, $match ) ) {
				$post_id = (int) $match[1];
			}
		}

		$types = array_values( array_intersect( array( 'home', 'blog', 'archive', 'category', 'tag', 'single', 'page', 'search', 'error404', 'date', 'author' ), $body_classes ) );

		$canonical = $first( '//head/link[@rel="canonical"]' );
		$title     = $first( '//head/title' );
		// Read before `content()` changes the document.
		$content_links = $this->content_links( $xpath, $types );

		$page = array(
			'kind'                => 'html',
			'lang'                => (string) $first( '/html' )?->getAttribute( 'lang' ),
			'title'               => null === $title ? '' : self::text( $title ),
			'description'         => (string) $first( '//head/meta[@name="description"]' )?->getAttribute( 'content' ),
			'canonical'           => null === $canonical ? '' : $this->relative( $canonical->getAttribute( 'href' ) ),
			'robots'              => (string) $first( '//head/meta[@name="robots"]' )?->getAttribute( 'content' ),
			'hreflang'            => $hreflang,
			'og_locale'           => (string) $first( '//meta[@property="og:locale"]' )?->getAttribute( 'content' ),
			'og_locale_alternate' => $alternates,
			'post_id'             => $post_id,
			'types'               => $types,
			'site_title'          => self::text_of( $first( '//*[contains(concat(" ", normalize-space(@class), " "), " site-title ")]' ) ),
			'site_description'    => self::text_of( $first( '//*[contains(concat(" ", normalize-space(@class), " "), " site-description ")]' ) ),
			'menu_items'          => $this->menu_items( $xpath ),
			'switchers'           => array(
				'menu'  => $this->entries( $xpath, '//nav//li[contains(concat(" ", normalize-space(@class), " "), " lang-item ") or contains(concat(" ", normalize-space(@class), " "), " pll-parent-menu-item ")]' ),
				'theme' => $this->entries( $xpath, '//ul[contains(concat(" ", normalize-space(@class), " "), " garden-notes-switcher ")]/li' ),
			),
			'other_version'       => $this->anchors( $xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " parity-other-version ")]//a' ),
			'cta'                 => self::text_of( $first( '//*[contains(concat(" ", normalize-space(@class), " "), " parity-cta ")]' ) ),
			'child_lists'         => $this->child_lists( $xpath ),
			'articles'            => $this->articles( $xpath ),
			'answers'             => $this->answers( $first( '//*[@id="garden-notes-languages"]' ) ),
			'forms'               => $this->forms( $xpath ),
			'content'             => $this->content( $xpath, $types ),
			'content_links'       => $content_links,
			'links'               => $this->links( $xpath ),
		);

		return $page;
	}

	/**
	 * Menu items in the page's navigation: their IDs, links, parents and the
	 * theme's mega-menu marker; the language entries are left to the
	 * switcher.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return list<array{id:string,href:string,text:string,parent:string,mega:bool}>
	 */
	private function menu_items( DOMXPath $xpath ): array {
		$items = array();

		foreach ( $xpath->query( '//nav//li[starts-with(@id, "menu-item-")]' ) as $item ) {
			if ( ! $item instanceof DOMElement ) {
				continue;
			}

			$classes = explode( ' ', $item->getAttribute( 'class' ) );

			if ( in_array( 'lang-item', $classes, true ) || in_array( 'pll-parent-menu-item', $classes, true ) ) {
				continue;
			}

			$link   = $xpath->query( './a', $item )->item( 0 );
			$parent = $xpath->query( 'ancestor::li[starts-with(@id, "menu-item-")][1]', $item )->item( 0 );

			$items[] = array(
				'id'     => $item->getAttribute( 'id' ),
				'href'   => $link instanceof DOMElement ? $this->relative( $link->getAttribute( 'href' ) ) : '',
				'text'   => $link instanceof DOMElement ? self::text( $link ) : '',
				'parent' => $parent instanceof DOMElement ? $parent->getAttribute( 'id' ) : '',
				'mega'   => in_array( 'parity-mega-menu', $classes, true ),
			);
		}//end foreach

		return $items;
	}

	/**
	 * Language entries: their visible name, link, language attributes, the
	 * classes themes style (`lang-item…`, `current-lang`, the dropdown's
	 * parent) and whether a flag is shown. Text only screen readers read is
	 * kept apart as `notes`.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string   $query Entries.
	 * @return list<array<string,mixed>>
	 */
	private function entries( DOMXPath $xpath, string $query ): array {
		$entries = array();

		foreach ( $xpath->query( $query ) as $item ) {
			if ( ! $item instanceof DOMElement ) {
				continue;
			}

			$link    = $xpath->query( './a|./span', $item )->item( 0 );
			$classes = array_values(
				array_filter(
					explode( ' ', $item->getAttribute( 'class' ) ),
					static fn ( string $name ): bool => str_starts_with( $name, 'lang-item' ) || in_array( $name, array( 'current-lang', 'pll-parent-menu-item', 'menu-item-has-children' ), true )
				)
			);
			sort( $classes );
			$notes = array();

			if ( $link instanceof DOMElement ) {
				foreach ( $xpath->query( './/*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]', $link ) as $note ) {
					$notes[] = trim( (string) $note->textContent );
				}
			}

			$entries[] = array(
				'text'     => $link instanceof DOMElement ? self::text( $link ) : '',
				'href'     => $link instanceof DOMElement ? $this->relative( $link->getAttribute( 'href' ) ) : '',
				'hreflang' => $link instanceof DOMElement ? $link->getAttribute( 'hreflang' ) : '',
				'lang'     => $link instanceof DOMElement ? $link->getAttribute( 'lang' ) : '',
				'classes'  => $classes,
				'flag'     => $link instanceof DOMElement && $xpath->query( './/img', $link )->length > 0,
				'notes'    => $notes,
			);
		}//end foreach

		return $entries;
	}

	/**
	 * Links of an area: address, text and language.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string   $query Anchors.
	 * @return list<array{href:string,text:string,hreflang:string}>
	 */
	private function anchors( DOMXPath $xpath, string $query ): array {
		$found = array();

		foreach ( $xpath->query( $query ) as $anchor ) {
			if ( $anchor instanceof DOMElement ) {
				$found[] = array(
					'href'     => $this->relative( $anchor->getAttribute( 'href' ) ),
					'text'     => self::text( $anchor ),
					'hreflang' => $anchor->getAttribute( 'hreflang' ),
				);
			}
		}

		return $found;
	}

	/**
	 * The child-page listings of the page (`.parity-lc-posts`), as addresses.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return list<list<string>>
	 */
	private function child_lists( DOMXPath $xpath ): array {
		$lists = array();

		foreach ( $xpath->query( '//ul[contains(concat(" ", normalize-space(@class), " "), " parity-lc-posts ")]' ) as $list ) {
			$links = array();

			foreach ( $xpath->query( './/a', $list ) as $anchor ) {
				if ( $anchor instanceof DOMElement ) {
					$links[] = $this->relative( $anchor->getAttribute( 'href' ) );
				}
			}

			$lists[] = $links;
		}

		return $lists;
	}

	/**
	 * Post IDs the page lists (`<article id="post-N">`), in order.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return list<int>
	 */
	private function articles( DOMXPath $xpath ): array {
		$ids = array();

		foreach ( $xpath->query( '//article[starts-with(@id, "post-")]' ) as $article ) {
			if ( $article instanceof DOMElement ) {
				$ids[] = (int) substr( $article->getAttribute( 'id' ), 5 );
			}
		}

		return $ids;
	}

	/**
	 * The `data-` attributes of the fixture theme's answers element.
	 *
	 * @param DOMElement|null $element Element.
	 * @return array<string,string>
	 */
	private function answers( ?DOMElement $element ): array {
		$answers = array();

		if ( null !== $element ) {
			foreach ( $element->attributes as $attribute ) {
				if ( str_starts_with( $attribute->name, 'data-' ) ) {
					$answers[ substr( $attribute->name, 5 ) ] = $this->relative_in( $attribute->value );
				}
			}
		}

		ksort( $answers );

		return $answers;
	}

	/**
	 * Contact Form 7 forms on the page, by form ID.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return list<int>
	 */
	private function forms( DOMXPath $xpath ): array {
		$ids = array();

		foreach ( $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " wpcf7 ")]' ) as $form ) {
			if ( $form instanceof DOMElement && preg_match( '#^wpcf7-f(\d+)-#', $form->getAttribute( 'id' ), $match ) ) {
				$ids[] = (int) $match[1];
			}
		}

		return $ids;
	}

	/**
	 * A fingerprint of a single post or page's content (`.entry-content`),
	 * with version strings, one-time values and the child listings left
	 * out; empty for listings.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string[] $types Page types from the body classes.
	 * @phpstan-param list<string> $types
	 * @return string
	 */
	private function content( DOMXPath $xpath, array $types ): string {
		if ( ! in_array( 'single', $types, true ) && ! in_array( 'page', $types, true ) ) {
			return '';
		}

		$node = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]' )->item( 0 );

		if ( ! $node instanceof DOMElement ) {
			return '';
		}

		// Listings inside the content are compared on their own (`child_lists`).
		foreach ( iterator_to_array( $xpath->query( './/ul[contains(concat(" ", normalize-space(@class), " "), " parity-lc-posts ")]', $node ) ) as $list ) {
			$list->parentNode?->removeChild( $list );
		}

		// Where the content's links lead is compared on its own (`content_links`): SiteChorus leads them to the page's language.
		foreach ( iterator_to_array( $xpath->query( './/a[@href]', $node ) ) as $link ) {
			if ( $link instanceof DOMElement ) {
				$link->removeAttribute( 'href' );
			}
		}

		$html = (string) $node->ownerDocument?->saveHTML( $node );
		$html = (string) preg_replace( '#(\?|&amp;|&)ver=[^"\'&]+#', '', $html );
		$html = (string) preg_replace( '#name="_wpnonce" value="[^"]*"#', '', $html );
		$html = $this->relative_in( $html );

		return md5( (string) preg_replace( '#\s+#', ' ', $html ) );
	}

	/**
	 * Where the links in a single post's or page's content lead, in their
	 * order, relative to the site (the listings inside the content left out,
	 * as `content()` leaves them out). Recorded apart from the content's
	 * fingerprint, because SiteChorus leads links in content to the page's
	 * own language when it serves a page.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string[] $types The page's kinds, from its body classes.
	 * @phpstan-param list<string> $types
	 * @return list<string>
	 */
	private function content_links( DOMXPath $xpath, array $types ): array {
		if ( ! in_array( 'single', $types, true ) && ! in_array( 'page', $types, true ) ) {
			return array();
		}

		$node = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]' )->item( 0 );

		if ( ! $node instanceof DOMElement ) {
			return array();
		}

		$links = array();

		foreach ( $xpath->query( './/a[@href][not(ancestor::ul[contains(concat(" ", normalize-space(@class), " "), " parity-lc-posts ")])]', $node ) as $link ) {
			if ( $link instanceof DOMElement ) {
				$links[] = $this->relative( $link->getAttribute( 'href' ) );
			}
		}

		return $links;
	}

	/**
	 * Same-site paths an HTML page links to: anchors and alternate links.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return list<string>
	 */
	private function links( DOMXPath $xpath ): array {
		$urls = array();

		foreach ( $xpath->query( '//a[@href]|//head/link[@rel="alternate"][@href]' ) as $node ) {
			if ( $node instanceof DOMElement ) {
				$urls[] = $node->getAttribute( 'href' );
			}
		}

		return $this->paths( $urls );
	}

	/**
	 * Same-site paths of addresses, once each.
	 *
	 * @param string[] $urls Addresses.
	 * @phpstan-param list<string> $urls
	 * @return list<string>
	 */
	private function paths( array $urls ): array {
		$paths = array();

		foreach ( $urls as $url ) {
			$path = $this->path_of( $url );

			if ( null !== $path ) {
				$paths[ $path ] = true;
			}
		}

		return array_keys( $paths );
	}

	/**
	 * The path (with query string) of a same-site address, or null for other
	 * sites, fragments only, searches and addresses that are never fetched.
	 *
	 * @param string $url Address as found.
	 * @return string|null
	 */
	public function path_of( string $url ): ?string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5 );
		$url = explode( '#', $url, 2 )[0];

		if ( '' === $url || preg_match( '#^(?:mailto|tel|javascript):#i', $url ) ) {
			return null;
		}

		if ( str_starts_with( $url, '//' ) ) {
			$url = 'http:' . $url;
		}

		if ( preg_match( '#^https?://#i', $url ) ) {
			if ( 0 !== strncasecmp( $url, $this->site . '/', strlen( $this->site ) + 1 ) && 0 !== strcasecmp( $url, $this->site ) ) {
				return null;
			}

			$url = substr( $url, strlen( $this->site ) );
			$url = '' === $url ? '/' : $url;
		}

		if ( ! str_starts_with( $url, '/' ) ) {
			return null;
		}

		if ( preg_match( self::SKIPPED, $url ) || preg_match( '#[?&](?:replytocom|s|p|page_id)=#', $url ) ) {
			return null;
		}

		return $url;
	}

	/**
	 * An address as a path when it is on the site, else as it is.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public function relative( string $url ): string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5 );

		if ( 0 === strncasecmp( $url, $this->site, strlen( $this->site ) ) ) {
			$rest = substr( $url, strlen( $this->site ) );

			return '' === $rest ? '/' : $rest;
		}

		return $url;
	}

	/**
	 * Text with the site's address taken out of every address in it.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function relative_in( string $text ): string {
		return str_replace( array( $this->site, str_replace( '/', '\/', $this->site ) ), '', $text );
	}

	/**
	 * The post ID of a feed item's `guid` (`?p=N`), else the address.
	 *
	 * @param string $guid GUID.
	 * @return string
	 */
	private function post_id_of_guid( string $guid ): string {
		$guid = html_entity_decode( $guid, ENT_QUOTES | ENT_XML1 );

		return preg_match( '#[?&](?:p|page_id)=(\d+)#', $guid, $match ) ? $match[1] : $this->relative( $guid );
	}

	/**
	 * A DOM document of an HTML page, read as UTF-8.
	 *
	 * @param string $html Page.
	 * @return DOMDocument
	 */
	private static function document( string $html ): DOMDocument {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $document;
	}

	/**
	 * Visible text of an element: whitespace collapsed, without text only
	 * screen readers read.
	 *
	 * @param DOMElement $element Element.
	 * @return string
	 */
	private static function text( DOMElement $element ): string {
		$copy = $element->cloneNode( true );

		if ( $copy instanceof DOMElement && null !== $element->ownerDocument ) {
			$xpath = new DOMXPath( $element->ownerDocument );

			foreach ( iterator_to_array( $xpath->query( './/*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]', $copy ) ) as $hidden ) {
				$hidden->parentNode?->removeChild( $hidden );
			}
		}

		return trim( (string) preg_replace( '#\s+#u', ' ', (string) $copy->textContent ) );
	}

	/**
	 * Visible text of an element, or an empty text without one.
	 *
	 * @param DOMElement|null $element Element.
	 * @return string
	 */
	private static function text_of( ?DOMElement $element ): string {
		return null === $element ? '' : self::text( $element );
	}
}
