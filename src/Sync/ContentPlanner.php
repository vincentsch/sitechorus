<?php
/**
 * Plans the changes to a translation's content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Plans the unit operations that carry the structure of an original into
 * its translation: what is new, what moved and what is gone.
 *
 * `UnitPairs` says which unit of the translation answers which one of the
 * original; everything here follows from that:
 *
 * - A new part whose unit has an answer rebuilds that unit from the
 *   original (a new table cell, a paragraph written anew), keeping its
 *   other texts. The translation keeps the old one until the new text is
 *   there.
 * - Any other new unit is inserted after the unit that answers the one
 *   before it, or with the units around it that are new too.
 * - A moved unit keeps its translation and moves after the unit answering
 *   the one before it; into another container it is inserted there and
 *   taken from its old place.
 * - A unit whose parts are all gone is removed, with the units around it
 *   that hold nothing else, unless it answers a unit of the original.
 * - What finds no place (a new column of a Markdown table, a list added to
 *   a list item) rebuilds the smallest list, quote or table around it.
 * - A list, quote or group that became two is split the same way: its
 *   second half is inserted with the texts the translation has for it.
 * - A video or gallery without a text of its own that stood in one part
 *   with a text, and stands alone now, is inserted beside the new text.
 *
 * Then the plan is tried out (`Rehearsal`). Where a page was laid out anew
 * and a part would stand in the wrong place, twice or not at all, the
 * smallest unit around it that has an answer is rebuilt from the original
 * with the translation's texts, and all of the content if nothing smaller
 * does.
 *
 * A translation in another format than its original gets nothing of the
 * original's markup: one block in classic text makes WordPress read all of
 * it as blocks, and Markdown stays as it is in a LiveCanvas page. When the
 * original moved on to a richer format, such as a classic post converted to
 * blocks, all of the content is rebuilt in that format
 * (`ContentFormat::is_richer_than()`); a translation someone built in a richer one
 * than its original's keeps it, and what needs new markup stays outstanding.
 *
 * What cannot be done without losing something of the translation stays
 * outstanding: a text or an image a person added is never overwritten.
 *
 * What the original changed around its texts is carried over last, where
 * the translation still has it as it was (`MarkupChanges`): code blocks,
 * images and other units without a text are written over, inserted, moved
 * and removed, and the markup around texts that stay is written anew.
 *
 * @phpstan-import-type Change from MarkupChanges
 */
final class ContentPlanner {

	/**
	 * Units rebuilt from the original when something inside them finds no
	 * place of its own.
	 */
	private const REBUILT = array( 'list', 'list_item', 'quote', 'table', 'table_row', 'core/list', 'core/list-item', 'core/quote', 'core/table' );

	/**
	 * How often a plan is tried out before all of the content is rebuilt.
	 */
	private const REHEARSALS = 12;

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
	 * Which units answer each other.
	 *
	 * @var UnitPairs
	 */
	private readonly UnitPairs $pairs;

	/**
	 * Tries the draft out as it is at that moment.
	 *
	 * @var Rehearsal
	 */
	private readonly Rehearsal $rehearsal;

	/**
	 * Parts that can be written anew where they stand.
	 *
	 * @var Rewriting
	 */
	private readonly Rewriting $rewriting;

	/**
	 * Whether the translation is in another format than the original, so
	 * the original's markup cannot go into it piece by piece.
	 *
	 * @var bool
	 */
	private readonly bool $is_foreign;

	/**
	 * Moving parts whose place an operation settles.
	 *
	 * @var array<string,true>
	 */
	private array $settled = array();

	/**
	 * Where units of the original are inserted, by unit key.
	 *
	 * @var array<string,array{after:?string,container:string}>
	 */
	private array $inserted_at = array();

	/**
	 * The operations on each unit of the translation, by unit key.
	 *
	 * @var array<string,list<string>>
	 */
	private array $touched = array();

	/**
	 * Create the planner for one draft.
	 *
	 * @param PlanDraft $draft Draft to plan on.
	 */
	public function __construct( private readonly PlanDraft $draft ) {
		$this->source     = $draft->source->content();
		$this->target     = $draft->target->content();
		$this->is_foreign = $draft->source->format !== $draft->target->format;
		$this->pairs      = new UnitPairs( $this->source, $this->target, $draft->kept(), $draft->moving, $draft->new, $draft->removing, $draft->state->baseline?->markup, MarkupChanges::entries( $draft->state ) );
		$this->rehearsal  = new Rehearsal( $draft, $this->pairs );
		$this->rewriting  = new Rewriting( $draft, $this->pairs );
	}

	/**
	 * Plan the content. A plan by which the translation would lose something
	 * is not carried out (`Rehearsal::losses()`): the next one leaves out
	 * what the original changed around its texts, or the places of new and
	 * moved texts, and when none is left the translation stays as it is. So
	 * does one that a plan would write over with itself. The texts are not
	 * held back for a block that would name another image than it shows.
	 *
	 * @param bool $markup Whether what the original changed around its texts is carried over too.
	 */
	public function plan( bool $markup = false ): void {
		$outline  = $markup && ! $this->is_foreign && ! $this->draft->state->adapted ? $this->draft->state->outline() : null;
		$changes  = null === $outline ? null : new MarkupChanges( $this->draft, $this->pairs, $outline );
		$textless = null !== $changes && MarkupChanges::are_in( $this->draft->state ) ? $changes->textless() : null;
		$nothing  = $this->snapshot();

		foreach ( $textless ?? array() as $change ) {
			if ( MarkupChanges::CHANGED === $change['change'] && null !== $change['source'] && null !== $change['target'] ) {
				$this->pairs->pair( $change['source'], $change['target'] );
			}
		}

		$tries = null === $textless ? array( array( true, false, true ), array( true, false, false ) ) : array( array( true, true, true ), array( true, false, true ), array( true, true, false ), array( true, false, false ), array( false, true, true ) );

		foreach ( $tries as list( $with_texts, $with_markup, $exact ) ) {
			if ( $with_texts ) {
				$this->plan_texts();
			}

			if ( null !== $changes ) {
				$this->plan_around( $changes, $outline, $with_markup ? $textless : null );
			}

			$this->keep_waiting();

			if ( $this->draft->translate === $nothing[0]->translate && $this->draft->operations !== $nothing[0]->operations && $this->rehearsal->changes_nothing() ) {
				break;
			}

			$losses = $this->rehearsal->losses( $this->rehearsal->content(), true );

			if ( array() === ( $exact ? $losses : Rehearsal::without_images( $losses ) ) ) {
				if ( null !== $changes && $with_markup ) {
					$this->note_carried( array_merge( $textless ?? array(), $changes->frames() ) );
				}

				$this->finish();
				return;
			}

			$this->go_back( $nothing );
		}//end foreach

		$this->go_back( $nothing );
		$this->finish();
	}

	/**
	 * Plan the texts: new and moved ones, those that go, and those whose
	 * markup changed with them.
	 */
	private function plan_texts(): void {
		$this->plan_removals();
		$this->split_units();
		$this->plan_placements();
		$this->plan_reformatted();
		$this->plan_rebuilds();
		$this->plan_media();
		$this->put_right();
	}

	/**
	 * Plan what is around the texts.
	 *
	 * @param MarkupChanges $changes  What the original changed.
	 * @param Outline       $outline  The original's outline when the translation was last updated.
	 * @param array[]|null  $textless What it changed without a text, null when none of its changes is carried over.
	 * @phpstan-param list<Change>|null $textless
	 */
	private function plan_around( MarkupChanges $changes, Outline $outline, ?array $textless ): void {
		if ( null !== $textless ) {
			$this->plan_markup( $changes, $textless );
		}

		if ( array() !== $outline->textless ) {
			$this->safely( fn () => $this->plan_followers( $changes ) );
		}

		if ( ! $this->is_rebuilt() && array() !== $this->draft->operations ) {
			$this->safely( $this->remove_doubled( ... ) );
		}

		$this->safely( fn () => $this->follow_exactly( $outline, null !== $textless ) );
	}

	/**
	 * Note what the plan takes out and what finds no place.
	 */
	private function finish(): void {
		foreach ( $this->draft->removals as $part ) {
			if ( 'content' === $part->field && isset( $this->draft->covered[ (string) $part->target ] ) ) {
				// The unit it was in is rebuilt, or goes elsewhere without it.
				$this->draft->taken_out[ $part->decision_key() ] = true;
			}
		}

		foreach ( array() === $this->draft->removals ? array() : $this->rehearsal->staying() as $part ) {
			unset( $this->draft->taken_out[ $part->decision_key() ] );
		}

		$this->draft->unmoved = array_diff_key( $this->draft->moving, $this->settled );
	}

	/**
	 * Plan something, and leave it out when the translation would lose
	 * something by it that it has without it (`Rehearsal::losses()`).
	 *
	 * @param callable():mixed $plan Plans it.
	 */
	private function safely( callable $plan ): void {
		$before = $this->snapshot();
		$losses = $this->rehearsal->losses( $this->rehearsal->content() );

		$plan();

		if ( self::is_worse( $this->rehearsal->losses( $this->rehearsal->content() ), $losses ) ) {
			$this->go_back( $before );
		}
	}

	/**
	 * Whether something would be lost that was not, or more of it.
	 *
	 * @param array<string,int> $losses What would be lost.
	 * @param array<string,int> $before What would have been before.
	 * @return bool
	 */
	private static function is_worse( array $losses, array $before ): bool {
		foreach ( $losses as $what => $count ) {
			if ( $count > ( $before[ $what ] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Leave a text where it is when the original has the same one as another
	 * kind of part now, such as in a Markdown quote, and that finds no place:
	 * the text would be gone from the translation.
	 */
	private function keep_waiting(): void {
		$waiting    = array();
		$kept       = array();
		$operations = $this->draft->operations;

		foreach ( $this->source->segments() as $segment ) {
			if ( Plan::INSERT === ( $this->draft->actions[ $segment->key ] ?? null ) && ! isset( $this->draft->placed[ $segment->key ] ) ) {
				$waiting[ $segment->hash ] = true;
			}
		}

		foreach ( array() === $waiting ? array() : $this->draft->removals as $part ) {
			$segment = 'content' === $part->field && isset( $waiting[ $part->entry->hash ?? '' ] ) ? $this->target->segment( (string) $part->target ) : null;

			if ( null !== $segment ) {
				$kept[] = $segment;
			}
		}

		foreach ( $kept as $segment ) {
			foreach ( $operations as $index => $operation ) {
				if ( 'text' === $operation['op'] && $operation['target'] === $segment->key ) {
					// The text of another part was to go over it.
					unset( $operations[ $index ], $this->draft->placed[ $operation['source'] ], $this->draft->translate[ $operation['source'] ], $this->draft->covered[ $segment->key ] );
					continue;
				}

				$unit = 'remove' === $operation['op'] && empty( $operation['moved'] ) ? $this->target->require_unit( $operation['unit'] ) : null;

				if ( null === $unit || $unit->start > $segment->start || $unit->end < $segment->end ) {
					continue;
				}

				unset( $operations[ $index ] );

				foreach ( $this->target->segments_within( $unit ) as $inside ) {
					unset( $this->draft->covered[ $inside->key ] );
				}

				foreach ( $this->draft->removals as $part ) {
					$removed = $this->target->segment( (string) $part->target );

					if ( 'content' === $part->field && null !== $removed && $removed->start >= $unit->start && $removed->end <= $unit->end ) {
						unset( $this->draft->taken_out[ $part->decision_key() ] );
					}
				}
			}//end foreach
		}//end foreach

		$this->draft->operations = array_values( $operations );
	}

	/**
	 * Plan what the original changed around its texts, where the translation
	 * still has it as it was: nothing of it is translated. When it does not
	 * come out right, or the content comes out as it would without it, the
	 * plan stays as it was.
	 *
	 * @param MarkupChanges $changes  What the original changed.
	 * @param array[]       $textless What it changed without a text.
	 * @phpstan-param list<Change> $textless
	 */
	private function plan_markup( MarkupChanges $changes, array $textless ): void {
		if ( $this->is_rebuilt() ) {
			return;
		}

		$without = $this->rehearsal->content();
		$before  = $this->snapshot();
		$failed  = array();

		$regrouped = $this->plan_regrouped( $changes, $this->rehearsal->is_rearranged(), $failed );

		if ( ! $this->is_rebuilt() ) {
			$this->plan_parts_of( $changes, $textless, fn ( array $some ) => $this->plan_textless( $some, $failed ) );
			$this->plan_parts_of( $changes, $changes->frames(), fn ( array $some ) => $this->plan_frames( $some, $regrouped ) );
		}

		if ( array() === $this->draft->markup || $this->rehearsal->content() === $without ) {
			$this->go_back( $before );
		}
	}

	/**
	 * Plan changes together, or in halves when they do not come out right
	 * together, so one of them does not keep the others back.
	 *
	 * @param MarkupChanges                $changes What the original changed.
	 * @param array[]                      $some    Those to plan.
	 * @phpstan-param list<Change> $some
	 * @param callable(list<Change>):mixed $plan    Plans them.
	 */
	private function plan_parts_of( MarkupChanges $changes, array $some, callable $plan ): void {
		$try = static function () use ( $some, $plan ): bool {
			$plan( $some );

			return true;
		};

		if ( array() === $some || $this->try_out( $changes, $try ) || 1 === count( $some ) ) {
			return;
		}

		foreach ( array_chunk( $some, max( 1, intdiv( count( $some ) + 1, 2 ) ) ) as $half ) {
			$this->plan_parts_of( $changes, $half, $plan );
		}
	}

	/**
	 * Remove a unit without a text that stands at its old place too once the
	 * plan has put it elsewhere, such as into a quote with the text beside it.
	 */
	private function remove_doubled(): void {
		$goes = fn ( Unit $existing ): bool => null === $this->pairs->source_of( $existing ) && ! $this->is_touched( $this->touched, $existing );

		foreach ( $this->rehearsal->inventory()->doubled( $goes ) as $existing ) {
			$this->remove_textless( $existing );
		}
	}

	/**
	 * Rebuild all of the content when nobody changed the translation's
	 * markup and it would still not come out with the original's: nothing of
	 * the translation is lost by that.
	 *
	 * @param Outline $before  The original's outline when the translation was last updated.
	 * @param bool    $changed Whether the original changed its markup since.
	 */
	private function follow_exactly( Outline $before, bool $changed ): void {
		if ( $this->is_rebuilt() || ( ! $changed && array() === array_diff( array_column( $this->draft->operations, 'op' ), array( 'text', 'field', 'clear' ) ) ) ) {
			return;
		}

		$entries = MarkupChanges::entries( $this->draft->state );
		$entries = array_map( static fn ( string $key ): int => $entries[ $key ] ?? 0, $this->draft->source_for );

		if ( $this->rehearsal->is_rearranged() || ! $before->is_kept_in( Outline::of( $this->target, array_filter( $entries ) ) ) || $this->rehearsal->comes_out_alike() ) {
			return;
		}

		if ( $this->rebuild_all() && $changed && array() === $this->draft->markup ) {
			$this->note( MarkupChanges::CHANGED, null, null );
		}
	}

	/**
	 * What is planned so far.
	 *
	 * @return array{0:PlanDraft,1:array<string,list<string>>,2:array<string,true>,3:array<string,array{after:?string,container:string}>}
	 */
	private function snapshot(): array {
		return array( clone $this->draft, $this->touched, $this->settled, $this->inserted_at );
	}

	/**
	 * Go back to what was planned before.
	 *
	 * @param array{0:PlanDraft,1:array<string,list<string>>,2:array<string,true>,3:array<string,array{after:?string,container:string}>} $before The plan then.
	 */
	private function go_back( array $before ): void {
		list( $draft, $this->touched, $this->settled, $this->inserted_at ) = $before;
		$this->draft->restore( $draft );
	}

	/**
	 * Whether all of the content is rebuilt.
	 *
	 * @phpstan-impure
	 * @return bool
	 */
	private function is_rebuilt(): bool {
		return in_array( 'rebuild', array_column( $this->draft->operations, 'op' ), true );
	}

	/**
	 * Follow the original where parts have a new section or group around them,
	 * or no longer have theirs: rebuild what is around them, or put only them
	 * into the new one or out of the old one when a rebuild would lose
	 * something of the translation.
	 *
	 * @param MarkupChanges $changes    What the original changed.
	 * @param bool          $rearranged Whether the translation has its parts in an order of its own.
	 * @param Unit[]        $failed     The new ones that could not be put around their parts; filled here.
	 * @return bool Whether all of them could be.
	 */
	private function plan_regrouped( MarkupChanges $changes, bool $rearranged, array &$failed ): bool {
		list( $new, $gone ) = $changes->regrouped();

		if ( $rearranged ) {
			$failed = $new;

			return array() === $new && array() === $gone;
		}

		$all = true;

		foreach ( $new as $unit ) {
			if ( ! $this->holds_kept( $unit ) || $this->is_written( $unit ) ) {
				continue;
			}

			$tried  = array();
			$placed = $this->try_out( $changes, fn (): bool => $this->rebuild_around( $unit, $tried ) || $this->rebuild_all() )
				|| $this->try_out(
					$changes,
					function () use ( $unit ): bool {
						$this->plan_new_unit( $unit );

						return $this->is_written( $unit );
					}
				);
			$all    = $all && $placed;

			if ( $placed ) {
				$this->note( MarkupChanges::ADDED, $unit, null );
			} else {
				$failed[] = $unit;
			}
		}//end foreach

		foreach ( $gone as $existing ) {
			if ( $this->is_rebuilt() || $this->is_touched( $this->touched, $existing ) || $this->all_removed( $existing ) ) {
				continue;
			}

			$placed = $this->try_out( $changes, fn (): bool => $this->rebuild_outside( $existing ) ) || $this->try_out( $changes, fn (): bool => $this->empty_out( $existing, $gone ) );
			$all    = $all && $placed;

			if ( $placed ) {
				$this->note( MarkupChanges::REMOVED, null, $existing );
			}
		}

		return $all;
	}

	/**
	 * Plan something about sections and groups, unless it does not come out
	 * right: something would stand in the wrong place, be gone or there
	 * twice, or be back although a person removed it.
	 *
	 * @param MarkupChanges   $changes What the original changed.
	 * @param callable():bool $plan    Plans it and returns whether it could.
	 * @return bool Whether it is planned.
	 */
	private function try_out( MarkupChanges $changes, callable $plan ): bool {
		$before = $this->snapshot();
		$was    = $this->rehearsal->content();
		$wrong  = count( $this->rehearsal->misplaced( $was ) );
		$losses = $this->rehearsal->losses( $was );

		if ( $plan() ) {
			$content = $this->rehearsal->content();

			if ( null !== $content && count( $this->rehearsal->misplaced( $content ) ) <= $wrong && ! self::is_worse( $this->rehearsal->losses( $content ), $losses ) ) {
				return true;
			}
		}

		$this->go_back( $before );

		return false;
	}

	/**
	 * Rebuild the unit around a section or group that the original no longer
	 * has, or all of the content.
	 *
	 * @param Unit $existing The section or group in the translation.
	 * @return bool Whether it is rebuilt.
	 */
	private function rebuild_outside( Unit $existing ): bool {
		$outer = $this->target->enclosing_unit( $existing->key );

		while ( null !== $outer && null === $this->pairs->source_of( $outer ) ) {
			$outer = $this->target->enclosing_unit( $outer->key );
		}

		$unit  = null === $outer ? null : $this->pairs->source_of( $outer );
		$tried = array();

		return ( null !== $unit && ( $this->is_written( $unit ) || $this->rebuild_around( $unit, $tried ) ) ) || $this->rebuild_all();
	}

	/**
	 * Move what is in a section or group of the translation out of it, where
	 * the original no longer has one.
	 *
	 * @param Unit   $existing The section or group.
	 * @param Unit[] $gone     All that the original no longer has.
	 * @return bool Whether it is gone.
	 */
	private function empty_out( Unit $existing, array $gone ): bool {
		foreach ( $this->target->inner_units( $existing->key ) as $inner ) {
			$unit = $this->pairs->source_of( $inner );

			if ( null !== $unit ) {
				$this->plan_move( $unit );
			} elseif ( ! in_array( $inner, $gone, true ) || ! $this->empty_out( $inner, $gone ) ) {
				return false;
			}
		}

		if ( $this->is_gone( $existing ) ) {
			return true;
		}

		foreach ( $this->target->inner_units( $existing->key ) as $inner ) {
			if ( ! in_array( 'remove', $this->touched[ $inner->key ] ?? array(), true ) ) {
				return false;
			}
		}

		$this->operate(
			array(
				'op'       => 'remove',
				'unit'     => $existing->key,
				'textless' => true,
			)
		);

		return true;
	}

	/**
	 * Replace, insert, move and remove units without a text, such as a code
	 * block, an image or a form.
	 *
	 * @param array[] $changes What the original changed.
	 * @phpstan-param list<Change> $changes
	 * @param Unit[]  $failed  New sections and groups of the original that the translation does not get.
	 */
	private function plan_textless( array $changes, array $failed ): void {
		foreach ( $changes as $change ) {
			$unit     = $change['source'];
			$existing = $change['target'];

			foreach ( $failed as $around ) {
				if ( null !== $unit && $unit->start >= $around->start && $unit->end <= $around->end ) {
					// Its place is in there.
					continue 2;
				}
			}

			if ( null !== $unit && null !== $existing && $this->is_gone( $existing ) ) {
				// It goes with the section it was in, so it is inserted.
				$existing = null;
			}

			if ( ( null !== $unit && $this->is_written( $unit ) ) || ( null !== $existing && $this->is_touched( $this->touched, $existing ) ) ) {
				continue;
			}

			if ( null !== $unit && null !== $existing && MarkupChanges::CHANGED === $change['change'] ) {
				if ( $unit->prefix !== $existing->prefix || $unit->tight !== $existing->tight || ! $this->is_in_a_block_alike( $unit, $existing ) ) {
					continue;
				}

				$this->operate(
					array(
						'op'       => 'replace',
						'unit'     => $existing->key,
						'source'   => $unit->key,
						'fill'     => array(),
						'textless' => true,
					)
				);
				$this->inserted_at[ $unit->key ] = array(
					'after'     => $existing->key,
					'container' => $existing->container,
				);
			} elseif ( null !== $unit ) {
				$place = $this->placement( $unit, $existing );

				if ( null === $place ) {
					$this->replace_emptied( $unit );
					continue;
				}

				$insert = array(
					'op'        => 'insert',
					'source'    => $unit->key,
					'after'     => $place['after'],
					'container' => $place['container'],
					'fill'      => array(),
					'textless'  => true,
				);
				array_splice( $this->draft->operations, $this->index_for( $unit, $place ), 0, array( $this->without_unwanted( $insert ) ) );
				$this->inserted_at[ $unit->key ] = $place;
			}//end if

			if ( null !== $existing && MarkupChanges::CHANGED !== $change['change'] ) {
				$this->remove_textless( $existing );
			}

			$this->note( $change['change'], $unit, $existing );
		}//end foreach

		$this->plan_image_settings();
	}

	/**
	 * Whether what belongs to a block's own markup, such as the image of a
	 * Media & Text block, is in a block of the same kind in both versions.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing Unit of the translation.
	 * @return bool
	 */
	private function is_in_a_block_alike( Unit $unit, Unit $existing ): bool {
		$block = 'block' === $unit->kind ? null : $this->source->enclosing_unit( $unit->key );
		$other = 'block' === $existing->kind ? null : $this->target->enclosing_unit( $existing->key );

		return ( 'block' === $block?->kind ? $block->name : '' ) === ( 'block' === $other?->kind ? $other->name : '' );
	}

	/**
	 * Move units without a text, such as a code block, along with the texts
	 * they stand between, when those move, are replaced elsewhere or go.
	 *
	 * @param MarkupChanges $changes What the original changed.
	 */
	private function plan_followers( MarkupChanges $changes ): void {
		$units   = array();
		$written = array();

		if ( array() === $this->draft->operations || $this->is_rebuilt() || $this->rehearsal->is_rearranged() ) {
			return;
		}

		foreach ( $this->draft->operations as $operation ) {
			if ( 'replace' === $operation['op'] ) {
				$written[ $operation['source'] ] = $this->target->unit( $operation['unit'] );
			}
		}

		foreach ( $changes->answered() as list( $unit, $existing ) ) {
			$existing = $written[ $unit->key ] ?? ( $this->is_written( $unit ) ? null : $existing );

			if ( null !== $existing && ! $this->is_touched( $this->touched, $existing, 'replace' ) ) {
				$units[] = array( $unit, $existing );
			}
		}

		$wrong  = count( $this->rehearsal->misplaced() );
		$before = array( clone $this->draft, $this->touched );

		foreach ( $this->rehearsal->strayed( $units ) as list( $unit, $existing ) ) {
			$place = $this->placement( $unit, $existing );

			if ( null === $place || $place['container'] !== $existing->container ) {
				continue;
			}

			$move = array(
				'op'       => 'move',
				'unit'     => $existing->key,
				'after'    => $place['after'],
				'textless' => true,
			);
			array_splice( $this->draft->operations, $this->index_for( $unit, $place ), 0, array( $move ) );
			$this->touched[ $existing->key ][] = 'move';
		}

		if ( null === $this->rehearsal->content() || count( $this->rehearsal->misplaced() ) > $wrong ) {
			list( $draft, $this->touched ) = $before;
			$this->draft->restore( $draft );
		}
	}

	/**
	 * Write the unit around one without a text, such as a quote that holds
	 * only an image now, over the translation's when nothing in that stays.
	 *
	 * @param Unit $unit Unit of the original.
	 */
	private function replace_emptied( Unit $unit ): void {
		$around   = $this->source->enclosing_unit( $unit->key );
		$existing = null === $around ? null : $this->pairs->target_of( $around );

		if ( null === $around || null === $existing || array() !== $this->source->segments_within( $around ) || $around->prefix !== $existing->prefix || ! $this->all_removed( $existing ) || $this->is_touched( $this->touched, $existing ) ) {
			return;
		}

		$this->draft->operations = array_values( array_filter( $this->draft->operations, fn ( array $operation ): bool => ! $this->is_within( $operation, $existing ) ) );
		$this->cover( $existing );
		$this->operate(
			array(
				'op'       => 'replace',
				'unit'     => $existing->key,
				'source'   => $around->key,
				'fill'     => array(),
				'textless' => true,
			)
		);
		$this->note( MarkupChanges::ADDED, $unit, null );
	}

	/**
	 * Whether a unit is removed or written anew, or one around it.
	 *
	 * @param Unit $existing Unit of the translation.
	 * @return bool
	 */
	private function is_gone( Unit $existing ): bool {
		for ( $around = $existing; null !== $around; $around = $this->target->enclosing_unit( $around->key ) ) {
			if ( array() !== array_intersect( array( 'remove', 'replace' ), $this->touched[ $around->key ] ?? array() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove a unit without a text, with the units around it that hold
	 * nothing else any more and that the original does not have.
	 *
	 * @param Unit $existing Unit of the translation.
	 */
	private function remove_textless( Unit $existing ): void {
		$outer = $this->target->enclosing_unit( $existing->key );

		while ( null !== $outer && null === $this->pairs->source_of( $outer ) && $this->all_removed( $outer ) ) {
			foreach ( $this->target->inner_units( $outer->key ) as $inner ) {
				if ( $inner->key !== $existing->key && ! in_array( 'remove', $this->touched[ $inner->key ] ?? array(), true ) ) {
					break 2;
				}
			}

			$existing = $outer;
			$outer    = $this->target->enclosing_unit( $existing->key );
		}

		$this->draft->operations = array_values( array_filter( $this->draft->operations, fn ( array $operation ): bool => 'remove' !== $operation['op'] || ! empty( $operation['moved'] ) || ! $this->is_within( $operation, $existing ) ) );
		$this->operate(
			array(
				'op'       => 'remove',
				'unit'     => $existing->key,
				'textless' => true,
			)
		);
	}

	/**
	 * Write the original's markup around the texts and units inside a unit.
	 *
	 * @param array[] $changes   What the original changed.
	 * @phpstan-param list<Change> $changes
	 * @param bool    $regrouped Whether every new or removed section is; else it is not known which one the others answer.
	 */
	private function plan_frames( array $changes, bool $regrouped ): void {
		foreach ( $changes as $change ) {
			$unit     = $change['source'];
			$existing = $change['target'];

			if ( null === $unit || null === $existing || ( ! $regrouped && array() === $unit->segments ) || $this->is_written( $unit ) || $this->is_touched( $this->touched, $existing, 'move' ) ) {
				continue;
			}

			$gaps = $this->gaps( $unit, $existing );

			if ( null !== $gaps ) {
				$settings = self::image_settings( $existing, $unit );

				if ( in_array( 0, array_column( $gaps, 1 ), true ) ) {
					// They are in the first piece.
					$this->draft->operations = array_values( array_filter( $this->draft->operations, static fn ( array $operation ): bool => $operation !== $settings ) );
				}

				$this->operate(
					array(
						'op'     => 'frame',
						'unit'   => $existing->key,
						'source' => $unit->key,
						'gaps'   => $gaps,
					)
				);
			} elseif ( ! $this->rebuild( $unit, $existing ) ) {
				continue;
			}

			$this->note( $change['change'], $unit, $existing );
		}//end foreach

		$this->plan_image_settings();
	}

	/**
	 * Where a block gets the original's image and keeps its own markup
	 * around it, let its settings name that image too.
	 */
	private function plan_image_settings(): void {
		foreach ( $this->draft->operations as $operation ) {
			// One that a person put there goes along with what the settings say.
			$is_own   = isset( $operation['source'], $operation['units'][ $operation['source'] ] );
			$existing = ! $is_own && in_array( $operation['op'], array( 'replace', 'frame' ), true ) ? $this->target->require_unit( $operation['unit'] ) : null;
			$block    = null === $existing || 'block' === $existing->kind ? null : $this->target->enclosing_unit( $existing->key );
			$around   = 'block' !== $block?->kind ? null : $this->source->enclosing_unit( $operation['source'] );

			if ( null === $block || $around?->name !== $block->name || $this->is_touched( $this->touched, $block, 'move' ) ) {
				continue;
			}

			$markup  = $this->target->fragment( $block->key );
			$opening = ImageSettings::from( $markup, $this->source->fragment( $around->key ) );

			$settings = self::image_settings( $block, $around );

			if ( null !== $opening && ! str_starts_with( $markup, $opening ) && ! in_array( $settings, $this->draft->operations, true ) && ! $this->is_named_anew( $block ) ) {
				$this->operate( $settings );
			}
		}//end foreach
	}

	/**
	 * The operation that lets a block's settings name the original's image.
	 *
	 * @param Unit $block  The translation's block.
	 * @param Unit $source The original's.
	 * @return array{op:string,unit:string,source:string,gaps:array{}}
	 */
	private static function image_settings( Unit $block, Unit $source ): array {
		return array(
			'op'     => 'frame',
			'unit'   => $block->key,
			'source' => $source->key,
			'gaps'   => array(),
		);
	}

	/**
	 * Whether the comment that begins a block is written with the original's markup.
	 *
	 * @param Unit $block The translation's block.
	 * @return bool
	 */
	private function is_named_anew( Unit $block ): bool {
		return array() !== array_filter( $this->draft->operations, static fn ( array $operation ): bool => 'frame' === $operation['op'] && $operation['unit'] === $block->key && in_array( 0, array_column( $operation['gaps'], 1 ), true ) );
	}

	/**
	 * Which pieces of the original's markup around the texts and units
	 * inside a unit go over which of the translation's, or null when they
	 * cannot be told apart.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The unit that answers it.
	 * @return list<array{0:int,1:int}>|null
	 */
	private function gaps( Unit $unit, Unit $existing ): ?array {
		$ours   = $this->source->gaps( $unit );
		$theirs = $this->target->gaps( $existing );
		$start  = $this->is_filled_at_start( $existing->key ) ? $this->target->container_start( $existing->key ) : null;
		$alike  = count( $ours['places'] ) === count( $theirs['places'] );
		$gaps   = array();

		foreach ( $alike ? $ours['places'] : array() as $index => $place ) {
			$alike = $alike && $this->answers( $place, $theirs['places'][ $index ] );
		}

		foreach ( $ours['gaps'] as $index => $gap ) {
			$other = $alike ? $index : ( 0 === $index ? 0 : count( $theirs['gaps'] ) - 1 );
			$there = $theirs['gaps'][ $other ];

			if ( ! $alike && 0 !== $index && count( $ours['gaps'] ) - 1 !== $index ) {
				if ( '' !== $gap['markup'] ) {
					return null;
				}
				continue;
			}

			if ( $gap['markup'] === $there['markup'] ) {
				continue;
			}

			// Markup where the translation has none would have no place, one with a tag open at its end would lose its end, and an insertion inside the piece would be lost.
			if ( '' === $there['markup'] || $gap['edges'] !== $there['edges'] || ( null !== $start && $start > $there['start'] && $start < $there['end'] ) || ( '' !== $unit->prefix . $existing->prefix && $unit->prefix !== $existing->prefix ) ) {
				return null;
			}

			if ( 'list_item' === $unit->kind && ContentFormat::Markdown === $this->draft->source->format && str_contains( $this->target->fragment( $existing->key ), "\n" ) ) {
				// Its further lines are indented as far as the mark of the item is wide.
				return null;
			}

			$gaps[] = array( $index, $other );
		}//end foreach

		foreach ( $alike ? array() : array_slice( $theirs['gaps'], 1, -1 ) as $gap ) {
			if ( '' !== $gap['markup'] ) {
				return null;
			}
		}

		return array() === $gaps ? null : $gaps;
	}

	/**
	 * Whether an operation puts something at the start of a container.
	 *
	 * @param string $container Container key.
	 * @return bool
	 */
	private function is_filled_at_start( string $container ): bool {
		foreach ( $this->draft->operations as $operation ) {
			if ( in_array( $operation['op'], array( 'insert', 'move' ), true ) && null === $operation['after'] && ( $operation['container'] ?? $this->target->unit( (string) ( $operation['unit'] ?? '' ) )?->container ) === $container ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a text or unit inside a unit of the translation is the one
	 * inside the original's.
	 *
	 * @param Segment|Unit $place Text or unit of the original.
	 * @param Segment|Unit $other Text or unit of the translation.
	 * @return bool
	 */
	private function answers( Segment|Unit $place, Segment|Unit $other ): bool {
		if ( $place instanceof Segment || $other instanceof Segment ) {
			return $place instanceof Segment && $other instanceof Segment && ( $this->draft->target_for[ $place->key ] ?? null ) === $other->key;
		}

		$answer = $this->pairs->target_of( $place );

		return null === $answer ? null === $this->pairs->source_of( $other ) && $place->name === $other->name : $answer->key === $other->key;
	}

	/**
	 * Whether an operation writes a unit of the original into the translation.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function is_written( Unit $unit ): bool {
		foreach ( $this->draft->operations as $operation ) {
			$written = in_array( $operation['op'], array( 'insert', 'replace' ), true ) ? $this->source->unit( (string) $operation['source'] ) : null;

			if ( null !== $written && $written->start <= $unit->start && $written->end >= $unit->end ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Note what comes along with a unit that is written anew for another
	 * reason, such as an image replaced in a section that moves. What only
	 * moves with it is no news.
	 *
	 * @param array[] $changes What the original changed around its texts.
	 * @phpstan-param list<Change> $changes
	 */
	private function note_carried( array $changes ): void {
		$noted   = array_column( $this->draft->markup, 'source' );
		$rebuilt = $this->is_rebuilt();

		foreach ( $changes as $change ) {
			if ( null !== $change['source'] && MarkupChanges::MOVED !== $change['change'] && ! in_array( $change['source']->key, $noted, true ) && ( $rebuilt || $this->is_written( $change['source'] ) ) ) {
				$this->note( $change['change'], $change['source'], $change['target'] );
			}
		}
	}

	/**
	 * Note what the plan carries over without a text.
	 *
	 * @param string    $change   What happened to it.
	 * @param Unit|null $unit     Unit of the original.
	 * @param Unit|null $existing Unit of the translation.
	 */
	private function note( string $change, ?Unit $unit, ?Unit $existing ): void {
		$content = null === $unit ? $this->target : $this->source;
		$shown   = $unit ?? $existing;

		$this->draft->markup[] = array(
			'change' => $change,
			'what'   => match ( true ) {
				null !== $unit && null !== $existing && array() !== MarkupNames::new_images( $this->source, $unit, $this->target, $existing ) => MarkupChanges::IMAGE,
				null === $shown || array() !== $content->segments_within( $shown ) => MarkupChanges::LAYOUT,
				default => MarkupChanges::kind_of( $content->fragment( $shown->key ) ),
			},
			'source' => $unit?->key,
			'target' => $existing?->key,
		);
	}

	/**
	 * Try the plan out and rebuild what would come out wrong: the smallest
	 * unit around it that can be rebuilt, else all of the content.
	 */
	private function put_right(): void {

		if ( ! $this->has_structure() || $this->rehearsal->is_rearranged() ) {
			return;
		}

		$tried = array();

		for ( $round = 0; $round < self::REHEARSALS; $round++ ) {
			$misplaced = $this->rehearsal->misplaced();

			if ( array() === $misplaced ) {
				return;
			}

			$found = false;

			foreach ( $misplaced as $unit ) {
				if ( null !== $unit && $this->rebuild_around( $unit, $tried ) ) {
					$found = true;
					break;
				}
			}

			if ( ! $found ) {
				break;
			}
		}

		$this->rebuild_all();
	}

	/**
	 * Whether the plan does more to the content than write new texts into
	 * parts the translation has.
	 *
	 * @return bool
	 */
	private function has_structure(): bool {
		foreach ( $this->draft->state->parts as $part ) {
			if ( 'content' === $part->field && ( isset( $this->draft->moving[ $part->key ] ) || Plan::INSERT === $this->draft->actions[ $part->key ] || ( Plan::RETRANSLATE === $this->draft->actions[ $part->key ] && ! $this->draft->fits( $part->key ) ) ) ) {
				return true;
			}
		}

		return in_array( 'content', array_map( static fn ( PartState $part ): string => $part->field, $this->draft->removals ), true );
	}

	/**
	 * Rebuild the smallest unit around a unit, or the unit itself, that the
	 * translation has an answer for and that can be rebuilt.
	 *
	 * @param Unit               $unit  Unit of the original.
	 * @param array<string,true> $tried Units tried before, by key; extended.
	 * @return bool Whether one is rebuilt.
	 */
	private function rebuild_around( Unit $unit, array &$tried ): bool {
		while ( null !== $unit ) {
			$existing = isset( $tried[ $unit->key ] ) ? null : $this->pairs->target_of( $unit );

			$tried[ $unit->key ] = true;

			if ( null !== $existing && $this->rebuild( $unit, $existing ) ) {
				if ( ! $this->has_settled( $unit ) ) {
					$this->plan_move( $unit );
				}

				return true;
			}

			$unit = $this->source->enclosing_unit( $unit->key );
		}

		return false;
	}

	/**
	 * Rebuild all of the content from the original, in place of what was
	 * planned for it, unless that would lose something of the translation.
	 *
	 * @return bool Whether it is rebuilt.
	 */
	private function rebuild_all(): bool {
		$fits  = ! $this->is_foreign || $this->draft->source->format->is_richer_than( $this->draft->target->format );
		$fill  = $fits ? $this->draft->fill( $this->source->segments() ) : null;
		$units = null === $fill ? array() : $this->own_units( null, $fill );

		if ( null === $fill || ! $this->draft->keeps_every_part( $this->target->segments(), $fill ) || $this->pairs->shows_more( null, null, $units ) ) {
			return false;
		}

		$this->draft->operations = array_values( array_filter( $this->draft->operations, static fn ( array $operation ): bool => in_array( $operation['op'], array( 'field', 'clear' ), true ) ) );
		$this->operate(
			array(
				'op'    => 'rebuild',
				'fill'  => $fill,
				'units' => $units,
			)
		);

		$this->draft->carry_out( $fill );
		$this->settle( $this->source->segments() );

		foreach ( $this->target->segments() as $segment ) {
			$this->draft->covered[ $segment->key ] = true;
		}

		return true;
	}

	/**
	 * Plan the removal of the units of removed parts. A unit is removed when
	 * every part in it goes, together with units around it that would be
	 * left empty; a unit that keeps other parts, or answers a unit of the
	 * original, is rebuilt from there.
	 */
	private function plan_removals(): void {
		$units  = array();
		$images = array();

		foreach ( $this->draft->removals as $part ) {
			$segment = 'content' === $part->field && null !== $part->target ? $this->target->segment( $part->target ) : null;
			$unit    = null === $segment ? null : $this->target->unit( $segment->unit );

			if ( Unit::KIND_TABLE_HEAD === $unit?->kind ) {
				// It goes only with its table.
				$unit = $this->target->enclosing_unit( $unit->key );
				$unit = null !== $unit && $this->all_removed( $unit ) ? $unit : null;
			}

			if ( null === $unit ) {
				continue;
			}

			if ( $this->all_removed( $unit ) && ! $this->pairs->stays( $unit ) ) {
				$enclosing = $this->target->enclosing_unit( $unit->key );

				while ( null !== $enclosing && $this->all_removed( $enclosing ) && ! $this->pairs->stays( $enclosing ) && ! $this->pairs->holds_added( $enclosing ) ) {
					$unit      = $enclosing;
					$enclosing = $this->target->enclosing_unit( $unit->key );
				}

				$this->draft->taken_out[ $part->decision_key() ] = true;

				if ( $this->is_image_of( $enclosing, $unit ) ) {
					$images[ (string) $part->target ] = $unit;
				} else {
					$units[ $unit->key ] = $unit;
				}
				continue;
			}

			$source = $this->pairs->source_of( $unit );

			// With a new part it is rebuilt for that; one that moved goes once its new version is in its place.
			if ( null !== $source && ! $this->waits( $source ) && ! $this->pairs->is_stray( $source ) ) {
				$this->rewrite( $source, $unit ) || $this->rebuild( $source, $unit );
			} elseif ( null !== $source && $this->pairs->is_stray( $source ) && array() === $this->source->segments_within( $source ) ) {
				$this->rebuild( $source, $unit );
			}
		}//end foreach

		foreach ( $units as $key => $unit ) {
			foreach ( $units as $other ) {
				if ( $other->key !== $key && $this->is_inside( $unit, $other ) ) {
					continue 2;
				}
			}

			$this->operate(
				array(
					'op'   => 'remove',
					'unit' => $key,
				)
			);
			$this->cover( $unit );
		}

		foreach ( $images as $target => $unit ) {
			$this->operate(
				array(
					'op'     => 'empty',
					'unit'   => $unit->key,
					'target' => $target,
				)
			);
			$this->draft->covered[ $target ] = true;
		}
	}

	/**
	 * Whether a unit is the image that a block of the translation names in
	 * its settings, where the block stays for what a person put into it
	 * though the original has none like it any more. Without its image the
	 * block would be invalid.
	 *
	 * @param Unit|null $block The block around the unit.
	 * @param Unit      $unit  The unit.
	 * @return bool
	 */
	private function is_image_of( ?Unit $block, Unit $unit ): bool {
		return null !== $block && null === $this->pairs->source_of( $block ) && ImageSettings::name( $this->target, $unit );
	}

	/**
	 * Find units the original split in two with something new or moved in
	 * between, such as a list with a paragraph in its middle. The
	 * translation still has one; the half without an answer counts as moving,
	 * so it goes to its place instead of staying on the wrong side.
	 */
	private function split_units(): void {
		foreach ( $this->source->units() as $unit ) {
			$other = null === $this->pairs->target_of( $unit ) ? $this->other_half( $unit ) : null;

			if ( null === $other || ! $this->is_apart( $unit, $other ) ) {
				continue;
			}

			foreach ( $this->source->segments_within( $unit ) as $segment ) {
				if ( isset( $this->draft->target_for[ $segment->key ] ) ) {
					$this->draft->moving[ $segment->key ] = true;
				}
			}
		}
	}

	/**
	 * The unit of the original whose answer in the translation holds the kept
	 * parts of a unit without one, or null when it is no half of another.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return Unit|null
	 */
	private function other_half( Unit $unit ): ?Unit {
		$half = null;

		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			$around = $this->kept_unit( $segment );

			if ( null === $around || isset( $this->draft->moving[ $segment->key ] ) ) {
				continue;
			}

			$other = $this->pairs->source_of( $around );

			// Out of the units inside it, such as a list in one of its items.
			while ( null !== $around && ( $around->name !== $unit->name || ( null !== $other && $other->start >= $unit->start && $other->end <= $unit->end ) ) ) {
				$around = $this->target->enclosing_unit( $around->key );
				$other  = null === $around ? null : $this->pairs->source_of( $around );
			}

			if ( null === $other || ( null !== $half && $half !== $other ) ) {
				return null;
			}

			$half = $other;
		}//end foreach

		return $half;
	}

	/**
	 * Whether a part that needs a place stands between two units of the original.
	 *
	 * @param Unit $unit  Unit of the original.
	 * @param Unit $other The other unit.
	 * @return bool
	 */
	private function is_apart( Unit $unit, Unit $other ): bool {
		$from = min( $unit->end, $other->end );
		$to   = max( $unit->start, $other->start );

		foreach ( $this->source->segments() as $segment ) {
			if ( $segment->start >= $from && $segment->end <= $to && ( $this->is_waiting( $segment ) || isset( $this->draft->moving[ $segment->key ] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Plan new and moved parts in the order of the original, so units placed
	 * after the same unit land in that order.
	 */
	private function plan_placements(): void {
		$handled = array();

		foreach ( $this->draft->state->parts as $part ) {
			$unit = 'content' === $part->field && ! isset( $this->draft->placed[ $part->key ] ) ? $this->unit_of( $part->key ) : null;

			if ( null === $unit ) {
				continue;
			}

			if ( Plan::INSERT === $this->draft->actions[ $part->key ] ) {
				$this->plan_insert( $unit );
			} elseif ( isset( $this->draft->moving[ $part->key ] ) && ! isset( $this->settled[ $part->key ] ) ) {
				$unit = $this->moving_unit( $unit );

				if ( ! isset( $handled[ $unit->key ] ) ) {
					$handled[ $unit->key ] = true;
					$this->plan_move( $unit );
				}
			}
		}
	}

	/**
	 * The widest unit around a unit that moves as a whole.
	 *
	 * @param Unit $unit Unit of the original with a part that moves.
	 * @return Unit
	 */
	private function moving_unit( Unit $unit ): Unit {
		$enclosing = $this->source->enclosing_unit( $unit->key );

		while ( null !== $enclosing && $this->moves_whole( $enclosing ) ) {
			$unit      = $enclosing;
			$enclosing = $this->source->enclosing_unit( $unit->key );
		}

		return $unit;
	}

	/**
	 * Plan a unit with a new part: rebuild the unit that answers it, or the
	 * widest one around it that is all new too and differs in more than its
	 * texts, unless that would bring back what a person removed there, else
	 * insert it.
	 *
	 * @param Unit $unit Unit of the original.
	 */
	private function plan_insert( Unit $unit ): void {
		$existing  = $this->pairs->target_of( $unit );
		$enclosing = $this->source->enclosing_unit( $unit->key );

		while ( null !== $enclosing && ! $this->holds_kept( $enclosing ) ) {
			$answer = $this->pairs->target_of( $enclosing );

			if ( null !== $answer && ! $this->pairs->is_own( $answer ) && ! $this->pairs->same_frame( $enclosing, $answer ) && ! $this->pairs->brings_back( $enclosing, $answer ) && null !== $this->replacement( $enclosing, $answer ) ) {
				$unit     = $enclosing;
				$existing = $answer;
			}

			$enclosing = $this->source->enclosing_unit( $enclosing->key );
		}

		if ( null === $existing ) {
			$this->plan_new_unit( $unit );
		} elseif ( ! $this->rewrite( $unit, $existing ) ) {
			$this->rebuild( $unit, $existing );
		}
	}

	/**
	 * Write the new texts of a unit over the ones they replace, without
	 * touching anything else in the translation's unit.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The unit that answers it.
	 * @return bool Whether that is all the unit needs.
	 */
	private function rewrite( Unit $unit, Unit $existing ): bool {
		$operations = $this->is_foreign || $this->is_touched( $this->touched, $existing, 'move' ) ? null : $this->rewriting->operations( $unit, $existing );

		foreach ( $operations ?? array() as $operation ) {
			$this->operate( $operation );

			if ( isset( $operation['source'] ) ) {
				$this->draft->placed[ $operation['source'] ]    = true;
				$this->draft->translate[ $operation['source'] ] = true;
			}

			if ( isset( $operation['target'] ) ) {
				$this->draft->covered[ $operation['target'] ] = true;
			}
		}

		return null !== $operations && array() !== $operations;
	}

	/**
	 * Plan a unit the translation has no answer for: it is inserted where it
	 * belongs, or with the units around it that the translation does not have
	 * either. Parts of it that the translation has elsewhere keep their text and
	 * leave their old place.
	 *
	 * @param Unit $unit Unit of the original.
	 */
	private function plan_new_unit( Unit $unit ): void {
		$chosen = $this->pairs->exchanged_for( $unit );

		if ( null !== $chosen ) {
			$this->plan_chosen( $unit, $chosen );
			return;
		}

		$place = $this->is_foreign ? null : $this->placement( $unit, null );

		while ( null === $place ) {
			$enclosing = $this->source->enclosing_unit( $unit->key );

			if ( $this->is_foreign || null === $enclosing || null !== $this->pairs->target_of( $enclosing ) ) {
				return;
			}

			$unit  = $enclosing;
			$place = $this->placement( $unit, null );
		}

		$fill = $this->has_other_columns( $unit ) ? null : $this->draft->fill( $this->source->segments_within( $unit ) );
		$old  = null === $fill ? null : $this->old_units( $unit, $fill, null, $this->touched, $this->draft->covered );

		if ( null !== $fill && null !== $old ) {
			$this->insert( $unit, $place, $fill, $old );
		}
	}

	/**
	 * Plan an image that got another place and other texts in the original,
	 * while the translation shows the one a person chose instead: that one
	 * gets the texts and moves.
	 *
	 * @param Unit $unit   Unit of the original.
	 * @param Unit $chosen The translation's unit with the person's image.
	 */
	private function plan_chosen( Unit $unit, Unit $chosen ): void {
		$place = $this->is_foreign ? null : $this->placement( $unit, $chosen );

		if ( null === $place || $place['container'] !== $chosen->container || ! $this->rewrite( $unit, $chosen ) ) {
			return;
		}

		if ( $this->target->neighbour( $chosen, -1 )?->key !== $place['after'] ) {
			$this->operate(
				array(
					'op'    => 'move',
					'unit'  => $chosen->key,
					'after' => $place['after'],
				)
			);
		}

		$this->inserted_at[ $unit->key ] = array(
			'after'     => $chosen->key,
			'container' => $chosen->container,
		);
	}

	/**
	 * Plan a moved unit: move the unit that answers it after the one
	 * answering the unit before it. A move into another container inserts
	 * it there with its current translations and takes it from its old place.
	 *
	 * @param Unit $unit Unit of the original that moved.
	 */
	private function plan_move( Unit $unit ): void {
		$current = $this->pairs->target_of( $unit );

		if ( null === $current ) {
			$this->plan_new_unit( $unit );
			return;
		}

		$place = Unit::KIND_TABLE_HEAD === $current->kind ? null : $this->placement( $unit, $current );

		if ( null === $place ) {
			$enclosing = $this->source->enclosing_unit( $unit->key );

			if ( null !== $enclosing && null === $this->pairs->target_of( $enclosing ) ) {
				$this->plan_new_unit( $enclosing );
			}

			return;
		}

		$segments = $this->source->segments_within( $unit );

		if ( $place['container'] === $current->container ) {
			$previous = $this->target->neighbour( $current, -1 )?->key;

			// What it already follows may move away itself.
			if ( $previous !== $place['after'] || ( null !== $previous && in_array( 'move', $this->touched[ $previous ] ?? array(), true ) ) ) {
				$this->operate(
					array(
						'op'    => 'move',
						'unit'  => $current->key,
						'after' => $place['after'],
					)
				);
			}

			if ( $this->same_order( $segments, $current ) ) {
				$this->settle( $segments );
				return;
			}

			// Its parts changed their order inside it too.
			$inner = $this->source->inner_units( $unit->key );

			foreach ( $inner as $child ) {
				if ( $this->has_moving( $child ) ) {
					$this->plan_move( $child );
				}
			}

			if ( array() === $inner ) {
				$this->rebuild( $unit, $current );
			}

			return;
		}//end if

		$fill = $this->is_foreign ? null : $this->draft->fill( $segments );
		$old  = null === $fill || ! $this->draft->keeps_every_part( $this->target->segments_within( $current ), $fill ) || $this->pairs->shows_more( $unit, $current, $this->own_units( $unit, $fill ) )
			? null
			: $this->old_units( $unit, $fill, $current, $this->touched, $this->draft->covered, true );

		if ( null !== $fill && null !== $old ) {
			$this->insert( $unit, $place, $fill, $old );
		}
	}

	/**
	 * Plan changed parts whose inline markup changed (a link or bold text
	 * added or removed, or a link address changed in the original). Their new
	 * text cannot be written into the translation's part, whose markup is
	 * the old one, so the translation's unit is rebuilt from the original's.
	 * A part whose unit cannot be rebuilt without losing another part stays
	 * outstanding and is not translated.
	 *
	 * So is a unit whose image the original shows with another text now: a
	 * caption written into it would stand below the wrong image.
	 */
	private function plan_reformatted(): void {
		foreach ( $this->draft->state->parts as $part ) {
			if ( 'content' !== $part->field || Plan::RETRANSLATE !== $this->draft->actions[ $part->key ] || null === $part->target || isset( $this->draft->covered[ $part->target ] ) ) {
				continue;
			}

			$segment = $this->target->segment( $part->target );
			$unit    = null === $segment ? null : $this->target->unit( $segment->unit );
			$source  = $this->unit_of( $part->key );

			if ( null !== $unit && null !== $source && $this->pairs->target_of( $source )?->key === $unit->key && ( ! $this->draft->fits( $part->key ) || $this->pairs->shows_another( $source, $unit ) ) ) {
				$this->rebuild( $source, $unit );
			}
		}
	}

	/**
	 * Plan what found no place of its own: the smallest list, quote or table
	 * around it is rebuilt from the original. What cannot be rebuilt without
	 * losing a part stays outstanding.
	 */
	private function plan_rebuilds(): void {
		foreach ( $this->draft->state->parts as $part ) {
			if ( 'content' !== $part->field || isset( $this->draft->placed[ $part->key ] ) ) {
				continue;
			}

			$moves = isset( $this->draft->moving[ $part->key ] ) && ! isset( $this->settled[ $part->key ] );
			$unit  = $moves || Plan::INSERT === $this->draft->actions[ $part->key ] || $this->is_reformatted( $part ) ? $this->unit_of( $part->key ) : null;
			$unit  = $moves && null !== $unit ? $this->moving_unit( $unit ) : $unit;

			while ( null !== $unit ) {
				$unit     = $this->source->enclosing_unit( $unit->key );
				$existing = null === $unit ? null : $this->pairs->target_of( $unit );

				if ( null !== $unit && null !== $existing && in_array( $existing->name, self::REBUILT, true ) && $this->rebuild( $unit, $existing ) ) {
					if ( ! $this->has_settled( $unit ) ) {
						$this->plan_move( $unit );
					}
					break;
				}
			}
		}//end foreach

		foreach ( $this->draft->removals as $part ) {
			$segment  = 'content' === $part->field && null !== $part->target && ! isset( $this->draft->taken_out[ $part->decision_key() ] ) && ! isset( $this->draft->covered[ $part->target ] ) ? $this->target->segment( $part->target ) : null;
			$own      = $segment->unit ?? '';
			$existing = $this->target->unit( $own );

			while ( null !== $existing ) {
				$unit = $this->pairs->source_of( $existing );

				if ( null !== $unit && ! $this->pairs->is_stray( $unit ) && ( in_array( $existing->name, self::REBUILT, true ) || $existing->key === $own ) && $this->rebuild( $unit, $existing ) ) {
					break;
				}

				$existing = $this->target->enclosing_unit( $existing->key );
			}
		}//end foreach
	}

	/**
	 * Plan media that stood with a text and stand alone now, such as a video
	 * on the line below a paragraph that the original moved apart from it.
	 * They have no part that says so, and would be gone with the old unit.
	 * What a person removed from the translation is none of them.
	 */
	private function plan_media(): void {
		$alone = $this->is_foreign ? array() : $this->pairs->unanswered_media();
		$gone  = array();
		$needs = array();
		$units = array() === $alone ? array() : $this->rehearsal->inventory()->unwanted();

		foreach ( array() === $alone ? array() : $this->draft->operations as $operation ) {
			$unit     = in_array( $operation['op'], array( 'insert', 'replace' ), true ) ? $this->source->unit( (string) $operation['source'] ) : null;
			$existing = in_array( $operation['op'], array( 'replace', 'remove' ), true ) ? $this->target->unit( (string) $operation['unit'] ) : null;

			if ( null !== $unit ) {
				$units[] = $unit;
			}

			if ( null !== $existing ) {
				$gone[ $existing->key ]  = $this->pairs->media_lost( $existing, $unit );
				$needs[ $existing->key ] = array_map( 'strval', array_keys( $operation['fill'] ?? array(), null, true ) );
			}
		}

		$gone = array_filter( $gone );

		foreach ( $alone as $unit ) {
			foreach ( $units as $written ) {
				if ( $unit->start >= $written->start && $unit->end <= $written->end ) {
					continue 2;
				}
			}

			foreach ( $gone as $key => $media ) {
				$place = $this->pairs->is_among( $unit, $media ) ? $this->placement( $unit, null ) : null;

				if ( null === $place ) {
					continue;
				}

				$insert = array(
					'op'        => 'insert',
					'source'    => $unit->key,
					'after'     => $place['after'],
					'container' => $place['container'],
					'fill'      => array(),
					'needs'     => $needs[ $key ],
				);
				$before = $this->draft->operations;
				$wrong  = $this->rehearsal->inventory()->wrong();
				array_splice( $this->draft->operations, $this->index_for( $unit, $place ), 0, array( $this->without_unwanted( $insert ) ) );

				if ( self::is_worse( $this->rehearsal->inventory()->wrong(), $wrong ) ) {
					// The translation has it already.
					$this->draft->operations = $before;
				} else {
					$this->inserted_at[ $unit->key ] = $place;
				}

				break;
			}//end foreach
		}//end foreach
	}

	/**
	 * Where an insertion goes among the operations, so that units with the
	 * same place keep the order of the original.
	 *
	 * @param Unit                                  $unit  Unit of the original.
	 * @param array{after:?string,container:string} $place Its place.
	 * @return int
	 */
	private function index_for( Unit $unit, array $place ): int {
		foreach ( $this->draft->operations as $index => $operation ) {
			$moving = 'move' === $operation['op'] && $operation['after'] === $place['after'] ? $this->target->unit( (string) $operation['unit'] ) : null;
			$other  = 'insert' === $operation['op'] && $operation['after'] === $place['after'] && $operation['container'] === $place['container'] ? $this->source->unit( (string) $operation['source'] ) : null;
			$other  = null !== $moving && $moving->container === $place['container'] ? $this->pairs->source_of( $moving ) : $other;

			if ( null !== $other && $other->start > $unit->start ) {
				return $index;
			}
		}

		return count( $this->draft->operations );
	}

	/**
	 * Whether a changed part still waits for its unit to be rebuilt, because
	 * its new text does not fit the translation's markup.
	 *
	 * @param PartState $part Part.
	 * @return bool
	 */
	private function is_reformatted( PartState $part ): bool {
		return 'content' === $part->field && Plan::RETRANSLATE === $this->draft->actions[ $part->key ] && null !== $part->target && ! isset( $this->draft->covered[ $part->target ] ) && ! $this->draft->fits( $part->key );
	}

	/**
	 * Rebuild a unit of the translation from the one it answers, in place of
	 * what was planned inside it. What the translation has elsewhere of it
	 * leaves its old place.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The unit that answers it.
	 * @return bool Whether it is rebuilt.
	 */
	private function rebuild( Unit $unit, Unit $existing ): bool {
		$fill = $this->replacement( $unit, $existing );

		if ( null === $fill ) {
			return false;
		}

		$remaining = $this->draft->operations;
		$touched   = $this->touched;

		if ( isset( $this->touched[ $existing->key ] ) || array() !== $this->source->inner_units( $unit->key ) || array() !== $this->target->inner_units( $existing->key ) ) {
			$remaining = array();
			$touched   = array();
			$dropped   = false;

			foreach ( $this->draft->operations as $operation ) {
				if ( ! empty( $operation['moved'] ) && $dropped ) {
					continue;
				}

				$dropped = $this->is_within( $operation, $existing ) || $this->is_part_of( $operation, $unit );

				if ( ! $dropped ) {
					$remaining[] = $operation;

					if ( isset( $operation['unit'] ) ) {
						$touched[ $operation['unit'] ][] = $operation['op'];
					}
				} elseif ( array() !== array_diff_key( $operation['fill'] ?? array(), $fill ) ) {
					// It carries out more than this unit has.
					return false;
				}
			}
		}//end if

		$old = $this->old_units( $unit, $fill, $existing, $touched, array() );

		if ( null === $old || $this->is_touched( $touched, $existing, 'move' ) ) {
			return false;
		}

		$this->draft->operations = $remaining;
		$this->touched           = $touched;
		$this->operate(
			array(
				'op'     => 'replace',
				'unit'   => $existing->key,
				'source' => $unit->key,
				'fill'   => $fill,
				'units'  => $this->own_units( $unit, $fill ),
			)
		);
		$this->draft->carry_out( $fill );
		$this->cover( $existing );
		$this->take_away( $old );
		$this->plan_image_settings();

		if ( in_array( 'move', $touched[ $existing->key ] ?? array(), true ) || ! $this->moves_whole( $unit ) ) {
			$this->settle( $this->source->segments_within( $unit ) );
		}

		return true;
	}

	/**
	 * What a unit of the translation is filled with when it is rebuilt from
	 * the one it answers; null when that would lose something, or when it
	 * needs a text that is not planned, or when the two are in different
	 * formats.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The unit that answers it.
	 * @return array<string,string|null>|null
	 */
	private function replacement( Unit $unit, Unit $existing ): ?array {
		if ( $this->is_foreign || Unit::KIND_TABLE_HEAD === $existing->kind || $this->has_other_columns( $unit ) ) {
			return null;
		}

		if ( $unit->prefix !== $existing->prefix && str_contains( $this->source->fragment( $unit->key ), "\n" ) ) {
			// Markdown in a quote or list of another depth: its further lines would not belong to it.
			return null;
		}

		$fill = $this->draft->fill( $this->source->segments_within( $unit ) );

		return null !== $fill && $this->draft->keeps_every_part( $this->target->segments_within( $existing ), $fill ) && ! $this->pairs->shows_more( $unit, $existing, $this->own_units( $unit, $fill ) ) ? $fill : null;
	}

	/**
	 * The units of the translation that go over whole into a filled unit of
	 * the original, because a person changed their markup.
	 *
	 * @param Unit|null                 $unit Unit of the original, null for all of it.
	 * @param array<string,string|null> $fill Its texts.
	 * @return array<string,string> The translation's unit by the original's.
	 */
	private function own_units( ?Unit $unit, array $fill ): array {
		return $this->is_foreign ? array() : $this->pairs->own_units( $unit, $fill );
	}

	/**
	 * Whether a unit is a row of a Markdown table that has other columns than
	 * in the translation, so the row fits only with its whole table.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function has_other_columns( Unit $unit ): bool {
		$head   = 'table_row' === $unit->kind ? ( $this->source->children( $unit->container )[0] ?? null ) : null;
		$table  = null !== $head && Unit::KIND_TABLE_HEAD === $head->kind ? $this->source->unit( $unit->container ) : null;
		$answer = null === $table ? null : $this->pairs->target_of( $table );
		$other  = null === $answer ? null : ( $this->target->children( $answer->key )[0] ?? null );

		return null !== $head && null !== $other && count( $head->segments ) !== count( $other->segments );
	}

	/**
	 * Insert a unit of the original and take the units of the translation it
	 * stands for from their old places.
	 *
	 * @param Unit                                  $unit  Unit of the original.
	 * @param array{after:?string,container:string} $place Where it goes.
	 * @param array<string,string|null>             $fill  Its texts.
	 * @param Unit[]                                $old   The translation's units that leave their place.
	 * @phpstan-param list<Unit> $old
	 */
	private function insert( Unit $unit, array $place, array $fill, array $old ): void {
		$this->operate(
			array(
				'op'        => 'insert',
				'source'    => $unit->key,
				'after'     => $place['after'],
				'container' => $place['container'],
				'fill'      => $fill,
				'units'     => $this->own_units( $unit, $fill ),
			)
		);
		$this->draft->carry_out( $fill );
		$this->take_away( $old );
		$this->settle( $this->source->segments_within( $unit ) );
		$this->inserted_at[ $unit->key ] = $place;
	}

	/**
	 * Remove units whose texts the operation planned just before puts elsewhere.
	 *
	 * @param Unit[] $units Units of the translation.
	 * @phpstan-param list<Unit> $units
	 */
	private function take_away( array $units ): void {
		foreach ( $units as $unit ) {
			// What was to go from inside it goes with it.
			$this->draft->operations = array_values( array_filter( $this->draft->operations, fn ( array $operation ): bool => 'remove' !== $operation['op'] || ! empty( $operation['moved'] ) || $operation['unit'] === $unit->key || ! $this->is_within( $operation, $unit ) ) );
			$this->operate(
				array(
					'op'    => 'remove',
					'unit'  => $unit->key,
					'moved' => true,
				)
			);
			$this->cover( $unit );
		}
	}

	/**
	 * An operation with what it leaves out of the original's unit it writes,
	 * or of all of the content: units without a text that a person does not
	 * want in the translation.
	 *
	 * @param array<string,mixed> $operation Operation that writes markup of the original.
	 * @return array<string,mixed>
	 */
	private function without_unwanted( array $operation ): array {
		$written = isset( $operation['source'] ) ? $this->source->require_unit( $operation['source'] ) : null;
		$whole   = array_map( fn ( int|string $key ): Unit => $this->source->require_unit( (string) $key ), array_keys( $operation['units'] ?? array() ) );

		foreach ( $this->is_foreign ? array() : $this->rehearsal->inventory()->unwanted() as $unit ) {
			$is_in = null === $written || ( $unit->key !== $written->key && $unit->start >= $written->start && $unit->end <= $written->end );

			foreach ( $is_in ? $whole : array() as $other ) {
				$is_in = $is_in && ( $unit->end <= $other->start || $unit->start >= $other->end );
			}

			if ( $is_in && ! ImageSettings::name( $this->source, $unit ) ) {
				$operation['units'][ $unit->key ] = null;
			}
		}

		if ( array() === ( $operation['units'] ?? null ) ) {
			unset( $operation['units'] );
		}

		return $operation;
	}

	/**
	 * Add an operation.
	 *
	 * @param array<string,mixed> $operation Operation.
	 */
	private function operate( array $operation ): void {
		$this->draft->operations[] = isset( $operation['fill'] ) ? $this->without_unwanted( $operation ) : $operation;

		if ( isset( $operation['unit'] ) && array() !== ( $operation['gaps'] ?? null ) ) {
			// What only names the image leaves the rest of the block to others.
			$this->touched[ $operation['unit'] ][] = $operation['op'];
		}
	}

	/**
	 * Note that moving parts are where they belong.
	 *
	 * @param Segment[] $segments Parts of the original.
	 * @phpstan-param list<Segment> $segments
	 */
	private function settle( array $segments ): void {
		foreach ( $segments as $segment ) {
			if ( ! isset( $this->draft->moving[ $segment->key ] ) ) {
				continue;
			}

			$this->settled[ $segment->key ] = true;

			if ( Plan::MOVE === $this->draft->actions[ $segment->key ] ) {
				$this->draft->placed[ $segment->key ] = true;
			}
		}
	}

	/**
	 * Whether every moving part of a unit of the original is where it belongs.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function has_settled( Unit $unit ): bool {
		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			if ( isset( $this->draft->moving[ $segment->key ] ) && ! isset( $this->settled[ $segment->key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Note that an operation rewrites every part inside a unit of the translation.
	 *
	 * @param Unit $unit Unit of the translation.
	 */
	private function cover( Unit $unit ): void {
		foreach ( $this->target->segments_within( $unit ) as $segment ) {
			$this->draft->covered[ $segment->key ] = true;
		}
	}

	/**
	 * The translation's units that a filled unit of the original stands for,
	 * because it takes over their texts or shows what they show, with units
	 * around them that would be left empty. Null when one of them also holds
	 * something else, such as an image a person chose, or another operation
	 * already changes it.
	 *
	 * @param Unit                       $unit    Unit of the original.
	 * @param array<string,string|null>  $fill    Its fill.
	 * @param Unit|null                  $except  The unit it replaces, left out with everything inside it.
	 * @param array<string,list<string>> $touched Operations by unit of the translation.
	 * @param array<string,true>         $covered The translation's parts an operation rewrites.
	 * @param bool                       $leaves  Whether the left out unit leaves its place too: it goes elsewhere instead of being replaced where it is.
	 * @return list<Unit>|null
	 */
	private function old_units( Unit $unit, array $fill, ?Unit $except, array $touched, array $covered, bool $leaves = false ): ?array {
		$taken = array_fill_keys( array_filter( array_map( fn ( int|string $key ): ?string => $this->draft->target_for[ $key ] ?? null, array_keys( $fill ) ) ), true );
		$own   = $this->own_units( $unit, $fill );
		$units = array();

		foreach ( array_keys( $taken ) as $key ) {
			$segment = $this->target->segment( (string) $key );
			$old     = null === $segment ? null : $this->target->unit( $segment->unit );

			if ( null === $old || isset( $covered[ $key ] ) ) {
				return null;
			}

			$units[ $old->key ] = $old;
		}

		// A person's own unit goes along whole.
		$along = array_map( $this->target->require_unit( ... ), array_values( $own ) );

		foreach ( array_merge( $this->pairs->without_kept_parts( $unit ), $this->pairs->twins( $unit ), $along ) as $old ) {
			$units[ $old->key ] = $old;
		}

		$leaving = array();

		foreach ( $units as $old ) {
			if ( null !== $except && ( $old->key === $except->key || $this->is_inside( $old, $except ) ) ) {
				continue;
			}

			if ( ! $this->is_taken( $old, $taken ) || $this->pairs->shows_own( $old, $own ) ) {
				return null;
			}

			$leaving[ $old->key ] = $old;
		}

		if ( $leaves && null !== $except ) {
			$leaving[ $except->key ] = $except;
		}

		foreach ( $this->draft->operations as $operation ) {
			// Others went along before.
			$own += array_filter( $operation['units'] ?? array() );
		}

		foreach ( $leaving as $old ) {
			$enclosing = $this->target->enclosing_unit( $old->key );

			while ( null !== $enclosing && $this->is_left_empty( $enclosing, $taken, $leaving, $unit, $own ) && ( $leaves || null === $except || ! $this->is_inside( $except, $enclosing ) ) ) {
				$leaving[ $enclosing->key ] = $enclosing;
				$enclosing                  = $this->target->enclosing_unit( $enclosing->key );
			}
		}

		foreach ( $leaving as $old ) {
			if ( $old->key !== $except?->key && $this->is_touched( $touched, $old ) ) {
				return null;
			}
		}

		return array_values( array_filter( $leaving, fn ( Unit $old ): bool => ! $this->is_inside_any( $old, $leaving ) ) );
	}

	/**
	 * Whether every text of a unit of the translation goes elsewhere or is removed.
	 *
	 * @param Unit               $unit  Unit of the translation.
	 * @param array<string,true> $taken The translation's parts that go elsewhere.
	 * @return bool
	 */
	private function is_taken( Unit $unit, array $taken ): bool {
		foreach ( $this->target->segments_within( $unit ) as $segment ) {
			if ( ! isset( $taken[ $segment->key ] ) && ! isset( $this->draft->removing[ $segment->key ] ) ) {
				return false;
			}
		}

		return Unit::KIND_TABLE_HEAD !== $unit->kind;
	}

	/**
	 * Whether a unit of the translation has nothing left of its own once
	 * others leave it: its texts go, and neither it nor a unit inside it
	 * answers something that is elsewhere in the original.
	 *
	 * @param Unit                 $unit    Unit of the translation.
	 * @param array<string,true>   $taken   The translation's parts that go elsewhere.
	 * @param array<string,Unit>   $leaving Units that leave their place.
	 * @param Unit                 $filled  The unit of the original that takes their place.
	 * @param array<string,string> $own     The translation's units that go along whole, by the original's.
	 * @return bool
	 */
	private function is_left_empty( Unit $unit, array $taken, array $leaving, Unit $filled, array $own ): bool {
		if ( ! $this->is_taken( $unit, $taken ) || $this->pairs->holds_added( $unit, $own ) ) {
			return false;
		}

		if ( ! $this->pairs->stays( $unit ) ) {
			return true;
		}

		$source = $this->pairs->source_of( $unit );

		if ( null !== $source && ( $source->start < $filled->start || $source->end > $filled->end ) ) {
			return false;
		}

		foreach ( $this->target->inner_units( $unit->key ) as $inner ) {
			if ( ! isset( $leaving[ $inner->key ] ) && ! in_array( 'remove', $this->touched[ $inner->key ] ?? array(), true ) && ! $this->is_left_empty( $inner, $taken, $leaving, $filled, $own ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Where a unit of the original goes in the translation, or null when it
	 * has no place of its own. A paragraph in a quote is another kind of part
	 * than one outside, so it goes only where the translation has a quote too.
	 *
	 * @param Unit      $unit   Unit of the original.
	 * @param Unit|null $moving The translation's unit being moved, which is no anchor.
	 * @return array{after:?string,container:string}|null
	 */
	private function placement( Unit $unit, ?Unit $moving ): ?array {
		$place = Unit::KIND_TABLE_HEAD === $unit->kind ? null : $this->closest_place( $unit, $moving );

		if ( null === $place ) {
			return null;
		}

		if ( ( $this->target->unit( $place['after'] ?? '' ) ?? $this->target->children( $place['container'] )[0] ?? $unit )->prefix !== $unit->prefix ) {
			// In Markdown, a quote or list of another depth.
			return null;
		}

		$quoted = self::is_quoted( $this->source, $this->source->enclosing_unit( $unit->key ) );

		return self::is_quoted( $this->target, $this->target->unit( $place['container'] ) ) === $quoted ? $place : null;
	}

	/**
	 * Whether a unit is a quote of HTML or Markdown, or in one.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit|null        $unit    Unit.
	 * @return bool
	 */
	private static function is_quoted( SegmentedContent $content, ?Unit $unit ): bool {
		while ( null !== $unit && 'quote' !== $unit->name ) {
			$unit = $content->enclosing_unit( $unit->key );
		}

		return null !== $unit;
	}

	/**
	 * The place of a unit of the original after the unit answering the
	 * closest one before it, else before the unit answering the closest one
	 * after it that keeps its place, else at the start of the unit answering
	 * the one around it, or of the content.
	 *
	 * @param Unit      $unit   Unit of the original.
	 * @param Unit|null $moving The translation's unit being moved, which is no anchor.
	 * @return array{after:?string,container:string}|null
	 */
	private function closest_place( Unit $unit, ?Unit $moving ): ?array {
		$enclosing = $this->source->enclosing_unit( $unit->key );
		$sibling   = $this->source->neighbour( $unit, -1 );

		for ( ; null !== $sibling; $sibling = $this->source->neighbour( $sibling, -1 ) ) {
			if ( isset( $this->inserted_at[ $sibling->key ] ) ) {
				// Follows it there, whatever the translation had before.
				return $this->inserted_at[ $sibling->key ];
			}

			$anchor = $this->anchor( $sibling, $unit, $enclosing, true );

			if ( null !== $anchor && $anchor->key !== $moving?->key ) {
				return Unit::KIND_TABLE_HEAD === $anchor->kind ? $this->start_of( $anchor->container ) : array(
					'after'     => $anchor->key,
					'container' => $anchor->container,
				);
			}
		}

		$sibling = $this->source->neighbour( $unit, 1 );

		for ( ; null !== $sibling; $sibling = $this->source->neighbour( $sibling, 1 ) ) {
			$next = $this->anchor( $sibling, $unit, $enclosing, false );

			if ( null === $next || $next->key === $moving?->key || $this->moves( $next ) ) {
				continue;
			}

			$previous = $this->target->neighbour( $next, -1 );

			// A unit that moves away takes what is placed after it along.
			while ( null !== $previous && ( $previous->key === $moving?->key || $this->moves( $previous ) ) ) {
				$previous = $this->target->neighbour( $previous, -1 );
			}

			return null === $previous || Unit::KIND_TABLE_HEAD === $previous->kind ? $this->start_of( $next->container ) : array(
				'after'     => $previous->key,
				'container' => $next->container,
			);
		}

		if ( null === $enclosing ) {
			return $this->start_of( $unit->container );
		}

		return $enclosing->key === $unit->container ? $this->start_of( (string) $this->pairs->target_of( $enclosing )?->key ) : null;
	}

	/**
	 * The translation's unit beside which a unit of the original goes, next to
	 * one of its siblings: the unit answering the sibling, or the last (or
	 * first) kept part in it when the translation has no such unit, seen from
	 * the unit it goes into.
	 *
	 * @param Unit      $sibling   Sibling in the original.
	 * @param Unit      $unit      Unit of the original being placed.
	 * @param Unit|null $enclosing The unit around both in the original.
	 * @param bool      $before    Whether the sibling comes before the unit.
	 * @return Unit|null
	 */
	private function anchor( Unit $sibling, Unit $unit, ?Unit $enclosing, bool $before ): ?Unit {
		$found = $this->pairs->target_of( $sibling );
		$edge  = $this->edge( $sibling, $before );

		if ( null === $found || ( null !== $edge && ( $before ? $edge->start >= $found->end : $edge->end <= $found->start ) ) ) {
			// Also when a part of the sibling is further on, because it came into it in the original.
			$found = $edge;
		}

		$inside = null === $enclosing ? null : $this->pairs->target_of( $enclosing );

		if ( null === $found || ( null !== $enclosing && null === $inside ) ) {
			return $found;
		}

		while ( true ) {
			$around = $this->target->enclosing_unit( $found->key );

			if ( $around?->key === $inside?->key ) {
				return $found;
			}

			if ( null === $around ) {
				// It is not in the unit where the new one belongs.
				return null;
			}

			if ( 'quote' !== $around->name && ( null === $this->pairs->source_of( $around ) || $found->name === $unit->name ) && $this->holds_other_side( $around, $unit, $before ) ) {
				// Both sides are in one unit here: one that a person put around them, or that the original took from one side.
				return $found;
			}

			$found = $around;
		}
	}

	/**
	 * The translation's unit with the last (or first) kept part of a unit of
	 * the original that stays or is in its new place already.
	 *
	 * @param Unit $unit Unit of the original.
	 * @param bool $last Whether the last one is asked for.
	 * @return Unit|null
	 */
	private function edge( Unit $unit, bool $last ): ?Unit {
		$segments = $this->source->segments_within( $unit );

		foreach ( $last ? array_reverse( $segments ) : $segments as $segment ) {
			$found = $this->kept_unit( $segment );

			if ( null !== $found && ( ! isset( $this->draft->moving[ $segment->key ] ) || ( isset( $this->settled[ $segment->key ] ) && ! isset( $this->draft->covered[ $this->draft->target_for[ $segment->key ] ] ) ) ) ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Whether a unit of the translation also holds a kept part from the
	 * other side of a unit of the original.
	 *
	 * @param Unit $around Unit of the translation.
	 * @param Unit $unit   Unit of the original.
	 * @param bool $before Whether the known side is the one before the unit.
	 * @return bool
	 */
	private function holds_other_side( Unit $around, Unit $unit, bool $before ): bool {
		foreach ( $this->target->segments_within( $around ) as $segment ) {
			$source = isset( $this->draft->removing[ $segment->key ] ) ? null : $this->source->segment( $this->draft->source_for[ $segment->key ] ?? '' );

			if ( null !== $source && ( $before ? $source->start > $unit->end : $source->start < $unit->start ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The start of a container of the translation as a place, or null when
	 * nothing can be placed there, as before the text of a list item.
	 *
	 * @param string $container Container key.
	 * @return array{after:null,container:string}|null
	 */
	private function start_of( string $container ): ?array {
		$start = $this->target->container_start( $container );
		$first = $this->target->children( $container )[0] ?? null;

		foreach ( $this->target->unit( $container )->segments ?? array() as $key ) {
			$segment = $this->target->segment( $key );

			if ( null !== $segment && $segment->start >= $start && ( null === $first || $segment->start < $first->start ) ) {
				return null;
			}
		}

		return null === $start ? null : array(
			'after'     => null,
			'container' => $container,
		);
	}

	/**
	 * The unit of a part of the original.
	 *
	 * @param string $key Segment key.
	 * @return Unit|null
	 */
	private function unit_of( string $key ): ?Unit {
		$segment = $this->source->segment( $key );

		return null === $segment ? null : $this->source->unit( $segment->unit );
	}

	/**
	 * The translation's unit that holds the kept text of a part of the original.
	 *
	 * @param Segment $segment Part of the original.
	 * @return Unit|null
	 */
	private function kept_unit( Segment $segment ): ?Unit {
		$key    = $this->draft->target_for[ $segment->key ] ?? null;
		$target = null === $key || isset( $this->draft->removing[ $key ] ) ? null : $this->target->segment( $key );

		return null === $target ? null : $this->target->unit( $target->unit );
	}

	/**
	 * Whether a unit of the original has a part that the translation keeps.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function holds_kept( Unit $unit ): bool {
		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			if ( null !== $this->kept_unit( $segment ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a unit of the original has a part that still needs a place.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function waits( Unit $unit ): bool {
		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			if ( $this->is_waiting( $segment ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a part of the original still needs a place.
	 *
	 * @param Segment $segment Part.
	 * @return bool
	 */
	private function is_waiting( Segment $segment ): bool {
		return isset( $this->draft->new[ $segment->key ] ) && ! isset( $this->draft->placed[ $segment->key ] );
	}

	/**
	 * Whether a unit of the original has a part that moves.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	private function has_moving( Unit $unit ): bool {
		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			if ( isset( $this->draft->moving[ $segment->key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a unit of the original moved as a whole: every part inside it
	 * moved or is new, and the unit that answers it, if there is one, holds
	 * nothing that stays where it is.
	 *
	 * @param Unit $unit Unit of the original around a part that moved.
	 * @return bool
	 */
	private function moves_whole( Unit $unit ): bool {
		$inside = array();

		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			if ( ! isset( $this->draft->moving[ $segment->key ] ) && ! isset( $this->draft->new[ $segment->key ] ) ) {
				return false;
			}

			$inside[ $segment->key ] = true;
		}

		$existing = $this->pairs->target_of( $unit );

		foreach ( null === $existing ? array() : $this->target->segments_within( $existing ) as $segment ) {
			$source = $this->draft->source_for[ $segment->key ] ?? null;

			if ( null !== $source && ! isset( $inside[ $source ] ) && ! isset( $this->draft->moving[ $source ] ) && ! isset( $this->draft->removing[ $segment->key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the translation has the parts of a unit of the original in the
	 * same order inside its unit.
	 *
	 * @param Segment[] $segments Parts of the original, in order.
	 * @param Unit      $existing The translation's unit.
	 * @phpstan-param list<Segment> $segments
	 * @return bool
	 */
	private function same_order( array $segments, Unit $existing ): bool {
		$last = -1;

		foreach ( $segments as $segment ) {
			$target = $this->target->segment( $this->draft->target_for[ $segment->key ] ?? '' );

			if ( null === $target || isset( $this->draft->removing[ $target->key ] ) || $target->start < $existing->start || $target->end > $existing->end ) {
				continue;
			}

			if ( $target->start < $last ) {
				return false;
			}

			$last = $target->start;
		}

		return true;
	}

	/**
	 * Whether a unit of the translation moves away: it holds a part that
	 * moves and none that stays.
	 *
	 * @param Unit $unit Unit of the translation.
	 * @return bool
	 */
	private function moves( Unit $unit ): bool {
		$moves = false;

		foreach ( $this->target->segments_within( $unit ) as $segment ) {
			$source = $this->draft->source_for[ $segment->key ] ?? null;

			if ( null === $source || isset( $this->draft->removing[ $segment->key ] ) ) {
				continue;
			}

			if ( ! isset( $this->draft->moving[ $source ] ) ) {
				return false;
			}

			$moves = true;
		}

		return $moves;
	}

	/**
	 * Whether every part inside a unit of the translation is being removed.
	 *
	 * @param Unit $unit Unit of the translation.
	 * @return bool
	 */
	private function all_removed( Unit $unit ): bool {
		foreach ( $this->target->segments_within( $unit ) as $segment ) {
			if ( ! isset( $this->draft->removing[ $segment->key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an operation changes something inside a unit of the translation.
	 *
	 * @param array<string,mixed> $operation Operation.
	 * @param Unit                $unit      Unit of the translation.
	 * @return bool
	 */
	private function is_within( array $operation, Unit $unit ): bool {
		$key = 'insert' === $operation['op'] ? ( $operation['after'] ?? null ) : ( $operation['unit'] ?? null );

		if ( null !== $key ) {
			$inner = $this->target->unit( (string) $key );

			return null !== $inner && ( $this->is_inside( $inner, $unit ) || ( $inner->key === $unit->key && in_array( $operation['op'], array( 'text', 'alt', 'empty', 'frame' ), true ) ) );
		}

		if ( 'insert' !== $operation['op'] ) {
			return false;
		}

		$first = $this->target->children( (string) $operation['container'] )[0] ?? null;

		return $operation['container'] === $unit->key || ( null !== $first && $this->is_inside( $first, $unit ) );
	}

	/**
	 * Whether an operation puts a unit inside a unit of the original into the translation.
	 *
	 * @param array<string,mixed> $operation Operation.
	 * @param Unit                $unit      Unit of the original.
	 * @return bool
	 */
	private function is_part_of( array $operation, Unit $unit ): bool {
		$inner = in_array( $operation['op'], array( 'insert', 'replace' ), true ) ? $this->source->unit( (string) $operation['source'] ) : null;

		return null !== $inner && $inner->start >= $unit->start && $inner->end <= $unit->end;
	}

	/**
	 * Whether a unit of the translation lies inside another.
	 *
	 * @param Unit $unit  Unit.
	 * @param Unit $outer The other unit.
	 * @return bool
	 */
	private function is_inside( Unit $unit, Unit $outer ): bool {
		if ( $unit->start < $outer->start || $unit->end > $outer->end ) {
			return false;
		}

		$enclosing = $this->target->enclosing_unit( $unit->key );

		while ( null !== $enclosing && $enclosing->key !== $outer->key ) {
			$enclosing = $this->target->enclosing_unit( $enclosing->key );
		}

		return null !== $enclosing;
	}

	/**
	 * Whether a unit of the translation lies inside one of others.
	 *
	 * @param Unit               $unit   Unit.
	 * @param array<string,Unit> $others Other units, by key.
	 * @return bool
	 */
	private function is_inside_any( Unit $unit, array $others ): bool {
		$enclosing = $this->target->enclosing_unit( $unit->key );

		while ( null !== $enclosing && ! isset( $others[ $enclosing->key ] ) ) {
			$enclosing = $this->target->enclosing_unit( $enclosing->key );
		}

		return null !== $enclosing;
	}

	/**
	 * Whether an operation removes, replaces or moves a unit of the
	 * translation, or removes or replaces a unit around it.
	 *
	 * @param array<string,list<string>> $touched Operations by unit of the translation.
	 * @param Unit                       $unit    Unit of the translation.
	 * @param string                     $allowed An operation that may touch the unit itself.
	 * @return bool
	 */
	private function is_touched( array $touched, Unit $unit, string $allowed = '' ): bool {
		if ( array() !== array_diff( $touched[ $unit->key ] ?? array(), array( $allowed ) ) ) {
			return true;
		}

		$enclosing = $this->target->enclosing_unit( $unit->key );

		while ( null !== $enclosing ) {
			if ( array() !== array_diff( $touched[ $enclosing->key ] ?? array(), array( 'move', 'frame' ) ) ) {
				return true;
			}

			$enclosing = $this->target->enclosing_unit( $enclosing->key );
		}

		return false;
	}
}
