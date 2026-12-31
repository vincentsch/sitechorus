<?php
/**
 * Market gaps: what `GET /status`, `wp sitechorus status` and the
 * Overview's "Your site" card tell people who manage SiteChorus about
 * market setups that do less than they seem to.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\Backfill;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Markets\Countries;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\ApiTestCase;

/**
 * The market lab's languages: German with the euro, a partner tag and a
 * hotline, German (Austria) with the euro and the hidden German
 * (Switzerland) with the Swiss franc, each with its own partner tag and no
 * hotline, both falling back to German and showing pages as market pages.
 * Both borrow German's hotline, which is what the chain is for.
 */
final class MarketGapsTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = $this->admin();
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		MarketPages::forget();

		$this->add_edition(
			'de',
			'German',
			true,
			array(
				'locale' => 'de_DE',
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'data'     => array(
						'partner_tag' => 'mahlgrad-de-21',
						'hotline'     => '+49 30 1234',
					),
				),
			)
		);
		$this->add_market_language( 'de-at', 'German (Austria)', true, 'AT', 'EUR' );
		$this->add_market_language( 'de-ch', 'German (Switzerland)', false, 'CH', 'CHF' );
		$this->choose_types( array( 'page' ) );
	}

	public function tear_down(): void {
		$_GET = array();
		MarketPages::forget();

		parent::tear_down();
	}

	/**
	 * A regional German that falls back to German and shows market pages.
	 *
	 * @param string $id       ID.
	 * @param string $name     Name.
	 * @param bool   $live     Whether it is live.
	 * @param string $country  Market country.
	 * @param string $currency Market currency.
	 */
	private function add_market_language( string $id, string $name, bool $live, string $country, string $currency ): void {
		$this->add_edition(
			$id,
			$name,
			$live,
			array(
				'language'         => 'de-' . $country,
				'locale'           => 'de_' . $country,
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => $country,
					'currency' => $currency,
					'data'     => array( 'partner_tag' => 'mahlgrad-' . strtolower( $country ) . '-21' ),
				),
				'content_policy'   => 'market_pages',
			)
		);
	}

	/**
	 * Give a language other market details.
	 *
	 * @param string              $id     Language ID.
	 * @param array<string,mixed> $market Market details.
	 */
	private function set_market( string $id, array $market ): void {
		( new EditionService() )->set_market( Actor::system(), $id, $market );
	}

	/**
	 * Switzerland without a currency of its own, so it borrows German's euro.
	 */
	private function switzerland_borrows_the_euro(): void {
		$this->set_market(
			'de-ch',
			array(
				'country' => 'CH',
				'data'    => array( 'partner_tag' => 'mahlgrad-ch-21' ),
			)
		);
	}

	/**
	 * The market gaps of one kind among the warnings of `GET /status`.
	 *
	 * @param string $kind Kind.
	 * @return list<array<string,mixed>>
	 */
	private function status_gaps_of( string $kind ): array {
		return array_values( array_filter( $this->status_gaps(), static fn ( array $gap ): bool => $kind === $gap['kind'] ) );
	}

	/**
	 * Choose the post types shown as market pages.
	 *
	 * @param list<string> $types Post types.
	 */
	private function choose_types( array $types ): void {
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => $types ) );
		MarketPages::forget();
	}

	/**
	 * The market gaps among the warnings of `GET /status`.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function status_gaps(): array {
		$response = $this->api( 'GET', '/status' );
		$this->assertSame( 200, $response->get_status() );

		return self::gaps( $this->data( $response )['warnings'] );
	}

	/**
	 * The market gaps among warnings.
	 *
	 * @param list<array<string,mixed>> $warnings Warnings.
	 * @return list<array<string,mixed>>
	 */
	private static function gaps( array $warnings ): array {
		return array_values( array_filter( $warnings, static fn ( array $warning ): bool => in_array( $warning['kind'], MarketGaps::KINDS, true ) ) );
	}

	/**
	 * The page of a language, at one of its fields.
	 *
	 * @param string $id     Language ID.
	 * @param string $anchor Field.
	 */
	private static function language_page( string $id, string $anchor ): string {
		return Screens::url(
			Screens::LANGUAGES,
			array(
				'view'    => 'edit',
				'edition' => $id,
			)
		) . '#' . $anchor;
	}

	/**
	 * The Overview as the current user sees it.
	 */
	private function overview(): string {
		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}

		$_GET = array( 'page' => Screens::OVERVIEW );
		ob_start();

		try {
			OverviewScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * A language's page on the Languages screen as the current user sees it.
	 *
	 * @param string $id Language ID.
	 */
	private function language_screen( string $id ): string {
		$_GET = array(
			'page'    => Screens::LANGUAGES,
			'view'    => 'edit',
			'edition' => $id,
		);
		ob_start();

		try {
			LanguagesScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * A language for a document of its own.
	 *
	 * @param array<string,mixed> $input Edition fields.
	 */
	private static function edition( array $input ): Edition {
		return EditionValidator::edition_from_input( $input + array( 'state' => 'live' ) );
	}

	public function test_borrowing_details_along_the_chain_is_no_gap(): void {
		$this->assertSame( array(), $this->status_gaps(), 'Both take German\'s hotline, and each has its usual currency.' );

		// Austria borrowing German's euro too: the euro is Austria's usual currency.
		$this->set_market(
			'de-at',
			array(
				'country' => 'AT',
				'data'    => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);

		$this->assertSame( array(), $this->status_gaps() );
	}

	public function test_a_borrowed_currency_that_is_not_the_countrys_usual_one_is_a_gap(): void {
		$this->switzerland_borrows_the_euro();

		$gaps = $this->status_gaps();

		$this->assertSame( array( 'market_currency_unusual' ), array_column( $gaps, 'kind' ) );
		$this->assertSame( 'de-ch', $gaps[0]['edition'], 'The hidden language is named for people who may see it.' );
		$this->assertSame( 'German (Switzerland) uses German\'s currency, Euro, but Switzerland usually uses Swiss Franc.', $gaps[0]['sentence'] );
		$this->assertSame(
			array(
				'label' => 'Edit German (Switzerland)',
				'url'   => self::language_page( 'de-ch', 'sitechorus-market-title' ),
				'api'   => 'PUT /editions/de-ch/market',
			),
			$gaps[0]['action']
		);
		$this->assertArrayNotHasKey( 'editions', $gaps[0] );
	}

	public function test_countries_and_currencies_are_named_in_the_language_of_the_sentence(): void {
		$this->switzerland_borrows_the_euro();
		$english = 'German (Switzerland) uses German\'s currency, Euro, but Switzerland usually uses Swiss Franc.';

		// A person whose admin is German while SiteChorus has no German translation reads SiteChorus in English, names included.
		update_user_meta( $this->admin, 'locale', 'de_DE' );
		$this->assertSame( 'de_DE', get_user_locale() );
		$this->assertSame( 'en_US', Countries::display_locale() );
		$this->assertSame( $english, $this->status_gaps()[0]['sentence'] );
		$this->assertSame( 'Switzerland', Countries::country_name( 'CH' ) );

		if ( ! class_exists( \Locale::class ) || ! class_exists( \ResourceBundle::class ) ) {
			delete_user_meta( $this->admin, 'locale' );
			$this->markTestSkipped( 'PHP\'s intl extension is not loaded.' );
		}

		// With a German translation of SiteChorus loaded, its sentences and the names are German.
		unset( $GLOBALS['l10n']['sitechorus'] );
		$GLOBALS['l10n']['sitechorus'] = new \MO(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A loaded translation of SiteChorus, as WordPress keeps it.

		try {
			$this->assertSame( 'de_DE', Countries::display_locale() );
			$this->assertSame( 'Schweiz', Countries::country_name( 'CH' ) );
			$this->assertSame( 'Schweizer Franken', Countries::currency_name( 'CHF' ) );
		} finally {
			unset( $GLOBALS['l10n']['sitechorus'] );
			delete_user_meta( $this->admin, 'locale' );
		}
	}

	public function test_a_currency_of_its_own_that_is_not_the_countrys_usual_one_is_a_gap(): void {
		$this->set_market(
			'de-ch',
			array(
				'country'  => 'CH',
				'currency' => 'EUR',
			)
		);

		$gaps = $this->status_gaps();

		$this->assertSame( array( 'de-ch' ), array_column( $gaps, 'edition' ) );
		$this->assertSame( 'German (Switzerland) uses Euro, but Switzerland usually uses Swiss Franc.', $gaps[0]['sentence'] );

		// The Swiss franc settles it.
		$this->set_market(
			'de-ch',
			array(
				'country'  => 'CH',
				'currency' => 'CHF',
			)
		);

		$this->assertSame( array(), $this->status_gaps() );
	}

	public function test_a_language_that_uses_no_currency_or_whose_country_has_none_is_no_gap(): void {
		// Nobody along Switzerland's chain has a currency.
		$this->set_market(
			'de',
			array(
				'country' => 'DE',
				'data'    => array( 'hotline' => '+49 30 1234' ),
			)
		);
		$this->switzerland_borrows_the_euro();

		$this->assertSame( array(), $this->status_gaps(), 'Without a currency, nothing is formatted in the wrong one.' );

		// A country the table knows no usual currency for.
		$this->set_market(
			'de-ch',
			array(
				'country'  => 'AQ',
				'currency' => 'EUR',
			)
		);

		$this->assertSame( array(), $this->status_gaps() );
	}

	public function test_the_market_group_says_what_the_language_borrows_where_it_is_edited(): void {
		$this->set_market(
			'de-at',
			array(
				'country' => 'AT',
				'data'    => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);

		$html = $this->language_screen( 'de-at' );

		$this->assertMatchesRegularExpression( '#<select id="sitechorus-market-currency"[^>]*aria-describedby="sitechorus-market-currency-help"#', $html );
		$this->assertStringContainsString( '<option value="" selected=\'selected\'>None</option>', $html );
		$this->assertStringContainsString( '<p class="sc-help" id="sitechorus-market-currency-help">Uses German&#039;s currency, Euro.</p>', $html, 'Under Currency, while its own is "None".' );
		$this->assertStringContainsString( '<p class="sc-help sc-market-borrowed">Uses German&#039;s hotline.</p>', $html, 'Under Extra details.' );
		$this->assertSame( 1, substr_count( $html, 'sc-market-borrowed' ), 'Its own partner tag is not borrowed.' );

		// Its own values, even the same ones, replace the borrowed ones.
		$this->set_market(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'data'     => array(
					'partner_tag' => 'mahlgrad-at-21',
					'hotline'     => '+49 30 1234',
				),
			)
		);

		$html = $this->language_screen( 'de-at' );

		$this->assertStringNotContainsString( 'Uses German', $html );
	}

	public function test_the_market_group_names_three_borrowed_details_and_counts_the_others(): void {
		$this->set_market(
			'de',
			array(
				'country'  => 'DE',
				'currency' => 'EUR',
				'data'     => array(
					'partner_tag'  => 'mahlgrad-de-21',
					'hotline'      => '+49 30 1234',
					'shop_url'     => 'https://shop.example/de/',
					'members_only' => true,
					'shops'        => 12,
				),
			)
		);
		$this->set_market( 'de-at', array( 'country' => 'AT' ) );
		( new EditionService() )->update( Actor::system(), 'de-ch', array( 'fallback_edition' => 'de-at' ) );
		$this->set_market(
			'de-ch',
			array(
				'country'  => 'CH',
				'currency' => 'CHF',
				'data'     => array( 'hotline' => '+41 44 1234' ),
			)
		);
		$document = ( new EditionRegistry() )->document();

		$this->assertSame(
			array(
				'currency' => 'Uses German\'s currency, Euro.',
				'details'  => array( 'Uses German\'s details: partner_tag, hotline, shop_url, and 2 more.' ),
			),
			MarketGaps::borrowed( $document->get( 'de-at' ), $document )
		);
		$this->assertSame(
			array(
				'currency' => '',
				'details'  => array( 'Uses German\'s details: partner_tag, shop_url, members_only, and 1 more.' ),
			),
			MarketGaps::borrowed( $document->get( 'de-ch' ), $document ),
			'German (Austria) lends nothing it does not have itself.'
		);
		$this->assertSame(
			array(
				'currency' => '',
				'details'  => array(),
			),
			MarketGaps::borrowed( $document->get( 'en' ), $document ),
			'A language without market details borrows nothing here.'
		);
	}

	public function test_no_kind_of_page_chosen_is_one_gap_for_the_site(): void {
		$this->choose_types( array() );

		$gaps = array_values( array_filter( $this->status_gaps(), static fn ( array $gap ): bool => 'market_pages_no_kinds' === $gap['kind'] ) );

		$this->assertCount( 1, $gaps );
		$this->assertSame( 'German (Austria) and German (Switzerland) show no market pages yet: no kind of page is chosen.', $gaps[0]['sentence'] );
		$this->assertNull( $gaps[0]['edition'] );
		$this->assertSame( array( 'de-at', 'de-ch' ), $gaps[0]['editions'] );
		$this->assertSame(
			array(
				'label' => 'Choose kinds of pages',
				'url'   => NotInMarket::card(),
				'api'   => 'PATCH /settings',
			),
			$gaps[0]['action']
		);

		( new EditionService() )->update( Actor::system(), 'de-ch', array( 'content_policy' => 'hide' ) );
		$gaps = array_values( array_filter( $this->status_gaps(), static fn ( array $gap ): bool => 'market_pages_no_kinds' === $gap['kind'] ) );

		$this->assertSame( 'German (Austria) shows no market pages yet: no kind of page is chosen.', $gaps[0]['sentence'] );
		$this->assertSame( 'de-at', $gaps[0]['edition'] );
		$this->assertSame( array( 'de-at' ), $gaps[0]['editions'] );

		( new SettingsService() )->update( Actor::system(), array( 'market_page_taxonomies' => array( 'category' ) ) );

		$this->assertSame( array(), array_values( array_filter( $this->status_gaps(), static fn ( array $gap ): bool => 'market_pages_no_kinds' === $gap['kind'] ) ), 'A taxonomy is a kind too.' );
	}

	public function test_a_language_whose_chain_has_no_language_of_its_base_language_is_a_gap(): void {
		( new EditionService() )->update( Actor::system(), 'de-at', array( 'fallback_edition' => null ) );
		$document = ( new EditionRegistry() )->document();

		$gaps = array_values( array_filter( $this->status_gaps(), static fn ( array $gap ): bool => 'market_pages_no_source' === $gap['kind'] ) );

		$this->assertCount( 1, $gaps );
		$this->assertSame( 'de-at', $gaps[0]['edition'] );
		$this->assertSame( 'German (Austria) shows no market pages yet: none of the languages it falls back to is in German. Choose one under "Falls back to".', $gaps[0]['sentence'] );
		$this->assertSame( Labels::policy_text( $document->get( 'de-at' ), $document ), $gaps[0]['sentence'], 'The sentence its page shows.' );
		$this->assertSame(
			array(
				'label' => 'Edit German (Austria)',
				'url'   => self::language_page( 'de-at', 'sitechorus-fallback-edition' ),
				'api'   => 'PATCH /editions/de-at',
			),
			$gaps[0]['action']
		);
	}

	public function test_only_people_who_manage_sitechorus_are_told(): void {
		$this->switzerland_borrows_the_euro();
		$this->set_market(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'CHF',
			)
		);

		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$this->assertSame( array(), $this->status_gaps() );
		$this->assertSame( array(), self::gaps( StatusCommand::report( Actor::command_line() )['warnings'] ), '`wp sitechorus status --user=` a translator.' );
		$this->assertStringNotContainsString( 'usually uses', $this->overview() );

		$manager = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $manager )->add_cap( Capabilities::MANAGE );
		get_userdata( $manager )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $manager );

		$this->assertCount( 2, $this->status_gaps(), 'Managing SiteChorus is enough; the site\'s own settings are not needed.' );
	}

	public function test_the_command_line_lists_the_same_gaps(): void {
		$this->switzerland_borrows_the_euro();
		$api = $this->status_gaps();

		wp_set_current_user( 0 );

		$this->assertCount( 1, $api );
		$this->assertSame( $api, self::gaps( StatusCommand::report( Actor::command_line() )['warnings'] ) );
	}

	public function test_the_overview_shows_each_gap_with_its_action(): void {
		$this->switzerland_borrows_the_euro();
		$this->set_market(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'CHF',
			)
		);

		$manager = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $manager )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( $manager );

		$html = $this->overview();
		$text = (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );

		$this->assertSame( 1, substr_count( $text, 'German (Austria) uses Swiss Franc, but Austria usually uses Euro.' ) );
		$this->assertSame( 1, substr_count( $text, 'German (Switzerland) uses German\'s currency, Euro, but Switzerland usually uses Swiss Franc.' ) );
		$this->assertStringContainsString( 'href="' . esc_url( self::language_page( 'de-at', 'sitechorus-market-title' ) ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( self::language_page( 'de-ch', 'sitechorus-market-title' ) ) . '"', $html );
		$this->assertStringContainsString( '>Edit German (Switzerland)</a>', $html, 'A manager who may not change WordPress\'s settings still gets the action.' );
	}

	public function test_the_finder_names_the_language_a_currency_comes_from(): void {
		$document = ( new EditionRegistry() )->document();
		$document = $document->with(
			self::edition(
				array(
					'id'               => 'de-ch',
					'language'         => 'de-CH',
					'locale'           => 'de_CH',
					'name'             => 'German (Switzerland)',
					'fallback_edition' => 'de-at',
					'market'           => array( 'country' => 'CH' ),
					'content_policy'   => 'market_pages',
				)
			)
		);
		$gaps     = array_values( array_filter( ( new MarketGaps( $document, ( new SettingsStore() )->get() ) )->find( true ), static fn ( array $gap ): bool => 'de-ch' === $gap['edition'] ) );

		$this->assertSame( 'German (Switzerland) uses German (Austria)\'s currency, Euro, but Switzerland usually uses Swiss Franc.', $gaps[0]['sentence'] );
		$this->assertSame(
			array(
				'currency' => 'Uses German (Austria)\'s currency, Euro.',
				'details'  => array( 'Uses German (Austria)\'s partner_tag.', 'Uses German\'s hotline.' ),
			),
			MarketGaps::borrowed( $document->get( 'de-ch' ), $document ),
			'One line per lending language.'
		);
	}

	public function test_hidden_languages_are_left_to_people_who_may_see_them(): void {
		$this->switzerland_borrows_the_euro();
		$this->set_market(
			'de-at',
			array(
				'country'  => 'AT',
				'currency' => 'CHF',
			)
		);
		$finder = new MarketGaps( ( new EditionRegistry() )->document(), ( new SettingsStore() )->get() );

		$this->assertSame( array( 'de-at', 'de-ch' ), array_column( $finder->find( true ), 'edition' ) );
		$this->assertSame( array( 'de-at' ), array_column( $finder->find( false ), 'edition' ) );
	}

	public function test_a_hidden_language_in_a_chain_lends_nothing(): void {
		( new EditionService() )->update( Actor::system(), 'de-ch', array( 'state' => 'live' ) );
		( new EditionService() )->update( Actor::system(), 'de-at', array( 'fallback_edition' => 'de-ch' ) );
		( new EditionService() )->update( Actor::system(), 'de-ch', array( 'state' => 'hidden' ) );
		$this->set_market(
			'de-at',
			array(
				'country' => 'AT',
				'data'    => array( 'partner_tag' => 'mahlgrad-at-21' ),
			)
		);
		$document = ( new EditionRegistry() )->document();

		$this->assertSame( array(), ( new MarketGaps( $document, ( new SettingsStore() )->get() ) )->find( true ), 'Visitors of German (Austria) get German\'s euro, never the hidden language\'s franc.' );
		$this->assertSame( 'Uses German\'s currency, Euro.', MarketGaps::borrowed( $document->get( 'de-at' ), $document )['currency'] );
	}

	public function test_a_site_without_market_details_has_no_gaps_and_finding_them_asks_nothing(): void {
		global $wpdb;

		$service = new EditionService();
		$service->update( Actor::system(), 'de-at', array( 'content_policy' => 'hide' ) );
		$service->update( Actor::system(), 'de-ch', array( 'content_policy' => 'hide' ) );

		foreach ( array( 'de', 'de-at', 'de-ch' ) as $id ) {
			$service->remove_market( Actor::system(), $id );
		}

		$this->choose_types( array() );
		$document = ( new EditionRegistry() )->document();
		$settings = ( new SettingsStore() )->get();
		determine_locale();

		$queries = $wpdb->num_queries;
		$gaps    = ( new MarketGaps( $document, $settings ) )->find( true );

		$this->assertSame( array(), $gaps );
		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( array(), $this->status_gaps() );
	}

	public function test_finding_the_gaps_of_a_market_site_asks_nothing(): void {
		global $wpdb;

		( new EditionService() )->update( Actor::system(), 'de-at', array( 'fallback_edition' => null ) );
		$this->switzerland_borrows_the_euro();
		$this->choose_types( array() );
		$document = ( new EditionRegistry() )->document();
		$settings = ( new SettingsStore() )->get();
		determine_locale();

		$queries = $wpdb->num_queries;
		$gaps    = ( new MarketGaps( $document, $settings ) )->find( true );

		$this->assertSame( array( 'market_currency_unusual', 'market_pages_no_kinds', 'market_pages_no_source' ), array_column( $gaps, 'kind' ), 'German (Austria) now falls back to English, which has no market details.' );
		$this->assertSame( array( 'de-ch', null, 'de-at' ), array_column( $gaps, 'edition' ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}
}
