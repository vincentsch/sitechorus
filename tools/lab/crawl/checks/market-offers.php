<?php
/**
 * Checks of the market lab's demo module (`tools/lab/market-module.php`),
 * on the market labs (the manifest's `market` section; other labs skip
 * them):
 *
 * - the buying guides show the Austrian offers (the shops of German
 *   (Austria), its partner tag, Austria as the market) under `/at/` and the
 *   German ones at the root, read again after the crawl rendered both, so
 *   the module's cache is warm for each language and its key must hold the
 *   language (`sitechorus_edition()`);
 * - every page's footer line links the imprint of its language through
 *   `sitechorus_legal_page()` (the Austrian one under `/at/`) and shows the
 *   German hotline, which German (Austria) takes from German along its
 *   chain;
 * - the offers show each shop's price and the beans ground in the test in
 *   the market's format, as the lab's PHP formatted them when it built the
 *   site (the manifest's `details`); the paragraphs bound to `partner_tag`
 *   and `hotline` show each market's value, "About us" shows the hotline
 *   through `[sitechorus_market key="hotline"]`, and the guide shows the
 *   module German alone answers, under `/at/` too;
 * - the publishing user's tool writes a draft through core REST without a
 *   prefix (`POST /wp-json/wp/v2/posts`): with the application password
 *   the demo module gives German (Austria), the draft is German
 *   (Austria)'s, and with another password of the same user it is German's.
 *   The check makes both passwords with the lab's WP-CLI
 *   (`SITECHORUS_CRAWL_WP`), asks it for each draft's language and removes
 *   the drafts and the passwords again.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * A page fetched again, past the crawl's stored responses: status and body.
 *
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @param string             $path  Path.
 * @return array{status:int,body:string}
 */
$sitechorus_market_fresh = static function ( SiteChorusLabCrawl $crawl, string $path ): array {
	$handle = curl_init( $crawl->site() . $path );

	curl_setopt_array(
		$handle,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 60,
		)
	);

	$body   = curl_exec( $handle );
	$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );

	return array(
		'status' => $status,
		'body'   => is_string( $body ) ? $body : '',
	);
};

return array(
	'market offers per language'            => static function ( SiteChorusLabCrawl $crawl ) use ( $sitechorus_market_fresh ): array {
		$offers = (array) ( $crawl->manifest()['market']['offers'] ?? array() );

		if ( array() === $offers ) {
			return array();
		}

		$problems = array();

		// Every page rendered once already: the module's cache holds an entry for each language.
		foreach ( array_keys( (array) $offers['pages'] ) as $path ) {
			$crawl->fetch( (string) $path );
		}

		foreach ( (array) $offers['pages'] as $path => $edition ) {
			$response = $sitechorus_market_fresh( $crawl, (string) $path );

			if ( 200 !== $response['status'] ) {
				$problems[] = "{$path} answers {$response['status']}.";
				continue;
			}

			$body    = $response['body'];
			$country = (string) $offers['country'][ $edition ];

			if ( ! str_contains( $body, 'class="kaffee-angebote" data-market="' . $country . '"' ) ) {
				$problems[] = "{$path} does not show the offers for the market {$country}.";
			}

			foreach ( (array) $offers['shops'] as $shops_of => $shops ) {
				$own = $shops_of === $edition;

				foreach ( (array) $shops as $shop ) {
					if ( str_contains( $body, htmlspecialchars( (string) $shop, ENT_NOQUOTES ) ) !== $own ) {
						$problems[] = $own ? "{$path} does not show the offer of {$shop}." : "{$path} shows the offer of {$shop}, a shop of {$shops_of}.";
					}
				}

				if ( str_contains( $body, (string) $offers['tags'][ $shops_of ] ) !== $own ) {
					$problems[] = $own ? "{$path} does not link the offers with {$offers['tags'][ $shops_of ]}." : "{$path} links offers with {$offers['tags'][ $shops_of ]}, the partner tag of {$shops_of}.";
				}
			}
		}//end foreach

		return $problems;
	},

	'market details in each format'         => static function ( SiteChorusLabCrawl $crawl ): array {
		$details = (array) ( $crawl->manifest()['market']['details'] ?? array() );

		if ( array() === $details ) {
			return array();
		}

		$problems = array();
		$text     = static fn ( string $html ): string => html_entity_decode( trim( strip_tags( $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$bodies   = array();

		foreach ( array( 'prices', 'numbers', 'bound', 'shipping', 'shortcode' ) as $part ) {
			foreach ( array_keys( (array) ( $details[ $part ] ?? array() ) ) as $path ) {
				if ( isset( $bodies[ $path ] ) ) {
					continue;
				}

				$response        = $crawl->fetch( (string) $path );
				$bodies[ $path ] = 200 === $response['status'] ? $response['body'] : null;

				if ( null === $bodies[ $path ] ) {
					$problems[] = "{$path} answers {$response['status']}.";
				}
			}
		}

		foreach ( (array) ( $details['prices'] ?? array() ) as $path => $prices ) {
			foreach ( (array) $prices as $shop => $price ) {
				if ( null === $bodies[ $path ] ) {
					break;
				}

				if ( 1 !== preg_match( '#>' . preg_quote( htmlspecialchars( (string) $shop, ENT_NOQUOTES ), '#' ) . '</a> <span class="kaffee-preis">([^<]*)</span>#u', $bodies[ $path ], $found ) ) {
					$problems[] = "{$path} shows no price for {$shop}.";
				} elseif ( $text( $found[1] ) !== $price ) {
					$problems[] = "{$path} shows the price of {$shop} as " . json_encode( $text( $found[1] ), JSON_UNESCAPED_UNICODE ) . ' instead of ' . json_encode( $price, JSON_UNESCAPED_UNICODE ) . '.';
				}
			}
		}

		foreach ( (array) ( $details['numbers'] ?? array() ) as $path => $number ) {
			if ( null !== $bodies[ $path ] && ( 1 !== preg_match( '#<span class="kaffee-zahl">([^<]*)</span>#u', $bodies[ $path ], $found ) || $text( $found[1] ) !== $number ) ) {
				$problems[] = "{$path} does not show the beans ground in the test as " . json_encode( $number, JSON_UNESCAPED_UNICODE ) . '.';
			}
		}

		foreach ( (array) ( $details['bound'] ?? array() ) as $path => $values ) {
			foreach ( (array) $values as $key => $value ) {
				$class = 'kaffee-detail-' . str_replace( '_', '-', (string) $key );

				if ( null !== $bodies[ $path ] && ( 1 !== preg_match( '#<p class="(?:[^"]* )?' . preg_quote( $class, '#' ) . '(?: [^"]*)?">(.*?)</p>#su', $bodies[ $path ], $found ) || $text( $found[1] ) !== $value ) ) {
					$problems[] = "{$path} does not show {$value} in the paragraph bound to {$key}.";
				}
			}
		}

		foreach ( (array) ( $details['shortcode'] ?? array() ) as $path => $value ) {
			if ( null !== $bodies[ $path ] && ( 1 !== preg_match( '#<p class="(?:[^"]* )?kaffee-hotline-kurz(?: [^"]*)?">[^:<]*: (.*?)</p>#su', $bodies[ $path ], $found ) || $text( $found[1] ) !== $value ) ) {
				$problems[] = "{$path} does not show the hotline {$value} through the shortcode.";
			}
		}

		foreach ( (array) ( $details['shipping'] ?? array() ) as $path => $html ) {
			if ( null !== $bodies[ $path ] && ! str_contains( $bodies[ $path ], (string) $html ) ) {
				$problems[] = "{$path} does not show German's shipping note from the market module.";
			}
		}

		return $problems;
	},

	'core REST writes of a publishing tool' => static function ( SiteChorusLabCrawl $crawl ): array {
		$publishing = (array) ( $crawl->manifest()['market']['publishing'] ?? array() );

		if ( array() === $publishing ) {
			return array();
		}

		$wp = (string) getenv( 'SITECHORUS_CRAWL_WP' );

		if ( '' === $wp ) {
			return array( 'SITECHORUS_CRAWL_WP is not set, so no application password can be made for the publishing tool.' );
		}

		$user     = (string) $publishing['user'];
		$problems = array();
		$writes   = array(
			(string) $publishing['tool'] => (string) $publishing['edition'],
			'Ein anderes Werkzeug'       => (string) $publishing['main'],
		);

		foreach ( $writes as $tool => $expected ) {
			$password = trim( (string) shell_exec( $wp . ' user application-password create ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $tool ) . ' --porcelain 2>/dev/null' ) );

			if ( '' === $password ) {
				$problems[] = "No application password named {$tool} could be made for {$user}.";
				continue;
			}

			$handle = curl_init( $crawl->site() . '/wp-json/wp/v2/posts' );

			curl_setopt_array(
				$handle,
				array(
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_POST           => true,
					CURLOPT_POSTFIELDS     => (string) json_encode(
						array(
							'title'  => 'Neue Mühlen im Test',
							'status' => 'draft',
						)
					),
					CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json' ),
					CURLOPT_USERPWD        => $user . ':' . $password,
					CURLOPT_TIMEOUT        => 60,
				)
			);

			$body   = curl_exec( $handle );
			$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );

			$post = json_decode( is_string( $body ) ? $body : '', true );
			$id   = is_array( $post ) && is_int( $post['id'] ?? null ) ? $post['id'] : 0;

			if ( 201 !== $status || 0 === $id ) {
				$problems[] = "POST /wp-json/wp/v2/posts with the application password {$tool} answers {$status} instead of creating a draft.";
				continue;
			}

			$language = trim( (string) shell_exec( $wp . ' eval ' . escapeshellarg( '$item = ( new SiteChorus\Content\ContentObjects() )->find( SiteChorus\Content\ObjectRef::post( ' . $id . ' ) ); echo null === $item ? "" : (string) ( new SiteChorus\Content\EditionTerms() )->edition_of( $item );' ) . ' 2>/dev/null' ) );

			if ( $expected !== $language ) {
				$problems[] = "The draft written with the application password {$tool} is in " . json_encode( $language ) . " instead of {$expected}.";
			}

			shell_exec( $wp . ' post delete ' . $id . ' --force >/dev/null 2>&1' );
		}//end foreach

		shell_exec( $wp . ' user application-password delete ' . escapeshellarg( $user ) . ' --all >/dev/null 2>&1' );

		return $problems;
	},

	'market footer line'                    => static function ( SiteChorusLabCrawl $crawl ): array {
		$market = (array) ( $crawl->manifest()['market'] ?? array() );

		if ( array() === $market ) {
			return array();
		}

		$prefix   = (string) $market['prefix'];
		$problems = array();

		foreach ( $crawl->responses() as $path => $response ) {
			if ( 200 !== $response['status'] || ! str_contains( $response['type'], 'text/html' ) ) {
				continue;
			}

			$path     = (string) $path;
			$expected = (array) $market['footer'][ str_starts_with( $path, $prefix ) ? 'market' : 'main' ];

			if ( 1 !== preg_match( '#<p class="kaffee-fusszeile" data-market="([^"]*)">(.*?)</p>#s', $response['body'], $line ) ) {
				$problems[] = "{$path} shows no footer line of the market module.";
				continue;
			}

			if ( $expected['country'] !== $line[1] ) {
				$problems[] = "{$path} shows the footer line of the market {$line[1]} instead of {$expected['country']}.";
			}

			$imprint = 1 === preg_match( '#<a class="kaffee-impressum" href="([^"]+)"#', $line[2], $link ) ? $crawl->path_of( html_entity_decode( $link[1] ) ) : null;

			if ( $expected['imprint'] !== $imprint ) {
				$problems[] = "{$path} links the imprint " . json_encode( $imprint ) . " instead of {$expected['imprint']}.";
			}

			if ( ! str_contains( $line[2], 'Hotline: ' . htmlspecialchars( (string) $expected['hotline'], ENT_NOQUOTES ) ) ) {
				$problems[] = "{$path} does not show the hotline {$expected['hotline']}.";
			}
		}//end foreach

		return $problems;
	},
);
