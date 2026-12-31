<?php
/**
 * One-post runs: translate one post or term, update one post now, take a
 * new translation of one part.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;

/**
 * The runs a single post (or term) starts, under the same estimate,
 * confirmation and cap rules as any run. A refusal of the one item refuses
 * the request; an item with nothing to do starts no run.
 */
final class PostRuns {

	/**
	 * Sync services.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * Runs.
	 *
	 * @var JobService
	 */
	private JobService $jobs;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param Sync|null       $sync   Sync services.
	 * @param JobService|null $jobs   Runs.
	 * @param Policy|null     $policy Permission policy.
	 */
	public function __construct( ?Sync $sync = null, ?JobService $jobs = null, ?Policy $policy = null ) {
		$this->sync   = $sync ?? new Sync();
		$this->jobs   = $jobs ?? new JobService();
		$this->policy = $policy ?? new Policy();
	}

	/**
	 * Translate one post into an edition with a source
	 * (`POST …/translations` with `method: "translate"`).
	 *
	 * @param Actor       $actor    Who starts it.
	 * @param int         $post_id  The post to translate.
	 * @param string      $edition  Target edition.
	 * @param string      $source   Source ID.
	 * @param string|null $status   `draft` or `publish`.
	 * @param string|null $estimate Estimate ID.
	 * @param bool        $dry_run  Only estimate.
	 * @return array<string,mixed>
	 * @throws ServiceError When the edition already has a translation; one in the trash does not count.
	 */
	public function translate( Actor $actor, int $post_id, string $edition, string $source, ?string $status, ?string $estimate, bool $dry_run ): array {
		$member = $this->sync->member_for_creation( $post_id, $edition );

		if ( null !== $member && ! TrashedVersions::in_trash( $member ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_taken',
				/* translators: %s: Language ID. */
				sprintf( __( 'This post already has a translation in "%s". Update it instead.', 'sitechorus' ), $edition ),
				array(
					'edition'   => $edition,
					'next_step' => array( 'text' => __( 'Update the existing translation with POST …/sync instead.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		return $this->jobs->start( $actor, new RunRequest( Selection::ids( array( $post_id ) ), array( $edition ), $source, RunRequest::status( $status ), RunRequest::confirmation( $estimate ) ), $dry_run, true );
	}

	/**
	 * Translate one term into an edition with a source
	 * (`POST /content/term/{id}/translations` with `method: "translate"`).
	 * A term that already has a translation there is refused with
	 * `sitechorus_term_not_updated`: runs create terms, never update them.
	 *
	 * @param Actor       $actor    Who starts it.
	 * @param int         $term_id  The term to translate.
	 * @param string      $edition  Target edition.
	 * @param string      $source   Source ID.
	 * @param string|null $estimate Estimate ID.
	 * @param bool        $dry_run  Only estimate.
	 * @return array<string,mixed>
	 */
	public function translate_term( Actor $actor, int $term_id, string $edition, string $source, ?string $estimate, bool $dry_run ): array {
		return $this->jobs->start( $actor, new RunRequest( Selection::objects( array( ObjectRef::term( $term_id ) ) ), array( $edition ), $source, null, RunRequest::confirmation( $estimate ) ), $dry_run, true );
	}

	/**
	 * Update one translation now (`POST …/sync` without `pending`). The
	 * source defaults to the one that last updated the translation; when
	 * that was a person or an agent, an update that needs no new text runs
	 * without one. A translation in the trash is refused with
	 * `sitechorus_translation_missing`: it does not count when the post is
	 * translated, and a run would make a new one in its place. An adapted
	 * version needs no source: the run leaves it to a person and says so,
	 * also when it is in the trash, where it keeps its language.
	 *
	 * @param Actor       $actor    Who starts it.
	 * @param int         $post_id  The post the translation tracks.
	 * @param string      $edition  Edition of the translation.
	 * @param string|null $source   Source ID, null for the default.
	 * @param string|null $estimate Estimate ID.
	 * @param bool        $dry_run  Only estimate.
	 * @return array<string,mixed>
	 * @throws ServiceError `sitechorus_translation_missing` when there is no translation, or it is in the trash.
	 */
	public function update( Actor $actor, int $post_id, string $edition, ?string $source, ?string $estimate, bool $dry_run ): array {
		$target  = $this->translation( $post_id, $edition );
		$adapted = GroupMeta::is_adaptation( ObjectRef::post( $target ) );

		if ( ! $adapted && 'trash' === get_post_status( $target ) ) {
			// A run would make a new translation in its place, which is no update. An adapted version in the trash keeps its language, and the run leaves it to the person.
			$refusal = ServiceError::refused(
				'sitechorus_translation_missing',
				TrashedVersions::update_note( $edition, (string) get_post_type( $post_id ) ),
				array(
					'source'  => $post_id,
					'edition' => $edition,
					'post'    => $target,
				)
			);
			throw $refusal;
		}

		$this->policy->require_update_translation( $actor, $target );

		$source ??= $adapted ? ManualSource::ID : $this->update_source( $actor, $target );

		return $this->jobs->start( $actor, new RunRequest( Selection::ids( array( $post_id ) ), array( $edition ), $source, null, RunRequest::confirmation( $estimate ) ), $dry_run, true );
	}

	/**
	 * Settle a decision with a fresh translation of exactly that part
	 * (`POST …/conflicts` with `resolution: "take"`). The hand-edited text and
	 * its lock stay until the new text is applied; a failed, cancelled or
	 * stale `take` changes nothing. A part the original no longer has is
	 * removed without a source.
	 *
	 * @param Actor       $actor    Who starts it.
	 * @param int         $post_id  The post the translation tracks.
	 * @param string      $edition  Edition of the translation.
	 * @param string      $key      Decision key.
	 * @param string|null $source   Source ID, null for the default.
	 * @param string|null $estimate Estimate ID.
	 * @param bool        $dry_run  Only estimate.
	 * @param array       $options  The source's run options (`source_options`, such as UnSpar's quality), checked by the source as for `POST /jobs`.
	 * @phpstan-param array<string,string> $options
	 * @return array<string,mixed>
	 * @throws ServiceError When there is no such decision.
	 */
	public function take( Actor $actor, int $post_id, string $edition, string $key, ?string $source, ?string $estimate, bool $dry_run, array $options = array() ): array {
		$target = $this->translation( $post_id, $edition );
		$this->policy->require_update_translation( $actor, $target );

		$tracking = $this->sync->tracking();
		$record   = $tracking->record( $target );
		$part     = null === $record ? null : $tracking->state( $record )->conflict( $key );

		if ( null === $part ) {
			$refusal = ServiceError::not_found(
				'sitechorus_conflict_not_found',
				/* translators: %s: Segment key. */
				sprintf( __( 'Part "%s" does not need a decision. Fetch the decisions again.', 'sitechorus' ), $key ),
				array(
					'post' => $target,
					'key'  => $key,
				)
			);
			throw $refusal;
		}

		if ( PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision ) {
			return ( new TranslationActions( $this->sync ) )->resolve_conflict( $actor, $post_id, $edition, $key, 'take', null, $dry_run );
		}

		return $this->jobs->start( $actor, new RunRequest( Selection::ids( array( $post_id ) ), array( $edition ), $source ?? $this->default_source( $target ), null, RunRequest::confirmation( $estimate ), Job::OPERATION_TAKE, $part->decision_key(), $options ), $dry_run, true );
	}

	/**
	 * The source of an update that names none: the last one, or By hand,
	 * which sends nothing, when nothing has to be translated.
	 *
	 * @param Actor $actor  Who starts it.
	 * @param int   $target Translation post ID.
	 * @return string
	 * @throws ServiceError `sitechorus_source_required`.
	 */
	private function update_source( Actor $actor, int $target ): string {
		try {
			return $this->default_source( $target );
		} catch ( ServiceError $required ) {
			$record = $this->sync->tracking()->record( $target );

			if ( null !== $record && $record->has_baseline() && array() === $this->sync->plan_update( $actor, $target, true )->translate ) {
				return ManualSource::ID;
			}

			throw $required;
		}
	}

	/**
	 * The source that last updated a translation, which updates use unless
	 * another is named. A person or an agent is no source a run can use.
	 *
	 * @param int $target Translation post ID.
	 * @return string
	 * @throws ServiceError `sitechorus_source_required`.
	 */
	private function default_source( int $target ): string {
		$last = $this->sync->tracking()->record( $target )->updated_by ?? '';

		if ( '' === $last || ManualSource::ID === $last || AgentSource::ID === $last ) {
			$refusal = ServiceError::invalid(
				'sitechorus_source_required',
				__( 'A person or an agent made this translation last, so name the translation source to use with "source".', 'sitechorus' ),
				array(
					'post'           => $target,
					'last_update_by' => '' === $last ? null : $last,
				)
			);
			throw $refusal;
		}

		return $last;
	}

	/**
	 * The translation of a post in an edition; it must exist.
	 *
	 * @param int    $post_id Source post ID.
	 * @param string $edition Edition.
	 * @return int
	 * @throws ServiceError `sitechorus_translation_missing`.
	 */
	private function translation( int $post_id, string $edition ): int {
		$member = $this->sync->member_for( $post_id, $edition );

		if ( null === $member ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_missing',
				/* translators: 1: Post ID, 2: Language ID. */
				sprintf( __( 'Post %1$d has no translation in "%2$s" yet.', 'sitechorus' ), $post_id, $edition ),
				array(
					'source'  => $post_id,
					'edition' => $edition,
				)
			);
			throw $refusal;
		}

		return $member->ref->id;
	}
}
