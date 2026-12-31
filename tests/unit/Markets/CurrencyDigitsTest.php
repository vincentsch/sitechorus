<?php
/**
 * A price written without `intl` has as many decimals as ICU writes for
 * its currency: the list `MarketFormats` keeps matches ICU for every
 * currency of the bundled table.
 *
 * The data files exit without WordPress, so the test runs in its own
 * process with ABSPATH set there, and no other test sees it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Markets;

use NumberFormatter;
use PHPUnit\Framework\TestCase;
use SiteChorus\Markets\Countries;
use SiteChorus\Markets\MarketFormats;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CurrencyDigitsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( NumberFormatter::class ) ) {
			$this->markTestSkipped( 'PHP\'s intl extension is not installed.' );
		}

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', dirname( __DIR__, 3 ) . '/' );
		}
	}

	public function test_every_currency_has_the_decimals_icu_writes_for_a_price(): void {
		$currencies = array_keys( Countries::currencies() );
		$this->assertGreaterThan( 150, count( $currencies ) );

		$differ = array();

		foreach ( $currencies as $code ) {
			$formatter = new NumberFormatter( 'en_US@currency=' . $code, NumberFormatter::CURRENCY );
			$icu       = (int) $formatter->getAttribute( NumberFormatter::FRACTION_DIGITS );

			if ( MarketFormats::currency_digits( $code ) !== $icu ) {
				$differ[] = $code . ': ICU ' . $icu . ', SiteChorus ' . MarketFormats::currency_digits( $code );
			}
		}

		$this->assertSame( array(), $differ, 'ICU ' . INTL_ICU_VERSION );
		$this->assertSame( 0, MarketFormats::currency_digits( 'JPY' ) );
		$this->assertSame( 3, MarketFormats::currency_digits( 'KWD' ) );
		$this->assertSame( 2, MarketFormats::currency_digits( 'EUR' ) );
		$this->assertSame( 2, MarketFormats::currency_digits( 'XYZ' ), 'A code SiteChorus does not know has two.' );
	}
}
