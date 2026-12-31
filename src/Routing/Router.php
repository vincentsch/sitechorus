<?php
/**
 * Edition-aware request handling.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Serves each edition at its own address:
 *
 * - the request edition is detected when the plugin loads;
 * - on the front end, `home_url` carries the request edition's prefix or
 *   domain. While WordPress parses a request that came in under a prefix,
 *   the home address therefore ends in that prefix, and WordPress removes
 *   it from the path before matching its rewrite rules, which serve every
 *   edition without duplicated rules. Admin, cron and REST internals keep
 *   the real home address;
 * - while WordPress parses the request, an edition's translated bases are
 *   mapped back to the main ones (`BaseRequests`);
 * - a singular post or a term archive requested under another edition's
 *   address gets a 301 to the object's own address, and a request that
 *   used a main base the edition translates, or an earlier base, a 301 to
 *   the address with the current bases. A page that only carries one of the
 *   site's own routes (`OwnRoutes`) stays where it was asked for;
 * - with no edition at the site's own address, the bare home address gets
 *   a 302 to the main edition's home;
 * - hidden editions are a 404 for anyone who may not see them: their
 *   prefix or domain, and every object in them. WordPress's own redirects
 *   never point such visitors to a hidden address.
 */
final class Router {

	/**
	 * Whether WordPress is parsing the request right now.
	 *
	 * @var bool
	 */
	private static bool $parsing = false;

	/**
	 * Whether SiteChorus answered this request with a 404.
	 *
	 * @var bool
	 */
	private static bool $not_found = false;

	/**
	 * Register hooks and detect the request edition.
	 */
	public static function register_hooks(): void {
		CurrentRequest::detect_from_server();

		add_filter( 'home_url', array( self::class, 'filter_home_url' ), 10, 4 );
		add_filter( 'do_parse_request', array( self::class, 'start_parsing' ), PHP_INT_MAX, 1 );
		add_filter( 'request', array( self::class, 'finish_parsing' ), -1000, 1 );
		add_action( 'template_redirect', array( self::class, 'check_address' ), 1, 0 );
		add_filter( 'redirect_canonical', array( self::class, 'guard_redirect' ), 10, 1 );
		add_filter( 'old_slug_redirect_url', array( self::class, 'guard_redirect' ), 10, 1 );
		add_filter( 'allowed_redirect_hosts', array( self::class, 'allow_edition_domains' ), 10, 1 );
		add_action( 'add_option_' . EditionsStore::OPTION, array( CurrentRequest::class, 'forget' ), 10, 0 );
		add_action( 'update_option_' . EditionsStore::OPTION, array( CurrentRequest::class, 'forget' ), 10, 0 );
	}

	/**
	 * Give the home address the request edition's prefix or domain on the front end.
	 *
	 * @param mixed    $url     Home address with path.
	 * @param mixed    $path    Path that was asked for.
	 * @param mixed    $scheme  Scheme that was asked for.
	 * @param int|null $blog_id Site ID, or null for the current site.
	 * @return mixed
	 */
	public static function filter_home_url( mixed $url, mixed $path = '', mixed $scheme = null, mixed $blog_id = null ): mixed {
		if ( ! is_string( $url ) || ( null !== $blog_id && get_current_blog_id() !== (int) $blog_id ) || ( is_multisite() && ms_is_switched() ) ) {
			return $url;
		}

		if ( ! RequestContext::is_front() ) {
			return $url;
		}

		if ( self::$parsing && ( ! CurrentRequest::request()->matched_address() || CurrentRequest::is_blocked() ) ) {
			return $url;
		}

		$edition = CurrentRequest::edition();
		$urls    = EditionUrls::current();

		if ( $urls->is_at_site_address( $edition ) ) {
			return $url;
		}

		// Plain permalinks: only the home page link itself carries the edition
		// argument; code that adds paths or arguments to the home address keeps
		// working, and the link filters add the argument to finished links.
		if ( ! $urls->is_pretty() && EditionAddress::PREFIX === $edition->address->mode && '/' !== $path ) {
			return $url;
		}

		return $urls->localize( $url, $edition );
	}

	/**
	 * WordPress starts parsing the request.
	 *
	 * @param mixed $parse Whether WordPress parses the request.
	 * @return mixed
	 */
	public static function start_parsing( mixed $parse ): mixed {
		if ( $parse ) {
			self::$parsing = true;
			BaseRequests::start();
			PrefixedRewriteRules::parsing( true );
		}

		return $parse;
	}

	/**
	 * WordPress has parsed the request. A request under a hidden edition's
	 * address the user may not see becomes a 404.
	 *
	 * @param mixed $query_vars Query variables.
	 * @return mixed
	 */
	public static function finish_parsing( mixed $query_vars ): mixed {
		self::$parsing = false;
		BaseRequests::finish();
		PrefixedRewriteRules::parsing( false );

		if ( RequestContext::is_front() && CurrentRequest::is_blocked() ) {
			return array( 'error' => '404' );
		}

		return $query_vars;
	}

	/**
	 * Check that the request is served at the right address.
	 */
	public static function check_address(): void {
		self::$not_found = false;

		if ( ! RequestContext::is_front() || is_404() ) {
			return;
		}

		list( $status, $target ) = self::answer();

		if ( 404 === $status ) {
			self::not_found();
		} elseif ( 0 !== $status ) {
			self::redirect( $target, $status );
		}
	}

	/**
	 * How the front-end page WordPress found is answered: `[0, '']` when it
	 * is served as it is, `[404, '']` when SiteChorus answers it with a 404,
	 * or a redirect status with its target. The bare home address first:
	 * with a static front page it resolves to a page, which must not get the
	 * permanent redirect instead.
	 *
	 * @return array{0:int,1:string}
	 */
	public static function answer(): array {
		$bare = self::bare_address_target();

		if ( null !== $bare ) {
			return array( 302, $bare );
		}

		$queried = get_queried_object();
		$objects = new ObjectEditions();
		$urls    = EditionUrls::current();
		$edition = null;
		$target  = '';

		if ( is_singular() && $queried instanceof WP_Post ) {
			$edition = $objects->of_post( $queried );
			$target  = null === $edition ? '' : (string) get_permalink( $queried );
		} elseif ( ( is_category() || is_tag() || is_tax() ) && $queried instanceof WP_Term ) {
			$edition = $objects->of_term( $queried );
			$link    = null === $edition ? '' : get_term_link( $queried );
			$target  = is_string( $link ) ? $link : '';
		}

		if ( null !== $edition ) {
			$object_edition = $urls->edition( $edition );

			if ( self::is_hidden_from_user( $object_edition ) ) {
				return array( 404, '' );
			}

			if ( $queried instanceof WP_Post && 'page' === $queried->post_type && FrontPages::is_missing_posts_page( $queried, CurrentRequest::edition()->id ) ) {
				return array( 404, '' );
			}

			// Another edition's front page standing in at this edition's home stays there.
			$stand_in = $queried instanceof WP_Post && is_front_page() && FrontPages::is_stand_in( $queried, CurrentRequest::edition()->id );
			// So does a market page or market term archive at its market address: it links there while the market language is served.
			$market_page = $queried instanceof WP_Post || $queried instanceof WP_Term ? self::is_market_page( $queried ) : false;

			if ( '' !== $target && ! $stand_in && ! $market_page && ! is_preview() && ! is_feed() && ! is_embed() && ! self::is_served_at_address_of( $object_edition ) && ! self::is_own_route() ) {
				// A market address whose post or term gave way to another version leads to that version, never out of the market; an address a post here had before it got its own slug leads to that post.
				$instead = self::version_instead_of( $queried ) ?? self::renamed_here( $queried );

				return array( null === $instead && $queried instanceof WP_Term && self::is_empty_market_archive( $queried ) ? 302 : 301, $instead ?? $target );
			}
		}//end if

		$bases = BaseRequests::redirect_target();

		if ( '' !== $bases && ! is_preview() && self::is_read_request() ) {
			return array( 301, $bases );
		}

		return array( 0, '' );
	}

	/**
	 * Whether the site serves this page from its own rewrite rules: a page
	 * that only carries it, perhaps one of another edition, does not take
	 * the visitor to its own address.
	 *
	 * @return bool
	 */
	private static function is_own_route(): bool {
		global $wp_the_query;

		return $wp_the_query instanceof WP_Query && null !== OwnRoutes::page( $wp_the_query );
	}

	/**
	 * Whether a post or term archive is shown as a market page in the market
	 * language this request is served in, so it is served at its market
	 * address instead of being sent to its own.
	 *
	 * @param WP_Post|WP_Term $queried Queried post or term.
	 * @return bool
	 */
	private static function is_market_page( WP_Post|WP_Term $queried ): bool {
		$current = CurrentRequest::edition();

		if ( ! MarketPages::uses_market_pages( $current, EditionUrls::current()->document() ) ) {
			return false;
		}

		return $queried instanceof WP_Post ? ( new MarketPages() )->is_shown( $queried, $current ) : ( new MarketTerms() )->is_shown( $queried, $current );
	}

	/**
	 * Whether a term's archive at a market address only has nothing to show
	 * there yet (`MarketReasons::NOTHING`, with its taxonomy chosen). The
	 * address answers itself once a post of it is shown there, so for now it
	 * leads to the term's own address with a temporary redirect, which
	 * browsers and search engines do not keep. The other reasons last and
	 * keep the permanent one. Reads the answers the request found already.
	 *
	 * @param WP_Term $term Queried term.
	 * @return bool
	 */
	private static function is_empty_market_archive( WP_Term $term ): bool {
		$current  = CurrentRequest::edition();
		$document = EditionUrls::current()->document();

		return MarketPages::uses_market_pages( $current, $document ) && MarketReasons::NOTHING === ( new MarketTerms() )->reason( $term, $current, $document );
	}

	/**
	 * The address of the version that took the place of a post or term the
	 * market language showed at the requested address, or null when there is
	 * none, or it has that same address, which would lead to itself.
	 *
	 * @param mixed $queried Queried object.
	 * @return string|null
	 */
	private static function version_instead_of( mixed $queried ): ?string {
		$urls    = EditionUrls::current();
		$current = CurrentRequest::edition();

		if ( $queried instanceof WP_Post ) {
			$instead = ( new MarketPages() )->shown_instead_of( $queried, $current );
			$version = null === $instead ? '' : (string) get_permalink( $instead );

			return '' === $version || $urls->post_in( $queried, $current ) === $version ? null : $version;
		}

		$instead = $queried instanceof WP_Term ? ( new MarketTerms() )->shown_instead_of( $queried, $current ) : null;
		$version = null === $instead ? '' : $urls->term_in( $instead, $current );

		return '' === $version || ! $queried instanceof WP_Term || $urls->term_in( $queried, $current ) === $version ? null : $version;
	}

	/**
	 * The address of a post of the language this request is served in that
	 * had the requested slug before, or null: a translation often starts
	 * with its original's slug and gets its own later. WordPress then finds
	 * the original at the old address, and no 404 leads to the translation.
	 *
	 * @param mixed $queried Queried object, one of another language.
	 * @return string|null
	 */
	private static function renamed_here( mixed $queried ): ?string {
		if ( ! $queried instanceof WP_Post ) {
			return null;
		}

		$id = OldSlugs::post_with_old_slug( (string) get_query_var( 'name' ), $queried->post_type, CurrentRequest::edition()->id, (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ), (int) get_query_var( 'day' ) );

		return $id > 0 && is_post_publicly_viewable( $id ) ? (string) get_permalink( $id ) : null;
	}

	/**
	 * Whether the request only reads (GET or HEAD), so a redirect is safe.
	 *
	 * @return bool
	 */
	public static function is_read_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		return in_array( $method, array( 'GET', 'HEAD' ), true );
	}

	/**
	 * Keep WordPress's own redirects (canonical addresses, guessed addresses
	 * for a 404, old slugs) away from hidden editions for users who may not
	 * see them.
	 *
	 * @param mixed $url Redirect target.
	 * @return mixed
	 */
	public static function guard_redirect( mixed $url ): mixed {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		// No guessed address replaces a 404 SiteChorus decided on.
		if ( self::$not_found || CurrentRequest::is_blocked() ) {
			return false;
		}

		$edition = EditionUrls::current()->edition_of( $url );

		return null !== $edition && self::is_hidden_from_user( $edition ) ? false : $url;
	}

	/**
	 * Allow redirects to edition domains and, from them, back to the site's
	 * own host (WordPress only allows the host of the filtered home address).
	 *
	 * @param mixed $hosts Allowed hosts.
	 * @return mixed
	 */
	public static function allow_edition_domains( mixed $hosts ): mixed {
		if ( ! is_array( $hosts ) ) {
			return $hosts;
		}

		$urls      = EditionUrls::current();
		$site_host = wp_parse_url( $urls->site_home(), PHP_URL_HOST );

		if ( is_string( $site_host ) ) {
			$hosts[] = $site_host;
		}

		foreach ( $urls->document()->all() as $edition ) {
			if ( EditionAddress::DOMAIN === $edition->address->mode && null !== $edition->address->domain ) {
				$hosts[] = $edition->address->domain;
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether the request came in at an edition's own address: its domain,
	 * its prefix, or the site's own address for the main edition at the root.
	 * With plain permalinks a prefix edition's address is the site address
	 * with its `edition` argument.
	 *
	 * @param Edition $edition Edition the object belongs to.
	 * @return bool
	 */
	private static function is_served_at_address_of( Edition $edition ): bool {
		$request = CurrentRequest::request();

		if ( CurrentRequest::edition()->id !== $edition->id ) {
			return false;
		}

		return match ( $edition->address->mode ) {
			EditionAddress::DOMAIN => RequestEdition::DOMAIN === $request->source,
			EditionAddress::PREFIX => ! EditionUrls::current()->is_pretty() || RequestEdition::PREFIX === $request->source,
			default                => true,
		};
	}

	/**
	 * With no edition at the site's own address, the bare home address goes
	 * to the main edition's home, query string kept. Temporary, because it
	 * follows the address settings. Null when the request is not for the
	 * bare home address or the main edition is at the site's own address.
	 *
	 * @return string|null
	 */
	private static function bare_address_target(): ?string {
		$request = CurrentRequest::request();

		if ( RequestEdition::MAIN !== $request->source || ! $request->at_home || ! ( is_home() || is_front_page() ) ) {
			return null;
		}

		$urls = EditionUrls::current();
		$main = $urls->document()->main();

		if ( $urls->is_at_site_address( $main ) ) {
			return null;
		}

		$target = $urls->home( $main );
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$query  = explode( '?', $uri, 2 )[1] ?? '';

		return set_url_scheme( $target ) . ( '' === $query ? '' : ( str_contains( $target, '?' ) ? '&' : '?' ) . $query );
	}

	/**
	 * Whether an edition is hidden and the current user may not see it.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	private static function is_hidden_from_user( Edition $edition ): bool {
		return ! $edition->is_live() && ! EditionUrls::current()->document()->is_main( $edition->id ) && ! RequestContext::can_see_hidden();
	}

	/**
	 * Answer the request with WordPress's 404 page.
	 */
	private static function not_found(): void {
		global $wp_query;

		self::$not_found = true;
		$wp_query->set_404();

		if ( ! headers_sent() ) {
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string $target Address.
	 * @param int    $status HTTP status.
	 */
	public static function redirect( string $target, int $status ): void {
		if ( wp_safe_redirect( $target, $status, 'SiteChorus' ) ) {
			exit;
		}
	}
}
