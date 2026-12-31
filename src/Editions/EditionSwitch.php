<?php
/**
 * Serving the rest of the code in another language, and back.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\RequestEdition;

/**
 * The switch `sitechorus_switch_edition()` and Polylang's
 * `pll_switch_language()` share: the language SiteChorus answers for
 * (`CurrentRequest::switch_to()`), so links (market pages included), the
 * market functions, the language of new posts and terms and the language
 * switcher follow it, and WordPress's locale (`switch_to_locale()`).
 * Queries follow it only on front-end pages (and in core REST under a
 * language's address): in WP-Cron and WP-CLI a query that names no language
 * lists every language (`Query\QueryFilter`).
 *
 * For a language whose WordPress language files are not installed,
 * WordPress cannot switch the locale; the text domains loaded so far are
 * then dropped, so they load again when next used: on pages with the
 * language's own texts (`Routing\RequestLocale`, `Strings\Loader`),
 * elsewhere in the site's language.
 *
 * `push()` and `pop()` keep a stack, for cron jobs, WP-CLI commands and
 * REST handlers that render for a market: each `pop()` undoes exactly what
 * its `push()` changed, nothing more.
 *
 * @phpstan-type Switched array{request:RequestEdition|null,locale:bool,unloaded:bool}
 */
final class EditionSwitch {

	/**
	 * What each open switch changed, the latest last.
	 *
	 * @var list<Switched>
	 */
	private static array $stack = array();

	/**
	 * Switch to a language and remember it, so `pop()` can switch back.
	 * False for an unknown language, and for a hidden one when the code
	 * runs for someone who may not see it.
	 *
	 * @param string $id Language ID.
	 * @return bool
	 */
	public static function push( string $id ): bool {
		$document = EditionUrls::current()->document();
		$edition  = $document->find( $id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $edition->id ) && ! RequestContext::may_serve_hidden() ) ) {
			return false;
		}

		self::$stack[] = self::enter( $edition );

		return true;
	}

	/**
	 * Undo the latest `push()`. False when no switch is open.
	 *
	 * @return bool
	 */
	public static function pop(): bool {
		$switched = array_pop( self::$stack );

		if ( null === $switched ) {
			return false;
		}

		self::leave( $switched );

		return true;
	}

	/**
	 * Switch to a language, and say what changed.
	 *
	 * @param Edition $edition Language.
	 * @return Switched
	 */
	public static function enter( Edition $edition ): array {
		$before  = CurrentRequest::edition()->id;
		$request = CurrentRequest::request();

		CurrentRequest::switch_to( $edition->id );

		$locale   = switch_to_locale( '' === $edition->locale ? get_locale() : $edition->locale );
		$unloaded = false;

		if ( ! $locale && $before !== $edition->id ) {
			// WordPress switches only to installed languages and then reloads
			// the text domains itself. Without the language's packs, the
			// domains loaded so far are still dropped, so on a page they load
			// again with the language's own texts (`Strings\Loader`) when next used.
			self::unload_text_domains();
			$unloaded = true;
		}

		return array(
			'request'  => $request,
			'locale'   => $locale,
			'unloaded' => $unloaded,
		);
	}

	/**
	 * Undo what `enter()` changed.
	 *
	 * @param array $switched What it changed.
	 * @phpstan-param Switched $switched
	 */
	public static function leave( array $switched ): void {
		EditionContext::set_request( $switched['request'] );
		CurrentRequest::forget();

		if ( $switched['locale'] ) {
			restore_previous_locale();
		}

		if ( $switched['unloaded'] ) {
			// The texts loaded meanwhile are the language's; they load again in the language switched back to.
			self::unload_text_domains();
		}
	}

	/**
	 * Drop every loaded text domain but WordPress's own.
	 */
	private static function unload_text_domains(): void {
		foreach ( array_keys( is_array( $GLOBALS['l10n'] ?? null ) ? $GLOBALS['l10n'] : array() ) as $domain ) {
			if ( 'default' !== $domain ) {
				unload_textdomain( (string) $domain, true );
			}
		}
	}
}
