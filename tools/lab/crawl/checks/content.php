<?php
/**
 * Content checks of the crawl: German listings show English originals where
 * a German version is missing (one per translation group, at their own
 * address), term archives answer in every language, pages show the texts
 * of their language (media texts, synced patterns, template parts), and
 * links in content lead to the language of the content they are in.
 *
 * Each check takes the crawl and returns its problems as sentences.
 *
 * @package SiteChorus\Tools
 */

/**
 * A page's markup without the elements inside its body that are marked as
 * another language than the page's (`lang`).
 *
 * @param string $body Page markup.
 * @return string
 */
function sitechorus_lab_without_other_languages( string $body ): string {
	if ( 1 !== preg_match( '#<html\b[^>]*\blang="([^"]+)"#', $body, $match ) ) {
		return $body;
	}

	$page     = strtolower( explode( '-', $match[1] )[0] );
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $body );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	$xpath = new DOMXPath( $document );
	$found = $xpath->query( '//body//*[@lang]' );

	foreach ( false === $found ? array() : iterator_to_array( $found ) as $element ) {
		if ( $element instanceof DOMElement && strtolower( explode( '-', $element->getAttribute( 'lang' ) )[0] ) !== $page ) {
			$element->parentNode?->removeChild( $element ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM property.
		}
	}

	return (string) $document->saveHTML();
}

/**
 * The language of a page's markup or of one of its elements: the closest
 * `lang` attribute, as a primary language subtag.
 *
 * @param DOMNode $node Node.
 * @return string
 */
function sitechorus_lab_language_of( DOMNode $node ): string {
	for ( $element = $node; null !== $element; $element = $element->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM property.
		if ( $element instanceof DOMElement && $element->hasAttribute( 'lang' ) ) {
			return strtolower( explode( '-', $element->getAttribute( 'lang' ) )[0] );
		}
	}

	return '';
}

/**
 * The links in a page's content (`.entry-content`, which both lab themes
 * print around a post's content), each with the language of the content
 * it is in: list of `[ href, language ]`.
 *
 * @param string $body Page markup.
 * @return list<array{0:string,1:string}>
 */
function sitechorus_lab_content_links( string $body ): array {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $body );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	$found = ( new DOMXPath( $document ) )->query( "//*[contains(concat(' ', normalize-space(@class), ' '), ' entry-content ')]//a[@href]" );
	$links = array();

	foreach ( false === $found ? array() : iterator_to_array( $found ) as $anchor ) {
		if ( $anchor instanceof DOMElement ) {
			$links[] = array( $anchor->getAttribute( 'href' ), sitechorus_lab_language_of( $anchor ) );
		}
	}

	return $links;
}

/**
 * The hreflang links of a page's head: language subtag => path.
 *
 * @param string             $body  Page markup.
 * @param SiteChorusLabCrawl $crawl Crawl.
 * @return array<string,string>
 */
function sitechorus_lab_versions( string $body, SiteChorusLabCrawl $crawl ): array {
	preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $body, $found, PREG_SET_ORDER );

	$versions = array();

	foreach ( $found as $match ) {
		if ( 'x-default' !== $match[1] ) {
			$versions[ strtolower( explode( '-', $match[1] )[0] ) ] = (string) $crawl->path_of( html_entity_decode( $match[2] ) );
		}
	}

	return $versions;
}

return array(
	'links in content'   => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		// The fixtures' links lead where the language of their page says.
		foreach ( (array) ( $crawl->manifest()['content_links'] ?? array() ) as $page => $expected ) {
			$response = $crawl->fetch( (string) $page );
			$found    = array();

			preg_match_all( '#<a href="([^"]+)">link [0-9]+</a>#', $response['body'], $matches );

			foreach ( $matches[1] as $href ) {
				$found[] = (string) $crawl->path_of( $href );
			}

			if ( array_values( (array) $expected ) !== $found ) {
				$problems[] = "The links in the content of {$page} lead to " . json_encode( $found ) . ' instead of ' . json_encode( array_values( (array) $expected ) ) . '.';
			}
		}

		// No link in content leads to another language's page that has a version in the content's language.
		foreach ( $crawl->responses() as $path => $response ) {
			if ( 200 !== $response['status'] || ! str_contains( $response['type'], 'html' ) || ! str_contains( $response['body'], 'entry-content' ) ) {
				continue;
			}

			foreach ( sitechorus_lab_content_links( $response['body'] ) as list( $href, $language ) ) {
				$target = $crawl->path_of( $href );

				if ( null === $target || '' === $language ) {
					continue;
				}

				$page = $crawl->fetch( $target );

				if ( 200 !== $page['status'] || ! str_contains( $page['type'], 'html' ) || 1 !== preg_match( '#<html\b[^>]*\blang="([^"]+)"#', $page['body'], $html ) ) {
					continue;
				}

				$versions = sitechorus_lab_versions( $page['body'], $crawl );

				if ( strtolower( explode( '-', $html[1] )[0] ) !== $language && isset( $versions[ $language ] ) ) {
					$problems[] = "{$path} links to {$target} in its content, which has a version in its language: {$versions[ $language ]}.";
				}
			}
		}//end foreach

		return array_values( array_unique( $problems ) );
	},

	'fallback listings'  => static function ( SiteChorusLabCrawl $crawl ): array {
		$fallback = (array) ( $crawl->manifest()['fallback'] ?? array() );
		$problems = array();
		$linked   = array();

		foreach ( (array) ( $fallback['listings'] ?? array() ) as $listing ) {
			$response = $crawl->fetch( (string) $listing );

			if ( 200 !== $response['status'] ) {
				$problems[] = "The listing {$listing} answers {$response['status']}.";
				continue;
			}

			foreach ( $crawl->links_of( (string) $listing ) as $link ) {
				$linked[ explode( '?', $link, 2 )[0] ] = (string) $listing;
			}
		}

		if ( array() === $linked ) {
			return $problems;
		}

		foreach ( (array) ( $fallback['groups'] ?? array() ) as $group ) {
			$shown = array_values( array_filter( (array) $group, static fn ( $path ): bool => isset( $linked[ (string) $path ] ) ) );

			if ( count( $shown ) > 1 ) {
				$problems[] = 'The German listings show more than one version of a post: ' . implode( ', ', $shown ) . '.';
			}
		}

		foreach ( (array) ( $fallback['stand_ins'] ?? array() ) as $stand_in ) {
			if ( ! isset( $linked[ (string) $stand_in ] ) ) {
				$problems[] = "The German listings do not show the English original {$stand_in} at its own address.";
			}

			$prefixed = '/de' . (string) $stand_in;

			if ( isset( $linked[ $prefixed ] ) ) {
				$problems[] = "The German listings link to {$prefixed} instead of the original's own address.";
			}
		}

		foreach ( (array) ( $fallback['term_archives'] ?? array() ) as $archive => $stand_ins ) {
			$crawl->fetch( (string) $archive );
			$links = $crawl->links_of( (string) $archive );

			foreach ( (array) $stand_ins as $stand_in ) {
				if ( ! in_array( (string) $stand_in, $links, true ) ) {
					$problems[] = "The German category archive {$archive} does not show the English post {$stand_in}, which is assigned only to the English category.";
				}
			}
		}

		return $problems;
	},

	'term archives'      => static function ( SiteChorusLabCrawl $crawl ): array {
		$problems = array();

		foreach ( (array) ( $crawl->manifest()['term_archives'] ?? array() ) as $archive ) {
			$response = $crawl->fetch( (string) $archive );

			if ( 200 !== $response['status'] ) {
				$problems[] = "The term archive {$archive} answers {$response['status']}.";
			}
		}

		return $problems;
	},

	'texts per language' => static function ( SiteChorusLabCrawl $crawl ): array {
		$manifest = $crawl->manifest();
		$problems = array();

		foreach ( array(
			'texts'        => true,
			'absent_texts' => false,
		) as $key => $expected ) {
			foreach ( (array) ( $manifest[ $key ] ?? array() ) as $path => $texts ) {
				$response = $crawl->fetch( (string) $path );

				if ( 200 !== $response['status'] ) {
					$problems[] = "{$path} answers {$response['status']}.";
					continue;
				}

				// Text marked as another language (a switcher entry named by its version's title) belongs there.
				$body = $expected ? $response['body'] : sitechorus_lab_without_other_languages( $response['body'] );

				foreach ( (array) $texts as $text ) {
					$found = str_contains( $body, htmlspecialchars( (string) $text, ENT_QUOTES ) ) || str_contains( $body, (string) $text );

					if ( $found !== $expected ) {
						$problems[] = $expected ? "{$path} does not show \"{$text}\"." : "{$path} shows \"{$text}\", a text of another language.";
					}
				}
			}
		}//end foreach

		return array_values( array_unique( $problems ) );
	},
);
