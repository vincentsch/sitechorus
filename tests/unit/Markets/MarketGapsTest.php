<?php
/**
 * What a market language takes from the languages further down its chain,
 * and the currency it uses.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Markets;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Markets\MarketGaps;

final class MarketGapsTest extends TestCase {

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
	 * German, with a currency, a partner tag, a hotline and a flag.
	 */
	private function german(): Edition {
		return $this->edition(
			'de',
			array(
				'country'  => 'DE',
				'currency' => 'EUR',
				'data'     => array(
					'partner_tag'  => 'mahlgrad-de-21',
					'hotline'      => '+49 30 1234',
					'members_only' => true,
				),
			)
		);
	}

	/**
	 * What a chain's first language takes, as language ID, currency and keys.
	 *
	 * @param list<Edition> $chain Chain.
	 * @return list<array{from:string,currency:string|null,keys:list<string>}>
	 */
	private function taken( array $chain ): array {
		return array_map(
			static fn ( array $entry ): array => array(
				'from'     => $entry['from']->id,
				'currency' => $entry['currency'],
				'keys'     => $entry['keys'],
			),
			MarketGaps::taken( $chain )
		);
	}

	public function test_a_language_takes_the_keys_it_lacks_and_the_currency_it_has_not(): void {
		$austria = $this->edition(
			'de-at',
			array(
				'country' => 'AT',
				'data'    => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);

		$this->assertSame(
			array(
				array(
					'from'     => 'de',
					'currency' => 'EUR',
					'keys'     => array( 'hotline', 'members_only' ),
				),
			),
			$this->taken( array( $austria, $this->german() ) )
		);
	}

	public function test_its_own_value_settles_a_detail_even_when_it_is_the_same(): void {
		$austria = $this->edition(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'data'     => array(
					'partner_tag'  => 'mahlgrad-at-21',
					'hotline'      => '+49 30 1234',
					'members_only' => false,
				),
			)
		);

		$this->assertSame( array(), $this->taken( array( $austria, $this->german() ) ) );
	}

	public function test_each_detail_is_taken_from_the_nearest_language_that_has_it(): void {
		$switzerland = $this->edition( 'de-ch', array( 'country' => 'CH' ) );
		$austria     = $this->edition(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'data'     => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);
		$plain       = $this->edition( 'de-li' );

		$this->assertSame(
			array(
				array(
					'from'     => 'de-at',
					'currency' => 'EUR',
					'keys'     => array( 'partner_tag' ),
				),
				array(
					'from'     => 'de',
					'currency' => null,
					'keys'     => array( 'hotline', 'members_only' ),
				),
			),
			$this->taken( array( $switzerland, $austria, $plain, $this->german() ) ),
			'A language without market details in between lends nothing.'
		);
	}

	public function test_nothing_is_taken_without_market_details_further_down(): void {
		$austria = $this->edition( 'de-at', array( 'country' => 'AT' ) );

		$this->assertSame( array(), $this->taken( array( $austria ) ) );
		$this->assertSame( array(), $this->taken( array( $austria, $this->edition( 'de' ) ) ) );
		$this->assertSame( array(), $this->taken( array( $this->edition( 'nl' ), $this->edition( 'en' ) ) ) );
	}

	/**
	 * The currency a chain's first language uses, as code and lending language ID.
	 *
	 * @param list<Edition> $chain Chain.
	 * @return array{code:string,from:string|null}|null
	 */
	private function in_use( array $chain ): ?array {
		$found = MarketGaps::currency_in_use( $chain );

		return null === $found ? null : array(
			'code' => $found['code'],
			'from' => $found['from']?->id,
		);
	}

	public function test_a_language_uses_its_own_currency_else_the_nearest_one_down_its_chain(): void {
		$own      = $this->edition(
			'de-ch',
			array(
				'country'  => 'CH',
				'currency' => 'CHF',
			)
		);
		$borrows  = $this->edition( 'de-ch', array( 'country' => 'CH' ) );
		$austria  = $this->edition(
			'de-at',
			array(
				'country' => 'AT',
				'data'    => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);
		$no_money = $this->edition( 'de', array( 'country' => 'DE' ) );

		$this->assertSame(
			array(
				'code' => 'CHF',
				'from' => null,
			),
			$this->in_use( array( $own, $austria, $this->german() ) ),
			'Its own currency, even where the chain has another.'
		);
		$this->assertSame(
			array(
				'code' => 'EUR',
				'from' => 'de',
			),
			$this->in_use( array( $borrows, $austria, $this->edition( 'de-li' ), $this->german() ) ),
			'Languages without a currency, or without market details, lend none.'
		);
		$this->assertNull( $this->in_use( array( $borrows, $austria, $no_money ) ), 'Nobody has a currency.' );
		$this->assertNull( $this->in_use( array( $borrows ) ) );
	}
}
