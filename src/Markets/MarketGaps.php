<?php
/**
 * Market setups that do less than they seem to: the market gaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Screens;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Settings\Settings;

/**
 * The market gaps of a site, setup warnings for people who manage
 * SiteChorus (`GET /status`, the Overview's "Your site" card,
 * `wp sitechorus status` and the SEO check), each reported once:
 *
 * - `market_currency_unusual`, one per market language whose currency in
 *   use, its own or the one it borrows along its fallback chain, is not
 *   the usual currency of its country (`Countries::currency_of()`).
 *   Borrowing details along the chain is what the chain is for, so a
 *   borrowed detail is no gap by itself: Austria taking German's euro is
 *   fine, Switzerland taking it is not. A language that uses no currency
 *   at all, and a country the table knows no usual currency for, give
 *   none.
 * - `market_pages_no_kinds`, once for the site, when languages show market
 *   pages but no post type and no taxonomy is chosen for them.
 * - `market_pages_no_source`, one per language that shows market pages but
 *   has no language of its base language in its chain, so it shows none.
 *
 * What a language borrows is also said where each detail is edited, in
 * its Market group (`borrowed()`).
 *
 * Reads the editions document and the settings only, never a query. Chains
 * are the public view's, as visitors get them once the language is live.
 *
 * @phpstan-type Action array{label:string,url:string,api:string|null}
 * @phpstan-type Gap array{kind:string,sentence:string,edition:string|null,editions?:list<string>,action:Action}
 * @phpstan-type Taken array{from:Edition,currency:string|null,keys:list<string>}
 */
final class MarketGaps {

	/**
	 * A currency in use that is not the usual one of the language's country.
	 */
	public const CURRENCY_UNUSUAL = 'market_currency_unusual';

	/**
	 * Languages show market pages, but no kind of page is chosen.
	 */
	public const PAGES_NO_KINDS = 'market_pages_no_kinds';

	/**
	 * A language shows market pages, but no language of its chain has its
	 * base language.
	 */
	public const PAGES_NO_SOURCE = 'market_pages_no_source';

	/**
	 * The kinds of gap, in the order they are reported.
	 */
	public const KINDS = array( self::CURRENCY_UNUSUAL, self::PAGES_NO_KINDS, self::PAGES_NO_SOURCE );

	/**
	 * Most keys a sentence names; it counts the others.
	 */
	private const NAMED = 3;

	/**
	 * Editions.
	 *
	 * @var EditionsDocument
	 */
	private EditionsDocument $document;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Create the finder.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param Settings         $settings Settings.
	 */
	public function __construct( EditionsDocument $document, Settings $settings ) {
		$this->document = $document;
		$this->settings = $settings;
	}

	/**
	 * The gaps of the languages a caller may see, in the order of `KINDS`,
	 * then of the languages.
	 *
	 * @param bool $sees_hidden Whether the caller may see hidden languages.
	 * @return list<Gap>
	 */
	public function find( bool $sees_hidden ): array {
		$languages = array_values( array_filter( $this->document->all(), static fn ( Edition $edition ): bool => $sees_hidden || $edition->is_live() ) );

		return array_merge( $this->unusual( $languages ), $this->no_kinds( $languages ), $this->no_source( $languages ) );
	}

	/**
	 * What the first language of a chain takes from the languages after it:
	 * per language that lends something, in the chain's order, the currency
	 * (when the first has none of its own) and the keys of `data` the first
	 * lacks, each from the nearest language that has it.
	 *
	 * @param Edition[] $chain Chain, the language first.
	 * @phpstan-param list<Edition> $chain
	 * @return list<Taken>
	 */
	public static function taken( array $chain ): array {
		$own      = $chain[0]->market ?? array();
		$currency = is_string( $own['currency'] ?? null );
		$known    = array();
		$taken    = array();

		foreach ( array_keys( (array) ( $own['data'] ?? array() ) ) as $key ) {
			$known[ (string) $key ] = true;
		}

		foreach ( array_slice( $chain, 1 ) as $language ) {
			if ( null === $language->market ) {
				continue;
			}

			$entry = array(
				'from'     => $language,
				'currency' => null,
				'keys'     => array(),
			);

			if ( ! $currency && is_string( $language->market['currency'] ?? null ) ) {
				$entry['currency'] = $language->market['currency'];
				$currency          = true;
			}

			foreach ( array_keys( (array) ( $language->market['data'] ?? array() ) ) as $key ) {
				if ( ! isset( $known[ (string) $key ] ) ) {
					$entry['keys'][]        = (string) $key;
					$known[ (string) $key ] = true;
				}
			}

			if ( null !== $entry['currency'] || array() !== $entry['keys'] ) {
				$taken[] = $entry;
			}
		}//end foreach

		return $taken;
	}

	/**
	 * The currency a chain's first language uses: its own, else the one it
	 * borrows from the nearest language down the chain that has one (a
	 * language without market details in between lends nothing), or null
	 * when it uses none.
	 *
	 * @param Edition[] $chain Chain, the language first.
	 * @phpstan-param list<Edition> $chain
	 * @return array{code:string,from:Edition|null}|null `from` is null for its own currency.
	 */
	public static function currency_in_use( array $chain ): ?array {
		$own = $chain[0]->market['currency'] ?? null;

		if ( is_string( $own ) ) {
			return array(
				'code' => $own,
				'from' => null,
			);
		}

		foreach ( self::taken( $chain ) as $entry ) {
			if ( null !== $entry['currency'] ) {
				return array(
					'code' => $entry['currency'],
					'from' => $entry['from'],
				);
			}
		}

		return null;
	}

	/**
	 * What a market language borrows, in the lines its Market group shows
	 * where each detail is edited: the currency, when it has none of its
	 * own ("Uses German's currency, Euro."), and per lending language the
	 * keys of `data` it takes ("Uses German's hotline.", "Uses German's
	 * details: hotline and partner_tag."). A language without market
	 * details of its own borrows nothing here.
	 *
	 * @param Edition          $edition  Language.
	 * @param EditionsDocument $document Editions.
	 * @return array{currency:string,details:list<string>} `currency` is '' when it borrows none.
	 */
	public static function borrowed( Edition $edition, EditionsDocument $document ): array {
		$lines = array(
			'currency' => '',
			'details'  => array(),
		);

		if ( null === $edition->market ) {
			return $lines;
		}

		foreach ( self::taken( FallbackChain::of( $edition, $document, true ) ) as $entry ) {
			$from = $entry['from']->name;
			$keys = $entry['keys'];

			if ( null !== $entry['currency'] ) {
				/* translators: 1: Language name, such as "German", 2: Currency name, such as "Euro". */
				$lines['currency'] = sprintf( __( 'Uses %1$s\'s currency, %2$s.', 'sitechorus' ), $from, Countries::currency_name( $entry['currency'] ) );
			}

			if ( 1 === count( $keys ) ) {
				/* translators: 1: Language name, such as "German", 2: Key of an extra market detail, such as "hotline". */
				$lines['details'][] = sprintf( __( 'Uses %1$s\'s %2$s.', 'sitechorus' ), $from, $keys[0] );
			} elseif ( array() !== $keys ) {
				/* translators: 1: Language name, such as "German", 2: Keys of extra market details, such as "hotline and partner_tag". */
				$lines['details'][] = sprintf( __( 'Uses %1$s\'s details: %2$s.', 'sitechorus' ), $from, self::named( $keys ) );
			}
		}

		return $lines;
	}

	/**
	 * `market_currency_unusual`: "German (Switzerland) uses German's
	 * currency, Euro, but Switzerland usually uses Swiss Franc.", or for a
	 * currency of its own "German (Switzerland) uses Euro, but Switzerland
	 * usually uses Swiss Franc."
	 *
	 * @param Edition[] $languages Languages the caller may see.
	 * @phpstan-param list<Edition> $languages
	 * @return list<Gap>
	 */
	private function unusual( array $languages ): array {
		$gaps = array();

		foreach ( $languages as $edition ) {
			$country = $edition->market['country'] ?? null;
			$usual   = is_string( $country ) ? Countries::currency_of( $country ) : null;
			$in_use  = null === $usual ? null : self::currency_in_use( FallbackChain::of( $edition, $this->document, true ) );

			if ( null === $usual || null === $in_use || $usual === $in_use['code'] ) {
				continue;
			}

			$currency = Countries::currency_name( $in_use['code'] );
			$place    = Countries::country_name( (string) $country );
			$expected = Countries::currency_name( $usual );

			$gaps[] = array(
				'kind'     => self::CURRENCY_UNUSUAL,
				'sentence' => null === $in_use['from']
					/* translators: 1: Language name, such as "German (Switzerland)", 2: Currency name, such as "Euro", 3: Country name, such as "Switzerland", 4: Name of the country's usual currency, such as "Swiss Franc". */
					? sprintf( __( '%1$s uses %2$s, but %3$s usually uses %4$s.', 'sitechorus' ), $edition->name, $currency, $place, $expected )
					/* translators: 1: Language name, such as "German (Switzerland)", 2: Name of the language it borrows the currency from, such as "German", 3: Currency name, such as "Euro", 4: Country name, such as "Switzerland", 5: Name of the country's usual currency, such as "Swiss Franc". */
					: sprintf( __( '%1$s uses %2$s\'s currency, %3$s, but %4$s usually uses %5$s.', 'sitechorus' ), $edition->name, $in_use['from']->name, $currency, $place, $expected ),
				'edition'  => $edition->id,
				'action'   => self::action(
					/* translators: %s: Language name, such as "German (Switzerland)". */
					sprintf( __( 'Edit %s', 'sitechorus' ), $edition->name ),
					self::language_page( $edition, 'sitechorus-market-title' ),
					'PUT /editions/' . $edition->id . '/market'
				),
			);
		}//end foreach

		return $gaps;
	}

	/**
	 * `market_pages_no_kinds`: "German (Austria) shows no market pages yet:
	 * no kind of page is chosen."
	 *
	 * @param Edition[] $languages Languages the caller may see.
	 * @phpstan-param list<Edition> $languages
	 * @return list<Gap>
	 */
	private function no_kinds( array $languages ): array {
		if ( array() !== $this->settings->market_page_post_types || array() !== $this->settings->market_page_taxonomies ) {
			return array();
		}

		$showing = array_values( array_filter( $languages, fn ( Edition $edition ): bool => $this->shows_market_pages( $edition ) ) );

		if ( array() === $showing ) {
			return array();
		}

		$ids = array_map( static fn ( Edition $edition ): string => $edition->id, $showing );

		return array(
			array(
				'kind'     => self::PAGES_NO_KINDS,
				/* translators: %s: Language names, such as "German (Austria)" or "German (Austria) and German (Switzerland)". */
				'sentence' => sprintf( _n( '%s shows no market pages yet: no kind of page is chosen.', '%s show no market pages yet: no kind of page is chosen.', count( $showing ), 'sitechorus' ), wp_sprintf_l( '%l', array_map( static fn ( Edition $edition ): string => $edition->name, $showing ) ) ),
				'edition'  => 1 === count( $ids ) ? $ids[0] : null,
				'editions' => $ids,
				'action'   => self::action( __( 'Choose kinds of pages', 'sitechorus' ), NotInMarket::card(), 'PATCH /settings' ),
			),
		);
	}

	/**
	 * `market_pages_no_source`, in the sentence the language's page shows:
	 * "German (Austria) shows no market pages yet: none of the languages it
	 * falls back to is in German. …"
	 *
	 * @param Edition[] $languages Languages the caller may see.
	 * @phpstan-param list<Edition> $languages
	 * @return list<Gap>
	 */
	private function no_source( array $languages ): array {
		$gaps = array();

		foreach ( $languages as $edition ) {
			if ( ! $this->shows_market_pages( $edition ) || null !== FallbackChain::stand_in( $edition, 'market_pages', $this->document ) ) {
				continue;
			}

			$gaps[] = array(
				'kind'     => self::PAGES_NO_SOURCE,
				'sentence' => Labels::policy_text( $edition, $this->document ),
				'edition'  => $edition->id,
				'action'   => self::action(
					/* translators: %s: Language name, such as "German (Austria)". */
					sprintf( __( 'Edit %s', 'sitechorus' ), $edition->name ),
					self::language_page( $edition, 'sitechorus-fallback-edition' ),
					'PATCH /editions/' . $edition->id
				),
			);
		}

		return $gaps;
	}

	/**
	 * Whether a language shows market pages. The main language never does.
	 *
	 * @param Edition $edition Language.
	 * @return bool
	 */
	private function shows_market_pages( Edition $edition ): bool {
		return 'market_pages' === $edition->content_policy && ! $this->document->is_main( $edition->id );
	}

	/**
	 * Keys as a list that names at most three: "partner_tag, hotline,
	 * shop_url, and 2 more".
	 *
	 * @param string[] $keys Keys.
	 * @phpstan-param list<string> $keys
	 * @return string
	 */
	private static function named( array $keys ): string {
		$more = count( $keys ) - self::NAMED;

		if ( $more > 0 ) {
			$keys = array_slice( $keys, 0, self::NAMED );
			/* translators: %s: Number of further extra market details. */
			$keys[] = sprintf( _n( '%s more', '%s more', $more, 'sitechorus' ), number_format_i18n( $more ) );
		}

		return wp_sprintf_l( '%l', $keys );
	}

	/**
	 * A language's page on the Languages screen, at one of its fields.
	 *
	 * @param Edition $edition Language.
	 * @param string  $anchor  ID of the field or group.
	 * @return string
	 */
	private static function language_page( Edition $edition, string $anchor ): string {
		return Screens::url(
			Screens::LANGUAGES,
			array(
				'view'    => 'edit',
				'edition' => $edition->id,
			)
		) . '#' . $anchor;
	}

	/**
	 * An action: its label, the screen it lives on, and the API route that
	 * does the same.
	 *
	 * @param string $label Label.
	 * @param string $url   Screen address.
	 * @param string $api   Method and route.
	 * @return Action
	 */
	private static function action( string $label, string $url, string $api ): array {
		return array(
			'label' => $label,
			'url'   => $url,
			'api'   => $api,
		);
	}
}
