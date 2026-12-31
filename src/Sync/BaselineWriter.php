<?php
/**
 * Builds the entries of new baselines.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Works out the entries of a new baseline after something was written to
 * a translation. Each action says which source parts advance, with the
 * text delivered for them; every other part keeps its accepted version, so
 * it stays outstanding. The written translation is then read back and each
 * entry is matched with the part that holds its text, so the baseline
 * describes the translation as it was actually saved.
 *
 * @phpstan-type Draft array{id:int|null,key:string,field:string,kind:string,hash:string,text:string,accepted:string|null,accepted_text:string|null,expect:string|null,delivered:string|null,target:string|null,target_hash:string|null,left_out:bool}
 */
final class BaselineWriter {

	/**
	 * Drafts for a copy: every part delivered as copied.
	 *
	 * @param SegmentedPost $source Source as copied, without its slug.
	 * @return list<Draft>
	 */
	public function for_copy( SegmentedPost $source ): array {
		$drafts = array();

		foreach ( $source->segments() as $segment ) {
			$drafts[] = self::delivered( null, $segment, $segment->text );
		}

		return $drafts;
	}

	/**
	 * Drafts for a translation being created from some parts: the parts sent
	 * are delivered, the others are stored as never delivered, holding the
	 * copied text until their translation arrives. Parts the copy lost while
	 * WordPress saved it get no draft: the copy holds no text of theirs, so
	 * an update inserts them as new parts.
	 *
	 * @param SegmentedPost        $source Source, without its slug.
	 * @param array<string,string> $texts  Texts delivered, by source key.
	 * @param array                $lost   Keys of the parts the copy lost.
	 * @phpstan-param list<string> $lost
	 * @return list<Draft>
	 */
	public function for_creation( SegmentedPost $source, array $texts, array $lost = array() ): array {
		$drafts = array();
		$lost   = array_flip( $lost );

		foreach ( $source->segments() as $segment ) {
			if ( isset( $lost[ $segment->key ] ) ) {
				continue;
			}

			if ( array_key_exists( $segment->key, $texts ) ) {
				$drafts[] = self::delivered( null, $segment, $texts[ $segment->key ] );
				continue;
			}

			$drafts[] = array(
				'id'            => null,
				'key'           => $segment->key,
				'field'         => $segment->field,
				'kind'          => $segment->kind,
				'hash'          => $segment->hash,
				'text'          => $segment->text,
				'accepted'      => null,
				'accepted_text' => null,
				'expect'        => $segment->text,
				'delivered'     => null,
				'target'        => null,
				'target_hash'   => null,
				'left_out'      => false,
			);
		}//end foreach

		return $drafts;
	}

	/**
	 * Drafts that acknowledge every part as it stands: each source part's
	 * current version is accepted against the translation's part that
	 * answers it, and parts without one count as left out. With texts, those
	 * parts are delivered with the new text instead.
	 *
	 * @param SyncState            $state State before; without a baseline, parts are matched by key.
	 * @param array<string,string> $texts New texts written, by source key.
	 * @return list<Draft>
	 */
	public function for_acknowledgement( SyncState $state, array $texts = array() ): array {
		$drafts = array();

		foreach ( $state->parts as $part ) {
			$segment = $state->source->segment( $part->key );

			if ( null === $segment ) {
				continue;
			}

			if ( array_key_exists( $part->key, $texts ) ) {
				$drafts[] = self::delivered( $part->entry?->id, $segment, $texts[ $part->key ] );
				continue;
			}

			$current  = null === $part->target ? null : $state->target?->segment( $part->target );
			$drafts[] = array(
				'id'            => $part->entry?->id,
				'key'           => $segment->key,
				'field'         => $segment->field,
				'kind'          => $segment->kind,
				'hash'          => $segment->hash,
				'text'          => $segment->text,
				'accepted'      => $segment->hash,
				'accepted_text' => $segment->text,
				'expect'        => $current?->text,
				'delivered'     => $current?->text,
				'target'        => null,
				'target_hash'   => null,
				'left_out'      => null === $current,
			);
		}//end foreach

		return $drafts;
	}

	/**
	 * Drafts after some parts were written. Advanced parts accept the
	 * source's current version with their new text; the others keep what
	 * they accepted. With `structure`, the baseline follows the source's
	 * current order (moves and removals were carried out); without it, the
	 * previous order stays, so moves and removals stay outstanding.
	 *
	 * @param SyncState            $state     State before the write.
	 * @param array<string,string> $advanced  New texts by source key.
	 * @param array<int,true>      $dropped   Entries no longer tracked: removed from the translation, or kept as its own content.
	 * @param bool                 $structure Whether moves and removals were carried out.
	 * @param string[]             $kept      Source keys whose current version is accepted with the translation's text as it is.
	 * @phpstan-param list<string> $kept
	 * @return list<Draft>
	 */
	public function for_update( SyncState $state, array $advanced, array $dropped, bool $structure, array $kept = array() ): array {
		$by_entry = array();
		$current  = array();
		$kept     = array_flip( $kept );

		foreach ( $state->parts as $part ) {
			$draft = isset( $kept[ $part->key ] ) ? $this->kept_draft( $state, $part ) : $this->current_draft( $state, $part, $advanced );

			if ( null === $draft ) {
				continue;
			}

			if ( null !== $part->entry ) {
				$by_entry[ $part->entry->id ] = $draft;
			}

			$current[ $part->key ] = $draft;
		}

		$removed = array();
		foreach ( $state->removed as $part ) {
			if ( null !== $part->entry && ! isset( $dropped[ $part->entry->id ] ) ) {
				$removed[ $part->entry->id ] = $this->carried( $state, $part->entry, $part->target );
			}
		}

		if ( $structure ) {
			return $this->with_carried( array_values( $current ), $removed, $state->baseline->entries ?? array() );
		}

		$drafts = array();
		foreach ( $state->baseline->entries ?? array() as $entry ) {
			if ( isset( $by_entry[ $entry->id ] ) ) {
				$drafts[] = $by_entry[ $entry->id ];
			} elseif ( isset( $removed[ $entry->id ] ) ) {
				$drafts[] = $removed[ $entry->id ];
			} elseif ( ! isset( $dropped[ $entry->id ] ) ) {
				$drafts[] = $this->carried( $state, $entry, null );
			}
		}

		// Parts delivered for the first time go after the part before them in the source.
		$previous = null;
		foreach ( $state->parts as $part ) {
			if ( null === $part->entry && isset( $current[ $part->key ] ) ) {
				$position = 0;

				foreach ( $drafts as $index => $draft ) {
					if ( null !== $previous && $draft['key'] === $previous ) {
						$position = $index + 1;
					}
				}

				array_splice( $drafts, $position, 0, array( $current[ $part->key ] ) );
			}

			if ( isset( $current[ $part->key ] ) ) {
				$previous = $part->key;
			}
		}

		return $drafts;
	}

	/**
	 * Put entries carried over (parts removed from the source that the
	 * translation still answers) back after the entry that preceded them
	 * before, so the entries keep following the translation's order.
	 *
	 * @param array[]          $drafts  Drafts of current parts, in source order.
	 * @param array<int,array> $carried Carried drafts by entry ID.
	 * @param BaselineEntry[]  $entries Entries of the previous baseline.
	 * @phpstan-param list<Draft> $drafts
	 * @phpstan-param array<int,Draft> $carried
	 * @phpstan-param list<BaselineEntry> $entries
	 * @return list<Draft>
	 */
	private function with_carried( array $drafts, array $carried, array $entries ): array {
		$previous = null;
		$present  = array_flip( array_filter( array_column( $drafts, 'id' ), 'is_int' ) );

		foreach ( $entries as $entry ) {
			if ( isset( $carried[ $entry->id ] ) ) {
				$position = 0;

				foreach ( $drafts as $index => $draft ) {
					if ( null !== $previous && $draft['id'] === $previous ) {
						$position = $index + 1;
						break;
					}
				}

				array_splice( $drafts, $position, 0, array( $carried[ $entry->id ] ) );
				$present[ $entry->id ] = true;
			}

			if ( isset( $present[ $entry->id ] ) ) {
				$previous = $entry->id;
			}
		}

		return $drafts;
	}

	/**
	 * Turn drafts into entries, matching each expected text with the part of
	 * the translation as saved.
	 *
	 * @param array[]       $drafts  Drafts in order.
	 * @phpstan-param list<Draft> $drafts
	 * @param SegmentedPost $written The translation as saved, without its slug.
	 * @param int           $last_id Highest entry ID used so far.
	 * @return list<BaselineEntry>
	 */
	public function entries( array $drafts, SegmentedPost $written, int $last_id ): array {
		$expected = array();
		$indexes  = array();

		foreach ( $drafts as $index => $draft ) {
			if ( null !== $draft['expect'] ) {
				$expected[] = new MatchItem( $draft['key'], MatchItem::text_hash( $draft['expect'] ), $draft['expect'], $draft['kind'], $draft['field'] );
				$indexes[]  = $index;
			}
		}

		$segments  = $written->segments();
		$alignment = ( new Matcher( true ) )->align( $expected, array_map( array( MatchItem::class, 'by_text' ), $segments ) );
		$found     = array();
		$places    = array();

		foreach ( $indexes as $position => $index ) {
			$new = $alignment->new_for( $position );

			if ( null !== $new ) {
				$found[ $index ]  = $segments[ $new ];
				$places[ $index ] = $new;
			}
		}

		$entries = array();

		foreach ( $drafts as $index => $draft ) {
			$id      = $draft['id'] ?? ++$last_id;
			$segment = $found[ $index ] ?? null;

			if ( null !== $draft['expect'] && null === $segment ) {
				// The text did not arrive in the translation: the part stays outstanding.
				$entries[] = new BaselineEntry( $id, $draft['key'], $draft['field'], $draft['kind'], $draft['hash'], $draft['text'], null, null, null, null, null );
				continue;
			}

			$entries[] = new BaselineEntry(
				$id,
				$draft['key'],
				$draft['field'],
				$draft['kind'],
				$draft['hash'],
				$draft['text'],
				$draft['accepted'],
				$draft['accepted_text'],
				null === $segment ? $draft['target'] : $segment->key,
				null === $segment ? $draft['target_hash'] : ( $draft['target_hash'] ?? $segment->hash ),
				$draft['delivered'],
				$draft['left_out'],
				$places[ $index ] ?? null
			);
		}//end foreach

		return $entries;
	}

	/**
	 * The draft of a current source part, or null when it has no entry and
	 * nothing was delivered for it.
	 *
	 * @param SyncState            $state    State before the write.
	 * @param PartState            $part     Part.
	 * @param array<string,string> $advanced New texts by source key.
	 * @return Draft|null
	 */
	private function current_draft( SyncState $state, PartState $part, array $advanced ): ?array {
		$segment = $state->source->segment( $part->key );

		if ( null === $segment ) {
			return null;
		}

		if ( array_key_exists( $part->key, $advanced ) ) {
			return self::delivered( $part->entry?->id, $segment, $advanced[ $part->key ] );
		}

		$entry = $part->entry;

		if ( null === $entry ) {
			return null;
		}

		$current = null === $part->target ? null : $state->target?->segment( $part->target );

		return array(
			'id'            => $entry->id,
			'key'           => $segment->key,
			'field'         => $segment->field,
			'kind'          => $segment->kind,
			'hash'          => $segment->hash,
			'text'          => $segment->text,
			'accepted'      => $entry->accepted,
			'accepted_text' => $entry->accepted_text,
			'expect'        => $entry->left_out ? null : $current?->text,
			'delivered'     => $entry->delivered,
			'target'        => $entry->target,
			'target_hash'   => $entry->target_hash,
			'left_out'      => $entry->left_out,
		);
	}

	/**
	 * The draft of a part whose current version is accepted with the
	 * translation's text as it is, or as left out when it has none.
	 *
	 * @param SyncState $state State before the write.
	 * @param PartState $part  Part.
	 * @return Draft|null
	 */
	private function kept_draft( SyncState $state, PartState $part ): ?array {
		$segment = $state->source->segment( $part->key );

		if ( null === $segment ) {
			return null;
		}

		$current = null === $part->target ? null : $state->target?->segment( $part->target );

		return array(
			'id'            => $part->entry?->id,
			'key'           => $segment->key,
			'field'         => $segment->field,
			'kind'          => $segment->kind,
			'hash'          => $segment->hash,
			'text'          => $segment->text,
			'accepted'      => $segment->hash,
			'accepted_text' => $segment->text,
			'expect'        => $current?->text,
			'delivered'     => $current?->text,
			'target'        => null,
			'target_hash'   => null,
			'left_out'      => null === $current,
		);
	}

	/**
	 * The draft of an entry carried over as it is.
	 *
	 * @param SyncState     $state  State before the write.
	 * @param BaselineEntry $entry  Entry.
	 * @param string|null   $target The translation's part that answers it now.
	 * @return Draft
	 */
	private function carried( SyncState $state, BaselineEntry $entry, ?string $target ): array {
		$current = null === $target ? null : $state->target?->segment( $target );

		return array(
			'id'            => $entry->id,
			'key'           => $entry->key,
			'field'         => $entry->field,
			'kind'          => $entry->kind,
			'hash'          => $entry->hash,
			'text'          => $entry->text,
			'accepted'      => $entry->accepted,
			'accepted_text' => $entry->accepted_text,
			'expect'        => $entry->left_out ? null : $current?->text,
			'delivered'     => $entry->delivered,
			'target'        => $entry->target,
			'target_hash'   => $entry->target_hash,
			'left_out'      => $entry->left_out,
		);
	}

	/**
	 * The draft of a part delivered with a text for its current version.
	 *
	 * @param int|null $id      Entry ID, null for a new entry.
	 * @param Segment  $segment Source part now.
	 * @param string   $text    Text delivered.
	 * @return Draft
	 */
	private static function delivered( ?int $id, Segment $segment, string $text ): array {
		return array(
			'id'            => $id,
			'key'           => $segment->key,
			'field'         => $segment->field,
			'kind'          => $segment->kind,
			'hash'          => $segment->hash,
			'text'          => $segment->text,
			'accepted'      => $segment->hash,
			'accepted_text' => $segment->text,
			'expect'        => $text,
			'delivered'     => $text,
			'target'        => null,
			'target_hash'   => null,
			'left_out'      => false,
		);
	}
}
