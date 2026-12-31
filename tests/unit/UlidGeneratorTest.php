<?php
/**
 * Monotonic ULID generator tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use OverflowException;
use PHPUnit\Framework\TestCase;
use SiteChorus\Storage\Ulid;
use SiteChorus\Storage\UlidGenerator;

final class UlidGeneratorTest extends TestCase {

	public function test_increments_the_random_part_within_one_millisecond(): void {
		$generator = new UlidGenerator(
			static fn (): int => 1469918176385,
			static fn ( int $length ): string => str_repeat( "\x10", $length )
		);

		$first  = $generator->generate();
		$second = $generator->generate();

		$this->assertSame( '01ARYZ6S41', substr( $first->to_string(), 0, 10 ) );
		$this->assertSame( substr( $first->to_string(), 0, 10 ), substr( $second->to_string(), 0, 10 ) );
		$this->assertSame( substr( $first->to_bytes(), 0, 15 ), substr( $second->to_bytes(), 0, 15 ) );
		$this->assertSame( ord( $first->to_bytes()[15] ) + 1, ord( $second->to_bytes()[15] ) );
	}

	public function test_draws_fresh_randomness_in_a_new_millisecond(): void {
		$time  = 1000;
		$calls = 0;

		$generator = new UlidGenerator(
			static function () use ( &$time ): int {
				return $time;
			},
			static function ( int $length ) use ( &$calls ): string {
				++$calls;
				return str_repeat( chr( $calls ), $length );
			}
		);

		$first = $generator->generate();
		++$time;
		$second = $generator->generate();

		$this->assertSame( 2, $calls );
		$this->assertSame( 1000, $first->timestamp_ms() );
		$this->assertSame( 1001, $second->timestamp_ms() );
	}

	public function test_stays_ordered_when_the_clock_goes_back(): void {
		$time      = 5000;
		$generator = new UlidGenerator(
			static function () use ( &$time ): int {
				return $time;
			}
		);

		$first = $generator->generate();
		$time  = 4000;
		$later = $generator->generate();

		$this->assertSame( 5000, $later->timestamp_ms() );
		$this->assertGreaterThan( 0, strcmp( $later->to_string(), $first->to_string() ) );
	}

	public function test_carries_the_increment_across_bytes(): void {
		$generator = new UlidGenerator(
			static fn (): int => 1,
			static fn ( int $length ): string => str_repeat( "\0", $length - 2 ) . "\x01\xff"
		);

		$generator->generate();
		$next = $generator->generate();

		$this->assertSame( "\x02\x00", substr( $next->to_bytes(), 14, 2 ) );
	}

	public function test_refuses_to_overflow_the_random_part(): void {
		$generator = new UlidGenerator(
			static fn (): int => 1,
			static fn ( int $length ): string => str_repeat( "\xff", $length )
		);

		$generator->generate();

		$this->expectException( OverflowException::class );
		$generator->generate();
	}

	public function test_refuses_times_outside_the_ulid_range(): void {
		$generator = new UlidGenerator( static fn (): int => 281474976710656 );

		$this->expectException( OverflowException::class );
		$generator->generate();
	}

	public function test_many_ulids_sort_in_creation_order(): void {
		$generator = new UlidGenerator();
		$ulids     = array();

		for ( $i = 0; $i < 2000; $i++ ) {
			$ulids[] = $generator->generate()->to_string();
		}

		$sorted = $ulids;
		sort( $sorted, SORT_STRING );

		$this->assertSame( $sorted, $ulids );
		$this->assertCount( 2000, array_unique( $ulids ) );
		$this->assertTrue( Ulid::is_valid( $ulids[0] ) );
	}

	public function test_shares_one_generator_per_process(): void {
		$this->assertSame( UlidGenerator::shared(), UlidGenerator::shared() );
	}
}
