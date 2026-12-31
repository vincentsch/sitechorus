<?php
/**
 * The bundled countries and currencies.
 *
 * The data files exit without WordPress, so each test runs in its own
 * process with ABSPATH set there, and no other test sees it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Markets;

use PHPUnit\Framework\TestCase;
use SiteChorus\Markets\Countries;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CountriesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', dirname( __DIR__, 3 ) . '/' );
		}
	}

	public function test_every_country_has_a_name_and_a_currency_of_the_table_or_none(): void {
		$countries  = Countries::all();
		$currencies = Countries::currencies();

		$this->assertCount( 249, $countries, 'Every ISO 3166-1 alpha-2 code.' );
		$this->assertSame( array_keys( $countries ), array_values( array_filter( array_keys( $countries ), static fn ( string $code ): bool => 1 === preg_match( '/^[A-Z]{2}$/', $code ) ) ) );

		foreach ( $countries as $code => $country ) {
			$this->assertNotSame( '', $country['name'], $code );
			$this->assertTrue( null === $country['currency'] || isset( $currencies[ $country['currency'] ] ), $code );
		}

		$this->assertSame(
			array(
				'name'     => 'Austria',
				'currency' => 'EUR',
			),
			$countries['AT']
		);
		$this->assertSame( 'CHF', Countries::currency_of( 'CH' ) );
		$this->assertSame( 'USD', Countries::currency_of( 'US' ) );
		$this->assertSame( 'GBP', Countries::currency_of( 'GB' ) );
		$this->assertSame( 'EUR', Countries::currency_of( 'BG' ), 'Bulgaria has used the euro since 2026.' );
		$this->assertSame( 'XCG', Countries::currency_of( 'CW' ), 'Curaçao has used the Caribbean guilder since 2025.' );
		$this->assertNull( Countries::currency_of( 'AQ' ), 'Antarctica has no currency of its own.' );
		$this->assertNull( Countries::currency_of( 'XK' ) );
		$this->assertSame( 'Bosnia and Herzegovina', $countries['BA']['name'], 'Plain "and" for "&".' );
		$this->assertSame( 'Congo (DRC)', $countries['CD']['name'], 'No " - " separators.' );
		$this->assertSame( 'Hong Kong', $countries['HK']['name'] );
	}

	public function test_currencies_are_the_ones_countries_use_with_their_names(): void {
		$currencies = Countries::currencies();

		$this->assertSame( 'Euro', $currencies['EUR'] );
		$this->assertSame( 'US Dollar', $currencies['USD'] );
		$this->assertArrayHasKey( 'CHE', $currencies, 'Funds codes are in.' );
		$this->assertArrayHasKey( 'ZWG', $currencies );

		foreach ( array( 'XXX', 'XAU', 'XDR', 'XTS', 'CNH', 'ANG', 'BGN', 'HRK' ) as $code ) {
			$this->assertArrayNotHasKey( $code, $currencies, $code );
		}

		$codes  = array_keys( $currencies );
		$sorted = $codes;
		sort( $sorted, SORT_STRING );
		$this->assertSame( $sorted, $codes, 'Ordered by code.' );
		$this->assertTrue( Countries::is_currency( 'EUR' ) );
		$this->assertFalse( Countries::is_currency( 'eur' ) );
		$this->assertTrue( Countries::is_country( 'AT' ) );
		$this->assertFalse( Countries::is_country( 'EU' ) );
	}

	public function test_the_region_of_a_language_tag(): void {
		$this->assertSame( 'AT', Countries::region_of( 'de-AT' ) );
		$this->assertSame( 'GB', Countries::region_of( 'en-gb' ) );
		$this->assertSame( 'TW', Countries::region_of( 'zh-Hant-TW' ) );
		$this->assertNull( Countries::region_of( 'de' ) );
		$this->assertNull( Countries::region_of( 'es-419' ) );
	}

	public function test_names_in_the_admins_language_where_intl_can_name_them(): void {
		$this->assertSame( 'Austria', Countries::country_name( 'AT', 'en_GB' ) );
		$this->assertSame( 'Euro', Countries::currency_name( 'EUR', 'en_US' ) );
		$this->assertSame( 'ZZ', Countries::country_name( 'ZZ', 'en_US' ), 'An unknown code stays a code.' );

		if ( ! class_exists( \Locale::class ) ) {
			$this->markTestSkipped( 'PHP\'s intl extension is not loaded.' );
		}

		$this->assertSame( 'Österreich', Countries::country_name( 'AT', 'de_DE' ) );
		$this->assertSame( 'Schweizer Franken', Countries::currency_name( 'CHF', 'de_DE' ) );
	}

	public function test_choices_are_sorted_by_their_names(): void {
		$english = Countries::choices( 'en_US' );

		$this->assertCount( 249, $english );
		$this->assertSame( array( 'AF', 'AX', 'AL' ), array_slice( array_keys( $english ), 0, 3 ), 'Åland Islands sorts with A.' );
		$this->assertSame( 'Austria', $english['AT'] );

		if ( ! class_exists( \Collator::class ) ) {
			$this->markTestSkipped( 'PHP\'s intl extension is not loaded.' );
		}

		$german   = Countries::choices( 'de_DE' );
		$collator = new \Collator( 'de_DE' );
		$names    = array_values( $german );

		foreach ( array_slice( $names, 1 ) as $index => $name ) {
			$this->assertLessThanOrEqual( 0, $collator->compare( $names[ $index ], $name ), $name );
		}

		$this->assertSame( 'Österreich', $german['AT'] );
	}
}
