<?php
/**
 * Edition-aware links.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Menus\MenuRendering;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Posts, pages, custom post types and terms always link to their own
 * edition, in every context: front end, admin and REST responses. Market
 * pages and market term archives are the only exceptions: while a market
 * language is served, or code has switched to it, a post or term archive it
 * shows from another language links its market address, its own path under
 * the market language's address (`Markets\MarketPages`,
 * `Markets\MarketTerms`). `EditionUrls::post_in()` and `term_in()` build an
 * address in a named edition without regard to the context. Other
 * front-end links (archives, feeds, search, pagination, author pages) follow
 * the request edition: `home_url` carries it with pretty permalinks
 * (`Router`), and these filters add the `edition` argument with plain
 * permalinks, where `home_url` carries it only for the home page itself.
 */
final class Links {

	/**
	 * Link filters that follow the request edition with plain permalinks.
	 */
	public const REQUEST_EDITION_FILTERS = array(
		'year_link',
		'month_link',
		'day_link',
		'feed_link',
		'search_link',
		'search_feed_link',
		'author_link',
		'author_feed_link',
		'post_type_archive_link',
		'post_type_archive_feed_link',
		'get_pagenum_link',
		'post_comments_feed_link',
		'category_feed_link',
		'tag_feed_link',
		'taxonomy_feed_link',
	);

	/**
	 * The edition `EditionUrls::post_in()` asks a post's link to be made in,
	 * whatever the context; null otherwise.
	 *
	 * @var Edition|null
	 */
	private static ?Edition $address_in = null;

	/**
	 * The edition `EditionUrls::term_in()` asks a term's link to be made in;
	 * null otherwise. Apart from the posts', so a term link made while a
	 * post's address is built stays what it is.
	 *
	 * @var Edition|null
	 */
	private static ?Edition $term_address_in = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'post_link', array( self::class, 'post_link' ), 10, 2 );
		add_filter( 'post_type_link', array( self::class, 'post_link' ), 10, 2 );
		add_filter( 'page_link', array( self::class, 'page_link' ), 10, 2 );
		add_filter( 'term_link', array( self::class, 'term_link' ), 10, 2 );

		foreach ( self::REQUEST_EDITION_FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'request_edition_link' ), 10, 1 );
		}

		foreach ( array( 'feed_links_extra_show_category_feed', 'feed_links_extra_show_tag_feed', 'feed_links_extra_show_tax_feed' ) as $filter ) {
			add_filter( $filter, array( self::class, 'shows_term_feed' ), 10, 1 );
		}

		add_filter( 'get_search_form', array( self::class, 'search_form' ), 10, 1 );
		add_filter( 'render_block_core/search', array( self::class, 'search_form' ), 10, 1 );
		add_filter( 'get_terms', array( self::class, 'prime_term_editions' ), 10, 1 );
		add_filter( 'wp_get_nav_menu_object', array( self::class, 'prime_menu_editions' ), 10, 1 );
	}

	/**
	 * Link of a post or custom post type entry.
	 *
	 * @param mixed $url  Link.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public static function post_link( mixed $url, mixed $post ): mixed {
		if ( ! is_string( $url ) || ! $post instanceof WP_Post ) {
			return $url;
		}

		$edition = ( new ObjectEditions() )->of_post( $post );

		if ( null === $edition ) {
			return $url;
		}

		$urls = EditionUrls::current();

		return $urls->localize( $url, self::edition_for( $post, $edition, $urls ) );
	}

	/**
	 * Make a post's link in an edition, whatever the request: its own path
	 * under that edition's address, with its translated bases.
	 *
	 * @param Edition  $edition Edition.
	 * @param callable $build   Builds the link (`get_permalink()`).
	 * @phpstan-param callable():string $build
	 * @return string
	 */
	public static function made_in( Edition $edition, callable $build ): string {
		$previous         = self::$address_in;
		self::$address_in = $edition;

		try {
			return $build();
		} finally {
			self::$address_in = $previous;
		}
	}

	/**
	 * Make a term's link in an edition, whatever the request, as `made_in()`
	 * does for posts.
	 *
	 * @param Edition  $edition Edition.
	 * @param callable $build   Builds the link (`get_term_link()`).
	 * @phpstan-param callable():string $build
	 * @return string
	 */
	public static function term_made_in( Edition $edition, callable $build ): string {
		$previous              = self::$term_address_in;
		self::$term_address_in = $edition;

		try {
			return $build();
		} finally {
			self::$term_address_in = $previous;
		}
	}

	/**
	 * The edition a post links in: the one `made_in()` names, else the
	 * request's market language when the post is a market page there, else
	 * its own.
	 *
	 * @param WP_Post     $post    Post.
	 * @param string      $edition The post's own edition ID.
	 * @param EditionUrls $urls    Addresses.
	 * @return Edition
	 */
	private static function edition_for( WP_Post $post, string $edition, EditionUrls $urls ): Edition {
		if ( null !== self::$address_in ) {
			return self::$address_in;
		}

		$current = CurrentRequest::edition();

		if ( $current->id !== $edition && MarketPages::uses_market_pages( $current, $urls->document() ) && ( new MarketPages() )->is_shown( $post, $current, self::view() ) ) {
			return $current;
		}

		return $urls->edition( $edition );
	}

	/**
	 * Link of a page. The static front page of an edition links to that
	 * edition's home.
	 *
	 * @param mixed $url     Link.
	 * @param mixed $post_id Page ID.
	 * @return mixed
	 */
	public static function page_link( mixed $url, mixed $post_id ): mixed {
		$page = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;

		if ( ! is_string( $url ) || ! $page instanceof WP_Post ) {
			return $url;
		}

		$edition = ( new ObjectEditions() )->of_post( $page );

		if ( null === $edition ) {
			return $url;
		}

		$urls   = EditionUrls::current();
		$target = self::edition_for( $page, $edition, $urls );

		// A front page shown in a market language is that language's home.
		if ( FrontPages::front_page_of( $edition ) === (int) $page->ID && ! str_contains( $url, '%pagename%' ) ) {
			return $urls->home( $target );
		}

		return $urls->localize( $url, $target );
	}

	/**
	 * Link of a term's archive: in the edition `term_made_in()` names, else
	 * in the request's market language when it shows the archive, else in
	 * the term's own.
	 *
	 * @param mixed $url  Link.
	 * @param mixed $term Term.
	 * @return mixed
	 */
	public static function term_link( mixed $url, mixed $term ): mixed {
		if ( ! is_string( $url ) || ! $term instanceof WP_Term ) {
			return $url;
		}

		$edition = ( new ObjectEditions() )->of_term( $term );

		if ( null === $edition ) {
			return $url;
		}

		$urls = EditionUrls::current();

		if ( null !== self::$term_address_in ) {
			return $urls->localize( $url, self::$term_address_in );
		}

		$current = CurrentRequest::edition();

		if ( $current->id !== $edition && MarketPages::uses_market_pages( $current, $urls->document() ) && ( new MarketTerms() )->is_shown( $term, $current, self::view() ) ) {
			return $urls->localize( $url, $current );
		}

		return $urls->localize( $url, $urls->edition( $edition ) );
	}

	/**
	 * Whose view a market address follows: in a sitemap the visitors' one,
	 * as the sitemap's query does, so someone who may see hidden languages
	 * reads the same entries; elsewhere the viewer's.
	 *
	 * @return bool|null True to skip hidden languages, null for the viewer's view.
	 */
	private static function view(): ?bool {
		return RequestContext::serves_sitemap() ? true : null;
	}

	/**
	 * Whether the head names the feed of the term archive being served: not
	 * on a market term archive without posts of the market's own, whose feed
	 * would be empty, as feeds list only a language's own posts. Reads the
	 * archive's posts, whose languages WordPress loaded with them.
	 *
	 * @param mixed $show Whether WordPress names it.
	 * @return mixed
	 */
	public static function shows_term_feed( mixed $show ): mixed {
		global $wp_the_query;

		if ( true !== $show || ! $wp_the_query instanceof WP_Query || ! ( $wp_the_query->is_category() || $wp_the_query->is_tag() || $wp_the_query->is_tax() ) ) {
			return $show;
		}

		$term    = $wp_the_query->get_queried_object();
		$current = CurrentRequest::edition();
		$objects = new ObjectEditions();

		if ( ! $term instanceof WP_Term || ! MarketPages::uses_market_pages( $current, EditionUrls::current()->document() ) || $objects->of_term( $term ) === $current->id || ! ( new MarketTerms() )->is_shown( $term, $current ) ) {
			return $show;
		}

		foreach ( $wp_the_query->posts as $post ) {
			if ( $post instanceof WP_Post && $objects->of_post( $post ) === $current->id ) {
				return $show;
			}
		}

		return false;
	}

	/**
	 * A front-end link that follows the request edition, with plain permalinks.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function request_edition_link( mixed $url ): mixed {
		if ( ! is_string( $url ) || ! RequestContext::is_front() ) {
			return $url;
		}

		$urls = EditionUrls::current();

		if ( $urls->is_pretty() ) {
			return $url;
		}

		return $urls->localize( $url, CurrentRequest::edition() );
	}

	/**
	 * With plain permalinks, a search form sends the request edition along,
	 * because browsers drop the arguments of a form's address.
	 *
	 * @param mixed $html Form markup.
	 * @return mixed
	 */
	public static function search_form( mixed $html ): mixed {
		if ( ! is_string( $html ) || ! RequestContext::is_front() ) {
			return $html;
		}

		$urls    = EditionUrls::current();
		$edition = CurrentRequest::edition();

		if ( $urls->is_pretty() || $urls->is_at_site_address( $edition ) || 'prefix' !== $edition->address->mode ) {
			return $html;
		}

		$field = '<input type="hidden" name="' . esc_attr( EditionUrls::ARG ) . '" value="' . esc_attr( $edition->id ) . '" />';
		$end   = strripos( $html, '</form>' );

		return false === $end ? $html : substr_replace( $html, $field, $end, 0 );
	}

	/**
	 * Load the editions of the posts a menu links to in one query, before
	 * WordPress makes the menu's links one by one. Once per menu and request.
	 *
	 * @param mixed $menu Menu term.
	 * @return mixed
	 */
	public static function prime_menu_editions( mixed $menu ): mixed {
		if ( $menu instanceof WP_Term && RequestContext::is_front() && ! MenuRendering::handled( (int) $menu->term_taxonomy_id ) ) {
			( new EditionTerms() )->prime_menu_items( (int) $menu->term_taxonomy_id );
		}

		return $menu;
	}

	/**
	 * Load the editions of listed terms in one query before their links are made.
	 *
	 * @param mixed $terms Terms found.
	 * @return mixed
	 */
	public static function prime_term_editions( mixed $terms ): mixed {
		if ( is_array( $terms ) && count( $terms ) > 1 ) {
			( new ObjectEditions() )->prime_terms( array_values( array_filter( $terms, static fn ( $term ): bool => $term instanceof WP_Term ) ) );
		}

		return $terms;
	}
}
