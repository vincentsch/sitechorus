<?php
/**
 * Telling search engines about new and changed pages through IndexNow.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use ActionScheduler;
use ActionScheduler_Store;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\IndexNowSenders;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\FakeIndexNow;
use SiteChorus\Tests\Support\FakeSeoPlugin;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Error;
use wpdb;

final class IndexNowTest extends RequestsTestCase {

	private FakeIndexNow $fake;

	public function set_up(): void {
		parent::set_up();

		$this->fake = new FakeIndexNow();
		$this->fake->install();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$this->fake->uninstall();
		remove_all_filters( IndexNowSenders::FILTER );
		remove_all_filters( 'sitechorus_indexability_adapter' );

		parent::tear_down();
	}

	private function turn_on(): void {
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
	}

	private function key(): string {
		return IndexNowState::get()['key'];
	}

	/**
	 * The waiting sends.
	 *
	 * @return list<int>
	 */
	private function pending(): array {
		return array_values(
			array_map(
				'intval',
				as_get_scheduled_actions(
					array(
						'hook'     => IndexNow::HOOK,
						'group'    => ScheduledEvents::ACTION_GROUP,
						'status'   => ActionScheduler_Store::STATUS_PENDING,
						'per_page' => 20,
					),
					'ids'
				)
			)
		);
	}

	/**
	 * When the one waiting send is due.
	 */
	private function due_at(): int {
		$pending = $this->pending();
		$this->assertCount( 1, $pending, 'One waiting send.' );

		return ActionScheduler::store()->fetch_action( (string) $pending[0] )->get_schedule()->get_date()->getTimestamp();
	}

	/**
	 * Run a send now, as if the clock allowed it.
	 *
	 * @param int $limit Addresses one request carries at most.
	 */
	private function send_now( int $limit = IndexNow::LIMIT ): void {
		$this->clear_clock();
		( new IndexNowRun( null, null, $limit ) )->run();
	}

	private function clear_clock(): void {
		$state               = IndexNowState::get();
		$state['sent_at']    = null;
		$state['wait_until'] = null;
		IndexNowState::save( $state );
	}

	/**
	 * Store an option as another request does, in the database only, past
	 * this process's object cache.
	 *
	 * @param string    $option     Option name.
	 * @param mixed     $value      Value.
	 * @param wpdb|null $connection The other request's own connection; null uses this test's.
	 */
	private function stored_elsewhere( string $option, mixed $value, ?wpdb $connection = null ): void {
		$connection = $connection ?? $GLOBALS['wpdb'];
		$stored     = $connection->replace(
			$connection->options,
			array(
				'option_name'  => $option,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => 'off',
			)
		);

		$this->assertNotFalse( $stored, $connection->last_error );
	}

	/**
	 * The queued posts as the database holds them.
	 *
	 * @return list<int>
	 */
	private function stored_posts(): array {
		global $wpdb;

		$value = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", IndexNowQueue::OPTION ) ) );

		return is_array( $value ) && is_array( $value['posts'] ?? null ) ? array_values( array_map( 'intval', $value['posts'] ) ) : array();
	}

	/**
	 * Another process: a database connection of its own that holds the
	 * queue's lock.
	 */
	private function other_process_with_the_lock(): wpdb {
		global $wpdb;

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->base_prefix );
		// On a network the site's own tables, options among them, come with its ID.
		$other->set_blog_id( get_current_blog_id() );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', ( new NamedLock( 'indexnow' ) )->name( 'queue' ) ) ) );

		return $other;
	}

	/**
	 * Let another process store a queue right before this one next writes
	 * its own, the moment a lock would have kept them apart.
	 *
	 * @param list<int>|null $meanwhile The posts it stores; null once it did, and for none.
	 * @param wpdb|null      $other     Its connection; null uses this test's, inside the suite's transaction.
	 * @param array          $launches  The launches it stores, each with the last object sent.
	 * @phpstan-param array<string,string|null> $launches
	 * @return callable The `query` filter.
	 */
	private function write_before_the_next_change( ?array &$meanwhile, ?wpdb $other = null, array &$launches = array() ): callable {
		$filter = function ( string $query ) use ( $other, &$meanwhile, &$launches ): string {
			if ( null !== $meanwhile && str_contains( $query, IndexNowQueue::OPTION ) && 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $query ) ) {
				$queue     = array(
					'posts'    => $meanwhile,
					'launches' => $launches,
				);
				$meanwhile = null;
				$this->stored_elsewhere( IndexNowQueue::OPTION, $queue, $other );
			}

			return $query;
		};

		add_filter( 'query', $filter );

		return $filter;
	}

	/**
	 * The lines of the "Search engines" kind, oldest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function lines(): array {
		return array_reverse( ( new ActivityLog() )->page( Actor::system(), 50, 0, array( 'kind' => 'search_engines' ) )['entries'] );
	}

	/**
	 * A published post in the main language.
	 *
	 * @param string $title Title.
	 */
	private function published( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * A hidden German with a category that lists a post, an empty category,
	 * two more published posts and a draft. Written while German was live,
	 * as a site prepares a language before hiding it for a relaunch.
	 *
	 * @return array<string,int>
	 */
	private function hidden_german(): array {
		$this->add_german();

		$ids               = array(
			'beet'  => $this->term_in( 'de', 'category', array( 'name' => 'Beet' ) ),
			'leer'  => $this->term_in( 'de', 'category', array( 'name' => 'Leer' ) ),
			'draft' => $this->post_in(
				'de',
				array(
					'post_title'  => 'Entwurf',
					'post_status' => 'draft',
				)
			),
		);
		$ids['tomaten']    = $this->post_in(
			'de',
			array(
				'post_title'    => 'Tomaten',
				'post_category' => array( $ids['beet'] ),
			)
		);
		$ids['gurken']     = $this->post_in( 'de', array( 'post_title' => 'Gurken' ) );
		$ids['radieschen'] = $this->post_in( 'de', array( 'post_title' => 'Radieschen' ) );

		( new EditionService() )->hide( Actor::system(), 'de' );

		return $ids;
	}

	public function test_the_key_file_answers_on_every_host_only_while_the_setting_is_on(): void {
		$this->add_german();
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->turn_on();
		$key = $this->key();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );

		// The real handler stops the request; the probe records what it would answer.
		$found = array();
		$probe = static function ( $wp ) use ( &$found ): void {
			$found[] = IndexNow::key_file_request( $wp );
		};
		remove_action( 'parse_request', array( IndexNow::class, 'serve_key_file' ), 0 );
		add_action( 'parse_request', $probe, 0 );

		try {
			foreach ( array( 'http://example.org/' . $key . '.txt', 'http://example.de/' . $key . '.txt' ) as $url ) {
				$this->visit( $url );
			}

			foreach ( array( 'http://example.org/' . str_repeat( 'b', 32 ) . '.txt', 'http://example.org/notes.txt', 'http://example.org/de/' . $key . '.txt', 'http://example.org/' . $key . '.txt.bak' ) as $url ) {
				$this->visit( $url );
			}

			$this->assertSame( array( $key, $key, null, null, null, null ), $found );

			// Off, the address is an ordinary 404; the key stays for later.
			( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => false ) ) );
			$found = array();
			$this->visit( 'http://example.org/' . $key . '.txt' );
			$this->assertSame( array( null ), $found );
			$this->assertTrue( is_404() );
			$this->assertSame( $key, $this->key() );

			// On again, the same key answers.
			$this->turn_on();
			$this->assertSame( $key, $this->key() );
		} finally {
			remove_action( 'parse_request', $probe, 0 );
			add_action( 'parse_request', array( IndexNow::class, 'serve_key_file' ), 0, 1 );
		}

		ob_start();
		IndexNow::send_key_file( $key );
		$this->assertSame( $key, (string) ob_get_clean(), 'The key is the whole body.' );
	}

	public function test_a_published_post_goes_out_once_in_the_scheduled_send(): void {
		$this->turn_on();
		$post_id = $this->published( 'Spring garden' );
		// A second change before the send adds no second address.
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Spring garden tips',
			)
		);

		$this->assertSame( array( $post_id ), ( new IndexNowQueue() )->all()['posts'] );
		$this->assertEqualsWithDelta( time() + IndexNow::DELAY, $this->due_at(), 5, 'A few minutes after the change.' );
		$this->assertSame( array(), $this->fake->requests, 'Saving sends nothing.' );

		ActionScheduler::runner()->process_action( $this->pending()[0], 'tests' );

		$key = $this->key();
		$this->assertCount( 1, $this->fake->requests );
		$request = $this->fake->requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'application/json; charset=utf-8', $request['headers']['content-type'] );
		$this->assertSame( 15, $request['timeout'] );
		$this->assertSame(
			array(
				'host'        => 'example.org',
				'key'         => $key,
				'keyLocation' => 'http://example.org/' . $key . '.txt',
				'urlList'     => array( 'http://example.org/spring-garden/' ),
			),
			$request['body']
		);

		$state = IndexNowState::get();
		$this->assertNotNull( $state['sent_at'] );
		$this->assertSame(
			array(
				'kind'      => 'changes',
				'edition'   => null,
				'host'      => 'example.org',
				'addresses' => 1,
				'result'    => 'accepted',
				'status'    => 202,
				'sentence'  => 'Told search engines about 1 new or changed page.',
			),
			array_diff_key( (array) $state['last'], array( 'at' => true ) )
		);
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertSame( array(), $this->pending(), 'Nothing more to send.' );

		$lines = $this->lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'search_engines_notified', $lines[0]['action'] );
		$this->assertSame( 'Told search engines about 1 new or changed page (IndexNow).', $lines[0]['message'] );
		$this->assertSame( 'SiteChorus told search engines about 1 new or changed page (IndexNow).', Labels::activity_sentence( $lines[0] ) );
		$this->assertSame(
			array(
				'host'      => 'example.org',
				'kind'      => 'changes',
				'edition'   => null,
				'count'     => 1,
				'status'    => 202,
				'addresses' => array( 'http://example.org/spring-garden/' ),
			),
			$lines[0]['details']
		);
	}

	public function test_nothing_goes_out_for_meta_drafts_hidden_languages_noindex_site_parts_or_a_discouraged_site(): void {
		$this->add_hidden_french();
		$kept    = $this->published( 'Old news' );
		$noindex = $this->published( 'Private notes' );
		$this->turn_on();

		// A save that changes only meta, a draft, a page in a hidden language and a site part.
		wp_update_post(
			array(
				'ID'         => $kept,
				'meta_input' => array( 'mood' => 'sunny' ),
			)
		);
		self::factory()->post->create(
			array(
				'post_title'  => 'Draft',
				'post_status' => 'draft',
			)
		);
		$french = self::factory()->post->create(
			array(
				'post_title'  => 'Brouillon',
				'post_status' => 'draft',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $french ), 'fr' );
		wp_publish_post( $french );
		self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_title'  => 'Footer',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( array(), ( new IndexNowQueue() )->all()['posts'] );

		// A page the SEO plugin keeps out of search results is queued, then dropped when the send checks it.
		$adapter                 = new FakeSeoPlugin();
		$adapter->excluded_posts = array( $noindex );
		add_filter( 'sitechorus_indexability_adapter', static fn () => $adapter );
		wp_update_post(
			array(
				'ID'         => $noindex,
				'post_title' => 'Private notes, again',
			)
		);
		$this->assertSame( array( $noindex ), ( new IndexNowQueue() )->all()['posts'] );
		$this->send_now();
		$this->assertSame( array(), $this->fake->requests );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		// While the site discourages search engines, nothing is queued and what waited is dropped.
		wp_update_post(
			array(
				'ID'           => $kept,
				'post_content' => 'Changed before the switch.',
			)
		);
		update_option( 'blog_public', '0' );
		wp_update_post(
			array(
				'ID'           => $kept,
				'post_excerpt' => 'Changed after the switch.',
			)
		);
		$this->assertSame( array( $kept ), ( new IndexNowQueue() )->all()['posts'] );
		$this->send_now();
		$this->assertSame( array(), $this->fake->requests );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertSame( array(), $this->lines() );
	}

	public function test_a_page_with_a_password_goes_out_only_once_it_is_open(): void {
		$open = $this->published( 'Open garden' );
		$shut = $this->published( 'Closed garden' );
		$this->turn_on();

		// Publishing or changing a page with a password queues nothing.
		$protected = self::factory()->post->create(
			array(
				'post_title'    => 'Members only',
				'post_status'   => 'publish',
				'post_password' => 'garlic',
			)
		);
		wp_update_post(
			array(
				'ID'         => $protected,
				'post_title' => 'Members only, 2027',
			)
		);
		$this->assertSame( array(), ( new IndexNowQueue() )->all()['posts'] );

		// Giving a page a password neither, as unpublishing it: a change that waited for the send is dropped by it.
		foreach ( array( $open, $shut ) as $post_id ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => 'Changed.',
				)
			);
		}
		wp_update_post(
			array(
				'ID'            => $shut,
				'post_password' => 'garlic',
			)
		);
		$this->assertSame( array( $open, $shut ), ( new IndexNowQueue() )->all()['posts'] );
		$this->send_now();
		$this->assertSame( array( array( get_permalink( $open ) ) ), $this->fake->url_lists() );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		// Without its password, the page is open to everyone and goes out, though nothing else of it changed.
		wp_update_post(
			array(
				'ID'            => $protected,
				'post_password' => '',
			)
		);
		$this->assertSame( array( $protected ), ( new IndexNowQueue() )->all()['posts'] );
		$this->send_now();
		$this->assertSame( array( get_permalink( $protected ) ), $this->fake->url_lists()[1] );
	}

	public function test_a_launch_leaves_out_pages_with_a_password(): void {
		$ids = $this->hidden_german();
		wp_update_post(
			array(
				'ID'            => $ids['gurken'],
				'post_password' => 'garlic',
			)
		);
		$this->turn_on();
		( new EditionService() )->launch( Actor::system(), 'de' );

		$this->send_now();

		$this->assertSame(
			array( array( 'http://example.org/de/', get_term_link( $ids['beet'] ), get_permalink( $ids['tomaten'] ), get_permalink( $ids['radieschen'] ) ) ),
			$this->fake->url_lists()
		);
	}

	public function test_a_launch_sends_the_languages_indexable_addresses_once_with_its_home_first(): void {
		$ids = $this->hidden_german();
		$this->turn_on();

		( new EditionService() )->launch( Actor::system(), 'de' );
		$this->assertSame( array( 'de' => null ), ( new IndexNowQueue() )->all()['launches'] );
		$this->assertCount( 1, $this->pending() );

		$this->send_now();

		$this->assertSame(
			array(
				array(
					'http://example.org/de/',
					get_term_link( $ids['beet'] ),
					get_permalink( $ids['tomaten'] ),
					get_permalink( $ids['gurken'] ),
					get_permalink( $ids['radieschen'] ),
				),
			),
			$this->fake->url_lists(),
			'The empty category and the draft stay out.'
		);
		$this->assertStringStartsWith( 'http://example.org/de/', get_term_link( $ids['beet'] ) );
		$this->assertSame( array(), ( new IndexNowQueue() )->all()['launches'] );

		$last = (array) IndexNowState::get()['last'];
		$this->assertSame( 'launch', $last['kind'] );
		$this->assertSame( 'de', $last['edition'] );
		$this->assertSame( 'Told search engines about 5 pages of German, which went live.', $last['sentence'] );
		$this->assertSame( 'Told search engines about 5 pages of German, which went live (IndexNow).', $this->lines()[0]['message'] );
		$this->assertSame( 'de', $this->lines()[0]['edition'] );

		// The launch went out once.
		$this->send_now();
		$this->assertCount( 1, $this->fake->requests );

		// Going live again through an update of the language sends it again.
		( new EditionService() )->hide( Actor::system(), 'de' );
		( new EditionService() )->update( Actor::system(), 'de', array( 'state' => 'live' ) );
		$this->assertSame( array( 'de' => null ), ( new IndexNowQueue() )->all()['launches'] );
		$this->send_now();
		$this->assertCount( 2, $this->fake->requests );
		$this->assertSame( $this->fake->url_lists()[0], $this->fake->url_lists()[1] );
	}

	public function test_a_launch_larger_than_one_request_continues_after_the_last_object_sent(): void {
		$ids = $this->hidden_german();
		$this->turn_on();
		( new EditionService() )->launch( Actor::system(), 'de' );

		$sent = array();

		foreach ( range( 1, 4 ) as $run ) {
			if ( ! ( new IndexNowQueue() )->has_work() ) {
				break;
			}
			$this->send_now( 2 );
		}

		foreach ( $this->fake->url_lists() as $list ) {
			$this->assertLessThanOrEqual( 2, count( $list ) );
			$sent = array_merge( $sent, $list );
		}

		$this->assertSame( 3, count( $this->fake->requests ), 'Five addresses in requests of two.' );
		$this->assertSame(
			array( 'http://example.org/de/', get_term_link( $ids['beet'] ), get_permalink( $ids['tomaten'] ), get_permalink( $ids['gurken'] ), get_permalink( $ids['radieschen'] ) ),
			$sent,
			'Each address once, in order.'
		);
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_launch_remembers_where_it_stopped_between_runs(): void {
		$ids = $this->hidden_german();
		$this->turn_on();
		( new EditionService() )->launch( Actor::system(), 'de' );

		$this->send_now( 2 );
		$this->assertSame( array( 'de' => 'term:' . $ids['beet'] ), ( new IndexNowQueue() )->all()['launches'] );

		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		$this->send_now( 2 );
		$this->assertSame( array( 'de' => 'post:' . $ids['gurken'] ), ( new IndexNowQueue() )->all()['launches'] );
		// The next run waits for the clock: 10 minutes after this one.
		$this->assertEqualsWithDelta( time() + IndexNow::INTERVAL, $this->due_at(), 5 );
	}

	public function test_changed_pages_beyond_one_request_go_out_in_the_next_run(): void {
		$this->turn_on();
		$posts = array( $this->published( 'One' ), $this->published( 'Two' ), $this->published( 'Three' ) );
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		$this->send_now( 2 );
		$this->assertSame( array( array( get_permalink( $posts[0] ), get_permalink( $posts[1] ) ) ), $this->fake->url_lists() );
		$this->assertSame( array( $posts[2] ), ( new IndexNowQueue() )->all()['posts'] );
		$this->assertEqualsWithDelta( time() + IndexNow::INTERVAL, $this->due_at(), 5, 'Ten minutes later.' );

		$this->send_now( 2 );
		$this->assertSame( array( get_permalink( $posts[2] ) ), $this->fake->url_lists()[1] );
		$this->assertSame( 'Told search engines about 2 new or changed pages (IndexNow).', $this->lines()[0]['message'] );
	}

	public function test_a_hosts_launch_goes_first_and_its_changed_pages_follow(): void {
		$this->hidden_german();
		$changed = $this->published( 'Seed catalogue' );
		$this->turn_on();
		wp_update_post(
			array(
				'ID'         => $changed,
				'post_title' => 'Seed catalogue 2027',
			)
		);
		( new EditionService() )->launch( Actor::system(), 'de' );

		$this->send_now();
		$this->assertCount( 1, $this->fake->requests, 'One request per host.' );
		$this->assertSame( 'http://example.org/de/', $this->fake->url_lists()[0][0] );
		$this->assertSame( array( $changed ), ( new IndexNowQueue() )->all()['posts'] );

		$this->send_now();
		$this->assertSame( array( get_permalink( $changed ) ), $this->fake->url_lists()[1] );
	}

	public function test_two_hosts_get_one_request_each_in_one_run(): void {
		$this->add_german();
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->turn_on();
		$english = $this->published( 'Seeds' );
		$german  = $this->post_in( 'de', array( 'post_title' => 'Samen' ) );
		wp_update_post(
			array(
				'ID'         => $german,
				'post_title' => 'Saatgut',
			)
		);

		$this->send_now();

		$key   = $this->key();
		$hosts = array_map( static fn ( array $request ): array => array( $request['body']['host'], $request['body']['keyLocation'], $request['body']['urlList'] ), $this->fake->requests );
		$this->assertSame(
			array(
				array( 'example.org', 'http://example.org/' . $key . '.txt', array( get_permalink( $english ) ) ),
				array( 'example.de', 'http://example.de/' . $key . '.txt', array( 'http://example.de/samen/' ) ),
			),
			$hosts
		);
		$this->assertCount( 2, $this->lines(), 'One line per request.' );
	}

	public function test_a_run_within_the_clock_sends_nothing_and_waits_for_its_time(): void {
		$this->turn_on();
		$this->published( 'Seeds' );
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		$state            = IndexNowState::get();
		$state['sent_at'] = IndexNowState::iso( time() - 60 );
		IndexNowState::save( $state );

		( new IndexNowRun() )->run();
		$this->assertSame( array(), $this->fake->requests );
		$this->assertEqualsWithDelta( time() - 60 + IndexNow::INTERVAL, $this->due_at(), 5 );

		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		$state               = IndexNowState::get();
		$state['sent_at']    = null;
		$state['wait_until'] = IndexNowState::iso( time() + 1800 );
		IndexNowState::save( $state );

		( new IndexNowRun() )->run();
		$this->assertSame( array(), $this->fake->requests );
		$this->assertEqualsWithDelta( time() + 1800, $this->due_at(), 5 );

		// A save meanwhile is due when the clock allows it, not before.
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		$this->published( 'Bulbs' );
		$this->assertEqualsWithDelta( time() + 1800, $this->due_at(), 5 );
	}

	public function test_accepted_answers(): void {
		$this->turn_on();

		foreach ( array( 200, 202 ) as $status ) {
			$this->fake->will_answer( $status );
			$this->published( 'Accepted ' . $status );
			$this->send_now();

			$last = (array) IndexNowState::get()['last'];
			$this->assertSame( 'accepted', $last['result'] );
			$this->assertSame( $status, $last['status'] );
		}

		$this->assertCount( 2, $this->lines() );
	}

	public function test_refusals_say_what_to_fix_and_are_not_sent_again(): void {
		$this->turn_on();
		$key = $this->key();

		$with_key  = 'IndexNow could not read the key file at http://example.org/' . $key . '.txt. Open that address: it must show the key. A security plugin or a cache may block it. SiteChorus does not send these addresses again.';
		$sentences = array(
			403 => $with_key,
			422 => 'IndexNow says that these addresses do not belong to example.org, or that the key does not match the key file. SiteChorus does not send these addresses again.',
			400 => 'IndexNow could not read the request. SiteChorus does not send these addresses again.',
		);

		foreach ( $sentences as $status => $sentence ) {
			$this->fake->will_answer( $status );
			$this->published( 'Refused ' . $status );
			$this->send_now();

			$last = (array) IndexNowState::get()['last'];
			$this->assertSame( 'refused', $last['result'] );
			$this->assertSame( $status, $last['status'] );
			$this->assertSame( 403 === $status ? 'IndexNow could not read the key file. Someone who manages SiteChorus can open its address under Settings, Addresses.' : $sentence, $last['sentence'], 'The key is not kept a second time.' );
			$this->assertSame( $sentence, ( new SettingsService() )->get( Actor::system() )['indexnow']['last']['sentence'] );
			$this->assertFalse( ( new IndexNowQueue() )->has_work(), 'Refused addresses are not sent again.' );

			$lines = $this->lines();
			$line  = $lines[ count( $lines ) - 1 ];
			$this->assertSame( 'search_engines_refused', $line['action'] );
			$this->assertSame( 'IndexNow refused 1 address. ' . $sentence, $line['message'] );
			$this->assertSame( $line['message'], Labels::activity_sentence( $line ), 'The line names IndexNow, not SiteChorus.' );
		}

		$this->assertSame( array( 'example.org' => '400' ), IndexNowState::get()['refused'] );
		$this->assertCount( 3, $this->fake->requests );
	}

	public function test_a_redirect_is_not_followed(): void {
		$this->turn_on();
		$this->fake->will_answer( array( 307, array( 'location' => 'https://elsewhere.example/collect' ) ) );
		$this->published( 'Redirected' );
		HttpRecorder::reset();

		$this->send_now();

		$this->assertSame( array( IndexNow::ENDPOINT ), HttpRecorder::urls(), 'The key and the addresses go nowhere else.' );
		$last = (array) IndexNowState::get()['last'];
		$this->assertSame( array( 'unclear', null ), array( $last['result'], $last['status'] ) );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_a_changed_page_on_another_host_is_not_sent(): void {
		$this->turn_on();
		$kept  = $this->published( 'Our garden' );
		$moved = $this->published( 'Their garden' );
		$link  = static fn ( string $url, \WP_Post $post ): string => $moved === $post->ID ? 'http://other.example/their-garden/' : $url;
		add_filter( 'post_link', $link, 10, 2 );

		try {
			$this->send_now();
		} finally {
			remove_filter( 'post_link', $link );
		}

		$this->assertSame( array( array( 'http://example.org/our-garden/' ) ), $this->fake->url_lists() );
		$this->assertSame( 'example.org', $this->fake->requests[0]['body']['host'] );
		$this->assertFalse( ( new IndexNowQueue() )->has_work(), 'It leaves the queue as a page that may no longer be sent.' );
		$this->assertSame( get_permalink( $kept ), $this->fake->url_lists()[0][0] );
	}

	public function test_without_readable_addresses_nothing_goes_out_until_they_are_back(): void {
		$this->turn_on();
		$before = $this->published( 'Before the switch' );
		$this->assertTrue( IndexNow::sends( ( new SettingsStore() )->get() ) );

		// Plain permalinks, and those through index.php, which no web server asks WordPress about for a file's name.
		foreach ( array( '', '/index.php/%postname%/' ) as $structure ) {
			$this->use_permalinks( $structure );
			$this->published( 'While they are off' );

			$this->assertFalse( IndexNow::sends( ( new SettingsStore() )->get() ) );
			$this->assertSame( array( $before ), ( new IndexNowQueue() )->all()['posts'], 'A change meanwhile is not queued.' );
			$this->send_now();
			$this->assertSame( array(), $this->fake->requests );
			$this->assertSame( 'Readable addresses are off, so search engines cannot fetch the IndexNow key and SiteChorus sends nothing until you turn them on.', ( new SettingsService() )->get( Actor::system() )['indexnow']['sentence'] );
		}

		// No hourly send for nothing meanwhile, and one as soon as they are back.
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		IndexNow::upkeep();
		$this->assertSame( array(), $this->pending() );

		$this->use_permalinks( '/%postname%/' );
		IndexNow::upkeep();
		$this->assertCount( 1, $this->pending() );
		$this->send_now();
		$this->assertSame( array( array( 'http://example.org/before-the-switch/' ) ), $this->fake->url_lists() );
	}

	public function test_the_same_refusal_twice_writes_one_line_and_a_success_clears_it(): void {
		$this->turn_on();
		$this->fake->will_answer( 403, 403, 202, 403 );

		foreach ( array( 'First', 'Second', 'Third', 'Fourth' ) as $title ) {
			$this->published( $title );
			$this->send_now();
		}

		$this->assertSame( array( 'search_engines_refused', 'search_engines_notified', 'search_engines_refused' ), array_column( $this->lines(), 'action' ) );
	}

	public function test_a_429_stops_the_run_and_waits_as_asked(): void {
		$this->add_german();
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->turn_on();
		$english = $this->published( 'Seeds' );
		$german  = $this->post_in( 'de', array( 'post_title' => 'Samen' ) );
		wp_update_post(
			array(
				'ID'         => $german,
				'post_title' => 'Saatgut',
			)
		);
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		$this->fake->will_answer( array( 429, array( 'retry-after' => '120' ) ) );
		$this->send_now();

		$this->assertCount( 1, $this->fake->requests, 'The run stops at the 429.' );
		$this->assertSame( array( $english, $german ), ( new IndexNowQueue() )->all()['posts'], 'Everything unsent stays queued.' );
		$state = IndexNowState::get();
		$this->assertEqualsWithDelta( time() + 120, (int) IndexNowState::time( $state['wait_until'] ), 5 );
		$this->assertSame( 'waiting', $state['last']['result'] ?? null );
		$this->assertSame( 429, $state['last']['status'] ?? null );
		$this->assertStringStartsWith( 'IndexNow asked SiteChorus to wait. It sends the addresses again after ', (string) ( $state['last']['sentence'] ?? '' ) );
		$this->assertSame( array(), $this->lines(), 'A wait writes no line.' );
		$this->assertEqualsWithDelta( time() + IndexNow::INTERVAL, $this->due_at(), 5, 'The next run waits for the clock and the wait.' );

		// Without Retry-After, an hour.
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		$this->fake->will_answer( 429 );
		$this->send_now();
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, (int) IndexNowState::time( IndexNowState::get()['wait_until'] ), 5 );
		$this->assertCount( 2, ( new IndexNowQueue() )->all()['posts'] );

		// Then both go out.
		$this->send_now();
		$this->assertCount( 4, $this->fake->requests );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertNull( IndexNowState::get()['wait_until'] );
	}

	public function test_a_page_another_request_queues_while_a_run_waits_for_indexnow_stays_queued(): void {
		$this->turn_on();
		$seeds = $this->published( 'Seeds' );
		$bulbs = $this->published( 'Bulbs' );
		( new IndexNowQueue() )->take( array( $bulbs ) );
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		// The run takes Seeds, which empties the queue. While it waits for IndexNow, another request saves Bulbs; then IndexNow asks to wait.
		$elsewhere = function ( $preempt, $args, $url ) use ( $bulbs ) {
			if ( FakeIndexNow::ENDPOINT === $url ) {
				$this->stored_elsewhere(
					IndexNowQueue::OPTION,
					array(
						'posts'    => array( $bulbs ),
						'launches' => array(),
					)
				);
			}

			return $preempt;
		};
		add_filter( 'pre_http_request', $elsewhere, 5, 3 );
		$this->fake->will_answer( 429 );
		$this->send_now();
		remove_filter( 'pre_http_request', $elsewhere, 5 );

		$this->assertEqualsCanonicalizing( array( $seeds, $bulbs ), $this->stored_posts(), 'Seeds goes back into the queue next to Bulbs.' );

		$this->send_now();
		$this->assertEqualsCanonicalizing( array( get_permalink( $seeds ), get_permalink( $bulbs ) ), $this->fake->url_lists()[1] );
	}

	public function test_a_page_another_request_queues_after_a_run_emptied_the_queue_stays_queued(): void {
		$this->turn_on();
		$seeds = $this->published( 'Seeds' );
		$bulbs = $this->published( 'Bulbs' );
		( new IndexNowQueue() )->take( array( $bulbs ) );
		$this->send_now();
		$this->assertSame( array(), $this->stored_posts(), 'The run sent Seeds and emptied the queue.' );

		// Another request saves Bulbs. Then the same background process goes on and saves Tubers, as a batch of runs does.
		$this->stored_elsewhere(
			IndexNowQueue::OPTION,
			array(
				'posts'    => array( $bulbs ),
				'launches' => array(),
			)
		);
		$tubers = $this->published( 'Tubers' );

		$this->assertEqualsCanonicalizing( array( $bulbs, $tubers ), $this->stored_posts() );
		$this->assertCount( 1, $this->fake->requests, 'Only Seeds went out so far.' );
		$this->assertSame( array( get_permalink( $seeds ) ), $this->fake->url_lists()[0] );
	}

	public function test_a_page_another_request_queues_after_this_process_found_the_queue_empty_stays_queued(): void {
		$seeds = $this->published( 'Seeds' );
		$this->turn_on();

		// The hourly upkeep finds nothing waiting.
		do_action( ScheduledEvents::RUN_UPKEEP );
		$this->assertSame( array(), $this->pending() );

		// Another request saves Seeds. Then the same process goes on and saves Bulbs, as WP-Cron runs background work after the upkeep.
		$this->stored_elsewhere(
			IndexNowQueue::OPTION,
			array(
				'posts'    => array( $seeds ),
				'launches' => array(),
			)
		);
		$bulbs = $this->published( 'Bulbs' );

		$this->assertEqualsCanonicalizing( array( $seeds, $bulbs ), $this->stored_posts() );
	}

	public function test_a_page_saved_while_another_process_holds_the_lock_joins_what_that_one_queues(): void {
		$this->turn_on();
		$other     = $this->other_process_with_the_lock();
		$meanwhile = array( 900001 );
		// A market language's launch that stopped in its market pages, and one in its market term archives.
		$launches = array(
			'de-at' => 'market_post:7',
			'de-ch' => 'market_term:9',
		);
		$intrude  = $this->write_before_the_next_change( $meanwhile, null, $launches );

		try {
			$saved = $this->published( 'Saved meanwhile' );

			$this->assertNull( $meanwhile, 'The other process wrote first.' );
			$this->assertSame( array( 900001, $saved ), $this->stored_posts() );
			$this->assertSame( array( 900001, $saved ), ( new IndexNowQueue() )->all()['posts'] );
			$this->assertSame( $launches, ( new IndexNowQueue() )->all()['launches'], 'The launches keep their places.' );
			$this->assertSame( 2, ( new SettingsService() )->get( Actor::system() )['indexnow']['pending']['pages'], 'The options cache follows.' );
			$this->assertCount( 1, $this->pending() );
		} finally {
			remove_filter( 'query', $intrude );
			$other->close();
		}
	}

	public function test_a_change_without_the_lock_keeps_what_another_process_writes_at_the_same_moment(): void {
		global $wpdb;

		// Outside the suite's transaction, as on a site: every statement sees what others stored before it.
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		wp_cache_flush();

		$other     = $this->other_process_with_the_lock();
		$queue     = new IndexNowQueue( new NamedLock( 'indexnow', 0 ) );
		$meanwhile = null;
		$launches  = array();
		$intrude   = $this->write_before_the_next_change( $meanwhile, $other, $launches );

		try {
			// Nothing was queued when this process looked.
			$meanwhile = array( 11 );
			$queue->add_post( 12 );
			$this->assertSame( array( 11, 12 ), $this->stored_posts() );

			// Another page joined.
			$meanwhile = array( 11, 12, 13 );
			$queue->add_post( 14 );
			$this->assertSame( array( 11, 12, 13, 14 ), $this->stored_posts() );

			// The queue would have been empty: the page that joined stays.
			$meanwhile = array( 11, 12, 13, 14, 15 );
			$queue->take( array( 11, 12, 13, 14 ) );
			$this->assertSame( array( 15 ), $this->stored_posts() );

			// Nobody else writes: the last page goes, and the option with it.
			$queue->take( array( 15 ) );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", IndexNowQueue::OPTION ) ) );
			$this->assertFalse( $queue->has_work() );

			// A market language's launch the other process stores meanwhile keeps its place.
			$launches  = array(
				'de-at' => 'market_post:7',
				'de-ch' => 'market_term:9',
			);
			$meanwhile = array( 16 );
			$queue->add_post( 17 );
			$this->assertSame( array( 16, 17 ), $this->stored_posts() );
			$this->assertSame( $launches, $queue->all()['launches'] );
		} finally {
			remove_filter( 'query', $intrude );
			$other->close();
			$wpdb->delete( $wpdb->options, array( 'option_name' => IndexNowQueue::OPTION ) );

			// The transaction the suite rolls back after the test.
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
			wp_cache_flush();
		}
	}

	public function test_the_state_is_read_from_the_database_again_after_this_process_found_none(): void {
		$this->assertSame( '', IndexNowState::get()['key'], 'Nothing is stored yet.' );

		$this->stored_elsewhere( IndexNowState::OPTION, array( 'key' => str_repeat( 'a1', 16 ) ) );

		$this->assertSame( str_repeat( 'a1', 16 ), IndexNowState::get()['key'] );
	}

	public function test_no_answer_is_unclear_and_not_sent_again(): void {
		$this->turn_on();
		$this->fake->will_answer( new WP_Error( 'http_request_failed', 'Operation timed out' ) );
		$this->published( 'Seeds' );

		$this->send_now();

		$last = (array) IndexNowState::get()['last'];
		$this->assertSame( 'unclear', $last['result'] );
		$this->assertNull( $last['status'] );
		$this->assertSame( 'IndexNow did not answer, so SiteChorus cannot tell whether search engines got the addresses. It does not send them again; search engines find the pages on their next visit.', $last['sentence'] );
		$this->assertSame( 'IndexNow did not answer about 1 address. SiteChorus does not send it again.', $this->lines()[0]['message'] );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		// Any other status is unclear too, and later changes go out as usual.
		$this->fake->will_answer( 500 );
		$this->published( 'Bulbs' );
		$this->send_now();
		$this->assertSame( 'unclear', IndexNowState::get()['last']['result'] ?? null );
		$this->assertCount( 1, $this->lines(), 'The same unclear outcome writes no second line.' );
		$this->published( 'Tubers' );
		$this->send_now();
		$this->assertCount( 3, $this->fake->requests );
		$this->assertSame( 'accepted', IndexNowState::get()['last']['result'] ?? null );
	}

	public function test_a_refusal_shows_before_a_success_of_the_same_run(): void {
		$this->add_german();
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->turn_on();
		$this->published( 'Seeds' );
		$german = $this->post_in( 'de', array( 'post_title' => 'Samen' ) );
		wp_update_post(
			array(
				'ID'         => $german,
				'post_title' => 'Saatgut',
			)
		);
		$this->fake->will_answer( 202, 422 );

		$this->send_now();

		$last = (array) IndexNowState::get()['last'];
		$this->assertSame( 'refused', $last['result'] );
		$this->assertSame( 'example.de', $last['host'] );
		$this->assertSame( array( 'search_engines_notified', 'search_engines_refused' ), array_column( $this->lines(), 'action' ) );
	}

	public function test_the_upkeep_schedules_a_send_for_a_queue_without_one(): void {
		$this->turn_on();
		$this->published( 'Seeds' );
		as_unschedule_all_actions( IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		$this->assertSame( array(), $this->pending() );

		do_action( ScheduledEvents::RUN_UPKEEP );
		$this->assertCount( 1, $this->pending() );

		// A second upkeep keeps the one send.
		do_action( ScheduledEvents::RUN_UPKEEP );
		$this->assertCount( 1, $this->pending() );
	}

	public function test_turning_the_setting_off_empties_the_queue_and_drops_the_waiting_send(): void {
		$this->turn_on();
		$this->published( 'Seeds' );
		$this->assertCount( 1, $this->pending() );

		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => false ) ) );

		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		$this->assertSame( array(), $this->pending() );
		$this->published( 'Bulbs' );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
		( new IndexNowRun() )->run();
		$this->assertSame( array(), $this->fake->requests );
	}

	public function test_another_sender_keeps_saved_pages_and_leaves_launches_to_sitechorus(): void {
		$ids = $this->hidden_german();
		$this->turn_on();
		add_filter( IndexNowSenders::FILTER, static fn (): string => 'Rank Math' );

		$this->published( 'Seeds' );
		$this->assertFalse( ( new IndexNowQueue() )->has_work(), 'Saved pages are left to the other plugin.' );

		( new EditionService() )->launch( Actor::system(), 'de' );
		$this->send_now();
		$this->assertCount( 1, $this->fake->requests );
		$this->assertContains( get_permalink( $ids['tomaten'] ), $this->fake->url_lists()[0] );

		$view = IndexNow::view( ( new SettingsStore() )->get(), Actor::system() );
		$this->assertSame( 'Rank Math', $view['other_sender'] );
		$this->assertSame( 'Rank Math already tells search engines about new and changed pages, translations included. SiteChorus leaves that to Rank Math and tells them only when a language goes live.', $view['sentence'] );
	}

	public function test_the_built_in_checks_find_the_indexnow_plugin_and_rank_maths_instant_indexing(): void {
		$plugins = get_option( 'active_plugins', array() );

		try {
			$this->assertNull( IndexNowSenders::active() );

			update_option( 'active_plugins', array( 'indexnow/indexnow-url-submission.php' ) );
			$this->assertSame( 'IndexNow', IndexNowSenders::active() );

			update_option( 'active_plugins', array( 'seo-by-rank-math/rank-math.php' ) );
			update_option( 'rank_math_modules', array( 'link-counter', 'sitemap' ) );
			$this->assertNull( IndexNowSenders::active(), 'Rank Math without its Instant Indexing module sends nothing.' );

			update_option( 'rank_math_modules', array( 'link-counter', 'sitemap', 'instant-indexing' ) );
			$this->assertSame( 'Rank Math', IndexNowSenders::active() );

			// Other code can name a sender, or none.
			add_filter( IndexNowSenders::FILTER, static fn (): ?string => null );
			$this->assertNull( IndexNowSenders::active() );
		} finally {
			update_option( 'active_plugins', $plugins );
			delete_option( 'rank_math_modules' );
		}
	}

	public function test_a_launch_waits_while_the_setting_is_off_or_the_site_discourages_search_engines(): void {
		$this->hidden_german();
		( new EditionService() )->launch( Actor::system(), 'de' );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );

		( new EditionService() )->hide( Actor::system(), 'de' );
		$this->turn_on();
		update_option( 'blog_public', '0' );
		( new EditionService() )->launch( Actor::system(), 'de' );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_recent_activity_leaves_out_routine_batches_but_shows_refusals(): void {
		$this->turn_on();
		$this->fake->will_answer( 202, 403 );
		$this->published( 'Seeds' );
		$this->send_now();
		$this->published( 'Bulbs' );
		$this->send_now();

		$log    = new ActivityLog();
		$recent = $log->page( Actor::system(), 8, 0, array( 'leave_out' => array( 'search_engines_notified' ) ) )['entries'];
		$this->assertNotContains( 'search_engines_notified', array_column( $recent, 'action' ) );
		$this->assertContains( 'search_engines_refused', array_column( $recent, 'action' ) );
		$this->assertContains( 'search_engines_notified', array_column( $log->recent( Actor::system(), 50 ), 'action' ), 'The Activity screen shows every line.' );
		$this->assertSame( 'Search engines', Labels::activity_kind( 'search_engines' ) );
	}

	public function test_page_views_and_admin_screens_never_contact_indexnow(): void {
		$this->turn_on();
		$post_id = $this->published( 'Seeds' );

		$this->request( 'http://example.org/seeds/' );
		$this->assertSame( $post_id, get_queried_object_id() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		\SiteChorus\Admin\SettingsAddresses::render();
		ob_end_clean();

		$this->assertSame( array(), $this->fake->requests );
		$this->assertSame( array(), array_values( array_filter( HttpRecorder::urls(), static fn ( string $url ): bool => str_contains( $url, 'indexnow' ) ) ) );
	}
}
