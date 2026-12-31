<?php
/**
 * The locale of the request edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

/**
 * Switches WordPress's locale to the request edition's, so WordPress, the
 * theme and plugins load that edition's translation files
 * (`determine_locale`), and so everything that asks `get_locale()` on the
 * page, such as an SEO plugin's `og:locale` or a theme's labels, gets the
 * page's language (`locale`, on front-end pages; core REST keeps the site
 * language there). Only where WordPress would use the site
 * language: the admin keeps each user's own admin language, and requests
 * that ask for the user's language (`_locale=user`) keep it.
 *
 * Working out the request edition can itself ask `get_locale()` (the main
 * language of a site without stored languages comes from it), so while
 * the filter works, and whenever SiteChorus needs the site language
 * itself (`site_locale()`), `locale` answers the site language unchanged.
 */
final class RequestLocale {

	/**
	 * Whether the site language is being read without the request edition's locale.
	 *
	 * @var bool
	 */
	private static bool $reading_site_locale = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'determine_locale', array( self::class, 'filter_locale' ), 10, 1 );
		add_filter( 'locale', array( self::class, 'filter_site_locale' ), 10, 1 );
	}

	/**
	 * The request edition's locale instead of the site language.
	 *
	 * @param mixed $locale Locale WordPress determined.
	 * @return mixed
	 */
	public static function filter_locale( mixed $locale ): mixed {
		if ( ! is_string( $locale ) || ! RequestContext::has_request_edition() || ( self::site_locale() !== $locale && get_locale() !== $locale ) ) {
			return $locale;
		}

		return self::edition_locale( $locale );
	}

	/**
	 * `get_locale()` on a page of an edition: the edition's locale.
	 *
	 * @param mixed $locale The site language.
	 * @return mixed
	 */
	public static function filter_site_locale( mixed $locale ): mixed {
		if ( self::$reading_site_locale || ! is_string( $locale ) || ! RequestContext::is_front() || self::asks_user_locale() ) {
			return $locale;
		}

		self::$reading_site_locale = true;

		try {
			return self::edition_locale( $locale );
		} finally {
			self::$reading_site_locale = false;
		}
	}

	/**
	 * The site language, without the request edition's locale.
	 *
	 * @return string
	 */
	public static function site_locale(): string {
		if ( self::$reading_site_locale ) {
			return get_locale();
		}

		self::$reading_site_locale = true;

		try {
			return get_locale();
		} finally {
			self::$reading_site_locale = false;
		}
	}

	/**
	 * The request edition's locale, or the given one when it has none.
	 *
	 * @param string $locale Locale to keep when the edition has none.
	 * @return string
	 */
	private static function edition_locale( string $locale ): string {
		$edition = CurrentRequest::edition();

		return '' === $edition->locale ? $locale : $edition->locale;
	}

	/**
	 * Whether the request asks for the user's language, as the block
	 * editor's REST requests and the `sitechorus` CLI do. Reads the query
	 * string as WordPress's `determine_locale()` does, so a token login
	 * (`Auth\BearerLogin`) switches to the user's locale exactly when
	 * WordPress would use it for a user it already knows.
	 *
	 * @return bool
	 */
	public static function asks_user_locale(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, as WordPress's determine_locale() reads it.
		return isset( $_GET['_locale'] ) && 'user' === $_GET['_locale'];
	}
}
