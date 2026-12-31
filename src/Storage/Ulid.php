<?php
/**
 * ULID value object.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use InvalidArgumentException;

/**
 * A ULID: 48-bit millisecond timestamp and 80 random bits, written as 26
 * Crockford base32 characters. Used as the public ID of stored records.
 */
final class Ulid {

	public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/**
	 * Canonical uppercase form.
	 *
	 * @var string
	 */
	private string $value;

	/**
	 * Create a ULID from its canonical form.
	 *
	 * @param string $value Canonical ULID.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Parse a ULID string. Accepts lowercase and Crockford's lookalike letters.
	 *
	 * @param string $value ULID text.
	 * @return self
	 * @throws InvalidArgumentException When the text is not a valid ULID.
	 */
	public static function from_string( string $value ): self {
		$normalized = strtr(
			strtoupper( $value ),
			array(
				'I' => '1',
				'L' => '1',
				'O' => '0',
			)
		);

		if ( 1 !== preg_match( '/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $normalized ) ) {
			throw new InvalidArgumentException( 'Not a valid ULID.' );
		}

		return new self( $normalized );
	}

	/**
	 * Whether a string is a valid ULID.
	 *
	 * @param string $value Text to check.
	 * @return bool
	 */
	public static function is_valid( string $value ): bool {
		try {
			self::from_string( $value );
		} catch ( InvalidArgumentException $error ) {
			return false;
		}

		return true;
	}

	/**
	 * Build a ULID from its 16 raw bytes.
	 *
	 * @param string $bytes 16 bytes: 6 timestamp bytes, then 10 random bytes.
	 * @return self
	 * @throws InvalidArgumentException When the input is not 16 bytes long.
	 */
	public static function from_bytes( string $bytes ): self {
		if ( 16 !== strlen( $bytes ) ) {
			throw new InvalidArgumentException( 'A ULID has exactly 16 bytes.' );
		}

		// 128 bits padded to 130 so they split into 26 groups of 5 bits.
		$bits = '00';
		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}

		$text = '';
		foreach ( str_split( $bits, 5 ) as $group ) {
			$text .= self::ALPHABET[ (int) bindec( $group ) ];
		}

		return new self( $text );
	}

	/**
	 * Generate a new ULID with the process-wide monotonic generator.
	 *
	 * @return self
	 */
	public static function generate(): self {
		return UlidGenerator::shared()->generate();
	}

	/**
	 * The 16 raw bytes.
	 *
	 * @return string
	 */
	public function to_bytes(): string {
		$bits = '';
		foreach ( str_split( $this->value ) as $char ) {
			$bits .= str_pad( decbin( (int) strpos( self::ALPHABET, $char ) ), 5, '0', STR_PAD_LEFT );
		}

		$bytes = '';
		foreach ( str_split( substr( $bits, 2 ), 8 ) as $byte ) {
			$bytes .= chr( (int) bindec( $byte ) );
		}

		return $bytes;
	}

	/**
	 * Creation time in milliseconds since the Unix epoch.
	 *
	 * @return int
	 */
	public function timestamp_ms(): int {
		$time = 0;
		foreach ( str_split( substr( $this->value, 0, 10 ) ) as $char ) {
			$time = ( $time << 5 ) | (int) strpos( self::ALPHABET, $char );
		}

		return $time;
	}

	/**
	 * Whether two ULIDs are the same.
	 *
	 * @param Ulid $other Other ULID.
	 * @return bool
	 */
	public function equals( Ulid $other ): bool {
		return $this->value === $other->value;
	}

	/**
	 * Canonical 26-character form.
	 *
	 * @return string
	 */
	public function to_string(): string {
		return $this->value;
	}

	/**
	 * Canonical 26-character form.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
