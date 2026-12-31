<?php
/**
 * ULID value object tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteChorus\Storage\Ulid;

final class UlidTest extends TestCase {

	public function test_reads_the_timestamp_of_the_reference_ulid(): void {
		$ulid = Ulid::from_string( '01ARYZ6S41TSV4RRFFQ69G5FAV' );

		$this->assertSame( 1469918176385, $ulid->timestamp_ms() );
		$this->assertSame( '01ARYZ6S41TSV4RRFFQ69G5FAV', $ulid->to_string() );
		$this->assertSame( '01ARYZ6S41TSV4RRFFQ69G5FAV', (string) $ulid );
	}

	public function test_normalizes_lowercase_and_lookalike_letters(): void {
		$this->assertSame( '01ARYZ6S41TSV4RRFFQ69G5FAV', Ulid::from_string( '01aryz6s41tsv4rrffq69g5fav' )->to_string() );
		$this->assertSame( '0111000000000000000000000A', Ulid::from_string( '0IL1OOOOOOOOOOOOOOOOOOOOOA' )->to_string() );
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_rejects_invalid_values( string $value ): void {
		$this->assertFalse( Ulid::is_valid( $value ) );

		$this->expectException( InvalidArgumentException::class );
		Ulid::from_string( $value );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function invalid_values(): array {
		return array(
			'empty'                  => array( '' ),
			'too short'              => array( '01ARYZ6S41TSV4RRFFQ69G5FA' ),
			'too long'               => array( '01ARYZ6S41TSV4RRFFQ69G5FAVX' ),
			'letter U is not used'   => array( '01ARYZ6S41TSV4RRFFQ69G5FAU' ),
			'timestamp out of range' => array( '81ARYZ6S41TSV4RRFFQ69G5FAV' ),
			'punctuation'            => array( '01ARYZ6S41-SV4RRFFQ69G5FAV' ),
		);
	}

	public function test_round_trips_through_bytes(): void {
		$bytes = "\x01\x56\x3d\xf3\x64\x81" . 'abcdefghij';
		$ulid  = Ulid::from_bytes( $bytes );

		$this->assertSame( 26, strlen( $ulid->to_string() ) );
		$this->assertSame( $bytes, $ulid->to_bytes() );
		$this->assertSame( 1469918176385, $ulid->timestamp_ms() );
		$this->assertTrue( $ulid->equals( Ulid::from_string( $ulid->to_string() ) ) );
	}

	public function test_extreme_values_encode_to_the_range_limits(): void {
		$this->assertSame( '00000000000000000000000000', Ulid::from_bytes( str_repeat( "\0", 16 ) )->to_string() );
		$this->assertSame( '7ZZZZZZZZZZZZZZZZZZZZZZZZZ', Ulid::from_bytes( str_repeat( "\xff", 16 ) )->to_string() );
	}

	public function test_rejects_wrong_byte_length(): void {
		$this->expectException( InvalidArgumentException::class );
		Ulid::from_bytes( 'short' );
	}

	public function test_generates_valid_ulids_close_to_now(): void {
		$before = (int) floor( microtime( true ) * 1000 );
		$ulid   = Ulid::generate();
		$after  = (int) floor( microtime( true ) * 1000 );

		$this->assertTrue( Ulid::is_valid( $ulid->to_string() ) );
		$this->assertGreaterThanOrEqual( $before, $ulid->timestamp_ms() );
		$this->assertLessThanOrEqual( $after, $ulid->timestamp_ms() );
	}
}
