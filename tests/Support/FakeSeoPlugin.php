<?php
/**
 * An SEO plugin for tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Seo\IndexabilityAdapter;
use WP_Query;

/**
 * Keeps the listed posts and terms out of search engines and, when told
 * to, prints the canonical address and the Open Graph locales itself.
 */
class FakeSeoPlugin implements IndexabilityAdapter {

	/**
	 * Post IDs kept out.
	 *
	 * @var list<int>
	 */
	public array $excluded_posts = array();

	/**
	 * Term IDs kept out.
	 *
	 * @var list<int>
	 */
	public array $excluded_terms = array();

	/**
	 * Whether pages without one object are kept out.
	 *
	 * @var bool
	 */
	public bool $excludes_pages = false;

	/**
	 * Whether the plugin prints the canonical address and the Open Graph locales.
	 *
	 * @var bool
	 */
	public bool $head_tags = false;

	public function excludes_post( int $post_id ): bool {
		return in_array( $post_id, $this->excluded_posts, true );
	}

	public function excludes_term( int $term_id ): bool {
		return in_array( $term_id, $this->excluded_terms, true );
	}

	public function excludes_page( WP_Query $query ): bool {
		return $this->excludes_pages;
	}

	public function prints_canonical(): bool {
		return $this->head_tags;
	}

	public function prints_open_graph(): bool {
		return $this->head_tags;
	}
}
