<?php
/**
 * The rules of automatic updates: when the run of a source and edition is
 * due, how posts are tried again, and which translations a source updates
 * by itself.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\JobErrors;
use SiteChorus\Settings\Settings;
use SiteChorus\Support\ServiceError;

final class AutoUpdateRulesTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
		$GLOBALS['wpdb'] = new \wpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The unit tests' stand-in for the database, which the queue's lock reads.
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_the_run_is_due_five_minutes_after_the_latest_save(): void {
		$now = 1_800_000_000;

		$this->assertSame( $now + 300, AutoUpdateQueue::run_at( array( 41 => $now ), $now, AutoUpdateQueue::DELAY ) );

		// Each later save moves it: saving five times in a row is one run, after the last save.
		$this->assertSame( $now + 240 + 300, AutoUpdateQueue::run_at( array( 41 => $now ), $now + 240, AutoUpdateQueue::DELAY ) );
	}

	public function test_the_run_is_never_later_than_30_minutes_after_the_oldest_queued_original(): void {
		$now = 1_800_000_000;

		$queued = array(
			41 => $now - 28 * 60,
			42 => $now - 60,
		);

		$this->assertSame( $now - 28 * 60 + 1800, AutoUpdateQueue::run_at( $queued, $now, AutoUpdateQueue::DELAY ), 'Constant edits still get their update.' );
		$this->assertSame( $now, AutoUpdateQueue::run_at( array( 41 => $now - 3600 ), $now, AutoUpdateQueue::DELAY ), 'Overdue runs at once, never in the past.' );
		$this->assertSame( $now, AutoUpdateQueue::run_at( array( 41 => $now ), $now, 0 ), 'A delay of zero runs at once (the tests).' );
		$this->assertSame( $now + 300, AutoUpdateQueue::run_at( array(), $now, AutoUpdateQueue::DELAY ) );
	}

	public function test_a_try_leaves_the_post_queued_with_growing_pauses(): void {
		$queue = new AutoUpdateQueue();
		$now   = 1_800_000_000;
		$queue->add( 'unspar', 'de', array( 41 => $now - 300 ) );

		$this->assertSame( array(), $queue->attempt( 'unspar', 'de', true, $now ), 'A new post is not one that is tried again.' );
		$this->assertSame( array( 41 => $now - 300 ), $queue->attempt( 'unspar', 'de', false, $now ) );
		$this->assertSame( array(), $queue->attempt( 'unspar', 'de', false, $now ), 'No other action takes it meanwhile.' );

		$pauses = array();

		for ( $tried = $now, $try = 0; $try < 6; $try++ ) {
			$entry    = $queue->all()['unspar']['de'][41];
			$pauses[] = ( $entry['next'] - $tried ) / 60;
			$this->assertSame( $now, $entry['since'], 'The day counts from the first try.' );
			$this->assertSame( array(), $queue->attempt( 'unspar', 'de', true, $entry['next'] - 1 ), 'Not before its time.' );

			$tried = $entry['next'];
			$this->assertSame( array( 41 ), array_keys( $queue->attempt( 'unspar', 'de', true, $tried ) ) );
		}

		$this->assertSame( array( 5, 15, 30, 60, 60, 60 ), $pauses );
	}

	public function test_a_new_post_neither_moves_nor_joins_the_posts_that_are_tried_again(): void {
		$queue = new AutoUpdateQueue();
		$now   = 1_800_000_000;
		$queue->add( 'unspar', 'de', array( 41 => $now ) );
		$queue->attempt( 'unspar', 'de', false, $now );
		$waiting = $queue->all()['unspar']['de'][41];

		$this->assertSame( array( 42 => $now + 60 ), $queue->add( 'unspar', 'de', array( 42 => $now + 60 ) ), 'Only the new post counts for when the run is due.' );
		$this->assertSame( array(), array_diff_key( $queue->add( 'unspar', 'de', array( 41 => $now + 90 ) ), array( 42 => true ) ), 'Queued again, the first post keeps waiting.' );
		$this->assertSame( $waiting, $queue->all()['unspar']['de'][41] );
		$this->assertSame( array( 42 ), array_keys( $queue->attempt( 'unspar', 'de', false, $now + 120 ) ) );
	}

	public function test_a_try_that_does_not_count_is_put_back_and_a_source_can_ask_for_more_time(): void {
		$queue = new AutoUpdateQueue();
		$now   = 1_800_000_000;
		$queue->add( 'unspar', 'de', array( 41 => $now ) );
		$queue->put_back( 'unspar', 'de', $queue->attempt( 'unspar', 'de', false, $now ), $now + 60 );
		$this->assertFalse( AutoUpdateQueue::waits( $queue->all()['unspar']['de'][41] ) );
		$this->assertSame( array(), $queue->attempt( 'unspar', 'de', true, $now + 60 ), 'A new post is new again.' );
		$this->assertSame( array( 41 ), array_keys( $queue->attempt( 'unspar', 'de', false, $now + 60 ) ) );
		$queue->postpone( 'unspar', 'de', array( 41, 99 ), $now + 7200 );
		$this->assertSame( array( 41 ), array_keys( $queue->all()['unspar']['de'] ), 'Nothing is queued that was not.' );
		$this->assertSame( $now + 7200, $queue->all()['unspar']['de'][41]['next'] );
		$queue->postpone( 'unspar', 'de', array( 41 ), $now + 60 );
		$this->assertSame( $now + 7200, $queue->all()['unspar']['de'][41]['next'], 'Never earlier.' );

		$queue->put_back( 'unspar', 'de', $queue->attempt( 'unspar', 'de', true, $now + 7200 ), $now + 7260 );
		$this->assertSame(
			array(
				'next'   => $now + 7260,
				'queued' => $now,
				'since'  => $now,
				'tries'  => 1,
			),
			self::sorted( $queue->all()['unspar']['de'][41] ),
			'A try that does not count adds none.'
		);

		$queue->remove( 'unspar', 'de', array( 41 ) );
		$this->assertFalse( get_option( AutoUpdateQueue::OPTION ), 'An empty queue leaves no option.' );
		$this->assertFalse( get_option( $queue->tries_option() ) );
	}

	public function test_a_post_that_is_put_back_again_and_again_has_its_last_try_after_a_day(): void {
		$queue = new AutoUpdateQueue();
		$now   = 1_800_000_000;
		$queue->add( 'unspar', 'de', array( 41 => $now ) );

		for ( $minute = 0; $minute < 1440; $minute += 60 ) {
			$taken = $queue->attempt( 'unspar', 'de', false, $now + 60 * $minute );
			$this->assertSame( array(), AutoUpdateQueue::last_tries( $taken, $now + 60 * $minute ) );
			$queue->put_back( 'unspar', 'de', $taken, $now + 60 * $minute + 60 );
		}

		$taken = $queue->attempt( 'unspar', 'de', false, $now + 86400 );
		$this->assertSame( array( 41 ), AutoUpdateQueue::last_tries( $taken, $now + 86400 ) );

		$queue->remove( 'unspar', 'de', array( 41 ) );
		$queue->put_back( 'unspar', 'de', $taken, $now + 86460 );
		$this->assertSame( array(), $queue->all(), 'What left the queue for its last try does not come back.' );
	}

	public function test_an_earlier_release_finds_every_post_and_what_it_did_is_not_mistaken_for_tries(): void {
		$queue = new AutoUpdateQueue();
		$now   = 1_800_000_000;
		$queue->add(
			'unspar',
			'de',
			array(
				41 => $now,
				42 => $now + 1,
			)
		);
		$queue->attempt( 'unspar', 'de', false, $now + 300 );

		// What acd940a and earlier read: whole times by post, nothing else.
		$stored = array(
			'unspar' => array(
				'de' => array(
					41 => $now,
					42 => $now + 1,
				),
			),
		);
		$this->assertSame( $stored, get_option( AutoUpdateQueue::OPTION ), 'The tries are kept apart.' );
		$this->assertTrue( AutoUpdateQueue::waits( $queue->all()['unspar']['de'][41] ) );

		// It starts the run of the first post, which changes again two days later, and leaves the second one.
		$stored['unspar']['de'][41] = $now + 2 * 86400;
		update_option( AutoUpdateQueue::OPTION, $stored );

		$pair = $queue->all()['unspar']['de'];
		$this->assertSame( $now + 2 * 86400, $pair[41], 'Queued anew, it has no tries.' );
		$this->assertTrue( AutoUpdateQueue::waits( $pair[42] ), 'Still queued since then, it goes on where it was.' );
		$this->assertSame( array( 41 ), array_keys( $queue->attempt( 'unspar', 'de', false, $now + 2 * 86400 ) ) );
	}

	/**
	 * An array by its keys.
	 *
	 * @param array<string,int> $entry Entry.
	 * @return array<string,int>
	 */
	private static function sorted( array $entry ): array {
		ksort( $entry );

		return $entry;
	}

	public function test_the_first_try_after_a_day_is_the_last(): void {
		$now    = 1_800_000_000;
		$tried  = static fn ( int $since ): array => array(
			'queued' => $since,
			'since'  => $since,
			'tries'  => 9,
			'next'   => $now,
		);
		$queued = array(
			41 => $tried( $now - 86400 ),
			42 => $tried( $now - 86399 ),
			43 => $now - 2 * 86400,
		);

		$this->assertSame( array( 41 ), AutoUpdateQueue::last_tries( $queued, $now ) );
	}

	public function test_posts_that_are_tried_again_go_in_two_halves_divided_differently_each_time(): void {
		$this->assertSame( array(), AutoUpdateQueue::parts( array() ) );

		$new = array(
			41 => 100,
			42 => 200,
		);
		$this->assertSame( array( $new ), AutoUpdateQueue::parts( $new ), 'New posts make one run.' );

		$divisions = array();

		for ( $tries = 1; $tries <= 24; $tries++ ) {
			$parts = AutoUpdateQueue::parts(
				array_fill_keys(
					array( 41, 42, 43, 44, 45 ),
					array(
						'queued' => 100,
						'since'  => 100,
						'tries'  => $tries,
						'next'   => 400,
					)
				)
			);
			$this->assertSame( array( 3, 2 ), array_map( 'count', $parts ) );
			$ids = array_merge( array_keys( $parts[0] ), array_keys( $parts[1] ) );
			sort( $ids );
			$this->assertSame( array( 41, 42, 43, 44, 45 ), $ids, 'Each post once.' );

			foreach ( $parts as $part ) {
				// Two posts the source cannot take do not stay together with any other one for a day.
				foreach ( array( 43, 44, 45 ) as $other ) {
					if ( isset( $part[ $other ] ) && ! isset( $part[41] ) && ! isset( $part[42] ) ) {
						$divisions[ $other ] = true;
					}
				}
			}
		}

		$this->assertCount( 3, $divisions, 'Each of the others goes without the two at least once.' );
	}

	public function test_the_queue_of_an_earlier_release_is_taken_over_and_malformed_entries_are_left_out(): void {
		update_option(
			AutoUpdateQueue::OPTION,
			array(
				'unspar' => array(
					'de' => array(
						41     => 1_800_000_000,
						42     => 'yesterday',
						43     => array( 'queued' => 1_800_000_000 ),
						'post' => 1_800_000_000,
					),
				),
			)
		);

		$queue = new AutoUpdateQueue();
		$this->assertSame( array( 'unspar' => array( 'de' => array( 41 => 1_800_000_000 ) ) ), $queue->all() );
		$this->assertSame( array( 41 => 1_800_000_000 ), $queue->attempt( 'unspar', 'de', false, 1_800_000_300 ) );
	}

	public function test_only_refusals_that_pass_by_themselves_are_tried_again(): void {
		$refused = static fn ( string $code, array $details = array() ): ServiceError => ServiceError::refused( $code, 'UnSpar did not answer.', $details );

		foreach ( array(
			'the source did not answer'     => $refused( 'sitechorus_unspar_unreachable', array( 'reason' => 'no_answer' ) ),
			'the source had an error (5xx)' => $refused(
				'sitechorus_source_failed',
				array(
					'reason' => 'no_answer',
					'status' => 503,
				)
			),
			'the source asked to slow down' => $refused( 'sitechorus_rate_limited', array( 'retry_after' => 60 ) ),
			'another start holds the lock'  => $refused( 'sitechorus_run_busy' ),
		) as $case => $error ) {
			$this->assertTrue( JobErrors::passes_by_itself( $error ), $case );
		}

		// The sentence says the same in every case: only the code and the reason count.
		foreach ( array(
			'not connected'         => $refused( 'sitechorus_source_unavailable', array( 'reason' => 'not_connected' ) ),
			'refused'               => $refused( 'sitechorus_source_failed', array( 'reason' => 'refused' ) ),
			'plan used up'          => $refused( 'sitechorus_source_failed', array( 'reason' => 'quota_exceeded' ) ),
			'credits missing'       => $refused( 'sitechorus_insufficient_credits', array( 'credits_missing' => 3 ) ),
			'cap reached'           => $refused( 'sitechorus_spending_cap_reached' ),
			'not allowed'           => $refused( 'sitechorus_forbidden' ),
			'language not offered'  => $refused( 'sitechorus_unsupported_language' ),
			'a failure without why' => $refused( 'sitechorus_source_failed' ),
		) as $case => $error ) {
			$this->assertFalse( JobErrors::passes_by_itself( $error ), $case );
		}
	}

	public function test_a_translation_is_updated_by_the_source_in_its_origin_when_that_source_has_automatic_updates_on(): void {
		$on      = Settings::from_array(
			array(
				'sources' => array(
					'unspar' => array(
						'auto_update' => array(
							'on'    => true,
							'by'    => 3,
							'since' => '2026-11-12T10:00:00Z',
						),
					),
				),
			)
		);
		$publish = Edition::from_array(
			array(
				'id'          => 'es',
				'update_rule' => 'publish',
			)
		);
		$draft   = Edition::from_array(
			array(
				'id'          => 'es',
				'update_rule' => 'draft',
			)
		);
		$flag    = Edition::from_array(
			array(
				'id'          => 'es',
				'update_rule' => 'flag_only',
			)
		);

		$this->assertSame( 'unspar', AutoUpdates::updating_source( 'machine:unspar', $publish, $on ) );
		$this->assertSame( 'unspar', AutoUpdates::updating_source( 'machine:unspar', $draft, $on ), 'A draft rule updates too, as a pending update.' );
		$this->assertNull( AutoUpdates::updating_source( 'machine:unspar', $flag, $on ), 'Only mark as outdated never runs.' );
		$this->assertNull( AutoUpdates::updating_source( 'machine:wordpress-ai', $publish, $on ), 'Another source, with automatic updates off.' );
		$this->assertNull( AutoUpdates::updating_source( 'human', $publish, $on ), 'A person\'s translation.' );
		$this->assertNull( AutoUpdates::updating_source( 'agent', $publish, $on ), 'An agent\'s translation.' );
		$this->assertNull( AutoUpdates::updating_source( 'imported', $publish, $on ) );
		$this->assertNull( AutoUpdates::updating_source( 'machine:', $publish, $on ) );
		$this->assertNull( AutoUpdates::updating_source( 'machine:unspar', null, $on ), 'A language that no longer exists.' );
		$this->assertNull( AutoUpdates::updating_source( 'machine:unspar', $publish, Settings::defaults() ), 'Off by default.' );
	}

	public function test_the_stored_setting_keeps_only_a_complete_opt_in(): void {
		$settings = Settings::from_array(
			array(
				'sources' => array(
					'unspar'       => array(
						'monthly_cap' => 50,
						'auto_update' => array(
							'on'    => true,
							'by'    => 3,
							'since' => '2026-11-12T10:00:00Z',
							'extra' => 'dropped',
						),
					),
					'wordpress-ai' => array(
						'auto_update' => array(
							'on' => true,
							'by' => 0,
						),
					),
				),
			)
		);

		$this->assertSame(
			array(
				'on'    => true,
				'by'    => 3,
				'since' => '2026-11-12T10:00:00Z',
			),
			$settings->auto_update( 'unspar' )
		);
		$this->assertSame( 50, $settings->monthly_cap( 'unspar' ) );
		$this->assertNull( $settings->auto_update( 'wordpress-ai' ), 'No person, no automatic updates.' );
		$this->assertSame( array( 'unspar' ), $settings->auto_update_sources() );
		$this->assertNull( $settings->with_auto_update( 'unspar', null )->auto_update( 'unspar' ) );
		$this->assertSame( 50, $settings->with_auto_update( 'unspar', null )->monthly_cap( 'unspar' ), 'The cap stays.' );
	}
}
