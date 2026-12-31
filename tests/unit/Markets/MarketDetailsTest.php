<?php
/**
 * Market details resolved along a language's fallback chain.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Markets;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Markets\MarketDetails;

final class MarketDetailsTest extends TestCase {

	/**
	 * A language, with market details or without.
	 *
	 * @param string                    $id     ID and language tag.
	 * @param array<string, mixed>|null $market Market details as stored.
	 */
	private function edition( string $id, ?array $market = null ): Edition {
		return EditionValidator::edition_from_input(
			array(
				'id'       => $id,
				'language' => $id,
				'locale'   => str_replace( '-', '_', $id ),
				'name'     => $id,
				'market'   => $market,
			)
		);
	}

	/**
	 * German (Switzerland) without details, German (Austria) with its own
	 * country, partner tag and VAT rate but no currency, and German with
	 * everything and a hotline: nearest first.
	 *
	 * @return list<Edition>
	 */
	private function chain(): array {
		return array(
			$this->edition( 'de-ch' ),
			$this->edition(
				'de-at',
				array(
					'country' => 'AT',
					'data'    => array(
						'partner_tag' => 'at-21',
						'vat_rate'    => 20,
					),
				)
			),
			$this->edition(
				'de',
				array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array(
						'partner_tag' => 'de-21',
						'hotline'     => '+49 30 1234',
						'shipping'    => true,
					),
				)
			),
		);
	}

	public function test_each_detail_comes_from_the_nearest_language_that_has_it(): void {
		$this->assertSame(
			array(
				'edition'  => 'de-ch',
				'country'  => 'AT',
				'currency' => 'EUR',
				'units'    => 'metric',
				'data'     => array(
					'partner_tag' => 'at-21',
					'vat_rate'    => 20,
					'hotline'     => '+49 30 1234',
					'shipping'    => true,
				),
			),
			MarketDetails::merged( $this->chain() ),
			'The data merges along the chain, the nearer language winning, and values keep their type.'
		);
	}

	public function test_a_chain_without_market_details_has_none(): void {
		$this->assertNull( MarketDetails::merged( array() ) );
		$this->assertNull( MarketDetails::merged( array( $this->edition( 'de-ch' ), $this->edition( 'de' ) ) ) );
	}

	public function test_one_value_comes_from_the_nearest_language_or_the_default(): void {
		$chain = $this->chain();

		$this->assertSame( 'AT', MarketDetails::value_in( $chain, 'country' ) );
		$this->assertSame( 'EUR', MarketDetails::value_in( $chain, 'currency' ), 'German (Austria) has no currency, so German\'s fills the gap.' );
		$this->assertSame( 'at-21', MarketDetails::value_in( $chain, 'partner_tag' ) );
		$this->assertSame( '+49 30 1234', MarketDetails::value_in( $chain, 'hotline' ) );
		$this->assertSame( 20, MarketDetails::value_in( $chain, 'vat_rate' ) );
		$this->assertSame( 'none', MarketDetails::value_in( $chain, 'regulator', 'none' ) );
		$this->assertNull( MarketDetails::value_in( array( $this->edition( 'de-ch' ) ), 'country' ) );
	}
}
