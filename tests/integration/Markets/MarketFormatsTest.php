<?php
/**
 * Prices, numbers and units in each market's conventions, and modules
 * asked along the fallback chain.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use NumberFormatter;
use SiteChorus\Markets\MarketFormats;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * English at the root without market details, German at /de/ with
 * Germany's (euro), German (Austria) at /at/ with Austria's (euro), and in
 * some tests German (Switzerland) at /ch/, which falls back to German
 * (Austria).
 *
 * The forms with PHP's `intl` are compared with what `NumberFormatter`
 * itself writes for the locale, because ICU versions differ in spaces and
 * symbols.
 */
final class MarketFormatsTest extends MarketsTestCase {

	/**
	 * WordPress's separators before a test set them.
	 *
	 * @var array<string,string>
	 */
	private array $separators = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->change_edition(
			'de',
			array(
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'data'     => array( 'hotline' => '+49 30 1234' ),
				),
			)
		);
		$this->separators = $GLOBALS['wp_locale']->number_format;
	}

	public function tear_down(): void {
		MarketFormats::use_intl( null );
		$GLOBALS['wp_locale']->number_format = $this->separators;

		parent::tear_down();
	}

	public function test_a_price_takes_the_language_locale_and_the_market_currency(): void {
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( self::currency( 'de_DE', 1299, 'EUR' ), sitechorus_format_price( 1299 ), 'German: euros in de_DE.' );
		$this->assertSame( self::currency( 'de_DE', 1299.5, 'EUR' ), sitechorus_format_price( '1299.5' ), 'A numeric string is a number.' );

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( self::currency( 'de_AT', 1299, 'EUR' ), sitechorus_format_price( 1299 ), 'German (Austria): euros in de_AT.' );
		$this->assertNotSame( sitechorus_format_price( 1299, null, 'de' ), sitechorus_format_price( 1299 ), 'ICU writes euros differently in Austria.' );
		$this->assertSame( self::currency( 'de_DE', 1299, 'EUR' ), sitechorus_format_price( 1299, null, 'de' ), 'Another language, named.' );
		$this->assertSame( self::currency( 'de_AT', 49.9, 'USD' ), sitechorus_format_price( 49.9, 'usd' ), 'A given currency wins.' );
		$this->assertSame( self::currency( 'de_AT', 49.9, 'EUR' ), sitechorus_format_price( 49.9, 'dollars' ), 'A currency that is no code is not taken.' );
	}

	public function test_swiss_prices_in_their_own_currency_and_in_the_one_they_borrow(): void {
		$this->add_switzerland();
		$this->change_edition(
			'de-ch',
			array(
				'state'  => 'hidden',
				'market' => array(
					'country'  => 'CH',
					'currency' => 'CHF',
				),
			)
		);

		$this->as_role(
			'administrator',
			function (): void {
				$this->visit( 'http://example.org/ch/' );
				$this->assertSame( 'de-ch', sitechorus_edition() );
				$this->assertSame( self::currency( 'de_CH', 1299, 'CHF' ), sitechorus_format_price( 1299 ) );
			}
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame( self::currency( 'de_CH', 1299, 'CHF' ), sitechorus_format_price( 1299, null, 'de-ch' ), 'A named hidden language keeps its own details, so a market can be rendered before launch.' );

		$this->change_edition( 'de-ch', array( 'market' => array( 'country' => 'CH' ) ) );
		$this->assertSame( self::currency( 'de_CH', 1299, 'EUR' ), sitechorus_format_price( 1299, null, 'de-ch' ), 'Without a currency of its own it borrows German (Austria)\'s euros.' );
	}

	public function test_hidden_languages_further_down_the_chain_are_skipped_for_visitors(): void {
		$this->add_switzerland();
		$this->change_edition(
			'de-at',
			array(
				'state'  => 'hidden',
				'market' => array(
					'country'  => 'AT',
					'currency' => 'CHF',
				),
			)
		);

		$this->visit( 'http://example.org/ch/' );
		$this->assertSame( self::currency( 'de_CH', 10, 'EUR' ), sitechorus_format_price( 10 ), 'Visitors skip the hidden German (Austria) and get German\'s euros.' );

		$this->as_role(
			'administrator',
			function (): void {
				$this->visit( 'http://example.org/ch/' );
				$this->assertSame( self::currency( 'de_CH', 10, 'CHF' ), sitechorus_format_price( 10 ), 'Someone who may see it gets its currency.' );
			}
		);
	}

	public function test_without_a_currency_a_price_is_the_number_alone(): void {
		$this->visit( 'http://example.org/' );

		$this->assertSame( self::decimal( 'en_US', 1299, 2 ), sitechorus_format_price( 1299 ), 'English has no market details.' );
		$this->assertSame( self::decimal( 'en_US', 1299, 2 ), sitechorus_format_price( 1299, null, 'xx' ), 'An unknown language gets the defaults.' );
		$this->assertSame( self::decimal( 'en_US', 1299, 2 ), sitechorus_format_price( 1299, '' ), 'An empty currency is none.' );
	}

	public function test_values_that_are_not_numbers_come_back_as_given(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( 'auf Anfrage', sitechorus_format_price( 'auf Anfrage' ) );
		$this->assertSame( '', sitechorus_format_price( '' ) );
		$this->assertSame( '12 kg', sitechorus_format_number( '12 kg', 1 ) );
	}

	public function test_numbers_follow_the_language(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( self::decimal( 'de_AT', 1299, 0 ), sitechorus_format_number( 1299 ) );
		$this->assertSame( self::decimal( 'de_AT', 1299.456, 2 ), sitechorus_format_number( 1299.456, 2 ) );
		$this->assertSame( self::decimal( 'de_DE', 2.5, 0 ), sitechorus_format_number( 2.5, 0, 'de' ) );
		$this->assertSame( '3', sitechorus_format_number( 2.5, 0, 'de' ), 'Halves round up, as without intl.' );
		$this->assertSame( self::decimal( 'de_AT', 7, 0 ), sitechorus_format_number( 7, -2 ), 'Fewer than no decimals are none.' );
	}

	public function test_without_intl_the_served_language_separators_and_the_code(): void {
		MarketFormats::use_intl( false );
		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( '1.299,00 EUR', sitechorus_format_price( 1299 ) );
		$this->assertSame( '1.299,00 CHF', sitechorus_format_price( 1299, 'CHF' ) );
		$this->assertSame( '1.299,5', sitechorus_format_number( 1299.5, 1 ) );

		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => ',',
			'decimal_point' => '.',
		);
		$this->visit( 'http://example.org/' );
		$this->assertSame( '1,299.00', sitechorus_format_price( 1299 ), 'Without a currency anywhere, the number alone.' );
		$this->assertSame( '1,299.00 EUR', sitechorus_format_price( 1299, null, 'de-at' ), 'A named language gets the served language\'s separators.' );
	}

	public function test_without_intl_a_price_has_its_currencys_own_decimals(): void {
		$this->visit( 'http://example.org/de/' );
		$with_intl = array(
			'yen'   => sitechorus_format_price( 1299.5, 'JPY' ),
			'dinar' => sitechorus_format_price( 12.3456, 'KWD' ),
		);
		$this->assertSame( self::currency( 'de_DE', 1299.5, 'JPY' ), $with_intl['yen'] );

		MarketFormats::use_intl( false );
		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);

		$this->assertSame( '1.299 JPY', sitechorus_format_price( 1299, 'JPY' ), 'Yen have no decimals.' );
		$this->assertSame( '1.300 JPY', sitechorus_format_price( 1299.5, 'JPY' ), 'Halves round up.' );
		$this->assertSame( '1.299 KRW', sitechorus_format_price( '1299', 'krw' ) );
		$this->assertSame( '12,346 KWD', sitechorus_format_price( 12.3456, 'KWD' ), 'Kuwaiti dinars have three decimals.' );
		$this->assertSame( '1.299,00 EUR', sitechorus_format_price( 1299 ), 'Most currencies have two.' );

		// Both forms write the same digits; only the symbol and the spaces differ.
		$digits = static fn ( string $price ): string => (string) preg_replace( '/[^0-9,]/', '', $price );
		$this->assertSame( $digits( $with_intl['yen'] ), $digits( sitechorus_format_price( 1299.5, 'JPY' ) ) );
		$this->assertSame( $digits( $with_intl['dinar'] ), $digits( sitechorus_format_price( 12.3456, 'KWD' ) ) );
	}

	public function test_unit_conversions_are_asked_along_the_chain(): void {
		$asked = array();
		add_filter(
			'sitechorus_convert_unit',
			static function ( $converted, float $value, string $unit, string $edition ) use ( &$asked ) {
				$asked[] = $edition;

				return match ( $edition ) {
					// Wrong answers are skipped: no unit, a value that is no number, no array.
					'de-at' => array( 'value' => $value * 18 ),
					'de'    => 'mmol/L' === $unit ? array(
						'value' => $value * 18,
						'unit'  => 'mg/dL',
					) : array(
						'value' => 'many',
						'unit'  => 'mg',
					),
					default => 'nonsense',
				};
			},
			10,
			4
		);

		$this->visit( 'http://example.org/at/' );

		$this->assertSame(
			array(
				'value' => 108.0,
				'unit'  => 'mg/dL',
			),
			sitechorus_convert_unit( 6.0, 'mmol/L' )
		);
		$this->assertSame( array( 'de-at', 'de' ), $asked, 'German (Austria) first, then German, which answers.' );

		$asked = array();
		$this->assertSame(
			array(
				'value' => 5.5,
				'unit'  => 'kg',
			),
			sitechorus_convert_unit( 5.5, 'kg' ),
			'Without a good answer the value stays in its unit.'
		);
		$this->assertSame( array( 'de-at', 'de', 'en' ), $asked );

		$this->assertSame(
			array(
				'value' => 6.0,
				'unit'  => 'mmol/L',
			),
			sitechorus_convert_unit( 6.0, 'mmol/L', 'xx' ),
			'An unknown language asks nothing.'
		);
	}

	public function test_a_module_comes_from_the_nearest_language_that_answers(): void {
		$asked = array();
		add_filter(
			'sitechorus_market_module',
			static function ( $html, string $type, array $args, string $edition ) use ( &$asked ) {
				$asked[] = $edition;

				if ( 'offers' !== $type ) {
					return $html;
				}

				return match ( $edition ) {
					'de-at' => array( 'not', 'html' ),
					'de'    => '<div class="offers">' . esc_html( (string) ( $args['product'] ?? '' ) ) . '</div>',
					default => $html,
				};
			},
			10,
			4
		);

		$this->visit( 'http://example.org/at/' );

		$this->assertSame( '<div class="offers">Handmühle</div>', sitechorus_market_module( 'offers', array( 'product' => 'Handmühle' ) ), 'German fills the gap in German (Austria).' );
		$this->assertSame( array( 'de-at', 'de' ), $asked );
		$this->assertSame( '', sitechorus_market_module( 'partner_form' ), 'No language answers.' );
		$this->assertSame( '', sitechorus_market_module( 'offers', array(), 'xx' ), 'An unknown language gets no module.' );

		add_filter( 'sitechorus_market_module', static fn ( $html, string $type, array $args, string $edition ): string => 'offers' === $type && 'de-at' === $edition ? '<p>AT</p>' : ( is_string( $html ) ? $html : '' ), 20, 4 );
		$this->assertSame( '<p>AT</p>', sitechorus_market_module( 'offers' ), 'The nearer language wins.' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( '', sitechorus_market_module( 'offers' ), 'English\'s chain is English alone.' );
	}

	public function test_the_helpers_make_no_query(): void {
		global $wpdb;

		add_filter( 'sitechorus_convert_unit', static fn () => null, 10, 0 );
		$this->visit( 'http://example.org/at/' );
		$before = $wpdb->num_queries;

		sitechorus_format_price( 1299 );
		sitechorus_format_price( 1299, 'CHF', 'de' );
		sitechorus_format_number( 1299, 2 );
		sitechorus_convert_unit( 6.0, 'mmol/L' );
		sitechorus_market_module( 'offers' );

		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * What `NumberFormatter` writes for an amount in a currency.
	 *
	 * @param string    $locale   Locale.
	 * @param float|int $amount   Amount.
	 * @param string    $currency Currency code.
	 * @return string
	 */
	private static function currency( string $locale, float|int $amount, string $currency ): string {
		$formatter = new NumberFormatter( $locale, NumberFormatter::CURRENCY );
		$formatter->setAttribute( NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP );

		return (string) $formatter->formatCurrency( (float) $amount, $currency );
	}

	/**
	 * What `NumberFormatter` writes for a number with a number of decimals.
	 *
	 * @param string    $locale   Locale.
	 * @param float|int $number   Number.
	 * @param int       $decimals Decimals.
	 * @return string
	 */
	private static function decimal( string $locale, float|int $number, int $decimals ): string {
		$formatter = new NumberFormatter( $locale, NumberFormatter::DECIMAL );
		$formatter->setAttribute( NumberFormatter::MIN_FRACTION_DIGITS, $decimals );
		$formatter->setAttribute( NumberFormatter::MAX_FRACTION_DIGITS, $decimals );
		$formatter->setAttribute( NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP );

		return (string) $formatter->format( (float) $number );
	}
}
