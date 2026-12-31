<?php
/**
 * Indexing without an SEO plugin.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use WP_Query;

/**
 * The answer when no supported SEO plugin is active: it keeps nothing out
 * of search engines and prints neither the canonical address nor the Open
 * Graph locales, so SiteChorus prints them.
 */
final class NoSeoPlugin implements IndexabilityAdapter {

	/**
	 * Whether the plugin keeps a post out of search engines.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function excludes_post( int $post_id ): bool {
		return false;
	}

	/**
	 * Whether the plugin keeps a term's archive out of search engines.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public function excludes_term( int $term_id ): bool {
		return false;
	}

	/**
	 * Whether the plugin keeps a page without one object out of search engines.
	 *
	 * @param WP_Query $query The page's main query.
	 * @return bool
	 */
	public function excludes_page( WP_Query $query ): bool {
		return false;
	}

	/**
	 * Whether the plugin prints the canonical address.
	 *
	 * @return bool
	 */
	public function prints_canonical(): bool {
		return false;
	}

	/**
	 * Whether the plugin prints the Open Graph locales.
	 *
	 * @return bool
	 */
	public function prints_open_graph(): bool {
		return false;
	}
}
