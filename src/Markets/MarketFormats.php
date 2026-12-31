<?php
/**
 * Prices, numbers and units in a language's conventions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Editions\Edition;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;

/**
 * What the template functions `sitechorus_format_price()`,
 * `sitechorus_format_number()` and `sitechorus_convert_unit()` answer.
 *
 * Numbers follow the language: they are written in its WordPress locale
 * (the request's language, or the one named), with PHP's `intl`
 * (`NumberFormatter`) where it is installed, else with WordPress's
 * `number_format_i18n()`, which writes the separators of the language
 * WordPress is serving, read from that language's files. A price's
 * currency follows the market: the one given, else the currency along the
 * language's fallback chain (`MarketDetails`); without a currency anywhere
 * the number alone. Unit conversions are the site's, through the filter
 * `sitechorus_convert_unit`, asked along the chain; SiteChorus ships none.
 *
 * Everything reads the editions document the request has already loaded,
 * so no answer costs a query, and nothing throws, whatever a theme passes:
 * a string that is not a number comes back as given, `null`, booleans,
 * arrays and objects give `''`, and an unknown language gets the defaults.
 * Values are returned as text, not markup: escape them where they are
 * printed.
 *
 * Both forms round halves up: to the currency's decimals for a price
 * (ICU's own with `intl`, `CURRENCY_DIGITS` without it), and to the
 * decimals asked for a number. An amount is read as a PHP float first, so
 * one whose decimals a float cannot hold exactly may round down on some
 * systems, and digits beyond a float's precision are lost.
 */
final class MarketFormats {

	/**
	 * The currencies of `data/currencies.php` whose amounts do not have
	 * two decimals, with the number they have: what ICU writes for a price
	 * in them (`NumberFormatter::FRACTION_DIGITS`, CLDR's `digits`), for
	 * prices written without `intl`. `data/currencies.php` is generated,
	 * so they are kept here; a unit test compares them with ICU for every
	 * currency of the table.
	 */
	private const CURRENCY_DIGITS = array(
		'AFN' => 0,
		'ALL' => 0,
		'BHD' => 3,
		'BIF' => 0,
		'CLF' => 4,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'IQD' => 0,
		'IRR' => 0,
		'ISK' => 0,
		'JOD' => 3,
		'JPY' => 0,
		'KMF' => 0,
		'KPW' => 0,
		'KRW' => 0,
		'KWD' => 3,
		'LAK' => 0,
		'LBP' => 0,
		'LYD' => 3,
		'MGA' => 0,
		'MMK' => 0,
		'OMR' => 3,
		'PYG' => 0,
		'RSD' => 0,
		'RWF' => 0,
		'SOS' => 0,
		'SYP' => 0,
		'TND' => 3,
		'UGX' => 0,
		'UYI' => 0,
		'UYW' => 4,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'YER' => 0,
	);

	/**
	 * Whether `intl` formats, when a test decided; null to ask PHP.
	 *
	 * @var bool|null
	 */
	private static ?bool $intl = null;

	/**
	 * A price in a language's conventions: "1.299,00 €" for euros in
	 * German, "CHF 1’299.00" for Swiss francs in German (Switzerland), as
	 * the installed ICU writes them; without `intl` "1.299,00 EUR" with the
	 * separators of the language WordPress serves and the currency's own
	 * number of decimals ("1.299 JPY"). The currency is the one given
	 * (three letters), else the market's along the language's chain;
	 * without one, the number alone with two decimals.
	 *
	 * @param mixed $amount   Amount: a number or a numeric string.
	 * @param mixed $currency ISO 4217 code; by default the market's, also for anything that is no three-letter code.
	 * @param mixed $edition  Language ID; by default, and for anything that is not text, the current one.
	 * @return string Another string as given, and `''` for anything else.
	 */
	public static function price( mixed $amount, mixed $currency = null, mixed $edition = null ): string {
		if ( ! is_numeric( $amount ) ) {
			return self::as_given( $amount );
		}

		$edition = self::language_given( $edition );
		$code    = self::currency_code( $currency ) ?? self::currency_code( MarketDetails::value( 'currency', null, $edition ) );

		if ( null === $code ) {
			return self::number( $amount, 2, $edition );
		}

		if ( self::uses_intl() ) {
			$formatted = self::with_formatter(
				self::locale( $edition ),
				\NumberFormatter::CURRENCY,
				static fn ( \NumberFormatter $formatter ): string|false => $formatter->formatCurrency( (float) $amount, $code )
			);

			if ( null !== $formatted ) {
				return $formatted;
			}
		}

		return number_format_i18n( (float) $amount, self::currency_digits( $code ) ) . ' ' . $code;
	}

	/**
	 * The number of decimals of an amount in a currency, as a price
	 * without `intl` writes it: none for the yen, three for the Bahraini
	 * dinar, two for most.
	 *
	 * @param string $currency ISO 4217 code, in capitals.
	 * @return int
	 */
	public static function currency_digits( string $currency ): int {
		return self::CURRENCY_DIGITS[ $currency ] ?? 2;
	}

	/**
	 * A number in a language's conventions: "1.299" in German, "1’299" in
	 * German (Switzerland), with as many decimals as asked.
	 *
	 * @param mixed $number   Number, or a numeric string.
	 * @param mixed $decimals Decimals, 0 or more: a number or a numeric string, taken as a whole number; anything else counts as 0.
	 * @param mixed $edition  Language ID; by default, and for anything that is not text, the current one.
	 * @return string Another string as given, and `''` for anything else.
	 */
	public static function number( mixed $number, mixed $decimals = 0, mixed $edition = null ): string {
		if ( ! is_numeric( $number ) ) {
			return self::as_given( $number );
		}

		$decimals = is_numeric( $decimals ) ? max( 0, (int) $decimals ) : 0;
		$edition  = self::language_given( $edition );

		if ( self::uses_intl() ) {
			$formatted = self::with_formatter(
				self::locale( $edition ),
				\NumberFormatter::DECIMAL,
				static function ( \NumberFormatter $formatter ) use ( $number, $decimals ): string|false {
					$formatter->setAttribute( \NumberFormatter::MIN_FRACTION_DIGITS, $decimals );
					$formatter->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, $decimals );

					return $formatter->format( (float) $number );
				}
			);

			if ( null !== $formatted ) {
				return $formatted;
			}
		}

		return number_format_i18n( (float) $number, $decimals );
	}

	/**
	 * A value in the unit a market uses: the first answer of the filter
	 * `sitechorus_convert_unit` (`null`, `$value`, `$unit`, `$edition_id`),
	 * asked for each language of the chain, nearest first, that is an array
	 * with a numeric `value` and a non-empty string `unit`. Without one, the
	 * value in its own unit. A value that is not a number is not converted
	 * and the filter is not asked: it comes back in its unit as the
	 * formatting functions give it, a string as given and `''` for
	 * anything else.
	 *
	 * @param mixed $value   Value: a number or a numeric string.
	 * @param mixed $unit    Its unit, in the site's own words (`mg/dL`): a number or a boolean is taken as text (`false` as `''`), anything else as `''`.
	 * @param mixed $edition Language ID; by default, and for anything that is not text, the current one.
	 * @return array{value:float|string,unit:string}
	 */
	public static function convert_unit( mixed $value, mixed $unit, mixed $edition = null ): array {
		$unit = is_scalar( $unit ) ? (string) $unit : '';

		if ( ! is_numeric( $value ) ) {
			return array(
				'value' => self::as_given( $value ),
				'unit'  => $unit,
			);
		}

		$value = (float) $value;

		foreach ( MarketDetails::chain( self::language_given( $edition ) ) as $language ) {
			/**
			 * A value in the unit a market uses. SiteChorus ships no
			 * conversions: answer `array( 'value' => …, 'unit' => … )` for the
			 * units your site converts.
			 *
			 * @param array|null $converted Null, or an earlier answer.
			 * @param float      $value     Value.
			 * @param string     $unit      Its unit.
			 * @param string     $edition   Language ID asked about.
			 */
			$answer = apply_filters( 'sitechorus_convert_unit', null, $value, $unit, $language->id );

			if ( is_array( $answer ) && is_numeric( $answer['value'] ?? null ) && is_string( $answer['unit'] ?? null ) && '' !== trim( $answer['unit'] ) ) {
				return array(
					'value' => (float) $answer['value'],
					'unit'  => $answer['unit'],
				);
			}
		}

		return array(
			'value' => $value,
			'unit'  => $unit,
		);
	}

	/**
	 * The WordPress locale numbers of a language are written in: the named
	 * language's, else the language being served, else WordPress's.
	 *
	 * @param string|null $edition Language ID; by default the current one.
	 * @return string
	 */
	public static function locale( ?string $edition = null ): string {
		$language = null === $edition ? CurrentRequest::edition() : ( EditionUrls::current()->document()->find( $edition ) ?? CurrentRequest::edition() );

		return self::locale_of( $language );
	}

	/**
	 * Use PHP's `intl` when it is installed (null), or decide for a test
	 * whether it is there.
	 *
	 * @internal For tests of the forms without `intl`.
	 *
	 * @param bool|null $available Whether `intl` counts as installed; null to ask PHP.
	 */
	public static function use_intl( ?bool $available ): void {
		self::$intl = $available;
	}

	/**
	 * What a value that is not a number comes back as: a string as given,
	 * so a theme can pass "on request", and `''` for `null`, a boolean, an
	 * array or an object. An empty price is not zero, so `false` is no `0`.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function as_given( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * The language a theme named: a language ID is text, so anything else
	 * means the current language, as `null` does.
	 *
	 * @param mixed $edition What the theme passed.
	 * @return string|null
	 */
	private static function language_given( mixed $edition ): ?string {
		return is_string( $edition ) ? $edition : null;
	}

	/**
	 * Whether numbers are formatted with `intl`.
	 *
	 * @return bool
	 */
	private static function uses_intl(): bool {
		return self::$intl ?? class_exists( '\NumberFormatter' );
	}

	/**
	 * A language's WordPress locale, WordPress's own when it has none.
	 *
	 * @param Edition $language Language.
	 * @return string
	 */
	private static function locale_of( Edition $language ): string {
		return '' !== $language->locale ? $language->locale : get_locale();
	}

	/**
	 * A currency code in capitals, or null when the value is no three-letter code.
	 *
	 * @param mixed $currency Code.
	 * @return string|null
	 */
	private static function currency_code( mixed $currency ): ?string {
		if ( ! is_string( $currency ) ) {
			return null;
		}

		$code = strtoupper( trim( $currency ) );

		return 1 === preg_match( '/^[A-Z]{3}$/', $code ) ? $code : null;
	}

	/**
	 * What an `intl` formatter for a locale writes, or null when it cannot
	 * write it (a locale or a value ICU refuses).
	 *
	 * @param string   $locale WordPress locale.
	 * @param int      $style  `NumberFormatter::CURRENCY` or `DECIMAL`.
	 * @param callable $write  Writes with the formatter.
	 * @phpstan-param callable(\NumberFormatter): (string|false) $write
	 * @return string|null
	 */
	private static function with_formatter( string $locale, int $style, callable $write ): ?string {
		try {
			$formatter = \NumberFormatter::create( $locale, $style );

			if ( ! $formatter instanceof \NumberFormatter ) {
				return null;
			}

			// As `number_format()` rounds, so both forms agree on halves.
			$formatter->setAttribute( \NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP );
			$formatted = $write( $formatter );
		} catch ( \Throwable ) {
			return null;
		}

		return is_string( $formatted ) && '' !== $formatted ? $formatted : null;
	}
}
