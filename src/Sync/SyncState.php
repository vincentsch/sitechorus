<?php
/**
 * Where a translation stands against its source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Security\HtmlFiltering;

/**
 * The result of comparing a translation with the source it tracks: the
 * display status, whether work is outstanding (separately from
 * publication), every source part's state, the parts removed from the
 * source, the decisions, the locks and the words that need translating, and
 * what the source changed around its texts that an update carries over
 * (`markup`), which counts as one part however much of it there is.
 *
 * No update writes into an adapted version, so none of its parts waits for
 * a decision: a part its person wrote whose original changed is one of the
 * parts that changed (`open_decisions()`, `changed_parts()`). The part
 * itself keeps its lock and its decision, so it can still be kept,
 * rewritten or translated on its own.
 *
 * @phpstan-import-type Lock from Record
 */
final class SyncState {

	public const STATUS_MISSING          = 'missing';
	public const STATUS_DRAFT            = 'draft';
	public const STATUS_UNKNOWN_BASELINE = 'unknown_baseline';
	public const STATUS_OUTDATED         = 'outdated';
	public const STATUS_UP_TO_DATE       = 'up_to_date';

	/**
	 * What `outline()` found.
	 *
	 * @var Outline|null
	 */
	private ?Outline $outline = null;

	/**
	 * Create a state.
	 *
	 * @param string             $status             Display status.
	 * @param bool               $needs_update       Whether work is outstanding.
	 * @param PartState[]        $parts              Current source parts, in source order.
	 * @param PartState[]        $removed            Parts removed from the source that the translation still answers.
	 * @param array<int,Lock>    $locks              Locks by baseline entry ID.
	 * @param int                $words              Words that need translating.
	 * @param SegmentedPost      $source             The source as compared.
	 * @param SegmentedPost|null $target             The translation as compared.
	 * @param Baseline|null      $baseline           The current baseline.
	 * @param string             $source_fingerprint Source fingerprint.
	 * @param string             $target_fingerprint Translation fingerprint.
	 * @param bool               $adapted            Whether the translation is an adapted version.
	 * @param array[]            $markup             What the source changed around its texts (`MarkupChanges`).
	 * @phpstan-param list<PartState> $parts
	 * @phpstan-param list<PartState> $removed
	 * @phpstan-param list<array{change:string,what:string,source:string|null,target:string|null}> $markup
	 */
	public function __construct(
		public readonly string $status,
		public readonly bool $needs_update,
		public readonly array $parts,
		public readonly array $removed,
		public readonly array $locks,
		public readonly int $words,
		public readonly SegmentedPost $source,
		public readonly ?SegmentedPost $target,
		public readonly ?Baseline $baseline,
		public readonly string $source_fingerprint,
		public readonly string $target_fingerprint,
		public readonly bool $adapted = false,
		public readonly array $markup = array()
	) {
	}

	/**
	 * This state with what the source changed around its texts.
	 *
	 * @param array[] $markup Changes.
	 * @phpstan-param list<array{change:string,what:string,source:string|null,target:string|null}> $markup
	 * @return self
	 */
	public function with_markup( array $markup ): self {
		if ( array() === $markup ) {
			return $this;
		}

		return new self( self::STATUS_UP_TO_DATE === $this->status ? self::STATUS_OUTDATED : $this->status, true, $this->parts, $this->removed, $this->locks, $this->words, $this->source, $this->target, $this->baseline, $this->source_fingerprint, $this->target_fingerprint, $this->adapted, $markup );
	}

	/**
	 * The parts that need a decision.
	 *
	 * @return list<PartState>
	 */
	public function conflicts(): array {
		return array_values( array_filter( array_merge( $this->parts, $this->removed ), static fn ( PartState $part ): bool => null !== $part->decision ) );
	}

	/**
	 * How many parts wait for a person's decision before an update can
	 * write them. None in an adapted version, which no update writes.
	 *
	 * @return int
	 */
	public function open_decisions(): int {
		return $this->standing()['decisions'];
	}

	/**
	 * How many parts changed in the source, are new or are gone since the
	 * translation was made. Moves never count, and parts that wait for a
	 * decision are counted there instead (`open_decisions()`). A text written
	 * anew counts once (`rewritten()`), and what changed around the texts
	 * counts as one part.
	 *
	 * @return int
	 */
	public function changed_parts(): int {
		return $this->standing()['changed_parts'];
	}

	/**
	 * Texts written anew: a new part of the source in the place of one of the
	 * same kind that is gone, both between the same others. For people that
	 * is one change.
	 *
	 * @return array<string,PartState> The part that is gone by the key of the new one.
	 */
	public function rewritten(): array {
		if ( array() === $this->removed || null === $this->baseline ) {
			return array();
		}

		$added  = array();
		$known  = array();
		$before = 0;

		foreach ( $this->parts as $part ) {
			if ( null !== $part->entry ) {
				$before           = $part->entry->id;
				$known[ $before ] = true;
			} elseif ( 'content' === $part->field ) {
				$added[ $before . ' ' . $part->kind ][] = $part->key;
			}
		}

		$places = array();
		$before = 0;

		foreach ( $this->baseline->entries as $entry ) {
			$before               = isset( $known[ $entry->id ] ) ? $entry->id : $before;
			$places[ $entry->id ] = $before;
		}

		$pairs = array();

		foreach ( $this->removed as $part ) {
			$place = null === $part->entry || null !== $part->decision || 'content' !== $part->field ? '' : ( $places[ $part->entry->id ] ?? 0 ) . ' ' . $part->kind;
			$key   = isset( $added[ $place ] ) ? array_shift( $added[ $place ] ) : null;

			if ( null !== $key ) {
				$pairs[ $key ] = $part;
			}
		}

		return $pairs;
	}

	/**
	 * A decision by its key.
	 *
	 * @param string $key Decision key.
	 * @return PartState|null
	 */
	public function conflict( string $key ): ?PartState {
		foreach ( $this->conflicts() as $part ) {
			if ( $part->decision_key() === $key ) {
				return $part;
			}
		}

		return null;
	}

	/**
	 * A current source part by key.
	 *
	 * @param string $key Source key.
	 * @return PartState|null
	 */
	public function part( string $key ): ?PartState {
		foreach ( $this->parts as $part ) {
			if ( $part->key === $key ) {
				return $part;
			}
		}

		return null;
	}

	/**
	 * The source's markup part by part as the translation was last updated
	 * to it, null when nobody noted it.
	 *
	 * @return Outline|null
	 */
	public function outline(): ?Outline {
		$before = $this->baseline?->markup?->outline;

		if ( null === $before || null === $this->target ) {
			return $before;
		}

		$there = array();

		foreach ( $this->parts as $part ) {
			if ( null !== $part->target && null !== $part->entry ) {
				$there[ $part->target ] = $part->entry->id;
			}
		}

		$this->outline ??= $before->without_rests( $this->source->content(), $this->target->content(), $there );

		return $this->outline;
	}

	/**
	 * The fields WordPress took HTML from when it saved the translation, and
	 * that no update made whole since. A title or an excerpt that a person
	 * changed since is theirs, so it is none of them.
	 *
	 * @return list<string> Of `title`, `excerpt` and `content`.
	 */
	public function lost_fields(): array {
		$lost = array();

		foreach ( $this->baseline->markup->lost ?? array() as $field => $hash ) {
			if ( 'content' === $field || KnownMarkup::hash( $this->target?->field( $field )->content ?? '' ) === $hash ) {
				$lost[] = $field;
			}
		}

		return $lost;
	}

	/**
	 * Whether the source has something the translation does not have: around
	 * its texts, a part that was never put in, or HTML in a part whose text
	 * is there, once WordPress took some from its field.
	 *
	 * @param string[] $written Source keys of parts that get a new text now, and with it the HTML in them.
	 * @phpstan-param list<string> $written
	 * @param bool     $around  Whether what is around the texts comes along now too.
	 * @return bool
	 */
	public function lacks_markup( array $written = array(), bool $around = false ): bool {
		$lost = array_flip( $this->lost_fields() );

		foreach ( $this->parts as $part ) {
			$lacks = null === $part->target ? PartState::ADDED === $part->state : isset( $lost[ $part->field ] ) && $this->is_stripped( $part );

			if ( $lacks && ! in_array( $part->key, $written, true ) ) {
				return true;
			}
		}

		return ! $around && array() !== $this->markup;
	}

	/**
	 * Whether the translation has the text of a part, but not all the HTML
	 * the source has in it.
	 *
	 * @param PartState $part Part.
	 * @return bool
	 */
	private function is_stripped( PartState $part ): bool {
		if ( ! in_array( $part->state, array( PartState::ADDED, PartState::CHANGED ), true ) ) {
			return false;
		}

		$there = array_column( $this->target?->segment( (string) $part->target )->placeholders ?? array(), 'markup' );

		foreach ( $this->source->segment( $part->key )->placeholders ?? array() as $placeholder ) {
			$found = array_key_first( array_filter( $there, static fn ( string $markup ): bool => HtmlFiltering::are_alike( $placeholder->markup, $markup ) ) );

			if ( null === $found ) {
				return true;
			}

			unset( $there[ $found ] );
		}

		return false;
	}

	/**
	 * The keys among texts just written that the translation does not read
	 * back as delivered parts, such as a text whose added blank line split
	 * it in two. Such a part still counts as never delivered.
	 *
	 * @param string[] $keys Source keys written.
	 * @phpstan-param list<string> $keys
	 * @return list<string>
	 */
	public function not_kept( array $keys ): array {
		$lost = array();

		foreach ( $keys as $key ) {
			$part = $this->part( $key );

			if ( null !== $part && PartState::ADDED === $part->state ) {
				$lost[] = $key;
			}
		}

		return $lost;
	}

	/**
	 * What changed in the source since the translation was made. Locked
	 * parts appear under `conflicts` instead. `markup` is what changed
	 * around the texts: what happened, what it is, and what to find it by.
	 *
	 * @return array{changed:list<array<string,mixed>>,added:list<array<string,mixed>>,moved:list<array<string,mixed>>,removed:list<array<string,mixed>>,markup:list<array{change:string,what:string,about:string}>}
	 */
	public function change_set(): array {
		$set = array(
			'changed' => array(),
			'added'   => array(),
			'moved'   => array(),
			'removed' => array(),
			'markup'  => array_map(
				static fn ( array $change ): array => array(
					'change' => $change['change'],
					'what'   => $change['what'],
					'about'  => $change['about'],
				),
				MarkupNames::of( $this )
			),
		);

		foreach ( array_merge( $this->parts, $this->removed ) as $part ) {
			if ( null !== $part->decision || ! in_array( $part->state, array( PartState::CHANGED, PartState::ADDED, PartState::MOVED, PartState::REMOVED ), true ) ) {
				continue;
			}

			$item = array(
				'key'    => $part->key,
				'kind'   => $part->kind,
				'target' => $part->target,
			);

			if ( PartState::CHANGED === $part->state ) {
				$item += array(
					'before' => $part->before,
					'after'  => $part->after,
				);
			} elseif ( PartState::ADDED === $part->state ) {
				$item += array(
					'text'            => $part->after,
					'never_delivered' => null !== $part->entry,
				);
			} elseif ( PartState::REMOVED === $part->state ) {
				$item += array( 'before' => $part->before );
			}

			$set[ $part->state ][] = $item;

			if ( $part->moved && PartState::MOVED !== $part->state ) {
				$set['moved'][] = array(
					'key'    => $part->key,
					'kind'   => $part->kind,
					'target' => $part->target,
				);
			}
		}//end foreach

		return $set;
	}

	/**
	 * The decisions as plain data.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function conflict_list(): array {
		return array_map( fn ( PartState $part ): array => $this->decision_entry( $part ), $this->conflicts() );
	}

	/**
	 * Where the translation stands now: its status, whether work is
	 * outstanding, its parts with a decision (`conflicts`), how many wait
	 * for one (`decisions`), whether parts other than those need work
	 * (`changes`), and how many of them changed (`changed_parts`).
	 *
	 * @return array{status:string,needs_update:bool,conflicts:list<array<string,mixed>>,decisions:int,changes:bool,changed_parts:int}
	 */
	public function standing(): array {
		return $this->standing_without( null );
	}

	/**
	 * Where the translation would stand once one decision is settled, as
	 * `Status::compare()` would then decide it: every other part that needs
	 * work still does, and the decided part needs none afterwards: a kept or
	 * rewritten part stays locked, and a locked part never counts as moved;
	 * a part the original no longer has leaves the tracking. Stores nothing.
	 *
	 * @param string $decision_key Key of the decision being settled.
	 * @return array{status:string,needs_update:bool,conflicts:list<array<string,mixed>>,decisions:int,changes:bool,changed_parts:int}
	 */
	public function after_decision( string $decision_key ): array {
		return $this->standing_without( $this->conflict( $decision_key ) );
	}

	/**
	 * Where the translation stands without one decision.
	 *
	 * @param PartState|null $decided The decision taken out (this state's own part object), or null for none.
	 * @return array{status:string,needs_update:bool,conflicts:list<array<string,mixed>>,decisions:int,changes:bool,changed_parts:int}
	 */
	private function standing_without( ?PartState $decided ): array {
		$decisions = array();
		$waiting   = 0;
		$changes   = array() !== $this->markup;
		$changed   = ( $changes ? 1 : 0 ) - count( $this->rewritten() );

		foreach ( array_merge( $this->parts, $this->removed ) as $part ) {
			// Keys are positional, so a removed part may share the decided part's key: only that very part leaves.
			if ( $part === $decided ) {
				continue;
			}

			if ( null !== $part->decision ) {
				$decisions[] = $part;

				if ( ! $this->adapted ) {
					++$waiting;
					continue;
				}
			}

			$changes  = $changes || $part->is_outstanding();
			$changed += in_array( $part->state, array( PartState::CHANGED, PartState::ADDED, PartState::REMOVED ), true ) ? 1 : 0;
		}//end foreach

		$needs_update = $changes || $waiting > 0;
		$status       = $this->status;

		if ( null !== $decided && in_array( $status, array( self::STATUS_OUTDATED, self::STATUS_UP_TO_DATE ), true ) ) {
			$status = $needs_update ? self::STATUS_OUTDATED : self::STATUS_UP_TO_DATE;
		}

		return array(
			'status'        => $status,
			'needs_update'  => null === $decided ? $this->needs_update : $needs_update,
			'conflicts'     => array_map( fn ( PartState $part ): array => $this->decision_entry( $part ), $decisions ),
			'decisions'     => $waiting,
			'changes'       => $changes,
			'changed_parts' => $changed,
		);
	}

	/**
	 * One decision as plain data.
	 *
	 * @param PartState $part Part that needs a decision.
	 * @return array<string,mixed>
	 */
	private function decision_entry( PartState $part ): array {
		$target = null === $part->target || null === $this->target ? null : $this->target->segment( $part->target );

		return array(
			'key'         => $part->decision_key(),
			'reason'      => $part->decision,
			'kind'        => $part->kind,
			'lock'        => $part->lock,
			'locked_at'   => '' === $part->locked_at ? null : $part->locked_at,
			'before'      => $part->before,
			'after'       => $part->after,
			'translation' => $target?->text,
			'target'      => $part->target,
		);
	}
}
