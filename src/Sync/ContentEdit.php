<?php
/**
 * Changes to one snapshot of a text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;

/**
 * Collects new segment texts and unit operations on one snapshot and
 * applies them together. Every key refers to the snapshot the edit started
 * from. Bytes outside the touched ranges stay identical, and content that
 * belongs to no touched unit (something a person added) is never changed.
 *
 * - `insert` adds a unit built from another snapshot's fragment (usually the
 *   original's), filled with translated texts, after a unit or at the start
 *   of a container;
 * - `remove` deletes a unit with the spacing that separated it;
 * - `move` moves a unit, with its current text, after another unit of the
 *   same container or to the start of that container;
 * - `replace` swaps a unit for another snapshot's fragment, for example a
 *   table row whose cells changed in the original;
 * - `rebuild` swaps all of the content for another snapshot's.
 *
 * Lines of plain text and Markdown blocks end at a blank line. Where two of
 * them come together that were apart before, they get one between them.
 *
 * @phpstan-type Placement array{number:int,unit:Unit,follows:Unit|null,moved:string|null,separator:string,produce:callable():string}
 */
final class ContentEdit {

	/**
	 * New texts by segment key.
	 *
	 * @var array<string,string>
	 */
	private array $texts = array();

	/**
	 * Markup written instead of a segment's text and markup, by segment key.
	 *
	 * @var array<string,string>
	 */
	private array $markup = array();

	/**
	 * Markup written over pieces of the units' own, such as an alternative
	 * text for an image without one: where each starts and ends, and what is
	 * written there.
	 *
	 * @var list<array{0:int,1:int,2:string}>
	 */
	private array $pieces = array();

	/**
	 * Units to remove, by key.
	 *
	 * @var array<string,true>
	 */
	private array $removed = array();

	/**
	 * Units to move: unit key → `after` unit key or `start` container key.
	 *
	 * @var array<string,array{after:string|null,container:string|null}>
	 */
	private array $moved = array();

	/**
	 * Units to replace: unit key → producer of the new markup.
	 *
	 * @var array<string,callable():string>
	 */
	private array $replaced = array();

	/**
	 * Whether what replaces a unit goes on until a blank line, by unit key.
	 *
	 * @var array<string,bool>
	 */
	private array $opened = array();

	/**
	 * What replaces all of the content, null when it is edited.
	 *
	 * @var string|null
	 */
	private ?string $rebuilt = null;

	/**
	 * Insertions after a unit, by unit key, in order.
	 *
	 * @var array<string,list<Placement>>
	 */
	private array $after = array();

	/**
	 * Insertions at the start of a container, by container key, in order.
	 *
	 * @var array<string,list<Placement>>
	 */
	private array $at_start = array();

	/**
	 * The patcher of the edit being applied.
	 *
	 * @var Patcher|null
	 */
	private ?Patcher $patcher = null;

	/**
	 * The removal edit of each unit that leaves its place, by unit key.
	 *
	 * @var array<string,int>
	 */
	private array $removals = array();

	/**
	 * Units that end inside a unit that moves, whose insertions after them
	 * move along, by the key of the moving unit.
	 *
	 * @var array<string,list<string>>
	 */
	private array $ending = array();

	/**
	 * Placements that need a blank line before them, by number, and
	 * replaced units that do, by unit key.
	 *
	 * @var array<int|string,true>
	 */
	private array $apart = array();

	/**
	 * How many units were placed.
	 *
	 * @var int
	 */
	private int $placements = 0;

	/**
	 * Stands before a unit that needs a blank line before it, until the
	 * content is put together.
	 *
	 * @var string
	 */
	private readonly string $mark;

	/**
	 * Start an edit.
	 *
	 * @param SegmentedContent $target The snapshot to change.
	 */
	public function __construct( private readonly SegmentedContent $target ) {
		$this->mark = "\0" . md5( $target->content ) . "\0";
	}

	/**
	 * Set new texts for segments.
	 *
	 * @param array<string,string> $texts Texts by segment key.
	 * @return self
	 */
	public function texts( array $texts ): self {
		foreach ( $texts as $key => $text ) {
			if ( null === $this->target->segment( (string) $key ) ) {
				$error = new InvalidArgumentException( sprintf( 'There is no segment "%s" in this content.', (string) $key ) );
				throw $error;
			}

			$this->texts[ (string) $key ] = $text;
		}

		return $this;
	}

	/**
	 * Write a new text for a segment with the markup another snapshot has in
	 * it, such as a link the original got.
	 *
	 * @param string           $key         Segment key in this snapshot.
	 * @param SegmentedContent $source      Snapshot the markup comes from.
	 * @param string           $source_key  Its segment key there.
	 * @param string           $text        New text with the placeholders of that segment.
	 * @return self
	 */
	public function text_from( string $key, SegmentedContent $source, string $source_key, string $text ): self {
		$this->markup[ $key ] = $source->written( $source_key, $text );

		return $this;
	}

	/**
	 * Take a segment's text out and leave everything around it.
	 *
	 * @param string $key Segment key.
	 * @return self
	 */
	public function clear( string $key ): self {
		$this->markup[ $key ] = '';

		return $this;
	}

	/**
	 * Give an image without an alternative text one. It has no segment for
	 * that yet, so the image is named by its place in its unit.
	 *
	 * @param string           $unit       Unit key.
	 * @param int              $number     Which of its images (`UnitImages`).
	 * @param SegmentedContent $source     Snapshot with the original's alternative text.
	 * @param string           $source_key Its segment key there.
	 * @param string           $text       New text.
	 * @return self
	 */
	public function alt( string $unit, int $number, SegmentedContent $source, string $source_key, string $text ): self {
		$image = UnitImages::of( $this->target, $this->target->require_unit( $unit ) )[ $number ] ?? null;

		if ( null === $image ) {
			$error = new InvalidArgumentException( sprintf( 'There is no image %d in the unit "%s".', $number, $unit ) );
			throw $error;
		}

		$this->pieces[] = array( $image['from'], $image['to'], $image['opens'] . $source->written( $source_key, $text ) . $image['closes'] );

		return $this;
	}

	/**
	 * Write another snapshot's markup around the texts and units inside a
	 * unit, which stay as they are.
	 *
	 * @param string           $unit        Unit key.
	 * @param SegmentedContent $source      Snapshot the markup comes from.
	 * @param string           $source_unit Its unit key there.
	 * @param array[]          $gaps        Pieces of the units' own markup (`SegmentedContent::gaps()`): the number of the piece there and of the one it goes over here.
	 * @phpstan-param list<array{0:int,1:int}> $gaps None for only what the settings of a block say about its image.
	 * @return self
	 */
	public function frame( string $unit, SegmentedContent $source, string $source_unit, array $gaps ): self {
		if ( array() === $gaps ) {
			$block          = $this->target->fragment( $unit );
			$start          = $this->target->require_unit( $unit )->start;
			$length         = ImageSettings::length( $block );
			$this->pieces[] = array( $start, $start + $length, ImageSettings::from( $block, $source->fragment( $source_unit ) ) ?? substr( $block, 0, $length ) );

			return $this;
		}

		$ours   = $source->gaps( $source->require_unit( $source_unit ) )['gaps'];
		$theirs = $this->target->gaps( $this->target->require_unit( $unit ) )['gaps'];

		foreach ( $gaps as list( $from, $to ) ) {
			if ( ! isset( $ours[ $from ], $theirs[ $to ] ) ) {
				$error = new InvalidArgumentException( sprintf( 'The unit "%s" has no such piece of markup.', $unit ) );
				throw $error;
			}

			$this->pieces[] = array( $theirs[ $to ]['start'], $theirs[ $to ]['end'], substr( $source->content, $ours[ $from ]['start'], $ours[ $from ]['end'] - $ours[ $from ]['start'] ) );
		}

		return $this;
	}

	/**
	 * Write a note into a unit, to find it again in content that only tells
	 * what goes where.
	 *
	 * @param string $unit Unit key.
	 * @param string $note Note.
	 * @return self
	 */
	public function note( string $unit, string $note ): self {
		$start          = $this->target->require_unit( $unit )->start + 1;
		$this->pieces[] = array( $start, $start, $note );

		return $this;
	}

	/**
	 * Remove a unit.
	 *
	 * @param string $unit Unit key.
	 * @return self
	 */
	public function remove( string $unit ): self {
		$this->target->require_unit( $unit );
		$this->removed[ $unit ] = true;

		return $this;
	}

	/**
	 * Move a unit after another unit of the same container, or to the start
	 * of its container when `$after` is null.
	 *
	 * @param string      $unit  Unit key.
	 * @param string|null $after Unit to move it after, or null for the start of its container.
	 * @return self
	 */
	public function move( string $unit, ?string $after ): self {
		$moving = $this->target->require_unit( $unit );

		if ( null !== $after ) {
			$anchor = $this->target->require_unit( $after );

			if ( $anchor->container !== $moving->container || ( $anchor->start >= $moving->start && $anchor->end <= $moving->end ) ) {
				$error = new InvalidArgumentException( sprintf( 'The unit "%s" can only move after another unit of its own container.', $unit ) );
				throw $error;
			}
		} elseif ( null === $this->target->container_start( $moving->container ) ) {
			$error = new InvalidArgumentException( sprintf( 'Nothing can be placed at the start of "%s".', $moving->container ) );
			throw $error;
		}

		$this->moved[ $unit ] = array(
			'after'     => $after,
			'container' => null === $after ? $moving->container : null,
		);

		$placement = array(
			'number'    => $this->placements++,
			'unit'      => $moving,
			'follows'   => $this->target->neighbour( $moving, -1 ),
			'moved'     => $unit,
			'separator' => $this->target->separator( $moving ),
			'produce'   => fn (): string => $this->moved_bytes( $moving ),
		);

		if ( null !== $after ) {
			$this->after[ $after ][] = $placement;
		} else {
			$this->at_start[ $moving->container ][] = $placement;
		}

		return $this;
	}

	/**
	 * Insert a unit of another snapshot, filled with texts for every segment
	 * inside it, after a unit of this snapshot or at the start of a container.
	 *
	 * @param SegmentedContent     $source      Snapshot the unit comes from.
	 * @param string               $source_unit Its unit key there.
	 * @param array<string,string> $texts       Texts by the source's segment keys.
	 * @param string|null          $after       Unit of this snapshot to insert after, or null to use `$container`.
	 * @param string|null          $container   Container of this snapshot to insert at the start of.
	 * @param array<string,string> $kept        Markup written as it is instead of a text, by the source's segment keys.
	 * @param array<string,string> $units       Markup written as it is instead of a unit, by the source's unit keys.
	 * @return self
	 */
	public function insert( SegmentedContent $source, string $source_unit, array $texts, ?string $after, ?string $container = null, array $kept = array(), array $units = array() ): self {
		$unit      = $source->require_unit( $source_unit );
		$markup    = $source->fragment( $source_unit, $texts, $kept, $units );
		$placement = array(
			'number'    => $this->placements++,
			'unit'      => $unit,
			'follows'   => $source->neighbour( $unit, -1 ),
			'moved'     => null,
			'separator' => $source->separator( $unit ),
			'produce'   => static fn (): string => $markup,
		);

		if ( null !== $after ) {
			$this->target->require_unit( $after );
			$this->after[ $after ][] = $placement;
		} elseif ( null !== $container && null !== $this->target->container_start( $container ) ) {
			$this->at_start[ $container ][] = $placement;
		} else {
			throw new InvalidArgumentException( 'Name a unit to insert after, or a container that can take a unit at its start.' );
		}

		return $this;
	}

	/**
	 * Replace a unit with a unit of another snapshot, filled with texts for
	 * every segment inside it.
	 *
	 * @param string               $unit        Unit key in this snapshot.
	 * @param SegmentedContent     $source      Snapshot the new unit comes from.
	 * @param string               $source_unit Its unit key there.
	 * @param array<string,string> $texts       Texts by the source's segment keys.
	 * @param array<string,string> $kept        Markup written as it is instead of a text, by the source's segment keys.
	 * @param array<string,string> $units       Markup written as it is instead of a unit, by the source's unit keys.
	 * @return self
	 */
	public function replace( string $unit, SegmentedContent $source, string $source_unit, array $texts, array $kept = array(), array $units = array() ): self {
		$this->target->require_unit( $unit );
		$markup                  = $source->fragment( $source_unit, $texts, $kept, $units );
		$this->opened[ $unit ]   = $source->require_unit( $source_unit )->open;
		$this->replaced[ $unit ] = fn (): string => ( isset( $this->apart[ $unit ] ) ? $this->mark : '' ) . $markup;

		return $this;
	}

	/**
	 * Replace all of the content with another snapshot's, filled with texts
	 * for every segment. Nothing else in this edit counts then.
	 *
	 * @param SegmentedContent     $source Snapshot the content comes from.
	 * @param array<string,string> $texts  Texts by the source's segment keys.
	 * @param array<string,string> $kept   Markup written as it is instead of a text, by the source's segment keys.
	 * @param array<string,string> $units  Markup written as it is instead of a unit, by the source's unit keys.
	 * @return self
	 */
	public function rebuild( SegmentedContent $source, array $texts, array $kept = array(), array $units = array() ): self {
		$this->rebuilt = $source->rebuild( $texts, $kept, $units );

		return $this;
	}

	/**
	 * The changed content.
	 *
	 * @return string
	 */
	public function apply(): string {
		if ( null !== $this->rebuilt ) {
			return $this->rebuilt;
		}

		$target         = $this->target;
		$patcher        = new Patcher( $target->content );
		$this->patcher  = $patcher;
		$this->removals = array();
		$this->ending   = array();
		$this->apart    = array();

		$this->refuse_cycles();

		$leaving = array_map( array( $target, 'require_unit' ), array_keys( $this->removed + $this->moved ) );
		usort( $leaving, static fn ( Unit $a, Unit $b ): int => $a->start <=> $b->start );
		$modes = array();

		foreach ( $leaving as $unit ) {
			$modes[ $unit->key ] = $this->add_removal( $patcher, $unit, isset( $this->removed[ $unit->key ] ) ? ( $this->after[ $unit->key ] ?? array() ) : array(), $modes );
		}

		// After the removals: a unit replaced and moved leaves its old place, which may cover the same bytes (a table row).
		foreach ( $this->replaced as $key => $produce ) {
			$unit = $target->require_unit( $key );
			$patcher->add( $unit->start, $unit->end, $produce );
		}

		foreach ( $this->after as $key => $placements ) {
			$unit = $target->require_unit( $key );

			if ( isset( $this->removed[ $key ] ) || isset( $this->moved[ $key ] ) ) {
				continue;
			}

			$around = $this->moved_with( $unit );

			if ( null !== $around ) {
				$this->ending[ $around ][] = $key;
				continue;
			}

			$patcher->add( $unit->end, $unit->end, fn (): string => $this->trailing( $placements ) );
		}

		foreach ( $this->at_start as $container => $placements ) {
			if ( $this->starts_in_moved( $container ) ) {
				continue;
			}

			$position = (int) $target->container_start( $container );

			$patcher->add( $position, $position, fn (): string => $this->leading( $placements, $this->first_gap( $container ) ) );
		}

		// After the units, one of which may cover the same bytes: a text goes with its unit.
		foreach ( array_diff_key( $this->texts, $this->markup ) as $key => $text ) {
			$segment = $target->segment( (string) $key );

			if ( null !== $segment ) {
				$target->patch_text( $patcher, $segment, $text );
			}
		}

		foreach ( $this->markup as $key => $bytes ) {
			$segment = $target->segment( $key );

			if ( null !== $segment ) {
				$patcher->add( $segment->start, $segment->end, static fn (): string => $bytes );
			}
		}

		foreach ( $this->pieces as list( $start, $end, $bytes ) ) {
			$patcher->add( $start, $end, static fn (): string => $bytes );
		}

		// Last, so a blank line comes after what is placed before the unit.
		$this->keep_apart( $patcher );

		return $this->with_blank_lines( $patcher->render_all() );
	}

	/**
	 * Mark the units that need a blank line before them: open ones that now
	 * follow another open one that they did not follow before, or that one
	 * of them was not open then.
	 *
	 * @param Patcher $patcher Patcher.
	 */
	private function keep_apart( Patcher $patcher ): void {
		$containers = $this->at_start;

		foreach ( array_keys( $this->removed + $this->moved + $this->after + $this->replaced ) as $key ) {
			$containers[ $this->target->require_unit( $key )->container ] = true;
		}

		foreach ( array_keys( $containers ) as $container ) {
			$previous = null;

			foreach ( $this->order( (string) $container ) as $next ) {
				$unit = $next['unit'];

				if ( null !== $previous && $previous['open'] && $next['open'] && ( $next['follows'] !== $previous['unit'] || ! $previous['unit']->open || ! $unit->open ) ) {
					if ( null !== $next['number'] ) {
						$this->apart[ $next['number'] ] = true;
					} elseif ( isset( $this->replaced[ $unit->key ] ) ) {
						$this->apart[ $unit->key ] = true;
					} else {
						$patcher->add( $unit->start, $unit->start, fn (): string => $this->mark );
					}
				}

				$previous = $next;
			}
		}
	}

	/**
	 * The units of a container in their new order.
	 *
	 * @param string $container Container key.
	 * @return list<array{unit:Unit,open:bool,follows:Unit|null,number:int|null}>
	 */
	private function order( string $container ): array {
		$order = $this->placed( $this->at_start[ $container ] ?? array() );

		foreach ( $this->target->children( $container ) as $unit ) {
			if ( isset( $this->moved[ $unit->key ] ) && ! isset( $this->removed[ $unit->key ] ) ) {
				continue;
			}

			if ( ! isset( $this->removed[ $unit->key ] ) ) {
				$order[] = array(
					'unit'    => $unit,
					'open'    => $this->opened[ $unit->key ] ?? $unit->open,
					'follows' => $this->target->neighbour( $unit, -1 ),
					'number'  => null,
				);
			}

			array_push( $order, ...$this->placed( $this->after[ $unit->key ] ?? array() ) );
		}

		return $order;
	}

	/**
	 * Placed units in their order, each with what was placed after it.
	 *
	 * @param array $placements Placements.
	 * @phpstan-param list<Placement> $placements
	 * @return list<array{unit:Unit,open:bool,follows:Unit|null,number:int|null}>
	 */
	private function placed( array $placements ): array {
		$order = array();

		foreach ( $placements as $placement ) {
			$order[] = array(
				'unit'    => $placement['unit'],
				'open'    => $this->opened[ $placement['moved'] ?? '' ] ?? $placement['unit']->open,
				'follows' => $placement['follows'],
				'number'  => $placement['number'],
			);

			if ( null !== $placement['moved'] ) {
				array_push( $order, ...$this->placed( $this->after[ $placement['moved'] ] ?? array() ) );
			}
		}

		return $order;
	}

	/**
	 * Put a blank line before every marked unit that has none.
	 *
	 * @param string $content The content with its marks.
	 * @return string
	 */
	private function with_blank_lines( string $content ): string {
		$pieces = explode( $this->mark, $content );
		$output = (string) array_shift( $pieces );

		foreach ( $pieces as $piece ) {
			$break  = strrpos( $output, "\n" );
			$indent = false === $break ? null : substr( $output, $break + 1 );

			if ( null === $indent || '' !== trim( $indent, " \t>" ) ) {
				$output .= "\n\n";
			} else {
				$above = substr( $output, 0, (int) $break );
				$line  = strrpos( $above, "\n" );

				if ( '' !== trim( substr( $above, false === $line ? 0 : $line + 1 ), " \t\r>" ) ) {
					$output = $above . "\n" . rtrim( $indent ) . ( str_ends_with( $above, "\r" ) ? "\r\n" : "\n" ) . $indent;
				}
			}

			$output .= $piece;
		}

		return $output;
	}

	/**
	 * Remove a unit and the spacing that separated it from a neighbour.
	 *
	 * @param Patcher              $patcher Patcher.
	 * @param Unit                 $unit    Unit.
	 * @param array                $after   Insertions placed after the unit, which appear where it was.
	 * @param array<string,string> $modes   How the units removed before it took their spacing.
	 * @phpstan-param list<Placement> $after
	 * @return string How this unit took its spacing: `previous`, `next` or `none`.
	 */
	private function add_removal( Patcher $patcher, Unit $unit, array $after, array $modes ): string {
		$previous = $this->target->neighbour( $unit, -1 );
		$next     = $this->target->neighbour( $unit, 1 );
		$stays    = null !== $next && ! isset( $this->removed[ $next->key ] ) && ! isset( $this->moved[ $next->key ] ) && $this->target->is_gap( $unit->end, $next->start );

		// A removed neighbour before it may already have taken the spacing between them.
		if ( null !== $previous && 'next' !== ( $modes[ $previous->key ] ?? '' ) && $this->target->is_gap( $previous->end, $unit->start ) && ! ( $stays && array() === $after && $this->lines( $unit->end, $next->start ) < $this->lines( $previous->end, $unit->start ) ) ) {
			$this->removals[ $unit->key ] = $patcher->add( $previous->end, $unit->end, fn (): string => $this->trailing( $after ) );
			return 'previous';
		}

		if ( null !== $next && $this->target->is_gap( $unit->end, $next->start ) ) {
			$gap = substr( $this->target->content, $unit->end, $next->start - $unit->end );

			$this->removals[ $unit->key ] = $patcher->add(
				$unit->start,
				$next->start,
				fn (): string => $this->leading( $after, $gap )
			);
			return 'next';
		}

		list( $start, $end ) = array() === $after ? $this->own_lines( $unit, $modes ) : array( $unit->start, $unit->end );

		$this->removals[ $unit->key ] = $patcher->add( $start, $end, fn (): string => ltrim( $this->trailing( $after ) ) );

		return 'none';
	}

	/**
	 * The bytes that go with a unit between something that is no unit, such
	 * as two comments: the whole line when nothing else is left on it, so no
	 * empty line stays behind.
	 *
	 * @param Unit                 $unit  Unit.
	 * @param array<string,string> $modes How the units removed before it took their spacing.
	 * @return array{0:int,1:int} Where they start and end.
	 */
	private function own_lines( Unit $unit, array $modes ): array {
		$content  = $this->target->content;
		$around   = $this->target->enclosing_unit( $unit->key );
		$first    = $unit;
		$previous = $this->target->neighbour( $unit, -1 );

		// Units removed right before it left their line to it.
		while ( null !== $previous && 'next' === ( $modes[ $previous->key ] ?? '' ) ) {
			$first    = $previous;
			$previous = $this->target->neighbour( $previous, -1 );
		}

		$start  = $around->start ?? 0;
		$before = substr( $content, $start, $first->start - $start );
		$after  = substr( $content, $unit->end, ( $around->end ?? strlen( $content ) ) - $unit->end );

		if ( 1 !== preg_match( '/\n([ \t]*)\z/', $before, $indent ) || 1 !== preg_match( '/^[ \t]*\r?\n/', $after, $rest ) ) {
			return array( $unit->start, $unit->end );
		}

		return array( $first === $unit ? $unit->start - strlen( $indent[1] ) : $unit->start, $unit->end + strlen( $rest[0] ) );
	}

	/**
	 * A moved unit's current bytes, with the edits inside it and what was
	 * placed after it.
	 *
	 * @param Unit $unit Unit.
	 * @return string
	 */
	private function moved_bytes( Unit $unit ): string {
		$patcher = $this->patcher ?? new Patcher( $this->target->content );

		// The unit's own removal may cover exactly its bytes (no spacing around it); leave it out here.
		$skip = isset( $this->removals[ $unit->key ] ) ? array( $this->removals[ $unit->key ] ) : array();

		$first = $this->starts_in_moved( $unit->key ) ? $this->leading( $this->at_start[ $unit->key ] ?? array(), $this->first_gap( $unit->key ) ) : '';

		$last = '';

		foreach ( $this->ending[ $unit->key ] ?? array() as $key ) {
			$last .= $this->trailing( $this->after[ $key ] );
		}

		return $first . $patcher->render( $unit->start, $unit->end, false, $skip ) . $last . $this->trailing( $this->after[ $unit->key ] ?? array() );
	}

	/**
	 * The unit that moves and ends with a unit inside it, so that what goes
	 * after that unit moves along. The closest one, if there are several.
	 *
	 * @param Unit $unit Unit that stays where it is inside others.
	 * @return string|null
	 */
	private function moved_with( Unit $unit ): ?string {
		$enclosing = array() === $this->moved ? null : $this->target->enclosing_unit( $unit->key );

		while ( null !== $enclosing && $enclosing->end === $unit->end ) {
			if ( isset( $this->moved[ $enclosing->key ] ) ) {
				return $enclosing->key;
			}

			$enclosing = $this->target->enclosing_unit( $enclosing->key );
		}

		return null;
	}

	/**
	 * Whether a container is a unit that moves and begins with its first
	 * unit (a Markdown list), so that what goes to its start moves along.
	 *
	 * @param string $container Container key.
	 * @return bool
	 */
	private function starts_in_moved( string $container ): bool {
		return isset( $this->moved[ $container ] ) && $this->target->container_start( $container ) === $this->target->unit( $container )?->start;
	}

	/**
	 * Placements in front of a unit, separated from each other and from it.
	 *
	 * @param array       $placements Placements.
	 * @param string|null $gap        Bytes before the unit, null for the last one's separator.
	 * @phpstan-param list<Placement> $placements
	 * @return string
	 */
	private function leading( array $placements, ?string $gap ): string {
		$output = '';

		foreach ( array_values( $placements ) as $index => $placement ) {
			$output .= ( 0 === $index ? '' : $placement['separator'] ) . $this->produced( $placement );
			$last    = $placement['separator'];
		}

		return $output . ( isset( $last ) ? $gap ?? $last : '' );
	}

	/**
	 * What separates placements at the start of a container from the unit it
	 * begins with: nothing when it is empty or none of its units stays, null
	 * for their own separator.
	 *
	 * @param string $container Container key.
	 * @return string|null
	 */
	private function first_gap( string $container ): ?string {
		foreach ( $this->target->children( $container ) as $unit ) {
			if ( ! isset( $this->removed[ $unit->key ] ) || isset( $this->after[ $unit->key ] ) ) {
				return null;
			}
		}

		return '';
	}

	/**
	 * A placement's bytes, marked when it needs a blank line before it.
	 *
	 * @param array $placement Placement.
	 * @phpstan-param Placement $placement
	 * @return string
	 */
	private function produced( array $placement ): string {
		return ( isset( $this->apart[ $placement['number'] ] ) ? $this->mark : '' ) . ( $placement['produce'] )();
	}

	/**
	 * How many line breaks lie between two offsets.
	 *
	 * @param int $start Start offset.
	 * @param int $end   End offset.
	 * @return int
	 */
	private function lines( int $start, int $end ): int {
		return substr_count( $this->target->content, "\n", $start, max( 0, $end - $start ) );
	}

	/**
	 * Placements after a unit, each preceded by its separator.
	 *
	 * @param array $placements Placements.
	 * @phpstan-param list<Placement> $placements
	 * @return string
	 */
	private function trailing( array $placements ): string {
		$output = '';

		foreach ( $placements as $placement ) {
			$output .= $placement['separator'] . $this->produced( $placement );
		}

		return $output;
	}

	/**
	 * Refuse moves that would place units after each other in a circle.
	 *
	 * @throws InvalidArgumentException When moves form a cycle.
	 */
	private function refuse_cycles(): void {
		foreach ( array_keys( $this->moved ) as $start ) {
			$seen    = array( $start => true );
			$current = $this->moved[ $start ]['after'];

			while ( null !== $current && isset( $this->moved[ $current ] ) ) {
				if ( isset( $seen[ $current ] ) ) {
					throw new InvalidArgumentException( 'The moves place units after each other in a circle.' );
				}

				$seen[ $current ] = true;
				$current          = $this->moved[ $current ]['after'];
			}
		}
	}
}
