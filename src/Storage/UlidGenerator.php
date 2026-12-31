<?php
/**
 * Monotonic ULID generator.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use OverflowException;

/**
 * Generates ULIDs that sort in creation order within a process: inside the
 * same millisecond, or if the clock goes back, the random part of the last
 * ULID is incremented instead of drawn fresh.
 */
final class UlidGenerator {

	private const MAX_TIME = 281474976710655;

	/**
	 * Process-wide generator.
	 *
	 * @var self|null
	 */
	private static ?self $shared = null;

	/**
	 * Returns the current time in milliseconds.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Returns the requested number of random bytes.
	 *
	 * @var callable(int): string
	 */
	private $random;

	/**
	 * Timestamp of the last generated ULID.
	 *
	 * @var int
	 */
	private int $last_time = -1;

	/**
	 * Random part of the last generated ULID, 10 bytes.
	 *
	 * @var string
	 */
	private string $last_random = '';

	/**
	 * Create a generator.
	 *
	 * @param (callable(): int)|null       $clock  Current time in milliseconds.
	 * @param (callable(int): string)|null $random Random byte source.
	 */
	public function __construct( ?callable $clock = null, ?callable $random = null ) {
		$this->clock  = $clock ?? static fn (): int => (int) floor( microtime( true ) * 1000 );
		$this->random = $random ?? static fn ( int $length ): string => random_bytes( max( 1, $length ) );
	}

	/**
	 * The process-wide generator.
	 *
	 * @return self
	 */
	public static function shared(): self {
		if ( null === self::$shared ) {
			self::$shared = new self();
		}

		return self::$shared;
	}

	/**
	 * Generate the next ULID.
	 *
	 * @return Ulid
	 * @throws OverflowException When the clock is out of the ULID range or the random part overflows.
	 */
	public function generate(): Ulid {
		$time = ( $this->clock )();

		if ( $time < 0 || $time > self::MAX_TIME ) {
			throw new OverflowException( 'The clock is outside the ULID time range.' );
		}

		if ( $time <= $this->last_time ) {
			$time   = $this->last_time;
			$random = self::increment( $this->last_random );
		} else {
			$random = ( $this->random )( 10 );
		}

		$this->last_time   = $time;
		$this->last_random = $random;

		return Ulid::from_bytes( substr( pack( 'J', $time ), 2 ) . $random );
	}

	/**
	 * Add one to a big-endian byte string.
	 *
	 * @param string $bytes Bytes to increment.
	 * @return string
	 * @throws OverflowException When every byte is already 0xFF.
	 */
	private static function increment( string $bytes ): string {
		for ( $i = strlen( $bytes ) - 1; $i >= 0; $i-- ) {
			$value = ord( $bytes[ $i ] );

			if ( $value < 255 ) {
				$bytes[ $i ] = chr( $value + 1 );
				return $bytes;
			}

			$bytes[ $i ] = "\0";
		}

		throw new OverflowException( 'Too many ULIDs in one millisecond.' );
	}
}
