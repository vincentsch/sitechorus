<?php
/**
 * Translations WordPress's language packs install.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use WP_Translation_File;

/**
 * Reads the translation files installed for a text domain and locale, the
 * way WordPress would load them, without loading them into the request:
 * `wp-content/languages/{themes,plugins}/<domain>-<locale>` and the theme's
 * or plugin's own `languages` folder, as `.l10n.php` or `.mo`. SiteChorus's
 * own compiled files are not language packs.
 *
 * Files are read once per instance.
 */
final class LanguagePacks {

	/**
	 * The plural forms of English, the default.
	 */
	public const DEFAULT_PLURAL_FORMS = 'nplurals=2; plural=(n != 1);';

	/**
	 * Files read, by domain and locale.
	 *
	 * @var array<string,list<WP_Translation_File>>
	 */
	private array $files = array();

	/**
	 * The language pack's translation of a text in a locale: one text, or
	 * the plural forms; null when no installed file has it.
	 *
	 * @param CatalogueString $entry Text.
	 * @param string          $locale Locale, such as `de_DE`.
	 * @return list<string>|null
	 */
	public function translation( CatalogueString $entry, string $locale ): ?array {
		if ( CatalogueString::FROM_SITE === $entry->source_kind ) {
			return null;
		}

		foreach ( $this->files( $entry->domain, $locale, $entry->source_kind, $entry->source_slug ) as $file ) {
			$found = $file->translate( $entry->file_key() );

			if ( is_string( $found ) && '' !== $found ) {
				return explode( "\0", $found );
			}
		}

		return null;
	}

	/**
	 * The plural forms header for a text domain in a locale: its language
	 * pack's, else WordPress's own for the locale, else English's.
	 *
	 * @param string $domain Text domain.
	 * @param string $locale Locale.
	 * @param string $kind   Source kind.
	 * @param string $slug   Source slug.
	 * @return string
	 */
	public function plural_forms( string $domain, string $locale, string $kind = '', string $slug = '' ): string {
		foreach ( array_merge( $this->files( $domain, $locale, $kind, $slug ), $this->files( 'default', $locale, 'core', '' ) ) as $file ) {
			$header = $file->headers()['plural-forms'] ?? '';

			if ( is_string( $header ) && 1 === preg_match( '/nplurals\s*=\s*[0-9]+/', $header ) ) {
				return trim( $header );
			}
		}

		return self::DEFAULT_PLURAL_FORMS;
	}

	/**
	 * The number of plural forms a header names.
	 *
	 * @param string $header Plural forms header.
	 * @return int
	 */
	public static function count( string $header ): int {
		return 1 === preg_match( '/nplurals\s*=\s*([0-9]+)/', $header, $match ) ? max( 1, min( 6, (int) $match[1] ) ) : 2;
	}

	/**
	 * The installed files of a text domain and locale.
	 *
	 * @param string $domain Text domain (`default` for WordPress's own).
	 * @param string $locale Locale.
	 * @param string $kind   Source kind: `theme`, `plugin` or `core`.
	 * @param string $slug   Source slug.
	 * @return list<WP_Translation_File>
	 */
	private function files( string $domain, string $locale, string $kind, string $slug ): array {
		$key = $domain . '|' . $locale . '|' . $kind . '|' . $slug;

		if ( isset( $this->files[ $key ] ) ) {
			return $this->files[ $key ];
		}

		$names = array();

		if ( 'core' === $kind ) {
			$names[] = WP_LANG_DIR . '/' . $locale;
		} elseif ( CatalogueString::FROM_THEME === $kind ) {
			$names[] = WP_LANG_DIR . '/themes/' . $domain . '-' . $locale;

			if ( '' !== $slug ) {
				$names[] = get_theme_root( $slug ) . '/' . $slug . '/languages/' . $locale;
			}
		} else {
			$names[] = WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale;

			if ( '' !== $slug && 0 === validate_file( $slug ) ) {
				$names[] = WP_PLUGIN_DIR . '/' . $slug . '/languages/' . $domain . '-' . $locale;
			}
		}

		$files = array();

		foreach ( $names as $name ) {
			foreach ( array( '.l10n.php', '.mo' ) as $extension ) {
				if ( ! is_readable( $name . $extension ) ) {
					continue;
				}

				$file = WP_Translation_File::create( $name . $extension );

				if ( $file instanceof WP_Translation_File && null === $file->error() ) {
					$files[] = $file;
					// The PHP file is the faster copy of the same translations.
					break;
				}
			}
		}

		$this->files[ $key ] = $files;

		return $files;
	}
}
