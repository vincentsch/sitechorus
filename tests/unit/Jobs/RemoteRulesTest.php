<?php
/**
 * The rules of runs with a remote job source.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Jobs\PollSchedule;
use SiteChorus\Jobs\RemoteRules;
use SiteChorus\Sources\RemoteEstimate;

/**
 * Which estimate a request goes with, what each part result becomes, the
 * free part of a run and the polling rhythm.
 */
final class RemoteRulesTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_a_request_goes_with_its_estimate_while_it_is_valid_and_unchanged(): void {
		$now  = (int) strtotime( '2026-11-12 10:00:00 UTC' );
		$plan = array(
			'estimate_id' => 'est_1',
			'expires_at'  => '2026-11-12 10:30:00',
			'fingerprint' => 'abc',
		);

		$this->assertTrue( RemoteRules::stored_estimate_usable( $plan, 'abc', $now ) );
		$this->assertFalse( RemoteRules::stored_estimate_usable( $plan, 'other', $now ), 'Other batches than estimated.' );
		$this->assertFalse( RemoteRules::stored_estimate_usable( array( 'expires_at' => '2026-11-12 10:00:30' ) + $plan, 'abc', $now ), 'Expires within the minute.' );
		$this->assertFalse( RemoteRules::stored_estimate_usable( array( 'estimate_id' => '' ) + $plan, 'abc', $now ) );
		$this->assertFalse( RemoteRules::stored_estimate_usable( null, 'abc', $now ), 'A request the estimate did not plan.' );
	}

	public function test_a_fresh_estimate_is_sent_only_when_it_costs_no_more_than_the_share(): void {
		$cheaper = self::estimate( array( 3 ) );
		$dearer  = self::estimate( array( 5 ) );
		$split   = self::estimate( array( 1, 1 ) );

		$this->assertTrue( RemoteRules::fresh_estimate_fits( $cheaper, 4, true ) );
		$this->assertTrue( RemoteRules::fresh_estimate_fits( self::estimate( array( 4 ) ), 4, true ), 'The same price is fine.' );
		$this->assertFalse( RemoteRules::fresh_estimate_fits( $dearer, 4, true ) );
		$this->assertTrue( RemoteRules::fresh_estimate_fits( $dearer, 4, false ), 'A free run has no share to keep.' );
		$this->assertFalse( RemoteRules::fresh_estimate_fits( $split, 4, true ), 'One request stays one request.' );
	}

	public function test_every_result_of_a_part_maps_to_a_run_code(): void {
		$this->assertSame( 'sitechorus_placeholder_mismatch', RemoteRules::part_code( 'placeholder_mismatch' ) );
		$this->assertSame( 'sitechorus_invalid_answer', RemoteRules::part_code( 'empty_output' ) );
		$this->assertSame( 'sitechorus_source_failed', RemoteRules::part_code( 'provider_unavailable' ) );
		$this->assertSame( 'cancelled', RemoteRules::part_code( 'cancelled' ) );
		$this->assertSame( 'sitechorus_source_failed', RemoteRules::part_code( 'cancelled', true ), 'Cancelled after a day without progress.' );
		$this->assertSame( 'sitechorus_invalid_answer', RemoteRules::part_code( 'something_new' ) );

		foreach ( array( 'sitechorus_placeholder_mismatch', 'sitechorus_source_failed', 'sitechorus_part_too_long', 'sitechorus_translation_changed', 'cancelled', 'sitechorus_invalid_answer' ) as $code ) {
			$this->assertNotSame( '', RemoteRules::part_message( $code ) );
		}
	}

	public function test_an_item_is_unavailable_only_when_every_part_came_back_so(): void {
		$part = static fn ( string $status, ?string $code = null ): array => array(
			'status' => $status,
			'code'   => $code,
		);
		$down = $part( 'error', 'provider_unavailable' );

		$this->assertTrue( RemoteRules::all_unavailable( array( $down, $down ) ) );
		$this->assertTrue( RemoteRules::all_unavailable( array( $part( 'skipped' ), $down ) ), 'Parts the provider left alone do not count.' );
		$this->assertFalse( RemoteRules::all_unavailable( array( $down, $part( 'translated' ) ) ) );
		$this->assertFalse( RemoteRules::all_unavailable( array( $down, $part( 'error', 'empty_output' ) ) ) );
		$this->assertFalse( RemoteRules::all_unavailable( array( $down, $part( 'error', 'cancelled' ) ) ), 'Parts stopped after a day are not.' );
		$this->assertFalse( RemoteRules::all_unavailable( array( $part( 'skipped' ) ) ) );
		$this->assertFalse( RemoteRules::all_unavailable( array() ) );
	}

	public function test_the_free_part_takes_the_newest_posts_while_their_words_fit(): void {
		$words = array(
			10 => 1200,
			11 => 900,
			12 => 3000,
			13 => 700,
		);
		$dates = array(
			10 => '2026-01-01 00:00:00',
			11 => '2026-03-01 00:00:00',
			12 => '2026-02-01 00:00:00',
			13 => '2026-03-01 00:00:00',
		);

		// Newest first, the higher ID first on the same date: 13, 11, 12 (the 3,000 words of 12 no longer fit), then it stops.
		$this->assertSame( array( 13, 11 ), RemoteRules::free_subset( $words, $dates, 3000 ) );
		$this->assertSame( array( 13, 11, 12 ), RemoteRules::free_subset( $words, $dates, 4600 ) );
		$this->assertSame( array(), RemoteRules::free_subset( $words, $dates, 500 ) );
	}

	public function test_polls_start_fast_and_slow_down_without_progress(): void {
		// After the submission: 1, 2 and 3 seconds, then every 3 seconds in the first minute.
		$this->assertSame( 1, PollSchedule::delay( 0, 0.0, null, false ) );
		$this->assertSame( 2, PollSchedule::delay( 1, 1.0, null, false ) );
		$this->assertSame( 3, PollSchedule::delay( 2, 3.0, null, false ) );
		$this->assertSame( 3, PollSchedule::delay( 12, 40.0, null, false ) );

		// A minute without a complete batch: 5, 10, 20, 30, then once a minute.
		$this->assertSame( 5, PollSchedule::delay( 20, 61.0, null, false ) );
		$this->assertSame( 10, PollSchedule::delay( 21, 66.0, null, false ) );
		$this->assertSame( 20, PollSchedule::delay( 22, 76.0, null, false ) );
		$this->assertSame( 30, PollSchedule::delay( 23, 96.0, null, false ) );
		$this->assertSame( 60, PollSchedule::delay( 24, 126.0, null, false ) );
		$this->assertSame( 60, PollSchedule::delay( 90, 7200.0, null, false ) );

		// Progress sets it back to 3 seconds, then it slows down again from there.
		$this->assertSame( 3, PollSchedule::delay( 25, 200.0, 0.0, true ) );
		$this->assertSame( 5, PollSchedule::delay( 26, 203.0, 3.0, false ) );
		$this->assertSame( 10, PollSchedule::delay( 27, 208.0, 8.0, false ) );
		$this->assertSame( 20, PollSchedule::delay( 28, 218.0, 18.0, false ) );
		$this->assertSame( 30, PollSchedule::delay( 29, 238.0, 38.0, false ) );
		$this->assertSame( 60, PollSchedule::delay( 30, 268.0, 68.0, false ) );
	}

	/**
	 * An estimate of requests with these credits.
	 *
	 * @param list<int> $credits Credits per request.
	 * @return RemoteEstimate
	 */
	private static function estimate( array $credits ): RemoteEstimate {
		$requests = array();

		foreach ( $credits as $index => $amount ) {
			$requests[] = array(
				'batches'        => array( 'item-' . $index ),
				'source_words'   => 100,
				'billable_words' => 100,
				'free_words'     => 0,
				'credits'        => $amount,
				'estimate_id'    => 'est_' . $index,
				'expires_at'     => '2030-01-01 00:00:00',
				'fingerprint'    => 'f',
			);
		}

		return new RemoteEstimate( $requests, 25, 0, null, 'economy', null );
	}
}
