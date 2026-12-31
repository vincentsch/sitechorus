<?php
/**
 * The sync engine's services for people, agents and runs.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\Job;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * Reading a translation's sync state, planning and applying updates,
 * applying translated parts (the segments workflow), marking a
 * translation as up to date and handling a pending update. The API,
 * WP-CLI, runs and the admin screens all call these services, so the rules
 * live in one place.
 *
 * @phpstan-import-type Result from Applier
 * @phpstan-import-type Note from LostHtml
 * @phpstan-type PartsResult array{post_id:?int,created:bool,applied:list<string>,skipped:list<array<string,mixed>>,rejected:list<array<string,mixed>>,ignored:list<string>,structure:string,structure_changes:array{removed:int,moved:int,markup:int},state:?SyncState,unlinked_id:?int,html_removed:Note|null,new_status:?string}
 */
final class Sync {

	public const STRUCTURE_APPLIED = 'applied';
	public const STRUCTURE_PENDING = 'pending';
	public const STRUCTURE_STALE   = 'stale';
	public const STRUCTURE_NONE    = 'none';

	/**
	 * Key of a post's slug part, which only a new translation takes.
	 */
	public const SLUG_PART = 'slug';

	/**
	 * Fields a new translation's copy has from the original once WordPress
	 * saved it, so a part of them the copy lacks lost its HTML in the save.
	 */
	private const FIELDS_SAVED_WITH_COPY = array( 'title', 'excerpt', 'content' );

	/**
	 * Tracking.
	 *
	 * @var Tracking
	 */
	private Tracking $tracking;

	/**
	 * Planner.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Applier.
	 *
	 * @var Applier
	 */
	private Applier $applier;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Per-translation lock.
	 *
	 * @var TranslationLock
	 */
	private TranslationLock $lock;

	/**
	 * Create the service.
	 *
	 * @param Tracking|null        $tracking Tracking.
	 * @param Planner|null         $planner  Planner.
	 * @param Applier|null         $applier  Applier.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 * @param EditionRegistry|null $registry Editions.
	 * @param TranslationLock|null $lock     Per-translation lock.
	 */
	public function __construct( ?Tracking $tracking = null, ?Planner $planner = null, ?Applier $applier = null, ?Policy $policy = null, ?ActivityLog $activity = null, ?EditionRegistry $registry = null, ?TranslationLock $lock = null ) {
		$this->tracking = $tracking ?? new Tracking();
		$this->planner  = $planner ?? new Planner();
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
		$this->lock     = $lock ?? new TranslationLock();
		$this->applier  = $applier ?? new Applier( $this->tracking, null, $this->lock, $this->policy, $this->registry );
		$this->activity = $activity ?? new ActivityLog();
	}

	/**
	 * The tracking layer.
	 *
	 * @return Tracking
	 */
	public function tracking(): Tracking {
		return $this->tracking;
	}

	/**
	 * Where a translation stands against the source it tracks, computed now
	 * and stored in its record. A translation without a record (linked by
	 * hand, or copied before tracking existed) has no baseline.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @return SyncState
	 */
	public function state( Actor $actor, int $target_id ): SyncState {
		$record = $this->tracking->record( $target_id ) ?? $this->unsaved_record( $target_id );
		$this->policy->require_read_sync( $actor, $record->source_id, $target_id );

		$state = $this->tracking->state( $record );

		if ( $record->id > 0 ) {
			$this->tracking->store( $record, $state );
		}

		return $state;
	}

	/**
	 * Plan an update of a translation. For an update made by a source run,
	 * the edition's update rule applies: "Only mark as outdated" leaves it
	 * outdated before anything is translated. So does an adapted version,
	 * by the role stored now, whatever the rule.
	 *
	 * A run that translates again (`again`, `again_all`) plans every part of
	 * the original as changed (`only` names them all): each part that is not
	 * kept is translated again, or inserted where the translation has no
	 * part for it, with the usual structural operations. `again_all` also
	 * unlocks the parts locked as edited by hand, with their decisions;
	 * parts locked as removed (deleted by hand or left out) and decisions
	 * about removed parts are never unlocked, so a part a person removed
	 * never comes back.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $target_id Translation post ID.
	 * @param bool   $for_run   Whether a source run makes the update.
	 * @param string $operation The run's operation (`Jobs\Job::OPERATION_*`).
	 * @return Plan
	 * @throws ServiceError `sitechorus_baseline_unknown` for a translation without a baseline.
	 */
	public function plan_update( Actor $actor, int $target_id, bool $for_run = false, string $operation = Job::OPERATION_RUN ): Plan {
		$this->policy->require_update_translation( $actor, $target_id );

		$record  = $this->tracking->record( $target_id ) ?? $this->unsaved_record( $target_id );
		$state   = $this->tracking->state( $record );
		$options = array(
			'rule'    => $for_run ? $this->registry->find( $record->edition )?->update_rule : null,
			'adapted' => $for_run && self::is_adapted_now( $target_id ),
		);

		if ( Job::translates_again( $operation ) ) {
			$options['only'] = array_map( static fn ( PartState $part ): string => $part->key, $state->parts );
		}

		if ( Job::OPERATION_AGAIN_ALL === $operation ) {
			$options['unlocked'] = array_values(
				array_map(
					static fn ( PartState $part ): string => $part->key,
					array_filter( $state->parts, static fn ( PartState $part ): bool => PartState::LOCK_EDITED === $part->lock && ! in_array( $part->decision, array( PartState::DECISION_REMOVED_BY_HAND, PartState::DECISION_REMOVED_IN_ORIGINAL ), true ) )
				)
			);
		}

		return $this->planner->plan( $state, $record, $this->modified( $record->source_id ), $options );
	}

	/**
	 * Whether a translation is an adapted version as stored now. A run may
	 * have loaded it minutes ago, so the role is read past what this request
	 * cached.
	 *
	 * @param int $target_id Translation post ID.
	 * @return bool
	 */
	public static function is_adapted_now( int $target_id ): bool {
		wp_cache_delete( $target_id, 'post_meta' );

		return GroupMeta::is_adaptation( ObjectRef::post( $target_id ) );
	}

	/**
	 * Apply a plan with translated texts. A run that delivers text into a
	 * person's copy no source has written into yet makes it the run's
	 * translation (see `set_origin()`); an update that waits is not
	 * delivered yet.
	 *
	 * @param Actor                $actor   Actor.
	 * @param Plan                 $plan    Plan.
	 * @param array<string,string> $texts   Texts by source key.
	 * @param array<string,mixed>  $options Applier options.
	 * @return Result
	 */
	public function apply( Actor $actor, Plan $plan, array $texts, array $options = array() ): array {
		$last   = $this->tracking->record( $plan->target_id )->updated_by ?? '';
		$result = $this->applier->apply( $actor, $plan, $texts, $options );

		if ( empty( $result['pending'] ) ) {
			$this->set_origin( $plan->target_id, is_string( $options['source'] ?? null ) ? $options['source'] : ManualSource::ID, false, $result['applied'], $last );
		}

		return $result;
	}

	/**
	 * Mark a translation as up to date: every source part's current version
	 * is accepted against the translation's part that answers it; parts
	 * without one count as left out. Works for every status but missing,
	 * also for translations not checked yet.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @return SyncState
	 */
	public function mark_up_to_date( Actor $actor, int $target_id ): SyncState {
		$this->policy->require_update_translation( $actor, $target_id );

		return $this->locked(
			$target_id,
			function () use ( $actor, $target_id ): SyncState {
				$record = $this->tracking->ensure_record( $target_id );
				$state  = $this->tracking->state( $record );
				$drop   = array();

				foreach ( $state->removed as $part ) {
					if ( null !== $part->entry ) {
						$drop[] = $part->entry->id;
					}
				}

				$committed = $this->tracking->commit(
					$record,
					$state,
					$this->tracking->writer()->for_acknowledgement( $state ),
					$actor,
					'manual',
					array(
						'drop' => $drop,
						'lost' => array(),
					)
				);

				$this->record_activity(
					$actor,
					$record,
					'marked_up_to_date',
					/* translators: %s: Post, such as "the page "Kontakt"". */
					sprintf( __( 'Marked %s as up to date.', 'sitechorus' ), Labels::object( ObjectRef::post( $target_id ) ) ),
					array( 'baseline' => $committed['baseline']->id )
				);

				return $committed['state'];
			}
		);
	}

	/**
	 * Apply translated parts sent for a source and an edition, the way the
	 * segments workflow does. When the edition has no translation yet, it is
	 * created by copying the source's settings; parts not sent stay never
	 * delivered until they arrive. On a translation without a baseline, the
	 * parts sent replace the parts with the same key and the first baseline
	 * is written as if it had been marked up to date.
	 *
	 * Structural changes of the source (removed and moved parts, and what
	 * changed outside the texts, such as a code block) are carried
	 * out only when `source_fingerprint` names the source as it is now, so a
	 * structure the sender has not seen is never applied. Without it, or
	 * when it is stale, the text parts are still checked and applied one by
	 * one, and `structure` says `pending` or `stale`.
	 *
	 * When parts were sent and none of them, and no structure, can be
	 * applied, nothing is written at all (not even a status change); the
	 * result then has no applied parts and the caller reports the refusal.
	 *
	 * An existing translation that is more public than its original (the
	 * original is not published, or has a password the scheduled or
	 * published translation lacks) takes no parts, also not a person's own:
	 * `sitechorus_original_not_public`, also for a dry run, before anything
	 * is written, and again under the lock. A `status` that makes the
	 * translation of a protected original scheduled or published gives it
	 * the original's password in the same write, unless it has its own.
	 *
	 * Options: `status` (`draft` or `publish`), `edited_by_hand` (a person's
	 * own text, which locks it), `source_fingerprint`, `structure` (carry out
	 * moves and removals without checking a fingerprint), `source` (who
	 * wrote the parts, recorded as the parts' writer and, for a new
	 * translation, as its origin: `manual`, `agent` or a run's source ID;
	 * default `agent`), `job_item` (the receipt of the run item applying them),
	 * `expect_no_member` (the parts were made for a new translation: refuse,
	 * writing nothing, when the edition has a translation by now), `dry_run`
	 * (check and plan everything, write nothing).
	 *
	 * A translation in the edition whose post is in the trash does not
	 * count: the parts make a new translation, which takes its place in the
	 * group (`TrashedVersions`), and `unlinked_id` names the post in the
	 * trash (on a dry run, the post that would leave the group). An adapted
	 * version in the trash does count and keeps its language: the parts are
	 * refused with `sitechorus_adapted_version_in_trash` and nothing is
	 * written.
	 *
	 * A translation keeps its address once it exists, so a `slug` part sent
	 * for an existing translation (a batch fetched before it existed has
	 * one) is ignored: it is neither applied, skipped nor rejected, and the
	 * result lists it under `ignored`. Sending a whole batch again with
	 * `status` therefore publishes a draft the batch created.
	 *
	 * @param Actor                           $actor     Actor.
	 * @param int                             $source_id Source post ID.
	 * @param string                          $edition   Edition ID.
	 * @param list<array<string,mixed>>|mixed $segments Parts `{ key, hash, text, target_hash? }`.
	 * @param array<string,mixed>             $options   Options.
	 * @return PartsResult
	 * @throws ServiceError When the request cannot be applied at all.
	 */
	public function apply_parts( Actor $actor, int $source_id, string $edition, mixed $segments, array $options = array() ): array {
		$source_post = get_post( $source_id );

		if ( ! $source_post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The original no longer exists.', 'sitechorus' ), array( 'post' => $source_id ) );
			throw $refusal;
		}

		$this->registry->get( $edition );

		$member  = $this->member_for_creation( $source_id, $edition );
		$trashed = TrashedVersions::in_trash( $member ) ? $member : null;

		if ( null !== $member && TrashedVersions::adapted_in_trash( $member ) ) {
			// An adapted version in the trash keeps its language: no parts make a translation in its place, and none are written into it. Only someone who may change it is told so.
			$this->policy->require_update_translation( $actor, $member->ref->id );
			$refusal = TrashedVersions::adapted_refusal( $member );
			throw $refusal;
		}

		if ( null === $member || null !== $trashed ) {
			$dry_run = ! empty( $options['dry_run'] );

			if ( null !== $trashed && $dry_run ) {
				// The real call unlinks it as it creates the translation (`PostCopier::copy()`); the dry run checks that it may.
				( new TrashedVersions() )->make_way( $actor, $trashed, $edition, true );
			}

			$result = $this->create_from_parts(
				$actor,
				$source_post,
				$edition,
				$segments,
				isset( $options['status'] ) && is_string( $options['status'] ) ? $options['status'] : 'draft',
				! empty( $options['edited_by_hand'] ),
				is_string( $options['source'] ?? null ) ? $options['source'] : 'agent',
				is_string( $options['source_fingerprint'] ?? null ) ? $options['source_fingerprint'] : null,
				$dry_run,
				is_string( $options['job_item'] ?? null ) ? $options['job_item'] : ''
			);

			$result['unlinked_id'] = null !== $trashed && $result['created'] ? $trashed->ref->id : null;

			return $result;
		}//end if

		$without = self::without_slug( $segments );
		$before  = get_post_status( $member->ref->id );
		$result  = $this->apply_to_translation( $actor, $source_post, $member, $without['segments'], $options );

		$result['ignored'] = $without['ignored'];

		if ( empty( $options['dry_run'] ) ) {
			$now                  = get_post_status( $member->ref->id );
			$result['new_status'] = is_string( $now ) && $now !== $before ? $now : null;
		}

		return $result;
	}

	/**
	 * Apply translated parts to the translation that exists in the edition
	 * (see `apply_parts()`).
	 *
	 * @param Actor                           $actor       Actor.
	 * @param WP_Post                         $source_post Source post.
	 * @param Member                          $member      The translation.
	 * @param list<array<string,mixed>>|mixed $segments    Parts, without a slug part.
	 * @param array<string,mixed>             $options     Options of `apply_parts()`.
	 * @return PartsResult
	 * @throws ServiceError When the request cannot be applied at all.
	 */
	private function apply_to_translation( Actor $actor, WP_Post $source_post, Member $member, mixed $segments, array $options ): array {
		$source_id   = (int) $source_post->ID;
		$edition     = $member->edition;
		$status      = isset( $options['status'] ) && is_string( $options['status'] ) ? $options['status'] : null;
		$hand        = ! empty( $options['edited_by_hand'] );
		$origin      = is_string( $options['source'] ?? null ) ? $options['source'] : 'agent';
		$fingerprint = is_string( $options['source_fingerprint'] ?? null ) ? $options['source_fingerprint'] : null;
		$dry_run     = ! empty( $options['dry_run'] );
		$receipt     = is_string( $options['job_item'] ?? null ) ? $options['job_item'] : '';
		$sent        = self::sent( $segments );

		if ( ! empty( $options['expect_no_member'] ) ) {
			// The caller translated for a new translation; one that appeared meanwhile is never written to.
			$refusal = ServiceError::refused(
				'sitechorus_translation_changed',
				/* translators: %s: Language ID. */
				sprintf( __( 'A translation in "%s" was created while these parts were being translated, so nothing was changed. Update that translation instead.', 'sitechorus' ), $edition ),
				array(
					'post'    => $member->ref->id,
					'edition' => $edition,
				)
			);
			throw $refusal;
		}

		$this->policy->require_update_translation( $actor, $member->ref->id );

		$target_post = get_post( $member->ref->id );
		// The status the translation would get from this, null when it keeps its own.
		$shown = null === $status || ! $target_post instanceof WP_Post ? null : InheritedStatus::for_existing( $status, $source_post->post_status, $target_post->post_status );

		if ( $dry_run && null !== $shown && InheritedStatus::needs_publish_right( $shown ) && $target_post instanceof WP_Post ) {
			$this->policy->require_publish_translation( $actor, $target_post->post_type );
		}

		if ( $target_post instanceof WP_Post ) {
			// Refused before anything is checked or written, so a dry run answers as the write would; the write checks again under the lock.
			InheritedStatus::require_not_more_public( $target_post, $source_post );
		}

		$record = $dry_run ? ( $this->tracking->record( $member->ref->id ) ?? $this->unsaved_record( $member->ref->id ) ) : $this->tracking->ensure_record( $member->ref->id );
		$state  = $this->tracking->state( $record );
		$parsed = SegmentBatch::parse( $state->source, $segments );
		$texts  = array();
		$skip   = array();
		$reject = $parsed['rejected'];
		$hashes = $this->target_hashes( $segments );

		foreach ( $parsed['accepted'] as $key => $text ) {
			$part    = $state->part( $key );
			$current = null === $part?->target ? null : $state->target?->segment( (string) $part->target );

			if ( isset( $hashes[ $key ] ) && ( null === $current || ( SegmentHash::of( $current->text ) !== $hashes[ $key ] && $current->hash !== $hashes[ $key ] ) ) ) {
				$reject[] = array(
					'key'     => $key,
					'code'    => 'sitechorus_target_changed',
					'message' => sprintf( /* translators: %s: Segment key. */ __( 'The translation of part "%s" changed since it was fetched. Fetch it again.', 'sitechorus' ), $key ),
					'details' => array( 'current_hash' => null === $current ? null : SegmentHash::of( $current->text ) ),
				);
				continue;
			}

			if ( null !== $part?->lock && ! $hand && null !== $state->baseline ) {
				$skip[] = array(
					'key'     => $key,
					'code'    => 'sitechorus_segment_locked',
					'message' => sprintf( /* translators: %s: Segment key. */ __( 'Part "%s" was edited by hand, so its text was kept.', 'sitechorus' ), $key ),
					'text'    => $current?->text,
				);
				continue;
			}

			$texts[ $key ] = $text;
		}//end foreach

		$structure = self::structure_label( $state, $fingerprint, ! empty( $options['structure'] ) );
		$nothing   = $sent > 0 && array() === $texts;

		if ( null === $state->baseline ) {
			if ( $nothing || $dry_run ) {
				$matched = $dry_run ? $this->match_by_key( $state, $texts, $reject ) : array(
					'by_key'  => array(),
					'applied' => array(),
				);

				if ( null !== $state->target && array() !== $matched['applied'] ) {
					Applier::require_whole( $actor, $member->ref->id, $edition, $state->target->format, $state->target->rebuild( $matched['by_key'] )['fields'] + ( null === $shown ? array() : array( 'post_status' => $shown ) ) );
				}

				return $this->parts_result( $member->ref->id, false, array_keys( $matched['applied'] ), $skip, $reject, $structure, array(), $state, null, array() === $matched['applied'] ? null : $shown );
			}

			return $this->first_check( $actor, $record, $state, $texts, $reject, $status, $hand, $origin, $structure );
		}

		// What WordPress would take from this person's save of the original. A draft gets the texts without it, as when it was made, and stays a draft.
		$gone    = $target_post instanceof WP_Post && 'draft' === $target_post->post_status ? LostHtml::of( $actor, $source_post ) : array();
		$removed = null;

		if ( array() !== $gone ) {
			$stripped = $this->html_a_save_would_remove( $actor, $source_post, array_map( 'strval', array_keys( $texts ) ), $edition );

			if ( $state->lacks_markup() && ( array() !== $texts || self::STRUCTURE_APPLIED !== $structure ) ) {
				$structure = self::STRUCTURE_APPLIED === $structure ? self::STRUCTURE_PENDING : $structure;
				$removed   = self::removed_beside( $gone, $state->source, $stripped, $edition );
			}

			$status  = null === $removed && array() === $stripped ? $status : null;
			$texts   = array_diff_key( $texts, array_flip( array_column( $stripped, 'key' ) ) );
			$reject  = array_merge( $reject, $stripped );
			$nothing = $sent > 0 && array() === $texts;
		}

		$shown = null === $status ? null : $shown;
		$held  = null !== $shown && $target_post instanceof WP_Post && InheritedStatus::needs_publish_right( $shown ) && array() !== LostHtml::missing_from( $state );

		if ( $held ) {
			// Whoever asks for it, it gets the status only once nothing is missing any more.
			$this->policy->require_publish_translation( $actor, $target_post->post_type );
			$status = null;
		}

		$plan = $this->planner->plan(
			$state,
			$record,
			$this->modified( $source_id ),
			array(
				'only'      => array_keys( $texts ),
				'structure' => self::STRUCTURE_APPLIED === $structure,
				'unlocked'  => $hand ? array_keys( $texts ) : array(),
			)
		);

		$planned = self::planned_structure( $plan );
		$whole   = self::STRUCTURE_APPLIED === $structure && ! $plan->partial && array() === array_diff( $plan->translate, array_keys( $texts ) );

		if ( $dry_run ) {
			$this->applier->check_html( $actor, $plan, $record, $state, $texts, $status );
		}

		if ( self::STRUCTURE_APPLIED === $structure && array() === array_filter( $planned ) ) {
			$structure = self::STRUCTURE_NONE;
		}

		if ( $dry_run || ( $nothing && self::STRUCTURE_APPLIED !== $structure ) ) {
			if ( $held ) {
				$missing   = LostHtml::missing_from( $state, array_map( 'strval', array_keys( $texts ) ), $whole );
				$removed ??= self::removed_beside( array( 'content' => $missing ), $state->source, $reject, $edition );
				$shown     = array() === $missing ? $shown : null;
			}

			$placed = array();

			foreach ( $plan->parts as $part ) {
				// A part rewritten in its place is in the plan twice: its earlier version is removed under the same key.
				if ( isset( $texts[ $part['key'] ] ) && ! empty( $part['placed'] ) && Plan::REMOVE !== $part['action'] ) {
					$placed[] = (string) $part['key'];
				}
			}

			return $this->parts_result( $member->ref->id, false, $dry_run ? $placed : array(), $skip, $reject, $structure, $dry_run ? $planned : array(), $state, $removed, $nothing && self::STRUCTURE_APPLIED !== $structure ? null : $shown );
		}

		$result = $this->applier->apply(
			$actor,
			$plan,
			$texts,
			array(
				'status'         => $status,
				'source'         => $origin,
				'edited_by_hand' => $hand,
				'job_item'       => $receipt,
			)
		);

		$changes = array(
			'removed' => $result['removed'],
			'moved'   => $result['moved'],
			'markup'  => $result['markup'],
		);

		foreach ( array_keys( $texts ) as $key ) {
			// A part whose place the translation lost is not written again, and says so.
			if ( true === $state->part( (string) $key )?->was_written() && ! in_array( $key, $result['applied'], true ) && ! in_array( $key, array_column( $result['rejected'], 'key' ), true ) ) {
				$result['rejected'][] = Applier::not_kept( (string) $key );
			}
		}

		if ( self::STRUCTURE_APPLIED === $structure && 0 === array_sum( $changes ) ) {
			$structure = self::STRUCTURE_NONE;
		}

		$this->set_origin( $member->ref->id, $origin, false, $result['applied'], $record->updated_by );

		$state = $result['state'] ?? $state;

		if ( $held ) {
			$missing = LostHtml::missing_from( $state );

			if ( array() === $missing ) {
				$state = $this->give_status( $actor, $member->ref->id, $source_post, $shown ) ?? $state;
			} else {
				$removed ??= self::removed_beside( array( 'content' => $missing ), $state->source, $reject, $edition );
			}
		}

		return $this->parts_result( $member->ref->id, false, $result['applied'], $skip, array_merge( $reject, $result['rejected'] ), $structure, $changes, $state, $removed );
	}

	/**
	 * The pending update of a translation, or null.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @return Baseline|null
	 */
	public function pending( Actor $actor, int $target_id ): ?Baseline {
		$record = $this->tracking->record( $target_id );

		if ( null === $record ) {
			return null;
		}

		$this->policy->require_read_sync( $actor, $record->source_id, $target_id );

		return $this->tracking->baselines()->pending( $record->id );
	}

	/**
	 * Apply a pending update. It goes through the same lock and checks as any
	 * plan; when the source or the translation changed in between, it is
	 * dropped and the translation is outdated again. When WordPress would
	 * remove HTML from this person's save, nothing is written and the update
	 * waits for someone who may publish it.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @return Result
	 * @throws ServiceError `sitechorus_no_pending_update`, or the applier's refusals.
	 */
	public function apply_pending( Actor $actor, int $target_id ): array {
		$this->policy->require_update_translation( $actor, $target_id );

		$record  = $this->tracking->record( $target_id );
		$pending = null === $record ? null : $this->tracking->baselines()->pending( $record->id );

		if ( null === $record || null === $pending ) {
			$refusal = $this->no_pending( $target_id );
			throw $refusal;
		}

		$plan  = Plan::from_array( is_array( $pending->payload['plan'] ?? null ) ? $pending->payload['plan'] : array() );
		$texts = array_map( 'strval', is_array( $pending->payload['texts'] ?? null ) ? $pending->payload['texts'] : array() );

		try {
			$result = $this->applier->apply(
				$actor,
				$plan,
				$texts,
				array(
					'source'   => $pending->source,
					'job_item' => $pending->job_item,
				)
			);
			$this->set_origin( $target_id, $pending->source, false, $result['applied'], $record->updated_by );
		} catch ( ServiceError $error ) {
			if ( in_array( $error->error_code, array( 'sitechorus_source_changed', 'sitechorus_translation_changed' ), true ) ) {
				$this->tracking->baselines()->delete_pending( $record->id );
			}

			throw $error;
		}

		$this->tracking->baselines()->delete_pending( $record->id );

		return $result;
	}

	/**
	 * Drop a pending update.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @throws ServiceError `sitechorus_no_pending_update` when there is none.
	 */
	public function discard_pending( Actor $actor, int $target_id ): void {
		$this->policy->require_update_translation( $actor, $target_id );

		$record = $this->tracking->record( $target_id );

		if ( null === $record || null === $this->tracking->baselines()->pending( $record->id ) ) {
			$refusal = $this->no_pending( $target_id );
			throw $refusal;
		}

		$this->tracking->baselines()->delete_pending( $record->id );
	}

	/**
	 * Run a write while holding the translation's lock, reading both posts
	 * afresh once the lock is held.
	 *
	 * @template T
	 * @param int          $target_id Translation post ID.
	 * @param callable():T $work      The write.
	 * @return T
	 * @throws ServiceError `sitechorus_translation_busy` when another update holds the lock.
	 */
	public function locked( int $target_id, callable $work ): mixed {
		if ( ! $this->lock->acquire( $target_id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_busy',
				__( 'Another update of this translation is running. Try again in a moment. Nothing was changed.', 'sitechorus' ),
				array( 'post' => $target_id )
			);
			throw $refusal;
		}

		try {
			// Another request may have saved either post since this one cached it.
			$this->tracking->reload( $target_id );

			return $work();
		} finally {
			$this->lock->release( $target_id );
		}
	}

	/**
	 * Record a hand action on a translation in the activity log. Texts are
	 * never recorded.
	 *
	 * @param Actor               $actor   Actor.
	 * @param Record              $record  Record.
	 * @param string              $action  Action.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details IDs and values.
	 */
	public function record_activity( Actor $actor, Record $record, string $action, string $message, array $details ): void {
		$meta = GroupMeta::read( ObjectRef::post( $record->target_id ) );

		$this->activity->record( $actor, $action, $message, ObjectRef::post( $record->target_id ), $record->edition, (string) $meta['group'], $details + array( 'source_id' => $record->source_id ) );
	}

	/**
	 * The source's modification time, which a plan captures.
	 *
	 * @param int $source_id Source post ID.
	 * @return string
	 */
	public function modified( int $source_id ): string {
		$post = get_post( $source_id );

		return $post instanceof WP_Post ? (string) $post->post_modified_gmt : '';
	}

	/**
	 * Create a translation from the parts sent: a copy of the source's
	 * settings, with the parts sent written over the copied text. Nothing is
	 * created when parts were sent and none of them can be applied, only a
	 * run keeps a draft then, as its item says what is missing.
	 *
	 * The copy is always saved as a draft first, whoever creates it (a run
	 * or the segments routes). It gets the status asked for, never more
	 * public than the original and with the original's password, only once
	 * its record and baseline are committed and every part sent was written
	 * (none was refused), so a new translation is never public while a part
	 * of it still holds the original's text. A text that was written but
	 * reads back as more than one part is reported (`sitechorus_part_not_kept`)
	 * without holding the status back: it is on the page. Once the copy exists, parts that do not fit it
	 * are rejected one by one instead of stopping the whole write: a part
	 * that lost HTML while WordPress saved the copy (WordPress removes HTML
	 * from the saves of people who may not post unfiltered HTML) with
	 * `sitechorus_html_removed`, others with the code of the marker check.
	 * Only when WordPress refuses to save the texts is the copy removed
	 * again; it joins the original's translations once they are saved, so
	 * nothing has changed then, also for a version in the trash it would
	 * have replaced.
	 *
	 * @param Actor       $actor       Actor.
	 * @param WP_Post     $source      Source post.
	 * @param string      $edition     Edition ID.
	 * @param mixed       $segments    Parts sent.
	 * @param string      $status      `draft` or `publish`.
	 * @param bool        $hand        Whether the texts are a person's own.
	 * @param string      $origin      Translation source.
	 * @param string|null $fingerprint Source fingerprint the sender saw.
	 * @param bool        $dry_run     Only check.
	 * @param string      $receipt     Receipt of the run item creating it.
	 * @return PartsResult
	 */
	private function create_from_parts( Actor $actor, WP_Post $source, string $edition, mixed $segments, string $status, bool $hand, string $origin, ?string $fingerprint, bool $dry_run, string $receipt = '' ): array {
		$full      = ( new PostSegmenter() )->segment( $source, true );
		$parsed    = SegmentBatch::parse( $full, $segments );
		$sent      = self::sent( $segments ) > 0;
		$structure = null !== $fingerprint && Fingerprint::source( $full ) !== $fingerprint ? self::STRUCTURE_STALE : self::STRUCTURE_NONE;
		$gone      = LostHtml::of( $actor, $source );

		// Before anything is created, so a dry run refuses what the write would.
		$stripped = $dry_run || array() !== $gone ? $this->html_a_save_would_remove( $actor, $source, array_map( 'strval', array_keys( $parsed['accepted'] ) ), $edition, true ) : array();
		$reject   = array_merge( $parsed['rejected'], $stripped );
		$texts    = array_diff_key( $parsed['accepted'], array_flip( array_column( $stripped, 'key' ) ) );
		$nothing  = $sent && array() === ( '' === $receipt ? $texts : $parsed['accepted'] );
		$wanted   = InheritedStatus::capped( $status, $source->post_status );

		if ( $dry_run || $nothing ) {
			$this->policy->require_copy( $actor, $source->ID, $source->post_type, InheritedStatus::needs_publish_right( $wanted ) );

			$note = $dry_run && ! $nothing ? self::removed_beside( $gone, $full, $reject, $edition, false ) : null;

			return $this->parts_result( null, $dry_run && ! $nothing, $dry_run ? array_keys( $texts ) : array(), array(), $reject, $structure, array(), null, $note );
		}

		// The status asked for, never more public than the original; the right to give it is checked before anything is created.
		PostCopier::require_status( $status );

		if ( InheritedStatus::needs_publish_right( $wanted ) ) {
			$this->policy->require_copy( $actor, $source->ID, $source->post_type, true );
		}

		$written = array();
		$lost    = array();

		// What the copy starts as when WordPress takes HTML from it, and where the original's parts are in there.
		$made   = array() === $gone ? null : $this->tracking->snapshot( LostHtml::as_saved( $actor, $source ) );
		$places = null === $made ? null : self::places_in( $full, $made );

		// Every new translation starts as a draft: it is public only once every part sent is written.
		try {
			$copy = ( new PostCopier() )->copy(
				$actor,
				$source->ID,
				$edition,
				'draft',
				false,
				false,
				write: function ( int $copy_id ) use ( $actor, $full, $texts, $edition, $places, $sent, $receipt, &$nothing, &$reject, &$written, &$lost ): void {
					[ $written, $lost ] = $this->write_into_copy( $actor, $copy_id, $full, $texts, $edition, $places, $reject );

					$nothing = $sent && array() === $written && '' === $receipt;

					if ( $nothing ) {
						// The copy goes again.
						$refusal = ServiceError::refused( LostHtml::CODE, '' );
						throw $refusal;
					}
				}
			);
		} catch ( ServiceError $error ) {
			if ( ! $nothing ) {
				throw $error;
			}

			return $this->parts_result( null, false, array(), array(), $reject, $structure, array(), null );
		}//end try

		$copy_id = (int) $copy['post_id'];

		$record = $this->tracking->ensure_record( $copy_id );
		$state  = $this->tracking->state( $record, $made );
		$parts  = array();

		foreach ( array_diff_key( $written, array( self::SLUG_PART => true ) ) as $key => $text ) {
			$parts[ $places[ $key ] ?? $key ] = $text;
		}

		$committed = $this->tracking->commit(
			$record,
			$state,
			$this->tracking->writer()->for_creation( $state->source, $parts, $lost ),
			$actor,
			$origin,
			array(
				'lock'     => $hand ? array_keys( $parts ) : array(),
				'lost'     => array_keys( $gone ),
				'job_item' => $receipt,
			)
		);

		$this->set_origin( $copy_id, $origin, true, array_keys( $written ) );

		// A part whose text was not written keeps the translation a draft. A text that was written but reads back as more than one part (`sitechorus_part_not_kept`) is on the page, so it does not.
		$unwritten = $reject;
		$removed   = self::removed_beside( $gone, $full, $reject, $edition );
		$lost      = $committed['state']->not_kept( array_keys( $parts ) );
		$lost      = array_values( array_filter( array_map( 'strval', array_keys( $written ) ), static fn ( string $key ): bool => in_array( $places[ $key ] ?? $key, $lost, true ) ) );
		$reject    = array_merge( $reject, array_map( array( Applier::class, 'not_kept' ), $lost ) );
		$state     = $committed['state'];

		if ( null !== $made ) {
			// Against the original itself, which has what WordPress took from the copy.
			$record = $this->tracking->record( $copy_id );
			$state  = null === $record ? $state : $this->tracking->refresh( $record, null, true );
		} elseif ( array() === $unwritten && 'draft' !== $wanted ) {
			$state = $this->give_status( $actor, $copy_id, $source, $wanted ) ?? $state;
		}

		// Applied in the order the parts were sent.
		return $this->parts_result( $copy_id, true, array_values( array_diff( array_keys( array_intersect_key( $texts, $written ) ), $lost ) ), array(), $reject, $structure, array(), $state, $removed );
	}

	/**
	 * What WordPress took from a translation that its rejected parts do not
	 * say already, null for nothing.
	 *
	 * @param array<string,list<string>> $gone    What it took (`LostHtml::of()`).
	 * @param SegmentedPost              $full    The original, segmented.
	 * @param list<array<string,mixed>>  $reject  Rejected parts.
	 * @param string                     $edition The translation's edition.
	 * @param bool                       $done    Whether it was saved; a dry run says what would be.
	 * @return Note|null
	 */
	private static function removed_beside( array $gone, SegmentedPost $full, array $reject, string $edition, bool $done = true ): ?array {
		$told = array();

		foreach ( $reject as $entry ) {
			if ( LostHtml::CODE !== ( $entry['code'] ?? null ) ) {
				continue;
			}

			$markup = implode( '', array_column( $full->segment( (string) $entry['key'] )->placeholders ?? array(), 'markup' ) );
			$told   = array_merge( $told, (array) ( $entry['details']['tags'] ?? array() ), array_map( 'strtolower', preg_match_all( '/<([a-z][a-z0-9-]*)/i', $markup, $found ) > 0 ? $found[1] : array() ) );
		}

		// A part names the element, also when only an attribute of it went.
		$names = array_filter( LostHtml::names( $gone ), static fn ( string $name ): bool => array() === array_intersect( array( $name, explode( ' ', $name )[0] ), $told ) );

		return array() === $names ? null : LostHtml::note( $names, $edition, $done );
	}

	/**
	 * Write the texts of a new translation into its copy, which is not
	 * linked to the original yet.
	 *
	 * @param Actor                     $actor   Who the copy is for.
	 * @param int                       $copy_id The copy.
	 * @param SegmentedPost             $full    The original, segmented.
	 * @param array<string,string>      $texts   Texts sent, by key.
	 * @param string                    $edition The copy's edition.
	 * @param array<string,string>|null $places  Where the original's parts are in the copy (`places_in()`), null when under the same keys.
	 * @param list<array<string,mixed>> $reject  Rejected parts, extended.
	 * @return array{0:array<string,string>,1:list<string>} The texts written, by key, and the keys of the parts the copy lost while WordPress saved it.
	 * @throws ServiceError `sitechorus_save_failed` when WordPress refuses to save them.
	 */
	private function write_into_copy( Actor $actor, int $copy_id, SegmentedPost $full, array $texts, string $edition, ?array $places, array &$reject ): array {
		$target = get_post( $copy_id );

		if ( ! $target instanceof WP_Post || array() === $texts ) {
			return array( array(), array() );
		}

		$segmented = ( new PostSegmenter() )->segment( $target, true );
		$known     = $this->fitting_texts( $actor, $full, $segmented, $texts, $edition, $places, $reject );
		$changes   = $segmented->rebuild( null === $places ? $known : array_combine( array_map( static fn ( int|string $key ): string => $places[ $key ], array_keys( $known ) ), $known ) );
		$rejected  = array_flip( array_column( $reject, 'key' ) );

		// Parts the copy lost while WordPress saved it: the record holds no copied text of theirs. With `$places`, the record is not about them at all.
		$lost = null !== $places ? array() : array_values( array_filter( array_map( 'strval', array_column( $reject, 'key' ) ), static fn ( string $key ): bool => null === $segmented->segment( $key ) && in_array( $full->field_of( $key ), self::FIELDS_SAVED_WITH_COPY, true ) ) );

		// Translated custom fields are not copied, so the copy has none
		// of them yet: their parts are rebuilt from the source's fields.
		$fields = array_diff_key( array_filter( $texts, static fn ( string $key ): bool => str_starts_with( $key, 'meta/' ), ARRAY_FILTER_USE_KEY ), $known, $rejected );

		if ( array() !== $fields ) {
			$changes['meta'] += $full->rebuild( $fields )['meta'];
		}

		$written = $known + $fields;

		// WordPress gives a draft no address of its own, so the copy has no slug part to rebuild: the slug sent becomes its address, which publishing it later keeps.
		if ( isset( $texts[ self::SLUG_PART ] ) && ! isset( $known[ self::SLUG_PART ] ) && ! isset( $rejected[ self::SLUG_PART ] ) && ! TranslatableTypes::has_fixed_slug( $target->post_type ) ) {
			$changes['fields']['post_name'] = sanitize_title( $texts[ self::SLUG_PART ] );
			$written[ self::SLUG_PART ]     = $texts[ self::SLUG_PART ];
		}

		SyncHooks::without_tracking( $copy_id, fn () => ( new FormatWriter() )->save( $actor, $copy_id, $segmented->format, $changes['fields'], $changes['meta'], $changes['seo'] ) );

		return array( $written, $lost );
	}

	/**
	 * The texts sent for a new translation that fit its copy's parts, by
	 * key. A part of the copy that no longer has the original's markup lost
	 * HTML while WordPress saved the copy, and so did a part of the title,
	 * excerpt or content that the copy no longer has at all (a standalone
	 * `<iframe>` whose title is the part): their texts are rejected with
	 * `sitechorus_html_removed`. A text that does not fit its part for
	 * another reason is rejected with the code of the marker check. Texts
	 * of the fields the copy does not have (custom fields, the slug) are
	 * left to the caller.
	 *
	 * @param Actor                     $actor     Who the copy is for.
	 * @param SegmentedPost             $original  The original, segmented.
	 * @param SegmentedPost             $copy      The copy, segmented.
	 * @param array<string,string>      $texts     Texts sent, by key.
	 * @param string                    $edition   The copy's edition.
	 * @param array<string,string>|null $places    Where the original's parts are in the copy, null when under the same keys.
	 * @param list<array<string,mixed>> $reject    Rejected parts, extended.
	 * @return array<string,string>
	 */
	private function fitting_texts( Actor $actor, SegmentedPost $original, SegmentedPost $copy, array $texts, string $edition, ?array $places, array &$reject ): array {
		$known = array();

		foreach ( $texts as $key => $text ) {
			$part = null === $places || isset( $places[ $key ] ) ? $copy->segment( $places[ $key ] ?? (string) $key ) : null;
			$from = $original->segment( (string) $key );

			if ( null === $part ) {
				if ( null !== $from && in_array( $original->field_of( (string) $key ), self::FIELDS_SAVED_WITH_COPY, true ) ) {
					$reject[] = self::html_removed( $actor, $from, null, $edition );
				}

				continue;
			}

			if ( null !== $from && ! self::is_whole( $from, $part ) ) {
				$reject[] = self::html_removed( $actor, $from, $part, $edition );
				continue;
			}

			try {
				Placeholders::check( $part, $text );
			} catch ( ServiceError $error ) {
				$reject[] = array(
					'key'     => (string) $key,
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
					'details' => $error->details,
				);
				continue;
			}

			$known[ (string) $key ] = $text;
		}//end foreach

		return $known;
	}

	/**
	 * Whether a part still has all the markup of the original's once
	 * WordPress saved it, which writes some of it in another way: `&amp;` for
	 * the `&` in an address, a style without its spaces.
	 *
	 * @param Segment $from The original's part.
	 * @param Segment $part The part as WordPress saved it.
	 * @return bool
	 */
	private static function is_whole( Segment $from, Segment $part ): bool {
		$markup = array_column( $part->placeholders, null, 'number' );

		foreach ( $from->placeholders as $placeholder ) {
			$there = $markup[ $placeholder->number ] ?? null;

			if ( null === $there || $there->paired !== $placeholder->paired || ! HtmlFiltering::are_alike( $placeholder->markup, $there->markup ) ) {
				return false;
			}
		}

		return count( $markup ) === count( $from->placeholders );
	}

	/**
	 * Where the original's parts are in what WordPress made of it, by key.
	 * They are found by their texts: WordPress leaves the code of a script it
	 * takes out as text, so the parts after it can have other keys.
	 *
	 * @param SegmentedPost $original The original.
	 * @param SegmentedPost $saved    The original as WordPress saved it.
	 * @return array<string,string> Without those that went.
	 */
	private static function places_in( SegmentedPost $original, SegmentedPost $saved ): array {
		$theirs = $saved->segments();
		$found  = ( new Matcher( true ) )->align( array_map( array( MatchItem::class, 'by_text' ), $original->segments() ), array_map( array( MatchItem::class, 'by_text' ), $theirs ) );
		$places = array();

		foreach ( $original->segments() as $index => $segment ) {
			$there = $found->new_for( $index );

			if ( null !== $there ) {
				$places[ $segment->key ] = $theirs[ $there ]->key;
			}
		}

		return $places;
	}

	/**
	 * The parts of the title, excerpt and content whose HTML WordPress
	 * would remove if it saved the original's markup for this person, each
	 * as a `sitechorus_html_removed` rejection: the original's fields are run
	 * through the filters a save for that person gets, and each part's
	 * markup is compared with the original's by the test `Planner::fits()`
	 * uses. Nothing is written. Empty for people who may post unfiltered
	 * HTML, whose saves WordPress does not filter, unless `$anyone` asks for
	 * what a save would lose whoever it is for.
	 *
	 * A translation kept as a draft because WordPress removed HTML from it
	 * asks this before it is written again for a person WordPress filters,
	 * so it is never published with that HTML missing.
	 *
	 * @param Actor   $actor    Who the write is for.
	 * @param WP_Post $original The original.
	 * @param array   $keys     The original's part keys the write would rebuild.
	 * @phpstan-param list<string> $keys
	 * @param string  $edition  The translation's edition.
	 * @param bool    $anyone   Whether to look also for people whose saves WordPress does not filter.
	 * @return list<array{key:string,code:string,message:string,details:array<string,mixed>}>
	 */
	public function html_a_save_would_remove( Actor $actor, WP_Post $original, array $keys, string $edition, bool $anyone = false ): array {
		if ( array() === $keys || ( ! $anyone && ! HtmlFiltering::filters( $actor ) ) ) {
			return array();
		}

		$full     = ( new PostSegmenter() )->segment( $original, true );
		$filtered = ( new PostSegmenter() )->segment( LostHtml::as_saved( $actor, $original ), true );
		$places   = self::places_in( $full, $filtered );
		$reject   = array();

		foreach ( $keys as $key ) {
			$from = $full->segment( $key );

			if ( null === $from || ! in_array( $full->field_of( $key ), self::FIELDS_SAVED_WITH_COPY, true ) ) {
				continue;
			}

			$part = isset( $places[ $key ] ) ? $filtered->segment( $places[ $key ] ) : null;

			if ( null === $part || ! self::is_whole( $from, $part ) ) {
				$reject[] = self::html_removed( $actor, $from, $part, $edition );
			}
		}

		return $reject;
	}

	/**
	 * The rejection of a part whose HTML WordPress removed while it saved the
	 * new translation: the elements of the original's part that the copy's
	 * part lost, by tag name (`details.tags`), and whether WordPress
	 * filtered the save by the person's rights (`details.filtered`). When
	 * the copy lost the whole part, the element the part belongs to is
	 * named, from its key (`html/iframe/@title`: `iframe`).
	 *
	 * @param Actor        $actor   Who the copy is for.
	 * @param Segment      $from    The original's part.
	 * @param Segment|null $part    The copy's part, null when the copy lost it.
	 * @param string       $edition The copy's edition.
	 * @return array{key:string,code:string,message:string,details:array<string,mixed>}
	 */
	private static function html_removed( Actor $actor, Segment $from, ?Segment $part, string $edition ): array {
		$kept = array();

		foreach ( null === $part ? array() : $part->placeholders as $placeholder ) {
			$kept[] = $placeholder->markup;
		}

		$tags = array();

		// `html/iframe/@title`, `blocks/6/iframe/2/@title`, `html/button/+1`: the element is the last step before its number, run or attribute.
		if ( null === $part && 1 === preg_match( '#/([a-z][a-z0-9-]*)(?:/[0-9]+)?(?:/@[^/]+|/\+[0-9]+)?$#i', $from->key, $match ) ) {
			$tags[ strtolower( $match[1] ) ] = true;
		}

		foreach ( $from->placeholders as $placeholder ) {
			$found = array_key_first( array_filter( $kept, static fn ( string $markup ): bool => HtmlFiltering::are_alike( $placeholder->markup, $markup ) ) );

			if ( null !== $found ) {
				unset( $kept[ $found ] );
				continue;
			}

			if ( 1 === preg_match( '/^<([a-z][a-z0-9-]*)/i', ltrim( $placeholder->markup ), $match ) ) {
				$tags[ strtolower( $match[1] ) ] = true;
			}
		}

		$tags     = array_keys( $tags );
		$filtered = HtmlFiltering::filters( $actor );
		$language = Labels::language( $edition );
		$names    = HtmlFiltering::named( $tags );
		if ( null === $part ) {
			$message = $filtered
				/* translators: 1: HTML tags, such as "<iframe>", 2: Part key, 3: Language name. */
				? sprintf( __( 'WordPress removed %1$s and with it part "%2$s" when it saved the %3$s page, because the person it was saved for may not publish that HTML. The part was not written. Someone who may publish any HTML can send it again.', 'sitechorus' ), $names, $from->key, $language )
				/* translators: 1: HTML tags, such as "<iframe>", 2: Part key, 3: Language name. */
				: sprintf( __( 'WordPress removed %1$s and with it part "%2$s" when it saved the %3$s page, so the part was not written.', 'sitechorus' ), $names, $from->key, $language );
		} else {
			$message = $filtered
				/* translators: 1: HTML tags, such as "<input>", 2: Part key, 3: Language name. */
				? sprintf( __( 'WordPress removed %1$s from part "%2$s" when it saved the %3$s page, because the person it was saved for may not publish that HTML. The part was not written. Someone who may publish any HTML can send it again.', 'sitechorus' ), $names, $from->key, $language )
				/* translators: 1: HTML tags, such as "<input>", 2: Part key, 3: Language name. */
				: sprintf( __( 'WordPress removed %1$s from part "%2$s" when it saved the %3$s page, so the part was not written.', 'sitechorus' ), $names, $from->key, $language );
		}

		$refusal = ServiceError::refused(
			'sitechorus_html_removed',
			$message,
			array(
				'key'      => $from->key,
				'tags'     => $tags,
				'filtered' => $filtered,
			)
		);

		return array(
			'key'     => $from->key,
			'code'    => $refusal->error_code,
			'message' => $refusal->getMessage(),
			'details' => $refusal->details,
		);
	}

	/**
	 * Give a translation the status it was asked for, once every part sent
	 * for a new one is written, or one that lacked HTML is whole: through
	 * `FormatWriter`, so the save gets the HTML filtering of the person it
	 * is for, with the original's password when the status would otherwise
	 * make the translation more public than its original. The copy already
	 * has the original's date and author.
	 *
	 * @param Actor   $actor    Who the translation is for.
	 * @param int     $copy_id  The translation.
	 * @param WP_Post $original Its original.
	 * @param string  $status   The status, already capped by the original's.
	 * @return SyncState|null The translation's state with its new status, null when it could not be read.
	 */
	private function give_status( Actor $actor, int $copy_id, WP_Post $original, string $status ): ?SyncState {
		$translation = get_post( $copy_id );

		if ( ! $translation instanceof WP_Post ) {
			return null;
		}

		$fields   = array( 'post_status' => $status );
		$password = InheritedStatus::password_for( $status, $translation, $original );

		if ( null !== $password ) {
			// In the same write, so the translation is never public without it.
			$fields['post_password'] = $password;
		}

		SyncHooks::without_tracking( $copy_id, static fn () => ( new FormatWriter() )->save( $actor, $copy_id, ( new FormatDetector() )->declared( $translation ), $fields ) );

		// The record caches the translation's status: store it as it is now.
		$record = $this->tracking->record( $copy_id );

		return null === $record ? null : $this->tracking->refresh( $record, null, true );
	}

	/**
	 * Apply parts to a translation that has no baseline: the parts sent
	 * replace the parts with the same key, the others stay as they are, and
	 * the first baseline acknowledges the whole translation.
	 *
	 * @param Actor                     $actor  Actor.
	 * @param Record                    $record Record.
	 * @param SyncState                 $state  State (without baseline).
	 * @param array<string,string>      $texts  Texts by source key.
	 * @param list<array<string,mixed>> $reject Parts already rejected.
	 * @param string|null               $status Status to set.
	 * @param bool                      $hand   Whether the texts are a person's own.
	 * @param string                    $origin Translation source.
	 * @param string                    $structure Structure result to report.
	 * @return PartsResult
	 */
	private function first_check( Actor $actor, Record $record, SyncState $state, array $texts, array $reject, ?string $status, bool $hand, string $origin, string $structure ): array {
		return $this->locked(
			$record->target_id,
			function () use ( $actor, $record, $state, $texts, $reject, $status, $hand, $origin, $structure ): array {
				$fresh = $this->tracking->state( $record );

				if ( $fresh->source_fingerprint !== $state->source_fingerprint || $fresh->target_fingerprint !== $state->target_fingerprint || null !== $fresh->baseline ) {
					$refusal = ServiceError::refused(
						'sitechorus_translation_changed',
						__( 'The translation or its original changed while the parts were checked, so nothing was changed. Send the parts again.', 'sitechorus' ),
						array( 'post' => $record->target_id )
					);
					throw $refusal;
				}

				$target  = $state->target;
				$matched = $this->match_by_key( $state, $texts, $reject );
				$by_key  = $matched['by_key'];
				$applied = $matched['applied'];

				if ( array() === $applied ) {
					// Nothing to put in: the translation stays not checked yet, unchanged.
					return $this->parts_result( $record->target_id, false, array(), array(), $reject, $structure, array(), $state );
				}

				$changes = null === $target ? array(
					'fields' => array(),
					'meta'   => array(),
					'seo'    => array(),
				) : $target->rebuild( $by_key );
				$post    = get_post( $record->target_id );

				$original = get_post( $record->source_id );
				$status   = null === $status || ! $post instanceof WP_Post || ! $original instanceof WP_Post ? $status : InheritedStatus::for_existing( $status, $original->post_status, $post->post_status );

				if ( null !== $status && $post instanceof WP_Post && $post->post_status !== $status ) {
					if ( InheritedStatus::needs_publish_right( $status ) ) {
						$this->policy->require_publish_translation( $actor, $post->post_type );
					}

					$changes['fields']['post_status'] = $status;
					$password                         = $original instanceof WP_Post ? InheritedStatus::password_for( $status, $post, $original ) : null;

					if ( null !== $password ) {
						// In the same write, so the translation is never public without it.
						$changes['fields']['post_password'] = $password;
					}
				}

				if ( $post instanceof WP_Post && $original instanceof WP_Post ) {
					// The lock is held and both posts were read afresh: no text for a translation more public than its original.
					InheritedStatus::require_not_more_public( $post, $original );
				}

				if ( null !== $target && ( array() !== $changes['fields'] || array() !== $changes['meta'] || array() !== $changes['seo'] ) ) {
					Applier::require_whole( $actor, $record->target_id, $record->edition, $target->format, $changes['fields'] );
					SyncHooks::without_tracking( $record->target_id, fn () => ( new FormatWriter() )->save( $actor, $record->target_id, $target->format, $changes['fields'], $changes['meta'], $changes['seo'] ) );
				}

				$committed = $this->tracking->commit(
					$record,
					$state,
					$this->tracking->writer()->for_acknowledgement( $state, $applied ),
					$actor,
					$origin,
					array( 'lock' => $hand ? array_keys( $applied ) : array() )
				);

				$this->set_origin( $record->target_id, $origin, false, array_keys( $applied ), $record->updated_by );

				$lost = $committed['state']->not_kept( array_keys( $applied ) );

				return $this->parts_result( $record->target_id, false, array_values( array_diff( array_keys( $applied ), $lost ) ), array(), array_merge( $reject, array_map( array( Applier::class, 'not_kept' ), $lost ) ), $structure, array(), $committed['state'] );
			}
		);
	}

	/**
	 * The parts sent for a translation without a baseline, matched by key to
	 * the translation's parts; parts without a matching part are rejected.
	 *
	 * @param SyncState                 $state  State (without baseline).
	 * @param array<string,string>      $texts  Texts by source key.
	 * @param list<array<string,mixed>> $reject Rejected parts, extended.
	 * @return array{by_key:array<string,string>,applied:array<string,string>}
	 */
	private function match_by_key( SyncState $state, array $texts, array &$reject ): array {
		$by_key  = array();
		$applied = array();

		foreach ( $texts as $key => $text ) {
			$part    = $state->part( $key );
			$current = null === $part?->target || null === $state->target ? null : $state->target->segment( (string) $part->target );

			if ( null === $current || array() !== Placeholders::problems( $current, $text ) ) {
				$reject[] = array(
					'key'     => $key,
					'code'    => 'sitechorus_unknown_segment',
					'message' => sprintf( /* translators: %s: Segment key. */ __( 'The translation has no part that matches "%s", so it was not changed.', 'sitechorus' ), $key ),
					'details' => array(),
				);
				continue;
			}

			$by_key[ $current->key ] = $text;
			$applied[ $key ]         = $text;
		}

		return array(
			'by_key'  => $by_key,
			'applied' => $applied,
		);
	}

	/**
	 * The translation of a source in an edition: the member of the source's
	 * group in that edition, or null when there is none yet. Routes address
	 * a translation through the post it tracks, so a member made from
	 * another post is refused with that post's ID.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Edition ID.
	 * @return Member|null
	 * @throws ServiceError When the source is in that edition itself, or the member there tracks another post or is the original.
	 */
	public function member_for( int $source_id, string $edition ): ?Member {
		$this->registry->get( $edition );

		$members = new Members();
		$item    = $members->objects()->get( ObjectRef::post( $source_id ) );
		$member  = $members->of( $item );

		if ( $member->edition === $edition ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_taken',
				/* translators: 1: Post ID, 2: Language ID. */
				sprintf( __( 'Post %1$d is itself in the language "%2$s". Name the language to translate it into.', 'sitechorus' ), $source_id, $edition ),
				array( 'edition' => $edition )
			);
			throw $refusal;
		}

		$found = null;
		foreach ( $members->group_of( $member ) as $other ) {
			if ( $other->edition === $edition ) {
				$found = $other;
			}
		}

		if ( null === $found ) {
			return null;
		}

		$tracked = $found->is_original() ? null : $found->source_id;

		if ( null === $tracked ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_a_translation',
				/* translators: 1: Post ID, 2: Post ID. */
				sprintf( __( 'Post %1$d, the version in that language, is the original. It is not translated from post %2$d.', 'sitechorus' ), $found->ref->id, $source_id ),
				array(
					'post'      => $found->ref->id,
					'next_step' => array(
						/* translators: %d: Post ID. */
						'text' => sprintf( __( 'Read post %d to see which posts are translated from it.', 'sitechorus' ), $found->ref->id ),
					),
				)
			);
			throw $refusal;
		}

		if ( $tracked !== $source_id ) {
			$refusal = ServiceError::refused(
				'sitechorus_tracks_other_source',
				/* translators: 1: Post ID of the translation, 2: Post ID of the post it tracks. */
				sprintf( __( 'Post %1$d is translated from post %2$d, not from this post. Address it through post %2$d.', 'sitechorus' ), $found->ref->id, $tracked ),
				array(
					'post'      => $found->ref->id,
					'source'    => $tracked,
					'next_step' => array(
						/* translators: %d: Post ID. */
						'text' => sprintf( __( 'Address the translation through post %d, the post it was made from.', 'sitechorus' ), $tracked ),
					),
				)
			);
			throw $refusal;
		}

		return $found;
	}

	/**
	 * The translation of a source in an edition for what may create one: as
	 * `member_for()`, but a version in the trash is found whichever post it
	 * was made from. It does not count (`TrashedVersions`), so it does not
	 * keep this post from being translated.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Edition ID.
	 * @return Member|null
	 * @throws ServiceError When `member_for()` refuses and there is no version in the trash.
	 */
	public function member_for_creation( int $source_id, string $edition ): ?Member {
		try {
			return $this->member_for( $source_id, $edition );
		} catch ( ServiceError $error ) {
			$trashed = null;

			if ( 'sitechorus_tracks_other_source' === $error->error_code ) {
				$members = new Members();
				$trashed = ( new TrashedVersions( $members ) )->find( $members->of( $members->objects()->get( ObjectRef::post( $source_id ) ) ), $edition );
			}

			if ( null === $trashed ) {
				throw $error;
			}

			return $trashed;
		}
	}

	/**
	 * The parts sent for an existing translation without its slug part,
	 * which only a new translation takes, and the keys left out. Parts that
	 * are not a list stay as they are, so the batch check refuses them.
	 *
	 * @param mixed $segments Parts sent, as a list or as `{ "segments": [...] }`.
	 * @return array{segments:mixed,ignored:list<string>}
	 */
	private static function without_slug( mixed $segments ): array {
		$wrapped = is_array( $segments ) && array_key_exists( 'segments', $segments );
		$list    = $wrapped ? $segments['segments'] : $segments;

		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			return array(
				'segments' => $segments,
				'ignored'  => array(),
			);
		}

		$kept    = array();
		$ignored = array();

		foreach ( $list as $item ) {
			if ( is_array( $item ) && self::SLUG_PART === ( $item['key'] ?? null ) ) {
				$ignored[ self::SLUG_PART ] = self::SLUG_PART;
				continue;
			}

			$kept[] = $item;
		}

		return array(
			'segments' => $wrapped ? array( 'segments' => $kept ) + $segments : $kept,
			'ignored'  => array_values( $ignored ),
		);
	}

	/**
	 * The number of parts a request sent.
	 *
	 * @param mixed $segments Parts sent, as a list or as `{ "segments": [...] }`.
	 * @return int
	 */
	private static function sent( mixed $segments ): int {
		if ( is_array( $segments ) && array_key_exists( 'segments', $segments ) ) {
			$segments = $segments['segments'];
		}

		return is_array( $segments ) ? count( $segments ) : 0;
	}

	/**
	 * What happens to the source's structural changes, before planning:
	 * `applied` when the sender saw the source as it is now (or structure is
	 * forced), `stale` when it saw another version, `pending` when it named
	 * none and there are moves, removals or changes outside the texts to
	 * carry out, else `none`.
	 *
	 * @param SyncState   $state       State.
	 * @param string|null $fingerprint Source fingerprint the sender saw.
	 * @param bool        $forced      Whether structure is carried out without a fingerprint.
	 * @return string
	 */
	private static function structure_label( SyncState $state, ?string $fingerprint, bool $forced ): string {
		if ( null !== $fingerprint && ! hash_equals( $state->source_fingerprint, $fingerprint ) ) {
			return self::STRUCTURE_STALE;
		}

		if ( null === $state->baseline ) {
			return self::STRUCTURE_NONE;
		}

		if ( null !== $fingerprint || $forced ) {
			return self::STRUCTURE_APPLIED;
		}

		$set = $state->change_set();

		return array() === array_merge( $set['removed'], $set['moved'], $set['markup'] ) ? self::STRUCTURE_NONE : self::STRUCTURE_PENDING;
	}

	/**
	 * Moves, removals and changes outside the texts a plan carries out.
	 *
	 * @param Plan $plan Plan.
	 * @return array{removed:int,moved:int,markup:int}
	 */
	private static function planned_structure( Plan $plan ): array {
		$counts = array(
			'removed' => 0,
			'moved'   => 0,
			'markup'  => count( $plan->markup ),
		);

		foreach ( $plan->parts as $part ) {
			if ( empty( $part['placed'] ) ) {
				continue;
			}

			if ( Plan::REMOVE === $part['action'] ) {
				++$counts['removed'];
			} elseif ( Plan::MOVE === $part['action'] ) {
				++$counts['moved'];
			}
		}

		return $counts;
	}

	/**
	 * The result of applying parts.
	 *
	 * @param int|null                  $post_id   Translation post ID, null when a dry run would create it.
	 * @param bool                      $created   Whether the translation is (or would be) created.
	 * @param string[]                  $applied   Parts applied.
	 * @phpstan-param list<string> $applied
	 * @param list<array<string,mixed>> $skipped   Locked parts kept.
	 * @param list<array<string,mixed>> $rejected  Parts rejected.
	 * @param string                    $structure Structure result.
	 * @param array<string,int>         $changes   Moves, removals and changes outside the texts carried out.
	 * @param SyncState|null            $state     State afterwards.
	 * @param array|null                $removed   What WordPress took from the page beside its parts (`LostHtml::note()`).
	 * @phpstan-param Note|null $removed
	 * @param string|null               $status    The status a dry run would give an existing translation, null when it keeps its own.
	 * @return PartsResult
	 */
	private function parts_result( ?int $post_id, bool $created, array $applied, array $skipped, array $rejected, string $structure, array $changes, ?SyncState $state, ?array $removed = null, ?string $status = null ): array {
		return array(
			'post_id'           => $post_id,
			'created'           => $created,
			'applied'           => $applied,
			'skipped'           => $skipped,
			'rejected'          => $rejected,
			'ignored'           => array(),
			'structure'         => $structure,
			'structure_changes' => array(
				'removed' => (int) ( $changes['removed'] ?? 0 ),
				'moved'   => (int) ( $changes['moved'] ?? 0 ),
				'markup'  => (int) ( $changes['markup'] ?? 0 ),
			),
			'state'             => $state,
			'unlinked_id'       => null,
			'html_removed'      => $removed,
			'new_status'        => $status,
		);
	}

	/**
	 * Target hashes sent with parts, by key.
	 *
	 * @param mixed $segments Parts sent.
	 * @return array<string,string>
	 */
	private function target_hashes( mixed $segments ): array {
		if ( is_array( $segments ) && array_key_exists( 'segments', $segments ) ) {
			$segments = $segments['segments'];
		}

		$hashes = array();

		foreach ( is_array( $segments ) ? $segments : array() as $item ) {
			if ( is_array( $item ) && is_string( $item['key'] ?? null ) && is_string( $item['target_hash'] ?? null ) ) {
				$hashes[ $item['key'] ] = $item['target_hash'];
			}
		}

		return $hashes;
	}

	/**
	 * Record where the translation came from (`_sitechorus_origin`). A
	 * translation created from parts gets the origin of the source that
	 * wrote them; after that the origin never changes, with one exception:
	 * a person's copy that no source has written into yet ("copy now,
	 * translate later") takes the origin of the first source other than a
	 * person that delivers text into it.
	 *
	 * @param int      $target_id Translation post ID.
	 * @param string   $source    Translation source that wrote the parts: `manual`, `agent` or a source ID.
	 * @param bool     $created   Whether the parts created the translation.
	 * @param string[] $applied   Parts applied.
	 * @phpstan-param list<string> $applied
	 * @param string   $last      Source that wrote the translation's state before, empty for none.
	 */
	private function set_origin( int $target_id, string $source, bool $created, array $applied, string $last = '' ): void {
		if ( $created ) {
			update_post_meta( $target_id, GroupMeta::ORIGIN, GroupMeta::origin_of( $source ) );
			return;
		}

		if ( array() === $applied || ManualSource::ID === $source || ! in_array( $last, array( '', ManualSource::ID ), true ) ) {
			return;
		}

		$current = GroupMeta::read( ObjectRef::post( $target_id ) )['origin'];

		if ( null === $current || GroupMeta::ORIGIN_HUMAN === $current ) {
			update_post_meta( $target_id, GroupMeta::ORIGIN, GroupMeta::origin_of( $source ) );
		}
	}

	/**
	 * A record that is not stored yet, for reading a translation that has none.
	 *
	 * @param int $target_id Translation post ID.
	 * @return Record
	 * @throws ServiceError When the post is not a translation.
	 */
	private function unsaved_record( int $target_id ): Record {
		$meta = GroupMeta::read( ObjectRef::post( $target_id ) );

		if ( null === $meta['group'] || null === $meta['source_id'] || GroupMeta::ROLE_ORIGINAL === $meta['role'] ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_a_translation',
				/* translators: %d: Post ID. */
				sprintf( __( 'Post %d is not a translation of another post, so there is nothing to compare it with.', 'sitechorus' ), $target_id ),
				array( 'post' => $target_id )
			);
			throw $refusal;
		}

		return new Record( 0, $target_id, $meta['source_id'], '', '', '', false, 0, 0, array(), '', '', '' );
	}

	/**
	 * The refusal when there is no pending update.
	 *
	 * @param int $target_id Translation post ID.
	 * @return ServiceError
	 */
	private function no_pending( int $target_id ): ServiceError {
		return ServiceError::not_found(
			'sitechorus_no_pending_update',
			__( 'This translation has no update waiting to be applied.', 'sitechorus' ),
			array( 'post' => $target_id )
		);
	}
}
