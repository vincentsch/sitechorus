<?php
/**
 * Polylang's string functions, answered from the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

use SiteChorus\Editions\Edition;
use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\FoundText;
use WP_Translation_File;

/**
 * Texts Polylang code translates live in the catalogue's `polylang` text
 * domain (the importer puts Polylang's translations there).
 *
 * - `pll__()` and its siblings look a text up in the request edition's
 *   compiled file of the domain, which WordPress loads just in time
 *   (`Strings\Loader`), so a call makes no query. The original comes back
 *   when there is no translation, and in the admin, which keeps each
 *   person's own language.
 * - `pll_translate_string()` reads another edition's compiled file once
 *   per request.
 * - The site title and tagline, which Polylang translates as strings,
 *   are answered from the site texts (the importer moved them there).
 * - `pll_register_string()` writes nothing on the front end, in REST or
 *   in WP-Cron. In the admin and WP-CLI the texts registered during the
 *   request that are not in the catalogue yet are added at its end (source
 *   "Texts you added"), checked against a stored list of the texts
 *   registered before, so a page load that registers nothing new costs one
 *   option read. Polylang's group names its screen's sections, not a
 *   translation context, so the text is stored without a context and
 *   `pll__()` finds its translation.
 */
final class Strings {

	public const DOMAIN = 'polylang';

	/**
	 * Option with the keys of the texts registered so far.
	 */
	public const REGISTERED_OPTION = 'sitechorus_polylang_strings';

	/**
	 * Compiled files read for `pll_translate_string()`, by edition; false for none.
	 *
	 * @var array<string,WP_Translation_File|false>
	 */
	private static array $files = array();

	/**
	 * Texts registered in this request, by key.
	 *
	 * @var array<string,FoundText>
	 */
	private static array $pending = array();

	/**
	 * Whether the end of the request writes the pending texts.
	 *
	 * @var bool
	 */
	private static bool $flush_hooked = false;

	/**
	 * `pll__()`: a text in the current language.
	 *
	 * @param mixed $text Original text.
	 * @return string
	 */
	public static function translate( mixed $text ): string {
		if ( ! is_string( $text ) || '' === $text ) {
			return is_scalar( $text ) ? (string) $text : '';
		}

		// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Texts code wrote for Polylang are looked up at runtime in their own text domain, as Polylang does.
		$found   = translate( $text, self::DOMAIN );
		$current = $found === $text && RequestContext::has_request_edition() ? Languages::current_edition() : null;

		return null === $current ? $found : ( self::site_text( $text, $current ) ?? $found );
	}

	/**
	 * The site title or tagline in an edition, when the text is the stored
	 * one: Polylang translates them as strings, SiteChorus as site texts
	 * (the importer moved them there).
	 *
	 * @param string  $text    Original text.
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	private static function site_text( string $text, Edition $edition ): ?string {
		foreach ( array( 'blogname', 'blogdescription' ) as $option ) {
			if ( SiteTextFilters::stored( $option ) === $text ) {
				return SiteTexts::stored()->text( $edition->id, $option );
			}
		}

		return null;
	}

	/**
	 * `pll_translate_string()`: a text in a given language.
	 *
	 * @param mixed $text     Original text.
	 * @param mixed $language Code or language object.
	 * @return string
	 */
	public static function translate_into( mixed $text, mixed $language ): string {
		$text    = is_scalar( $text ) ? (string) $text : '';
		$edition = Languages::find( $language );

		if ( '' === $text || null === $edition ) {
			return $text;
		}

		$current = Languages::current_edition();

		if ( null !== $current && $current->id === $edition->id && RequestContext::has_request_edition() ) {
			return self::translate( $text );
		}

		if ( ! array_key_exists( $edition->id, self::$files ) ) {
			$listed                      = Compiler::listed();
			$file                        = Compiler::file( $edition->id, self::DOMAIN );
			self::$files[ $edition->id ] = in_array( self::DOMAIN, $listed[ $edition->id ] ?? array(), true ) && is_readable( $file ) ? WP_Translation_File::create( $file ) : false;
		}

		$file  = self::$files[ $edition->id ];
		$found = false === $file ? false : $file->translate( $text );

		return is_string( $found ) && '' !== $found ? $found : ( self::site_text( $text, $edition ) ?? $text );
	}

	/**
	 * Forget the files read, as after the catalogue changed.
	 */
	public static function forget(): void {
		self::$files = array();
	}

	/**
	 * `pll_register_string()`: offer a text for translation.
	 *
	 * @param mixed $name      Polylang's label for the text (not stored).
	 * @param mixed $text      Text.
	 * @param mixed $group     Polylang's group (not stored).
	 * @param mixed $multiline Whether the text has several lines (not stored).
	 */
	public static function register( mixed $name, mixed $text, mixed $group = 'polylang', mixed $multiline = false ): void {
		unset( $name, $group, $multiline );

		if ( ! is_string( $text ) || '' === trim( $text ) || ! ( RequestContext::is_cli() || RequestContext::is_admin_screen() ) ) {
			return;
		}

		$found = new FoundText( self::DOMAIN, $text );

		self::$pending[ $found->hash() ] = $found;

		if ( ! self::$flush_hooked ) {
			self::$flush_hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 10, 0 );
		}
	}

	/**
	 * Add the texts registered in this request that are new to the catalogue.
	 */
	public static function flush(): void {
		$pending       = self::$pending;
		self::$pending = array();

		if ( array() === $pending ) {
			return;
		}

		$known = get_option( self::REGISTERED_OPTION, array() );
		$known = is_array( $known ) ? array_fill_keys( array_filter( $known, 'is_string' ), true ) : array();
		$new   = array_diff_key( $pending, $known );

		if ( array() === $new ) {
			return;
		}

		$catalogue = new Catalogue();
		$existing  = $catalogue->find_by_hash( array_map( 'strval', array_keys( $new ) ) );
		$missing   = array_values( array_diff_key( $new, $existing ) );

		if ( array() !== $missing ) {
			$catalogue->record( $missing, CatalogueString::FROM_SITE, 'site', gmdate( 'Y-m-d H:i:s' ) );
		}

		update_option( self::REGISTERED_OPTION, array_keys( $known + $new ), false );
	}
}
