<?php
/**
 * IndexNow on a site with market pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\FakeIndexNow;
use SiteChorus\Tests\Support\FakeSeoPlugin;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketIndexNowTest extends MarketsTestCase {

	private FakeIndexNow $fake;

	public function set_up(): void {
		parent::set_up();

		$this->fake = new FakeIndexNow();
		$this->fake->install();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$this->fake->uninstall();
		remove_all_filters( 'sitechorus_indexability_adapter' );

		parent::tear_down();
	}

	private function turn_on(): void {
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
	}

	/**
	 * Run a send now, as if the clock allowed it: in the background, where no
	 * market language is served, and as a process of its own.
	 *
	 * @param int $limit Addresses one request carries at most.
	 */
	private function send_now( int $limit = IndexNow::LIMIT ): void {
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
		MarketPages::forget();
		MarketTerms::forget();

		$state               = IndexNowState::get();
		$state['sent_at']    = null;
		$state['wait_until'] = null;
		IndexNowState::save( $state );

		( new IndexNowRun( null, null, $limit ) )->run();
	}

	/**
	 * A published page.
	 *
	 * @param string              $edition Language.
	 * @param string              $slug    Slug.
	 * @param array<string,mixed> $args    More fields.
	 */
	private function page( string $edition, string $slug, array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_type'  => 'page',
				'post_name'  => $slug,
				'post_title' => ucfirst( $slug ),
			)
		);
	}

	/**
	 * Change a post and send it.
	 *
	 * @param int $post_id Post ID.
	 * @return list<list<string>> The addresses of each request, hosts included.
	 */
	private function change( int $post_id ): array {
		$this->fake->requests = array();

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Changed ' . wp_generate_password( 8, false ) . '.',
			)
		);
		$this->assertSame( array( $post_id ), ( new IndexNowQueue() )->all()['posts'], 'The queue holds the page, not its addresses.' );
		$this->send_now();
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		return $this->fake->url_lists();
	}

	/**
	 * German (Austria) as it goes live: a home that lists its one post, a
	 * topic without a page of its own, a page, two market pages and two
	 * market term archives. What it does not show: a page left out of it,
	 * one whose address it has itself, an empty topic, one with an Austrian
	 * version and the English content.
	 *
	 * @return array{ids:array<string,int>,urls:list<string>} IDs by slug, and the launch's addresses in order.
	 */
	private function austria_goes_live(): array {
		$ids             = $this->add_topics();
		$ids['neues']    = $this->post_in( 'de-at', array( 'post_name' => 'neues' ) );
		$ids['anreise']  = $this->page( 'de-at', 'anreise' );
		$ids['zubehoer'] = $this->named_term( 'de', 'zubehoer' );
		$ids['leer']     = $this->named_term( 'de', 'leer' );
		$ids['sonder']   = $this->page( 'de', 'sonderangebot' );
		// Its German namesake has the same address, where Austria's own page answers.
		$this->page( 'de', 'anreise' );
		wp_set_object_terms( $ids['filterpapier'], array( $ids['filter'], $ids['zubehoer'] ), 'topic' );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $ids['sonder'] ), 'de-at', false );

		( new EditionService() )->hide( Actor::system(), 'de-at' );
		$this->turn_on();
		( new EditionService() )->launch( Actor::system(), 'de-at' );
		$this->assertSame(
			array(
				'posts'    => array(),
				'launches' => array( 'de-at' => null ),
			),
			( new IndexNowQueue() )->all()
		);

		return array(
			'ids'  => $ids,
			'urls' => array(
				'http://example.org/at/',
				'http://example.org/at/topic/kaffeefilter/',
				'http://example.org/at/neues/',
				'http://example.org/at/anreise/',
				'http://example.org/at/handmuehle/',
				'http://example.org/at/filterpapier/',
				'http://example.org/at/topic/muehlen/',
				'http://example.org/at/topic/zubehoer/',
			),
		);
	}

	public function test_a_changed_page_goes_out_at_its_own_address_and_in_every_market_that_shows_it(): void {
		$this->add_switzerland();
		$this->turn_on();

		$guide = $this->page( 'de', 'ratgeber' );
		$about = $this->page( 'en', 'about' );
		$this->assertSame( array( $guide, $about ), ( new IndexNowQueue() )->all()['posts'] );

		$this->send_now();

		$this->assertSame(
			array( array( 'http://example.org/de/ratgeber/', 'http://example.org/at/ratgeber/', 'http://example.org/ch/ratgeber/', 'http://example.org/about/' ) ),
			$this->fake->url_lists(),
			'One request, each address once.'
		);
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_only_markets_that_show_the_page_when_it_is_sent_are_named(): void {
		$guide = $this->page( 'de', 'ratgeber' );
		$post  = $this->post_in( 'de', array( 'post_name' => 'neuigkeit' ) );
		$this->turn_on();
		$own = array( array( 'http://example.org/de/ratgeber/' ) );

		$this->assertSame( array( array( 'http://example.org/de/neuigkeit/' ) ), $this->change( $post ), 'A type the site did not choose.' );

		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $guide ), 'de-at', false );
		$this->assertSame( $own, $this->change( $guide ), 'Left out of German (Austria).' );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $guide ), 'de-at', true );
		$this->assertSame( array( array( 'http://example.org/de/ratgeber/', 'http://example.org/at/ratgeber/' ) ), $this->change( $guide ) );

		( new EditionService() )->hide( Actor::system(), 'de-at' );
		$this->assertSame( $own, $this->change( $guide ), 'German (Austria) is hidden.' );
		$this->change_edition( 'de-at', array( 'state' => 'live' ) );
		( new IndexNowQueue() )->clear();

		$adapter                 = new FakeSeoPlugin();
		$adapter->excluded_posts = array( $guide );
		add_filter( 'sitechorus_indexability_adapter', static fn () => $adapter );
		$this->assertSame( array(), $this->change( $guide ), 'Kept out of search engines.' );
		remove_all_filters( 'sitechorus_indexability_adapter' );

		$own_version = $this->page( 'de-at', 'ratgeber-oesterreich' );
		$this->link( ObjectRef::POST, $guide, $own_version );
		( new IndexNowQueue() )->clear();
		$this->assertSame( $own, $this->change( $guide ), 'German (Austria) has its own version.' );
		$this->assertSame( array( array( 'http://example.org/at/ratgeber-oesterreich/' ) ), $this->change( $own_version ) );
	}

	public function test_the_page_a_market_shows_at_a_shared_address_goes_out_there(): void {
		$this->add_switzerland();
		$german   = $this->page( 'de', 'kontakt' );
		$austrian = $this->page( 'de-at', 'kontakt' );
		$this->turn_on();

		$own = 'http://example.org/de/kontakt/';
		$at  = 'http://example.org/at/kontakt/';
		$ch  = 'http://example.org/ch/kontakt/';

		$this->assertSame( array( array( $own ) ), $this->change( $german ) );
		$this->assertSame( array( array( $at, $ch ) ), $this->change( $austrian ) );

		// Kept only in German (Austria), it leaves the address in German (Switzerland) to the German page.
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $austrian ), GroupMeta::ROLE_MARKET_ONLY );
		( new IndexNowQueue() )->clear();
		$this->assertSame( array( array( $own, $ch ) ), $this->change( $german ) );
		$this->assertSame( array( array( $at ) ), $this->change( $austrian ) );
	}

	public function test_a_page_with_a_password_goes_out_under_no_address_until_it_is_open(): void {
		$guide = $this->page( 'de', 'ratgeber' );
		$this->turn_on();
		$both = array( array( 'http://example.org/de/ratgeber/', 'http://example.org/at/ratgeber/' ) );
		$this->assertSame( $both, $this->change( $guide ) );

		// A change waits for the send when the page gets its password: neither address goes out.
		wp_update_post(
			array(
				'ID'           => $guide,
				'post_content' => 'Changed again.',
			)
		);
		wp_update_post(
			array(
				'ID'            => $guide,
				'post_password' => 'garlic',
			)
		);
		$this->assertSame( array( $guide ), ( new IndexNowQueue() )->all()['posts'] );
		$this->fake->requests = array();
		$this->send_now();
		$this->assertSame( array(), $this->fake->url_lists(), 'German (Austria) shows the page, and asks for the password too.' );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		wp_update_post(
			array(
				'ID'            => $guide,
				'post_password' => '',
			)
		);
		$this->assertSame( array( $guide ), ( new IndexNowQueue() )->all()['posts'] );
		$this->send_now();
		$this->assertSame( $both, $this->fake->url_lists() );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_market_address_on_another_host_is_left_out_and_the_own_address_goes_out(): void {
		$guide = $this->page( 'de', 'ratgeber' );
		$this->turn_on();
		// A filter or another plugin may move an address to a host that is not the site's.
		$link = static fn ( string $url ): string => str_starts_with( $url, 'http://example.org/at/' ) ? 'http://other.example/ratgeber/' : $url;
		add_filter( 'page_link', $link, PHP_INT_MAX );

		try {
			$sent = $this->change( $guide );
		} finally {
			remove_filter( 'page_link', $link, PHP_INT_MAX );
		}

		$this->assertSame( array( array( 'http://example.org/de/ratgeber/' ) ), $sent );
		$this->assertSame( array( 'example.org' ), array_map( static fn ( array $request ): string => (string) $request['body']['host'], $this->fake->requests ) );
		$this->assertSame( array( array( 'http://example.org/de/ratgeber/', 'http://example.org/at/ratgeber/' ) ), $this->change( $guide ), 'Without the filter both go out.' );
	}

	public function test_a_market_on_its_own_domain_gets_its_addresses_in_its_own_request(): void {
		$this->set_address(
			'de-at',
			array(
				'mode'   => 'domain',
				'domain' => 'example.at',
			)
		);
		$guide = $this->page( 'de', 'ratgeber' );
		$this->page( 'de-at', 'anreise' );
		$this->turn_on();

		$this->assertSame( array( array( 'http://example.org/de/ratgeber/' ), array( 'http://example.at/ratgeber/' ) ), $this->change( $guide ) );
		$this->assertSame( array( 'example.org', 'example.at' ), array_map( static fn ( array $request ): string => (string) $request['body']['host'], $this->fake->requests ) );

		// While the launch goes out on one of its hosts, the page waits with both addresses.
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		( new EditionService() )->launch( Actor::system(), 'de-at' );
		wp_update_post(
			array(
				'ID'           => $guide,
				'post_excerpt' => 'Kurz gefasst.',
			)
		);
		$about                = $this->page( 'en', 'about' );
		$this->fake->requests = array();
		$this->send_now();

		$this->assertSame( array( array( 'http://example.at/anreise/', 'http://example.at/ratgeber/' ), array( 'http://example.org/about/' ) ), $this->fake->url_lists() );
		$this->assertSame( array( $guide ), ( new IndexNowQueue() )->all()['posts'] );
		$this->assertNotContains( $about, ( new IndexNowQueue() )->all()['posts'] );

		$this->fake->requests = array();
		$this->send_now();
		$this->assertSame( array( array( 'http://example.org/de/ratgeber/' ), array( 'http://example.at/ratgeber/' ) ), $this->fake->url_lists() );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_markets_launch_ends_with_its_market_pages_and_term_archives(): void {
		[ 'ids' => $ids, 'urls' => $urls ] = $this->austria_goes_live();

		$this->send_now();

		$this->assertSame( array( $urls ), $this->fake->url_lists() );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertSame( 'Told search engines about 8 pages of German (Austria), which went live.', IndexNowState::get()['last']['sentence'] ?? null );

		// What an SEO plugin keeps out stays out at the market address too.
		$adapter                 = new FakeSeoPlugin();
		$adapter->excluded_posts = array( $ids['handmuehle'] );
		$adapter->excluded_terms = array( $ids['zubehoer'] );
		add_filter( 'sitechorus_indexability_adapter', static fn () => $adapter );
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		( new EditionService() )->launch( Actor::system(), 'de-at' );
		$this->send_now();

		$this->assertSame( array_values( array_diff( $urls, array( 'http://example.org/at/handmuehle/', 'http://example.org/at/topic/zubehoer/' ) ) ), $this->fake->url_lists()[1] );
	}

	public function test_a_markets_launch_continues_where_it_stopped_in_every_step(): void {
		[ 'ids' => $ids, 'urls' => $urls ] = $this->austria_goes_live();

		$positions = array();

		// One address a request, and a last run that finds nothing left.
		foreach ( range( 1, 12 ) as $run ) {
			if ( ! ( new IndexNowQueue() )->has_work() ) {
				break;
			}

			$this->send_now( 1 );
			$positions[] = ( new IndexNowQueue() )->all()['launches']['de-at'] ?? null;
		}

		$this->assertSame( array_map( static fn ( string $url ): array => array( $url ), $urls ), $this->fake->url_lists(), 'Each address once, in order.' );
		$this->assertSame(
			array(
				'home',
				'term:' . $ids['kaffeefilter'],
				'post:' . $ids['neues'],
				'post:' . $ids['anreise'],
				'market_post:' . $ids['handmuehle'],
				'market_post:' . $ids['filterpapier'],
				'market_term:' . $ids['muehlen'],
				'market_term:' . $ids['zubehoer'],
				null,
			),
			$positions
		);
	}

	public function test_a_launch_that_waits_since_before_the_last_steps_goes_on_with_them(): void {
		[ 'ids' => $ids, 'urls' => $urls ] = $this->austria_goes_live();

		( new IndexNowQueue() )->advance_launch( 'de-at', 'post:' . $ids['anreise'] );
		$this->send_now();

		$this->assertSame( array( array_slice( $urls, 4 ) ), $this->fake->url_lists() );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_language_without_market_pages_ends_its_launch_with_its_own_posts(): void {
		[ 'ids' => $ids, 'urls' => $urls ] = $this->austria_goes_live();

		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$this->send_now();
		// Without market pages the topic lists nothing.
		$this->assertSame( array( array( $urls[0], $urls[2], $urls[3] ) ), $this->fake->url_lists() );

		// It may have stopped in a step it no longer has.
		( new IndexNowQueue() )->add_launch( 'de-at' );
		( new IndexNowQueue() )->advance_launch( 'de-at', 'market_post:' . $ids['handmuehle'] );
		$this->send_now();
		$this->assertCount( 1, $this->fake->requests );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_live_market_sends_its_market_pages_when_a_language_it_shows_them_from_goes_live(): void {
		$this->add_switzerland();
		$this->add_topics();
		$this->page( 'de-at', 'anreise' );
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		$this->turn_on();

		( new EditionService() )->launch( Actor::system(), 'de-at' );
		$this->assertSame(
			array(
				'de-at' => null,
				'de-ch' => IndexNowQueue::MARKET_STEPS,
			),
			( new IndexNowQueue() )->all()['launches'],
			'German (Switzerland) shows the Austrian pages now.'
		);

		// One launch a host and run: German (Austria)'s first, then what German (Switzerland) shows.
		$this->send_now();
		$this->send_now();

		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertCount( 2, $this->fake->url_lists() );
		$this->assertSame(
			array(
				array( 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/at/anreise/', 'http://example.org/at/handmuehle/', 'http://example.org/at/filterpapier/', 'http://example.org/at/topic/muehlen/' ),
				// The Austrian page and topic are new there; the rest goes out again with them.
				array( 'http://example.org/ch/handmuehle/', 'http://example.org/ch/filterpapier/', 'http://example.org/ch/anreise/', 'http://example.org/ch/topic/muehlen/', 'http://example.org/ch/topic/kaffeefilter/' ),
			),
			$this->fake->url_lists(),
			'German (Switzerland) sends its market pages and archives, without its home, its own terms and its own posts.'
		);
		$this->assertSame( 'Told search engines about 5 market pages of German (Switzerland).', IndexNowState::get()['last']['sentence'] ?? null );
	}

	public function test_a_kind_chosen_for_market_pages_sends_the_market_steps_of_every_live_market(): void {
		$this->add_switzerland();
		$this->add_topics();
		$this->choose_taxonomies( array() );
		$this->turn_on();

		$this->choose_taxonomies( array( 'topic' ) );
		$this->assertSame(
			array(
				'de-at' => IndexNowQueue::MARKET_STEPS,
				'de-ch' => IndexNowQueue::MARKET_STEPS,
			),
			( new IndexNowQueue() )->all()['launches']
		);

		$this->send_now();
		$this->send_now();

		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertSame(
			array(
				array( 'http://example.org/at/handmuehle/', 'http://example.org/at/filterpapier/', 'http://example.org/at/topic/muehlen/' ),
				array( 'http://example.org/ch/handmuehle/', 'http://example.org/ch/filterpapier/', 'http://example.org/ch/topic/muehlen/', 'http://example.org/ch/topic/kaffeefilter/' ),
			),
			$this->fake->url_lists(),
			'No home, no own term and no own post again.'
		);

		// A kind taken away, and a language that shows fewer pages, send nothing.
		$this->choose_taxonomies( array() );
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		// A live language that starts showing market pages sends them.
		$this->change_edition( 'de-at', array( 'content_policy' => 'market_pages' ) );
		$this->assertSame( array( 'de-at' => IndexNowQueue::MARKET_STEPS ), ( new IndexNowQueue() )->all()['launches'] );

		// A hidden market sends nothing.
		( new IndexNowQueue() )->clear();
		( new EditionService() )->hide( Actor::system(), 'de-ch' );
		$this->choose_taxonomies( array( 'topic' ) );
		$this->assertSame( array( 'de-at' => IndexNowQueue::MARKET_STEPS ), ( new IndexNowQueue() )->all()['launches'] );
	}

	public function test_many_changed_pages_cost_no_query_each(): void {
		global $wpdb;

		$measured = array();

		// The first run writes what every later one finds.
		foreach ( array( 1, 2, 12 ) as $count ) {
			for ( $i = 0; $i < $count; ++$i ) {
				$this->page( 'de', 'seite-' . $count . '-' . $i );
			}

			$this->turn_on();

			foreach ( get_posts(
				array(
					'post_type'   => 'page',
					'numberposts' => $count,
					'fields'      => 'ids',
				)
			) as $page ) {
				( new IndexNowQueue() )->add_post( (int) $page );
			}

			$this->fake->requests = array();
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->send_now();
			$measured[ $count ] = $wpdb->num_queries - $before;
			$this->assertCount( 2 * $count, $this->fake->url_lists()[0] );
		}

		$this->assertSame( $measured[2], $measured[12] );
	}

	public function test_many_terms_of_a_market_cost_no_query_each(): void {
		global $wpdb;

		$ids      = $this->austria_goes_live()['ids'];
		$measured = array();

		// Terms of the market with nothing but market pages, with and without a chosen taxonomy. The first run writes what every later one finds.
		foreach ( array( 1, 2, 12 ) as $count ) {
			for ( $i = 0; $i < $count; ++$i ) {
				$german = $this->named_term( 'de', 'thema-' . $count . '-' . $i );
				$this->link( ObjectRef::TERM, $german, $this->named_term( 'de-at', 'kapitel-' . $count . '-' . $i ) );
				wp_set_object_terms( $ids['handmuehle'], array( $german ), 'topic', true );
			}

			foreach ( array( array( 'topic' ), array() ) as $chosen ) {
				$this->choose_taxonomies( $chosen );
				( new IndexNowQueue() )->clear();
				( new IndexNowQueue() )->add_launch( 'de-at' );

				$this->fake->requests = array();
				wp_cache_flush();
				$before = $wpdb->num_queries;
				$this->send_now();
				$measured[ count( $chosen ) ][ $count ] = $wpdb->num_queries - $before;
				$this->assertContains( 'http://example.org/at/topic/kapitel-' . $count . '-0/', $this->fake->url_lists()[0] );
			}
		}

		$this->assertSame( $measured[1][2], $measured[1][12] );
		$this->assertSame( $measured[0][2], $measured[0][12] );
	}
}
