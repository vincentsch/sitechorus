<?php
/**
 * The parts of a post, page by page.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\TrashedVersions;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The `sitechorus.segments.v1` batch of a source for a target edition, with
 * what the translation in that edition holds for each part: its current
 * text and `target_hash`, whether it is locked, its status and, for
 * changed parts and decisions, the `change`. The batch also lists the
 * structural work that needs no text (`structure`).
 *
 * Long posts come in pages. A page position carries the batch ID and the
 * source fingerprint, so every page belongs to the same version of the
 * source; when the source changed between pages, the next page is refused
 * with `sitechorus_source_changed`. A position counts the parts of the full
 * batch passed so far, without the slug, and says whether the slug was
 * passed: the slug is listed only while the translation is missing, so
 * applying the first page (which creates the translation) shifts no later
 * page, and neither do filters whose matches change once parts arrive.
 *
 * @phpstan-type Position array{batch:string,fingerprint:string,index:int,slug:bool}
 */
final class SegmentPages {

	public const ONLY_CHANGED   = 'changed';
	public const ONLY_MISSING   = 'missing';
	public const ONLY_CONFLICTS = 'conflicts';

	public const FILTERS = array( self::ONLY_CHANGED, self::ONLY_MISSING, self::ONLY_CONFLICTS );

	public const STATUS_UP_TO_DATE = 'up_to_date';
	public const STATUS_CHANGED    = 'changed';
	public const STATUS_ADDED      = 'added';
	public const STATUS_CONFLICT   = 'conflict';
	public const STATUS_MISSING    = 'missing';
	public const STATUS_UNKNOWN    = 'unknown';

	public const STATUSES = array( self::STATUS_UP_TO_DATE, self::STATUS_CHANGED, self::STATUS_ADDED, self::STATUS_CONFLICT, self::STATUS_MISSING, self::STATUS_UNKNOWN );

	/**
	 * Most parts on one page, and in one request that sends parts back.
	 */
	public const LIMIT_MAX = 200;

	/**
	 * Sync services.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * Batch builder.
	 *
	 * @var SegmentBatch
	 */
	private SegmentBatch $batch;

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
	 * @param SegmentBatch|null    $batch    Batch builder.
	 * @param Policy|null          $policy   Permission policy.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?Sync $sync = null, ?SegmentBatch $batch = null, ?Policy $policy = null, ?EditionRegistry $registry = null ) {
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
		$this->sync     = $sync ?? new Sync( null, null, null, $this->policy, null, $this->registry );
		$this->batch    = $batch ?? new SegmentBatch( $this->registry );
	}

	/**
	 * One page of the batch.
	 *
	 * @param Actor         $actor     Actor.
	 * @param int           $source_id Source post ID.
	 * @param string        $edition   Target edition ID.
	 * @param string|null   $only      `changed`, `missing`, `conflicts` or null for every part.
	 * @param int           $limit     Parts per page, 1 to 200.
	 * @param Position|null $after     Where the previous page ended.
	 * @return array{batch:array<string,mixed>,next:?Position}
	 * @throws ServiceError When the source changed since the first page, or the post cannot be read.
	 */
	public function page( Actor $actor, int $source_id, string $edition, ?string $only, int $limit, ?array $after = null ): array {
		$member = $this->sync->member_for_creation( $source_id, $edition );
		$post   = get_post( $source_id );
		$target = $this->registry->get( $edition );

		if ( TrashedVersions::in_trash( $member ) ) {
			// A version in the trash does not count: the batch is for a new translation, which takes its place.
			$member = null;
		}

		if ( ! $post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The original no longer exists.', 'sitechorus' ), array( 'post' => $source_id ) );
			throw $refusal;
		}

		if ( null === $member ) {
			$this->policy->require_read_sync( $actor, $source_id );
			$state     = null;
			$segmented = ( new PostSegmenter() )->segment( $post, true );
		} else {
			$state     = $this->sync->state( $actor, $member->ref->id );
			$segmented = $state->source;
		}

		$fingerprint = Fingerprint::source( $segmented );

		if ( null !== $after && ! hash_equals( $after['fingerprint'], $fingerprint ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_changed',
				__( 'The original changed since the first page of its parts was fetched, so this page would not match the others. Fetch the parts again from the first page.', 'sitechorus' ),
				array(
					'source_fingerprint' => $fingerprint,
					'next_step'          => array( 'text' => __( 'Fetch the parts again from the first page.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		$document = $this->batch->for_segmented( $post, $segmented, $target, $after['batch'] ?? Ulid::generate()->to_string() );
		$entries  = array();

		foreach ( $document['segments'] as $item ) {
			$entries[] = $this->describe( $item, $state, null !== $member );
		}

		if ( null !== $state ) {
			foreach ( $state->conflicts() as $part ) {
				if ( PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision ) {
					$entries[] = $this->removed_decision( $part, $state );
				}
			}
		}

		$limit  = max( 1, min( self::LIMIT_MAX, $limit ) );
		$skip   = null === $after ? 0 : $after['index'];
		$passed = 0;
		$slug   = null !== $after && $after['slug'];
		$page   = array();
		$next   = null;

		foreach ( $entries as $entry ) {
			$is_slug = Segment::KIND_SLUG === $entry['kind'];

			if ( $is_slug ? ( null !== $after && $after['slug'] ) : $passed < $skip ) {
				$passed += $is_slug ? 0 : 1;
				continue;
			}

			if ( self::wanted( $entry, $only ) ) {
				if ( count( $page ) === $limit ) {
					$next = array(
						'batch'       => (string) $document['batch_id'],
						'fingerprint' => $fingerprint,
						'index'       => $passed,
						'slug'        => $slug,
					);
					break;
				}

				$page[] = $entry;
			}

			if ( $is_slug ) {
				$slug = true;
			} else {
				++$passed;
			}
		}//end foreach

		$set = null === $state ? null : $state->change_set();

		$document['source_fingerprint'] = $fingerprint;
		$document['segments']           = $page;
		$document['structure']          = array(
			'removed' => null === $set ? array() : array_values( array_column( $set['removed'], 'key' ) ),
			'moved'   => null === $set ? array() : array_values( array_column( $set['moved'], 'key' ) ),
			'markup'  => null === $set ? array() : $set['markup'],
		);
		$document['translation']        = null === $state || null === $member ? null : array(
			'id'           => $member->ref->id,
			'status'       => $state->status,
			'needs_update' => $state->needs_update,
			'conflicts'    => $state->open_decisions(),
		);

		return array(
			'batch' => $document,
			'next'  => $next,
		);
	}

	/**
	 * Whether a part belongs on a page with the filter.
	 *
	 * @param array<string,mixed> $entry Part.
	 * @param string|null         $only  Filter.
	 * @return bool
	 */
	private static function wanted( array $entry, ?string $only ): bool {
		$status = $entry['status'];

		return match ( $only ) {
			self::ONLY_CHANGED => self::STATUS_UP_TO_DATE !== $status,
			self::ONLY_MISSING => self::STATUS_ADDED === $status || self::STATUS_MISSING === $status || ( self::STATUS_UNKNOWN === $status && null === $entry['existing_translation'] ),
			self::ONLY_CONFLICTS => self::STATUS_CONFLICT === $status,
			default => true,
		};
	}

	/**
	 * A batch part with what the translation holds for it.
	 *
	 * @param array<string,mixed> $item   Part as the batch builds it.
	 * @param SyncState|null      $state  State of the translation, null when it is missing.
	 * @param bool                $exists Whether the translation exists.
	 * @return array<string,mixed>
	 */
	private function describe( array $item, ?SyncState $state, bool $exists ): array {
		$item['reason'] = null;
		$item['change'] = null;

		if ( null === $state || ! $exists ) {
			$item['status'] = self::STATUS_MISSING;

			return $item;
		}

		$part    = $state->part( (string) $item['key'] );
		$current = null === $part?->target || null === $state->target ? null : $state->target->segment( $part->target );

		$item['existing_translation'] = $current?->text;
		$item['target_hash']          = null === $current ? null : SegmentHash::of( $current->text );

		if ( null === $part || null === $state->baseline ) {
			$item['status'] = self::STATUS_UNKNOWN;

			return $item;
		}

		$item['locked'] = null !== $part->lock;

		if ( null !== $part->decision ) {
			$item['status'] = self::STATUS_CONFLICT;
			$item['reason'] = $part->decision;
			$item['change'] = array(
				'before' => $part->before,
				'after'  => $part->after,
			);
		} elseif ( PartState::CHANGED === $part->state ) {
			$item['status'] = self::STATUS_CHANGED;
			$item['change'] = array(
				'before' => $part->before,
				'after'  => $part->after,
			);
		} elseif ( PartState::ADDED === $part->state ) {
			$item['status'] = self::STATUS_ADDED;
		} else {
			$item['status'] = self::STATUS_UP_TO_DATE;
		}

		return $item;
	}

	/**
	 * A decision about a part removed from the source: it has no current
	 * hash or text; `change.before` is the text it had, and
	 * `existing_translation` the text a person edited.
	 *
	 * @param PartState $part  Decided part.
	 * @param SyncState $state State.
	 * @return array<string,mixed>
	 */
	private function removed_decision( PartState $part, SyncState $state ): array {
		$current = null === $part->target || null === $state->target ? null : $state->target->segment( $part->target );

		return array(
			'key'                  => $part->decision_key(),
			'hash'                 => null,
			'text'                 => null,
			'kind'                 => $part->kind,
			'context'              => array(
				'field'      => $part->field,
				'max_length' => null,
				'before'     => null,
				'after'      => null,
			),
			'existing_translation' => $current?->text,
			'target_hash'          => null === $current ? null : SegmentHash::of( $current->text ),
			'locked'               => true,
			'status'               => self::STATUS_CONFLICT,
			'reason'               => $part->decision,
			'change'               => array(
				'before' => $part->before,
				'after'  => null,
			),
		);
	}
}
