<?php
/**
 * What the original changed around its texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Compares three versions of the markup: the original's when the translation
 * was last updated (`Outline`), the original's now, and the translation's.
 * What the original changed and the translation still has as it was is to be
 * carried over. What a person changed in the translation is theirs, whatever
 * the original did there.
 *
 * Nothing here has a text, so nothing is translated.
 *
 * @phpstan-type Change array{change:string,source:Unit|null,target:Unit|null}
 */
final class MarkupChanges {

	public const CHANGED = 'changed';
	public const ADDED   = 'added';
	public const REMOVED = 'removed';
	public const MOVED   = 'moved';

	/**
	 * Inside a text whose words stayed: a link's address (`Relinked`).
	 */
	public const LINK = 'link';

	/**
	 * Around the texts: a heading's level, a section's class.
	 */
	public const LAYOUT = 'layout';

	/**
	 * Units without a text.
	 */
	public const CODE  = 'code';
	public const IMAGE = 'image';
	public const OTHER = 'other';

	/**
	 * The original's content.
	 *
	 * @var SegmentedContent
	 */
	private readonly SegmentedContent $source;

	/**
	 * The translation's content.
	 *
	 * @var SegmentedContent
	 */
	private readonly SegmentedContent $target;

	/**
	 * Entries of the original's parts, by key.
	 *
	 * @var array<string,int>
	 */
	private readonly array $entries;

	/**
	 * The original's part that each of the translation's answers, by key.
	 *
	 * @var array<string,string>
	 */
	private readonly array $answers;

	/**
	 * The widest units of the original without a text. One whose answer in
	 * the translation has texts is left out for those inside it.
	 *
	 * @var list<Unit>
	 */
	private readonly array $ours;

	/**
	 * Those of the translation.
	 *
	 * @var list<Unit>
	 */
	private readonly array $theirs;

	/**
	 * The frames around each of the original's parts, by entry.
	 *
	 * @var array<int,list<string>>
	 */
	private readonly array $now;

	/**
	 * Those that were around it when the translation was last updated.
	 *
	 * @var array<int,list<string>>
	 */
	private readonly array $then;

	/**
	 * Create the comparison.
	 *
	 * @param PlanDraft $draft  Draft, with what happens to each part.
	 * @param UnitPairs $pairs  Which units answer each other.
	 * @param Outline   $before The original's outline when the translation was last updated.
	 */
	public function __construct( PlanDraft $draft, private readonly UnitPairs $pairs, private readonly Outline $before ) {
		$this->source  = $draft->source->content();
		$this->target  = $draft->target->content();
		$this->entries = self::entries( $draft->state );
		$this->answers = $draft->source_for;

		$opens        = fn ( Unit $unit ): bool => array() !== ( null === $this->pairs->target_of( $unit ) ? array() : $this->target->segments_within( $this->pairs->target_of( $unit ) ) );
		$this->ours   = array_values( array_filter( Outline::textless( $this->source, $opens ), static fn ( Unit $unit ): bool => ! $opens( $unit ) ) );
		$this->theirs = array_values( array_filter( Outline::textless( $this->target, $this->got_texts( ... ) ), fn ( Unit $unit ): bool => ! $this->got_texts( $unit ) ) );

		$this->now  = Outline::of( $this->source, $this->entries )->chains();
		$this->then = $before->chains();
	}

	/**
	 * Whether the original changed its markup since a translation was last
	 * updated. An adapted version has its own.
	 *
	 * @param SyncState $state The translation's state.
	 * @return bool
	 */
	public static function are_in( SyncState $state ): bool {
		$before = $state->adapted || $state->source->format !== $state->target?->format ? null : $state->outline();

		return null !== $before && $before->differs( Outline::of( $state->source->content(), self::entries( $state ) ) );
	}

	/**
	 * The baseline entry of each of the original's parts that has one, by key.
	 *
	 * @param SyncState $state State.
	 * @return array<string,int>
	 */
	public static function entries( SyncState $state ): array {
		$entries = array();

		foreach ( $state->parts as $part ) {
			if ( 'content' === $part->field && null !== $part->entry ) {
				$entries[ $part->key ] = $part->entry->id;
			}
		}

		return $entries;
	}

	/**
	 * What needs the units around it rebuilt: something new around parts the
	 * translation has, as the original's unit, and something that went from
	 * around them, as the translation's.
	 *
	 * @return array{0:list<Unit>,1:list<Unit>}
	 */
	public function regrouped(): array {
		$new  = array();
		$gone = array();

		foreach ( $this->source->units() as $unit ) {
			if ( array() === $unit->segments && null === $this->pairs->target_of( $unit ) && self::is_only_in( Outline::frame( $this->source, $unit ), $this->entries_in( $unit ), $this->now, $this->then ) ) {
				$new[] = $unit;
			}
		}

		foreach ( $this->target->units() as $unit ) {
			if ( array() === $unit->segments && null === $this->pairs->source_of( $unit ) && self::is_only_in( Outline::frame( $this->target, $unit ), $this->entries_there( $unit ), $this->then, $this->now ) ) {
				$gone[] = $unit;
			}
		}

		return array( $new, $gone );
	}

	/**
	 * Units whose texts stay and whose markup the original changed.
	 *
	 * @return list<Change>
	 */
	public function frames(): array {
		$changes = array();

		foreach ( $this->source->units() as $unit ) {
			$existing = array() === $this->source->segments_within( $unit ) ? null : $this->pairs->target_of( $unit );

			if ( null === $existing || array() === $this->target->segments_within( $existing ) ) {
				continue;
			}

			$frame = Outline::frame( $this->source, $unit );
			$there = Outline::frame( $this->target, $existing );

			if ( $frame === $there ) {
				continue;
			}

			$was = array() === $unit->segments ? $this->was_around( $unit, $existing, $there ) : $this->was( $unit );

			if ( $was === $there ) {
				$changes[] = array(
					'change' => self::CHANGED,
					'source' => $unit,
					'target' => $existing,
				);
			}
		}//end foreach

		return $changes;
	}

	/**
	 * Units without a text that the original changed, moved, added or removed.
	 *
	 * @return list<Change>
	 */
	public function textless(): array {
		$now    = array();
		$then   = array();
		$places = $this->before->places( $this->entries );

		$after = Outline::entries_before( $this->source, $this->ours, $this->entries );

		foreach ( $this->ours as $unit ) {
			$now[] = array(
				'hash'  => Outline::hash( $this->source, $unit ),
				'name'  => $unit->name,
				'after' => $after[ $unit->key ],
				'depth' => Outline::depth( $this->source, $unit ),
				'unit'  => $unit,
			);
		}

		$opened = array_flip( array_map( fn ( Unit $unit ): string => Outline::hash( $this->target, $unit ), array_filter( Outline::textless( $this->target ), $this->got_texts( ... ) ) ) );
		$inside = PHP_INT_MAX;

		foreach ( $this->before->textless as $unit ) {
			if ( $unit['inside'] > $inside ) {
				continue;
			}

			// What the original has texts in now is compared piece by piece.
			$inside = isset( $opened[ $unit['hash'] ] ) ? PHP_INT_MAX : $unit['inside'];

			if ( ! isset( $opened[ $unit['hash'] ] ) ) {
				$unit['after'] = $places[ $unit['after'] ] ?? 0;
				$then[]        = $unit;
			}
		}

		list( $now, $then ) = self::without_unchanged( $now, $then );

		if ( array() === $now && array() === $then ) {
			return array();
		}

		$there   = $this->there();
		$changes = array();
		$kept    = array();
		$moved   = self::without_pairs( $now, $then, array( 'hash' ) );

		list( $now, $then ) = $moved['left'];

		foreach ( $now as $index => $new ) {
			$existing = $this->pairs->in_same_block( $new['unit'] );
			$old      = null === $existing || ! in_array( $existing, $this->theirs, true ) ? false : array_search( Outline::hash( $this->target, $existing ), array_column( $then, 'hash' ), true );

			if ( null !== $existing && false !== $old ) {
				unset( $now[ $index ] );
				array_splice( $then, $old, 1 );
				$there[ Outline::hash( $this->target, $existing ) ] = array_filter( $there[ Outline::hash( $this->target, $existing ) ] ?? array(), static fn ( array $found ): bool => $found['unit'] !== $existing );

				$changes[] = array(
					'change' => self::CHANGED,
					'source' => $new['unit'],
					'target' => $existing,
				);
			}
		}

		$found = self::without_pairs( array_values( $now ), $then, array( 'name', 'after', 'depth', 'beside' ) );
		$near  = self::without_pairs( $found['left'][0], $found['left'][1], array( 'name', 'after', 'depth' ) );

		foreach ( $moved['pairs'] as list( $new, $old ) ) {
			$answer   = $this->pairs->is_stray( $new['unit'] ) ? null : $this->pairs->target_of( $new['unit'] );
			$existing = null === $answer || $new['after'] === $old['after'] ? $this->take( $there, $old, $new['unit'], true ) : null;

			if ( null !== $existing ) {
				$changes[] = array(
					'change' => self::MOVED,
					'source' => $new['unit'],
					'target' => $existing,
				);
			}
		}

		foreach ( $found['pairs'] as list( $new, $old ) ) {
			$existing = $this->take( $there, $old, $new['unit'] );

			if ( null !== $existing ) {
				$changes[] = array(
					'change' => self::CHANGED,
					'source' => $new['unit'],
					'target' => $existing,
				);
			} else {
				$kept[] = $new['unit'];
			}
		}

		foreach ( $near['pairs'] as list( $new, $old ) ) {
			// Others of its kind stand between the two, so it is written in its own place.
			$existing = $this->take( $there, $old, $new['unit'] );

			if ( null !== $existing ) {
				$changes[] = array(
					'change' => self::ADDED,
					'source' => $new['unit'],
					'target' => $existing,
				);
			} else {
				$kept[] = $new['unit'];
			}
		}

		$gone = $near['left'][1];

		foreach ( $near['left'][0] as $new ) {
			$stray = $this->pairs->stray_of( $new['unit'] );
			$index = null === $stray ? false : array_search( Outline::hash( $this->target, $stray ), array_column( $gone, 'hash' ), true );

			if ( $this->is_there( $new['unit'], $new['hash'] ) || ( false === $index && null !== $stray && $this->is_own( $stray ) ) || $this->is_part_of_own( $new['unit'] ) ) {
				continue;
			}

			if ( false !== $index ) {
				array_splice( $gone, $index, 1 );
			}

			$changes[] = array(
				'change' => self::ADDED,
				'source' => $new['unit'],
				'target' => false === $index ? null : $stray,
			);
		}

		foreach ( $gone as $old ) {
			$existing = $this->take( $there, $old, null );

			if ( null !== $existing && ! self::is_part_of( $this->target->fragment( $existing->key ), $this->source, $kept ) ) {
				$changes[] = array(
					'change' => self::REMOVED,
					'source' => null,
					'target' => $existing,
				);
			}
		}

		usort( $changes, static fn ( array $a, array $b ): int => ( $a['source']->start ?? PHP_INT_MAX ) <=> ( $b['source']->start ?? PHP_INT_MAX ) );

		return $changes;
	}

	/**
	 * The widest units of the original without a text, each with the
	 * translation's that answers it or looks the same. Null for one that the
	 * translation does not have, or that someone put elsewhere: it does not
	 * stand where the original had it when the translation was last updated.
	 *
	 * @return list<array{0:Unit,1:Unit|null}>
	 */
	public function answered(): array {
		$there  = $this->there();
		$places = $this->before->places( $this->entries );
		$known  = array();
		$units  = array();

		foreach ( $this->before->textless as $unit ) {
			$known[ $unit['hash'] ][ $places[ $unit['after'] ] ?? 0 ] = true;
		}

		foreach ( $this->ours as $unit ) {
			$answer = $this->pairs->target_of( $unit );
			$hash   = Outline::hash( ...( null === $answer ? array( $this->source, $unit ) : array( $this->target, $answer ) ) );
			$found  = null;

			foreach ( $there[ $hash ] ?? array() as $index => $other ) {
				if ( isset( $known[ $hash ][ $other['after'] ] ) && ( $other['unit'] === $answer || ( null === $answer && in_array( $this->pairs->source_of( $other['unit'] ), array( null, $unit ), true ) ) ) ) {
					$found = $other['unit'];
					unset( $there[ $hash ][ $index ] );
					break;
				}
			}

			$units[] = array( $unit, $found );
		}

		return $units;
	}

	/**
	 * Whether a unit of the translation without a text answers one of the
	 * original that has some.
	 *
	 * @param Unit $existing Unit of the translation.
	 * @return bool
	 */
	private function got_texts( Unit $existing ): bool {
		$unit = $this->pairs->source_of( $existing );

		return null !== $unit && array() !== $this->source->segments_within( $unit );
	}

	/**
	 * What a unit without a text is, for people.
	 *
	 * @param string $markup Its markup.
	 * @return string
	 */
	public static function kind_of( string $markup ): string {
		return match ( true ) {
			1 === preg_match( '~<pre\b|<code\b|^\s*(?:`{3}|\~{3})|wp:code\b|wp:preformatted\b~i', $markup ) => self::CODE,
			1 === preg_match( '~<img\b|<picture\b|!\[~i', $markup ) => self::IMAGE,
			default => self::OTHER,
		};
	}

	/**
	 * The frame around the texts of a unit when the translation was last
	 * updated, null when all of them are new.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return string|null
	 */
	private function was( Unit $unit ): ?string {
		foreach ( $unit->segments as $key ) {
			$frame = $this->before->parts[ $this->entries[ $key ] ?? 0 ] ?? null;

			if ( null !== $frame ) {
				return $frame;
			}
		}

		return null;
	}

	/**
	 * The frame of a unit around others when the translation was last
	 * updated, null when it is not known or still the same.
	 *
	 * @param Unit   $unit     Unit of the original.
	 * @param Unit   $existing The unit that answers it.
	 * @param string $there    That one's frame.
	 * @return string|null
	 */
	private function was_around( Unit $unit, Unit $existing, string $there ): ?string {
		$depth = 0;

		for ( $around = $this->source->enclosing_unit( $unit->key ); null !== $around; $around = $this->source->enclosing_unit( $around->key ) ) {
			$depth += array() === $around->segments ? 1 : 0;
		}

		foreach ( array_intersect( $this->entries_in( $unit ), $this->entries_there( $existing ) ) as $entry ) {
			$now  = $this->now[ $entry ] ?? array();
			$then = $this->then[ $entry ] ?? array();

			if ( count( $now ) === count( $then ) ) {
				$was = $then[ $depth ] ?? null;
			} else {
				$was = in_array( $there, self::without( $then, $now ), true ) && in_array( $now[ $depth ] ?? '', self::without( $now, $then ), true ) ? $there : null;
			}

			if ( null !== $was && $was === $there ) {
				return $was;
			}
		}

		return null;
	}

	/**
	 * Whether a frame is around parts in one version of the original and not
	 * in the other.
	 *
	 * @param string                  $frame   Frame.
	 * @param int[]                   $entries Entries of the parts; those the other version does not know say nothing.
	 * @param array<int,list<string>> $in      The frames around each part in the one version.
	 * @param array<int,list<string>> $other   Those in the other.
	 * @return bool
	 */
	private static function is_only_in( string $frame, array $entries, array $in, array $other ): bool {
		$entries = array_intersect_key( array_flip( $entries ), $in, $other );

		foreach ( array_keys( $entries ) as $entry ) {
			if ( ! in_array( $frame, self::without( $in[ $entry ], $other[ $entry ] ), true ) ) {
				return false;
			}
		}

		return array() !== $entries;
	}

	/**
	 * What one list has more than another.
	 *
	 * @param string[] $values Values.
	 * @param string[] $less   Values taken from them, each once.
	 * @return list<string>
	 */
	private static function without( array $values, array $less ): array {
		foreach ( $less as $value ) {
			$index = array_search( $value, $values, true );

			if ( false !== $index ) {
				unset( $values[ $index ] );
			}
		}

		return array_values( $values );
	}

	/**
	 * The entries of the parts in a unit of the original that the translation has.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return list<int>
	 */
	private function entries_in( Unit $unit ): array {
		$keys = array_flip( $this->answers );

		return $this->entries_of( array_filter( array_column( $this->source->segments_within( $unit ), 'key' ), static fn ( string $key ): bool => isset( $keys[ $key ] ) ) );
	}

	/**
	 * The entries of the parts in a unit of the translation.
	 *
	 * @param Unit $unit Unit of the translation.
	 * @return list<int>
	 */
	private function entries_there( Unit $unit ): array {
		return $this->entries_of( array_filter( array_map( fn ( Segment $segment ): ?string => $this->answers[ $segment->key ] ?? null, $this->target->segments_within( $unit ) ) ) );
	}

	/**
	 * The entries of parts of the original.
	 *
	 * @param string[] $keys Keys.
	 * @return list<int>
	 */
	private function entries_of( array $keys ): array {
		return array_values( array_filter( array_map( fn ( string $key ): ?int => $this->entries[ $key ] ?? null, $keys ) ) );
	}

	/**
	 * Take a unit of the translation that is as the original's was: the one
	 * that answers the original's unit now, or one that answers nothing. For
	 * a unit that went, also one whose answer is inside a wider one now. The
	 * one that stands where the original's stood comes first.
	 *
	 * @param array     $there The translation's units without a text, by hash; the one found leaves it.
	 * @phpstan-param array<string,array<int,array{unit:Unit,after:int}>> $there
	 * @param array     $old   What the original's was.
	 * @phpstan-param array{hash:string,name:string,after:int,depth:int,beside:string} $old
	 * @param Unit|null $unit  Unit of the original.
	 * @param bool      $place Whether only the one in that place counts.
	 * @return Unit|null
	 */
	private function take( array &$there, array $old, ?Unit $unit, bool $place = false ): ?Unit {
		foreach ( $place ? array( true ) : array( true, false ) as $same ) {
			foreach ( $there[ $old['hash'] ] ?? array() as $index => $found ) {
				$answers = $this->pairs->source_of( $found['unit'] );
				$free    = null === $answers || $answers->key === $unit?->key || ( null === $unit && ! in_array( $answers, $this->ours, true ) );

				if ( $free && ( ! $same || $found['after'] === $old['after'] ) ) {
					unset( $there[ $old['hash'] ][ $index ] );

					return $found['unit'];
				}
			}
		}

		return null;
	}

	/**
	 * The translation's units without a text, by hash, with the entry of the
	 * part before each.
	 *
	 * @return array<string,list<array{unit:Unit,after:int}>>
	 */
	private function there(): array {
		$entries = array();
		$there   = array();

		foreach ( $this->answers as $key => $source ) {
			if ( isset( $this->entries[ $source ] ) ) {
				$entries[ $key ] = $this->entries[ $source ];
			}
		}

		$after = Outline::entries_before( $this->target, $this->theirs, $entries );

		foreach ( $this->theirs as $unit ) {
			$there[ Outline::hash( $this->target, $unit ) ][] = array(
				'unit'  => $unit,
				'after' => $after[ $unit->key ],
			);
		}

		return $there;
	}

	/**
	 * Whether the translation has a unit of the original without a text
	 * already, or what a person put in its place. The same line break or
	 * code block can be in there more than once, so they are counted.
	 *
	 * @param Unit   $unit Unit of the original.
	 * @param string $hash Its hash.
	 * @return bool
	 */
	private function is_there( Unit $unit, string $hash ): bool {
		$answer = $this->pairs->target_of( $unit );

		if ( null === $answer || Outline::hash( $this->target, $answer ) !== $hash ) {
			return null !== $answer;
		}

		$count = static fn ( SegmentedContent $content, array $units ): int => count( array_filter( $units, static fn ( Unit $other ): bool => Outline::hash( $content, $other ) === $hash ) );

		return $count( $this->target, $this->theirs ) >= $count( $this->source, $this->ours );
	}

	/**
	 * Whether a unit of the original without a text is in the translation as
	 * part of one that a person changed. In classic text, a shortcode and the
	 * `<!--more-->` right after it are one unit.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function is_part_of_own( Unit $unit ): bool {
		return self::is_part_of( $this->source->fragment( $unit->key ), $this->target, array_filter( $this->theirs, $this->pairs->is_own( ... ) ) );
	}

	/**
	 * Whether markup is among other markup in one of several units.
	 *
	 * @param string           $markup  Markup.
	 * @param SegmentedContent $content The units' content.
	 * @param Unit[]           $units   Units.
	 * @return bool
	 */
	private static function is_part_of( string $markup, SegmentedContent $content, array $units ): bool {
		$markup = trim( $markup );

		foreach ( $units as $unit ) {
			$around = trim( $content->fragment( $unit->key ) );

			if ( $around !== $markup && str_contains( $around, $markup ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a unit of the translation that shows what the original does is
	 * a person's: it is one of its widest without a text, and the original
	 * had none like it.
	 *
	 * @param Unit $existing Unit of the translation.
	 * @return bool
	 */
	private function is_own( Unit $existing ): bool {
		return array() !== $this->target->segments_within( $existing )
			|| ( in_array( $existing, $this->theirs, true ) && ! in_array( Outline::hash( $this->target, $existing ), array_column( $this->before->textless, 'hash' ), true ) );
	}

	/**
	 * Leave out the units that are the same and stand where they stood, and
	 * note beside which of those in the same place each of the others stands.
	 *
	 * @param array[] $now  Units now.
	 * @param array[] $then Units before.
	 * @phpstan-param list<array{hash:string,name:string,after:int,depth:int,unit:Unit}> $now
	 * @phpstan-param list<array{hash:string,name:string,after:int,depth:int}> $then
	 * @return array{0:list<array{hash:string,name:string,after:int,depth:int,beside:string,unit:Unit}>,1:list<array{hash:string,name:string,after:int,depth:int,beside:string}>}
	 */
	private static function without_unchanged( array $now, array $then ): array {
		$places = array();
		$same   = array();

		foreach ( $then as $index => $old ) {
			$places[ $old['after'] . ' ' . $old['depth'] ][ $old['hash'] ][] = $index;
		}

		foreach ( $now as $index => $new ) {
			$place = $new['after'] . ' ' . $new['depth'];

			if ( ! empty( $places[ $place ][ $new['hash'] ] ) ) {
				$same[ $place ][ $index ] = array_shift( $places[ $place ][ $new['hash'] ] );
			}
		}

		$kept = array();

		foreach ( $same as $indexes ) {
			$run   = array_flip( Rehearsal::longest_run( array_values( $indexes ) ) );
			$kept += array_filter( $indexes, static fn ( int $index ): bool => isset( $run[ $index ] ) );
		}

		$ours   = array();
		$theirs = array();

		foreach ( self::beside( $now, $kept ) as $index => $beside ) {
			$ours[] = $now[ $index ] + array( 'beside' => $beside );
		}

		foreach ( self::beside( $then, array_combine( $kept, $kept ) ) as $index => $beside ) {
			$theirs[] = $then[ $index ] + array( 'beside' => $beside );
		}

		return array( $ours, $theirs );
	}

	/**
	 * For each unit that is not kept, by its index, the number of the kept
	 * one before it in the same place, empty for none.
	 *
	 * @param array[]        $units Units.
	 * @phpstan-param list<array{hash:string,name:string,after:int,depth:int,unit?:Unit}> $units
	 * @param array<int,int> $kept  The number of each kept one among the units before, by its index.
	 * @return array<int,string>
	 */
	private static function beside( array $units, array $kept ): array {
		$left = array();
		$last = array();

		foreach ( $units as $index => $unit ) {
			$place = $unit['after'] . ' ' . $unit['depth'];

			if ( isset( $kept[ $index ] ) ) {
				$last[ $place ] = (string) $kept[ $index ];
			} else {
				$left[ $index ] = $last[ $place ] ?? '';
			}
		}

		return $left;
	}

	/**
	 * Pair the units of two lists that have the same values, in order.
	 *
	 * @param array[]  $now  Units now.
	 * @param array[]  $then Units before.
	 * @param string[] $same Names of the values.
	 * @phpstan-param list<array{hash:string,name:string,after:int,depth:int,beside:string,unit:Unit}> $now
	 * @phpstan-param list<array{hash:string,name:string,after:int,depth:int,beside:string}> $then
	 * @phpstan-param list<string> $same
	 * @return array{pairs:list<array{0:array{hash:string,name:string,after:int,depth:int,beside:string,unit:Unit},1:array{hash:string,name:string,after:int,depth:int,beside:string}}>,left:array{0:list<array{hash:string,name:string,after:int,depth:int,beside:string,unit:Unit}>,1:list<array{hash:string,name:string,after:int,depth:int,beside:string}>}}
	 */
	private static function without_pairs( array $now, array $then, array $same ): array {
		$pairs = array();
		$left  = array();
		$sign  = static fn ( array $unit ): string => implode( "\0", array_map( static fn ( string $name ): string => (string) $unit[ $name ], $same ) );
		$signs = array_map( $sign, $then );

		foreach ( $now as $unit ) {
			$index = array_search( $sign( $unit ), $signs, true );

			if ( false === $index ) {
				$left[] = $unit;
				continue;
			}

			$pairs[] = array( $unit, $then[ $index ] );
			unset( $then[ $index ], $signs[ $index ] );
		}

		return array(
			'pairs' => $pairs,
			'left'  => array( $left, array_values( $then ) ),
		);
	}
}
