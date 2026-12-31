<?php
/**
 * How often each unit without a text may be in a translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Counts units without a text, such as code blocks, images and forms, in the
 * original as it was when the translation was last updated, in the original
 * now and in the translation. An update brings only what the original gained
 * and takes only what it lost, so everything else has to be in the
 * translation as often as before: what the original still has, what a person
 * put there, and nothing of what a person removed, nor what the original has
 * in its place now.
 *
 * What a plan does to them follows from its operations alone: which of the
 * translation's units go, and which of the original's are written.
 *
 * @phpstan-type Listed array{hash:string,name:string,after:int,whole:bool,unit:Unit}
 */
final class Inventory {

	/**
	 * The original's units.
	 *
	 * @var list<Listed>
	 */
	private readonly array $ours;

	/**
	 * The translation's.
	 *
	 * @var list<Listed>
	 */
	private readonly array $theirs;

	/**
	 * How often each kind of unit has to be there at least and may be there
	 * at most, by its hash.
	 *
	 * @var array<string,array{0:int,1:int}>
	 */
	private readonly array $kinds;

	/**
	 * Units of the translation around others without a text, such as a form,
	 * whose own markup a person changed, by key.
	 *
	 * @var array<string,true>
	 */
	private readonly array $own;

	/**
	 * Units of the original that a person does not want in the translation.
	 *
	 * @var list<Unit>
	 */
	private readonly array $unwanted;

	/**
	 * Create the inventory.
	 *
	 * @param PlanDraft      $draft Draft, with the part of the translation that answers each of the original's.
	 * @param UnitPairs|null $pairs Which units answer each other.
	 */
	public function __construct( private readonly PlanDraft $draft, ?UnitPairs $pairs = null ) {
		$source  = $draft->source->content();
		$target  = $draft->target->content();
		$before  = $draft->state->outline();
		$entries = MarkupChanges::entries( $draft->state );
		$there   = array_intersect_key( array_map( static fn ( string $key ): int => $entries[ $key ] ?? 0, $draft->source_for ), array_flip( array_column( $target->segments(), 'key' ) ) );

		$this->ours   = self::listed( $source, $entries );
		$this->theirs = self::listed( $target, array_filter( $there ) );

		$unwanted       = null === $before ? array( array(), array() ) : self::left_out( $source, $before, $entries, $this->ours, $this->theirs, $pairs );
		$this->unwanted = self::with_emptied( $source, array_merge( ...$unwanted ) );
		$this->kinds    = $this->ranges( $before, $unwanted[1] );
		$this->own      = $this->own_around();
	}

	/**
	 * Units of the original without a text that an update leaves out: a
	 * person removed them from the translation or changed them there, or
	 * they are what the original has now in the place of one like that. A
	 * group that would hold nothing else is one of them, instead of those in
	 * it.
	 *
	 * @return list<Unit>
	 */
	public function unwanted(): array {
		return $this->unwanted;
	}

	/**
	 * How far off each kind of unit would be that is there too seldom or too
	 * often once the draft's operations are carried out.
	 *
	 * @return array<string,int> By the unit's hash, or its key for one around others that a person changed.
	 */
	public function wrong(): array {
		list( $counts, $stay, $along ) = $this->counts();

		$wrong = array_map( static fn ( bool $own ): int => (int) $own, array_diff_key( $this->own, $stay, $along ) );

		foreach ( $this->kinds as $hash => list( $least, $most ) ) {
			$count = $counts[ $hash ] ?? 0;

			if ( $count < $least || $count > $most ) {
				$wrong[ $hash ] = max( $least - $count, $count - $most );
			}
		}

		return $wrong;
	}

	/**
	 * The translation's units that the draft's operations put elsewhere too,
	 * so they would be there more often than they may be: as many as there
	 * are too many of, and those that stay where they are.
	 *
	 * @param callable(Unit):bool $goes Whether a unit may go.
	 * @return list<Unit>
	 */
	public function doubled( callable $goes ): array {
		list( $counts, $stay ) = $this->counts();

		$units = array();

		foreach ( $this->theirs as $listed ) {
			$hash = $listed['hash'];

			if ( ( $counts[ $hash ] ?? 0 ) > $this->kinds[ $hash ][1] && isset( $stay[ $listed['unit']->key ] ) && $goes( $listed['unit'] ) ) {
				--$counts[ $hash ];
				$units[] = $listed['unit'];
			}
		}

		return $units;
	}

	/**
	 * How often each kind of unit would be there once the draft's operations
	 * are carried out, by hash, and which of the translation's stay where
	 * they are and which go along with a unit that is written anew, by key.
	 *
	 * @return array{0:array<string,int>,1:array<string,true>,2:array<string,true>}
	 */
	private function counts(): array {
		$source  = $this->draft->source->content();
		$target  = $this->draft->target->content();
		$gone    = array();
		$written = array();
		$whole   = array();
		$counts  = array();
		$stay    = array();
		$along   = array();

		foreach ( $this->draft->operations as $operation ) {
			if ( in_array( $operation['op'], array( 'rebuild', 'replace', 'remove' ), true ) ) {
				$gone[] = isset( $operation['unit'] ) ? $target->require_unit( $operation['unit'] ) : null;
			}

			if ( in_array( $operation['op'], array( 'rebuild', 'replace', 'insert' ), true ) ) {
				$written[] = array( isset( $operation['source'] ) ? $source->require_unit( $operation['source'] ) : null, array_map( static fn ( int|string $key ): Unit => $source->require_unit( (string) $key ), array_keys( $operation['units'] ?? array() ) ) );

				foreach ( array_filter( $operation['units'] ?? array() ) as $unit ) {
					$whole[] = $target->require_unit( $unit );
				}
			}
		}

		foreach ( $this->theirs as $listed ) {
			$counts[ $listed['hash'] ] ??= 0;

			if ( ! self::is_in( $listed['unit'], $gone ) ) {
				++$counts[ $listed['hash'] ];
				$stay[ $listed['unit']->key ] = true;
			}

			foreach ( $whole as $unit ) {
				if ( self::is_in( $listed['unit'], array( $unit ) ) ) {
					++$counts[ $listed['hash'] ];
					$along[ $listed['unit']->key ] = true;
				}
			}
		}

		foreach ( array() === $written ? array() : $this->ours as $listed ) {
			foreach ( $written as list( $unit, $without ) ) {
				if ( self::is_in( $listed['unit'], array( $unit ) ) && ! self::is_in( $listed['unit'], $without ) ) {
					$counts[ $listed['hash'] ] = ( $counts[ $listed['hash'] ] ?? 0 ) + 1;
				}
			}
		}

		return array( $counts, $stay, $along );
	}

	/**
	 * Whether a unit is one of others or inside one.
	 *
	 * @param Unit                 $unit   Unit.
	 * @param array<int,Unit|null> $others Units of the same content, null for all of it.
	 * @return bool
	 */
	private static function is_in( Unit $unit, array $others ): bool {
		foreach ( $others as $other ) {
			if ( null === $other || ( $unit->start >= $other->start && $unit->end <= $other->end ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The units without a text of content, those inside others too: each
	 * with its hash, its name, the entry of the part before it and whether
	 * no other is inside it.
	 *
	 * @param SegmentedContent  $content Content.
	 * @param array<string,int> $entries The entry of each part, by key.
	 * @return list<Listed>
	 */
	private static function listed( SegmentedContent $content, array $entries ): array {
		$units  = Outline::textless( $content, static fn (): bool => true );
		$after  = Outline::entries_before( $content, $units, $entries );
		$listed = array();

		foreach ( $units as $index => $unit ) {
			$listed[] = array(
				'hash'  => Outline::hash( $content, $unit ),
				'name'  => $unit->name,
				'after' => $after[ $unit->key ],
				'whole' => ! isset( $units[ $index + 1 ] ) || $units[ $index + 1 ]->start >= $unit->end,
				'unit'  => $unit,
			);
		}

		return $listed;
	}

	/**
	 * Units of the original that a person removed from the translation or
	 * changed there, and those that are new and yet not wanted: what the
	 * original has now in the place of one like that, and an image or
	 * another medium that a person took out altogether. The image that a
	 * block names in its settings is no such one: it comes with the block.
	 *
	 * @param SegmentedContent  $source  The original's content.
	 * @param Outline           $before  The original's outline when the translation was last updated.
	 * @param array<string,int> $entries The entry of each of the original's parts, by key.
	 * @param array[]           $ours    The original's units.
	 * @param array[]           $theirs  The translation's.
	 * @phpstan-param list<Listed> $ours
	 * @phpstan-param list<Listed> $theirs
	 * @param UnitPairs|null    $pairs   Which units answer each other.
	 * @return array{0:list<Unit>,1:list<Unit>}
	 */
	private static function left_out( SegmentedContent $source, Outline $before, array $entries, array $ours, array $theirs, ?UnitPairs $pairs ): array {
		$then    = array_count_values( array_column( $before->textless, 'hash' ) );
		$now     = array_count_values( array_column( $ours, 'hash' ) );
		$there   = array_count_values( array_column( $theirs, 'hash' ) );
		$known   = $before->places( array_values( $entries ) );
		$places  = array();
		$missing = array();
		$left    = array();
		$gone    = array();
		$new     = array();
		$gained  = array();
		$hashes  = array();

		foreach ( $theirs as $unit ) {
			$hashes[ $unit['unit']->key ] = $unit['hash'];

			$places[ $unit['hash'] ][ $unit['after'] ] = ( $places[ $unit['hash'] ][ $unit['after'] ] ?? 0 ) + 1;
		}

		foreach ( $now as $hash => $count ) {
			$missing[ $hash ] = min( $count, $then[ $hash ] ?? 0 ) - ( $there[ $hash ] ?? 0 );
		}

		foreach ( $there as $hash => $count ) {
			$left[ $hash ] = max( 0, $count - ( $now[ $hash ] ?? 0 ) );
		}

		foreach ( $ours as $unit ) {
			$hash = $unit['hash'];

			if ( ! empty( $places[ $hash ][ $unit['after'] ] ) ) {
				--$places[ $hash ][ $unit['after'] ];
			} elseif ( $missing[ $hash ] > 0 ) {
				--$missing[ $hash ];
				$gone[] = $unit['unit'];
			} elseif ( isset( $then[ $hash ] ) && ! isset( $there[ $hash ] ) && ! ImageSettings::name( $source, $unit['unit'] ) && array() !== array_diff( ShownMedia::in( $source->fragment( $unit['unit']->key ) ), ShownMedia::WITHOUT_ADDRESS ) ) {
				$new[] = $unit['unit'];
			} elseif ( ! isset( $then[ $hash ] ) && ! isset( $then[ $hashes[ (string) $pairs?->in_same_block( $unit['unit'] )?->key ] ?? '' ] ) ) {
				// Unless the translation's block still has there what the original had.
				$gained[ $unit['name'] . ' ' . $unit['after'] ][] = $unit;
			}
		}

		foreach ( $before->textless as $index => $unit ) {
			if ( ! empty( $now[ $unit['hash'] ] ) ) {
				--$now[ $unit['hash'] ];
				continue;
			}

			$place    = $unit['name'] . ' ' . ( $known[ $unit['after'] ] ?? 0 );
			$instead  = isset( $gained[ $place ] ) ? array_shift( $gained[ $place ] ) : null;
			$is_whole = ( $before->textless[ $index + 1 ]['inside'] ?? 0 ) <= $unit['inside'];

			if ( ! empty( $left[ $unit['hash'] ] ) ) {
				--$left[ $unit['hash'] ];
			} elseif ( null !== $instead && $instead['whole'] && $is_whole ) {
				$new[] = $instead['unit'];
			}
		}

		return array( $gone, $new );
	}

	/**
	 * Units, with the widest one around each that would hold nothing without
	 * them instead of those inside it.
	 *
	 * @param SegmentedContent $content Their content.
	 * @param Unit[]           $units   Units without a text.
	 * @phpstan-param list<Unit> $units
	 * @return list<Unit>
	 */
	private static function with_emptied( SegmentedContent $content, array $units ): array {
		$out = array_column( $units, null, 'key' );

		foreach ( $units as $unit ) {
			$around = $content->enclosing_unit( $unit->key );

			while ( null !== $around && array() === $content->segments_within( $around ) && array() === array_filter( $content->inner_units( $around->key ), static fn ( Unit $inner ): bool => ! isset( $out[ $inner->key ] ) ) ) {
				$out[ $around->key ] = $around;
				$around              = $content->enclosing_unit( $around->key );
			}
		}

		return array_values(
			array_filter(
				$out,
				static function ( Unit $unit ) use ( $content, $out ): bool {
					$around = $content->enclosing_unit( $unit->key );

					while ( null !== $around && ! isset( $out[ $around->key ] ) ) {
						$around = $content->enclosing_unit( $around->key );
					}

					return null === $around;
				}
			)
		);
	}

	/**
	 * How often each kind of unit has to be there and may be there.
	 *
	 * @param Outline|null $before   The original's outline when the translation was last updated, null when nobody noted it.
	 * @param Unit[]       $unwanted New units of the original that a person does not want.
	 * @return array<string,array{0:int,1:int}>
	 */
	private function ranges( ?Outline $before, array $unwanted ): array {
		$now    = array_count_values( array_column( $this->ours, 'hash' ) );
		$there  = array_count_values( array_column( $this->theirs, 'hash' ) );
		$then   = null === $before ? $there : array_count_values( array_column( $before->textless, 'hash' ) );
		$whole  = array_column( array_filter( array_merge( $this->ours, $this->theirs ), static fn ( array $unit ): bool => $unit['whole'] ), 'whole', 'hash' );
		$source = $this->draft->source->content();
		$ranges = array();

		foreach ( $now + $there as $hash => $count ) {
			$count  = $there[ $hash ] ?? 0;
			$gained = ( $now[ $hash ] ?? 0 ) - ( $then[ $hash ] ?? 0 );

			// What is around others can change with them, so only those have to stay.
			$ranges[ $hash ] = array( isset( $whole[ $hash ] ) ? max( 0, $count + min( 0, $gained ) ) : 0, $count + max( 0, $gained ) );
		}

		foreach ( $unwanted as $unit ) {
			$hash = Outline::hash( $source, $unit );

			list( $least, $most ) = $ranges[ $hash ] ?? array( 0, 0 );

			$ranges[ $hash ] = array( $least, max( $least, $most - 1 ) );
		}

		return $ranges;
	}

	/**
	 * Units of the translation around others without a text whose own markup
	 * the original neither has nor had.
	 *
	 * @return array<string,true>
	 */
	private function own_around(): array {
		$known = $this->draft->state->baseline?->markup;

		if ( null === $known ) {
			return array();
		}

		$source = $this->draft->source->content();
		$target = $this->draft->target->content();
		$frames = array_map( static fn ( array $listed ): string => $source->frame( $listed['unit'] ), $this->ours );
		$own    = array();

		foreach ( $this->theirs as $listed ) {
			$frame = $listed['whole'] ? null : $target->frame( $listed['unit'] );

			if ( null !== $frame && ! $known->has_frame( $frame ) && ! in_array( $frame, $frames, true ) && ! ImageSettings::are_a_persons( $target, $listed['unit'], $source ) ) {
				$own[ $listed['unit']->key ] = true;
			}
		}

		return $own;
	}
}
