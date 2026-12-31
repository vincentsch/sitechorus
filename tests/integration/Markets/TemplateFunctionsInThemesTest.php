<?php
/**
 * The market template functions as a theme calls them: whatever it passes,
 * nothing throws. Numbers are formatted, other text comes back as given,
 * and `null`, booleans, arrays and objects give `''`.
 *
 * This file has no `strict_types` on purpose: themes do not declare it, so
 * PHP coerces their arguments, and the calls below are made the same way.
 *
 * @package SiteChorus\Tests
 */

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Markets\MarketFormats;
use SiteChorus\Tests\Support\MarketsTestCase;
use stdClass;

/**
 * English at the root, German at /de/ with Germany's details (euro) and
 * German (Austria) at /at/, which borrows the euro from German.
 */
final class TemplateFunctionsInThemesTest extends MarketsTestCase {

	/**
	 * The languages the filter `sitechorus_convert_unit` was asked about.
	 *
	 * @var list<string>
	 */
	private array $asked = array();

	/**
	 * WordPress's separators before a test set them.
	 *
	 * @var array<string,string>
	 */
	private array $separators = array();

	public function set_up(): void {
		parent::set_up();

		$this->separators = $GLOBALS['wp_locale']->number_format;

		$this->use_permalinks( '/%postname%/' );
		$this->change_edition(
			'de',
			array(
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
				),
			)
		);
		add_filter( 'sitechorus_convert_unit', array( $this, 'convert' ), 10, 4 );
		$this->visit( 'http://example.org/at/' );
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_convert_unit', array( $this, 'convert' ), 10 );
		MarketFormats::use_intl( null );
		$GLOBALS['wp_locale']->number_format = $this->separators;

		parent::tear_down();
	}

	/**
	 * Kilograms in pounds, for every language.
	 *
	 * @param mixed  $converted An earlier answer.
	 * @param float  $value     Value.
	 * @param string $unit      Unit.
	 * @param string $edition   Language ID.
	 * @return mixed
	 */
	public function convert( $converted, $value, $unit, $edition ) {
		$this->asked[] = $edition;

		return 'kg' === $unit ? array(
			'value' => round( $value * 2.20462, 1 ),
			'unit'  => 'lb',
		) : $converted;
	}

	/**
	 * Values a theme passes when a field is empty or missing.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function nothing(): array {
		return array(
			'null'      => array( null ),
			'false'     => array( false ),
			'true'      => array( true ),
			'an array'  => array( array( '12' ) ),
			'an object' => array( new stdClass() ),
		);
	}

	/**
	 * @dataProvider nothing
	 *
	 * @param mixed $value Value.
	 */
	public function test_no_value_gives_an_empty_string_and_no_error( $value ): void {
		foreach ( array( true, false ) as $intl ) {
			MarketFormats::use_intl( $intl );

			$this->assertSame( '', sitechorus_format_price( $value ), 'An empty price is not zero.' );
			$this->assertSame( '', sitechorus_format_price( $value, 'JPY', 'de' ) );
			$this->assertSame( '', sitechorus_format_number( $value ) );
			$this->assertSame( '', sitechorus_format_number( $value, 2 ) );
			$this->assertSame(
				array(
					'value' => '',
					'unit'  => 'kg',
				),
				sitechorus_convert_unit( $value, 'kg' )
			);
		}

		$this->assertSame( array(), $this->asked, 'A value that is not a number is not converted.' );
	}

	/**
	 * Values a theme may pass for the currency, the decimals, the unit or
	 * the language.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function other_arguments(): array {
		return array( 'an empty string' => array( '' ) ) + self::nothing();
	}

	/**
	 * @dataProvider other_arguments
	 *
	 * @param mixed $given Value.
	 */
	public function test_any_currency_decimals_unit_or_language_gives_no_error( $given ): void {
		MarketFormats::use_intl( false );
		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);

		$this->assertSame( '1.299,00 EUR', sitechorus_format_price( 1299, $given ), 'A currency that is no code counts as none given: the market\'s.' );
		$this->assertSame( '1.299', sitechorus_format_number( 1299, $given ), 'Decimals that are not a number count as 0.' );
		$this->assertSame(
			array(
				'value' => 1.2,
				'unit'  => true === $given ? '1' : '',
			),
			sitechorus_convert_unit( '1.2', $given ),
			'A unit that is not text, a number or a boolean counts as empty.'
		);

		if ( '' !== $given ) {
			$this->assertSame( '1.299,00 EUR', sitechorus_format_price( 1299, null, $given ), 'A language that is not text is the current one.' );
			$this->assertSame( '1.299', sitechorus_format_number( 1299, 0, $given ) );
			$this->assertSame(
				array(
					'value' => 2.6,
					'unit'  => 'lb',
				),
				sitechorus_convert_unit( '1.2', 'kg', $given )
			);
			$this->assertSame( 'de-at', end( $this->asked ), 'The filter is asked about the current language.' );

			return;
		}

		// An empty language ID names no language, so no market's details count.
		$this->assertSame( '1.299,00', sitechorus_format_price( 1299, null, '' ), 'Without a currency anywhere, the number alone.' );
		$this->assertSame( '1.299', sitechorus_format_number( 1299, 0, '' ) );
		$this->assertSame(
			array(
				'value' => 1.2,
				'unit'  => 'kg',
			),
			sitechorus_convert_unit( '1.2', 'kg', '' )
		);
	}

	public function test_decimals_given_as_text_or_a_fraction_are_read_as_a_whole_number(): void {
		MarketFormats::use_intl( false );
		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);

		$this->assertSame( '1.234,50', sitechorus_format_number( 1234.5, '2' ) );
		$this->assertSame( '1.234,50', sitechorus_format_number( 1234.5, 2.7 ) );
		$this->assertSame( '1.235', sitechorus_format_number( 1234.5, -1 ), 'Less than 0 counts as 0.' );
		$this->assertSame( '1.234,50 EUR', sitechorus_format_price( 1234.5, ' eur ' ), 'A code is read without spaces and case.' );
	}

	public function test_text_that_is_not_a_number_comes_back_as_given(): void {
		$this->assertSame( '', sitechorus_format_price( '' ), 'An empty custom field stays empty.' );
		$this->assertSame( '', sitechorus_format_number( get_post_meta( 0, 'weight', true ), 1 ) );
		$this->assertSame( 'on request', sitechorus_format_price( 'on request' ) );
		$this->assertSame( 'on request', sitechorus_format_number( 'on request', 2 ) );
		$this->assertSame(
			array(
				'value' => 'on request',
				'unit'  => 'kg',
			),
			sitechorus_convert_unit( 'on request', 'kg' )
		);
		$this->assertSame(
			array(
				'value' => '',
				'unit'  => 'kg',
			),
			sitechorus_convert_unit( '', 'kg' ),
			'get_post_meta() gives an empty string for a field that is not set.'
		);
		$this->assertSame( array(), $this->asked );
	}

	public function test_numbers_and_numeric_strings_are_formatted_as_before(): void {
		MarketFormats::use_intl( false );
		$GLOBALS['wp_locale']->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);

		$this->assertSame( '1.299,00 EUR', sitechorus_format_price( '1299' ) );
		$this->assertSame( '1.299,50 EUR', sitechorus_format_price( 1299.5 ) );
		$this->assertSame( '0,00 EUR', sitechorus_format_price( 0 ), 'Zero is a price.' );
		$this->assertSame( '0,00 EUR', sitechorus_format_price( '0' ) );
		$this->assertSame( '1.234,5', sitechorus_format_number( '1234.5', 1 ) );
		$this->assertSame( '3', sitechorus_format_number( 3, '0' ), 'A theme may pass the decimals as text.' );

		$this->assertSame(
			array(
				'value' => 2.6,
				'unit'  => 'lb',
			),
			sitechorus_convert_unit( '1.2', 'kg' ),
			'A numeric string is converted.'
		);
		$this->assertSame( array( 'de-at' ), $this->asked );
	}
}
