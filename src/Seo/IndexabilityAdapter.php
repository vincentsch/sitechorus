<?php
/**
 * What an SEO plugin says about indexing.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use WP_Query;

/**
 * The seam between SiteChorus's search engine rules and an active SEO
 * plugin: whether the plugin keeps a post, a term archive or the current
 * page out of search engines, and whether it prints the canonical address
 * and the Open Graph locales itself. `Indexability` asks it last, after
 * SiteChorus's own rules; without a supported SEO plugin `NoSeoPlugin`
 * answers. Integrations for SEO plugins implement it and are chosen with
 * the `sitechorus_indexability_adapter` filter.
 */
interface IndexabilityAdapter {

	/**
	 * Whether the plugin keeps a post out of search engines (`noindex`).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function excludes_post( int $post_id ): bool;

	/**
	 * Whether the plugin keeps a term's archive out of search engines.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public function excludes_term( int $term_id ): bool;

	/**
	 * Whether the plugin keeps a front-end page without one object (a home
	 * listing posts, a post type, author or date archive) out of search
	 * engines.
	 *
	 * @param WP_Query $query The page's main query.
	 * @return bool
	 */
	public function excludes_page( WP_Query $query ): bool;

	/**
	 * Whether the plugin prints the page's canonical address.
	 *
	 * @return bool
	 */
	public function prints_canonical(): bool;

	/**
	 * Whether the plugin prints the Open Graph locales (`og:locale`).
	 *
	 * @return bool
	 */
	public function prints_open_graph(): bool;
}
