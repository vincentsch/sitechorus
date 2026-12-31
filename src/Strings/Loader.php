<?php
/**
 * Loading the compiled translations on the request edition's pages.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Editions\Edition;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use WP_Translation_Controller;

/**
 * Hands WordPress the request edition's compiled file of a text domain
 * before its language pack, so a person's translation wins over the pack
 * and survives pack updates. WordPress looks a text up in the files of a
 * domain in the order they were loaded, so the compiled file comes first.
 *
 * - Classic loading (`load_theme_textdomain()`, `load_plugin_textdomain()`)
 *   and just-in-time loading both end in `load_textdomain()`; the file is
 *   added on its `load_textdomain` action and `load_translation_file`
 *   filter, which knows the locale.
 * - A domain without any installed language pack is never loaded by
 *   WordPress; `lang_dir_for_domain` then points just-in-time loading at
 *   the edition's folder, and `load_translation_file` maps the file
 *   WordPress asks for to the compiled one. Where WordPress looks in a
 *   folder without the language's file (a theme's own `languages` folder
 *   without German), the missing `.mo` is mapped to the compiled file, so
 *   the domain still loads.
 *
 * Only where the request has an edition (front end and REST, not the
 * admin, which keeps each user's language). The main edition's file
 * applies too, also when another edition has the same locale. Which files
 * exist comes from one autoloaded option, so nothing is queried.
 */
final class Loader {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load_textdomain', array( self::class, 'before_load' ), 1, 2 );
		add_filter( 'load_translation_file', array( self::class, 'translation_file' ), 1, 3 );
		add_filter( 'lang_dir_for_domain', array( self::class, 'lang_dir' ), 10, 3 );
	}

	/**
	 * Before WordPress loads a domain's file: add the compiled one first.
	 *
	 * @param mixed $domain Text domain.
	 * @param mixed $mofile File WordPress loads.
	 */
	public static function before_load( mixed $domain, mixed $mofile ): void {
		unset( $mofile );

		if ( is_string( $domain ) ) {
			self::load( $domain, determine_locale() );
		}
	}

	/**
	 * Each file WordPress tries for a domain and locale: load the compiled
	 * file first, and map a file in the edition's folder to the compiled one.
	 *
	 * @param mixed $file   File path.
	 * @param mixed $domain Text domain.
	 * @param mixed $locale Locale.
	 * @return mixed
	 */
	public static function translation_file( mixed $file, mixed $domain, mixed $locale ): mixed {
		if ( ! is_string( $file ) || ! is_string( $domain ) || ! is_string( $locale ) ) {
			return $file;
		}

		$compiled = self::load( $domain, $locale );

		if ( null === $compiled ) {
			return $file;
		}

		// WordPress tries `.l10n.php`, then the `.mo` it was asked for. When
		// the last one is missing too (no language pack where the theme or
		// plugin looks), the compiled file is the domain's only file.
		if ( str_starts_with( $file, dirname( $compiled ) . '/' ) || ( str_ends_with( $file, '.mo' ) && ! is_readable( $file ) ) ) {
			return $compiled;
		}

		return $file;
	}

	/**
	 * The folder of a domain for just-in-time loading: the edition's own
	 * folder when no language pack exists but a compiled file does.
	 *
	 * @param mixed $path   Folder WordPress found, or false.
	 * @param mixed $domain Text domain.
	 * @param mixed $locale Locale.
	 * @return mixed
	 */
	public static function lang_dir( mixed $path, mixed $domain, mixed $locale ): mixed {
		if ( false !== $path || ! is_string( $domain ) || ! is_string( $locale ) ) {
			return $path;
		}

		$compiled = self::compiled( $domain, $locale );

		return null === $compiled ? $path : dirname( $compiled ) . '/';
	}

	/**
	 * Load the compiled file of a domain into WordPress's translations
	 * for a locale, when the request edition has one.
	 *
	 * @param string $domain Text domain.
	 * @param string $locale Locale.
	 * @return string|null The compiled file, or null.
	 */
	private static function load( string $domain, string $locale ): ?string {
		$compiled = self::compiled( $domain, $locale );

		if ( null !== $compiled && class_exists( WP_Translation_Controller::class ) ) {
			// Loading the same file again for the domain and locale does nothing.
			WP_Translation_Controller::get_instance()->load_file( $compiled, $domain, $locale );
		}

		return $compiled;
	}

	/**
	 * The request edition's compiled file of a domain, when it exists and
	 * the locale is the edition's.
	 *
	 * @param string $domain Text domain.
	 * @param string $locale Locale.
	 * @return string|null
	 */
	private static function compiled( string $domain, string $locale ): ?string {
		$files = Compiler::listed();

		if ( array() === $files || ! RequestContext::has_request_edition() ) {
			return null;
		}

		$edition = CurrentRequest::edition();

		if ( ! in_array( $domain, $files[ $edition->id ] ?? array(), true ) || self::locale( $edition ) !== $locale ) {
			return null;
		}

		return Compiler::file( $edition->id, $domain );
	}

	/**
	 * The locale WordPress uses for an edition's pages.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	private static function locale( Edition $edition ): string {
		return '' === $edition->locale ? get_locale() : $edition->locale;
	}
}
