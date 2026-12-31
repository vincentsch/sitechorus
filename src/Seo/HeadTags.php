<?php
/**
 * What the head of a front-end page tells search engines.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Integrations\PluginOutput;
use SiteChorus\Seo\Integrations\SeoPlugins;
use WP_Post;

/**
 * The search engine tags of front-end pages, printed through `wp_head` and
 * `wp_robots` (no output buffering):
 *
 * - `content-language` with the edition's language tag, on every page;
 * - hreflang links for the page and every indexable version in another
 *   edition, with `x-default`, where `PageAlternates::hreflang()` has a set;
 * - a self canonical with the page number on indexable homes listing posts,
 *   posts pages, term, post type, author and date archives and their later
 *   pages, once at least two editions are live (it stands next to
 *   hreflang, so a site whose other languages are all hidden keeps the
 *   archive tags it has without SiteChorus), unless the SEO plugin prints
 *   one; WordPress prints it on single posts and pages, and none is
 *   printed on pages SiteChorus keeps out of search engines (WordPress's
 *   included). A page the site serves from its own rewrite rules gets its
 *   own address the same way: printed here, or given to WordPress when a
 *   page of the site carries it. Content that is not translated names its
 *   address in the main language, on single posts too (`SharedContent`);
 * - `og:locale` and one `og:locale:alternate` per indexable version, on
 *   indexable pages that take part in hreflang on sites with more than one
 *   live edition, unless the SEO plugin prints Open Graph locales;
 * - `noindex, follow` on stand-ins, archives without content of their own
 *   and pages of a hidden edition seen by people who can translate.
 */
final class HeadTags {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_head', array( self::class, 'content_language' ), 1, 0 );
		add_action( 'wp_head', array( self::class, 'alternates' ), 10, 0 );
		add_filter( 'wp_robots', array( self::class, 'robots' ), 20, 1 );
		add_filter( 'get_canonical_url', array( self::class, 'singular_canonical' ), 10, 2 );
	}

	/**
	 * Print `content-language` with the edition's language tag.
	 */
	public static function content_language(): void {
		if ( ! RequestContext::is_front() ) {
			return;
		}

		echo '<meta http-equiv="content-language" content="' . esc_attr( CurrentRequest::edition()->language ) . '" />' . "\n";
	}

	/**
	 * Print the canonical address, the hreflang links and the Open Graph locales.
	 */
	public static function alternates(): void {
		if ( ! RequestContext::is_front() ) {
			return;
		}

		$page    = Alternates::current();
		$adapter = Indexability::adapter();

		$canonical = $page->canonical();

		if ( null !== $canonical && in_array( $page->type, RequestType::OWN_CANONICAL, true ) && ! is_singular() && ! $adapter->prints_canonical() && PluginOutput::live_editions() >= 2 ) {
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
		}

		$set = $page->hreflang();

		foreach ( $set as $version ) {
			echo '<link rel="alternate" hreflang="' . esc_attr( $version->hreflang() ) . '" href="' . esc_url( $version->url ) . '" />' . "\n";
		}

		$x_default = $page->x_default();

		if ( null !== $x_default ) {
			echo '<link rel="alternate" hreflang="x-default" href="' . esc_url( $x_default->url ) . '" />' . "\n";
		}

		if ( ! $adapter->prints_open_graph() ) {
			foreach ( PluginOutput::open_graph_locales() as $index => $locale ) {
				echo '<meta property="' . ( 0 === $index ? 'og:locale' : 'og:locale:alternate' ) . '" content="' . esc_attr( $locale ) . '" />' . "\n";
			}
		}
	}

	/**
	 * Ask search engines not to index stand-ins, archives without content of
	 * their own and pages of a hidden edition, and to follow their links.
	 * Indexable pages are never changed.
	 *
	 * @param mixed $robots Robots directives.
	 * @return mixed
	 */
	public static function robots( mixed $robots ): mixed {
		// An SEO plugin prints the robots tag; its adapter adds SiteChorus's `noindex` there, so it is printed once.
		if ( ! is_array( $robots ) || ! RequestContext::is_front() || null !== SeoPlugins::active() ) {
			return $robots;
		}

		if ( Alternates::current()->verdict->asks_noindex() ) {
			$robots['noindex'] = true;

			if ( empty( $robots['nofollow'] ) ) {
				$robots['follow'] = true;
			}
		}

		return $robots;
	}

	/**
	 * WordPress's canonical address of the page's own post, removed on pages
	 * SiteChorus keeps out of search engines, such as another edition's front
	 * page standing in at this edition's home, whose own address is in that
	 * other edition. A page that only carries one of the site's own routes
	 * has the route's address, none when the route is kept out. A post of a
	 * type that is not translated has its address in the main language, with
	 * the part and the comment page WordPress adds.
	 *
	 * @param mixed $url  Canonical address.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public static function singular_canonical( mixed $url, mixed $post ): mixed {
		if ( ! is_string( $url ) || ! $post instanceof WP_Post || ! RequestContext::is_front() || get_queried_object_id() !== (int) $post->ID || ! is_singular() ) {
			return $url;
		}

		$page = Alternates::current();

		if ( RequestType::ROUTE === $page->type ) {
			return (string) $page->canonical();
		}

		if ( $page->verdict->asks_noindex() ) {
			return '';
		}

		return null === $page->listed_at ? $url : SharedContent::address( $url );
	}
}
