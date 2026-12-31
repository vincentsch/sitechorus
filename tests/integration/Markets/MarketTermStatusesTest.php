<?php
/**
 * What a market language counts and says about categories, tags and other
 * terms: statuses, reasons, the status filter, coverage, launch facts and
 * the status answer.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketTermStatusesTest extends MarketsTestCase {

	/**
	 * Term and page IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		// English and German grinders, which German (Austria) has no version of, and filters, which it has.
		$this->ids = $this->add_topics();

		// A German label with a page in it.
		$this->ids['neu'] = $this->named_term( 'de', 'neu', 'label' );
		$this->page_with( 'de', 'label', array( $this->ids['neu'] ), array( 'post_name' => 'neuheiten' ) );

		// Nothing in it, and nothing in German for it.
		$this->ids['leer']    = $this->named_term( 'de', 'leer' );
		$this->ids['brewing'] = $this->named_term( 'en', 'brewing' );
		$this->page_with( 'en', 'topic', array( $this->ids['brewing'] ), array( 'post_name' => 'how-to-brew' ) );

		// German (Austria) has a term of its own at the same address, which is no version of it.
		$this->ids['mahlgrad'] = $this->named_term( 'de', 'mahlgrad' );
		$this->page_with( 'de', 'topic', array( $this->ids['mahlgrad'] ), array( 'post_name' => 'fein-mahlen' ) );
		$this->ids['mahlgrad-at'] = $this->named_term( 'de-at', 'mahlgrad', 'topic', array( 'name' => 'Mahlgrad &amp; Wien' ) );

		// Categories are not chosen.
		$this->ids['rezepte'] = $this->named_term( 'de', 'rezepte', 'category' );
		$this->ids['default'] = (int) get_option( 'default_category' );

		MarketPages::forget();
		MarketTerms::forget();
	}

	/**
	 * The entries of the listed originals and unlinked terms in a language,
	 * by term ID.
	 *
	 * @param array<string,string> $filter  More filters.
	 * @param string               $edition Language.
	 * @return array<int,array<string,mixed>>
	 */
	private function entries( array $filter = array(), string $edition = 'de-at' ): array {
		$entries = array();

		foreach ( ( new ContentCatalog() )->list( Actor::system(), array( 'kind' => 'term' ) + $filter, 200 )['items'] as $item ) {
			$translations = (array) $item['translations'];

			if ( isset( $translations[ $edition ] ) && ! GroupMeta::is_version( $item['role'] ) ) {
				$entries[ (int) $item['id'] ] = (array) $translations[ $edition ];
			}
		}

		return $entries;
	}

	/**
	 * The row of terms in the coverage of German (Austria).
	 *
	 * @return array<string,mixed>
	 */
	private function coverage(): array {
		foreach ( ( new Coverage() )->rows( Actor::system() ) as $row ) {
			if ( 'de-at' === $row['edition'] && 'term' === $row['kind'] ) {
				return $row;
			}
		}

		$this->fail( 'No coverage of terms.' );
	}

	public function test_each_term_gets_its_status_and_its_reason(): void {
		$entries = $this->entries();

		$shown = $entries[ $this->ids['grinders'] ];
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $shown['status'] );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $shown['url'], 'The German term at its market address.' );
		$this->assertSame( array( null, null, null ), array( $shown['left_untranslated_by'], $shown['market_reason'], $shown['taken_by'] ) );
		$this->assertSame( 'http://example.org/at/label/neu/', $entries[ $this->ids['neu'] ]['url'] );

		$own = $entries[ $this->ids['filter'] ];
		$this->assertSame( array( TranslationState::STATUS_UP_TO_DATE, $this->ids['kaffeefilter'], null, null ), array( $own['status'], $own['id'], $own['url'], $own['market_reason'] ) );

		foreach ( array(
			'leer'     => MarketReasons::NOTHING,
			'brewing'  => MarketReasons::NOTHING,
			'mahlgrad' => MarketReasons::ADDRESS,
			'rezepte'  => MarketReasons::TYPE,
			'default'  => MarketReasons::TYPE,
		) as $name => $reason ) {
			$entry = $entries[ $this->ids[ $name ] ];
			$this->assertSame(
				array( TranslationState::STATUS_LEFT_UNTRANSLATED, LeftUntranslated::BY_MARKET, $reason, null ),
				array( $entry['status'], $entry['left_untranslated_by'], $entry['market_reason'], $entry['url'] ),
				$name
			);
			$this->assertSame( MarketReasons::ADDRESS === $reason, null !== $entry['taken_by'], $name );
		}

		$this->assertSame(
			array(
				'kind'    => 'term',
				'id'      => $this->ids['mahlgrad-at'],
				'edition' => 'de-at',
				'title'   => 'Mahlgrad & Wien',
			),
			$entries[ $this->ids['mahlgrad'] ]['taken_by']
		);

		// The same object by itself, and its German version.
		$member = static fn ( int $term ): array => (array) ( (array) ( new ContentCatalog() )->get( Actor::system(), ObjectRef::term( $term ) )['members'] )['de-at'];
		$this->assertSame( array( TranslationState::STATUS_MARKET_PAGE, $shown['url'] ), array( $member( $this->ids['grinders'] )['status'], $member( $this->ids['grinders'] )['url'] ) );
		$this->assertSame( $shown['url'], $member( $this->ids['muehlen'] )['url'] );
		$this->assertSame( $this->ids['mahlgrad-at'], $member( $this->ids['mahlgrad'] )['taken_by']['id'] );
		$state = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::term( $this->ids['grinders'] ) )['translations'], null, 'edition' )['de-at'];
		$this->assertSame( array( TranslationState::STATUS_MARKET_PAGE, $shown['url'] ), array( $state['status'], $state['url'] ) );

		// Other languages know nothing of markets.
		$german = $this->entries( array(), 'de' );
		$this->assertSame( array( TranslationState::STATUS_MISSING, null ), array( $german[ $this->ids['brewing'] ]['status'], $german[ $this->ids['brewing'] ]['market_reason'] ) );
	}

	public function test_the_status_filter_and_coverage_count_the_same_terms(): void {
		global $wpdb;

		// A term without an index row belongs to the main language, as after a plugin's own insert.
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The state the test is about.
			( new IndexTable() )->name(),
			array(
				'object_type' => 'term',
				'object_id'   => $this->ids['default'],
			)
		);
		IndexTable::changed();
		MarketTerms::forget();

		$entries = $this->entries();
		$this->assertArrayHasKey( $this->ids['default'], $entries );
		$counted = array();

		foreach ( array( TranslationState::STATUS_MARKET_PAGE, TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MISSING, TranslationState::STATUS_UP_TO_DATE ) as $status ) {
			$listed = array_keys(
				$this->entries(
					array(
						'edition' => 'de-at',
						'status'  => $status,
					)
				)
			);
			$say    = array_keys( array_filter( $entries, static fn ( array $entry ): bool => $status === $entry['status'] ) );
			sort( $listed );
			sort( $say );

			$this->assertSame( $say, $listed, $status );
			$counted[ $status ] = count( $say );
		}

		$row = $this->coverage();
		$this->assertSame( 2, $counted[ TranslationState::STATUS_MARKET_PAGE ] );
		$this->assertSame(
			array( $counted[ TranslationState::STATUS_MARKET_PAGE ], $counted[ TranslationState::STATUS_LEFT_UNTRANSLATED ], 0, $counted[ TranslationState::STATUS_UP_TO_DATE ], array_sum( $counted ), 0 ),
			array( $row['market_pages'], $row['left_untranslated'], $row['missing'], $row['up_to_date'], $row['total'], $row['words_to_translate'] )
		);
	}

	public function test_a_mark_comes_first_where_the_archive_is_not_shown(): void {
		$service = new LeftUntranslated();

		$marked = $service->set( Actor::system(), ObjectRef::term( $this->ids['leer'] ), 'de-at', true );
		$this->assertSame( array( TranslationState::STATUS_LEFT_UNTRANSLATED, LeftUntranslated::BY_ITEM ), array( $marked['status'], $marked['left_untranslated_by'] ) );
		$entry = $this->entries()[ $this->ids['leer'] ];
		$this->assertSame( array( LeftUntranslated::BY_ITEM, null ), array( $entry['left_untranslated_by'], $entry['market_reason'] ) );

		// Visitors see this one, whatever its mark says.
		$marked = $service->set( Actor::system(), ObjectRef::term( $this->ids['grinders'] ), 'de-at', true );
		$this->assertSame( array( TranslationState::STATUS_MARKET_PAGE, null ), array( $marked['status'], $marked['left_untranslated_by'] ) );
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $this->entries()[ $this->ids['grinders'] ]['status'] );
		$this->assertSame( 2, $this->coverage()['market_pages'] );
	}

	public function test_the_launch_facts_and_the_checklist_count_archives(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$facts = ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertSame( 2, $facts['terms']['market_pages'] );
		$this->assertSame( $facts['posts']['market_pages'] + 2, $facts['market_pages'] );

		foreach ( array( $facts['posts'], $facts['terms'], $facts ) as $counts ) {
			$this->assertSame( $counts['total'], $counts['translated'] + ( $counts['draft'] ?? 0 ) + $counts['missing'] + $counts['left_untranslated'] + $counts['market_pages'] );
		}

		$said = (int) array_search( '1 label and 1 topic are shown as market pages.', $facts['sentences'], true );
		$this->assertGreaterThan( 1, $said, 'After the sentence on pages and posts: ' . implode( ' ', $facts['sentences'] ) );
		$this->assertStringContainsString( 'categories and tags have no German (Austria) version yet.', $facts['sentences'][ $said + 1 ] );

		// A second topic: the plural, as WordPress names the kind.
		$this->page_with( 'de', 'topic', array( $this->ids['leer'] ), array( 'post_name' => 'nicht-mehr-leer' ) );
		MarketTerms::forget();
		$this->assertContains( '1 label and 2 topics are shown as market pages.', ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) )['sentences'] );

		$steps = array_column( ( new SiteStatus() )->setup( Actor::system() )['steps'], null, 'id' );
		$this->assertStringContainsString( ' are shown as market pages.', $steps['translate']['text'] );

		// A language that shows no archives says nothing of them.
		$this->choose_taxonomies( array() );
		$this->assertStringNotContainsString( 'topic', implode( ' ', ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-at' ) )['sentences'] ) );
	}

	public function test_a_long_list_reads_its_reasons_in_one_go(): void {
		global $wpdb;

		$measured = array();

		foreach ( array( 2, 8 ) as $more ) {
			for ( $index = 0; $index < $more; $index++ ) {
				$slug = "sorte-{$more}-{$index}";
				$term = $this->named_term( 'de', $slug );
				$this->page_with( 'de', 'topic', array( $term ), array( 'post_name' => 'seite-' . $slug ) );
				// Every second one has its address taken by another term of the market.
				if ( 1 === $index % 2 ) {
					$this->named_term( 'de-at', $slug );
				}
			}

			wp_cache_flush();
			MarketPages::forget();
			MarketTerms::forget();

			$before            = $wpdb->num_queries;
			$entries           = $this->entries( array( 'taxonomy' => 'topic' ) );
			$measured[ $more ] = $wpdb->num_queries - $before;

			$this->assertCount( 1 + array_sum( array_map( static fn ( int $count ): int => intdiv( $count, 2 ), array_keys( $measured ) ) ), array_filter( $entries, static fn ( array $entry ): bool => null !== $entry['taken_by'] ) );
		}

		$this->assertSame( $measured[2], $measured[8], 'Five times the rows, no more queries.' );
	}

	public function test_the_term_in_the_way_is_named_only_to_people_who_may_read_it(): void {
		$registry = new EditionRegistry();
		$pairs    = array( 'row' => array( ObjectRef::term( $this->ids['mahlgrad'] ), $registry->get( 'de-at' ) ) );

		$this->assertSame( $this->ids['mahlgrad-at'], MarketReasons::of( Actor::system(), $pairs, $registry->document() )['row']['taken_by']['id'] );
		$this->assertSame(
			array(
				'market_reason' => MarketReasons::ADDRESS,
				'taken_by'      => null,
			),
			$this->as_role( 'author', static fn (): array => MarketReasons::of( Actor::current(), $pairs, $registry->document() ) )['row']
		);
	}
}
