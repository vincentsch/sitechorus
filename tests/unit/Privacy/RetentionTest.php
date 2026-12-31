<?php
/**
 * How far back each "Keep … for" choice keeps records.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Privacy;

use PHPUnit\Framework\TestCase;
use SiteChorus\Privacy\Retention;
use SiteChorus\Settings\Settings;

final class RetentionTest extends TestCase {

	private const NOW = 1794657600; // 2026-11-14T12:00:00Z.

	public function test_each_choice_counts_back_from_now_in_utc(): void {
		$this->assertSame( '2026-08-16 12:00:00', Retention::cutoff( '90_days', self::NOW ) );
		$this->assertSame( '2026-08-14 12:00:00', Retention::cutoff( '3_months', self::NOW ) );
		$this->assertSame( '2025-11-14 12:00:00', Retention::cutoff( '1_year', self::NOW ) );
		$this->assertSame( '2024-11-14 12:00:00', Retention::cutoff( '2_years', self::NOW ) );
	}

	public function test_forever_and_unknown_choices_delete_nothing(): void {
		$this->assertNull( Retention::cutoff( 'forever', self::NOW ) );
		$this->assertNull( Retention::cutoff( '5_years', self::NOW ) );
	}

	public function test_every_choice_of_both_settings_has_a_period_or_is_forever(): void {
		foreach ( array_merge( Settings::KEEP_ACTIVITY, Settings::KEEP_OLD_CHANGE_RECORDS ) as $choice ) {
			$cutoff = Retention::cutoff( $choice, self::NOW );

			$this->assertTrue( 'forever' === $choice ? null === $cutoff : is_string( $cutoff ), $choice );
		}
	}
}
