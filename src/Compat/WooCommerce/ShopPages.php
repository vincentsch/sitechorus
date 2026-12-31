<?php
/**
 * WooCommerce's own pages in the visitor's language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\WooCommerce;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\Router;
use SiteChorus\Seo\SharedContent;
use WP_Post;

/**
 * Answers WooCommerce with the translated cart, checkout, account, shop,
 * terms, refund and privacy pages.
 *
 * WooCommerce keeps the ID of each of these pages in an option and asks for
 * it through a filter, both to link the page and to know that it serves
 * it: a checkout page it does not know is linked from nowhere, may be
 * cached, and does not send visitors with an empty cart back. In every
 * language but the main one the filters answer with the page of the
 * request's language, or the page that stands in for it there; without
 * either, WooCommerce keeps its own page and the visitor continues in the
 * main language.
 *
 * The shop page is the title and the introduction of the product archive.
 * WooCommerce, the themes and the SEO plugins count on the page's link
 * being the archive's, which is so in the main language, where the archive
 * gets its address word from the page. A translation has a word of its own,
 * while the archive has one address per language (`Routing\Bases`), so its
 * link is the archive's address there, and its own address leads there. The
 * archive's word is read on `init`; that answer stays the stored page, so
 * the addresses are the same whatever language a request is in.
 *
 * Without WooCommerce this is one callback on an action that never runs.
 * With it, a page in another language asks the database once for the groups
 * of all these pages, and a page in the main language only when it links
 * pages of other languages, for the shop page's group.
 */
final class ShopPages {

	/**
	 * The action WooCommerce runs once it is loaded.
	 */
	public const ACTION = 'woocommerce_init';

	/**
	 * The option with the ID of the shop page.
	 */
	private const SHOP = 'woocommerce_shop_page_id';

	/**
	 * The pages WooCommerce asks for by name, besides the shop.
	 */
	private const PAGES = array( 'cart', 'checkout', 'myaccount', 'terms', 'refund_returns' );

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::ACTION, array( self::class, 'start' ), 10, 0 );
	}

	/**
	 * Register the filters once WooCommerce runs.
	 */
	public static function start(): void {
		foreach ( self::PAGES as $page ) {
			add_filter( 'woocommerce_get_' . $page . '_page_id', array( self::class, 'page_id' ), 10, 1 );
		}

		add_filter( 'woocommerce_privacy_policy_page_id', array( self::class, 'page_id' ), 10, 1 );
		add_filter( 'woocommerce_get_shop_page_id', array( self::class, 'shop_page_id' ), 10, 1 );
		add_filter( 'woocommerce_get_shop_page_permalink', array( self::class, 'shop_link' ), 10, 1 );
		// After `Links::page_link()`, which gives the page its language's address.
		add_filter( 'page_link', array( self::class, 'page_link' ), 20, 2 );
		add_filter( 'post_type_link', array( self::class, 'product_link' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'open_shop' ), 10, 0 );
	}

	/**
	 * A page in the request's language.
	 *
	 * @param mixed $page_id Stored page ID.
	 * @return mixed
	 */
	public static function page_id( mixed $page_id ): mixed {
		$edition = self::edition();

		if ( null === $edition || ! is_numeric( $page_id ) || (int) $page_id <= 0 ) {
			return $page_id;
		}

		self::prime( $edition );
		$shown = FrontPages::shown_page( (int) $page_id, $edition->id );

		return 0 === $shown ? $page_id : $shown;
	}

	/**
	 * The shop page in the request's language, once the request's address is
	 * read.
	 *
	 * @param mixed $page_id Stored page ID.
	 * @return mixed
	 */
	public static function shop_page_id( mixed $page_id ): mixed {
		return did_action( 'parse_request' ) > 0 ? self::page_id( $page_id ) : $page_id;
	}

	/**
	 * The link to the shop: the product archive in the request's language,
	 * also where the shop page is not translated, except where the shop is
	 * the front page.
	 *
	 * @param mixed $link Link WooCommerce made of the shop page.
	 * @return mixed
	 */
	public static function shop_link( mixed $link ): mixed {
		$archive = null === self::edition() || self::is_front_page() ? false : get_post_type_archive_link( 'product' );

		return is_string( $archive ) ? $archive : $link;
	}

	/**
	 * The link of a language's shop page: the product archive there.
	 *
	 * @param mixed $link    Link.
	 * @param mixed $page_id Page ID.
	 * @return mixed
	 */
	public static function page_link( mixed $link, mixed $page_id ): mixed {
		$page    = is_string( $link ) && is_numeric( $page_id ) && ! str_contains( $link, '%pagename%' ) ? get_post( (int) $page_id ) : null;
		$edition = $page instanceof WP_Post ? ( new ObjectEditions() )->of_post( $page ) : null;

		if ( null === $edition || self::shop_page_in( $edition ) !== (int) $page->ID ) {
			return $link;
		}

		$archive = get_post_type_archive_link( 'product' );
		$urls    = EditionUrls::current();

		// A market language shows the page at its own address.
		return is_string( $archive ) && $urls->is_pretty() ? BaseLinks::same_address_in( $archive, $urls->served_in( $link ) ?? $urls->edition( $edition ) ) : $link;
	}

	/**
	 * The link of a product that is not translated, in a REST request under
	 * a language's address: the product in that language, as on its pages.
	 * The cart and checkout blocks get what is in the cart this way.
	 *
	 * @param mixed $link    Link.
	 * @param mixed $product Post.
	 * @return mixed
	 */
	public static function product_link( mixed $link, mixed $product ): mixed {
		if ( ! is_string( $link ) || ! $product instanceof WP_Post || 'product' !== $product->post_type || ! RequestContext::is_rest() ) {
			return $link;
		}

		$edition = self::edition();

		return null !== $edition && SharedContent::is_post_type( 'product' ) ? BaseLinks::same_address_in( $link, $edition ) : $link;
	}

	/**
	 * The page that gives the product archive its title and introduction in
	 * a language besides the main one: the shop page's translation, or the
	 * page a market language shows. 0 without WooCommerce, in the main
	 * language, where the language has no such page, and where the shop is
	 * the front page.
	 *
	 * @param string $edition Language ID.
	 * @return int
	 */
	public static function shop_page_in( string $edition ): int {
		if ( 0 === did_action( self::ACTION ) || EditionUrls::current()->document()->is_main( $edition ) || self::is_front_page() ) {
			return 0;
		}

		return FrontPages::shown_page( (int) get_option( self::SHOP ), $edition );
	}

	/**
	 * Lead visitors from the shop page's own address in a language to the
	 * product archive there, as WooCommerce does with plain permalinks. The
	 * query stays, for campaign tags. Temporary, because the page can stop
	 * being the shop page.
	 */
	public static function open_shop(): void {
		$edition = is_page() && ! is_post_type_archive() ? self::edition() : null;
		$archive = null === $edition || self::shop_page_in( $edition->id ) !== get_queried_object_id() ? false : get_post_type_archive_link( 'product' );

		if ( ! is_string( $archive ) || ! EditionUrls::current()->is_pretty() ) {
			return;
		}

		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$query = explode( '?', $uri, 2 )[1] ?? '';

		// Never to the address that was asked for.
		if ( trim( EditionUrls::path_of( $archive ), '/' ) !== trim( EditionUrls::path_of( $uri ), '/' ) ) {
			Router::redirect( $archive . ( '' === $query ? '' : '?' . $query ), 302 );
		}
	}

	/**
	 * The request's language, or null where WooCommerce keeps its own pages:
	 * in the main language, the admin and background work.
	 *
	 * @return Edition|null
	 */
	private static function edition(): ?Edition {
		if ( ! RequestContext::has_request_edition() ) {
			return null;
		}

		$edition = CurrentRequest::edition();

		return EditionUrls::current()->document()->is_main( $edition->id ) ? null : $edition;
	}

	/**
	 * Whether the stored shop page is the stored front page.
	 *
	 * @return bool
	 */
	private static function is_front_page(): bool {
		return 'page' === FrontPages::stored( 'show_on_front' ) && (int) FrontPages::stored( 'page_on_front' ) === (int) get_option( self::SHOP );
	}

	/**
	 * Load the groups of all these pages together, because WooCommerce asks
	 * for most of them on every page. Groups already loaded cost nothing.
	 *
	 * @param Edition $edition The request's language.
	 */
	private static function prime( Edition $edition ): void {
		$ids = array( (int) get_option( 'wp_page_for_privacy_policy' ) );

		foreach ( array( 'shop', ...self::PAGES ) as $page ) {
			$ids[] = (int) get_option( 'woocommerce_' . $page . '_page_id' );
		}

		$ids = array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
		( new Counterparts() )->of( array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $ids ) );

		// The rule for market pages reads the posts too.
		if ( MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) ) {
			_prime_post_caches( $ids, false, false );
		}
	}
}
