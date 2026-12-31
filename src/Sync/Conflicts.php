<?php
/**
 * Settles decisions about parts edited by hand.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * A decision is a part a person edited or deleted whose source part changed
 * or was removed since. Settling one writes a baseline that advances only
 * that part, so the other decisions stay open, and records an activity
 * entry (without texts).
 *
 * - `keep`: the translation stays as it is and the source's current version
 *   is accepted. For a part removed from the original, the translation's
 *   unit stays as its own content and is no longer tracked.
 * - `text`: the given text is saved as the person's own text for the
 *   current version. Not available for a part removed from the original.
 * - `take`: authorizes replacing exactly this part. For a part removed from
 *   the original it removes the unit. Otherwise a new translation is needed:
 *   `plan_take()` plans the one part, and a run applies it with a source.
 *   The hand-edited text and its lock stay until the new text is applied.
 *
 * `text` and `take` write into the translation, so they are refused with
 * `sitechorus_original_not_public` while the translation is more public
 * than its original, also as a dry run; `keep` writes nothing.
 */
final class Conflicts {

	public const KEEP = 'keep';
	public const TEXT = 'text';
	public const TAKE = 'take';

	public const RESOLUTIONS = array( self::KEEP, self::TEXT, self::TAKE );

	/**
	 * Sync services.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * Planner.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param Sync|null    $sync    Sync services.
	 * @param Planner|null $planner Planner.
	 * @param Policy|null  $policy  Permission policy.
	 */
	public function __construct( ?Sync $sync = null, ?Planner $planner = null, ?Policy $policy = null ) {
		$this->policy  = $policy ?? new Policy();
		$this->sync    = $sync ?? new Sync( null, null, null, $this->policy );
		$this->planner = $planner ?? new Planner();
	}

	/**
	 * Check that a decision can be settled this way, without changing
	 * anything: the decision exists, the resolution applies to it, and a
	 * text keeps the original's placeholders. Dry runs stop here.
	 *
	 * @param Actor       $actor      Actor.
	 * @param int         $target_id  Translation post ID.
	 * @param string      $key        Decision key.
	 * @param string      $resolution `keep`, `text` or `take`.
	 * @param string|null $text       The text for `text`.
	 * @return PartState The decided part.
	 * @throws ServiceError When the decision does not exist or the resolution does not apply.
	 */
	public function check( Actor $actor, int $target_id, string $key, string $resolution, ?string $text = null ): PartState {
		$this->policy->require_update_translation( $actor, $target_id );

		if ( ! in_array( $resolution, self::RESOLUTIONS, true ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_resolution', __( 'Settle a decision with "keep", "text" or "take".', 'sitechorus' ), array( 'resolution' => $resolution ) );
			throw $refusal;
		}

		$tracking = $this->sync->tracking();
		$record   = $tracking->record( $target_id );
		$state    = null === $record ? null : $tracking->state( $record );
		$part     = $state?->conflict( $key );

		if ( null === $state || null === $part ) {
			$refusal = ServiceError::not_found(
				'sitechorus_conflict_not_found',
				/* translators: %s: Segment key. */
				sprintf( __( 'Part "%s" does not need a decision. Fetch the decisions again.', 'sitechorus' ), $key ),
				array(
					'post' => $target_id,
					'key'  => $key,
				)
			);
			throw $refusal;
		}

		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision;

		if ( self::TEXT === $resolution ) {
			if ( $removed ) {
				$refusal = ServiceError::refused(
					'sitechorus_resolution_unavailable',
					__( 'This part was removed from the original, so there is no new version to write a text for. Keep it or remove it.', 'sitechorus' ),
					array( 'key' => $part->decision_key() )
				);
				throw $refusal;
			}

			$segment = $state->source->segment( $part->key );

			if ( null === $text || null === $segment ) {
				$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Send the text to save for this part.', 'sitechorus' ), array( 'params' => array( 'text' => __( 'Missing.', 'sitechorus' ) ) ) );
				throw $refusal;
			}

			Placeholders::check( $segment, $text );
		}

		if ( self::TAKE === $resolution && ! $removed ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_unavailable',
				__( 'A new translation of this part comes from a translation source, so it is taken as a run, not settled directly. Name the source to start the run, or keep your text or write a new one.', 'sitechorus' ),
				array(
					'key'       => $key,
					'next_step' => array( 'text' => __( 'Take it with a translation source, or keep your text or write a new one.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		$translation = get_post( $target_id );
		$original    = get_post( $record->source_id );

		if ( self::KEEP !== $resolution && $translation instanceof WP_Post && $original instanceof WP_Post ) {
			// A decision that writes refuses as its write would, so its dry run says so too; keeping writes nothing.
			InheritedStatus::require_not_more_public( $translation, $original );
		}

		return $part;
	}

	/**
	 * Settle one decision.
	 *
	 * @param Actor       $actor      Actor.
	 * @param int         $target_id  Translation post ID.
	 * @param string      $key        Decision key.
	 * @param string      $resolution `keep`, `text` or `take`.
	 * @param string|null $text       The text for `text`.
	 * @return SyncState The translation's state afterwards.
	 * @throws ServiceError When the decision does not exist or the resolution does not apply.
	 */
	public function resolve( Actor $actor, int $target_id, string $key, string $resolution, ?string $text = null ): SyncState {
		$part     = $this->check( $actor, $target_id, $key, $resolution, $text );
		$tracking = $this->sync->tracking();
		$record   = $tracking->record( $target_id );
		$state    = null === $record ? null : $tracking->state( $record );

		if ( null === $record || null === $state ) {
			$refusal = ServiceError::not_found( 'sitechorus_conflict_not_found', __( 'This part no longer needs a decision. Fetch the decisions again.', 'sitechorus' ), array( 'key' => $key ) );
			throw $refusal;
		}

		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision;

		if ( self::KEEP === $resolution ) {
			$after = $this->keep( $actor, $record, $part );
		} elseif ( self::TEXT === $resolution ) {
			$after = $this->write_text( $actor, $record, $state, $part, $removed, $text );
		} else {
			$after = $this->apply_plan( $actor, $this->plan( $state, $record, $key ), array(), false );
		}

		$this->sync->record_activity(
			$actor,
			$record,
			'decision_settled',
			self::sentence( $resolution, Labels::object( ObjectRef::post( $target_id ) ) ),
			array(
				'key'        => $key,
				'reason'     => $part->decision,
				'resolution' => $resolution,
				'baseline'   => $after->baseline?->id,
			)
		);

		return $after;
	}

	/**
	 * Plan replacing exactly one decided part. A run then applies it with a
	 * new translation; until that succeeds, the hand-edited text and its lock
	 * stay, and a failed, cancelled or stale plan changes nothing.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $target_id Translation post ID.
	 * @param string $key       Decision key.
	 * @return Plan
	 * @throws ServiceError When the decision does not exist.
	 */
	public function plan_take( Actor $actor, int $target_id, string $key ): Plan {
		$this->policy->require_update_translation( $actor, $target_id );

		$tracking = $this->sync->tracking();
		$record   = $tracking->record( $target_id );
		$state    = null === $record ? null : $tracking->state( $record );

		if ( null === $record || null === $state || null === $state->conflict( $key ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_conflict_not_found',
				/* translators: %s: Segment key. */
				sprintf( __( 'Part "%s" does not need a decision. Fetch the decisions again.', 'sitechorus' ), $key ),
				array(
					'post' => $target_id,
					'key'  => $key,
				)
			);
			throw $refusal;
		}

		return $this->plan( $state, $record, $key );
	}

	/**
	 * Keep the translation as it is for one part.
	 *
	 * @param Actor     $actor  Actor.
	 * @param Record    $record Record.
	 * @param PartState $part   Decided part.
	 * @return SyncState
	 */
	private function keep( Actor $actor, Record $record, PartState $part ): SyncState {
		return $this->sync->locked(
			$record->target_id,
			function () use ( $actor, $record, $part ): SyncState {
				$tracking = $this->sync->tracking();
				$state    = $tracking->state( $record );
				$current  = $state->conflict( $part->decision_key() );

				if ( null === $current ) {
					return $state;
				}

				if ( PartState::DECISION_REMOVED_IN_ORIGINAL === $current->decision ) {
					$drop   = null === $current->entry ? array() : array( $current->entry->id );
					$drafts = $tracking->writer()->for_update( $state, array(), array_fill_keys( $drop, true ), false );

					return $tracking->commit( $record, $state, $drafts, $actor, 'manual', array( 'drop' => $drop ), false )['state'];
				}

				$drafts = $tracking->writer()->for_update( $state, array(), array(), false, array( $current->key ) );

				return $tracking->commit( $record, $state, $drafts, $actor, 'manual', array(), false )['state'];
			}
		);
	}

	/**
	 * Save a person's own text for one part.
	 *
	 * @param Actor       $actor   Actor.
	 * @param Record      $record  Record.
	 * @param SyncState   $state   State.
	 * @param PartState   $part    Decided part.
	 * @param bool        $removed Whether the source part was removed.
	 * @param string|null $text    Text.
	 * @return SyncState
	 * @throws ServiceError When no text was given, the part was removed from the original, or the text does not fit.
	 */
	private function write_text( Actor $actor, Record $record, SyncState $state, PartState $part, bool $removed, ?string $text ): SyncState {
		if ( $removed ) {
			$refusal = ServiceError::refused(
				'sitechorus_resolution_unavailable',
				__( 'This part was removed from the original, so there is no new version to write a text for. Keep it or remove it.', 'sitechorus' ),
				array( 'key' => $part->decision_key() )
			);
			throw $refusal;
		}

		$segment = $state->source->segment( $part->key );

		if ( null === $text || null === $segment ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Send the text to save for this part.', 'sitechorus' ), array( 'params' => array( 'text' => __( 'Missing.', 'sitechorus' ) ) ) );
			throw $refusal;
		}

		Placeholders::check( $segment, $text );

		$after = $this->apply_plan( $actor, $this->plan( $state, $record, $part->key ), array( $part->key => $text ), true );

		if ( null === $after->part( $part->key ) || null !== $after->conflict( $part->key ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_resolution_unavailable',
				__( 'SiteChorus could not put this text into the translation. Edit the translation in the editor instead.', 'sitechorus' ),
				array( 'key' => $part->key )
			);
			throw $refusal;
		}

		return $after;
	}

	/**
	 * The plan for one authorized part, without other structure.
	 *
	 * @param SyncState $state  State.
	 * @param Record    $record Record.
	 * @param string    $key    Decision key.
	 * @return Plan
	 */
	private function plan( SyncState $state, Record $record, string $key ): Plan {
		return $this->planner->plan(
			$state,
			$record,
			$this->sync->modified( $record->source_id ),
			array(
				'only'       => array(),
				'structure'  => false,
				'authorized' => $key,
			)
		);
	}

	/**
	 * Apply a one-part plan.
	 *
	 * @param Actor                $actor Actor.
	 * @param Plan                 $plan  Plan.
	 * @param array<string,string> $texts Texts.
	 * @param bool                 $hand  Whether the text is the person's own.
	 * @return SyncState
	 */
	private function apply_plan( Actor $actor, Plan $plan, array $texts, bool $hand ): SyncState {
		$result = $this->sync->apply( $actor, $plan, $texts, array( 'edited_by_hand' => $hand ) );

		return $result['state'] ?? $this->sync->state( $actor, $plan->target_id );
	}

	/**
	 * The activity sentence of a settled decision.
	 *
	 * @param string $resolution Resolution.
	 * @param string $post       The translation, such as "post 41".
	 * @return string
	 */
	private static function sentence( string $resolution, string $post ): string {
		return match ( $resolution ) {
			/* translators: %s: Post, such as "the page "Kontakt"". */
			self::KEEP => sprintf( __( 'Kept the text of one part of %s after its original changed.', 'sitechorus' ), $post ),
			/* translators: %s: Post, such as "the page "Kontakt"". */
			self::TEXT => sprintf( __( 'Saved a new text for one part of %s after its original changed.', 'sitechorus' ), $post ),
			/* translators: %s: Post, such as "the page "Kontakt"". */
			default => sprintf( __( 'Removed one part of %s that its original no longer has.', 'sitechorus' ), $post ),
		};
	}
}
