<?php
/**
 * The site's own routes in Rank Math's sitemaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use RankMath\Sitemap\Providers\Provider;
use RankMath\Sitemap\Router;

/**
 * A provider of Rank Math's sitemaps that lists the pages a site serves
 * from its own rewrite rules (`RouteSitemaps`), one sitemap per kind and
 * language: `/routes-catalog-sitemap.xml` for the kind `catalog`, named in
 * the language's index. Loaded only while Rank Math builds its sitemaps.
 */
final class RankMathRouteSitemaps implements Provider {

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
		return RouteSitemaps::index_links( (int) $max_entries, static fn ( string $file ): string => Router::get_base_url( $file ) );
	}

	/**
	 * The entries of a sitemap page; Rank Math answers a page without any
	 * with a 404.
	 *
	 * @param string $type         Sitemap type.
	 * @param int    $max_entries  Entries per sitemap page.
	 * @param int    $current_page Page, from 1.
	 * @return list<array{loc:string,mod:string|null}>
	 */
	public function get_sitemap_links( $type, $max_entries, $current_page ) {
		// It asks for the opening tag of this type after its entries.
		add_filter( 'rank_math/sitemap/' . $type . '_urlset', array( PluginOutput::class, 'urlset' ), 10, 1 );

		return RouteSitemaps::plugin_entries( (string) $type, max( 1, (int) $current_page ), (int) $max_entries );
	}
}
