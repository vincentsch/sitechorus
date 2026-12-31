<?php
/**
 * The bundled languages table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\Edition;

/**
 * The languages table shipped with the plugin (`data/languages.php`): per
 * BCP 47 tag the English name, the native name, the direction, the default
 * WordPress locale and the default flag. The switcher reads names in the
 * page's language and default flags from it; the add-language dialog
 * reuses it. English names go through the plugin's own translations
 * (`data/language-names.php`), read only after `init`.
 */
final class Languages {

	/**
	 * Rows by tag, once loaded.
	 *
	 * @var array<string,array{tag:string,name:string,native_name:string,direction:string,locale:string,flag:string}>|null
	 */
	private static ?array $rows = null;

	/**
	 * Translated names by locale and tag.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $names = array();

	/**
	 * Every row, by tag, in the table's order.
	 *
	 * @return array<string,array{tag:string,name:string,native_name:string,direction:string,locale:string,flag:string}>
	 */
	public static function all(): array {
		if ( null === self::$rows ) {
			$loaded     = require SITECHORUS_DIR . '/data/languages.php';
			self::$rows = array();

			foreach ( is_array( $loaded ) ? $loaded : array() as $row ) {
				if ( is_array( $row ) && is_string( $row['tag'] ?? null ) ) {
					self::$rows[ $row['tag'] ] = array(
						'tag'         => $row['tag'],
						'name'        => (string) ( $row['name'] ?? '' ),
						'native_name' => (string) ( $row['native_name'] ?? '' ),
						'direction'   => 'rtl' === ( $row['direction'] ?? '' ) ? 'rtl' : 'ltr',
						'locale'      => (string) ( $row['locale'] ?? '' ),
						'flag'        => (string) ( $row['flag'] ?? '' ),
					);
				}
			}
		}

		return self::$rows;
	}

	/**
	 * The row of a language tag: the exact tag (case-insensitive), else the
	 * row of its base language.
	 *
	 * @param string $tag BCP 47 tag.
	 * @return array{tag:string,name:string,native_name:string,direction:string,locale:string,flag:string}|null
	 */
	public static function find( string $tag ): ?array {
		$key = self::key( $tag );

		return null === $key ? null : self::all()[ $key ];
	}

	/**
	 * An edition's name in the language of the current locale: the table's
	 * English name through the plugin's translations, else the edition's
	 * own name.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public static function translated_name( Edition $edition ): string {
		$key = self::key( $edition->language );

		if ( null === $key ) {
			return $edition->name;
		}

		$locale = determine_locale();

		if ( ! isset( self::$names[ $locale ] ) ) {
			$names                  = require SITECHORUS_DIR . '/data/language-names.php';
			self::$names[ $locale ] = is_array( $names ) ? array_filter( $names, 'is_string' ) : array();
		}

		return self::$names[ $locale ][ $key ] ?? $edition->name;
	}

	/**
	 * The default flag code of an edition's language, or null.
	 *
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	public static function default_flag( Edition $edition ): ?string {
		$row = self::find( $edition->language );

		return null === $row || '' === $row['flag'] ? null : $row['flag'];
	}

	/**
	 * The table key of a tag: the exact tag, else its base language.
	 *
	 * @param string $tag BCP 47 tag.
	 * @return string|null
	 */
	private static function key( string $tag ): ?string {
		$rows  = self::all();
		$lower = strtolower( $tag );

		foreach ( array_keys( $rows ) as $key ) {
			if ( strtolower( $key ) === $lower ) {
				return $key;
			}
		}

		$base = strtok( $lower, '-' );

		return is_string( $base ) && isset( $rows[ $base ] ) ? $base : null;
	}
}
