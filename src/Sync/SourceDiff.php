<?php
/**
 * A text diff of a source since its translation was made.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * A unified diff, for terminals, between the source as the translation
 * answers it (the accepted version of every delivered part, in the
 * baseline's order) and the source now. Each part is one line, or several
 * when its text has line breaks; placeholders stay as they are.
 */
final class SourceDiff {

	/**
	 * Unchanged lines shown around each change.
	 */
	private const CONTEXT = 1;

	/**
	 * Largest comparison done line by line; longer texts are compared after
	 * trimming their equal ends only.
	 */
	private const MAX_CELLS = 4000000;

	/**
	 * The diff of a translation's source, `""` when nothing changed, or null
	 * when there is no baseline to compare with.
	 *
	 * @param SyncState $state State of the translation.
	 * @param string    $label Name of the source in the header, such as "post 41".
	 * @return string|null
	 */
	public static function of( SyncState $state, string $label ): ?string {
		if ( null === $state->baseline ) {
			return null;
		}

		$before = array();
		foreach ( $state->baseline->entries as $entry ) {
			if ( null !== $entry->accepted_text ) {
				$before = array_merge( $before, self::lines( $entry->accepted_text ) );
			}
		}

		$after = array();
		foreach ( $state->source->segments() as $segment ) {
			$after = array_merge( $after, self::lines( $segment->text ) );
		}

		return self::unified( $before, $after, $label . ' (as translated)', $label . ' (now)' );
	}

	/**
	 * A unified diff of two lists of lines, `""` when they are equal.
	 *
	 * @param string[] $before Old lines.
	 * @param string[] $after  New lines.
	 * @param string   $from   Name of the old text.
	 * @param string   $to     Name of the new text.
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<string> $after
	 * @return string
	 */
	public static function unified( array $before, array $after, string $from, string $to ): string {
		if ( $before === $after ) {
			return '';
		}

		$ops    = self::operations( $before, $after );
		$hunks  = self::hunks( $ops );
		$output = array( '--- ' . $from, '+++ ' . $to );

		foreach ( $hunks as $hunk ) {
			$old_start = null;
			$new_start = null;
			$old_count = 0;
			$new_count = 0;
			$body      = array();

			foreach ( array_slice( $ops, $hunk[0], $hunk[1] - $hunk[0] + 1 ) as $op ) {
				if ( '+' !== $op[0] ) {
					$old_start ??= $op[2];
					++$old_count;
				}

				if ( '-' !== $op[0] ) {
					$new_start ??= $op[3];
					++$new_count;
				}

				$body[] = $op[0] . $op[1];
			}

			$first    = $ops[ $hunk[0] ];
			$output[] = sprintf(
				'@@ -%s +%s @@',
				self::range( $old_start ?? $first[2], $old_count ),
				self::range( $new_start ?? $first[3], $new_count )
			);
			$output   = array_merge( $output, $body );
		}//end foreach

		return implode( "\n", $output ) . "\n";
	}

	/**
	 * A word diff of one part's text, for people: runs of unchanged text
	 * (` `), removed text (`-`) and added text (`+`). Placeholders such as
	 * `<1>` are single words. Within a change, what was removed comes
	 * before what was added, and spaces between two changed words belong
	 * to the change, so a rewritten phrase reads as one removal and one
	 * addition.
	 *
	 * @param string $before Old text.
	 * @param string $after  New text.
	 * @return list<array{0:string,1:string}>
	 */
	public static function words( string $before, string $after ): array {
		if ( $before === $after ) {
			return '' === $after ? array() : array( array( ' ', $after ) );
		}

		$old   = self::tokens( $before );
		$new   = self::tokens( $after );
		$start = 0;
		$n     = count( $old );
		$m     = count( $new );

		while ( $start < $n && $start < $m && $old[ $start ] === $new[ $start ] ) {
			++$start;
		}

		$end = 0;
		while ( $end < $n - $start && $end < $m - $start && $old[ $n - 1 - $end ] === $new[ $m - 1 - $end ] ) {
			++$end;
		}

		$ops = array_merge(
			array_map( static fn ( string $token ): array => array( ' ', $token ), array_slice( $old, 0, $start ) ),
			self::middle( array_slice( $old, $start, $n - $start - $end ), array_slice( $new, $start, $m - $start - $end ) ),
			array_map( static fn ( string $token ): array => array( ' ', $token ), array_slice( $old, $n - $end ) )
		);

		// Spaces between two changes join them.
		foreach ( $ops as $index => $op ) {
			if ( ' ' === $op[0] && '' === trim( $op[1] ) && isset( $ops[ $index - 1 ], $ops[ $index + 1 ] ) && ' ' !== $ops[ $index - 1 ][0] && ' ' !== $ops[ $index + 1 ][0] ) {
				$ops[ $index ] = array( '=', $op[1] );
			}
		}

		$runs    = array();
		$removed = '';
		$added   = '';

		foreach ( $ops as $op ) {
			if ( ' ' === $op[0] ) {
				$runs    = self::close_change( $runs, $removed, $added );
				$removed = '';
				$added   = '';
				$last    = array_key_last( $runs );

				if ( null !== $last && ' ' === $runs[ $last ][0] ) {
					$runs[ $last ][1] .= $op[1];
				} else {
					$runs[] = $op;
				}

				continue;
			}

			$removed .= '+' === $op[0] ? '' : $op[1];
			$added   .= '-' === $op[0] ? '' : $op[1];
		}

		return self::close_change( $runs, $removed, $added );
	}

	/**
	 * Add a change to word diff runs: its removed text, then its added text.
	 *
	 * @param list<array{0:string,1:string}> $runs    Runs so far.
	 * @param string                         $removed Removed text.
	 * @param string                         $added   Added text.
	 * @return list<array{0:string,1:string}>
	 */
	private static function close_change( array $runs, string $removed, string $added ): array {
		if ( '' !== $removed ) {
			$runs[] = array( '-', $removed );
		}

		if ( '' !== $added ) {
			$runs[] = array( '+', $added );
		}

		return $runs;
	}

	/**
	 * A text as words, spaces, placeholders and single other characters.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	private static function tokens( string $text ): array {
		if ( '' === $text ) {
			return array();
		}

		$found = preg_match_all( '#</?[1-9][0-9]{0,3}/?>|\s+|[\p{L}\p{N}\p{M}_\'’-]+|.#us', $text, $matches );

		return false === $found || 0 === $found ? array( $text ) : $matches[0];
	}

	/**
	 * A part's text as lines.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	private static function lines( string $text ): array {
		$lines = preg_split( '/\R/u', $text );

		return false === $lines ? array( $text ) : $lines;
	}

	/**
	 * Diff operations: `[ type, line, old index, new index ]`, with type ` `,
	 * `-` or `+`. The indexes count the lines before the operation.
	 *
	 * @param string[] $before Old lines.
	 * @param string[] $after  New lines.
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<string> $after
	 * @return list<array{0:string,1:string,2:int,3:int}>
	 */
	private static function operations( array $before, array $after ): array {
		$start = 0;
		$n     = count( $before );
		$m     = count( $after );

		while ( $start < $n && $start < $m && $before[ $start ] === $after[ $start ] ) {
			++$start;
		}

		$end = 0;
		while ( $end < $n - $start && $end < $m - $start && $before[ $n - 1 - $end ] === $after[ $m - 1 - $end ] ) {
			++$end;
		}

		$old = array_slice( $before, $start, $n - $start - $end );
		$new = array_slice( $after, $start, $m - $start - $end );
		$ops = array();

		for ( $i = 0; $i < $start; $i++ ) {
			$ops[] = array( ' ', $before[ $i ], $i, $i );
		}

		$middle = self::middle( $old, $new );
		$o      = $start;
		$p      = $start;

		foreach ( $middle as $op ) {
			$ops[] = array( $op[0], $op[1], $o, $p );

			if ( '+' !== $op[0] ) {
				++$o;
			}

			if ( '-' !== $op[0] ) {
				++$p;
			}
		}

		for ( $i = 0; $i < $end; $i++ ) {
			$ops[] = array( ' ', $before[ $n - $end + $i ], $n - $end + $i, $m - $end + $i );
		}

		return $ops;
	}

	/**
	 * Operations for the differing middle, by longest common subsequence.
	 *
	 * @param string[] $old    Old lines.
	 * @param string[] $lines  New lines.
	 * @phpstan-param list<string> $old
	 * @phpstan-param list<string> $lines
	 * @return list<array{0:string,1:string}>
	 */
	private static function middle( array $old, array $lines ): array {
		$new = $lines;
		$n   = count( $old );
		$m   = count( $new );

		if ( $n * $m > self::MAX_CELLS ) {
			return array_merge(
				array_map( static fn ( string $line ): array => array( '-', $line ), $old ),
				array_map( static fn ( string $line ): array => array( '+', $line ), $new )
			);
		}

		$lengths = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );

		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$lengths[ $i ][ $j ] = $old[ $i ] === $new[ $j ] ? $lengths[ $i + 1 ][ $j + 1 ] + 1 : max( $lengths[ $i + 1 ][ $j ], $lengths[ $i ][ $j + 1 ] );
			}
		}

		$ops = array();
		$i   = 0;
		$j   = 0;

		while ( $i < $n && $j < $m ) {
			if ( $old[ $i ] === $new[ $j ] ) {
				$ops[] = array( ' ', $old[ $i ] );
				++$i;
				++$j;
			} elseif ( $lengths[ $i + 1 ][ $j ] >= $lengths[ $i ][ $j + 1 ] ) {
				$ops[] = array( '-', $old[ $i ] );
				++$i;
			} else {
				$ops[] = array( '+', $new[ $j ] );
				++$j;
			}
		}

		for ( ; $i < $n; $i++ ) {
			$ops[] = array( '-', $old[ $i ] );
		}

		for ( ; $j < $m; $j++ ) {
			$ops[] = array( '+', $new[ $j ] );
		}

		return $ops;
	}

	/**
	 * Hunks as `[ first operation, last operation ]`: every change with its
	 * context, joined where they touch.
	 *
	 * @param list<array{0:string,1:string,2:int,3:int}> $ops Operations.
	 * @return list<array{0:int,1:int}>
	 */
	private static function hunks( array $ops ): array {
		$hunks   = array();
		$last    = count( $ops ) - 1;
		$current = null;

		foreach ( $ops as $index => $op ) {
			if ( ' ' === $op[0] ) {
				continue;
			}

			$from = max( 0, $index - self::CONTEXT );
			$to   = min( $last, $index + self::CONTEXT );

			if ( null !== $current && $from <= $current[1] + 1 ) {
				$current = array( $current[0], max( $current[1], $to ) );
				continue;
			}

			if ( null !== $current ) {
				$hunks[] = $current;
			}

			$current = array( $from, $to );
		}

		if ( null !== $current ) {
			$hunks[] = $current;
		}

		return $hunks;
	}

	/**
	 * A hunk range: `start,count` with a 1-based start, or the line before
	 * when the range is empty.
	 *
	 * @param int $index Index of the first line (0-based).
	 * @param int $count Lines in the range.
	 * @return string
	 */
	private static function range( int $index, int $count ): string {
		return 0 === $count ? $index . ',0' : ( $index + 1 ) . ',' . $count;
	}
}
