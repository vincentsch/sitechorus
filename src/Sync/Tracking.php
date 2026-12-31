<?php
/**
 * Keeps track of translations and their baselines.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The lower layer of the sync engine: records, baselines, snapshots of
 * posts, computing and caching a translation's state, and writing new
 * baselines. It checks no permissions; the services above it do.
 *
 * @phpstan-import-type Lock from Record
 * @phpstan-import-type Draft from BaselineWriter
 */
final class Tracking {

	/**
	 * Records table.
	 *
	 * @var RecordsTable
	 */
	private RecordsTable $records;

	/**
	 * Baselines table.
	 *
	 * @var BaselinesTable
	 */
	private BaselinesTable $baselines;

	/**
	 * Post segmenter.
	 *
	 * @var PostSegmenter
	 */
	private PostSegmenter $segmenter;

	/**
	 * Status computation.
	 *
	 * @var Status
	 */
	private Status $status;

	/**
	 * Baseline entries.
	 *
	 * @var BaselineWriter
	 */
	private BaselineWriter $writer;

	/**
	 * Create the service.
	 *
	 * @param RecordsTable|null   $records   Records table.
	 * @param BaselinesTable|null $baselines Baselines table.
	 * @param PostSegmenter|null  $segmenter Post segmenter.
	 * @param Status|null         $status    Status computation.
	 * @param BaselineWriter|null $writer    Baseline entries.
	 */
	public function __construct( ?RecordsTable $records = null, ?BaselinesTable $baselines = null, ?PostSegmenter $segmenter = null, ?Status $status = null, ?BaselineWriter $writer = null ) {
		$this->records   = $records ?? new RecordsTable();
		$this->baselines = $baselines ?? new BaselinesTable();
		$this->segmenter = $segmenter ?? new PostSegmenter();
		$this->status    = $status ?? new Status();
		$this->writer    = $writer ?? new BaselineWriter();
	}

	/**
	 * The records table.
	 *
	 * @return RecordsTable
	 */
	public function records(): RecordsTable {
		return $this->records;
	}

	/**
	 * The baselines table.
	 *
	 * @return BaselinesTable
	 */
	public function baselines(): BaselinesTable {
		return $this->baselines;
	}

	/**
	 * The baseline entries builder.
	 *
	 * @return BaselineWriter
	 */
	public function writer(): BaselineWriter {
		return $this->writer;
	}

	/**
	 * A post as tracked: segmented without its slug, which updates never change.
	 *
	 * @param WP_Post $post Post.
	 * @return SegmentedPost
	 * @throws ServiceError When the post's format cannot be read.
	 */
	public function snapshot( WP_Post $post ): SegmentedPost {
		return $this->segmenter->segment( $post, false );
	}

	/**
	 * The record of a translation.
	 *
	 * @param int $target_id Translation post ID.
	 * @return Record|null
	 */
	public function record( int $target_id ): ?Record {
		return $this->records->for_target( $target_id );
	}

	/**
	 * The record of a translation, created when the post is a translation
	 * (it has a source and a group) and has none yet.
	 *
	 * @param int $target_id Translation post ID.
	 * @return Record
	 * @throws ServiceError `sitechorus_not_a_translation` when the post tracks no source.
	 */
	public function ensure_record( int $target_id ): Record {
		$meta   = GroupMeta::read( ObjectRef::post( $target_id ) );
		$record = $this->records->for_target( $target_id );

		if ( null === $meta['group'] || null === $meta['source_id'] || GroupMeta::ROLE_ORIGINAL === $meta['role'] ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_a_translation',
				/* translators: %d: Post ID. */
				sprintf( __( 'Post %d is not a translation of another post, so there is nothing to compare it with.', 'sitechorus' ), $target_id ),
				array( 'post' => $target_id )
			);
			throw $refusal;
		}

		if ( null !== $record ) {
			if ( $record->source_id !== $meta['source_id'] ) {
				$this->retarget( $record, $meta['source_id'] );
				$record = $this->records->for_target( $target_id ) ?? $record;
			}

			return $record;
		}

		$post = get_post( $target_id );

		return $this->records->create( $target_id, $meta['source_id'], $post instanceof WP_Post ? (string) ( new ObjectEditions() )->of_post( $post ) : '' );
	}

	/**
	 * The current baseline of a record.
	 *
	 * @param Record $record Record.
	 * @return Baseline|null
	 */
	public function baseline( Record $record ): ?Baseline {
		return $record->has_baseline() ? $this->baselines->find( $record->baseline_id ) : null;
	}

	/**
	 * Drop the cached copies of a translation and of the post it tracks,
	 * with their meta, so the next reads see what other requests saved. Run
	 * under the translation's lock before checking that nothing changed.
	 *
	 * @param int $target_id Translation post ID.
	 */
	public function reload( int $target_id ): void {
		clean_post_cache( $target_id );

		$record = $this->records->for_target( $target_id );
		$source = null !== $record ? $record->source_id : GroupMeta::read( ObjectRef::post( $target_id ) )['source_id'];

		if ( null !== $source && $source > 0 ) {
			clean_post_cache( $source );
		}
	}

	/**
	 * Compute where a translation stands now.
	 *
	 * @param Record             $record Record.
	 * @param SegmentedPost|null $source The source already segmented, when known.
	 * @return SyncState
	 * @throws ServiceError When the source or the translation no longer exists, or cannot be read.
	 */
	public function state( Record $record, ?SegmentedPost $source = null ): SyncState {
		$source_post = get_post( $record->source_id );
		$target_post = get_post( $record->target_id );

		if ( ! $source_post instanceof WP_Post || ! $target_post instanceof WP_Post ) {
			$refusal = ServiceError::not_found(
				'sitechorus_object_not_found',
				__( 'The translation or the post it was made from no longer exists.', 'sitechorus' ),
				array(
					'post'   => $record->target_id,
					'source' => $record->source_id,
				)
			);
			throw $refusal;
		}

		return $this->status->compare(
			$source ?? $this->snapshot( $source_post ),
			$this->snapshot( $target_post ),
			$this->baseline( $record ),
			$record->locks,
			'publish' === $target_post->post_status,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
			GroupMeta::is_adaptation( ObjectRef::post( $record->target_id ) )
		);
	}

	/**
	 * Recompute a translation's state and store it in its record. Skipped
	 * when neither side changed since the last computation.
	 *
	 * @param Record             $record Record.
	 * @param SegmentedPost|null $source The source already segmented, when known.
	 * @param bool               $force  Compute even when nothing seems to have changed.
	 * @return SyncState|null Null when skipped.
	 */
	public function refresh( Record $record, ?SegmentedPost $source = null, bool $force = false ): ?SyncState {
		if ( ! $force && null !== $source && '' !== $record->source_fingerprint && Fingerprint::source( $source ) === $record->source_fingerprint ) {
			return null;
		}

		$state = $this->state( $record, $source );
		$this->store( $record, $state );

		return $state;
	}

	/**
	 * Store a computed state in a record.
	 *
	 * @param Record    $record Record.
	 * @param SyncState $state  State.
	 */
	public function store( Record $record, SyncState $state ): void {
		$this->records->save_state(
			$record->id,
			$state->status,
			$state->needs_update,
			$state->open_decisions(),
			$state->words,
			$state->locks,
			$state->source_fingerprint,
			$state->target_fingerprint,
			$state->changed_parts()
		);
	}

	/**
	 * Write a new current baseline after the translation was saved, carry
	 * the locks over and store the new state.
	 *
	 * @param Record                                      $record   Record.
	 * @param SyncState                                   $before   State before the write.
	 * @param array[]                                     $drafts   Drafts of the new entries.
	 * @phpstan-param list<Draft> $drafts
	 * @param Actor                                       $actor    Who wrote it.
	 * @param string                                      $source   Translation source: `manual`, `agent`, ...
	 * @param array<string,list<int>|list<string>|string> $locks `lock` (source keys a person wrote, locked as edited), `unlock` (source keys whose lock ends), `drop` (entry IDs no longer tracked), `lost` (the fields WordPress took HTML from, when that is not what the last baseline says), `job_item`.
	 * @param bool                                        $markup   Whether the translation answers the source's markup as it is now, not only some of its texts.
	 * @return array{baseline:Baseline,state:SyncState}
	 */
	public function commit( Record $record, SyncState $before, array $drafts, Actor $actor, string $source, array $locks = array(), bool $markup = true ): array {
		$target_post = get_post( $record->target_id );
		$source_post = get_post( $record->source_id );

		if ( ! $target_post instanceof WP_Post || ! $source_post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The translation or the post it was made from no longer exists.', 'sitechorus' ) );
			throw $refusal;
		}

		$written = $this->snapshot( $target_post );
		$entries = $this->writer->entries( $drafts, $written, $before->baseline?->last_entry_id() ?? 0 );
		$lock    = array_flip( (array) ( $locks['lock'] ?? array() ) );
		$unlock  = array_flip( (array) ( $locks['unlock'] ?? array() ) );
		$drop    = array_flip( (array) ( $locks['drop'] ?? array() ) );
		$now     = gmdate( 'Y-m-d\TH:i:s\Z' );
		$kept    = array();
		$lost    = array();

		foreach ( isset( $locks['lost'] ) ? (array) $locks['lost'] : self::still_lost( $before, $written, $markup ) as $field ) {
			$lost[ (string) $field ] = KnownMarkup::hash( $written->field( (string) $field )->content ?? '' );
		}

		foreach ( $entries as $entry ) {
			if ( isset( $lock[ $entry->key ] ) && null !== $entry->target ) {
				$kept[ $entry->id ] = array(
					'kind' => PartState::LOCK_EDITED,
					'key'  => $entry->target,
					'at'   => $now,
				);
				continue;
			}

			$previous = $before->locks[ $entry->id ] ?? null;

			if ( null !== $previous && ! isset( $unlock[ $entry->key ] ) && ! isset( $drop[ $entry->id ] ) ) {
				$kept[ $entry->id ] = $previous;
			}
		}

		$baseline = new Baseline(
			Ulid::generate()->to_string(),
			$record->id,
			Baseline::CURRENT,
			$written->format->value,
			$entries,
			$before->source_fingerprint,
			Fingerprint::target( $written, $kept ),
			gmdate( 'Y-m-d H:i:s' ),
			$actor->user_id,
			$actor->channel,
			$source,
			is_string( $locks['job_item'] ?? null ) ? $locks['job_item'] : '',
			array(),
			KnownMarkup::of( $before->source->content(), $written->content(), $before->baseline?->markup, self::outline( $before, $entries, $markup ), $lost )
		);

		$this->baselines->add_current( $baseline );
		$this->records->set_baseline( $record->id, $baseline->id, $source, $kept );

		$fresh = $this->records->for_target( $record->target_id ) ?? $record;
		$state = $this->status->compare( $before->source, $written, $baseline, $fresh->locks, 'publish' === $target_post->post_status, $now, $before->adapted );
		$this->store( $fresh, $state );

		return array(
			'baseline' => $baseline,
			'state'    => $state,
		);
	}

	/**
	 * The fields that still lack HTML WordPress took once a translation was
	 * written: all of them until it was updated as a whole, and then those
	 * where something waits for a decision or found no place.
	 *
	 * @param SyncState     $before  State before the write.
	 * @param SegmentedPost $written The translation as written.
	 * @param bool          $whole   Whether it answers the source's markup as it is now.
	 * @return list<string>
	 */
	private static function still_lost( SyncState $before, SegmentedPost $written, bool $whole ): array {
		$waiting = array_column( array_filter( $before->parts, static fn ( PartState $part ): bool => null !== $part->decision ), 'field', 'field' );

		return array_values( array_filter( $before->lost_fields(), static fn ( string $field ): bool => ! $whole || isset( $waiting[ $field ] ) || ( 'content' !== $field && LostHtml::differs_around( $before->source, $written, $field ) ) ) );
	}

	/**
	 * The source's markup part by part as a new baseline keeps it: as it is
	 * now, or as the translation answered it so far when it was not updated
	 * as a whole.
	 *
	 * @param SyncState       $before  State before the write.
	 * @param BaselineEntry[] $entries The new entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 * @param bool            $markup  Whether the translation answers the markup as it is now.
	 * @return Outline|null
	 */
	private static function outline( SyncState $before, array $entries, bool $markup ): ?Outline {
		$ids = array();

		foreach ( $entries as $entry ) {
			if ( 'content' === $entry->field ) {
				$ids[ $entry->key ] = $entry->id;
			}
		}

		$now = Outline::of( $before->source->content(), $ids );

		return $markup ? $now : $before->baseline?->markup?->outline?->with_new( $now );
	}

	/**
	 * Start tracking a copy: every copied part counts as delivered for the
	 * source's current version, because the person translates the copy
	 * themselves. A copy whose format cannot be read stays untracked, as a
	 * translation linked by hand.
	 *
	 * @param Actor        $actor   Who copied.
	 * @param int          $copy_id The copy.
	 * @param string       $receipt Receipt of the run item that copied it.
	 * @param WP_Post|null $saved   The original as WordPress saved it, when it took HTML from the copy (`LostHtml`).
	 */
	public function track_copy( Actor $actor, int $copy_id, string $receipt = '', ?WP_Post $saved = null ): void {
		try {
			$record = $this->ensure_record( $copy_id );
			$state  = $this->state( $record, null === $saved ? null : $this->snapshot( $saved ) );
			$source = null === $saved ? null : get_post( $record->source_id );
			$this->commit(
				$record,
				$state,
				$this->writer->for_copy( $state->source ),
				$actor,
				'manual',
				array(
					'lost'     => $source instanceof WP_Post ? array_keys( LostHtml::of( $actor, $source ) ) : array(),
					'job_item' => $receipt,
				)
			);

			if ( null !== $saved ) {
				// Against the original itself, which has what WordPress took from the copy.
				$this->refresh( $this->record( $copy_id ) ?? $record, null, true );
			}
		} catch ( ServiceError $error ) {
			unset( $error );
			$this->forget( $copy_id );
		}//end try
	}

	/**
	 * Make a record track another source: its baseline described the old
	 * source and is dropped, so the translation becomes Not checked yet.
	 *
	 * @param Record $record    Record.
	 * @param int    $source_id New source post ID.
	 */
	public function retarget( Record $record, int $source_id ): void {
		$this->records->retarget( $record->id, $source_id );
		$this->baselines->delete_for_record( $record->id );

		$fresh = $this->records->for_target( $record->target_id );

		if ( null !== $fresh ) {
			try {
				$this->refresh( $fresh, null, true );
			} catch ( ServiceError $error ) {
				unset( $error );
			}
		}
	}

	/**
	 * Stop tracking a translation: its record and baselines go.
	 *
	 * @param int $target_id Translation post ID.
	 */
	public function forget( int $target_id ): void {
		$record = $this->records->for_target( $target_id );

		if ( null !== $record ) {
			$this->baselines->delete_for_record( $record->id );
			$this->records->delete( $record->id );
		}
	}
}
