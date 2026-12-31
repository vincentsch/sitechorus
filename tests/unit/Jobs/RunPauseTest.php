<?php
/**
 * The pause of a run whose source cannot translate right now.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Jobs\RunPause;

/**
 * How long a paused run waits before each try, when it gives up, and which
 * request was a try.
 */
final class RunPauseTest extends TestCase {

	private const NOON = '2026-12-16 12:00:00';

	/**
	 * A time of the test day as a Unix time.
	 *
	 * @param string $time Time (UTC).
	 * @return int
	 */
	private static function unix( string $time ): int {
		return (int) strtotime( $time . ' UTC' );
	}

	public function test_the_waits_grow_from_five_minutes_to_an_hour(): void {
		$now   = self::unix( self::NOON );
		$pause = RunPause::start( 'unspar', $now );
		$waits = array();

		for ( $try = 1; $try <= 6; $try++ ) {
			$this->assertNotNull( $pause );
			$this->assertSame( self::NOON, $pause->since, 'A pause that goes on keeps its start.' );
			$this->assertSame( $try, $pause->tries );

			$waits[] = $pause->seconds_left( $now ) / 60;
			$now    += $pause->seconds_left( $now );
			$pause   = $pause->again( $now );
		}

		$this->assertSame( array( 5, 15, 30, 60, 60, 60 ), $waits );
	}

	public function test_a_source_that_asks_for_more_time_gets_it(): void {
		$now = self::unix( self::NOON );

		$this->assertSame( 600, RunPause::start( 'deepl', $now, 600 )->seconds_left( $now ) );
		$this->assertSame( 300, RunPause::start( 'deepl', $now, 10 )->seconds_left( $now ), 'A shorter time never shortens the wait.' );
		$this->assertSame( 2400, RunPause::start( 'deepl', $now )->again( $now, 2400 )?->seconds_left( $now ) );
		$this->assertSame( DAY_IN_SECONDS, RunPause::start( 'deepl', $now, 30 * DAY_IN_SECONDS )->seconds_left( $now ), 'A day at most.' );
	}

	public function test_a_run_paused_for_a_day_gives_up(): void {
		$now   = self::unix( self::NOON );
		$pause = RunPause::start( 'unspar', $now );

		$this->assertNotNull( $pause->again( $now + DAY_IN_SECONDS - 1 ) );
		$this->assertNull( $pause->again( $now + DAY_IN_SECONDS ) );
	}

	public function test_the_time_of_the_next_try_comes_once(): void {
		$now   = self::unix( self::NOON );
		$pause = RunPause::start( 'unspar', $now );

		$this->assertSame( 1, $pause->seconds_left( $now + 299 ) );
		$this->assertSame( 0, $pause->seconds_left( $now + 300 ) );
		$this->assertSame( 0, $pause->seconds_left( $now + 900 ) );
	}

	public function test_only_a_request_sent_after_the_run_paused_is_a_try(): void {
		$now   = self::unix( self::NOON );
		$pause = RunPause::start( 'unspar', $now );

		$this->assertFalse( $pause->began_before( '2026-12-16 11:59:30' ), 'The request that made the run pause.' );
		$this->assertTrue( $pause->began_before( '2026-12-16 12:05:00' ) );
		$this->assertTrue( $pause->waits_for( '2026-12-16 12:05:00' ) );

		$longer = $pause->again( self::unix( '2026-12-16 12:05:20' ) );

		$this->assertNotNull( $longer );
		$this->assertFalse( $longer->waits_for( '2026-12-16 12:05:00' ), 'A try makes the pause longer once.' );
		$this->assertTrue( $longer->began_before( '2026-12-16 12:05:00' ), 'What it still brings back can end the pause.' );
	}

	public function test_a_pause_is_stored_and_read_back(): void {
		$pause = RunPause::start( 'unspar', self::unix( self::NOON ) )->again( self::unix( '2026-12-16 12:05:00' ) );

		$this->assertNotNull( $pause );
		$this->assertSame(
			array(
				'since'       => self::NOON,
				'next_try_at' => '2026-12-16 12:20:00',
				'reason'      => 'source_unavailable',
				'source'      => 'unspar',
				'tries'       => 2,
			),
			$pause->to_array()
		);
		$this->assertEquals( $pause, RunPause::from_stored( $pause->to_array() ) );
		$this->assertNull( RunPause::from_stored( null ) );
		$this->assertNull( RunPause::from_stored( array( 'since' => self::NOON ) ) );
	}
}
