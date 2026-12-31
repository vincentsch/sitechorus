<?php
/**
 * The site's own routes in Yoast SEO's sitemaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use OutOfBoundsException;
use WPSEO_Sitemap_Provider;
use WPSEO_Sitemaps_Router;

/**
 * A provider of Yoast SEO's sitemaps that lists the pages a site serves
 * from its own rewrite rules (`RouteSitemaps`), one sitemap per kind and
 * language: `/routes-catalog-sitemap.xml` for the kind `catalog`, named in
 * the language's index. Loaded only while Yoast SEO builds its sitemaps.
 */
final class YoastRouteSitemaps implements WPSEO_Sitemap_Provider {

	/**
	 * Whether a sitemap is one of these.
	 *
	 * @param string $type Sitemap type.
	 * @return bool
	 */
	public function handles_type( $type ) {
		return null !== RouteSitemaps::kind_of( (string) $type );
	}

	/**
	 * The index entries.
	 *
	 * @param int $max_entries Entries per sitemap page.
	 * @return list<array{loc:string,lastmod:string}>
	 */
	public function get_index_links( $max_entries ) {
		return RouteSitemaps::index_links( (int) $max_entries, static fn ( string $file ): string => WPSEO_Sitemaps_Router::get_base_url( $file ) );
	}

	/**
	 * The entries of a sitemap page.
	 *
	 * @param string $type         Sitemap type.
	 * @param int    $max_entries  Entries per sitemap page.
	 * @param int    $current_page Page, from 1.
	 * @return list<array{loc:string,mod:string|null}>
	 * @throws OutOfBoundsException When the page lists nothing; Yoast SEO answers with a 404.
	 */
	public function get_sitemap_links( $type, $max_entries, $current_page ) {
		$entries = RouteSitemaps::plugin_entries( (string) $type, max( 1, (int) $current_page ), (int) $max_entries );

		if ( array() === $entries ) {
			throw new OutOfBoundsException( 'This sitemap page lists nothing.' );
		}

		return $entries;
	}
}
