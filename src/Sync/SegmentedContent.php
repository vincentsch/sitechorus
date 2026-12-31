<?php
/**
 * A text cut into segments and units.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;

/**
 * One snapshot of a stored text (post content, a title, a custom field) with
 * its segments, its units and the containers units sit in. It keeps the
 * original bytes: rebuilding patches only the ranges of segments that get new
 * text, so everything else stays byte for byte as it was.
 */
final class SegmentedContent {

	/**
	 * After the key of a block: the comment it begins with, such as
	 * `<!-- wp:media-text {"mediaId":5} -->`.
	 */
	public const OPENING = '/@opening';

	/**
	 * Segments by key, in document order.
	 *
	 * @var array<string,Segment>
	 */
	private array $segments = array();

	/**
	 * Units by key, in document order.
	 *
	 * @var array<string,Unit>
	 */
	private array $units = array();

	/**
	 * Segments in document order, for finding those inside a range.
	 *
	 * @var list<Segment>
	 */
	private array $sorted = array();

	/**
	 * Segments inside each unit asked for so far, by unit key.
	 *
	 * @var array<string,list<Segment>>
	 */
	private array $within = array();

	/**
	 * Units in each container, by container key; null until asked for.
	 *
	 * @var array<string,list<Unit>>|null
	 */
	private ?array $contained = null;

	/**
	 * Position of each unit in its container, by unit key.
	 *
	 * @var array<string,int>
	 */
	private array $positions = array();

	/**
	 * The unit directly around each unit, by unit key; null until asked for.
	 *
	 * @var array<string,Unit|null>|null
	 */
	private ?array $around = null;

	/**
	 * Units directly inside each unit, by unit key, and at the top under an
	 * empty key; null until asked for.
	 *
	 * @var array<string,list<Unit>>|null
	 */
	private ?array $inner = null;

	/**
	 * Create a snapshot.
	 *
	 * @param string                 $content    The stored text.
	 * @param array                  $segments   Segments.
	 * @param array                  $units      Units.
	 * @param array<string,int|null> $containers Where a unit can be inserted at the start of each container; null when it cannot.
	 * @param string                 $separator  Bytes between two units when the content shows none.
	 * @param string                 $gap        Pattern of the bytes allowed between two units (whitespace, and quote markers in Markdown).
	 * @phpstan-param list<Segment> $segments
	 * @phpstan-param list<Unit> $units
	 */
	public function __construct(
		public readonly string $content,
		array $segments = array(),
		array $units = array(),
		private readonly array $containers = array(),
		private readonly string $separator = '',
		private readonly string $gap = '/^\s*$/'
	) {
		usort( $segments, static fn ( Segment $a, Segment $b ): int => array( $a->start, -$a->end ) <=> array( $b->start, -$b->end ) );
		// A Markdown list with one item covers the same bytes as its item; the list comes first.
		usort( $units, static fn ( Unit $a, Unit $b ): int => array( $a->start, -$a->end, $a->container === $b->key ? 1 : 0 ) <=> array( $b->start, -$b->end, $b->container === $a->key ? 1 : 0 ) );

		$owned        = array();
		$this->sorted = $segments;

		foreach ( $segments as $segment ) {
			$this->segments[ $segment->key ] = $segment;

			if ( '' !== $segment->unit ) {
				$owned[ $segment->unit ][] = $segment->key;
			}
		}

		foreach ( $units as $unit ) {
			$this->units[ $unit->key ] = $unit->with_segments( $owned[ $unit->key ] ?? array() );
		}
	}

	/**
	 * Segments in document order.
	 *
	 * @return list<Segment>
	 */
	public function segments(): array {
		return array_values( $this->segments );
	}

	/**
	 * A segment by key.
	 *
	 * @param string $key Segment key.
	 * @return Segment|null
	 */
	public function segment( string $key ): ?Segment {
		return $this->segments[ $key ] ?? null;
	}

	/**
	 * Units in document order.
	 *
	 * @return list<Unit>
	 */
	public function units(): array {
		return array_values( $this->units );
	}

	/**
	 * A unit by key.
	 *
	 * @param string $key Unit key.
	 * @return Unit|null
	 */
	public function unit( string $key ): ?Unit {
		return $this->units[ $key ] ?? null;
	}

	/**
	 * The unit that directly encloses a unit (a list for a list item, a table
	 * for a row, a parent block for an inner block), or null at the top.
	 * When a unit's container does not exist in a translation yet, the
	 * enclosing unit is the one to insert.
	 *
	 * @param string $key Unit key.
	 * @return Unit|null
	 */
	public function enclosing_unit( string $key ): ?Unit {
		$this->require_unit( $key );
		$this->around ??= $this->nesting();

		return $this->around[ $key ] ?? null;
	}

	/**
	 * Units directly inside a unit, whatever containers they sit in, or the
	 * units at the top for null, in document order.
	 *
	 * @param string|null $key Unit key.
	 * @return list<Unit>
	 */
	public function inner_units( ?string $key ): array {
		if ( null === $this->inner ) {
			$this->inner = array();

			foreach ( $this->units as $unit ) {
				$this->inner[ (string) $this->enclosing_unit( $unit->key )?->key ][] = $unit;
			}
		}

		return $this->inner[ (string) $key ] ?? array();
	}

	/**
	 * The unit around each unit, by unit key: the smallest one that holds
	 * it. Of two units over the same bytes, only the other's container
	 * holds it.
	 *
	 * @return array<string,Unit|null>
	 */
	private function nesting(): array {
		$around = array();
		$open   = array();

		foreach ( $this->units as $unit ) {
			while ( array() !== $open && ( end( $open )->end < $unit->end || end( $open )->end <= $unit->start ) ) {
				array_pop( $open );
			}

			$around[ $unit->key ] = null;

			for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
				if ( $open[ $i ]->start !== $unit->start || $open[ $i ]->end !== $unit->end || $open[ $i ]->key === $unit->container ) {
					$around[ $unit->key ] = $open[ $i ];
					break;
				}
			}

			$open[] = $unit;
		}//end foreach

		return $around;
	}

	/**
	 * Units in a container, in document order.
	 *
	 * @param string $container Container key.
	 * @return list<Unit>
	 */
	public function children( string $container ): array {
		if ( null === $this->contained ) {
			$this->contained = array();

			foreach ( $this->units as $unit ) {
				$this->positions[ $unit->key ]         = count( $this->contained[ $unit->container ] ?? array() );
				$this->contained[ $unit->container ][] = $unit;
			}
		}

		return $this->contained[ $container ] ?? array();
	}

	/**
	 * A unit's neighbour in its container.
	 *
	 * @param Unit $unit Unit of this snapshot.
	 * @param int  $step Steps on, or back when negative.
	 * @return Unit|null
	 */
	public function neighbour( Unit $unit, int $step ): ?Unit {
		$siblings = $this->children( $unit->container );

		return isset( $this->positions[ $unit->key ] ) ? ( $siblings[ $this->positions[ $unit->key ] + $step ] ?? null ) : null;
	}

	/**
	 * Whether a container is known, and where a unit can be inserted at its start.
	 *
	 * @param string $container Container key.
	 * @return int|null Null when nothing can be inserted at its start.
	 */
	public function container_start( string $container ): ?int {
		return $this->containers[ $container ] ?? null;
	}

	/**
	 * Every segment's text by key.
	 *
	 * @return array<string,string>
	 */
	public function texts(): array {
		return array_map( static fn ( Segment $segment ): string => $segment->text, $this->segments );
	}

	/**
	 * The content with new texts for some segments. Texts equal to the
	 * current ones leave their bytes untouched.
	 *
	 * @param array<string,string> $texts  New texts by segment key.
	 * @param array<string,string> $markup Markup written as it is instead of a segment's text, by segment key.
	 * @param array<string,string> $units  Markup written as it is instead of a unit, by unit key.
	 * @return string
	 */
	public function rebuild( array $texts, array $markup = array(), array $units = array() ): string {
		if ( array() === $markup && array() === $units ) {
			return $this->edit()->texts( $texts )->apply();
		}

		$patcher = new Patcher( $this->content );
		$this->patch_units( $patcher, $units );

		foreach ( $this->segments as $key => $segment ) {
			if ( isset( $markup[ $key ] ) ) {
				$bytes = $markup[ $key ];
				$patcher->add( $segment->start, $segment->end, static fn (): string => $bytes );
			} elseif ( isset( $texts[ $key ] ) ) {
				$this->patch_text( $patcher, $segment, $texts[ $key ] );
			}
		}

		return $patcher->render_all();
	}


	/**
	 * Start a set of changes on this snapshot: texts and unit operations,
	 * all addressed by this snapshot's keys and applied together.
	 *
	 * @return ContentEdit
	 */
	public function edit(): ContentEdit {
		return new ContentEdit( $this );
	}

	/**
	 * A unit's markup: the original bytes, or with every segment inside it
	 * filled with the given texts.
	 *
	 * @param string                    $key    Unit key.
	 * @param array<string,string>|null $texts  Texts for every segment inside the unit, or null for the original.
	 * @param array<string,string>      $markup Markup written as it is instead of a segment's text, by segment key.
	 * @param array<string,string>      $units  Markup written as it is instead of a unit, by unit key.
	 * @return string
	 */
	public function fragment( string $key, ?array $texts = null, array $markup = array(), array $units = array() ): string {
		$unit = $this->require_unit( $key );

		if ( null === $texts ) {
			return substr( $this->content, $unit->start, $unit->end - $unit->start );
		}

		$patcher = new Patcher( $this->content );
		$this->patch_units( $patcher, $units );

		foreach ( $this->segments_within( $unit ) as $segment ) {
			if ( isset( $markup[ $segment->key ] ) ) {
				$bytes = $markup[ $segment->key ];
				$patcher->add( $segment->start, $segment->end, static fn (): string => $bytes );
				continue;
			}

			if ( ! array_key_exists( $segment->key, $texts ) ) {
				$error = new InvalidArgumentException( sprintf( 'No text was given for the segment "%s".', $segment->key ) );
				throw $error;
			}

			$this->patch_text( $patcher, $segment, $texts[ $segment->key ] );
		}

		return $patcher->render( $unit->start, $unit->end );
	}

	/**
	 * A unit's markup without its texts, and without what is inside them.
	 *
	 * @param Unit|null $unit Unit, null for all of the content.
	 * @return string
	 */
	public function without_texts( ?Unit $unit = null ): string {
		return $this->without( null === $unit ? $this->sorted : $this->segments_within( $unit ), $unit->start ?? 0, $unit->end ?? strlen( $this->content ) );
	}

	/**
	 * A unit's own markup: without its texts and without the units inside
	 * it, however many there are.
	 *
	 * @param Unit $unit Unit.
	 * @return string
	 */
	public function frame( Unit $unit ): string {
		return self::normal( $this->without( $this->places( $unit ), $unit->start, $unit->end ) );
	}

	/**
	 * The pieces of a unit's own markup: before the first text or unit
	 * directly inside it, between two of them, and after the last. Each is
	 * its place in the content without the space and tag ends around it, its
	 * markup as `frame()` compares it, and whether a tag ends before and
	 * after that place.
	 *
	 * @param Unit $unit Unit.
	 * @return array{places:list<Segment|Unit>,gaps:list<array{start:int,end:int,markup:string,edges:array{0:bool,1:bool}}>}
	 */
	public function gaps( Unit $unit ): array {
		$places = array();
		$gaps   = array();
		$from   = $unit->start;

		foreach ( $this->places( $unit ) as $place ) {
			if ( $place->start >= $from ) {
				$places[] = $place;
				$gaps[]   = $this->gap( $from, $place->start );
				$from     = $place->end;
			}
		}

		$gaps[] = $this->gap( $from, $unit->end );

		return array(
			'places' => $places,
			'gaps'   => $gaps,
		);
	}

	/**
	 * A piece of a unit's own markup.
	 *
	 * @param int $from Where it starts.
	 * @param int $to   Where it ends.
	 * @return array{start:int,end:int,markup:string,edges:array{0:bool,1:bool}}
	 */
	private function gap( int $from, int $to ): array {
		$markup = substr( $this->content, $from, $to - $from );
		$inner  = (string) preg_replace( '~(?:\s|/?>)+$~D', '', $markup );
		$core   = (string) preg_replace( '~^[\s>]+~', '', $inner );
		$start  = $from + strlen( $inner ) - strlen( $core );

		return array(
			'start'  => $start,
			'end'    => $start + strlen( $core ),
			'markup' => self::normal( $core ),
			'edges'  => array( str_contains( substr( $inner, 0, $start - $from ), '>' ), str_contains( substr( $markup, strlen( $inner ) ), '>' ) ),
		);
	}

	/**
	 * The texts and units inside a unit, a wider one before those in it.
	 *
	 * @param Unit $unit Unit.
	 * @return list<Segment|Unit>
	 */
	private function places( Unit $unit ): array {
		$inner = array_merge( $this->segments_within( $unit ), $this->inner_units( $unit->key ) );
		usort( $inner, static fn ( Segment|Unit $a, Segment|Unit $b ): int => array( $a->start, -$a->end ) <=> array( $b->start, -$b->end ) );

		return $inner;
	}

	/**
	 * Markup as it is compared. What separates the units inside a unit, in
	 * Markdown with the marks of a quote, says how many there are, and
	 * WordPress writes `/>` with or without a space.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	private static function normal( string $markup ): string {
		return (string) preg_replace( '~(?:\s|/?>|/(?=\s))+~', ' ', $markup );
	}

	/**
	 * A range of the content without some places in it, in order.
	 *
	 * @param array $places Segments and units.
	 * @phpstan-param list<Segment|Unit> $places
	 * @param int   $from   Where it starts.
	 * @param int   $to     Where it ends.
	 * @return string
	 */
	private function without( array $places, int $from, int $to ): string {
		$markup = '';

		foreach ( $places as $place ) {
			if ( $place->start >= $from ) {
				$markup .= substr( $this->content, $from, $place->start - $from );
				$from    = $place->end;
			}
		}

		return $markup . substr( $this->content, $from, $to - $from );
	}

	/**
	 * Write other markup instead of units, whatever is written inside them.
	 * One without any goes with the space between it and the next, or the
	 * one before it. The comment that begins a block is only written
	 * instead of one without a text.
	 *
	 * @param Patcher              $patcher Patcher.
	 * @param array<string,string> $units   Markup by unit key, or by `OPENING` after the key of a block.
	 */
	private function patch_units( Patcher $patcher, array $units ): void {
		foreach ( $units as $key => $markup ) {
			if ( str_ends_with( (string) $key, self::OPENING ) ) {
				$block = $this->require_unit( substr( (string) $key, 0, -strlen( self::OPENING ) ) );
				$end   = $block->start + ImageSettings::length( $this->fragment( $block->key ) );

				if ( array() === array_filter( $this->segments_within( $block ), static fn ( Segment $segment ): bool => $segment->start < $end ) ) {
					$patcher->add( $block->start, $end, static fn (): string => $markup );
				}

				continue;
			}

			$unit = $this->require_unit( (string) $key );
			$next = '' === $markup ? $this->neighbour( $unit, 1 ) : null;
			$last = '' === $markup && null === $next ? $this->neighbour( $unit, -1 ) : null;

			$end   = null !== $next && $this->is_gap( $unit->end, $next->start ) ? $next->start : $unit->end;
			$start = null !== $last && '' !== ( $units[ $last->key ] ?? null ) && $this->is_gap( $last->end, $unit->start ) ? $last->end : $unit->start;

			$patcher->add( $start, $end, static fn (): string => $markup );
		}//end foreach
	}

	/**
	 * The markup of one segment with a new text, as it stands in this content.
	 *
	 * @param string $key  Segment key.
	 * @param string $text New text.
	 * @return string
	 * @throws InvalidArgumentException When there is no such segment.
	 */
	public function written( string $key, string $text ): string {
		$segment = $this->segment( $key );

		if ( null === $segment ) {
			$error = new InvalidArgumentException( sprintf( 'There is no segment "%s" in this content.', $key ) );
			throw $error;
		}

		$patcher = new Patcher( $this->content );
		$this->patch_text( $patcher, $segment, $text );

		return $patcher->render( $segment->start, $segment->end );
	}

	/**
	 * Other segments inside a segment's text, such as the alternative text
	 * of an image in a paragraph.
	 *
	 * @param Segment $segment Segment.
	 * @return list<Segment>
	 */
	public function segments_inside( Segment $segment ): array {
		$unit = array() === $segment->placeholders ? null : $this->unit( $segment->unit );

		return null === $unit ? array() : array_values( array_filter( $this->segments_within( $unit ), static fn ( Segment $other ): bool => $other->key !== $segment->key && $other->start >= $segment->start && $other->end <= $segment->end ) );
	}

	/**
	 * Segments whose text lies inside a unit, including those of nested units.
	 *
	 * @param Unit $unit Unit.
	 * @return list<Segment>
	 */
	public function segments_within( Unit $unit ): array {
		if ( isset( $this->within[ $unit->key ] ) ) {
			return $this->within[ $unit->key ];
		}

		$low  = 0;
		$high = count( $this->sorted );

		while ( $low < $high ) {
			$middle = intdiv( $low + $high, 2 );

			if ( $this->sorted[ $middle ]->start < $unit->start ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		$inside = array();
		$count  = count( $this->sorted );

		for ( $i = $low; $i < $count && $this->sorted[ $i ]->start <= $unit->end; $i++ ) {
			if ( $this->sorted[ $i ]->end <= $unit->end ) {
				$inside[] = $this->sorted[ $i ];
			}
		}

		$this->within[ $unit->key ] = $inside;

		return $inside;
	}

	/**
	 * A unit that must exist.
	 *
	 * @param string $key Unit key.
	 * @return Unit
	 * @throws InvalidArgumentException When it does not exist.
	 */
	public function require_unit( string $key ): Unit {
		$unit = $this->units[ $key ] ?? null;

		if ( null === $unit ) {
			$error = new InvalidArgumentException( sprintf( 'There is no unit "%s" in this content.', $key ) );
			throw $error;
		}

		return $unit;
	}

	/**
	 * Whether bytes between two units are only spacing.
	 *
	 * @param int $start Start offset.
	 * @param int $end   End offset.
	 * @return bool
	 */
	public function is_gap( int $start, int $end ): bool {
		return $end >= $start && 1 === preg_match( $this->gap, substr( $this->content, $start, $end - $start ) );
	}

	/**
	 * The bytes that separate a unit from its neighbours: the spacing before
	 * it, else the spacing after it, else the format's default, one line
	 * break for a list item, a table row or HTML in Markdown, with what the
	 * unit's line starts with (the indent of a nested list, the marks of a
	 * quote).
	 *
	 * @param Unit $unit Unit.
	 * @return string
	 */
	public function separator( Unit $unit ): string {
		$previous = $this->neighbour( $unit, -1 );
		$next     = $this->neighbour( $unit, 1 );

		if ( null !== $previous && $this->is_gap( $previous->end, $unit->start ) ) {
			return substr( $this->content, $previous->end, $unit->start - $previous->end );
		}

		if ( null !== $next && $this->is_gap( $unit->end, $next->start ) ) {
			return substr( $this->content, $unit->end, $next->start - $unit->end );
		}

		$separator = ( $unit->tight || in_array( $unit->kind, array( 'list_item', 'table_row' ), true ) ) && str_contains( $this->separator, "\n" ) ? "\n" : $this->separator;
		$line      = (int) strrpos( substr( $this->content, 0, $unit->start ), "\n" );
		$prefix    = ltrim( substr( $this->content, $line, $unit->start - $line ), "\n" );

		if ( '' === $prefix || ! str_ends_with( $separator, "\n" ) || 1 !== preg_match( $this->gap, $prefix ) ) {
			return $separator;
		}

		return str_repeat( "\n" . rtrim( $prefix ), substr_count( $separator, "\n" ) - 1 ) . "\n" . $prefix;
	}

	/**
	 * Add the edit that writes a segment's new text. Texts equal to the
	 * current one are skipped, so their bytes stay as they are.
	 *
	 * @param Patcher $patcher Patcher.
	 * @param Segment $segment Segment.
	 * @param string  $text    New text.
	 */
	public function patch_text( Patcher $patcher, Segment $segment, string $text ): void {
		$text = $this->in_line_endings( $segment, $text );

		if ( $text === $segment->text ) {
			return;
		}

		Placeholders::check( $segment, $text );

		$patcher->add(
			$segment->start,
			$segment->end,
			static function () use ( $patcher, $segment, $text ): string {
				$output     = '';
				$line_start = true;

				foreach ( Placeholders::pieces( $text ) as $piece ) {
					if ( 'text' === $piece['type'] ) {
						$output .= Escaper::escape( $segment->destination, $piece['value'], $line_start, $segment->line_prefix );
					} else {
						$placeholder = $segment->placeholders[ $piece['number'] ];
						$output     .= 'close' === $piece['type']
							? $placeholder->close_text ?? $patcher->render( $placeholder->close_start, $placeholder->close_end )
							: $patcher->render( $placeholder->open_start, $placeholder->open_end );
					}

					$line_start = false;
				}

				return $output;
			}
		);
	}

	/**
	 * A new text with the line endings of the text it is written into.
	 * Tools and agents send line breaks as "\n"; written as they came into
	 * a text that uses "\r\n" (as the classic editor saves it), a part would
	 * split differently from its original. Only line breaks change. Block
	 * attributes keep their text, since their line breaks are escaped.
	 *
	 * @param Segment $segment Segment written to.
	 * @param string  $text    New text.
	 * @return string
	 */
	private function in_line_endings( Segment $segment, string $text ): string {
		if ( Destination::BlockAttribute === $segment->destination || ! str_contains( $text, "\n" ) ) {
			return $text;
		}

		if ( str_contains( $segment->text, "\r\n" ) || str_contains( $this->content, "\r\n" ) ) {
			return (string) preg_replace( '/(?<!\r)\n/', "\r\n", $text );
		}

		return str_replace( "\r\n", "\n", $text );
	}
}
