<?php
/**
 * The original's markup, part by part, as an update left it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What a baseline keeps of the original so that a change of its markup is
 * noticed although no text changed: a heading of another level, a section
 * with another class, a code block with another line.
 *
 * - `parts`: a hash of the frame (`SegmentedContent::frame()`) of the unit
 *   each part belongs to, by baseline entry;
 * - `around`: the units that hold texts only in the units inside them, each
 *   before those inside it: their frame and the entries of the first and the
 *   last part in them;
 * - `textless`: the units without any text, such as a code block, an image
 *   without an alternative text or a form, each before those inside it:
 *   their hash, their name, the entry of the part before them, how many
 *   units are around them, and how many of those have no text either.
 *
 * @phpstan-type Around array{frame:string,first:int,last:int}
 * @phpstan-type Textless array{hash:string,name:string,after:int,depth:int,inside:int}
 */
final class Outline {

	/**
	 * Comments that WordPress does not read.
	 */
	public const OTHER_COMMENTS = '~<!--(?!\s*(?:/?wp:|more\b|nextpage\b|noteaser\b)).*?-->~s';

	/**
	 * Create an outline.
	 *
	 * @param array<int,string> $parts    Frames by entry ID, in the original's order.
	 * @param array[]           $around   Units around others, in order.
	 * @param array[]           $textless Units without a text, in order.
	 * @phpstan-param list<Around> $around
	 * @phpstan-param list<Textless> $textless
	 */
	public function __construct( public readonly array $parts, public readonly array $around, public readonly array $textless ) {
	}

	/**
	 * The outline of an original.
	 *
	 * @param SegmentedContent  $source  The original's content.
	 * @param array<string,int> $entries The entry of each of its parts, by key.
	 * @return self
	 */
	public static function of( SegmentedContent $source, array $entries ): self {
		$parts    = array();
		$frames   = array();
		$around   = array();
		$textless = array();

		foreach ( $source->segments() as $segment ) {
			$unit = isset( $entries[ $segment->key ] ) ? $source->unit( $segment->unit ) : null;

			if ( null !== $unit ) {
				$parts[ $entries[ $segment->key ] ] = $frames[ $unit->key ] ??= self::frame( $source, $unit );
			}
		}

		foreach ( $source->units() as $unit ) {
			$first = null;
			$last  = null;

			foreach ( array() === $unit->segments ? $source->segments_within( $unit ) : array() as $segment ) {
				$last    = $entries[ $segment->key ] ?? $last;
				$first ??= $last;
			}

			if ( null !== $first && null !== $last ) {
				$around[] = array(
					'frame' => self::frame( $source, $unit ),
					'first' => $first,
					'last'  => $last,
				);
			}
		}

		$units = self::textless( $source, static fn (): bool => true );
		$after = self::entries_before( $source, $units, $entries );

		foreach ( $units as $unit ) {
			$textless[] = array(
				'hash'   => self::hash( $source, $unit ),
				'name'   => $unit->name,
				'after'  => $after[ $unit->key ],
				'depth'  => self::depth( $source, $unit ),
				'inside' => self::depth( $source, $unit, true ),
			);
		}

		return new self( $parts, $around, $textless );
	}

	/**
	 * This outline with the parts it does not know yet, as they are now, each
	 * after the one before it.
	 *
	 * @param self $now The original's outline now.
	 * @return self
	 */
	public function with_new( self $now ): self {
		$known  = array( 0 => '' ) + $this->parts;
		$new    = array();
		$parts  = array();
		$before = 0;

		foreach ( $now->parts as $entry => $frame ) {
			if ( isset( $known[ $entry ] ) ) {
				$before = $entry;
			} else {
				$new[ $before ][ $entry ] = $frame;
			}
		}

		foreach ( $known as $entry => $frame ) {
			$parts += array( $entry => $frame ) + ( $new[ $entry ] ?? array() );
		}

		unset( $parts[0] );

		$around = array_filter( $now->around, fn ( array $unit ): bool => array() === array_intersect_key( $this->parts, array_flip( self::from_to( array_keys( $now->parts ), $unit ) ) ) );

		return new self( $parts, array_merge( $this->around, array_values( $around ) ), $this->textless );
	}

	/**
	 * This outline without what is only the rest of something: WordPress took
	 * HTML from a new translation and left an empty block (`LostHtml`), and a
	 * person removed that. The translation never had what the original has
	 * there, so nobody removed the original's.
	 *
	 * @param SegmentedContent  $source      The original's content now.
	 * @param SegmentedContent  $translation The translation's.
	 * @param array<string,int> $entries     The entry of each of the translation's parts, by key.
	 * @return self
	 */
	public function without_rests( SegmentedContent $source, SegmentedContent $translation, array $entries ): self {
		$now = array();

		foreach ( array() === $this->textless ? array() : self::textless( $source, static fn (): bool => true ) as $unit ) {
			$now[ self::hash( $source, $unit ) ] = $unit;
		}

		$known   = array_count_values( array_column( $this->textless, 'hash' ) );
		$there   = array() === array_diff_key( $known, $now ) ? array() : self::of( $translation, $entries )->textless;
		$count   = array_count_values( array_column( $there, 'hash' ) );
		$removed = array();

		foreach ( array_diff_key( $known, $now ) as $hash => $number ) {
			$removed[ $hash ] = $number - ( $count[ $hash ] ?? 0 );
		}

		$removed = array_filter( $removed, static fn ( int $number ): bool => $number > 0 );
		$rests   = array();

		foreach ( array() === $removed ? array() : array_diff_key( $now, $known ) as $unit ) {
			$rests[ self::hash_of( LostHtml::rest_of( $source->fragment( $unit->key ) ), $unit->prefix ) ] = true;
		}

		$removed  = array_intersect_key( $removed, $rests );
		$places   = array_count_values( array_map( static fn ( array $unit ): string => $unit['hash'] . ' ' . $unit['after'], $there ) );
		$textless = array();

		foreach ( $this->textless as $unit ) {
			$place = $unit['hash'] . ' ' . $unit['after'];

			if ( ! empty( $removed[ $unit['hash'] ] ) && empty( $places[ $place ] ) ) {
				--$removed[ $unit['hash'] ];
				continue;
			}

			$places[ $place ] = ( $places[ $place ] ?? 0 ) - 1;
			$textless[]       = $unit;
		}

		return count( $textless ) === count( $this->textless ) ? $this : new self( $this->parts, $this->around, $textless );
	}

	/**
	 * Whether an original has other markup now, or has it elsewhere, apart
	 * from its new and removed parts.
	 *
	 * @param self $now The original's outline now.
	 * @return bool
	 */
	public function differs( self $now ): bool {
		$ours   = $now->chains();
		$theirs = $this->chains();

		foreach ( array_intersect_key( $this->parts, $now->parts ) as $entry => $frame ) {
			if ( $now->parts[ $entry ] !== $frame || $ours[ $entry ] !== $theirs[ $entry ] ) {
				return true;
			}
		}

		$places = $this->places( array_keys( $now->parts ) );
		$ours   = array_map( static fn ( array $unit ): array => array( $unit['hash'], $unit['after'] ), $now->textless );
		$theirs = array_map( static fn ( array $unit ): array => array( $unit['hash'], $places[ $unit['after'] ] ?? 0 ), $this->textless );

		return $ours !== $theirs;
	}

	/**
	 * Whether a translation still has the markup it was delivered with: what
	 * this outline of its original says, and each unit without a text as far
	 * inside others.
	 *
	 * @param self $translation The translation's outline, its parts under the entries of the original's.
	 * @return bool
	 */
	public function is_kept_in( self $translation ): bool {
		$depths = static fn ( self $outline ): array => array_map( static fn ( array $unit ): array => array( $unit['hash'], $unit['depth'] ), $outline->textless );

		return ! $this->differs( $translation ) && $depths( $this ) === $depths( $translation );
	}

	/**
	 * The widest units of content without any text that show something, or
	 * that WordPress reads, such as `<!--more-->`.
	 *
	 * @param SegmentedContent $content Content.
	 * @param callable|null    $opens   Whether those inside a unit are listed too, after it; none when left out.
	 * @phpstan-param (callable(Unit):bool)|null $opens
	 * @return list<Unit>
	 */
	public static function textless( SegmentedContent $content, ?callable $opens = null ): array {
		$units = array();
		$end   = -1;

		foreach ( $content->units() as $unit ) {
			if ( $unit->start < $end || array() !== $content->segments_within( $unit ) ) {
				continue;
			}

			$end    = null !== $opens && $opens( $unit ) ? $end : $unit->end;
			$markup = (string) preg_replace( self::OTHER_COMMENTS, '', $content->fragment( $unit->key ) );

			if ( '' !== trim( $markup, " \t\r\n>" ) ) {
				$units[] = $unit;
			}
		}

		return $units;
	}

	/**
	 * A hash of a unit's frame.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @return string
	 */
	public static function frame( SegmentedContent $content, Unit $unit ): string {
		return KnownMarkup::hash( $content->frame( $unit ) );
	}

	/**
	 * A hash of a unit without a text. Lines and their indents count, since
	 * they matter in code; how a line or a tag ends does not, since
	 * WordPress may write that in another way, nor do the marks of a Markdown
	 * quote or list around it.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @return string
	 */
	public static function hash( SegmentedContent $content, Unit $unit ): string {
		return self::hash_of( $content->fragment( $unit->key ), $unit->prefix );
	}

	/**
	 * The hash of a unit without a text, from its markup.
	 *
	 * @param string $markup Markup.
	 * @param string $prefix The marks of a Markdown quote or list around it.
	 * @return string
	 */
	public static function hash_of( string $markup, string $prefix = '' ): string {
		$markup = str_replace( array( "\r\n", "\r" ), "\n", $markup );

		if ( '' !== $prefix ) {
			$markup = str_replace( array( "\n" . $prefix, "\n" . rtrim( $prefix ) ), "\n", $markup );
		}

		return KnownMarkup::hash( trim( (string) preg_replace( '~[ \t]*/?>~', '>', $markup ) ) );
	}

	/**
	 * The entry of the closest part before each unit that has one.
	 *
	 * @param SegmentedContent  $content Content.
	 * @param Unit[]            $units   Units, in the order of the content.
	 * @phpstan-param list<Unit> $units
	 * @param array<string,int> $entries The entry of each part, by key.
	 * @param int               $before  What a unit without a part before it gets.
	 * @return array<string,int> By unit key.
	 */
	public static function entries_before( SegmentedContent $content, array $units, array $entries, int $before = 0 ): array {
		$segments = $content->segments();
		$found    = array();
		$next     = 0;

		foreach ( $units as $unit ) {
			while ( isset( $segments[ $next ] ) && $segments[ $next ]->start < $unit->start ) {
				$before = $entries[ $segments[ $next ]->key ] ?? $before;
				++$next;
			}

			$found[ $unit->key ] = $before;
		}

		return $found;
	}

	/**
	 * How many units are around a unit.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit     Unit.
	 * @param bool             $textless Whether only those without a text count.
	 * @return int
	 */
	public static function depth( SegmentedContent $content, Unit $unit, bool $textless = false ): int {
		$depth  = 0;
		$around = $content->enclosing_unit( $unit->key );

		while ( null !== $around && ! ( $textless && array() !== $content->segments_within( $around ) ) ) {
			++$depth;
			$around = $content->enclosing_unit( $around->key );
		}

		return $depth;
	}

	/**
	 * The entry that each entry's place is known by now: its own, or the
	 * closest one before it that the original still has.
	 *
	 * @param int[] $entries Entries of the parts that the original has.
	 * @return array<int,int>
	 */
	public function places( array $entries ): array {
		$there  = array_flip( $entries );
		$places = array();
		$last   = 0;

		foreach ( array_keys( $this->parts ) as $entry ) {
			$last             = isset( $there[ $entry ] ) ? $entry : $last;
			$places[ $entry ] = $last;
		}

		return $places;
	}

	/**
	 * The frames of the units around each part, the widest first, by entry.
	 *
	 * @return array<int,list<string>>
	 */
	public function chains(): array {
		$entries = array_keys( $this->parts );
		$chains  = array_fill_keys( $entries, array() );

		foreach ( $this->around as $unit ) {
			foreach ( self::from_to( $entries, $unit ) as $entry ) {
				$chains[ $entry ][] = $unit['frame'];
			}
		}

		return $chains;
	}

	/**
	 * The entries of the parts inside a unit around others.
	 *
	 * @param int[] $entries All entries, in order.
	 * @phpstan-param list<int> $entries
	 * @param array $unit    Unit.
	 * @phpstan-param Around $unit
	 * @return list<int>
	 */
	private static function from_to( array $entries, array $unit ): array {
		$first = array_search( $unit['first'], $entries, true );
		$last  = array_search( $unit['last'], $entries, true );

		return false === $first || false === $last ? array() : array_slice( $entries, $first, $last - $first + 1 );
	}

	/**
	 * Stored form: short, since a page can have hundreds of units.
	 *
	 * @return array{parts:array<int,string>,around:list<array{0:string,1:int,2:int}>,textless:list<array{0:string,1:string,2:int,3:int,4:int}>}
	 */
	public function to_array(): array {
		return array(
			'parts'    => $this->parts,
			'around'   => array_map( 'array_values', $this->around ),
			'textless' => array_map( 'array_values', $this->textless ),
		);
	}

	/**
	 * From the stored form, null when there is none.
	 *
	 * @param mixed $data Stored form.
	 * @return self|null
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || ! is_array( $data['parts'] ?? null ) || ! is_array( $data['around'] ?? null ) || ! is_array( $data['textless'] ?? null ) ) {
			return null;
		}

		$around   = array();
		$textless = array();

		foreach ( $data['around'] as $unit ) {
			if ( is_array( $unit ) && is_string( $unit[0] ?? null ) ) {
				$around[] = array(
					'frame' => $unit[0],
					'first' => (int) ( $unit[1] ?? 0 ),
					'last'  => (int) ( $unit[2] ?? 0 ),
				);
			}
		}

		foreach ( $data['textless'] as $unit ) {
			if ( is_array( $unit ) && is_string( $unit[0] ?? null ) && is_string( $unit[1] ?? null ) ) {
				$textless[] = array(
					'hash'   => $unit[0],
					'name'   => $unit[1],
					'after'  => (int) ( $unit[2] ?? 0 ),
					'depth'  => (int) ( $unit[3] ?? 0 ),
					'inside' => (int) ( $unit[4] ?? 0 ),
				);
			}
		}

		return new self( array_filter( $data['parts'], 'is_string' ), $around, $textless );
	}
}
