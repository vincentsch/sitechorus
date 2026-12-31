<?php
/**
 * What the IndexNow queue stores, and how its changes hold up while other
 * processes change it too.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Jobs\NamedLock;
use SiteChorus\Seo\IndexNowQueue;
use WP_UnitTestCase;
use wpdb;

final class IndexNowQueueTest extends WP_UnitTestCase {

	/**
	 * Another process: a database connection of its own, which holds the
	 * queue's lock while it is open.
	 *
	 * @var wpdb|null
	 */
	private ?wpdb $other = null;

	public function tear_down(): void {
		$this->let_go();

		parent::tear_down();
	}

	/**
	 * A queue that does not wait for the lock another process holds.
	 */
	private function queue(): IndexNowQueue {
		return new IndexNowQueue( new NamedLock( 'indexnow', 0 ), new NamedLock( 'indexnow', 0 ) );
	}

	/**
	 * Let another process take the queue's lock.
	 */
	private function hold_the_lock(): void {
		global $wpdb;

		$this->other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->other->set_prefix( $wpdb->base_prefix );
		// On a network the site's own tables come with its ID.
		$this->other->set_blog_id( get_current_blog_id() );
		$this->assertSame( '1', (string) $this->other->get_var( $this->other->prepare( 'SELECT GET_LOCK(%s, 0)', ( new NamedLock( 'indexnow' ) )->name( 'queue' ) ) ) );
	}

	/**
	 * The other process lets go of the lock and closes its connection.
	 */
	private function let_go(): void {
		if ( null === $this->other ) {
			return;
		}

		$this->other->query( (string) $this->other->prepare( 'SELECT RELEASE_LOCK(%s)', ( new NamedLock( 'indexnow' ) )->name( 'queue' ) ) );
		$this->other->close();
		$this->other = null;
	}

	/**
	 * Let the other process store a queue of its own right before each of
	 * this one's writes, each time another, so that every write finds
	 * another queue than the one it was made from. It stores through this
	 * test's connection, inside the suite's transaction, as `REPLACE`,
	 * which the filter lets through.
	 *
	 * @param array $state `written`: how often it stored; `times`: how often it stores at most; `queue`: what it stores the n-th time; `lets_go`: whether it lets go of the lock once this process waits for it after a write it spoiled.
	 * @phpstan-param array{written:int,times:int,queue:callable(int):array<string,mixed>,lets_go:bool} $state
	 * @return callable The `query` filter.
	 */
	private function write_before_every_write( array &$state ): callable {
		$filter = function ( string $query ) use ( &$state ): string {
			global $wpdb;

			if ( null !== $this->other && $state['written'] < $state['times'] && str_contains( $query, IndexNowQueue::OPTION ) && 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $query ) ) {
				++$state['written'];
				$wpdb->replace(
					$wpdb->options,
					array(
						'option_name'  => IndexNowQueue::OPTION,
						'option_value' => maybe_serialize( ( $state['queue'] )( $state['written'] ) ),
						'autoload'     => 'off',
					)
				);
			} elseif ( $state['lets_go'] && $state['written'] > 0 && 1 === preg_match( '/^\s*SELECT GET_LOCK/', $query ) ) {
				$this->let_go();
			}

			return $query;
		};

		add_filter( 'query', $filter );

		return $filter;
	}

	/**
	 * What the other process stores the n-th time: one page more each
	 * time, and a launch.
	 *
	 * @param int $written How often it stored, this time included.
	 * @return array{posts:list<int>,launches:array<string,string|null>}
	 */
	private static function growing( int $written ): array {
		return array(
			'posts'    => range( 900001, 900000 + $written ),
			'launches' => array( 'de-at' => 'post:7' ),
		);
	}

	/**
	 * The queue as the database holds it.
	 *
	 * @return mixed
	 */
	private function stored(): mixed {
		global $wpdb;

		return maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", IndexNowQueue::OPTION ) ) );
	}

	public function test_the_market_steps_are_read_back_where_they_start(): void {
		update_option(
			IndexNowQueue::OPTION,
			array(
				'posts'    => array(),
				'launches' => array(
					'de-ch' => 'market_post:0',
					'de-at' => 'market_post:12',
					'fr'    => 'post:0',
					'it'    => 'market_term:0',
				),
			),
			false
		);

		$this->assertSame(
			array(
				'de-ch' => IndexNowQueue::MARKET_STEPS,
				'de-at' => 'market_post:12',
				// No object has the ID 0: these launches start again from their home.
				'fr'    => null,
				'it'    => null,
			),
			( new IndexNowQueue() )->all()['launches']
		);
	}

	public function test_market_steps_wait_behind_a_launch_and_a_launch_takes_their_place(): void {
		$queue = new IndexNowQueue();

		$queue->add_launch( 'de-at' );
		$queue->advance_launch( 'de-at', 'post:7' );
		$queue->add_market_steps( 'de-at' );
		$queue->add_market_steps( 'de-ch' );
		$queue->add_market_steps( 'de-ch' );
		$this->assertSame(
			array(
				'de-at' => 'post:7',
				'de-ch' => IndexNowQueue::MARKET_STEPS,
			),
			$queue->all()['launches'],
			'A waiting launch keeps its place, and the market steps join once.'
		);

		// A language that goes live again sends everything, the market steps last.
		$queue->add_launch( 'de-ch' );
		$this->assertSame(
			array(
				'de-at' => 'post:7',
				'de-ch' => null,
			),
			$queue->all()['launches']
		);
	}

	public function test_a_change_whose_every_try_without_the_lock_loses_waits_for_the_lock_and_keeps_the_page(): void {
		$this->hold_the_lock();
		$state  = array(
			'written' => 0,
			'times'   => PHP_INT_MAX,
			'queue'   => array( self::class, 'growing' ),
			'lets_go' => true,
		);
		$filter = $this->write_before_every_write( $state );

		try {
			$this->queue()->add_post( 12 );
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertGreaterThan( 1, $state['written'], 'Every try found another queue.' );
		$this->assertNull( $this->other, 'The other process let go while this one waited.' );
		$this->assertSame(
			array(
				'posts'    => array_merge( self::growing( $state['written'] )['posts'], array( 12 ) ),
				'launches' => array( 'de-at' => 'post:7' ),
			),
			$this->stored(),
			'The page joined what the other process stored last.'
		);
	}

	public function test_a_change_that_never_gets_through_names_what_was_lost_in_the_error_log(): void {
		$this->hold_the_lock();
		$state  = array(
			'written' => 0,
			'times'   => PHP_INT_MAX,
			'queue'   => array( self::class, 'growing' ),
			'lets_go' => false,
		);
		$filter = $this->write_before_every_write( $state );
		$log    = (string) wp_tempnam( 'indexnow-queue' );
		$old    = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Captures the log lines this test checks, then restores it.

		try {
			$this->queue()->add_post( 12 );
			$this->queue()->add_launch( 'de-ch' );
		} finally {
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log.
			remove_filter( 'query', $filter );
		}

		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );

		$this->assertCount( 2, $lines, 'One line for each change.' );
		$this->assertStringContainsString( 'SiteChorus could not change the IndexNow queue: on every try another process changed it at the same moment or held its lock, so post 12 was not queued.', $lines[0] );
		$this->assertStringContainsString( 'so the launch of the language de-ch was not queued.', $lines[1] );
		$this->assertSame( self::growing( $state['written'] ), $this->stored(), 'What the other process stored last stays.' );
	}

	public function test_a_change_without_the_lock_tells_the_queue_it_read_from_one_that_differs_only_in_case(): void {
		update_option(
			IndexNowQueue::OPTION,
			array(
				'posts'    => array(),
				'launches' => array( 'x-ab' => null ),
			),
			false
		);
		$this->hold_the_lock();
		// By the column's collation, what the other process stores equals what this one read.
		$state  = array(
			'written' => 0,
			'times'   => 1,
			'queue'   => static fn (): array => array(
				'posts'    => array(),
				'launches' => array( 'X-AB' => null ),
			),
			'lets_go' => false,
		);
		$filter = $this->write_before_every_write( $state );

		try {
			$this->queue()->add_post( 12 );
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertSame( 1, $state['written'] );
		$this->assertSame(
			array(
				'posts'    => array( 12 ),
				'launches' => array( 'X-AB' => null ),
			),
			$this->stored()
		);
	}
}
