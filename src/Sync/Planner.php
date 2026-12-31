<?php
/**
 * Plans updates of translations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Editions\Edition;
use SiteChorus\Support\ServiceError;

/**
 * Turns a translation's sync state into a plan: an action per source part
 * and the operations on the translation that carry them out.
 *
 * - Changed parts are translated again in place; parts never delivered are
 *   translated where the translation holds them. A part never delivered
 *   whose place in the translation is unknown is left unplaced rather than
 *   inserted a second time.
 * - New, moved and removed parts of the content follow the structure of the
 *   original (`ContentPlanner`).
 * - Locked parts are kept, or reported as decisions when their source
 *   changed or was removed. Only the one part a `take` authorizes is
 *   planned despite its lock.
 * - The slug is never part of an update.
 */
final class Planner {

	/**
	 * Make a plan.
	 *
	 * Options:
	 * - `only`: source keys that get a new text, also when they are up to date; others keep their text (moves and removals are planned anyway when `structure` is set);
	 * - `structure`: whether moves and removals are planned (default true);
	 * - `authorized`: the decision key a `take` authorizes;
	 * - `unlocked`: source keys planned despite their lock (a person's own text);
	 * - `rule`: the edition's update rule, for updates made by a source run;
	 * - `adapted`: whether the translation is an adapted version, for updates made by a source run, which leave it to a person.
	 *
	 * @param SyncState           $state           The translation's sync state.
	 * @param Record              $record          Its record.
	 * @param string              $source_modified The source's `post_modified_gmt`.
	 * @param array<string,mixed> $options         Options.
	 * @return Plan
	 * @throws ServiceError `sitechorus_baseline_unknown` when the translation has no baseline.
	 */
	public function plan( SyncState $state, Record $record, string $source_modified, array $options = array() ): Plan {
		if ( null === $state->baseline || null === $state->target ) {
			$refusal = ServiceError::refused(
				'sitechorus_baseline_unknown',
				__( 'SiteChorus does not know which version of the original this translation was made from, so it cannot update it. Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', 'sitechorus' ),
				array(
					'post'      => $record->target_id,
					'next_step' => array( 'text' => __( 'Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		$structure = (bool) ( $options['structure'] ?? true );
		$adapted   = ! empty( $options['adapted'] );

		// Left outdated before anything is sent: the text of an adapted version differs on purpose, and the rule "Only mark as outdated" writes nothing.
		if ( $adapted || Edition::UPDATE_FLAG_ONLY === ( $options['rule'] ?? null ) ) {
			return new Plan( $record->id, $record->target_id, $record->source_id, $record->edition, $state->baseline->id, $state->source_fingerprint, $source_modified, $state->target_fingerprint, $structure, array(), array(), array(), true, null, array(), $adapted );
		}

		$only       = isset( $options['only'] ) && is_array( $options['only'] ) ? array_flip( array_map( 'strval', $options['only'] ) ) : null;
		$authorized = isset( $options['authorized'] ) && is_string( $options['authorized'] ) ? $options['authorized'] : null;
		$unlocked   = array_flip( array_map( 'strval', is_array( $options['unlocked'] ?? null ) ? $options['unlocked'] : array() ) );
		$parts      = array();

		list( $draft, $gone, $lifted ) = self::draft( $state, $state->target, $structure, $only, $authorized, $unlocked );

		$partial = null !== $only && array() !== array_filter(
			$state->parts,
			static fn ( PartState $part ): bool => null === $part->lock && null === $part->decision && in_array( $part->state, array( PartState::ADDED, PartState::CHANGED ), true ) && ! isset( $only[ $part->key ] )
		);

		$restored = $this->plan_fields( $draft, $structure && ! $partial ? self::stripped_fields( $state, $state->target ) : array() );
		( new ContentPlanner( $draft ) )->plan( $structure && ! $partial );

		// Changed parts translated again in place.
		foreach ( $state->parts as $part ) {
			if ( Plan::RETRANSLATE !== $draft->actions[ $part->key ] || null === $part->target || isset( $draft->covered[ $part->target ] ) || ! $draft->fits( $part->key ) ) {
				continue;
			}

			$draft->operations[]            = array(
				'op'     => 'text',
				'target' => $part->target,
				'source' => $part->key,
			) + ( $draft->has_same_markup( $part->key ) ? array() : array( 'markup' => true ) );
			$draft->placed[ $part->key ]    = true;
			$draft->translate[ $part->key ] = true;
		}

		foreach ( $state->parts as $part ) {
			$action = $draft->actions[ $part->key ];
			$entry  = array(
				'key'    => $part->key,
				'action' => $action,
				'target' => $part->target,
			);

			if ( in_array( $action, array( Plan::RETRANSLATE, Plan::INSERT, Plan::MOVE ), true ) ) {
				$entry['placed'] = isset( $draft->placed[ $part->key ] );
			}

			if ( isset( $draft->unmoved[ $part->key ] ) ) {
				$entry['moved'] = false;
			}

			if ( Plan::CONFLICT === $action ) {
				$entry['reason'] = $part->decision;
			}

			$parts[ $part->key ] = $entry;
		}//end foreach

		foreach ( $draft->removals as $part ) {
			$gone[ $part->decision_key() ]['placed'] = isset( $draft->taken_out[ $part->decision_key() ] );
		}

		$parts = array_merge( array_values( $parts ), array_values( $gone ) );

		return new Plan(
			$record->id,
			$record->target_id,
			$record->source_id,
			$record->edition,
			$state->baseline->id,
			$state->source_fingerprint,
			$source_modified,
			$state->target_fingerprint,
			$structure,
			$parts,
			$draft->operations,
			array_keys( array_diff_key( $draft->translate, $draft->known ) ),
			false,
			$authorized,
			$lifted,
			false,
			array_merge( $structure ? self::relinked( $state ) : array(), $restored, $draft->markup ),
			$partial,
			$draft->known
		);
	}

	/**
	 * What the original changed around its texts that an update would carry
	 * over: nothing when the translation has no baseline that says how it
	 * was.
	 *
	 * @param SyncState $state The translation's sync state.
	 * @return list<array{change:string,what:string,source:string|null,target:string|null}>
	 */
	public function markup_changes( SyncState $state ): array {
		if ( null === $state->baseline || null === $state->target ) {
			return array();
		}

		$around = MarkupChanges::are_in( $state );
		$fields = self::stripped_fields( $state, $state->target );

		if ( ! $around && array() === $fields ) {
			return self::relinked( $state );
		}

		$draft    = self::draft( $state, $state->target, true, null, null, array() )[0];
		$restored = array() === $fields ? array() : $this->plan_fields( $draft, $fields );

		if ( $around ) {
			( new ContentPlanner( $draft ) )->plan( true );
		}

		return array_merge( self::relinked( $state ), $restored, $draft->markup );
	}

	/**
	 * The title and the excerpt when they still lack HTML around their texts
	 * that WordPress took when it saved the translation.
	 *
	 * @param SyncState     $state  The translation's sync state.
	 * @param SegmentedPost $target The translation.
	 * @return list<string>
	 */
	private static function stripped_fields( SyncState $state, SegmentedPost $target ): array {
		return array_values( array_filter( $state->adapted ? array() : $state->lost_fields(), static fn ( string $field ): bool => 'content' !== $field && LostHtml::differs_around( $state->source, $target, $field ) ) );
	}

	/**
	 * The parts of which only the markup inside changed, as changes outside
	 * the texts.
	 *
	 * @param SyncState $state The translation's sync state.
	 * @return list<array{change:string,what:string,source:string|null,target:string|null}>
	 */
	private static function relinked( SyncState $state ): array {
		$changes = array();

		foreach ( $state->parts as $part ) {
			$ours   = $state->source->segment( $part->key );
			$theirs = null === $part->target ? null : $state->target?->segment( $part->target );

			if ( null !== $part->relinked && null !== $ours && null !== $theirs ) {
				$changes[] = array(
					'change' => MarkupChanges::CHANGED,
					'what'   => Relinked::what( $ours, $theirs ),
					'source' => $part->key,
					'target' => $part->target,
				);
			}
		}

		return $changes;
	}

	/**
	 * What happens to each part, before the operations are planned.
	 *
	 * @param SyncState              $state      The translation's sync state.
	 * @param SegmentedPost          $target     The translation.
	 * @param bool                   $structure  Whether moves and removals are planned.
	 * @param array<string,int>|null $only      Source keys that get a new text, null for every one that needs it.
	 * @param string|null            $authorized The decision key a `take` authorizes.
	 * @param array<string,int>      $unlocked   Source keys planned despite their lock.
	 * @return array{0:PlanDraft,1:array<string,array<string,mixed>>,2:list<string>} The draft, the entries of removed parts by decision key, and the keys whose lock is lifted.
	 */
	private static function draft( SyncState $state, SegmentedPost $target, bool $structure, ?array $only, ?string $authorized, array $unlocked ): array {
		$draft  = new PlanDraft( $state, $state->source, $target );
		$lifted = array();

		foreach ( $state->parts as $part ) {
			if ( null !== $part->target ) {
				$draft->target_for[ $part->key ]    = $part->target;
				$draft->source_for[ $part->target ] = $part->key;
			}

			$allowed = $authorized === $part->decision_key() || isset( $unlocked[ $part->key ] );

			if ( isset( $unlocked[ $part->key ] ) && ( null !== $part->lock || null !== $part->decision ) ) {
				// Planned despite its lock: the applier lifts the lock once it writes the part.
				$lifted[] = $part->key;
			}

			$scoped = null === $only || isset( $only[ $part->key ] ) || $authorized === $part->decision_key();
			$locked = ( null !== $part->decision || null !== $part->lock ) && ! $allowed;
			$absent = null === $part->target && ! $part->was_written();

			if ( null !== $part->decision && ! $allowed ) {
				$action = Plan::CONFLICT;
			} elseif ( null !== $part->lock && ! $allowed ) {
				$action = Plan::KEEP;
			} elseif ( ( $scoped && in_array( $part->state, array( PartState::ADDED, PartState::CHANGED ), true ) ) || isset( $only[ $part->key ] ) ) {
				// Parts named in `only` get their new text even when they are up to date.
				// A part the translation lost track of is never inserted: its earlier text is in
				// there somewhere, and inserting it again would show it twice.
				$action = $absent ? Plan::INSERT : Plan::RETRANSLATE;
			} elseif ( $structure && null !== $part->relinked ) {
				// Written anew with the text it has.
				$action                     = Plan::RETRANSLATE;
				$draft->known[ $part->key ] = $part->relinked;
			} elseif ( $structure && $part->moved ) {
				// Moves are structure: planned with it even for parts not named in `only`.
				$action = Plan::MOVE;
			} else {
				$action = Plan::KEEP;
			}

			if ( Plan::INSERT === $action || ( $absent && ! $locked && PartState::ADDED === $part->state ) ) {
				$draft->new[ $part->key ] = true;
			}

			if ( $structure && $part->moved && null !== $part->target && in_array( $action, array( Plan::MOVE, Plan::RETRANSLATE ), true ) ) {
				$draft->moving[ $part->key ] = true;
			}

			$draft->actions[ $part->key ] = $action;
		}//end foreach

		$gone = array();
		foreach ( $state->removed as $part ) {
			$take = $authorized === $part->decision_key();

			if ( null !== $part->decision && ! $take ) {
				$action = Plan::CONFLICT;
			} elseif ( ( null === $part->decision && $structure ) || $take ) {
				$action                                    = Plan::REMOVE;
				$draft->removing[ (string) $part->target ] = true;
				$draft->removals[]                         = $part;
			} else {
				$action = Plan::KEEP;
			}

			$gone[ $part->decision_key() ] = array(
				'key'    => $part->decision_key(),
				'action' => $action,
				'target' => $part->target,
			);

			if ( Plan::CONFLICT === $action ) {
				$gone[ $part->decision_key() ]['reason'] = $part->decision;
			}
		}//end foreach

		return array( $draft, $gone, $lifted );
	}

	/**
	 * Plan parts of fields other than the content that gained or lost parts
	 * (an excerpt added or removed), or whose changed part's inline markup
	 * changed: the field is rebuilt from the source. So is one that lacks
	 * HTML around its texts, or has none, because WordPress took it when it
	 * saved the new translation.
	 *
	 * @param PlanDraft $draft    Draft.
	 * @param string[]  $stripped Fields that lack HTML around their texts (`stripped_fields()`).
	 * @phpstan-param list<string> $stripped
	 * @return list<array{change:string,what:string,source:string|null,target:string|null}> Those that get it back, as changes outside the texts.
	 */
	private function plan_fields( PlanDraft $draft, array $stripped ): array {
		$fields   = array_fill_keys( $stripped, true );
		$restored = array();

		foreach ( $draft->state->parts as $part ) {
			if ( 'content' !== $part->field && ( Plan::INSERT === $draft->actions[ $part->key ] || ( Plan::RETRANSLATE === $draft->actions[ $part->key ] && ! $draft->fits( $part->key ) ) ) ) {
				$fields[ $part->field ] = true;
			}
		}

		foreach ( $draft->removals as $part ) {
			if ( 'content' !== $part->field ) {
				$fields[ $part->field ] = true;
			}
		}

		foreach ( array_keys( $fields ) as $field ) {
			$source = $draft->source->field( $field )?->segments() ?? array();
			$target = $draft->target->field( $field )?->segments() ?? array();
			$lacks  = in_array( $field, $stripped, true ) && null !== $draft->source->field( $field );

			if ( $lacks || array() !== $source ) {
				$fill = $draft->fill( $source );

				if ( null === $fill || ! $draft->keeps_every_part( $target, $fill ) ) {
					continue;
				}

				$draft->operations[] = array(
					'op'    => 'field',
					'field' => $field,
					'fill'  => $fill,
				);
				$draft->carry_out( $fill );
			} elseif ( $draft->keeps_every_part( $target, array() ) ) {
				$draft->operations[] = array(
					'op'    => 'clear',
					'field' => $field,
				);
			} else {
				continue;
			}//end if

			foreach ( $draft->removals as $part ) {
				if ( $part->field === $field ) {
					$draft->taken_out[ $part->decision_key() ] = true;
				}
			}

			if ( $lacks ) {
				$restored[] = array(
					'change' => MarkupChanges::ADDED,
					'what'   => MarkupChanges::OTHER,
					'source' => $field,
					'target' => null,
				);
			}
		}//end foreach

		return $restored;
	}

	/**
	 * Whether two parts have the same markup behind their markers: the same
	 * numbers, each a pair or single in both, with the same markup. A text
	 * written for one fits the other.
	 *
	 * @param Segment $source The original's part.
	 * @param Segment $target The translation's part.
	 * @return bool
	 */
	public static function same_markup( Segment $source, Segment $target ): bool {
		$shape = static function ( Segment $segment ): array {
			$markup = array();

			foreach ( $segment->placeholders as $placeholder ) {
				$markup[ $placeholder->number ] = array( $placeholder->paired, $placeholder->markup );
			}

			ksort( $markup );

			return $markup;
		};

		return $shape( $source ) === $shape( $target );
	}
}
