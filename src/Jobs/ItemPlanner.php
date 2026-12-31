<?php
/**
 * Plans the items of a run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaParts;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Source;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\StringParts;
use SiteChorus\Strings\StringsService;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Fingerprint;
use SiteChorus\Sync\InstructionsFingerprint;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\TermParts;
use SiteChorus\Sync\Words;
use WP_Post;
use WP_Term;

/**
 * Decides for one source post or term and edition what a run does, from the
 * change state rather than the display status:
 *
 * - no translation: `create`, with the run's creation status (by hand: a
 *   draft copy);
 * - a baseline with work outstanding, published or draft: `update`, only
 *   the outstanding parts (by hand: left outdated, "update it by hand");
 * - no outstanding work: `skipped`;
 * - no baseline: `failed` with `sitechorus_baseline_unknown`;
 * - the edition's update rule "Only mark as outdated": `left_outdated`,
 *   before anything is sent or reserved;
 * - an adapted version (`GroupMeta::ROLE_ADAPTATION`) of the post:
 *   `left_outdated` too, checked or not, whichever version of the post it
 *   was made from and also when translating again; a `take` still writes
 *   the one part a person asked for;
 * - for an automatic update, which never creates translations, a pair
 *   without a translation (it was deleted after its original changed):
 *   `skipped`;
 * - for an automatic translation of new pages and posts, which only
 *   creates them, a pair whose post has a version in the language by then
 *   (a person or another run made it): `skipped`;
 * - an update (also a `take`) of a translation that is more public than its
 *   original (the original is not published, or has a password the
 *   scheduled or published translation lacks): `skipped` with
 *   `sitechorus_original_not_public` and its reason, so nothing is sent or
 *   reserved for it (`InheritedStatus::why_more_public()`).
 *
 * Pairs that cannot be a translation of the post (the post is in that
 * edition itself, the member tracks another post, the type is not
 * translated) are skipped with their reason; pairs the person may not
 * change fail with `sitechorus_forbidden`. Locked parts are never sent;
 * those whose original changed are counted as kept.
 *
 * Terms are translated once: a term without a member in the edition is
 * `create` (its name, slug and description; by hand: a copy), one with a
 * member is `skipped` with `sitechorus_term_not_updated`. Creating needs
 * the term copy rules (`Policy::require_copy_term()`).
 *
 * Texts of the theme and plugins (`plan_string()`) are one part, or one per
 * plural form, with their placeholders as markers: `create` without a
 * translation, `update` of a run's or an import's, and `skipped` when a
 * person translated the text, which runs never overwrite.
 */
final class ItemPlanner {

	/**
	 * Sync services.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * Decisions.
	 *
	 * @var Conflicts
	 */
	private Conflicts $conflicts;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Post segmenter.
	 *
	 * @var PostSegmenter
	 */
	private PostSegmenter $segmenter;

	/**
	 * Job items, for texts received earlier and never applied.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Jobs.
	 *
	 * @var JobsTable
	 */
	private JobsTable $jobs;

	/**
	 * Term parts.
	 *
	 * @var TermParts
	 */
	private TermParts $terms;

	/**
	 * Theme and plugin texts, made when a run has some.
	 *
	 * @var StringsService|null
	 */
	private ?StringsService $strings = null;

	/**
	 * The quality the run translates at (UnSpar), null for a source
	 * without one: texts an earlier run received at a lower quality are
	 * never reused (`at_quality()`).
	 *
	 * @var string|null
	 */
	private ?string $quality = null;

	/**
	 * Create the planner.
	 *
	 * @param Sync|null            $sync      Sync services.
	 * @param Conflicts|null       $conflicts Decisions.
	 * @param Policy|null          $policy    Permission policy.
	 * @param EditionRegistry|null $registry  Editions.
	 * @param PostSegmenter|null   $segmenter Post segmenter.
	 * @param JobItemsTable|null   $items     Job items.
	 * @param JobsTable|null       $jobs      Jobs.
	 */
	public function __construct( ?Sync $sync = null, ?Conflicts $conflicts = null, ?Policy $policy = null, ?EditionRegistry $registry = null, ?PostSegmenter $segmenter = null, ?JobItemsTable $items = null, ?JobsTable $jobs = null ) {
		$this->sync      = $sync ?? new Sync();
		$this->policy    = $policy ?? new Policy();
		$this->conflicts = $conflicts ?? new Conflicts( $this->sync, null, $this->policy );
		$this->registry  = $registry ?? new EditionRegistry();
		$this->segmenter = $segmenter ?? new PostSegmenter();
		$this->items     = $items ?? new JobItemsTable();
		$this->jobs      = $jobs ?? new JobsTable();
		$this->terms     = new TermParts( $this->registry, $this->policy );
	}

	/**
	 * The planner for a run at a quality (UnSpar's `quality` run option),
	 * null for a source without one. Reuse never crosses to a higher
	 * quality: texts of an Economy run never fill a Standard run, which is
	 * paid for its review pass, while Standard texts may fill an Economy
	 * run (`UnSparSource::texts_fit()`).
	 *
	 * @param string|null $quality Quality.
	 * @return self
	 */
	public function at_quality( ?string $quality ): self {
		$planner          = clone $this;
		$planner->quality = $quality;

		return $planner;
	}

	/**
	 * Texts the same source sent for these parts and that were never
	 * applied, while the parts are unchanged: the item's own, and those a
	 * failed item of an earlier run received for the same object and
	 * edition. Estimates leave these parts out and runs apply them without
	 * paying again. A run at a quality reuses only texts of a run at the
	 * same or a higher one (`at_quality()`).
	 *
	 * An item's own texts are always applied, also when the notes changed
	 * while its run worked or when they were stored without a fingerprint:
	 * the run paid for them. A text of an earlier run counts only when it
	 * was made with the instructions the source would get for the item
	 * today (`Sync\InstructionsFingerprint`); one stored without a
	 * fingerprint never does.
	 *
	 * A run that translates again reuses only its item's own texts and the
	 * failed texts of the run it retries, never texts another run received,
	 * which may follow older notes; the estimate and the run apply the same
	 * rule, so a provider's priced requests still match the run.
	 *
	 * @param string      $source    Source ID.
	 * @param int         $post      Source object ID.
	 * @param string      $edition   Edition.
	 * @param array       $segments  Parts that need a text.
	 * @phpstan-param list<\SiteChorus\Sync\Segment> $segments
	 * @param array       $own       The item's own received texts.
	 * @phpstan-param array<string,array{hash:string,text:string,fingerprint:string,received_at:string}> $own
	 * @param string      $kind      `post`, `term`, `media` or `string`.
	 * @param string      $operation The run's operation.
	 * @param string|null $retried   The run a retry retries, null for another run.
	 * @param int|null    $target    For a post, the translation the texts are for, 0 for a new one: only texts that were for it are reused (`JobItemsTable::unapplied_texts()`).
	 * @return array<string,array{hash:string,text:string,fingerprint:string,received_at:string}>
	 */
	public function reusable( string $source, int $post, string $edition, array $segments, array $own = array(), string $kind = ObjectRef::POST, string $operation = Job::OPERATION_RUN, ?string $retried = null, ?int $target = null ): array {
		$quality = $this->quality;
		$fits    = null === $quality ? null : static fn ( array $options ): bool => UnSparSource::texts_fit( $options['quality'] ?? null, $quality );

		if ( Job::translates_again( $operation ) ) {
			$earlier = null === $retried ? array() : $this->items->unapplied_texts( $post, $edition, $this->jobs->name(), $source, $kind, $retried, $fits, $target );
		} else {
			$earlier = $this->items->unapplied_texts( $post, $edition, $this->jobs->name(), $source, $kind, null, $fits, $target );
		}

		$today  = null;
		$usable = array();

		foreach ( $segments as $segment ) {
			$entry = $own[ $segment->key ] ?? null;

			if ( null === $entry || ! hash_equals( $segment->hash, $entry['hash'] ) ) {
				$entry = $earlier[ $segment->key ] ?? null;

				if ( null === $entry || ! hash_equals( $segment->hash, $entry['hash'] ) || '' === $entry['fingerprint'] ) {
					continue;
				}

				$today ??= InstructionsFingerprint::for_object( $kind, $post, $edition );

				if ( ! hash_equals( $today, $entry['fingerprint'] ) ) {
					continue;
				}
			}

			$usable[ $segment->key ] = $entry;
		}//end foreach

		return $usable;
	}

	/**
	 * The parts that still need a text from the source (those without a
	 * reusable earlier answer), and what the earlier answers cover: the
	 * parts, their words, and the days (UTC) the oldest and the newest of
	 * them arrived; null when nothing is reused.
	 *
	 * @param string      $source   Source ID.
	 * @param int         $post     Source object ID.
	 * @param string      $edition  Edition.
	 * @param array       $segments Parts that need a text.
	 * @phpstan-param list<\SiteChorus\Sync\Segment> $segments
	 * @param string      $kind     `post`, `term`, `media` or `string`.
	 * @param string      $operation The run's operation.
	 * @param string|null $retried The run a retry retries.
	 * @param int|null    $target  For a post, the translation the texts are for, 0 for a new one.
	 * @return array{0:list<\SiteChorus\Sync\Segment>,1:array{parts:int,words:int,since:string,latest:string}|null}
	 */
	private function unanswered( string $source, int $post, string $edition, array $segments, string $kind = ObjectRef::POST, string $operation = Job::OPERATION_RUN, ?string $retried = null, ?int $target = null ): array {
		$reusable = $this->reusable( $source, $post, $edition, $segments, array(), $kind, $operation, $retried, $target );
		$todo     = array();
		$reused   = null;

		foreach ( $segments as $segment ) {
			if ( ! isset( $reusable[ $segment->key ] ) ) {
				$todo[] = $segment;
				continue;
			}

			$day    = substr( $reusable[ $segment->key ]['received_at'], 0, 10 );
			$reused = null === $reused
				? array(
					'parts'  => 1,
					'words'  => Words::in( $segment->text ),
					'since'  => $day,
					'latest' => $day,
				)
				: array(
					'parts'  => $reused['parts'] + 1,
					'words'  => $reused['words'] + Words::in( $segment->text ),
					'since'  => min( $reused['since'], $day ),
					'latest' => max( $reused['latest'], $day ),
				);
		}//end foreach

		return array( $todo, $reused );
	}

	/**
	 * Plan one item. A translation in the trash does not count as the
	 * post's version (`TrashedVersions`): a run that may create one plans a
	 * new translation in its place, which needs the right to edit the one in
	 * the trash, and a run that only updates (an automatic update,
	 * translating again, a take) skips the item with a note. An adapted
	 * version in the trash does count: it is planned as every adapted
	 * version, so the run leaves it to the person and never creates a
	 * translation in its place.
	 *
	 * @param Actor       $actor           Who runs it.
	 * @param Source      $source          Translation source.
	 * @param int         $source_post     The post translated from.
	 * @param string      $edition         Target edition.
	 * @param string      $creation_status `draft` or `publish` for a new translation.
	 * @param string      $operation       `run`, or `take` for one decided part.
	 * @param string      $key             The decision key of a `take`.
	 * @param string      $automatic       `update` for an automatic update, which only updates existing translations; `new` for an automatic translation, which only creates them; empty for every other run.
	 * @param string|null $retried     The run a retry retries, whose failed texts an item that translates again may reuse.
	 * @return PlannedItem
	 */
	public function plan( Actor $actor, Source $source, int $source_post, string $edition, string $creation_status, string $operation = Job::OPERATION_RUN, string $key = '', string $automatic = RunRequest::STARTED, ?string $retried = null ): PlannedItem {
		try {
			$member = $this->target( $source_post, $edition, $operation );
			$post   = get_post( $source_post );

			if ( ! $post instanceof WP_Post ) {
				$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The post no longer exists.', 'sitechorus' ), ObjectRef::post( $source_post )->to_array() );
				throw $refusal;
			}

			if ( null !== $member && TrashedVersions::adapted_in_trash( $member ) && Job::OPERATION_TAKE === $operation ) {
				// An adapted version in the trash is left to the person as every adapted version is; a run writes no decided part into it either.
				$this->policy->require_update_translation( $actor, $member->ref->id );
				return new PlannedItem( $source_post, $edition, $member->ref->id, JobItem::ACTION_NONE, JobItem::LEFT_OUTDATED, '', array(), null, null, 0, null, self::left_adapted( $edition ), adapted: true );
			}

			if ( null !== $member && TrashedVersions::in_trash( $member ) ) {
				if ( self::only_updates( $operation, $automatic ) ) {
					return new PlannedItem( $source_post, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, null, TrashedVersions::update_note( $edition, $post->post_type ) );
				}

				// A version in the trash does not count: the run makes a new translation, which takes its place.
				$this->policy->require_replace_trashed( $actor, $member->ref, $edition );
				$member = null;
			}

			if ( null === $member && RunRequest::AUTOMATIC_UPDATE === $automatic ) {
				return new PlannedItem( $source_post, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, null, __( 'This page has no translation in that language any more. Automatic updates never create one.', 'sitechorus' ) );
			}

			if ( null !== $member && RunRequest::AUTOMATIC_NEW === $automatic ) {
				$name = $this->registry->find( $edition )->name ?? $edition;
				$note = 'page' === $post->post_type
					/* translators: %s: Language name, such as "English". */
					? sprintf( __( 'This page already has a version in %s. Automatic translation never changes it.', 'sitechorus' ), $name )
					/* translators: %s: Language name, such as "English". */
					: sprintf( __( 'This post already has a version in %s. Automatic translation never changes it.', 'sitechorus' ), $name );

				return new PlannedItem( $source_post, $edition, $member->ref->id, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, null, $note );
			}

			if ( null === $member && Job::translates_again( $operation ) ) {
				return new PlannedItem( $source_post, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, null, self::no_version( $edition ) );
			}

			if ( null === $member ) {
				return $this->plan_creation( $actor, $source, $post, $edition, $creation_status, $operation );
			}

			return $this->plan_update( $actor, $source, $post, $member->ref->id, $edition, $operation, $key, $retried );
		} catch ( ServiceError $error ) {
			// An automatic translation of new posts never changes a version, whatever it was made from.
			return 'sitechorus_tracks_other_source' === $error->error_code && RunRequest::AUTOMATIC_NEW !== $automatic
				? $this->indirect( $source_post, $edition, $error, Job::translates_again( $operation ) )
				: self::refused( $source_post, $edition, $error );
		}//end try
	}

	/**
	 * A translation skipped because it was made from another translation,
	 * with what is left to do with it (`IndirectTranslations`). It stays a
	 * refused item in every other respect.
	 *
	 * @param int          $source_post The post the run names.
	 * @param string       $edition     The translation's language.
	 * @param ServiceError $error       `sitechorus_tracks_other_source`.
	 * @param bool         $again       Whether the run translates again.
	 * @return PlannedItem
	 */
	private function indirect( int $source_post, string $edition, ServiceError $error, bool $again ): PlannedItem {
		$target = (int) ( $error->details['post'] ?? 0 );
		$marked = IndirectTranslations::mark( $target, (int) ( $error->details['source'] ?? 0 ), $again, $this->sync->tracking() );

		return new PlannedItem( $source_post, $edition, $target, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, $error, IndirectTranslations::note( $edition, $marked ), indirect: $marked );
	}

	/**
	 * The version of a post a run is about, or null when there is none yet.
	 * A version in the trash comes back too when a new translation may take
	 * its place (`Sync::member_for_creation()`); `plan()` decides. An adapted
	 * version can be made from another version than the one the run names:
	 * German (Austria)'s from the German translation of an English page.
	 * Runs leave it to a person all the same. Only a `take`, which writes
	 * into it, has to name the post it was made from.
	 *
	 * @param int    $source_post The post translated from.
	 * @param string $edition     Target edition.
	 * @param string $operation   The run's operation.
	 * @return Member|null
	 * @throws ServiceError When the pair cannot be a translation of the post.
	 */
	private function target( int $source_post, string $edition, string $operation ): ?Member {
		try {
			return $this->sync->member_for_creation( $source_post, $edition );
		} catch ( ServiceError $error ) {
			$target = 'sitechorus_tracks_other_source' === $error->error_code ? ( $error->details['post'] ?? null ) : null;

			if ( ! is_int( $target ) || Job::OPERATION_TAKE === $operation || ! GroupMeta::is_adaptation( ObjectRef::post( $target ) ) ) {
				throw $error;
			}

			$members = new Members();

			return $members->of( $members->objects()->get( ObjectRef::post( $target ) ) );
		}
	}

	/**
	 * Whether a run only updates translations that exist: an automatic
	 * update, translating again, or a `take` of one decided part.
	 *
	 * @param string $operation The run's operation.
	 * @param string $automatic Which automatic run it is, empty for every other run.
	 * @return bool
	 */
	private static function only_updates( string $operation, string $automatic ): bool {
		return RunRequest::AUTOMATIC_UPDATE === $automatic || Job::translates_again( $operation ) || Job::OPERATION_TAKE === $operation;
	}

	/**
	 * Plan one term item: `create` when the edition has no translation of
	 * the term, else `skipped` with `sitechorus_term_not_updated`.
	 *
	 * @param Actor  $actor   Who runs it.
	 * @param Source $source  Translation source.
	 * @param int    $term_id The term translated from.
	 * @param string $edition Target edition.
	 * @param int    $depth   The term's depth in its taxonomy, which orders it in the run.
	 * @param bool   $again   Whether the run translates again, which never creates a term.
	 * @return PlannedItem
	 */
	public function plan_term( Actor $actor, Source $source, int $term_id, string $edition, int $depth, bool $again = false ): PlannedItem {
		$plan = array( JobItem::TERM_DEPTH => $depth );

		try {
			$term = get_term( $term_id );

			if ( ! $term instanceof WP_Term ) {
				$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The term no longer exists.', 'sitechorus' ), ObjectRef::term( $term_id )->to_array() );
				throw $refusal;
			}

			$plan[ JobItem::TERM_TAXONOMY ] = $term->taxonomy;
			$member                         = $this->terms->member_for( $term_id, $edition );

			if ( null !== $member ) {
				$error = $this->term_not_updated( $term, $edition, $member->ref->id );

				return new PlannedItem( $term_id, $edition, $member->ref->id, JobItem::ACTION_NONE, JobItem::SKIPPED, '', $plan, null, null, 0, $error, $error->getMessage(), ObjectRef::TERM );
			}

			if ( $again ) {
				return new PlannedItem( $term_id, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', $plan, null, null, 0, null, self::no_version( $edition ), ObjectRef::TERM );
			}

			$this->policy->require_copy_term( $actor, $term_id, $term->taxonomy );

			$segmented         = $this->terms->segment( $term, true );
			[ $todo, $reused ] = $this->unanswered( $source->id(), $term_id, $edition, $segmented->segments(), ObjectRef::TERM );
			$batch             = $this->term_batch( $term, $edition, $todo );

			return new PlannedItem(
				$term_id,
				$edition,
				0,
				JobItem::ACTION_CREATE,
				JobItem::WAITING,
				Fingerprint::source( $this->terms->segment( $term, false ) ),
				$plan,
				$batch,
				$source->estimate( $batch ),
				0,
				null,
				'',
				ObjectRef::TERM,
				0,
				reused: $reused
			);
		} catch ( ServiceError $error ) {
			$refused = self::refused( $term_id, $edition, $error, ObjectRef::TERM );

			return new PlannedItem( $refused->source_post, $refused->edition, $refused->target_post, $refused->action, $refused->status, '', $plan, null, null, 0, $refused->error, $refused->note, ObjectRef::TERM );
		}//end try
	}

	/**
	 * Plan one item of a theme or plugin text.
	 *
	 * @param Actor  $actor   Who runs it.
	 * @param Source $source  Translation source.
	 * @param int    $id      Catalogue ID of the text.
	 * @param string $edition Target edition.
	 * @return PlannedItem
	 */
	public function plan_string( Actor $actor, Source $source, int $id, string $edition ): PlannedItem {
		try {
			$this->policy->require_translate_strings( $actor );

			$this->strings ??= new StringsService( null, $this->registry, $this->policy );

			$entry   = $this->strings->string( $id );
			$current = ( new Catalogue() )->translation( $entry, $edition );

			if ( null !== $current && $current->by_person() ) {
				return new PlannedItem( $id, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, StringParts::fingerprint( $entry ), array(), null, null, 0, null, self::kept_by_person(), JobItem::KIND_STRING );
			}

			$parts             = new StringParts( $this->registry );
			[ $todo, $reused ] = $this->unanswered( $source->id(), $id, $edition, $parts->segments( $entry, $edition ), JobItem::KIND_STRING );
			$batch             = $parts->batch( $entry, $edition, $todo, $this->strings->source_name( $entry->source_kind, $entry->source_slug ) );

			return new PlannedItem(
				$id,
				$edition,
				0,
				null === $current ? JobItem::ACTION_CREATE : JobItem::ACTION_UPDATE,
				JobItem::WAITING,
				StringParts::fingerprint( $entry ),
				array(),
				$batch,
				$source->estimate( $batch ),
				0,
				null,
				'',
				JobItem::KIND_STRING,
				0,
				reused: $reused
			);
		} catch ( ServiceError $error ) {
			return self::refused( $id, $edition, $error, JobItem::KIND_STRING );
		}//end try
	}

	/**
	 * Plan one item of an image's texts in an edition: the fields that have
	 * a text in the main language and none in the edition, stored in the
	 * plan with the post that brought the image (0 when it was selected on
	 * its own). An image the person may not edit (`edit_post` on the
	 * attachment, as for their own changes) and an image whose every field
	 * has a text in the edition by now are planned `skipped` with a
	 * sentence; neither keeps a part, so neither raises Needs attention.
	 *
	 * @param Actor  $actor   Who runs it.
	 * @param Source $source  Translation source.
	 * @param int    $id      Attachment ID.
	 * @param string $edition Target edition.
	 * @param int    $post    The post that brought it into the run, 0 for none.
	 * @return PlannedItem
	 */
	public function plan_media( Actor $actor, Source $source, int $id, string $edition, int $post = 0 ): PlannedItem {
		$attachment = $id > 0 ? get_post( $id ) : null;
		$plan       = array(
			JobItem::MEDIA_FIELDS => array(),
			JobItem::MEDIA_POST   => max( 0, $post ),
		);

		if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
			$refusal = ServiceError::not_found(
				'sitechorus_object_not_found',
				/* translators: %d: Attachment ID. */
				sprintf( __( 'There is no media file with the ID %d.', 'sitechorus' ), $id ),
				ObjectRef::post( max( 1, $id ) )->to_array()
			);

			return self::refused( $id, $edition, $refusal, JobItem::KIND_MEDIA );
		}

		if ( ! $actor->can( 'edit_post', $id ) ) {
			return new PlannedItem( $id, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', $plan, null, null, 0, null, __( 'You may not change the texts of this image.', 'sitechorus' ), JobItem::KIND_MEDIA );
		}

		$fields = MediaParts::to_fill( $attachment, $edition );
		$parts  = new MediaParts( $this->registry );

		if ( array() === $parts->fields( $attachment, $fields ) ) {
			$too_long = MediaParts::too_long( $attachment, $edition );
			$filled   = array_values( array_diff( array_intersect( MediaTexts::FIELDS, array_keys( MediaParts::main_texts( $attachment ) ) ), $too_long ) );

			return new PlannedItem( $id, $edition, 0, JobItem::ACTION_NONE, JobItem::SKIPPED, '', $plan, null, null, 0, null, self::media_filled( $filled, $edition, $too_long ), JobItem::KIND_MEDIA );
		}

		$plan[ JobItem::MEDIA_FIELDS ] = $fields;
		$segments                      = $parts->segments( $attachment, $fields );
		[ $todo, $reused ]             = $this->unanswered( $source->id(), $id, $edition, $segments, JobItem::KIND_MEDIA );
		$batch                         = $parts->batch( $attachment, $edition, $todo );

		return new PlannedItem( $id, $edition, 0, JobItem::ACTION_CREATE, JobItem::WAITING, MediaParts::fingerprint( $attachment, $fields ), $plan, $batch, $source->estimate( $batch ), 0, null, '', JobItem::KIND_MEDIA, 0, reused: $reused );
	}

	/**
	 * The note of an image a run sends nothing for, naming the texts that
	 * have a version in the edition already ("This image has its alt text
	 * and title in German already, so nothing was sent.") and those too
	 * long for a translation (`MediaParts::too_long()`).
	 *
	 * @param array  $fields   The fields it has.
	 * @phpstan-param list<string> $fields
	 * @param string $edition  Edition ID.
	 * @param array  $too_long The fields too long for a translation.
	 * @phpstan-param list<string> $too_long
	 * @return string
	 */
	public static function media_filled( array $fields, string $edition, array $too_long = array() ): string {
		$language = Labels::language( $edition );

		if ( array() !== $too_long ) {
			$long = self::media_too_long( $too_long, true );

			return array() === $fields
				? $long
				/* translators: 1: Texts, such as "alt text and title", 2: Language name. */
				: sprintf( __( 'This image has its %1$s in %2$s already.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( array( MediaTextsService::class, 'label' ), $fields ) ), $language ) . ' ' . $long;
		}

		if ( array() === $fields ) {
			/* translators: %s: Language name. */
			return sprintf( __( 'This image has no text to translate into %s.', 'sitechorus' ), $language );
		}

		/* translators: 1: Texts, such as "alt text and title", 2: Language name. */
		return sprintf( __( 'This image has its %1$s in %2$s already, so nothing was sent.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( array( MediaTextsService::class, 'label' ), $fields ) ), $language );
	}

	/**
	 * The sentences naming an image's texts that are too long for a
	 * translation, with what to do: "The description of this image is
	 * longer than the 1,000 characters its translation can have. Shorten
	 * it to have it translated."
	 *
	 * @param array $fields       Fields.
	 * @phpstan-param list<string> $fields
	 * @param bool  $nothing_sent Whether the run sent nothing for the image.
	 * @return string
	 */
	public static function media_too_long( array $fields, bool $nothing_sent = false ): string {
		$names = wp_sprintf_l( '%l', array_map( array( MediaTextsService::class, 'label' ), $fields ) );
		$limit = number_format_i18n( MediaTexts::MAX_LENGTH );

		return $nothing_sent
			/* translators: 1: Texts, such as "caption and description", 2: Number of characters, such as "1,000". */
			? sprintf( _n( 'The %1$s of this image is longer than the %2$s characters its translation can have, so nothing was sent. Shorten it to have it translated.', 'The %1$s of this image are longer than the %2$s characters their translations can have, so nothing was sent. Shorten them to have them translated.', count( $fields ), 'sitechorus' ), $names, $limit )
			/* translators: 1: Texts, such as "caption and description", 2: Number of characters, such as "1,000". */
			: sprintf( _n( 'The %1$s of this image is longer than the %2$s characters its translation can have. Shorten it to have it translated.', 'The %1$s of this image are longer than the %2$s characters their translations can have. Shorten them to have them translated.', count( $fields ), 'sitechorus' ), $names, $limit );
	}

	/**
	 * The note of a text a person translated, which a run leaves as it is.
	 *
	 * @return string
	 */
	public static function kept_by_person(): string {
		return __( 'A person translated this text, so the run left it as it is.', 'sitechorus' );
	}

	/**
	 * The parts of a term to send, with the batch context.
	 *
	 * @param WP_Term $term     Source term.
	 * @param string  $edition  Target edition.
	 * @param array   $segments Parts to send.
	 * @phpstan-param list<\SiteChorus\Sync\Segment> $segments
	 * @return TranslationBatch
	 */
	public function term_batch( WP_Term $term, string $edition, array $segments ): TranslationBatch {
		return TranslationBatch::of( $this->terms->document( $term, $edition, true ), $segments );
	}

	/**
	 * The refusal of a term that already has a translation in the edition:
	 * runs create terms, they never update them.
	 *
	 * @param WP_Term $term    Source term.
	 * @param string  $edition Edition ID.
	 * @param int     $target  The translation's term ID.
	 * @return ServiceError
	 */
	public function term_not_updated( WP_Term $term, string $edition, int $target ): ServiceError {
		$taxonomy = get_taxonomy( $term->taxonomy );
		$singular = false === $taxonomy ? __( 'term', 'sitechorus' ) : strtolower( (string) $taxonomy->labels->singular_name );

		return ServiceError::refused(
			'sitechorus_term_not_updated',
			/* translators: 1: Language name, such as "German", 2: Taxonomy name in the singular, such as "category". */
			sprintf( __( 'Terms are not updated by runs. Edit the %1$s %2$s directly.', 'sitechorus' ), $this->registry->find( $edition )->name ?? $edition, $singular ),
			array(
				'term'    => $target,
				'edition' => $edition,
			)
		);
	}

	/**
	 * Plan creating a translation.
	 *
	 * @param Actor   $actor           Actor.
	 * @param Source  $source          Source.
	 * @param WP_Post $post            Source post.
	 * @param string  $edition         Edition.
	 * @param string  $creation_status Creation status.
	 * @param string  $operation       Operation.
	 * @return PlannedItem
	 * @throws ServiceError When the person may not create it or its format cannot be read.
	 */
	private function plan_creation( Actor $actor, Source $source, WP_Post $post, string $edition, string $creation_status, string $operation ): PlannedItem {
		if ( Job::OPERATION_TAKE === $operation ) {
			$refusal = ServiceError::refused( 'sitechorus_translation_missing', __( 'There is no translation in that language yet, so there is no decision to settle.', 'sitechorus' ), array( 'edition' => $edition ) );
			throw $refusal;
		}

		$manual = ManualSource::ID === $source->id();
		$this->policy->require_copy( $actor, $post->ID, $post->post_type, ! $manual && 'publish' === $creation_status );

		$segmented         = $this->segmenter->segment( $post, true );
		[ $todo, $reused ] = $this->unanswered( $source->id(), $post->ID, $edition, $segmented->segments(), target: 0 );
		$batch             = $this->batch( $post, $segmented, $edition, $todo );

		return new PlannedItem(
			$post->ID,
			$edition,
			0,
			JobItem::ACTION_CREATE,
			JobItem::WAITING,
			Fingerprint::source( $this->segmenter->segment( $post, false ) ),
			array(),
			$batch,
			$source->estimate( $batch ),
			reused: $reused
		);
	}

	/**
	 * Plan updating a translation. Translating again (`again`,
	 * `again_all`) is an update in which every part of the original counts
	 * as changed: a translation without a baseline is skipped instead of
	 * refused, every part that is not kept is sent without the
	 * translation's current text, and a translation whose every part is
	 * kept is skipped with a sentence. The language's update rule, the rule
	 * that runs leave adapted versions to a person and the rule that no
	 * update writes into a translation more public than its original apply
	 * as for every update.
	 *
	 * @param Actor       $actor     Actor.
	 * @param Source      $source    Source.
	 * @param WP_Post     $post      Source post.
	 * @param int         $target    Translation post ID.
	 * @param string      $edition   Edition.
	 * @param string      $operation Operation.
	 * @param string      $key       Decision key of a `take`.
	 * @param string|null $retried   The run a retry retries.
	 * @return PlannedItem
	 * @throws ServiceError When the person may not change it or it cannot be planned.
	 */
	private function plan_update( Actor $actor, Source $source, WP_Post $post, int $target, string $edition, string $operation, string $key, ?string $retried = null ): PlannedItem {
		$this->policy->require_update_translation( $actor, $target );

		$again    = Job::translates_again( $operation );
		$adapted  = Job::OPERATION_TAKE !== $operation && GroupMeta::is_adaptation( ObjectRef::post( $target ) );
		$tracking = $this->sync->tracking();
		$record   = $tracking->record( $target );

		if ( null === $record || ! $record->has_baseline() ) {
			if ( $adapted ) {
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::LEFT_OUTDATED, '', array(), null, null, 0, null, self::left_adapted( $edition ), ObjectRef::POST, 0, adapted: true );
			}

			if ( $again ) {
				// Without a baseline nothing tells which parts a person edited; skipped, so a run over an imported site raises no Needs attention row.
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::SKIPPED, '', array(), null, null, 0, null, self::not_checked_yet() );
			}

			$refusal = ServiceError::refused(
				'sitechorus_baseline_unknown',
				__( 'SiteChorus does not know which version of the original this translation was made from, so it cannot update it. Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', 'sitechorus' ),
				array( 'post' => $target )
			);
			throw $refusal;
		}

		$state  = $tracking->state( $record );
		$edited = self::edited_by_hand( $state );

		if ( Job::OPERATION_TAKE === $operation ) {
			$plan = $this->conflicts->plan_take( $actor, $target, $key );
		} else {
			if ( ! $again && ! $state->needs_update ) {
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::SKIPPED, $state->source_fingerprint, array(), null, null, 0, null, __( 'Already up to date.', 'sitechorus' ), ObjectRef::POST, $edited );
			}

			if ( $adapted ) {
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::LEFT_OUTDATED, $state->source_fingerprint, array(), null, null, 0, null, self::left_adapted( $edition ), ObjectRef::POST, $edited, adapted: true );
			}

			if ( Edition::UPDATE_FLAG_ONLY === $this->registry->find( $edition )?->update_rule ) {
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::LEFT_OUTDATED, $state->source_fingerprint, array(), null, null, 0, null, $again ? self::left_outdated_again( $edition ) : __( 'This language only marks updates as outdated, so nothing was sent.', 'sitechorus' ), ObjectRef::POST, $edited );
			}

			$plan = $this->sync->plan_update( $actor, $target, true, $operation );

			if ( ManualSource::ID === $source->id() && array() !== $plan->translate ) {
				// What needs no new text, such as a moved part, is carried over by every source.
				return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, JobItem::LEFT_OUTDATED, $state->source_fingerprint, array(), null, null, 0, null, self::by_hand(), ObjectRef::POST, $edited );
			}
		}//end if

		$kept     = $state->adapted ? 0 : count( $plan->parts_with( Plan::CONFLICT ) );
		$segments = array();

		foreach ( $plan->translate as $part ) {
			$segment = $state->source->segment( $part );

			if ( null !== $segment ) {
				$segments[] = $segment;
			}
		}

		if ( array() === $segments && $plan->is_empty() ) {
			$status = $kept > 0 ? JobItem::KEPT_FOR_DECISION : JobItem::SKIPPED;
			$note   = $again ? __( 'Every part of this translation was edited by hand, so nothing was translated again.', 'sitechorus' ) : __( 'Already up to date.', 'sitechorus' );

			if ( $kept > 0 ) {
				/* translators: %d: Number of parts. */
				$note = sprintf( _n( '%d part edited by hand waits for your decision; nothing else needs updating.', '%d parts edited by hand wait for your decision; nothing else needs updating.', $kept, 'sitechorus' ), $kept );
			} elseif ( ! $again && Job::OPERATION_TAKE !== $operation ) {
				$placeless = count( array_filter( $plan->parts, static fn ( array $part ): bool => false === ( $part['placed'] ?? null ) ) );

				if ( $placeless > 0 ) {
					$status = JobItem::LEFT_OUTDATED;
					/* translators: %d: Number of parts. */
					$note = sprintf( _n( '%d changed part of the original has no place in this translation, because the two are built differently there. Change the translation by hand, then mark it as up to date.', '%d changed parts of the original have no place in this translation, because the two are built differently there. Change the translation by hand, then mark it as up to date.', $placeless, 'sitechorus' ), $placeless );
				}
			}

			return new PlannedItem( $post->ID, $edition, $target, JobItem::ACTION_NONE, $status, $state->source_fingerprint, array(), null, null, $kept, null, $note, ObjectRef::POST, $edited );
		}

		$translation = get_post( $target );

		if ( $translation instanceof WP_Post ) {
			// No update writes into a translation more public than its original, so nothing is sent or reserved for it.
			InheritedStatus::require_not_more_public( $translation, $post );
		}

		// An update sends each changed part with the translation's current text of it; a `take` and translating again ask for a fresh translation.
		[ $todo, $reused ] = $this->unanswered( $source->id(), $post->ID, $edition, $segments, ObjectRef::POST, $operation, $retried, $target );
		$batch             = $this->batch( $post, $state->source, $edition, $todo, Job::OPERATION_TAKE === $operation || $again ? null : $state );

		return new PlannedItem(
			$post->ID,
			$edition,
			$target,
			JobItem::ACTION_UPDATE,
			JobItem::WAITING,
			$state->source_fingerprint,
			$plan->to_array(),
			$batch,
			$source->estimate( $batch ),
			$kept,
			null,
			'',
			ObjectRef::POST,
			$edited,
			reused: $reused
		);
	}

	/**
	 * The note of an update with new texts that is left to a person because
	 * the run copies pages by hand.
	 *
	 * @return string
	 */
	public static function by_hand(): string {
		return __( 'Update it by hand.', 'sitechorus' );
	}

	/**
	 * How many parts of a translation are locked as edited by hand.
	 *
	 * @param SyncState $state State of the translation.
	 * @return int
	 */
	public static function edited_by_hand( SyncState $state ): int {
		return count( array_filter( $state->parts, static fn ( PartState $part ): bool => PartState::LOCK_EDITED === $part->lock ) );
	}

	/**
	 * The note of a pair without a version, which translating again leaves
	 * out: "There is no English version to translate again. Translate it
	 * first."
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	public static function no_version( string $edition ): string {
		/* translators: %s: Language name, such as "English". */
		return sprintf( __( 'There is no %s version to translate again. Translate it first.', 'sitechorus' ), Labels::language( $edition ) );
	}

	/**
	 * The note of a translation that is not checked yet, which translating
	 * again leaves out.
	 *
	 * @return string
	 */
	public static function not_checked_yet(): string {
		return __( 'SiteChorus has not compared this translation with its original yet, so it cannot tell which parts were edited by hand. Check it side by side first. Marking it as up to date counts every current text as not edited by hand, so translating it again then replaces them all.', 'sitechorus' );
	}

	/**
	 * The note of a translation translating again leaves outdated under the
	 * language's rule "Only mark as outdated".
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	public static function left_outdated_again( string $edition ): string {
		/* translators: %s: Language name, such as "English". */
		return sprintf( __( '%s only marks pages as outdated, so runs write nothing into them. Change "When a translation is updated" on the language\'s page to translate them again.', 'sitechorus' ), Labels::language( $edition ) );
	}

	/**
	 * The note of an adapted version, which every run leaves to a person.
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	public static function left_adapted( string $edition ): string {
		/* translators: %s: Language name, such as "German (Austria)". */
		return sprintf( __( '%s has an adapted version of this page, so runs leave it to you. Check What changed, or make it a translation.', 'sitechorus' ), Labels::language( $edition ) );
	}

	/**
	 * The translation's current text of each part, by the original's part
	 * key, for the parts it has.
	 *
	 * @param SyncState $state State of the translation.
	 * @param array     $keys  Part keys of the original.
	 * @phpstan-param list<string> $keys
	 * @return array<string,string>
	 */
	public static function existing_translations( SyncState $state, array $keys ): array {
		$texts = array();

		if ( null === $state->target ) {
			return $texts;
		}

		foreach ( $keys as $key ) {
			$target  = $state->part( $key )?->target;
			$current = null === $target ? null : $state->target->segment( $target );

			if ( null !== $current ) {
				$texts[ $key ] = $current->text;
			}
		}

		return $texts;
	}

	/**
	 * The parts to send, with the batch context. For an update, each part
	 * carries the translation's current text of it from the translation's
	 * state, so the estimate and the run send the same request.
	 *
	 * @param WP_Post        $post      Source post.
	 * @param SegmentedPost  $segmented The post segmented.
	 * @param string         $edition   Target edition.
	 * @param array          $segments  Parts to send.
	 * @phpstan-param list<\SiteChorus\Sync\Segment> $segments
	 * @param SyncState|null $update    State of the translation an update changes, null for a new translation or a fresh one of a part.
	 * @return TranslationBatch
	 */
	public function batch( WP_Post $post, SegmentedPost $segmented, string $edition, array $segments, ?SyncState $update = null ): TranslationBatch {
		$document = ( new SegmentBatch( $this->registry ) )->for_segmented( $post, $segmented, $this->registry->get( $edition ) );
		$batch    = TranslationBatch::of( $document, $segments );

		return null === $update ? $batch : $batch->with_existing_translations( self::existing_translations( $update, $batch->keys() ) );
	}

	/**
	 * An item that is not translated: skipped when the pair cannot be a
	 * translation of the object or its translation is more public than its
	 * original, failed otherwise. A missing permission is
	 * `sitechorus_forbidden`.
	 *
	 * @param int          $source_post Source object ID.
	 * @param string       $edition     Edition.
	 * @param ServiceError $error       Refusal.
	 * @param string       $kind        `post`, `term` or `string`.
	 * @return PlannedItem
	 */
	public static function refused( int $source_post, string $edition, ServiceError $error, string $kind = ObjectRef::POST ): PlannedItem {
		$skip   = in_array( $error->error_code, array( 'sitechorus_edition_taken', 'sitechorus_tracks_other_source', 'sitechorus_not_a_translation', 'sitechorus_type_not_translatable', 'sitechorus_object_not_found', 'sitechorus_string_not_found', InheritedStatus::NOT_PUBLIC ), true );
		$error  = ErrorKind::Forbidden === $error->kind ? new ServiceError( 'sitechorus_forbidden', $error->getMessage(), ErrorKind::Forbidden, $error->details ) : $error;
		$field  = ObjectRef::TERM === $kind ? 'term' : 'post';
		$target = is_int( $error->details[ $field ] ?? null ) && $error->details[ $field ] !== $source_post ? $error->details[ $field ] : 0;

		return new PlannedItem( $source_post, $edition, $target, JobItem::ACTION_NONE, $skip ? JobItem::SKIPPED : JobItem::FAILED, '', array(), null, null, 0, $error, $error->getMessage(), $kind );
	}
}
