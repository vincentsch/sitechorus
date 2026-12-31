<?php
/**
 * The record of the last page that asked for the switcher.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Switcher;

use PHPUnit\Framework\TestCase;
use SiteChorus\Switcher\Placements;

final class SeenSwitcherRecordTest extends TestCase {

	private const THEME = 'harbor-notes';

	private const NOW = 1795450000;

	public function test_a_page_writes_the_record_when_there_is_none_it_names_another_theme_or_it_is_more_than_a_day_old(): void {
		$this->assertTrue( Placements::writes( null, self::THEME, self::NOW ) );
		$this->assertFalse( Placements::writes( $this->record( HOUR_IN_SECONDS ), self::THEME, self::NOW ), 'Later pages of the same day write nothing.' );
		$this->assertFalse( Placements::writes( $this->record( DAY_IN_SECONDS ), self::THEME, self::NOW ) );
		$this->assertTrue( Placements::writes( $this->record( DAY_IN_SECONDS + 1 ), self::THEME, self::NOW ) );
		$this->assertTrue( Placements::writes( $this->record( MINUTE_IN_SECONDS, 'another-theme' ), self::THEME, self::NOW ) );
		$this->assertFalse( Placements::writes( $this->record( -HOUR_IN_SECONDS ), self::THEME, self::NOW ), 'A clock a little behind another writes nothing.' );
		$this->assertTrue( Placements::writes( $this->record( -2 * DAY_IN_SECONDS ), self::THEME, self::NOW ), 'A record from far ahead is written again.' );
	}

	public function test_a_record_counts_for_its_theme_and_thirty_days(): void {
		$this->assertTrue( Placements::counts( $this->record( 0 ), self::THEME, self::NOW ) );
		$this->assertTrue( Placements::counts( $this->record( 30 * DAY_IN_SECONDS ), self::THEME, self::NOW ) );
		$this->assertFalse( Placements::counts( $this->record( 30 * DAY_IN_SECONDS + 1 ), self::THEME, self::NOW ) );
		$this->assertFalse( Placements::counts( $this->record( HOUR_IN_SECONDS, 'another-theme' ), self::THEME, self::NOW ), 'Another theme makes it stale at once.' );
		$this->assertTrue( Placements::counts( $this->record( -HOUR_IN_SECONDS ), self::THEME, self::NOW ) );
		$this->assertFalse( Placements::counts( $this->record( -2 * DAY_IN_SECONDS ), self::THEME, self::NOW ) );
	}

	public function test_only_complete_records_of_a_known_way_are_read(): void {
		$record = array(
			'theme' => self::THEME,
			'how'   => 'template_function',
			'url'   => 'https://example.com/en/',
			'at'    => '2026-11-23T16:20:00Z',
		);

		$this->assertSame( $record + array( 'time' => 1795450800 ), Placements::read( $record ) );

		foreach ( Placements::WAYS as $how ) {
			$this->assertSame( $how, Placements::read( array( 'how' => $how ) + $record )['how'] ?? null );
		}

		$this->assertNull( Placements::read( false ) );
		$this->assertNull( Placements::read( 'template_function' ) );
		$this->assertNull( Placements::read( array() ) );
		$this->assertNull( Placements::read( array( 'how' => 'menu_item' ) + $record ), 'A menu item is stored, never seen.' );
		$this->assertNull( Placements::read( array( 'at' => 'yesterday-ish' ) + $record ) );
		$this->assertNull( Placements::read( array( 'url' => 42 ) + $record ) );
		$this->assertNull( Placements::read( array_diff_key( $record, array( 'theme' => true ) ) ) );
	}

	/**
	 * A record written some time before now.
	 *
	 * @param int    $age   Seconds since it was written.
	 * @param string $theme Its theme.
	 * @return array{theme:string,time:int}
	 */
	private function record( int $age, string $theme = self::THEME ): array {
		return array(
			'theme' => $theme,
			'time'  => self::NOW - $age,
		);
	}
}
