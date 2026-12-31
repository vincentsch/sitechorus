<?php
/**
 * Where the translations of a source stand.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The sync state of a source's translation in one edition, or in every
 * edition: status, outstanding work, the change set, the decisions, the
 * baseline, a pending update, the words to translate and a text diff of
 * the source since the translation was made.
 *
 * @phpstan-type Report array<string,mixed>
 */
final class SyncReport {

	/**
	 * Sync services.
	 *
	 * @var Sync
	 */
	private Sync $sync;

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
	 * Create the reader.
	 *
	 * @param Sync|null            $sync     Sync services.
	 * @param Policy|null          $policy   Permission policy.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?Sync $sync = null, ?Policy $policy = null, ?EditionRegistry $registry = null ) {
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
		$this->sync     = $sync ?? new Sync( null, null, null, $this->policy, null, $this->registry );
	}

	/**
	 * The report for one edition.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Target edition ID.
	 * @return Report
	 */
	public function for_edition( Actor $actor, int $source_id, string $edition ): array {
		$member = $this->sync->member_for( $source_id, $edition );

		return null === $member ? $this->missing( $actor, $source_id, $edition ) : $this->for_translation( $actor, $member->ref->id, $edition );
	}

	/**
	 * The reports for every edition but the source's own. Hidden editions
	 * are left out for callers who may not see them; an edition whose post
	 * is the original is left out; a translation made from another post is
	 * reported against that post (`source_id`).
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $source_id Source post ID.
	 * @return array{source_id:int,editions:list<Report>}
	 */
	public function for_all( Actor $actor, int $source_id ): array {
		$this->policy->require_read_sync( $actor, $source_id );

		$hidden  = $this->policy->can_see_hidden_editions( $actor );
		$reports = array();

		foreach ( $this->registry->all() as $edition ) {
			if ( ! $edition->is_live() && ! $hidden ) {
				continue;
			}

			try {
				$reports[] = $this->for_edition( $actor, $source_id, $edition->id );
			} catch ( ServiceError $error ) {
				if ( 'sitechorus_tracks_other_source' === $error->error_code && is_int( $error->details['post'] ?? null ) ) {
					$reports[] = $this->for_translation( $actor, $error->details['post'], $edition->id );
				} elseif ( ! in_array( $error->error_code, array( 'sitechorus_edition_taken', 'sitechorus_not_a_translation' ), true ) ) {
					throw $error;
				}
			}
		}

		return array(
			'source_id' => $source_id,
			'editions'  => $reports,
		);
	}

	/**
	 * The report of an existing translation.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $target_id Translation post ID.
	 * @param string $edition   Its edition.
	 * @return Report
	 */
	private function for_translation( Actor $actor, int $target_id, string $edition ): array {
		$state   = $this->sync->state( $actor, $target_id );
		$pending = $this->sync->pending( $actor, $target_id );
		$source  = $this->sync->tracking()->record( $target_id )?->source_id;

		if ( null === $pending ) {
			$pending_update = null;
		} else {
			$texts          = self::pending_texts( $pending, $state );
			$pending_update = $pending->describe() + array(
				'parts' => count( $texts ),
				'texts' => $texts,
			);
		}

		return array(
			'edition'            => $edition,
			'source_id'          => $source ?? (int) $state->source->post_id,
			'translation_id'     => $target_id,
			'status'             => $state->status,
			'needs_update'       => $state->needs_update,
			'change_set'         => self::with_failed( $state->change_set(), ( new JobItemsTable() )->failed_parts( ObjectRef::POST, $source ?? (int) $state->source->post_id, $edition ) ),
			'conflicts'          => $state->conflict_list(),
			'baseline'           => $state->baseline?->describe(),
			'pending_update'     => $pending_update,
			'words_to_translate' => $state->words,
			'diff'               => SourceDiff::of( $state, ObjectRef::post( $source ?? (int) $state->source->post_id )->label() ),
		);
	}

	/**
	 * The texts a waiting update prepared, one per part it changes, in the
	 * order of the plan: the part's key, the prepared translation (`text`)
	 * and the translation's text of that part now (`current`, null for a
	 * part the translation does not have yet).
	 *
	 * @param Baseline  $pending The waiting update.
	 * @param SyncState $state   Where the translation stands.
	 * @return list<array{key:string,text:string,current:string|null}>
	 */
	public static function pending_texts( Baseline $pending, SyncState $state ): array {
		$plan     = is_array( $pending->payload['plan'] ?? null ) ? $pending->payload['plan'] : array();
		$keys     = is_array( $plan['translate'] ?? null ) ? array_map( 'strval', $plan['translate'] ) : array();
		$prepared = is_array( $pending->payload['texts'] ?? null ) ? $pending->payload['texts'] : array();
		$texts    = array();

		foreach ( $keys as $key ) {
			$part    = $state->part( $key );
			$current = null === $part || null === $part->target || null === $state->target ? null : $state->target->segment( $part->target );

			$texts[] = array(
				'key'     => $key,
				'text'    => is_scalar( $prepared[ $key ] ?? null ) ? (string) $prepared[ $key ] : '',
				'current' => $current?->text,
			);
		}

		return $texts;
	}

	/**
	 * Mark the parts the latest run could not translate: `failed: true` on
	 * their entry in the change set, so a part that failed is not read as
	 * a change of the original. No part state is stored for it.
	 *
	 * @param array<string,list<array<string,mixed>>> $set    Change set.
	 * @param string[]                                $failed Keys of failed parts.
	 * @phpstan-param list<string> $failed
	 * @return array<string,list<array<string,mixed>>>
	 */
	private static function with_failed( array $set, array $failed ): array {
		if ( array() === $failed ) {
			return $set;
		}

		$failed = array_flip( $failed );

		foreach ( array( 'changed', 'added' ) as $group ) {
			foreach ( $set[ $group ] ?? array() as $index => $item ) {
				if ( isset( $failed[ (string) $item['key'] ] ) ) {
					$set[ $group ][ $index ]['failed'] = true;
				}
			}
		}

		return $set;
	}

	/**
	 * The report when the edition has no translation yet: everything is to
	 * be translated.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Edition ID.
	 * @return Report
	 */
	private function missing( Actor $actor, int $source_id, string $edition ): array {
		$this->policy->require_read_sync( $actor, $source_id );

		$post = get_post( $source_id );

		return array(
			'edition'            => $edition,
			'source_id'          => $source_id,
			'translation_id'     => null,
			'status'             => SyncState::STATUS_MISSING,
			'needs_update'       => false,
			'change_set'         => array(
				'changed' => array(),
				'added'   => array(),
				'moved'   => array(),
				'removed' => array(),
				'markup'  => array(),
			),
			'conflicts'          => array(),
			'baseline'           => null,
			'pending_update'     => null,
			'words_to_translate' => $post instanceof WP_Post ? WordCounts::of( $post ) : 0,
			'diff'               => null,
		);
	}
}
