<?php
/**
 * Countries and currencies for market details.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

/**
 * The bundled table of countries (ISO 3166-1 alpha-2, each with its usual
 * currency) and currencies (ISO 4217), with English names
 * (`data/countries.php`, `data/currencies.php`, generated once by
 * `tools/countries-table.php`). Names are shown in the admin's language
 * where PHP's `intl` extension can name them, else in English.
 */
final class Countries {

	/**
	 * Rows read from the data files.
	 *
	 * @var array{countries:array<string,array{name:string,currency:string|null}>,currencies:array<string,string>}|null
	 */
	private static ?array $tables = null;

	/**
	 * Country names sorted by name, by locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $choices = array();

	/**
	 * Every country by its code, with its English name and usual currency.
	 *
	 * @return array<string,array{name:string,currency:string|null}>
	 */
	public static function all(): array {
		return self::tables()['countries'];
	}

	/**
	 * Every currency by its code, with its English name.
	 *
	 * @return array<string,string>
	 */
	public static function currencies(): array {
		return self::tables()['currencies'];
	}

	/**
	 * Whether a code names a country of the table.
	 *
	 * @param string $code Two capital letters.
	 * @return bool
	 */
	public static function is_country( string $code ): bool {
		return isset( self::all()[ $code ] );
	}

	/**
	 * Whether a code names a currency of the table.
	 *
	 * @param string $code Three capital letters.
	 * @return bool
	 */
	public static function is_currency( string $code ): bool {
		return isset( self::currencies()[ $code ] );
	}

	/**
	 * The usual currency of a country, or null.
	 *
	 * @param string $country Country code.
	 * @return string|null
	 */
	public static function currency_of( string $country ): ?string {
		return self::all()[ $country ]['currency'] ?? null;
	}

	/**
	 * The region a language tag names, as a country code, or null: `AT`
	 * for `de-AT`.
	 *
	 * @param string $tag Language tag.
	 * @return string|null
	 */
	public static function region_of( string $tag ): ?string {
		foreach ( array_slice( explode( '-', $tag ), 1 ) as $subtag ) {
			if ( 1 === preg_match( '/^[A-Za-z]{2}$/', $subtag ) ) {
				return strtoupper( $subtag );
			}
		}

		return null;
	}

	/**
	 * A country's name in a language (by default the one SiteChorus's
	 * sentences are shown in, `display_locale()`), else in English, else its
	 * code.
	 *
	 * @param string      $code   Country code.
	 * @param string|null $locale WordPress locale; `display_locale()` by default.
	 * @return string
	 */
	public static function country_name( string $code, ?string $locale = null ): string {
		$locale ??= self::display_locale();

		if ( class_exists( '\Locale' ) && ! str_starts_with( $locale, 'en' ) ) {
			$name = \Locale::getDisplayRegion( 'und-' . $code, $locale );

			if ( is_string( $name ) && '' !== $name && strtoupper( $name ) !== $code ) {
				return $name;
			}
		}

		return self::all()[ $code ]['name'] ?? $code;
	}

	/**
	 * Every country by its code with its name in a language
	 * (`display_locale()` by default), sorted by that name, for a select.
	 *
	 * @param string|null $locale WordPress locale; `display_locale()` by default.
	 * @return array<string,string>
	 */
	public static function choices( ?string $locale = null ): array {
		$locale ??= self::display_locale();

		if ( ! isset( self::$choices[ $locale ] ) ) {
			$names = array();

			foreach ( array_keys( self::all() ) as $code ) {
				$names[ $code ] = self::country_name( $code, $locale );
			}

			self::$choices[ $locale ] = self::sorted( $names, $locale );
		}

		return self::$choices[ $locale ];
	}

	/**
	 * A currency's name in a language (`display_locale()` by default), else
	 * in English, else its code.
	 *
	 * @param string      $code   Currency code.
	 * @param string|null $locale WordPress locale; `display_locale()` by default.
	 * @return string
	 */
	public static function currency_name( string $code, ?string $locale = null ): string {
		$locale ??= self::display_locale();

		if ( class_exists( '\ResourceBundle' ) && ! str_starts_with( $locale, 'en' ) ) {
			$bundle = \ResourceBundle::create( $locale, 'ICUDATA-curr' );
			$names  = $bundle instanceof \ResourceBundle ? $bundle->get( 'Currencies' ) : null;
			$entry  = $names instanceof \ResourceBundle ? $names->get( $code ) : null;
			$name   = $entry instanceof \ResourceBundle ? $entry->get( 1 ) : null;

			if ( is_string( $name ) && '' !== $name ) {
				return $name;
			}
		}

		return self::currencies()[ $code ] ?? $code;
	}

	/**
	 * The language SiteChorus's own sentences are shown in, which names
	 * countries and currencies: the person's admin language when SiteChorus
	 * has a translation into it, else English, so a name never stands in
	 * another language than the sentence around it ("… but Switzerland
	 * usually uses Swiss Franc." on a German site whose admin shows
	 * SiteChorus in English).
	 *
	 * @return string WordPress locale.
	 */
	public static function display_locale(): string {
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : 'en_US';

		if ( str_starts_with( $locale, 'en' ) || ! function_exists( 'get_translations_for_domain' ) ) {
			return $locale;
		}

		return get_translations_for_domain( 'sitechorus' ) instanceof \NOOP_Translations ? 'en_US' : $locale;
	}

	/**
	 * Names sorted as people of a language sort them: with intl's collator
	 * where it is there, else without case and accents.
	 *
	 * @param array<string,string> $names  Name by code.
	 * @param string               $locale WordPress locale.
	 * @return array<string,string>
	 */
	private static function sorted( array $names, string $locale ): array {
		$collator = class_exists( '\Collator' ) ? \Collator::create( $locale ) : null;

		if ( $collator instanceof \Collator && $collator->asort( $names ) ) {
			return $names;
		}

		$plain = static fn ( string $name ): string => strtolower( function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name );

		uasort( $names, static fn ( string $a, string $b ): int => strcmp( $plain( $a ), $plain( $b ) ) );

		return $names;
	}

	/**
	 * The tables, read once.
	 *
	 * @return array{countries:array<string,array{name:string,currency:string|null}>,currencies:array<string,string>}
	 */
	private static function tables(): array {
		if ( null === self::$tables ) {
			$root      = dirname( __DIR__, 2 );
			$countries = is_readable( $root . '/data/countries.php' ) ? require $root . '/data/countries.php' : array();
			$names     = is_readable( $root . '/data/currencies.php' ) ? require $root . '/data/currencies.php' : array();

			self::$tables = array(
				'countries'  => is_array( $countries ) ? $countries : array(),
				'currencies' => is_array( $names ) ? $names : array(),
			);
		}

		return self::$tables;
	}
}
