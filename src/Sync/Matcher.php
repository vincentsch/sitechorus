<?php
/**
 * Aligns two lists of parts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Works out which part of one version of a post answers which part of
 * another version of it.
 *
 * Parts of fields other than the content (title, excerpt, custom fields)
 * are matched by key. Content parts are aligned as a sequence:
 *
 * 1. equal hashes in order (the longest common subsequence) stay in place;
 * 2. equal hashes out of that order have moved;
 * 3. between two parts that stayed in place, the remaining parts are paired
 *    by text similarity, so an edited part counts as changed. A paragraph
 *    split in two, or two paragraphs merged into one, is not paired: it
 *    counts as removed and added, so it is translated again as new.
 *
 * Only parts of the same kind are paired, but for a paragraph that is in a
 * quote now, or was in one, with the same words: it has moved. With
 * `positional` set, the remaining parts between two anchors are also paired
 * in order when their number and kinds line up. With `rewritten` set, those
 * of a kind are paired even when they do not, however different their texts
 * are, the similar ones first: that follows a part a person rewrote in
 * place, also with a paragraph of their own beside it.
 */
final class Matcher {

	/**
	 * Least similarity for pairing an edited part.
	 */
	public const SIMILAR = 0.5;

	/**
	 * Least similarity when one part replaced exactly one part of the same kind in its place.
	 */
	public const SIMILAR_IN_PLACE = 0.25;

	/**
	 * Least similarity of a part with two neighbours joined, to count as split or merged.
	 */
	public const SPLIT = 0.8;

	/**
	 * How much more similar than with one of the two alone it has to be.
	 */
	private const SPLIT_MORE = 0.15;

	/**
	 * What a pair of different texts in the same place counts beside a pair of similar ones.
	 */
	private const IN_PLACE = 0.0001;

	/**
	 * Largest table for the exact sequence alignment; longer differences are aligned greedily.
	 */
	private const MAX_CELLS = 1000000;

	/**
	 * Create a matcher.
	 *
	 * @param bool $positional Whether remaining parts between anchors are paired in order when they line up.
	 * @param bool $rewritten  Whether they are when they do not, and a part split in two is one with its first half.
	 */
	public function __construct( private readonly bool $positional = false, private readonly bool $rewritten = false ) {
	}

	/**
	 * Align two lists.
	 *
	 * @param MatchItem[] $old     Old parts, in order.
	 * @param MatchItem[] $current New parts, in order.
	 * @phpstan-param list<MatchItem> $old
	 * @phpstan-param list<MatchItem> $current
	 * @return Alignment
	 */
	public function align( array $old, array $current ): Alignment {
		$pairs       = array();
		$new_by_key  = array();
		$old_content = array();
		$new_content = array();

		foreach ( $current as $index => $item ) {
			if ( $item->in_content() ) {
				$new_content[] = $index;
			} else {
				$new_by_key[ $item->field . "\0" . $item->key ] = $index;
			}
		}

		foreach ( $old as $index => $item ) {
			if ( $item->in_content() ) {
				$old_content[] = $index;
				continue;
			}

			$partner = $new_by_key[ $item->field . "\0" . $item->key ] ?? null;

			if ( null !== $partner && $current[ $partner ]->kind === $item->kind ) {
				$pairs[ $index ] = array( $partner, $current[ $partner ]->hash === $item->hash ? Alignment::SAME : Alignment::CHANGED );
			}
		}

		$this->align_content( $old, $current, $old_content, $new_content, $pairs );

		return new Alignment( $pairs, count( $old ), count( $current ) );
	}

	/**
	 * Align the content parts.
	 *
	 * @param MatchItem[]                      $old   Old parts.
	 * @param MatchItem[]                      $fresh New parts.
	 * @param int[]                            $old_i Indexes of old content parts, in order.
	 * @param int[]                            $new_i Indexes of new content parts, in order.
	 * @param array<int,array{0:int,1:string}> $pairs Pairs found so far.
	 * @phpstan-param list<MatchItem> $old
	 * @phpstan-param list<MatchItem> $fresh
	 * @phpstan-param list<int> $old_i
	 * @phpstan-param list<int> $new_i
	 */
	private function align_content( array $old, array $fresh, array $old_i, array $new_i, array &$pairs ): void {
		$identity = static fn ( MatchItem $item ): string => $item->kind . "\0" . $item->hash;
		$old_ids  = array_map( static fn ( int $index ): string => $identity( $old[ $index ] ), $old_i );
		$new_ids  = array_map( static fn ( int $index ): string => $identity( $fresh[ $index ] ), $new_i );
		$anchors  = self::common_subsequence( $old_ids, $new_ids );

		foreach ( $anchors as list( $o, $n ) ) {
			$pairs[ $old_i[ $o ] ] = array( $new_i[ $n ], Alignment::SAME );
		}

		// Equal parts outside that order moved.
		$waiting = array();
		$matched = array_flip( array_column( $anchors, 1 ) );
		$taken   = array_flip( array_column( $anchors, 0 ) );

		foreach ( $old_ids as $o => $id ) {
			if ( ! isset( $taken[ $o ] ) ) {
				$waiting[ $id ][] = $o;
			}
		}

		foreach ( array( false, true ) as $quoted ) {
			foreach ( $new_ids as $n => $id ) {
				$id = $quoted ? self::other_side_of_quote( $fresh[ $new_i[ $n ] ] ) : $id;

				if ( isset( $matched[ $n ] ) || empty( $waiting[ $id ] ) ) {
					continue;
				}

				$o                     = (int) array_shift( $waiting[ $id ] );
				$pairs[ $old_i[ $o ] ] = array( $new_i[ $n ], Alignment::MOVED );
				$taken[ $o ]           = true;
				$matched[ $n ]         = true;
			}
		}

		// Pair what is left between two anchors by similarity.
		$bounds   = $anchors;
		$bounds[] = array( count( $old_i ), count( $new_i ) );
		$from_o   = 0;
		$from_n   = 0;

		foreach ( $bounds as list( $to_o, $to_n ) ) {
			$gap_old = array();
			$gap_new = array();

			for ( $o = $from_o; $o < $to_o; $o++ ) {
				if ( ! isset( $taken[ $o ] ) ) {
					$gap_old[] = $old_i[ $o ];
				}
			}

			for ( $n = $from_n; $n < $to_n; $n++ ) {
				if ( ! isset( $matched[ $n ] ) ) {
					$gap_new[] = $new_i[ $n ];
				}
			}

			if ( array() !== $gap_old && array() !== $gap_new ) {
				foreach ( $this->align_gap( $old, $fresh, $gap_old, $gap_new ) as $o => $n ) {
					$pairs[ $o ] = array( $n, Alignment::CHANGED );
				}
			}

			$from_o = $to_o + 1;
			$from_n = $to_n + 1;
		}//end foreach
	}

	/**
	 * What a part was before it moved into a quote or out of it.
	 *
	 * @param MatchItem $item Part.
	 * @return string Its identity then, empty when it is no part of a quote or paragraph.
	 */
	private static function other_side_of_quote( MatchItem $item ): string {
		$kind = array(
			Segment::KIND_QUOTE     => Segment::KIND_PARAGRAPH,
			Segment::KIND_PARAGRAPH => Segment::KIND_QUOTE,
		)[ $item->kind ] ?? null;

		return null === $kind ? '' : $kind . "\0" . $item->hash;
	}

	/**
	 * Pair the parts of one gap between anchors.
	 *
	 * @param MatchItem[] $old     Old parts.
	 * @param MatchItem[] $fresh   New parts.
	 * @param int[]       $gap_old Old indexes in the gap, in order.
	 * @param int[]       $gap_new New indexes in the gap, in order.
	 * @phpstan-param list<MatchItem> $old
	 * @phpstan-param list<MatchItem> $fresh
	 * @phpstan-param list<int> $gap_old
	 * @phpstan-param list<int> $gap_new
	 * @return array<int,int> New index by old index.
	 */
	private function align_gap( array $old, array $fresh, array $gap_old, array $gap_new ): array {
		$texts   = new TextSimilarity();
		$split   = $this->rewritten ? array(
			'old' => array(),
			'new' => array(),
		) : self::splits_and_merges( $texts, $old, $fresh, $gap_old, $gap_new );
		$gap_old = array_values( array_diff( $gap_old, $split['old'] ) );
		$gap_new = array_values( array_diff( $gap_new, $split['new'] ) );

		if ( array() === $gap_old || array() === $gap_new ) {
			return array();
		}

		$kinds_old = array_map( static fn ( int $index ): string => $old[ $index ]->kind, $gap_old );
		$kinds_new = array_map( static fn ( int $index ): string => $fresh[ $index ]->kind, $gap_new );

		if ( $this->positional && $kinds_old === $kinds_new ) {
			return array_combine( $gap_old, $gap_new );
		}

		if ( 1 === count( $gap_old ) && 1 === count( $gap_new ) ) {
			$o = $gap_old[0];
			$n = $gap_new[0];

			return $old[ $o ]->kind === $fresh[ $n ]->kind && $texts->of( $old[ $o ]->text, $fresh[ $n ]->text ) >= self::SIMILAR_IN_PLACE ? array( $o => $n ) : array();
		}

		return $this->best_pairs( $texts, $old, $fresh, $gap_old, $gap_new );
	}

	/**
	 * Parts split in two or merged from two, which stay unpaired.
	 *
	 * @param TextSimilarity $texts   Compares the texts.
	 * @param MatchItem[]    $old     Old parts.
	 * @param MatchItem[]    $fresh   New parts.
	 * @param int[]          $gap_old Old indexes in the gap.
	 * @param int[]          $gap_new New indexes in the gap.
	 * @phpstan-param list<MatchItem> $old
	 * @phpstan-param list<MatchItem> $fresh
	 * @phpstan-param list<int> $gap_old
	 * @phpstan-param list<int> $gap_new
	 * @return array{old:list<int>,new:list<int>}
	 */
	private static function splits_and_merges( TextSimilarity $texts, array $old, array $fresh, array $gap_old, array $gap_new ): array {
		$found = array(
			'old' => array(),
			'new' => array(),
		);

		foreach ( array( array( $gap_old, $gap_new, $old, $fresh, 'old', 'new' ), array( $gap_new, $gap_old, $fresh, $old, 'new', 'old' ) ) as list( $whole_list, $piece_list, $whole_items, $piece_items, $whole_side, $piece_side ) ) {
			foreach ( $whole_list as $whole ) {
				if ( in_array( $whole, $found[ $whole_side ], true ) ) {
					continue;
				}

				$count = count( $piece_list );

				for ( $i = 0; $i + 1 < $count; $i++ ) {
					$first  = $piece_list[ $i ];
					$second = $piece_list[ $i + 1 ];

					if ( in_array( $first, $found[ $piece_side ], true ) || in_array( $second, $found[ $piece_side ], true ) ) {
						continue;
					}

					if ( $piece_items[ $first ]->kind !== $whole_items[ $whole ]->kind || $piece_items[ $second ]->kind !== $whole_items[ $whole ]->kind ) {
						continue;
					}

					if ( $texts->is_joined( $whole_items[ $whole ]->text, $piece_items[ $first ]->text, $piece_items[ $second ]->text, self::SPLIT, self::SPLIT_MORE ) ) {
						$found[ $whole_side ][] = $whole;
						$found[ $piece_side ][] = $first;
						$found[ $piece_side ][] = $second;
						break;
					}
				}//end for
			}//end foreach
		}//end foreach

		return $found;
	}

	/**
	 * Pair parts in order so that the pairs are as similar as possible,
	 * keeping only pairs of the same kind at or above the threshold. With
	 * `rewritten` set, others of the same kind are paired where that costs
	 * none of those.
	 *
	 * @param TextSimilarity $texts   Compares the texts.
	 * @param MatchItem[]    $old     Old parts.
	 * @param MatchItem[]    $fresh   New parts.
	 * @param int[]          $gap_old Old indexes.
	 * @param int[]          $gap_new New indexes.
	 * @phpstan-param list<MatchItem> $old
	 * @phpstan-param list<MatchItem> $fresh
	 * @phpstan-param list<int> $gap_old
	 * @phpstan-param list<int> $gap_new
	 * @return array<int,int>
	 */
	private function best_pairs( TextSimilarity $texts, array $old, array $fresh, array $gap_old, array $gap_new ): array {
		$rows = count( $gap_old );
		$cols = count( $gap_new );

		if ( $rows * $cols > self::MAX_CELLS ) {
			return array();
		}

		$score = array();

		for ( $i = 0; $i < $rows; $i++ ) {
			for ( $j = 0; $j < $cols; $j++ ) {
				$a                 = $old[ $gap_old[ $i ] ];
				$b                 = $fresh[ $gap_new[ $j ] ];
				$value             = $a->kind === $b->kind ? $texts->of( $a->text, $b->text ) : 0.0;
				$score[ $i ][ $j ] = $value >= self::SIMILAR ? $value : 0.0;

				if ( $this->rewritten && 0.0 === $score[ $i ][ $j ] && $a->kind === $b->kind ) {
					$score[ $i ][ $j ] = self::IN_PLACE * ( $value >= self::SIMILAR_IN_PLACE ? 1 + $value : 1 );
				}
			}
		}

		// Best total similarity of the first i old and j new parts.
		$best = array_fill( 0, $rows + 1, array_fill( 0, $cols + 1, 0.0 ) );

		for ( $i = 1; $i <= $rows; $i++ ) {
			for ( $j = 1; $j <= $cols; $j++ ) {
				$pair             = $score[ $i - 1 ][ $j - 1 ] > 0 ? $best[ $i - 1 ][ $j - 1 ] + $score[ $i - 1 ][ $j - 1 ] : 0.0;
				$best[ $i ][ $j ] = max( $best[ $i - 1 ][ $j ], $best[ $i ][ $j - 1 ], $pair );
			}
		}

		$result = array();
		$i      = $rows;
		$j      = $cols;

		while ( $i > 0 && $j > 0 ) {
			if ( $this->rewritten && $best[ $i ][ $j - 1 ] >= $best[ $i ][ $j ] ) {
				// Of several that fit as well, the first.
				--$j;
			} elseif ( $score[ $i - 1 ][ $j - 1 ] > 0 && abs( $best[ $i ][ $j ] - ( $best[ $i - 1 ][ $j - 1 ] + $score[ $i - 1 ][ $j - 1 ] ) ) < 1e-9 ) {
				$result[ $gap_old[ $i - 1 ] ] = $gap_new[ $j - 1 ];
				--$i;
				--$j;
			} elseif ( $best[ $i - 1 ][ $j ] >= $best[ $i ][ $j - 1 ] ) {
				--$i;
			} else {
				--$j;
			}
		}

		return $result;
	}

	/**
	 * The longest common subsequence of two lists of identities, as pairs of
	 * positions in order. Equal ends are matched first; a difference too
	 * large for the table is matched greedily.
	 *
	 * @param string[] $a Identities.
	 * @param string[] $b Identities.
	 * @phpstan-param list<string> $a
	 * @phpstan-param list<string> $b
	 * @return list<array{0:int,1:int}>
	 */
	private static function common_subsequence( array $a, array $b ): array {
		$pairs  = array();
		$start  = 0;
		$end_a  = count( $a );
		$end_b  = count( $b );
		$suffix = array();

		while ( $start < $end_a && $start < $end_b && $a[ $start ] === $b[ $start ] ) {
			$pairs[] = array( $start, $start );
			++$start;
		}

		while ( $end_a > $start && $end_b > $start && $a[ $end_a - 1 ] === $b[ $end_b - 1 ] ) {
			--$end_a;
			--$end_b;
			array_unshift( $suffix, array( $end_a, $end_b ) );
		}

		$rows = $end_a - $start;
		$cols = $end_b - $start;

		if ( $rows > 0 && $cols > 0 ) {
			if ( $rows * $cols <= self::MAX_CELLS ) {
				$pairs = array_merge( $pairs, self::table_subsequence( $a, $b, $start, $end_a, $start, $end_b ) );
			} else {
				$j = $start;

				for ( $i = $start; $i < $end_a; $i++ ) {
					$found = array_search( $a[ $i ], array_slice( $b, $j, $end_b - $j ), true );

					if ( false !== $found ) {
						$pairs[] = array( $i, $j + (int) $found );
						$j      += (int) $found + 1;
					}
				}
			}
		}

		return array_merge( $pairs, $suffix );
	}

	/**
	 * The longest common subsequence of two ranges, by dynamic programming.
	 *
	 * @param string[] $a     Identities.
	 * @param string[] $b     Identities.
	 * @param int      $a0    Start in a.
	 * @param int      $a1    End in a.
	 * @param int      $b0    Start in b.
	 * @param int      $b1    End in b.
	 * @phpstan-param list<string> $a
	 * @phpstan-param list<string> $b
	 * @return list<array{0:int,1:int}>
	 */
	private static function table_subsequence( array $a, array $b, int $a0, int $a1, int $b0, int $b1 ): array {
		$rows   = $a1 - $a0;
		$cols   = $b1 - $b0;
		$length = array_fill( 0, $rows + 1, array_fill( 0, $cols + 1, 0 ) );

		for ( $i = $rows - 1; $i >= 0; $i-- ) {
			for ( $j = $cols - 1; $j >= 0; $j-- ) {
				$length[ $i ][ $j ] = $a[ $a0 + $i ] === $b[ $b0 + $j ]
					? $length[ $i + 1 ][ $j + 1 ] + 1
					: max( $length[ $i + 1 ][ $j ], $length[ $i ][ $j + 1 ] );
			}
		}

		$pairs = array();
		$i     = 0;
		$j     = 0;

		while ( $i < $rows && $j < $cols ) {
			if ( $a[ $a0 + $i ] === $b[ $b0 + $j ] ) {
				$pairs[] = array( $a0 + $i, $b0 + $j );
				++$i;
				++$j;
			} elseif ( $length[ $i + 1 ][ $j ] >= $length[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}

		return $pairs;
	}
}
