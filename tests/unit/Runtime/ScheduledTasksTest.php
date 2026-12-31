<?php
/**
 * Whether WordPress's scheduled tasks run: WP-Cron on or off, and how long
 * the oldest WP-Cron event is overdue.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use SiteChorus\Runtime\ScheduledTasks;

final class ScheduledTasksTest extends TestCase {

	private const NOW = 1794657600; // 2026-11-14T12:00:00Z.

	public function test_with_wp_cron_on_an_event_two_hours_overdue_is_not_stalled(): void {
		$state = ( new ScheduledTasks( true, array( self::NOW - 2 * 3600, self::NOW + 600 ), self::NOW ) )->state();

		$this->assertTrue( $state['wp_cron'] );
		$this->assertFalse( $state['stalled'] );
		$this->assertNull( $state['overdue_since'] );
		$this->assertSame( 'WordPress runs scheduled tasks when the site gets visits.', $state['sentence'] );
	}

	public function test_with_wp_cron_off_an_event_fifty_minutes_overdue_is_not_stalled(): void {
		$state = ( new ScheduledTasks( false, array( self::NOW + 3600, self::NOW - 50 * 60 ), self::NOW ) )->state();

		$this->assertFalse( $state['wp_cron'] );
		$this->assertFalse( $state['stalled'] );
		$this->assertNull( $state['overdue_since'] );
		$this->assertSame( 'WordPress\'s scheduled tasks are off, and something else runs them on time, such as a server cron job.', $state['sentence'] );
	}

	public function test_with_wp_cron_off_an_event_two_hours_overdue_is_stalled_since_its_due_time(): void {
		$tasks = new ScheduledTasks( false, array( self::NOW - 600, self::NOW - 2 * 3600, self::NOW + 3600 ), self::NOW );
		$state = $tasks->state();

		$this->assertFalse( $state['wp_cron'] );
		$this->assertTrue( $state['stalled'] );
		$this->assertTrue( $tasks->stalled() );
		$this->assertSame( '2026-11-14T10:00:00Z', $state['overdue_since'] );
		$this->assertSame( ScheduledTasks::stalled_sentence(), $state['sentence'] );
		$this->assertSame( 'WordPress\'s scheduled tasks are off on this site, and background work is overdue. Automatic updates and translations, large runs and cleanups can wait until you turn scheduled tasks on or add a server cron job.', $state['sentence'] );
	}

	public function test_with_wp_cron_off_and_no_events_nothing_is_overdue(): void {
		$state = ( new ScheduledTasks( false, array(), self::NOW ) )->state();

		$this->assertFalse( $state['wp_cron'] );
		$this->assertFalse( $state['stalled'] );
		$this->assertNull( $state['overdue_since'] );
	}

	public function test_exactly_an_hour_overdue_is_not_stalled_yet(): void {
		$this->assertFalse( ( new ScheduledTasks( false, array( self::NOW - 3600 ), self::NOW ) )->stalled() );
		$this->assertTrue( ( new ScheduledTasks( false, array( self::NOW - 3601 ), self::NOW ) )->stalled() );
	}
}
