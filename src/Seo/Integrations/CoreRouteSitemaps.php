<?php
/**
 * The site's own routes in WordPress's sitemaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Routing\OwnRoutes;
use WP_Sitemaps_Provider;

/**
 * A provider of WordPress's sitemaps that lists the pages a site serves
 * from its own rewrite rules (`RouteSitemaps`), one sitemap per kind and
 * language: `/wp-sitemap-sitechorusroutes-catalog-1.xml` for the kind
 * `catalog`. `SitemapRenderer` adds the alternates.
 */
final class CoreRouteSitemaps extends WP_Sitemaps_Provider {

	/**
	 * The provider's name, which WordPress's rewrite rule allows lowercase
	 * letters in only, with SiteChorus's name, so it is no other plugin's.
	 */
	public const NAME = 'sitechorusroutes';

	/**
	 * Name the provider.
	 */
	public function __construct() {
		$this->name        = self::NAME;
		$this->object_type = 'route';
	}

	/**
	 * The kinds of routes, one sitemap each.
	 *
	 * @return array<string,object>
	 */
	public function get_object_subtypes() {
		$subtypes = array();

		foreach ( array_keys( OwnRoutes::kinds() ) as $kind ) {
			$subtypes[ $kind ] = (object) array( 'name' => (string) $kind );
		}

		return $subtypes;
	}

	/**
	 * The entries of a sitemap page.
	 *
	 * @param int    $page_num       Page, from 1.
	 * @param string $object_subtype The kind's name.
	 * @return list<array<string,string>>
	 */
	public function get_url_list( $page_num, $object_subtype = '' ) {
		return array_map(
			static fn ( array $entry ): array => array_filter( $entry, 'is_string' ),
			RouteSitemaps::entries( (string) $object_subtype, (int) $page_num, wp_sitemaps_get_max_urls( $this->object_type ) )
		);
	}

	/**
	 * How many pages a kind's sitemap has.
	 *
	 * @param string $object_subtype The kind's name.
	 * @return int
	 */
	public function get_max_num_pages( $object_subtype = '' ) {
		return RouteSitemaps::pages( (string) $object_subtype, wp_sitemaps_get_max_urls( $this->object_type ) );
	}
}
