<?php
/**
 * What a market language counts and says: statuses, coverage, the content
 * list, launch facts, the status answer and run selections.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\Selection;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketStatusesTest extends MarketsTestCase {

	/**
	 * Post IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );

		// An English guide with a published German version: a market page in German (Austria).
		$this->ids['guide']    = $this->post_in( 'en', $this->page( 'Guide', 'guide' ) );
		$this->ids['ratgeber'] = $this->post_in( 'de', $this->page( 'Ratgeber', 'ratgeber' ) );
		$this->link( ObjectRef::POST, $this->ids['guide'], $this->ids['ratgeber'] );

		// Its German version is a draft: no language of the chain has a published version, so it is missing.
		$this->ids['shipping'] = $this->post_in( 'en', $this->page( 'Shipping', 'shipping' ) );
		$this->ids['versand']  = $this->post_in( 'de', $this->page( 'Versand', 'versand', 'draft' ) );
		$this->link( ObjectRef::POST, $this->ids['shipping'], $this->ids['versand'] );

		// Left out of German (Austria).
		$this->ids['imprint']   = $this->post_in( 'en', $this->page( 'Imprint', 'imprint' ) );
		$this->ids['impressum'] = $this->post_in( 'de', $this->page( 'Impressum', 'impressum' ) );
		$this->link( ObjectRef::POST, $this->ids['imprint'], $this->ids['impressum'] );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['imprint'] ), 'de-at', false );

		// A post: its type is not chosen.
		$this->ids['news']      = $this->post_in( 'en', array( 'post_title' => 'News' ) );
		$this->ids['neuigkeit'] = $this->post_in( 'de', array( 'post_title' => 'Neuigkeit' ) );
		$this->link( ObjectRef::POST, $this->ids['news'], $this->ids['neuigkeit'] );

		// German (Austria) has a draft of its own: the pair stays a draft.
		$this->ids['contact']    = $this->post_in( 'en', $this->page( 'Contact', 'contact' ) );
		$this->ids['kontakt']    = $this->post_in( 'de', $this->page( 'Kontakt', 'kontakt' ) );
		$this->ids['kontakt-at'] = $this->post_in( 'de-at', $this->page( 'Kontakt AT', 'kontakt-at', 'draft' ) );
		$this->link( ObjectRef::POST, $this->ids['contact'], $this->ids['kontakt'], $this->ids['kontakt-at'] );

		// English only: missing.
		$this->ids['faq'] = $this->post_in( 'en', $this->page( 'FAQ', 'faq' ) );

		// Written in German, unlinked: a market page too.
		$this->ids['wandern'] = $this->post_in( 'de', $this->page( 'Wandern', 'wandern' ) );

		MarketPages::forget();
	}

	/**
	 * Page fields.
	 *
	 * @param string $title  Title.
	 * @param string $slug   Slug.
	 * @param string $status Status.
	 * @return array<string,string>
	 */
	private function page( string $title, string $slug, string $status = 'publish' ): array {
		return array(
			'post_type'   => 'page',
			'post_title'  => $title,
			'post_name'   => $slug,
			'post_status' => $status,
		);
	}

	/**
	 * The translation entries of the listed originals in a language, by post ID.
	 *
	 * @param string $edition Language.
	 * @return array<int,array<string,mixed>>
	 */
	private function entries( string $edition ): array {
		$entries = array();

		foreach ( ( new ContentCatalog() )->list( Actor::system(), array( 'kind' => 'post' ), 200 )['items'] as $item ) {
			$translations = (array) $item['translations'];

			if ( isset( $translations[ $edition ] ) ) {
				$entries[ (int) $item['id'] ] = (array) $translations[ $edition ];
			}
		}

		return $entries;
	}

	/**
	 * The coverage row of pages and posts of a language.
	 *
	 * @param string $edition Language.
	 * @return array<string,mixed>
	 */
	private function coverage( string $edition ): array {
		foreach ( ( new Coverage() )->rows( Actor::system() ) as $row ) {
			if ( $edition === $row['edition'] && 'post' === $row['kind'] ) {
				return $row;
			}
		}

		$this->fail( 'No coverage row for ' . $edition );
	}

	public function test_each_pair_gets_its_status_in_the_market_language(): void {
		$entries = $this->entries( 'de-at' );

		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $entries[ $this->ids['guide'] ]['status'] );
		$this->assertSame( 'http://example.org/at/ratgeber/', $entries[ $this->ids['guide'] ]['url'], 'The market address shows the German version.' );
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $entries[ $this->ids['wandern'] ]['status'], 'An unlinked German page is a market page too.' );
		$this->assertSame( 'http://example.org/at/wandern/', $entries[ $this->ids['wandern'] ]['url'] );

		$this->assertSame( TranslationState::STATUS_MISSING, $entries[ $this->ids['shipping'] ]['status'], 'A German draft does not stand in.' );
		$this->assertNull( $entries[ $this->ids['shipping'] ]['url'] );
		$this->assertSame( TranslationState::STATUS_MISSING, $entries[ $this->ids['faq'] ]['status'], 'English is not German: nothing stands in.' );

		$this->assertSame( TranslationState::STATUS_LEFT_UNTRANSLATED, $entries[ $this->ids['imprint'] ]['status'] );
		$this->assertSame( LeftUntranslated::BY_MARKET, $entries[ $this->ids['imprint'] ]['left_untranslated_by'] );
		$this->assertSame( TranslationState::STATUS_LEFT_UNTRANSLATED, $entries[ $this->ids['news'] ]['status'], 'Posts are not chosen.' );
		$this->assertSame( LeftUntranslated::BY_MARKET, $entries[ $this->ids['news'] ]['left_untranslated_by'] );

		$this->assertSame( TranslationState::STATUS_DRAFT, $entries[ $this->ids['contact'] ]['status'], 'A draft of its own keeps the pair a draft, while the German page is shown.' );
		$this->assertNull( $entries[ $this->ids['contact'] ]['url'] );

		// German itself knows nothing of markets.
		$german = $this->entries( 'de' );
		$this->assertSame( TranslationState::STATUS_MISSING, $german[ $this->ids['faq'] ]['status'] );
		$this->assertNull( $german[ $this->ids['faq'] ]['left_untranslated_by'] );
	}

	public function test_a_hidden_market_language_names_the_addresses_it_will_show(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$entry = $this->entries( 'de-at' )[ $this->ids['guide'] ];
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $entry['status'] );
		$this->assertSame( 'http://example.org/at/ratgeber/', $entry['url'], 'People who prepare the language check the page there.' );

		$state = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $this->ids['guide'] ) )['translations'], null, 'edition' )['de-at'];
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $state['status'] );
		$this->assertSame( 'http://example.org/at/ratgeber/', $state['url'] );
		$this->assertSame( 'http://example.org/at/ratgeber/', ( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['guide'] ), 'de-at', true, true )['url'] );
	}

	public function test_an_item_marked_by_hand_keeps_saying_so(): void {
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $this->ids['imprint'] ), 'de-at', true );

		$this->assertSame( LeftUntranslated::BY_ITEM, $this->entries( 'de-at' )[ $this->ids['imprint'] ]['left_untranslated_by'], '"item" comes before "market".' );
	}

	public function test_a_market_page_stays_one_when_it_is_marked_to_be_left_untranslated(): void {
		$guide  = ObjectRef::post( $this->ids['guide'] );
		$before = $this->coverage( 'de-at' );
		$marked = ( new LeftUntranslated() )->set( Actor::system(), $guide, 'de-at', true );

		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $marked['status'], 'Visitors see it there, so it says so.' );
		$this->assertNull( $marked['left_untranslated_by'] );
		$this->assert_market_page_everywhere( $before );

		// The same for a type kept in its own language.
		( new LeftUntranslated() )->set( Actor::system(), $guide, 'de-at', false );
		( new SettingsService() )->update( Actor::system(), array( 'untranslated_post_types' => array( 'page' ) ) );
		MarketPages::forget();

		$this->assert_market_page_everywhere( $before );
		$this->assertSame( LeftUntranslated::BY_TYPE, $this->entries( 'de-at' )[ $this->ids['faq'] ]['left_untranslated_by'], 'A page it does not show keeps its own reason.' );
	}

	/**
	 * The guide is German (Austria)'s market page in its entry, its
	 * object's statuses, the status filter, the market page answer and
	 * coverage.
	 *
	 * @param array<string,mixed> $before Coverage row of German (Austria) before it was marked.
	 */
	private function assert_market_page_everywhere( array $before ): void {
		$guide = $this->ids['guide'];
		$entry = $this->entries( 'de-at' )[ $guide ];

		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $entry['status'] );
		$this->assertNull( $entry['left_untranslated_by'] );
		$this->assertSame( 'http://example.org/at/ratgeber/', $entry['url'] );

		$state = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $guide ) )['translations'], null, 'edition' )['de-at'];
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $state['status'] );
		$this->assertNull( $state['left_untranslated_by'] );

		$listed = static fn ( string $status ): array => array_map(
			'intval',
			array_column(
				( new ContentCatalog() )->list(
					Actor::system(),
					array(
						'edition' => 'de-at',
						'status'  => $status,
						'kind'    => 'post',
					),
					200
				)['items'],
				'id'
			)
		);
		$this->assertContains( $guide, $listed( TranslationState::STATUS_MARKET_PAGE ) );
		$this->assertNotContains( $guide, $listed( TranslationState::STATUS_LEFT_UNTRANSLATED ) );

		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, ( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $guide ), 'de-at', true, true )['status'] );

		$row = $this->coverage( 'de-at' );
		$this->assertSame( $before['market_pages'], $row['market_pages'] );
		$this->assertSame( $row['total'], $row['up_to_date'] + $row['outdated'] + $row['unknown_baseline'] + $row['draft'] + $row['missing'] + $row['left_untranslated'] + $row['market_pages'] );
	}

	public function test_the_status_filter_lists_what_the_entries_say(): void {
		$catalog = new ContentCatalog();
		$listed  = static fn ( string $status ): array => array_map(
			'intval',
			array_column(
				$catalog->list(
					Actor::system(),
					array(
						'edition' => 'de-at',
						'status'  => $status,
						'kind'    => 'post',
					),
					200
				)['items'],
				'id'
			)
		);

		$market = $listed( TranslationState::STATUS_MARKET_PAGE );
		sort( $market );
		$expected = array( $this->ids['guide'], $this->ids['wandern'] );
		sort( $expected );
		$this->assertSame( $expected, $market );

		$left = $listed( TranslationState::STATUS_LEFT_UNTRANSLATED );
		sort( $left );
		$expected = array( $this->ids['imprint'], $this->ids['news'] );
		sort( $expected );
		$this->assertSame( $expected, $left );

		$missing = $listed( TranslationState::STATUS_MISSING );
		sort( $missing );
		$expected = array( $this->ids['shipping'], $this->ids['faq'] );
		sort( $expected );
		$this->assertSame( $expected, $missing, 'Market pages and left-out pages are not missing.' );

		$this->assertSame( array( $this->ids['contact'] ), $listed( TranslationState::STATUS_DRAFT ) );

		// A page the index does not have yet is one of the main language, so it stays missing.
		$GLOBALS['wpdb']->delete(
			( new IndexTable() )->name(),
			array(
				'object_type' => 'post',
				'object_id'   => $this->ids['faq'],
			)
		);
		IndexTable::changed();
		$missing = $listed( TranslationState::STATUS_MISSING );
		sort( $missing );
		$this->assertSame( $expected, $missing );
	}

	public function test_coverage_counts_market_pages_and_keeps_its_sum(): void {
		$row = $this->coverage( 'de-at' );

		$this->assertSame( 2, $row['market_pages'] );
		$this->assertSame( 2, $row['left_untranslated'] );
		$this->assertSame( 2, $row['missing'] );
		$this->assertSame( 1, $row['draft'] );
		$this->assertSame( $row['total'], $row['up_to_date'] + $row['outdated'] + $row['unknown_baseline'] + $row['draft'] + $row['missing'] + $row['left_untranslated'] + $row['market_pages'] );

		$german = $this->coverage( 'de' );
		$this->assertSame( 0, $german['market_pages'], 'Other languages count none.' );

		$this->assertStringContainsString( 'counts them as market pages', ( new Coverage() )->counted()['sentence'] );
	}

	public function test_a_language_whose_chain_has_no_language_of_its_base_language_counts_none(): void {
		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );

		$entries = $this->entries( 'de-at' );
		$row     = $this->coverage( 'de-at' );

		$this->assertSame( TranslationState::STATUS_MISSING, $entries[ $this->ids['guide'] ]['status'], 'It behaves as "Leave it out".' );
		$this->assertSame( TranslationState::STATUS_MISSING, $entries[ $this->ids['news'] ]['status'] );
		$this->assertSame( 0, $row['market_pages'] );

		// Its menus leave categories without a version out too, as under "Leave it out".
		$facts = ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertSame( 1, $facts['terms']['missing'] );
		$this->assertContains( '1 category or tag has no German (Austria) version yet, so German (Austria) pages leave it out, also in menus.', $facts['sentences'] );
	}

	public function test_the_launch_facts_count_market_pages_as_visible(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$facts = ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) );

		$this->assertSame( 2, $facts['posts']['market_pages'] );
		$this->assertSame( 2, $facts['market_pages'] );
		$this->assertSame( $facts['posts']['total'], $facts['posts']['translated'] + $facts['posts']['draft'] + $facts['posts']['missing'] + $facts['posts']['left_untranslated'] + $facts['posts']['market_pages'] );
		$this->assertSame( $facts['total'], $facts['translated'] + $facts['draft'] + $facts['missing'] + $facts['left_untranslated'] + $facts['market_pages'] );
		$this->assertSame( 'Visitors will see 2 market pages in German (Austria) at example.org/at/. 2 pages and posts stay at their German address. 1 is still a draft. 2 are missing.', $facts['sentences'][1] );

		foreach ( $facts['sentences'] as $sentence ) {
			$this->assertStringNotContainsString( 'Visitors would find nothing', $sentence, 'Market pages are visible.' );
			$this->assertStringNotContainsString( 'as market pages', $sentence );
		}
	}

	public function test_a_hidden_market_with_nothing_missing_is_ready_to_launch(): void {
		wp_delete_post( $this->ids['shipping'], true );
		wp_delete_post( $this->ids['versand'], true );
		wp_delete_post( $this->ids['faq'], true );
		wp_delete_post( $this->ids['kontakt-at'], true );
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$rows = array_values( array_filter( ( new SiteStatus() )->attention( Actor::system() ), static fn ( array $row ): bool => 'ready_to_launch' === $row['kind'] && 'de-at' === $row['edition'] ) );

		$this->assertCount( 1, $rows, 'Market pages, pages left out of the market and the default category are settled.' );
		$this->assertStringStartsWith( 'German (Austria) is hidden with 3 market pages and ', $rows[0]['sentence'] );

		// The checklist names the language that stands in, not the main one: the page left out and the post. The default category has no German version.
		$steps = array_column( ( new SiteStatus() )->setup( Actor::system() )['steps'], null, 'id' );
		$this->assertTrue( $steps['translate']['done'] );
		$this->assertSame( 'There is nothing to translate into German (Austria). 3 are shown as market pages. 2 stay at their German address.', $steps['translate']['text'] );
	}

	public function test_categories_and_tags_are_left_out_of_the_market_instead_of_missing(): void {
		$own     = $this->term_in( 'en', 'category', array( 'name' => 'Hiking' ) );
		$german  = $this->term_in( 'de', 'category', array( 'name' => 'Wandern' ) );
		$austria = $this->term_in( 'de-at', 'category', array( 'name' => 'Wandern in Österreich' ) );
		$this->link( ObjectRef::TERM, $own, $german, $austria );
		$marked = $this->term_in( 'de', 'category', array( 'name' => 'Intern' ) );
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( $marked ), 'de-at', true );
		$default = (int) get_option( 'default_category' );

		// The entries of the listed terms by language, by term ID.
		$listed = static fn ( array $filter ): array => array_map(
			static fn ( mixed $translations ): array => (array) $translations,
			array_column( ( new ContentCatalog() )->list( Actor::system(), array( 'kind' => 'term' ) + $filter, 200 )['items'], 'translations', 'id' )
		);
		$items  = $listed( array() );

		// Only posts are market pages, so a category without a version of its own stays at its German address: nothing to translate.
		$this->assertSame( TranslationState::STATUS_LEFT_UNTRANSLATED, $items[ $default ]['de-at']['status'] );
		$this->assertSame( LeftUntranslated::BY_MARKET, $items[ $default ]['de-at']['left_untranslated_by'] );
		$this->assertNull( $items[ $default ]['de-at']['url'] );
		$this->assertSame( LeftUntranslated::BY_ITEM, $items[ $marked ]['de-at']['left_untranslated_by'], '"item" comes before "market".' );
		$this->assertSame( TranslationState::STATUS_UP_TO_DATE, $items[ $own ]['de-at']['status'], 'A version of its own counts.' );
		$this->assertSame( TranslationState::STATUS_MISSING, $items[ $default ]['de']['status'], 'Other languages are as before.' );

		$state = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::term( $default ) )['translations'], null, 'edition' );
		$this->assertSame( LeftUntranslated::BY_MARKET, $state['de-at']['left_untranslated_by'] );
		$this->assertSame( TranslationState::STATUS_MISSING, $state['de']['status'] );

		// The status filter, coverage and runs agree.
		$status = static fn ( string $status ): array => array(
			'edition' => 'de-at',
			'status'  => $status,
		);
		$this->assertSame( array(), $listed( $status( TranslationState::STATUS_MISSING ) ) );
		$this->assertSame( array(), $listed( $status( TranslationState::STATUS_MARKET_PAGE ) ) );
		$this->assertSame( $this->sorted( array( $default, $marked ) ), $this->sorted( array_keys( $listed( $status( TranslationState::STATUS_LEFT_UNTRANSLATED ) ) ) ) );

		$row = array_values( array_filter( ( new Coverage() )->rows( Actor::system() ), static fn ( array $row ): bool => 'de-at' === $row['edition'] && 'term' === $row['kind'] ) )[0];
		$this->assertSame( array( 3, 1, 0, 2, 0, 0 ), array( $row['total'], $row['up_to_date'], $row['missing'], $row['left_untranslated'], $row['market_pages'], $row['words_to_translate'] ) );

		$pairs = static fn ( array $selection ): array => array_map(
			static fn ( array $pair ): string => $pair['kind'] . ':' . $pair['id'],
			( new SelectionResolver() )->resolve( Actor::system(), Selection::parse( $selection, array( 'de-at' ) )['selection'], array( 'de-at' ) )['pairs']
		);
		$this->assertNotContains( 'term:' . $default, $pairs( array( 'all' => true ) ) );
		$this->assertContains(
			'term:' . $default,
			$pairs(
				array(
					'objects' => array(
						array(
							'kind' => 'term',
							'id'   => $default,
						),
					),
				)
			),
			'A run that names it takes it.'
		);

		// Going live still says where its menus lead.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$facts = ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertSame( 0, $facts['terms']['missing'] );
		$this->assertContains( '2 categories and tags have no German (Austria) version yet. German (Austria) lists of categories and tags leave them out, and German (Austria) menus link to their German versions instead.', $facts['sentences'] );
	}

	public function test_runs_by_filter_and_all_leave_market_pages_and_left_out_pages_out(): void {
		$pairs = static fn ( array $selection ): array => array_map(
			static fn ( array $pair ): string => $pair['kind'] . ':' . $pair['id'] . '|' . $pair['edition'],
			( new SelectionResolver() )->resolve( Actor::system(), Selection::parse( $selection, array( 'de-at' ) )['selection'], array( 'de-at' ) )['pairs']
		);

		$all = $pairs( array( 'all' => true ) );
		$this->assertNotContains( 'post:' . $this->ids['guide'] . '|de-at', $all, 'A market page needs no run.' );
		$this->assertNotContains( 'post:' . $this->ids['imprint'] . '|de-at', $all, 'Left out of the market.' );
		$this->assertNotContains( 'post:' . $this->ids['news'] . '|de-at', $all, 'Its type is not chosen.' );
		$this->assertContains( 'post:' . $this->ids['faq'] . '|de-at', $all, 'Missing pages are translated.' );

		$this->assertSame( $this->sorted( array( 'post:' . $this->ids['guide'] . '|de-at', 'post:' . $this->ids['wandern'] . '|de-at' ) ), $this->sorted( $pairs( array( 'filter' => array( 'status' => TranslationState::STATUS_MARKET_PAGE ) ) ) ), 'Asking for market pages takes them.' );
		$this->assertContains( 'post:' . $this->ids['guide'] . '|de-at', $pairs( array( 'ids' => array( $this->ids['guide'] ) ) ), 'A run that names it takes it.' );
	}

	/**
	 * A sorted copy.
	 *
	 * @param list<string> $values Values.
	 * @return list<string>
	 */
	private function sorted( array $values ): array {
		sort( $values );

		return $values;
	}
}
