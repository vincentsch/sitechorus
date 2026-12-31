<?php
/**
 * How a run's spending is shared by its languages in the activity log.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Jobs\RunActivity;

final class RunCostSharesTest extends TestCase {

	public function test_one_language_gets_the_whole_spending(): void {
		$this->assertSame( array( 'de' => 3 ), RunActivity::shares( 3, array( 'de' => 4310 ) ) );
	}

	public function test_languages_share_by_their_words_and_the_shares_add_up(): void {
		$shares = RunActivity::shares(
			5,
			array(
				'de' => 1000,
				'fr' => 1000,
				'nl' => 1000,
			)
		);

		$this->assertSame( 5, array_sum( $shares ) );
		$this->assertSame( array( 'de', 'fr', 'nl' ), array_keys( $shares ) );
		$this->assertContains( $shares['de'], array( 1, 2 ) );

		$this->assertSame(
			array(
				'de' => 3,
				'fr' => 1,
			),
			RunActivity::shares(
				4,
				array(
					'de' => 300,
					'fr' => 100,
				)
			)
		);
	}

	public function test_nothing_spent_is_zero_everywhere(): void {
		$this->assertSame(
			array(
				'de' => 0,
				'fr' => 0,
			),
			RunActivity::shares(
				0,
				array(
					'de' => 10,
					'fr' => 20,
				)
			)
		);
		$this->assertSame( array(), RunActivity::shares( 7, array() ) );
	}

	public function test_spending_without_words_done_stays_with_the_first_language(): void {
		$this->assertSame(
			array(
				'de' => 2,
				'fr' => 0,
			),
			RunActivity::shares(
				2,
				array(
					'de' => 0,
					'fr' => 0,
				)
			)
		);
	}
}
