<?php
/**
 * Address checks of the crawl: links answer, shared slugs resolve per
 * language, German links use the translated bases, old addresses redirect,
 * nothing links to the hidden language, and visitors get no cookies.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

return array(
	'links answer'              => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();
		$linked   = array();

		foreach ( array_keys( $crawl->responses() ) as $page ) {
			foreach ( $crawl->links_of( $page ) as $link ) {
				$linked[ $link ] ??= $page;
			}
		}

		foreach ( $linked as $link => $page ) {
			$response = $crawl->fetch( $link );

			if ( 200 === $response['status'] ) {
				continue;
			}

			if ( 301 === $response['status'] ) {
				$target = $crawl->path_of( $response['location'] );

				if ( null !== $target && 200 === $crawl->fetch( $target )['status'] ) {
					continue;
				}

				$problems[] = "{$link} (linked from {$page}) redirects to {$response['location']}, which does not answer 200 directly.";
				continue;
			}

			$problems[] = "{$link} (linked from {$page}) answers {$response['status']}.";
		}//end foreach

		return $problems;
	},

	'shared slugs per language' => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['shared_slugs'] ?? array() ) as $group ) {
			foreach ( (array) $group as $path => $title ) {
				$response = $crawl->fetch( (string) $path );

				if ( 200 !== $response['status'] ) {
					$problems[] = "{$path} answers {$response['status']}.";
				} elseif ( ! str_contains( $response['body'], htmlspecialchars( (string) $title, ENT_NOQUOTES ) ) && ! str_contains( $response['body'], (string) $title ) ) {
					$problems[] = "{$path} does not show \"{$title}\".";
				}
			}
		}

		return $problems;
	},

	'translated bases in links' => static function ( SiteChorusLabCrawl $crawl ): array {
		$translated = (array) ( $crawl->manifest()['translated'] ?? array() );
		$prefix     = (string) ( $translated['prefix'] ?? '' );
		$problems   = array();
		$all_links  = array();

		if ( '' === $prefix ) {
			return array();
		}

		foreach ( $crawl->responses() as $page => $response ) {
			foreach ( $crawl->links_of( $page ) as $link ) {
				$all_links[ explode( '?', $link, 2 )[0] ] = true;

				if ( ! str_starts_with( $link, $prefix ) ) {
					continue;
				}

				foreach ( (array) ( $translated['main_bases'] ?? array() ) as $base ) {
					if ( str_starts_with( $link, $prefix . $base . '/' ) ) {
						$problems[] = "{$page} links to {$link}, with the main base \"{$base}\" instead of the translated one.";
					}
				}
			}
		}

		foreach ( (array) ( $translated['must_link'] ?? array() ) as $path ) {
			if ( ! isset( $all_links[ (string) $path ] ) ) {
				$problems[] = "No page links to {$path}.";
			}
		}

		return array_values( array_unique( $problems ) );
	},

	'old addresses redirect'    => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['redirects'] ?? array() ) as $from => $to ) {
			$response = $crawl->fetch( (string) $from );
			$expected = $crawl->site() . $to;

			if ( 301 !== $response['status'] || $expected !== $response['location'] ) {
				$problems[] = "{$from} answers {$response['status']} to \"{$response['location']}\" instead of a 301 to {$expected}.";
			} elseif ( 200 !== $crawl->fetch( (string) $to )['status'] ) {
				$problems[] = "{$to}, where {$from} redirects, does not answer 200.";
			}
		}

		return $problems;
	},

	'nothing links to hidden'   => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();
		$hidden   = (array) ( $crawl->manifest()['hidden'] ?? array() );

		foreach ( $crawl->responses() as $page => $response ) {
			foreach ( $crawl->links_of( $page ) as $link ) {
				foreach ( $hidden as $prefix ) {
					$id = trim( (string) $prefix, '/' );

					if ( str_starts_with( $link, (string) $prefix ) || 1 === preg_match( '/[?&](?:edition|lang)=' . preg_quote( $id, '/' ) . '(?:&|$)/', $link ) ) {
						$problems[] = "{$page} links to {$link}, in a hidden language.";
					}
				}
			}

			foreach ( $hidden as $prefix ) {
				if ( str_contains( $response['body'], $crawl->site() . (string) $prefix ) ) {
					$problems[] = "{$page} mentions an address in a hidden language.";
				}
			}
		}

		return array_values( array_unique( $problems ) );
	},

	'no cookies for visitors'   => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( $crawl->responses() as $page => $response ) {
			foreach ( $response['cookies'] as $cookie ) {
				$problems[] = "{$page} sets a cookie: " . explode( ';', $cookie, 2 )[0];
			}
		}

		return $problems;
	},
);
