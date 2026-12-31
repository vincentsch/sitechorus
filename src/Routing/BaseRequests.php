<?php
/**
 * Requests under translated bases.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

/**
 * Lets WordPress's own rewrite rules serve addresses with translated bases.
 * While WordPress parses a request that came in under an edition's prefix
 * or domain, the request path it reads has the edition's translated (and
 * earlier) bases replaced by the main ones, the front of the permalink
 * structure first, so no rewrite rules are added per edition; the
 * visitor's address is put back once parsing is done. WordPress's own
 * front (`$wp_rewrite->front`) is never changed.
 *
 * A request that used a main base the edition translates, or an earlier
 * value of a base (or of the front), is remembered: once WordPress has
 * found what it asks for, `Router` answers it with a 301 to the address
 * with the current bases.
 *
 * WordPress's canonical redirect knows only its own pagination word, so the
 * edition's word stands in for it while that redirect runs.
 */
final class BaseRequests {

	/**
	 * The visitor's request address while WordPress parses a mapped one.
	 *
	 * @var string|null
	 */
	private static ?string $original_uri = null;

	/**
	 * The path info the server passed while WordPress parses a mapped one.
	 *
	 * @var string|null
	 */
	private static ?string $original_path_info = null;

	/**
	 * The visitor's path after the edition's home address.
	 *
	 * @var string
	 */
	private static string $original_path = '';

	/**
	 * Address with the current bases, when the request used other ones.
	 *
	 * @var string
	 */
	private static string $redirect = '';

	/**
	 * WordPress's pagination word while the edition's stands in.
	 *
	 * @var string|null
	 */
	private static ?string $saved_page_word = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'template_redirect', array( self::class, 'use_page_word' ), 9, 0 );
		add_action( 'template_redirect', array( self::class, 'restore_page_word' ), 11, 0 );
	}

	/**
	 * WordPress starts parsing: map the request path to the main bases.
	 */
	public static function start(): void {
		self::$original_uri       = null;
		self::$original_path_info = null;
		self::$original_path      = '';
		self::$redirect           = '';

		$map = self::map();

		if ( null === $map || ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read and written back exactly as WordPress's own request parser reads it; only the path is compared with the bases.
		$uri  = $_SERVER['REQUEST_URI'];
		$base = self::edition_base_path();

		$parts = explode( '?', $uri, 2 );
		$path  = $parts[0];
		$query = $parts[1] ?? null;

		if ( null === $base || ( 0 !== strncasecmp( $path, $base . '/', strlen( $base ) + 1 ) ) ) {
			return;
		}

		$rest      = substr( $path, strlen( $base ) + 1 );
		$mapped    = $map->to_main( $rest );
		$canonical = $map->to_translated( $mapped );
		$query     = null === $query ? '' : '?' . $query;

		if ( $canonical !== $rest ) {
			self::$redirect = EditionUrls::current()->home( CurrentRequest::edition(), $canonical ) . $query;
		}

		if ( $mapped !== $rest ) {
			self::$original_uri     = $uri;
			self::$original_path    = $rest;
			$_SERVER['REQUEST_URI'] = substr( $path, 0, strlen( $base ) + 1 ) . $mapped . $query;

			// Some servers also pass the path as path info, which WordPress
			// prefers to the request address when it is set.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compared with the edition's home path only.
			if ( isset( $_SERVER['PATH_INFO'] ) && is_string( $_SERVER['PATH_INFO'] ) && 0 === strncasecmp( $_SERVER['PATH_INFO'], $base . '/', strlen( $base ) + 1 ) ) {
				self::$original_path_info = $_SERVER['PATH_INFO']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Written back unchanged after parsing.
				$_SERVER['PATH_INFO']     = substr( self::$original_path_info, 0, strlen( $base ) + 1 ) . $map->to_main( substr( self::$original_path_info, strlen( $base ) + 1 ) );
			}
		}
	}

	/**
	 * WordPress has parsed the request: put the visitor's address back, also
	 * in `$wp->request`, which themes use for the current address.
	 */
	public static function finish(): void {
		if ( null === self::$original_uri ) {
			return;
		}

		$_SERVER['REQUEST_URI'] = self::$original_uri;
		self::$original_uri     = null;

		if ( null !== self::$original_path_info ) {
			$_SERVER['PATH_INFO']     = self::$original_path_info;
			self::$original_path_info = null;
		}

		global $wp;

		if ( $wp instanceof \WP ) {
			$wp->request = trim( self::$original_path, '/' );
		}
	}

	/**
	 * Address with the current bases when the request used a main base the
	 * edition translates or an earlier base, else empty.
	 *
	 * @return string
	 */
	public static function redirect_target(): string {
		return self::$redirect;
	}

	/**
	 * Let WordPress's canonical redirect use the edition's pagination word.
	 */
	public static function use_page_word(): void {
		global $wp_rewrite;

		$map = self::map();

		if ( null === $map || '' === $map->page_word() || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return;
		}

		self::$saved_page_word       = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = $map->page_word();
	}

	/**
	 * Put WordPress's pagination word back.
	 */
	public static function restore_page_word(): void {
		global $wp_rewrite;

		if ( null !== self::$saved_page_word && $wp_rewrite instanceof \WP_Rewrite ) {
			$wp_rewrite->pagination_base = self::$saved_page_word;
		}

		self::$saved_page_word = null;
	}

	/**
	 * The bases of the request edition, when the request came in under its
	 * prefix or domain and the edition translates any; else null.
	 *
	 * @return BaseMap|null
	 */
	private static function map(): ?BaseMap {
		if ( ! RequestContext::is_front() || ! CurrentRequest::request()->matched_address() || CurrentRequest::is_blocked() ) {
			return null;
		}

		$map = Bases::current()->for_edition( CurrentRequest::edition() );

		return $map->is_empty() ? null : $map;
	}

	/**
	 * The request path of the edition's home: the site's home path, plus the
	 * prefix for a prefix edition.
	 *
	 * @return string|null
	 */
	private static function edition_base_path(): ?string {
		$urls    = EditionUrls::current();
		$path    = rtrim( EditionUrls::path_of( $urls->site_home() ), '/' );
		$request = CurrentRequest::request();

		if ( RequestEdition::PREFIX === $request->source ) {
			$prefix = CurrentRequest::edition()->address->prefix;

			return null === $prefix ? null : $path . '/' . $prefix;
		}

		return $path;
	}
}
