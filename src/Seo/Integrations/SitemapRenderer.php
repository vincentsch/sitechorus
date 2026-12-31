<?php
/**
 * Sitemaps with alternates.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SimpleXMLElement;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Seo\Alternate;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Hreflang;
use WP_Sitemaps_Renderer;

/**
 * WordPress's sitemap renderer, with an `xhtml:link rel="alternate"` for
 * each version of an entry in the hreflang set (the entry itself and every
 * indexable version in another edition) plus `x-default` under the same
 * rule as the head, for posts, terms, the edition's home when it lists the
 * latest posts, authors' archives and the site's own routes. The alternates
 * of a whole sitemap page are loaded in one batch. A sitemap without
 * alternates is WordPress's own XML; the stylesheet is WordPress's and keeps
 * working, as it shows the addresses only.
 */
final class SitemapRenderer extends WP_Sitemaps_Renderer {

	/**
	 * XHTML namespace of the alternate links.
	 */
	private const XHTML = 'http://www.w3.org/1999/xhtml';

	/**
	 * The XML of a sitemap.
	 *
	 * @param array $url_list Entries, each with `loc` and optionally `lastmod`, `changefreq` and `priority`.
	 * @phpstan-param array<int,array<string,mixed>> $url_list
	 * @return string|false
	 */
	public function get_sitemap_xml( $url_list ) {
		$alternates = $this->alternates( $url_list ) + $this->home_alternates( $url_list ) + $this->author_alternates( $url_list ) + $this->route_alternates( $url_list );

		CoreSitemaps::forget();

		if ( array() === $alternates ) {
			return parent::get_sitemap_xml( $url_list );
		}

		$urlset = new SimpleXMLElement(
			'<?xml version="1.0" encoding="UTF-8" ?>' . $this->stylesheet . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="' . self::XHTML . '" />'
		);

		foreach ( $url_list as $url_item ) {
			$url = $urlset->addChild( 'url' );

			foreach ( $url_item as $name => $value ) {
				if ( 'loc' === $name ) {
					$url->addChild( $name, esc_url( (string) $value ) );
				} elseif ( in_array( $name, array( 'lastmod', 'changefreq', 'priority' ), true ) ) {
					$url->addChild( $name, esc_xml( (string) $value ) );
				} else {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							/* translators: %s: List of element names. */
							esc_html__( 'Fields other than %s are not supported in sitemaps.', 'sitechorus' ),
							'loc,lastmod,changefreq,priority'
						),
						'0.1.0'
					);
				}
			}

			foreach ( $alternates[ (string) ( $url_item['loc'] ?? '' ) ] ?? array() as $hreflang => $href ) {
				$link = $url->addChild( 'xhtml:link', null, self::XHTML );
				$link->addAttribute( 'rel', 'alternate' );
				$link->addAttribute( 'hreflang', (string) $hreflang );
				$link->addAttribute( 'href', esc_url( $href ) );
			}
		}//end foreach

		return $urlset->asXML();
	}

	/**
	 * The alternates of the entry for the edition's home when it lists the
	 * latest posts: every other edition's home, under the head's rules.
	 *
	 * @param array $url_list Entries.
	 * @phpstan-param array<int,array<string,mixed>> $url_list
	 * @return array<string,array<string,string>>
	 */
	private function home_alternates( array $url_list ): array {
		$locations = array_column( $url_list, 'loc' );
		$found     = array();

		foreach ( array_intersect( CoreSitemaps::homes(), $locations ) as $loc ) {
			$found += self::links( (string) $loc, ( new Alternates() )->for_home( CurrentRequest::edition() ) );
		}

		return $found;
	}

	/**
	 * The alternates of the entries for authors' archives: the same
	 * author's archive in every other edition, indexable where the author
	 * has published posts of their own, under the head's rules.
	 *
	 * @param array $url_list Entries.
	 * @phpstan-param array<int,array<string,mixed>> $url_list
	 * @return array<string,array<string,string>>
	 */
	private function author_alternates( array $url_list ): array {
		$authors = CoreSitemaps::authors();
		$found   = array();

		foreach ( $url_list as $url_item ) {
			$loc = (string) ( $url_item['loc'] ?? '' );

			if ( isset( $authors[ $loc ] ) ) {
				$found += self::links( $loc, ( new Alternates() )->for_author( $authors[ $loc ], CurrentRequest::edition() ) );
			}
		}

		return $found;
	}

	/**
	 * The alternates of the entries for the site's own routes, which came
	 * with them.
	 *
	 * @param array $url_list Entries.
	 * @phpstan-param array<int,array<string,mixed>> $url_list
	 * @return array<string,array<string,string>>
	 */
	private function route_alternates( array $url_list ): array {
		$found = array();

		foreach ( $url_list as $url_item ) {
			$loc   = (string) ( $url_item['loc'] ?? '' );
			$links = RouteSitemaps::links_of( $loc );

			if ( null !== $links && array() !== $links ) {
				$found[ $loc ] = $links;
			}
		}

		return $found;
	}

	/**
	 * The alternate links of one entry from its versions, none without a
	 * hreflang set.
	 *
	 * @param string      $loc      Entry address.
	 * @param Alternate[] $versions Versions of the entry.
	 * @phpstan-param list<Alternate> $versions
	 * @return array<string,array<string,string>>
	 */
	public static function links( string $loc, array $versions ): array {
		$set = Hreflang::set( $versions );

		if ( array() === $set ) {
			return array();
		}

		$links = array();

		foreach ( $set as $version ) {
			$links[ $version->hreflang() ] = $version->url;
		}

		$default = Hreflang::x_default( $set, Alternates::x_default_edition() );

		if ( null !== $default ) {
			$links['x-default'] = $default->url;
		}

		return array( $loc => $links );
	}

	/**
	 * The alternates of the entries, by entry address: language tag (and
	 * `x-default`) => address. Entries without an indexable version in
	 * another edition have none.
	 *
	 * @param array $url_list Entries.
	 * @phpstan-param array<int,array<string,mixed>> $url_list
	 * @return array<string,array<string,string>>
	 */
	private function alternates( array $url_list ): array {
		$objects = CoreSitemaps::entries();
		$refs    = array();

		foreach ( $url_list as $url_item ) {
			$loc = (string) ( $url_item['loc'] ?? '' );

			if ( isset( $objects[ $loc ] ) ) {
				$refs[ $loc ] = $objects[ $loc ];
			}
		}

		if ( array() === $refs ) {
			return array();
		}

		$versions = ( new Alternates() )->for_objects( array_values( $refs ), CurrentRequest::edition() );
		$found    = array();

		foreach ( $refs as $loc => $ref ) {
			$found += self::links( (string) $loc, $versions[ $ref->key() ] ?? array() );
		}

		return $found;
	}
}
