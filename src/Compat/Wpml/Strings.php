<?php
/**
 * WPML's single strings, answered from the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Wpml;

use SiteChorus\Routing\RequestContext;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\FoundText;
use WP_Translation_File;

/**
 * Texts code registers with WPML live in the catalogue's `wpml` text
 * domain, with WPML's context as the text's context, so they show on the
 * Strings screen and translate like any other text.
 *
 * - `wpml_register_single_string` writes nothing on the front end, in REST
 *   or in WP-Cron. In the admin and WP-CLI the texts registered during the
 *   request that are not in the catalogue yet are added at its end (source
 *   "Texts you added"), checked against a stored list of the texts
 *   registered before, so a page load that registers nothing new costs one
 *   option read. WPML's name of a text is not stored: texts are found by
 *   their context and original.
 * - `wpml_translate_single_string` looks the original up in the current
 *   edition's compiled file of the domain (`Strings\Loader` loads it just in
 *   time where the request has an edition), and reads another edition's
 *   compiled file once per request. No query per call. The original comes
 *   back when there is no translation.
 */
final class Strings {

	public const DOMAIN = 'wpml';

	/**
	 * Option with the keys of the texts registered so far (not autoloaded).
	 */
	public const REGISTERED_OPTION = 'sitechorus_wpml_strings';

	/**
	 * Longest context stored, in characters.
	 */
	private const CONTEXT_LIMIT = 160;

	/**
	 * Compiled files read for other editions, by edition; false for none.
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
	 * `wpml_register_single_string`: offer a text for translation.
	 *
	 * @param mixed $context WPML's context, such as a plugin's name.
	 * @param mixed $name    WPML's name of the text (not stored).
	 * @param mixed $value   Text.
	 */
	public static function register( mixed $context, mixed $name = '', mixed $value = '' ): void {
		unset( $name );

		if ( ! is_string( $value ) || '' === trim( $value ) || ! ( RequestContext::is_cli() || RequestContext::is_admin_screen() ) ) {
			return;
		}

		$found = new FoundText( self::DOMAIN, $value, self::context( $context ) );

		self::$pending[ $found->hash() ] = $found;

		if ( ! self::$flush_hooked ) {
			self::$flush_hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 10, 0 );
		}
	}

	/**
	 * `wpml_translate_single_string`: a text in a language (the current one
	 * by default).
	 *
	 * @param mixed $original Original text.
	 * @param mixed $context  WPML's context.
	 * @param mixed $name     WPML's name of the text (not used).
	 * @param mixed $language Language code, or null for the current language.
	 * @return mixed The translation, or the original.
	 */
	public static function translate( mixed $original, mixed $context = '', mixed $name = '', mixed $language = null ): mixed {
		unset( $name );

		if ( ! is_string( $original ) || '' === $original ) {
			return $original;
		}

		$context = self::context( $context );
		$current = Answers::current();
		$edition = ( null === $language || '' === $language ) ? $current : Answers::find( $language );

		if ( null === $edition ) {
			return $original;
		}

		if ( $edition->id === $current->id && RequestContext::has_request_edition() ) {
			// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralContext, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Texts code registered with WPML are looked up at runtime in their own text domain.
			return '' === $context ? translate( $original, self::DOMAIN ) : translate_with_gettext_context( $original, $context, self::DOMAIN );
		}

		if ( ! array_key_exists( $edition->id, self::$files ) ) {
			$listed                      = Compiler::listed();
			$file                        = Compiler::file( $edition->id, self::DOMAIN );
			self::$files[ $edition->id ] = in_array( self::DOMAIN, $listed[ $edition->id ] ?? array(), true ) && is_readable( $file ) ? WP_Translation_File::create( $file ) : false;
		}

		$file  = self::$files[ $edition->id ];
		$found = false === $file ? false : $file->translate( '' === $context ? $original : $context . "\4" . $original );

		return is_string( $found ) && '' !== $found ? $found : $original;
	}

	/**
	 * Forget the files read, as after the catalogue changed.
	 */
	public static function forget(): void {
		self::$files = array();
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

	/**
	 * A context as stored.
	 *
	 * @param mixed $context WPML's context.
	 * @return string
	 */
	private static function context( mixed $context ): string {
		return is_scalar( $context ) ? mb_substr( trim( (string) $context ), 0, self::CONTEXT_LIMIT ) : '';
	}
}
