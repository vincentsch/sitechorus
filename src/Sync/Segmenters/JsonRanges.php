<?php
/**
 * Finds where values sit in a JSON object.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

/**
 * Reads the top level of a JSON object and reports the byte range of each
 * value, so one attribute of a block comment can be replaced without
 * re-encoding the others.
 */
final class JsonRanges {

	/**
	 * Byte ranges of the top-level values of a JSON object, by key.
	 *
	 * @param string $json   Text.
	 * @param int    $start  Where the object starts.
	 * @param int    $end    Where it ends.
	 * @return array<string,array{0:int,1:int}>
	 */
	public static function of( string $json, int $start, int $end ): array {
		$ranges = array();
		$offset = self::skip_space( $json, $start, $end );

		if ( $offset >= $end || '{' !== $json[ $offset ] ) {
			return $ranges;
		}

		++$offset;

		while ( $offset < $end ) {
			$offset = self::skip_space( $json, $offset, $end );

			if ( $offset >= $end || '}' === $json[ $offset ] ) {
				break;
			}

			if ( ',' === $json[ $offset ] ) {
				++$offset;
				continue;
			}

			if ( '"' !== $json[ $offset ] ) {
				break;
			}

			$key_end = self::string_end( $json, $offset, $end );
			$key     = json_decode( substr( $json, $offset, $key_end - $offset ) );
			$offset  = self::skip_space( $json, $key_end, $end );

			if ( $offset >= $end || ':' !== $json[ $offset ] || ! is_string( $key ) ) {
				break;
			}

			$value_start    = self::skip_space( $json, $offset + 1, $end );
			$value_end      = self::value_end( $json, $value_start, $end );
			$ranges[ $key ] = array( $value_start, $value_end );
			$offset         = $value_end;
		}//end while

		return $ranges;
	}

	/**
	 * Where the value starting at an offset ends.
	 *
	 * @param string $json  Text.
	 * @param int    $start Value start.
	 * @param int    $end   Limit.
	 * @return int
	 */
	private static function value_end( string $json, int $start, int $end ): int {
		if ( $start >= $end ) {
			return $end;
		}

		if ( '"' === $json[ $start ] ) {
			return self::string_end( $json, $start, $end );
		}

		$depth  = 0;
		$offset = $start;

		while ( $offset < $end ) {
			$char = $json[ $offset ];

			if ( '"' === $char ) {
				$offset = self::string_end( $json, $offset, $end );
				continue;
			}

			if ( '{' === $char || '[' === $char ) {
				++$depth;
			} elseif ( '}' === $char || ']' === $char ) {
				if ( 0 === $depth ) {
					break;
				}

				--$depth;

				if ( 0 === $depth ) {
					return $offset + 1;
				}
			} elseif ( ',' === $char && 0 === $depth ) {
				break;
			}

			++$offset;
		}//end while

		// A number or a literal ends before the spacing that follows it.
		return $start + strlen( rtrim( substr( $json, $start, $offset - $start ) ) );
	}

	/**
	 * Where the string starting at an offset ends, after its closing quote.
	 *
	 * @param string $json  Text.
	 * @param int    $start Opening quote.
	 * @param int    $end   Limit.
	 * @return int
	 */
	private static function string_end( string $json, int $start, int $end ): int {
		for ( $offset = $start + 1; $offset < $end; $offset++ ) {
			if ( '\\' === $json[ $offset ] ) {
				++$offset;
			} elseif ( '"' === $json[ $offset ] ) {
				return $offset + 1;
			}
		}

		return $end;
	}

	/**
	 * The first offset that is not whitespace.
	 *
	 * @param string $json   Text.
	 * @param int    $offset Start.
	 * @param int    $end    Limit.
	 * @return int
	 */
	private static function skip_space( string $json, int $offset, int $end ): int {
		while ( $offset < $end && str_contains( " \t\r\n", $json[ $offset ] ) ) {
			++$offset;
		}

		return $offset;
	}
}
