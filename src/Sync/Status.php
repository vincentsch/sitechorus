<?php
/**
 * Computes where a translation stands.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Compares a translation with the source it tracks, through its baseline:
 *
 * 1. the matcher follows each baseline entry to the source part it now is
 *    (accepted version against current version gives changed, moved,
 *    added and removed parts);
 * 2. the matcher follows each delivered part to the translation's part it
 *    now is, so parts a person edited or deleted are locked;
 * 3. a locked part whose source changed, or whose source part was removed,
 *    needs a person's decision;
 * 4. when the source's markup changed, the planner says what of it an
 *    update would carry over.
 *
 * The display status is the first that applies: draft (not published),
 * not checked yet (no baseline), outdated, up to date. Whether work is
 * outstanding (`needs_update`) is separate from publication, so a draft that
 * fell behind is still found.
 *
 * @phpstan-import-type Lock from Record
 */
final class Status {

	/**
	 * Compare a translation with its source.
	 *
	 * @param SegmentedPost      $source    The source now, without its slug.
	 * @param SegmentedPost|null $target    The translation now, without its slug; null when it does not exist.
	 * @param Baseline|null      $baseline  The current baseline.
	 * @param array<int,Lock>    $locks     Stored locks by entry ID.
	 * @param bool               $published Whether the translation is published.
	 * @param string             $now       Time for newly detected locks (ISO 8601 UTC).
	 * @param bool               $adapted   Whether the translation is an adapted version.
	 * @return SyncState
	 */
	public function compare( SegmentedPost $source, ?SegmentedPost $target, ?Baseline $baseline, array $locks, bool $published, string $now, bool $adapted = false ): SyncState {
		$source_fingerprint = Fingerprint::source( $source );

		if ( null === $target ) {
			return new SyncState( SyncState::STATUS_MISSING, false, array(), array(), array(), 0, $source, null, $baseline, $source_fingerprint, '' );
		}

		if ( null === $baseline ) {
			return $this->without_baseline( $source, $target, $published, $source_fingerprint, $adapted );
		}

		$entries  = $baseline->entries;
		$segments = $source->segments();
		$current  = $target->segments();
		$by_entry = ( new Matcher() )->align(
			array_map( static fn ( BaselineEntry $entry ): MatchItem => $entry->source_item(), $entries ),
			array_map( array( MatchItem::class, 'of' ), $segments )
		);

		$written   = self::in_target_order( $entries );
		$by_target = ( new Matcher( true, true ) )->align(
			array_map( static fn ( BaselineEntry $entry ): MatchItem => $entry->target_item(), $written ),
			array_map( array( MatchItem::class, 'of' ), $current )
		);

		// Each entry's part in the translation now.
		$targets = array();
		foreach ( $written as $index => $entry ) {
			$now_index = $by_target->new_for( $index );

			if ( null !== $now_index ) {
				$targets[ $entry->id ] = $current[ $now_index ];
			}
		}

		$found = $this->locks( $entries, $targets, $locks, $now );
		$parts = array();
		$words = 0;

		foreach ( $segments as $index => $segment ) {
			$old   = $by_entry->old_for( $index );
			$entry = null === $old ? null : $entries[ $old ];
			$part  = $this->part( $segment, $entry, null === $entry ? null : ( $targets[ $entry->id ] ?? null ), null === $old ? null : $by_entry->type_of( $old ), null === $entry ? null : ( $found[ $entry->id ] ?? null ) );
			$held  = $adapted || null !== $part->lock || PartState::CHANGED !== $part->state || null === $entry || ! isset( $targets[ $entry->id ] ) ? null : Relinked::text( $source, $segment, $target, $targets[ $entry->id ], $entry );
			$part  = null === $held ? $part : $part->with_text_kept( $held );

			if ( null === $part->lock && in_array( $part->state, array( PartState::CHANGED, PartState::ADDED ), true ) ) {
				$words += Words::in( $segment->text );
			}

			$parts[] = $part;
		}

		$removed = array();
		foreach ( $by_entry->removed() as $old ) {
			$part = $this->removed_part( $entries[ $old ], $targets[ $entries[ $old ]->id ] ?? null, $found[ $entries[ $old ]->id ] ?? null );

			if ( null !== $part ) {
				$removed[] = $part;
			}
		}

		$needs_update = false;
		foreach ( array_merge( $parts, $removed ) as $part ) {
			$needs_update = $needs_update || $part->is_outstanding();
		}

		if ( ! $published ) {
			$status = SyncState::STATUS_DRAFT;
		} else {
			$status = $needs_update ? SyncState::STATUS_OUTDATED : SyncState::STATUS_UP_TO_DATE;
		}

		$state = new SyncState( $status, $needs_update, $parts, $removed, $found, $words, $source, $target, $baseline, $source_fingerprint, Fingerprint::target( $target, $found ), $adapted );

		return $state->with_markup( ( new Planner() )->markup_changes( $state ) );
	}

	/**
	 * The state when there is no baseline: nothing is known, and each part is
	 * matched to the translation's part with the same key where the structure allows.
	 *
	 * @param SegmentedPost $source             Source.
	 * @param SegmentedPost $target             Translation.
	 * @param bool          $published          Whether the translation is published.
	 * @param string        $source_fingerprint Source fingerprint.
	 * @param bool          $adapted            Whether the translation is an adapted version.
	 * @return SyncState
	 */
	private function without_baseline( SegmentedPost $source, SegmentedPost $target, bool $published, string $source_fingerprint, bool $adapted ): SyncState {
		$parts = array();

		foreach ( $source->segments() as $segment ) {
			$counterpart = $target->segment( $segment->key );
			$parts[]     = new PartState( $segment->key, $segment->field, $segment->kind, PartState::UNKNOWN, null, null !== $counterpart && $counterpart->kind === $segment->kind ? $counterpart->key : null, null, '', null, $segment->text, null );
		}

		return new SyncState(
			$published ? SyncState::STATUS_UNKNOWN_BASELINE : SyncState::STATUS_DRAFT,
			false,
			$parts,
			array(),
			array(),
			0,
			$source,
			$target,
			null,
			$source_fingerprint,
			Fingerprint::target( $target, array() ),
			$adapted
		);
	}

	/**
	 * Entries with a part in the translation, in the order those parts had
	 * when the baseline was written. Entries without a known position follow
	 * the entry before them.
	 *
	 * @param BaselineEntry[] $entries Entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 * @return list<BaselineEntry>
	 */
	private static function in_target_order( array $entries ): array {
		$ordered = array();
		$last    = -1.0;
		$step    = 0;

		foreach ( $entries as $entry ) {
			if ( null === $entry->target ) {
				continue;
			}

			if ( null !== $entry->position ) {
				$last = (float) $entry->position;
				$step = 0;
				$sort = $last;
			} else {
				$sort = $last + ( ++$step ) / 1000;
			}

			$ordered[] = array( $sort, count( $ordered ), $entry );
		}

		usort( $ordered, static fn ( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );

		return array_map( static fn ( array $item ): BaselineEntry => $item[2], $ordered );
	}

	/**
	 * Locks by entry: parts whose text differs from what was delivered, parts
	 * a person deleted, parts left out, and stored locks (such as a text a
	 * person saved through the side by side screen).
	 *
	 * @param BaselineEntry[]    $entries Baseline entries.
	 * @param array<int,Segment> $targets The translation's part of each entry now.
	 * @param array<int,Lock>    $stored  Stored locks.
	 * @param string             $now     Time for new locks.
	 * @phpstan-param list<BaselineEntry> $entries
	 * @return array<int,Lock>
	 */
	private function locks( array $entries, array $targets, array $stored, string $now ): array {
		$locks = array();

		foreach ( $entries as $entry ) {
			$target = $targets[ $entry->id ] ?? null;
			$kind   = null;

			if ( $entry->left_out || ( null !== $entry->target && null === $target ) ) {
				$kind = PartState::LOCK_REMOVED;
			} elseif ( null !== $target && $target->hash !== $entry->target_hash ) {
				$kind = PartState::LOCK_EDITED;
			} elseif ( isset( $stored[ $entry->id ] ) ) {
				$kind = $stored[ $entry->id ]['kind'];
			}

			if ( null === $kind ) {
				continue;
			}

			$locks[ $entry->id ] = array(
				'kind' => $kind,
				'key'  => null !== $target ? $target->key : (string) $entry->target,
				'at'   => '' !== ( $stored[ $entry->id ]['at'] ?? '' ) ? $stored[ $entry->id ]['at'] : $now,
			);
		}//end foreach

		return $locks;
	}

	/**
	 * The state of a current source part.
	 *
	 * @param Segment            $segment The source part now.
	 * @param BaselineEntry|null $entry   Entry that answers it.
	 * @param Segment|null       $target  The translation's part that answers it.
	 * @param string|null        $paired  How the matcher paired it.
	 * @param Lock|null          $lock    Its lock.
	 * @return PartState
	 */
	private function part( Segment $segment, ?BaselineEntry $entry, ?Segment $target, ?string $paired, ?array $lock ): PartState {
		$lock_kind = $lock['kind'] ?? null;
		$before    = $entry?->accepted_text;

		if ( null === $entry || ! $entry->is_delivered() ) {
			$state = PartState::ADDED;
		} elseif ( $entry->accepted !== $segment->hash ) {
			$state = PartState::CHANGED;
		} elseif ( Alignment::MOVED === $paired && null === $lock_kind ) {
			$state = PartState::MOVED;
		} else {
			$state = PartState::UNCHANGED;
		}

		$decision = null;
		if ( null !== $lock_kind && in_array( $state, array( PartState::CHANGED, PartState::ADDED ), true ) ) {
			$decision = PartState::LOCK_EDITED === $lock_kind ? PartState::DECISION_CHANGED : PartState::DECISION_REMOVED_BY_HAND;
		}

		return new PartState( $segment->key, $segment->field, $segment->kind, $state, $entry, $target?->key, $lock_kind, $lock['at'] ?? '', $before, $segment->text, $decision, Alignment::MOVED === $paired && null === $lock_kind && null !== $target );
	}

	/**
	 * The state of a part removed from the source, or null when the
	 * translation no longer has it either.
	 *
	 * @param BaselineEntry $entry  Its entry.
	 * @param Segment|null  $target The translation's part that answers it.
	 * @param Lock|null     $lock   Its lock.
	 * @return PartState|null
	 */
	private function removed_part( BaselineEntry $entry, ?Segment $target, ?array $lock ): ?PartState {
		$lock_kind = $lock['kind'] ?? null;

		if ( null === $target || PartState::LOCK_REMOVED === $lock_kind ) {
			return null;
		}

		$decision = PartState::LOCK_EDITED === $lock_kind ? PartState::DECISION_REMOVED_IN_ORIGINAL : null;

		return new PartState( $entry->key, $entry->field, $entry->kind, PartState::REMOVED, $entry, $target->key, $lock_kind, $lock['at'] ?? '', $entry->accepted_text ?? $entry->text, null, $decision );
	}
}
