<?php
/**
 * The edition of the current request.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\PageFacts;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Menus\MenuRendering;
use SiteChorus\Seo\Alternates;
use SiteChorus\Switcher\Placements;
use SiteChorus\Switcher\Targets;
use SiteChorus\Switcher\VisitorTexts;

/**
 * Detects the request edition once, when the plugin loads, and answers which
 * edition the request is served in. A hidden edition is served only to users
 * who may see it, and to cron jobs and WP-CLI commands that switch to it
 * (`RequestContext::may_serve_hidden()`): anyone else gets the main edition,
 * and a request under the hidden edition's own prefix or domain is blocked
 * (it becomes a 404).
 */
final class CurrentRequest {

	/**
	 * Edition the request is served in, once resolved.
	 *
	 * @var Edition|null
	 */
	private static ?Edition $edition = null;

	/**
	 * Whether the request is under a hidden edition's address the user may not see.
	 *
	 * @var bool
	 */
	private static bool $blocked = false;

	/**
	 * Detect the edition of the request WordPress is handling. Admin, AJAX,
	 * cron, WP-CLI and XML-RPC requests use the main edition.
	 *
	 * @return RequestEdition
	 */
	public static function detect_from_server(): RequestEdition {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return self::detect( $host, $uri );
	}

	/**
	 * Detect the edition of a request and store it in the edition context.
	 *
	 * @param string $host        Host.
	 * @param string $request_uri Path and query string.
	 * @return RequestEdition
	 */
	public static function detect( string $host, string $request_uri ): RequestEdition {
		$urls = EditionUrls::current();

		if ( RequestContext::has_request_edition() ) {
			$query = array();
			$parts = explode( '?', explode( '#', $request_uri, 2 )[0], 2 );

			if ( isset( $parts[1] ) ) {
				wp_parse_str( $parts[1], $query );
			}

			$request = EditionDetector::detect( $urls->document(), $urls->site_home(), $host, $request_uri, $query, $urls->is_pretty(), rest_get_url_prefix() );
		} else {
			$request = new RequestEdition( $urls->document()->main()->id, RequestEdition::MAIN );
		}

		EditionContext::set_request( $request );
		self::forget();
		// A new request: the site's kinds of routes are asked again, but not when code only switches languages.
		OwnRoutes::forget();

		return $request;
	}

	/**
	 * Serve the rest of the request in another edition, as code asked
	 * (`Editions\EditionSwitch`): later answers and links follow it, and so
	 * do listings and translation files where requests have an edition of
	 * their own (not in the admin, WP-Cron and WP-CLI). How the request came
	 * in stays: a request under an edition's address still counts as matched
	 * there, and one that fell back to the main edition counts as named by
	 * its URL argument, so new objects get the edition too.
	 *
	 * @param string $edition Edition ID; the caller checked that it exists.
	 */
	public static function switch_to( string $edition ): void {
		$request = self::request();
		$source  = RequestEdition::MAIN === $request->source ? RequestEdition::QUERY : $request->source;

		EditionContext::set_request( new RequestEdition( $edition, $source, $request->at_home ) );
		self::forget();
	}

	/**
	 * What detection found, or the main edition before detection ran.
	 *
	 * @return RequestEdition
	 */
	public static function request(): RequestEdition {
		return EditionContext::request() ?? new RequestEdition( EditionUrls::current()->document()->main()->id, RequestEdition::MAIN );
	}

	/**
	 * The edition the request is served in.
	 *
	 * @return Edition
	 */
	public static function edition(): Edition {
		if ( null !== self::$edition ) {
			return self::$edition;
		}

		$document = EditionUrls::current()->document();
		$request  = self::request();
		$edition  = $document->find( $request->edition ) ?? $document->main();
		$blocked  = false;

		if ( ! $edition->is_live() && ! $document->is_main( $edition->id ) && ! RequestContext::may_serve_hidden() ) {
			$blocked = $request->matched_address();
			$edition = $document->main();

			if ( ! did_action( 'plugins_loaded' ) ) {
				// The user is not known yet; decide again later.
				return $edition;
			}
		}

		self::$edition = $edition;
		self::$blocked = $blocked;

		return $edition;
	}

	/**
	 * Whether the request is under the prefix or domain of a hidden edition
	 * the user may not see.
	 *
	 * @return bool
	 */
	public static function is_blocked(): bool {
		self::edition();

		return self::$blocked;
	}

	/**
	 * Forget the resolved edition, for example when the editions change.
	 */
	public static function forget(): void {
		self::$edition = null;
		self::$blocked = false;
		FrontPages::forget();
		PageFacts::forget();
		Counterparts::forget();
		ContentLinks::forget();
		AddressResolver::forget();
		Alternates::forget();
		Targets::forget();
		VisitorTexts::forget();
		MenuRendering::forget();
		Placements::forget_note();
		MarketPages::forget();
		MarketTerms::forget();
	}
}
