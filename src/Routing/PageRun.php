<?php
/**
 * Serving a front-end address inside another request.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Editions\EditionContext;
use WP;
use WP_Query;

/**
 * Serves a front-end address of this site inside the current request (a
 * REST request or a WP-CLI command), without an HTTP request, so the API
 * can report what that page tells search engines: the address's edition is
 * detected, WordPress parses it and runs its main query, and SiteChorus
 * decides as on the page itself whether it answers, redirects or is a 404.
 * Nothing is rendered and no template is loaded. Everything the run
 * changed (the request globals, the main query, the request edition and
 * SiteChorus's memory of the page) is put back afterwards.
 */
final class PageRun {

	/**
	 * Served: the page answers 200.
	 */
	public const SERVED = 200;

	/**
	 * WordPress or SiteChorus answers the address with a 404.
	 */
	public const NOT_FOUND = 404;

	/**
	 * Path segments of addresses that are no page with a head: the admin,
	 * logins, XML-RPC, cron, files and well-known addresses (REST is added
	 * with the site's REST prefix).
	 */
	private const NOT_PAGES = array( 'wp-admin', 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'wp-content', 'wp-includes', '.well-known' );

	/**
	 * Server values the run sets.
	 */
	private const SERVER_KEYS = array( 'HTTP_HOST', 'REQUEST_URI', 'PATH_INFO', 'REQUEST_METHOD', 'QUERY_STRING', 'PHP_SELF' );

	/**
	 * Serve an address and run a callback while its page is the current
	 * front-end page. The callback gets the answer: 200, 404, or a redirect
	 * status (301, 302) with its target; for anything but 200 the main
	 * query is the one that ran, without a page to describe.
	 *
	 * @template T
	 * @param string                             $url                Address of this site.
	 * @param bool                               $viewer_sees_hidden Whether the page is served to someone who may see hidden editions.
	 * @param callable(int, string, WP_Query): T $callback           Gets the status, the redirect target (empty unless redirected) and the main query.
	 * @return T|null Null when the address is not a page of this site.
	 */
	public static function serve( string $url, bool $viewer_sees_hidden, callable $callback ): mixed {
		global $wp, $wp_query, $wp_the_query, $post;

		$target = self::request_of( $url );

		if ( null === $target ) {
			return null;
		}

		list( $host, $uri, $args ) = $target;

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- The page's own request is set up as WordPress would see it, then put back.
		$saved = array(
			'server'   => array_intersect_key( $_SERVER, array_flip( self::SERVER_KEYS ) ),
			'get'      => $_GET,
			'post'     => $_POST,
			'wp'       => $wp,
			'query'    => $wp_query,
			'main'     => $wp_the_query,
			'the_post' => $post,
			'request'  => EditionContext::request(),
			'viewer'   => RequestContext::page_run_viewer(),
		);

		try {
			unset( $_SERVER['PATH_INFO'] );
			$_SERVER['HTTP_HOST']      = $host;
			$_SERVER['REQUEST_URI']    = $uri;
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_SERVER['QUERY_STRING']   = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$_SERVER['PHP_SELF']       = rtrim( EditionUrls::path_of( EditionUrls::current()->site_home() ), '/' ) . '/index.php';
			$_GET                      = $args;
			$_POST                     = array();

			RequestContext::serve_page_run( $viewer_sees_hidden );
			CurrentRequest::detect( $host, $uri );

			$wp_the_query = new WP_Query();
			$wp_query     = $wp_the_query;
			$wp           = new WP();

			// Post types and taxonomies added their query variables to the request's environment.
			if ( $saved['wp'] instanceof WP ) {
				$wp->public_query_vars  = $saved['wp']->public_query_vars;
				$wp->private_query_vars = $saved['wp']->private_query_vars;
			}

			if ( ! $wp->parse_request() ) {
				return $callback( self::NOT_FOUND, '', $wp_the_query );
			}

			if ( isset( $wp->query_vars['rest_route'] ) || isset( $wp->query_vars['sitemap'] ) ) {
				return $callback( self::NOT_FOUND, '', $wp_the_query );
			}

			$wp->query_posts();

			list( $status, $location ) = self::answer( $wp, $wp_the_query, $host, $uri );

			return $callback( $status, $location, $wp_the_query );
		} finally {
			$_SERVER = array_diff_key( $_SERVER, array_flip( self::SERVER_KEYS ) ) + $saved['server'];
			$_GET    = $saved['get'];
			$_POST   = $saved['post'];

			$wp           = $saved['wp'];
			$wp_query     = $saved['query'];
			$wp_the_query = $saved['main'];
			$post         = $saved['the_post'];

			RequestContext::serve_page_run( $saved['viewer'] );
			EditionContext::set_request( $saved['request'] );
			CurrentRequest::forget();
		}//end try
		// phpcs:enable
	}

	/**
	 * The host, request path and arguments of an address of this site, or
	 * null for addresses of other sites and addresses that are no page.
	 *
	 * @param string $url Address.
	 * @return array{0:string,1:string,2:array<int|string,mixed>}|null
	 */
	public static function request_of( string $url ): ?array {
		$url   = trim( $url );
		$urls  = EditionUrls::current();
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || null === $urls->split_at_home( $url ) ) {
			return null;
		}

		$path = $parts['path'] ?? '/';
		$path = '' === $path ? '/' : $path;

		$segments = array_map( 'strtolower', explode( '/', trim( $path, '/' ) ) );

		if ( array() !== array_intersect( $segments, array_merge( self::NOT_PAGES, array( rest_get_url_prefix() ) ) ) ) {
			return null;
		}

		$args = array();

		if ( isset( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $args );
		}

		if ( isset( $args['rest_route'] ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		return array( $host, $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ), $args );
	}

	/**
	 * How the page is answered, as WordPress's 404 handling and SiteChorus's
	 * address checks decide (without sending anything).
	 *
	 * @param WP       $wp    WordPress environment.
	 * @param WP_Query $query Main query.
	 * @param string   $host  Request host.
	 * @param string   $uri   Request path and query string.
	 * @return array{0:int,1:string}
	 */
	private static function answer( WP $wp, WP_Query $query, string $host, string $uri ): array {
		if ( self::is_not_found( $wp, $query ) ) {
			$previous = OldAddresses::target( $host, $uri, true );

			return null === $previous ? array( self::NOT_FOUND, '' ) : array( 301, $previous );
		}

		if ( $query->is_feed() || $query->is_robots() || $query->is_favicon() || $query->is_embed() || $query->is_trackback() ) {
			return array( self::NOT_FOUND, '' );
		}

		$previous = OldAddresses::target( $host, $uri, false );

		if ( null !== $previous ) {
			return array( 301, $previous );
		}

		list( $status, $target ) = Router::answer();

		if ( 404 === $status ) {
			$query->set_404();
		}

		return 0 === $status ? array( self::SERVED, '' ) : array( $status, $target );
	}

	/**
	 * Whether WordPress answers the main query with a 404, by the rules of
	 * `WP::handle_404()` (which also sends headers, so it is not called).
	 *
	 * @param WP       $wp    WordPress environment.
	 * @param WP_Query $query Main query.
	 * @return bool
	 */
	private static function is_not_found( WP $wp, WP_Query $query ): bool {
		if ( $query->is_404() ) {
			return true;
		}

		if ( $query->posts ) {
			$found = true;
			$page  = isset( $wp->query_vars['page'] ) ? (int) trim( (string) $wp->query_vars['page'], '/' ) : 0;

			if ( $query->is_singular() && $query->post instanceof \WP_Post && $page > 0 ) {
				$next  = '<!--nextpage-->';
				$found = str_contains( $query->post->post_content, $next ) && $page <= substr_count( $query->post->post_content, $next ) + 1;
			}

			if ( $query->is_posts_page && $page > 0 ) {
				$found = false;
			}

			if ( ! $found ) {
				$query->set_404();
			}

			return ! $found;
		}

		if ( $query->is_paged() ) {
			$query->set_404();

			return true;
		}

		$author  = $query->get( 'author' );
		$matched = ( $query->is_author() && is_numeric( $author ) && (int) $author > 0 && is_user_member_of_blog( (int) $author ) )
			|| ( ( $query->is_tag() || $query->is_category() || $query->is_tax() || $query->is_post_type_archive() ) && null !== $query->get_queried_object() )
			|| $query->is_home() || $query->is_search() || $query->is_feed();

		if ( ! $matched ) {
			$query->set_404();
		}

		return ! $matched;
	}
}
