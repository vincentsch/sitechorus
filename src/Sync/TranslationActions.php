<?php
/**
 * The writes of the agent workflow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Support\SuccessNextStep;

/**
 * Applying translated parts, marking a translation as up to date, settling
 * a decision and handling a pending update, addressed the way the API and
 * WP-CLI address them: by the source a translation tracks and the target
 * edition. Each returns the same report to both, with a `summary` that says
 * what it did; a dry run returns the same shape with `"dry_run": true` and
 * a `summary` of what it would do, changing nothing.
 *
 * @phpstan-import-type PartsResult from Sync
 */
final class TranslationActions {

	public const PENDING_APPLY   = 'apply';
	public const PENDING_DISCARD = 'discard';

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
	 * Content reader.
	 *
	 * @var ContentCatalog
	 */
	private ContentCatalog $catalog;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log, for the one line of "Mark all as up to date".
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Most translations the details of the line of "Mark all as up to date"
	 * list; the others are counted.
	 */
	public const MARK_ALL_DETAILS_LIMIT = 100;

	/**
	 * Create the service.
	 *
	 * @param Sync|null           $sync      Sync services.
	 * @param Conflicts|null      $conflicts Decisions.
	 * @param ContentCatalog|null $catalog   Content reader.
	 * @param Policy|null         $policy    Permission policy.
	 * @param ActivityLog|null    $activity  Activity log.
	 */
	public function __construct( ?Sync $sync = null, ?Conflicts $conflicts = null, ?ContentCatalog $catalog = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->policy    = $policy ?? new Policy();
		$this->sync      = $sync ?? new Sync( null, null, null, $this->policy );
		$this->conflicts = $conflicts ?? new Conflicts( $this->sync, null, $this->policy );
		$this->catalog   = $catalog ?? new ContentCatalog( null, null, null, $this->policy );
		$this->activity  = $activity ?? new ActivityLog();
	}

	/**
	 * Apply translated parts. A request that sent parts of which none, and
	 * no structural change, could be applied is refused with
	 * `sitechorus_segments_rejected` and the same per-part details, unless
	 * it created a translation or gave one another status.
	 *
	 * @param Actor               $actor     Actor.
	 * @param int                 $source_id Source post ID.
	 * @param string              $edition   Target edition ID.
	 * @param array<string,mixed> $request   `segments`, `source_fingerprint`, `status`, `edited_by_hand`.
	 * @param bool                $dry_run   Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError When nothing could be applied, or the request is refused.
	 */
	public function apply_segments( Actor $actor, int $source_id, string $edition, array $request, bool $dry_run ): array {
		$segments = is_array( $request['segments'] ?? null ) ? $request['segments'] : array();
		$by_hand  = true === ( $request['edited_by_hand'] ?? false );
		$only     = PostRoles::only_in( ObjectRef::post( $source_id ) );
		$result   = $this->sync->apply_parts(
			$actor,
			$source_id,
			$edition,
			$segments,
			array(
				'status'             => is_string( $request['status'] ?? null ) ? $request['status'] : null,
				'edited_by_hand'     => $by_hand,
				'source'             => self::writer( $actor, $by_hand ),
				'source_fingerprint' => is_string( $request['source_fingerprint'] ?? null ) ? $request['source_fingerprint'] : null,
				'dry_run'            => $dry_run,
			)
		);

		$skipped  = array_map( array( self::class, 'skipped_entry' ), $result['skipped'] );
		$rejected = array_map( array( self::class, 'rejected_entry' ), $result['rejected'] );
		// A slug part sent for an existing translation is left out, not refused.
		$sent = count( $segments ) - count( $result['ignored'] );

		if ( $sent > 0 && array() === $result['applied'] && Sync::STRUCTURE_APPLIED !== $result['structure'] && ! $result['created'] && null === $result['new_status'] ) {
			// A text that does not read back as its part may be on the page.
			$message = in_array( 'sitechorus_part_not_kept', array_column( $rejected, 'code' ), true )
				/* translators: %d: Number of parts sent. */
				? _n( '%d part was sent and could not be applied; see rejected for why.', 'None of the %d parts sent could be applied; see rejected for why.', $sent, 'sitechorus' )
				/* translators: %d: Number of parts sent. */
				: _n( '%d part was sent and could not be applied, so nothing was changed.', 'None of the %d parts sent could be applied, so nothing was changed.', $sent, 'sitechorus' );
			$refusal = ServiceError::refused(
				'sitechorus_segments_rejected',
				sprintf( $message, $sent ),
				array(
					'applied'           => array(),
					'skipped'           => $skipped,
					'rejected'          => $rejected,
					'structure'         => $result['structure'],
					'structure_changes' => $result['structure_changes'],
				)
			);
			throw $refusal;
		}

		$state   = $result['state'];
		$changed = array() !== $result['applied'] || Sync::STRUCTURE_APPLIED === $result['structure'] || $result['created'] || null !== $result['new_status'];
		$report  = array(
			'action'            => 'apply_segments',
			'dry_run'           => $dry_run,
			'changed'           => $changed,
			'source_id'         => $source_id,
			'edition'           => $edition,
			'created'           => $result['created'],
			'applied'           => $result['applied'],
			'skipped'           => $skipped,
			'rejected'          => $rejected,
			'structure'         => $result['structure'],
			'structure_changes' => $result['structure_changes'],
			'status'            => null === $state ? SyncState::STATUS_MISSING : $state->status,
			'needs_update'      => null !== $state && $state->needs_update,
			'html_removed'      => $result['html_removed'],
			'translation'       => null === $result['post_id'] ? null : $this->catalog->get( $actor, ObjectRef::post( $result['post_id'] ) ),
		);

		if ( ! $dry_run && $changed && null !== $result['post_id'] && ! $result['created'] ) {
			$this->record_parts( $actor, $result['post_id'], count( $result['applied'] ), true === ( $request['edited_by_hand'] ?? false ) );
		}

		// A dry run's new translation follows the status asked for, unless something keeps it a draft; the real call's the status it got. The original's status can cap both.
		$report['summary'] = self::parts_summary(
			ObjectRef::post( $source_id ),
			$edition,
			array(
				'created'   => $result['created'],
				'applied'   => count( $result['applied'] ),
				'skipped'   => count( $result['skipped'] ),
				'rejected'  => count( $result['rejected'] ),
				'removed'   => $result['structure_changes']['removed'],
				'moved'     => $result['structure_changes']['moved'],
				'markup'    => $result['structure_changes']['markup'],
				// What waits for someone who may publish it has its own sentence.
				'structure' => null === $result['html_removed'] ? $result['structure'] : Sync::STRUCTURE_NONE,
			),
			$dry_run || null === $result['post_id'] ? ( is_string( $request['status'] ?? null ) && null === $result['html_removed'] && array() === $rejected ? InheritedStatus::capped( $request['status'], (string) get_post_status( $source_id ) ) : null ) : (string) get_post_status( $result['post_id'] ),
			! $dry_run,
			$only
		);

		if ( null !== $result['new_status'] ) {
			$report['summary'][] = self::status_sentence( $edition, $result['new_status'], ! $dry_run );
		}

		if ( null !== $result['unlinked_id'] ) {
			// The new translation took the place of a version in the trash (on a dry run, would).
			$report['summary'][] = TrashedVersions::summary_sentence( $edition, ObjectRef::post( $source_id ), ! $dry_run );
		}

		if ( null !== $result['html_removed'] ) {
			$report['summary'][] = $result['html_removed']['message'];
		}

		$report['next_step'] = self::draft_next_step( $source_id, $edition, $request, $result, $dry_run );

		return $report;
	}

	/**
	 * Carry out an update that needs no new text: parts that moved or are
	 * gone, and what changed outside the texts. It needs no translation
	 * source, and the last one stays recorded as the translation's.
	 *
	 * @param Actor  $actor       Actor.
	 * @param int    $source_id   Source post ID.
	 * @param string $edition     Edition ID.
	 * @param string $fingerprint The original as the person saw it.
	 * @param bool   $dry_run     Only report.
	 * @return array<string,mixed> The answer of `apply_segments()`.
	 * @throws ServiceError `sitechorus_source_changed`, or when the request is refused.
	 */
	public function update_without_texts( Actor $actor, int $source_id, string $edition, string $fingerprint, bool $dry_run ): array {
		$report = $this->apply_segments(
			$actor,
			$source_id,
			$edition,
			array(
				'segments'           => array(),
				'source_fingerprint' => $fingerprint,
			),
			$dry_run
		);

		if ( Sync::STRUCTURE_STALE === $report['structure'] ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_changed',
				__( 'The original changed again after you opened this page, so nothing was changed. Look at what changed now, then update again.', 'sitechorus' ),
				array( 'post' => $source_id )
			);
			throw $refusal;
		}

		return $report;
	}

	/**
	 * The next step when parts create a translation of a published original
	 * as a draft because the request named no status: visitors do not see
	 * it, and sending the same parts again with `publish` publishes it. Null
	 * otherwise, also when the request chose `draft`.
	 *
	 * @param int                 $source_id Source post ID.
	 * @param string              $edition   Edition ID.
	 * @param array<string,mixed> $request   Request.
	 * @param array<string,mixed> $result    Result of applying the parts.
	 * @phpstan-param PartsResult $result
	 * @param bool                $dry_run   Whether it is a dry run.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null
	 */
	private static function draft_next_step( int $source_id, string $edition, array $request, array $result, bool $dry_run ): ?array {
		if ( null !== $result['html_removed'] ) {
			return SuccessNextStep::of(
				/* translators: %s: Language name, such as "German". */
				sprintf( __( 'Have someone who may publish any HTML update the %s translation, which puts back what WordPress removed. Then publish it.', 'sitechorus' ), Labels::language( $edition ) ),
				null,
				'wp sitechorus sync ' . $source_id . ' --edition=' . $edition . ' --update',
				'POST',
				'/content/post/' . $source_id . '/sync'
			);
		}

		if ( is_string( $request['status'] ?? null ) || ! $result['created'] || 'publish' !== get_post_status( $source_id ) ) {
			return null;
		}

		// A dry run without a status would create a draft; a real call reads what it created.
		if ( ! $dry_run && ( null === $result['post_id'] || 'draft' !== get_post_status( $result['post_id'] ) ) ) {
			return null;
		}

		return SuccessNextStep::of(
			$dry_run
				/* translators: %s: Language name, such as "German". */
				? sprintf( __( 'Visitors do not see drafts. To publish the new %s translation, send the parts with the status "publish" (on the command line: --status publish).', 'sitechorus' ), Labels::language( $edition ) )
				: __( 'Visitors do not see drafts. To publish it, send the same parts again with the status "publish" (on the command line: the same command with --status publish).', 'sitechorus' ),
			null,
			null,
			'PUT',
			'/content/post/' . $source_id . '/translations/' . rawurlencode( $edition ) . '/segments'
		);
	}

	/**
	 * Who wrote parts sent to the segments workflow, as the translation
	 * source recorded for them: `manual` for a person's own text sent from
	 * their browser (side by side, logged in with a cookie and a nonce),
	 * `agent` for everything else, also an agent that marks its text as
	 * edited by hand. Locks follow `edited_by_hand` either way.
	 *
	 * @param Actor $actor   Who sent the parts.
	 * @param bool  $by_hand Whether the parts are marked as edited by hand.
	 * @return string
	 */
	public static function writer( Actor $actor, bool $by_hand ): string {
		return $by_hand && Actor::CHANNEL_ADMIN === $actor->channel && '' === $actor->client ? ManualSource::ID : AgentSource::ID;
	}

	/**
	 * Record parts saved into an existing translation. A new translation
	 * is recorded as a copy when it is created. Texts are never recorded.
	 *
	 * @param Actor $actor     Actor.
	 * @param int   $target_id Translation post ID.
	 * @param int   $count     Parts saved.
	 * @param bool  $by_hand   Whether a person wrote them.
	 */
	private function record_parts( Actor $actor, int $target_id, int $count, bool $by_hand ): void {
		$record = $this->sync->tracking()->record( $target_id );

		if ( null === $record ) {
			return;
		}

		$post = Labels::object( ObjectRef::post( $target_id ) );

		$this->sync->record_activity(
			$actor,
			$record,
			'parts_saved',
			0 === $count
				/* translators: %s: Post, such as "the page "Kontakt"". */
				? sprintf( __( 'Updated %s without translating anything.', 'sitechorus' ), $post )
				: ( $by_hand
					/* translators: 1: Number of parts, 2: Post, such as "the page "Kontakt"". */
					? sprintf( _n( 'Edited %1$s part of %2$s by hand.', 'Edited %1$s parts of %2$s by hand.', $count, 'sitechorus' ), number_format_i18n( $count ), $post )
					/* translators: 1: Number of parts, 2: Post, such as "the page "Kontakt"". */
					: sprintf( _n( 'Saved %1$s translated part of %2$s.', 'Saved %1$s translated parts of %2$s.', $count, 'sitechorus' ), number_format_i18n( $count ), $post ) ),
			array(
				'parts'          => $count,
				'edited_by_hand' => $by_hand,
			)
		);
	}

	/**
	 * Check a request to apply parts before anything is applied: `segments`
	 * is a list (it may be empty) of parts with `key`, `hash` and `text` as
	 * text, each key once, an optional text `target_hash`; `batch_id`,
	 * `source_fingerprint`, `status` and `edited_by_hand` have the right
	 * types. Every problem is listed in `details.errors`.
	 *
	 * @param array<string,mixed> $body           Request.
	 * @param bool                $batch_required Whether `batch_id` must be given.
	 * @throws ServiceError `sitechorus_invalid_parameter` with every problem.
	 */
	public static function check_request( array $body, bool $batch_required = true ): void {
		$segments = $body['segments'] ?? null;
		$errors   = array();

		if ( $batch_required && ( ! is_string( $body['batch_id'] ?? null ) || '' === $body['batch_id'] ) ) {
			$errors[] = self::problem( 'batch_id', __( 'Send the batch_id of the parts you fetched.', 'sitechorus' ) );
		}

		if ( ! is_array( $segments ) || ! array_is_list( $segments ) ) {
			$errors[] = self::problem( 'segments', __( 'Send the translated parts as a list, which may be empty.', 'sitechorus' ) );
		} else {
			$seen = array();

			foreach ( $segments as $index => $item ) {
				$field = 'segments[' . $index . ']';

				if ( ! is_array( $item ) || ! is_string( $item['key'] ?? null ) || ! is_string( $item['hash'] ?? null ) || ! is_string( $item['text'] ?? null ) ) {
					$errors[] = self::problem( $field, __( 'Each part needs "key", "hash" and "text" as text.', 'sitechorus' ) );
					continue;
				}

				if ( array_key_exists( 'target_hash', $item ) && null !== $item['target_hash'] && ! is_string( $item['target_hash'] ) ) {
					$errors[] = self::problem( $field . '.target_hash', __( 'Send target_hash as text, or leave it out.', 'sitechorus' ) );
				}

				if ( isset( $seen[ $item['key'] ] ) ) {
					/* translators: %s: Segment key. */
					$errors[] = self::problem( $field . '.key', sprintf( __( 'The part "%s" is sent twice.', 'sitechorus' ), $item['key'] ) );
				}

				$seen[ $item['key'] ] = true;
			}
		}//end if

		if ( array_key_exists( 'source_fingerprint', $body ) && null !== $body['source_fingerprint'] && ! is_string( $body['source_fingerprint'] ) ) {
			$errors[] = self::problem( 'source_fingerprint', __( 'Send source_fingerprint as text, or leave it out.', 'sitechorus' ) );
		}

		if ( array_key_exists( 'status', $body ) && ! in_array( $body['status'], array( 'draft', 'publish' ), true ) ) {
			$errors[] = self::problem( 'status', __( 'Use draft or publish.', 'sitechorus' ) );
		}

		if ( array_key_exists( 'edited_by_hand', $body ) && ! is_bool( $body['edited_by_hand'] ) ) {
			$errors[] = self::problem( 'edited_by_hand', __( 'Send edited_by_hand as true or false.', 'sitechorus' ) );
		}

		if ( array() !== $errors ) {
			$refusal = ServiceError::validation( $errors );
			throw $refusal;
		}
	}

	/**
	 * A problem with a field of a request.
	 *
	 * @param string $field   Field.
	 * @param string $message Plain sentence.
	 * @return array{code:string,field:string,message:string}
	 */
	private static function problem( string $field, string $message ): array {
		return array(
			'code'    => 'sitechorus_invalid_parameter',
			'field'   => $field,
			'message' => $message,
		);
	}

	/**
	 * Mark every page and post translation in an edition that is not
	 * checked yet as up to date, one by one through `mark_up_to_date()`:
	 * what `GET /content?edition=<e>&status=unknown_baseline&kind=post`
	 * lists, then `POST /content/post/{id}/mark-up-to-date` for each. Items
	 * the actor may not edit are skipped and counted; others that cannot be
	 * marked (a format whose plugin is inactive, a run working on it) fail
	 * and are counted. Term translations are never Not checked yet.
	 *
	 * The marks write no line each: one `marked_all_up_to_date` line names
	 * how many were marked, with at most `MARK_ALL_DETAILS_LIMIT` of the
	 * translations in its details (IDs only, those that could not be marked
	 * first). A dry run writes none, nor does a run that marked nothing.
	 * Each marked translation's own baseline still records who marked it.
	 *
	 * @param Actor  $actor   Actor.
	 * @param string $edition Target edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array{action:string,dry_run:bool,edition:string,matched:int,marked:int,skipped:int,failed:int,items:list<array{source_id:int,translation_id:int|null,result:string,code:string|null}>}
	 */
	public function mark_all_not_checked( Actor $actor, string $edition, bool $dry_run ): array {
		$sources = array();
		$after   = null;

		do {
			$page = $this->catalog->list(
				$actor,
				array(
					'edition' => $edition,
					'status'  => 'unknown_baseline',
					'kind'    => ObjectRef::POST,
				),
				200,
				$after,
				false
			);

			foreach ( $page['items'] as $item ) {
				$entry                        = ( (array) $item['translations'] )[ $edition ] ?? null;
				$translation                  = is_array( $entry ) ? ( $entry['id'] ?? null ) : null;
				$sources[ (int) $item['id'] ] = is_int( $translation ) && $translation > 0 ? $translation : null;
			}

			$after = $page['next'];
		} while ( null !== $after );

		$counts = array(
			'marked'  => 0,
			'skipped' => 0,
			'failed'  => 0,
		);

		// One line for the whole bulk mark replaces the line each mark would write.
		$items = ActivityLog::without_translation_lines(
			function () use ( $actor, $edition, $dry_run, $sources, &$counts ): array {
				$items = array();

				foreach ( $sources as $source_id => $translation_id ) {
					try {
						$this->mark_up_to_date( $actor, $source_id, $edition, $dry_run );
						$result = 'marked';
						$code   = null;
					} catch ( ServiceError $error ) {
						$result = ErrorKind::Forbidden === $error->kind ? 'skipped' : 'failed';
						$code   = $error->error_code;
					}

					++$counts[ $result ];
					$items[] = array(
						'source_id'      => $source_id,
						'translation_id' => $translation_id,
						'result'         => $result,
						'code'           => $code,
					);
				}//end foreach

				return $items;
			}
		);

		if ( ! $dry_run && $counts['marked'] > 0 ) {
			$this->record_marked_all( $actor, $edition, $counts, $items );
		}

		return array(
			'action'  => 'mark_all_not_checked',
			'dry_run' => $dry_run,
			'edition' => $edition,
			'matched' => count( $sources ),
		) + $counts + array( 'items' => $items );
	}

	/**
	 * The one Activity line of "Mark all as up to date": "Marked 52 German
	 * translations as up to date. 3 could not be marked." The language is
	 * the entry's edition and no object is named; the details hold IDs
	 * only, those that could not be marked first.
	 *
	 * @param Actor                                    $actor   Who marked them.
	 * @param string                                   $edition Edition ID.
	 * @param array{marked:int,skipped:int,failed:int} $counts  Results.
	 * @param array                                    $items   The translations with their result.
	 * @phpstan-param list<array{source_id:int,translation_id:int|null,result:string,code:string|null}> $items
	 */
	private function record_marked_all( Actor $actor, string $edition, array $counts, array $items ): void {
		$missed  = $counts['skipped'] + $counts['failed'];
		$message = sprintf(
			/* translators: 1: Number of translations, 2: Language name. */
			_n( 'Marked %1$s %2$s translation as up to date.', 'Marked %1$s %2$s translations as up to date.', $counts['marked'], 'sitechorus' ),
			number_format_i18n( $counts['marked'] ),
			Labels::language( $edition )
		);

		if ( $missed > 0 ) {
			/* translators: %s: Number of translations. */
			$message .= ' ' . sprintf( _n( '%s could not be marked.', '%s could not be marked.', $missed, 'sitechorus' ), number_format_i18n( $missed ) );
		}

		$first = array_merge(
			array_values( array_filter( $items, static fn ( array $item ): bool => 'marked' !== $item['result'] ) ),
			array_values( array_filter( $items, static fn ( array $item ): bool => 'marked' === $item['result'] ) )
		);

		$this->activity->record(
			$actor,
			'marked_all_up_to_date',
			$message,
			null,
			$edition,
			'',
			$counts + array(
				'items'      => array_slice( $first, 0, self::MARK_ALL_DETAILS_LIMIT ),
				'items_more' => max( 0, count( $first ) - self::MARK_ALL_DETAILS_LIMIT ),
			)
		);
	}

	/**
	 * Mark a translation as up to date. Both answers count, in
	 * `same_as_original`, the parts that still have the original's text,
	 * and name them first in `summary` when there are any; the mark goes
	 * ahead all the same.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Target edition ID.
	 * @param bool   $dry_run   Only report.
	 * @return array<string,mixed>
	 */
	public function mark_up_to_date( Actor $actor, int $source_id, string $edition, bool $dry_run ): array {
		$target_id = $this->translation( $source_id, $edition );

		if ( $dry_run ) {
			$this->policy->require_update_translation( $actor, $target_id );
			$state   = $this->sync->state( $actor, $target_id );
			$changed = $state->needs_update || null === $state->baseline;

			return self::with_same_as_original(
				$state,
				false,
				$this->report( 'mark_up_to_date', $actor, $source_id, $edition, $target_id, $state, true, $changed ) + array(
					'recorded'    => self::recorded( $source_id, $state, null ),
					'next_change' => self::marked_next_change(),
					'summary'     => array(
						$changed
							/* translators: %s: The translation, such as "the German translation of "About"". */
							? sprintf( __( 'Mark %s as up to date: accept the original as it is now for every part the translation has.', 'sitechorus' ), Labels::translation_of( $source_id, $edition ) )
							/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""About"". */
							: sprintf( __( 'The %1$s translation of %2$s is already up to date. Nothing would change.', 'sitechorus' ), Labels::language( $edition ), Labels::title( ObjectRef::post( $source_id ) ) ),
						self::marked_next_change(),
					),
				)
			);
		}//end if

		$before = $this->sync->tracking()->record( $target_id );
		$state  = $this->sync->mark_up_to_date( $actor, $target_id );

		return self::with_same_as_original(
			$state,
			true,
			$this->report( 'mark_up_to_date', $actor, $source_id, $edition, $target_id, $state, false, null === $before || $before->needs_update || ! $before->has_baseline() ) + array(
				'recorded'    => self::recorded( $source_id, $state, $state->baseline?->id ),
				'next_change' => self::marked_next_change(),
				'summary'     => array(
					/* translators: %s: The translation, such as "the German translation of "About"". */
					sprintf( __( 'Marked %s as up to date: it now counts as matching the original as it is, for every part. Its text did not change.', 'sitechorus' ), Labels::translation_of( $source_id, $edition ) ),
					self::marked_next_change(),
				),
			)
		);
	}

	/**
	 * A mark's answer with `same_as_original`: the translation's parts that
	 * still have the original's text. When there are any, the sentence about
	 * them comes first in `summary`. The mark itself never changes them.
	 *
	 * @param SyncState           $state  The translation as it stands, or as marked.
	 * @param bool                $marked Whether it was marked (the real call).
	 * @param array<string,mixed> $answer The answer, with its `summary`.
	 * @return array<string,mixed>
	 */
	private static function with_same_as_original( SyncState $state, bool $marked, array $answer ): array {
		$check    = new SameAsOriginal();
		$same     = $check->of( $state );
		$sentence = $check->sentence( $state, $same, $marked );
		$summary  = (array) ( $answer['summary'] ?? array() );

		unset( $answer['summary'] );

		return $answer + array(
			'same_as_original' => $same,
			'summary'          => null === $sentence ? $summary : array_merge( array( $sentence ), $summary ),
		);
	}

	/**
	 * What marking as up to date records: the original's version the
	 * translation now answers.
	 *
	 * @param int         $source_id Source post ID.
	 * @param SyncState   $state     The translation's state.
	 * @param string|null $baseline  The baseline written, null for a dry run.
	 * @return array{baseline:string|null,source_fingerprint:string,original_modified_at:string|null,original_revision:int|null}
	 */
	private static function recorded( int $source_id, SyncState $state, ?string $baseline ): array {
		$original  = get_post( $source_id );
		$modified  = $original instanceof \WP_Post ? $original->post_modified_gmt : '';
		$revisions = wp_get_post_revisions(
			$source_id,
			array(
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		$revision  = array() === $revisions ? null : reset( $revisions );

		return array(
			'baseline'             => $baseline,
			'source_fingerprint'   => $state->source_fingerprint,
			'original_modified_at' => '' === $modified || str_starts_with( $modified, '0000-00-00' ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $modified . ' UTC' ) ),
			'original_revision'    => is_int( $revision ) || is_numeric( $revision ) ? (int) $revision : null,
		);
	}

	/**
	 * What marking as up to date means for later changes of the original.
	 *
	 * @return string
	 */
	private static function marked_next_change(): string {
		return __( 'This does not stop the tracking: when the original changes later, the translation shows as outdated again, with the parts that changed.', 'sitechorus' );
	}

	/**
	 * Settle a decision.
	 *
	 * @param Actor       $actor      Actor.
	 * @param int         $source_id  Source post ID.
	 * @param string      $edition    Target edition ID.
	 * @param string      $key        Decision key.
	 * @param string      $resolution `keep`, `text` or `take`.
	 * @param string|null $text       Text for `text`.
	 * @param bool        $dry_run    Only report.
	 * @return array<string,mixed>
	 */
	public function resolve_conflict( Actor $actor, int $source_id, string $edition, string $key, string $resolution, ?string $text, bool $dry_run ): array {
		$target_id = $this->translation( $source_id, $edition );

		$part = $this->conflicts->check( $actor, $target_id, $key, $resolution, $text );

		if ( $dry_run ) {
			// The dry run answers where the translation would stand afterwards, as the real call does; it stores nothing.
			$state    = $this->sync->state( $actor, $target_id );
			$standing = $state->after_decision( $key );
			$outcome  = self::expected_outcome( $resolution, $part, $state->adapted );

			return self::as_standing( $this->report( 'resolve_conflict', $actor, $source_id, $edition, $target_id, $state, true, true ), $standing ) + array(
				'key'        => $key,
				'resolution' => $resolution,
				'conflicts'  => $standing['conflicts'],
			) + $outcome + array(
				'summary' => array(
					self::resolution_sentence( $resolution, $part, Labels::translation_of( $source_id, $edition ) ),
					self::standing_sentence( $source_id, $edition, $standing, false ),
					$outcome['next_change'],
				),
			);
		}

		$state   = $this->conflicts->resolve( $actor, $target_id, $key, $resolution, $text );
		$outcome = self::outcome( $resolution, $part, $state );

		return $this->report( 'resolve_conflict', $actor, $source_id, $edition, $target_id, $state, false, true ) + array(
			'key'        => $key,
			'resolution' => $resolution,
			'conflicts'  => $state->conflict_list(),
		) + $outcome + array(
			'summary' => array(
				self::resolved_sentence( $resolution, $part, Labels::translation_of( $source_id, $edition ) ),
				self::standing_sentence( $source_id, $edition, $state->standing(), true ),
				$outcome['next_change'],
			),
		);
	}

	/**
	 * A report with the translation's state replaced by where it would
	 * stand after a decision: `status` and `needs_update`, and in the
	 * `translation` view its status and its language's member (`status`,
	 * `needs_update`, the number of `conflicts`, and `changed_parts`, which
	 * only an outdated translation has). What only the write itself creates,
	 * such as a new baseline, stays as it is now.
	 *
	 * @param array<string,mixed> $report   Report of the state now.
	 * @param array               $standing The state afterwards (`SyncState::after_decision()`).
	 * @phpstan-param array{status:string,needs_update:bool,conflicts:list<array<string,mixed>>,decisions:int,changes:bool,changed_parts:int} $standing
	 * @return array<string,mixed>
	 */
	private static function as_standing( array $report, array $standing ): array {
		$outdated               = SyncState::STATUS_OUTDATED === $standing['status'];
		$report['status']       = $standing['status'];
		$report['needs_update'] = $standing['needs_update'];
		$translation            = $report['translation'] ?? null;

		if ( ! is_array( $translation ) ) {
			return $report;
		}

		$translation['status'] = $standing['status'];
		$members               = (array) ( $translation['members'] ?? array() );
		$edition               = (string) $report['edition'];

		if ( is_array( $members[ $edition ] ?? null ) ) {
			$members[ $edition ] = array_merge(
				$members[ $edition ],
				array(
					'status'        => $standing['status'],
					'needs_update'  => $standing['needs_update'],
					'conflicts'     => $standing['decisions'],
					'changed_parts' => $outdated ? $standing['changed_parts'] : null,
				)
			);
		}

		$translation['members'] = (object) $members;
		$report['translation']  = $translation;

		return $report;
	}

	/**
	 * Where the translation stands after a decision, in one sentence: up to
	 * date, or why it stays outdated, or that it is a draft. Named by its
	 * language and its original's title, as `Labels::translation_of()`
	 * names it.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Edition ID.
	 * @param array  $standing  Where the translation stands (afterwards, or as it would).
	 * @phpstan-param array{status:string,needs_update:bool,conflicts:list<array<string,mixed>>,decisions:int,changes:bool,changed_parts:int} $standing
	 * @param bool   $done      Whether the decision was settled (the real call).
	 * @return string
	 */
	private static function standing_sentence( int $source_id, string $edition, array $standing, bool $done ): string {
		$language = Labels::language( $edition );
		$original = Labels::title( ObjectRef::post( $source_id ) );
		$draft    = SyncState::STATUS_DRAFT === $standing['status'];

		if ( ! $standing['needs_update'] ) {
			if ( $draft ) {
				return $done
					/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"". */
					? sprintf( __( 'The %1$s translation of %2$s now matches the original, but it is a draft, so visitors do not see it yet.', 'sitechorus' ), $language, $original )
					/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"". */
					: sprintf( __( 'The %1$s translation of %2$s then matches the original, but it is a draft, so visitors do not see it yet.', 'sitechorus' ), $language, $original );
			}

			return $done
				/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"". */
				? sprintf( __( 'The %1$s translation of %2$s is now up to date.', 'sitechorus' ), $language, $original )
				/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"". */
				: sprintf( __( 'The %1$s translation of %2$s is then up to date.', 'sitechorus' ), $language, $original );
		}

		$open   = $standing['decisions'];
		$reason = match ( true ) {
			/* translators: %d: Number of decisions still open. */
			$open > 0 && $standing['changes'] => sprintf( _n( '%d more decision is open and other parts of the original changed too', '%d more decisions are open and other parts of the original changed too', $open, 'sitechorus' ), $open ),
			/* translators: %d: Number of decisions still open. */
			$open > 0 => sprintf( _n( '%d more decision is open', '%d more decisions are open', $open, 'sitechorus' ), $open ),
			default => __( 'other parts of the original changed too', 'sitechorus' ),
		};

		if ( $draft ) {
			return $done
				/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"", 3: Why, such as "1 more decision is open". */
				? sprintf( __( 'The %1$s translation of %2$s is a draft and still needs work, because %3$s.', 'sitechorus' ), $language, $original, $reason )
				/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"", 3: Why, such as "1 more decision is open". */
				: sprintf( __( 'The %1$s translation of %2$s is a draft and then still needs work, because %3$s.', 'sitechorus' ), $language, $original, $reason );
		}

		return $done
			/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"", 3: Why, such as "1 more decision is open". */
			? sprintf( __( 'The %1$s translation of %2$s is still outdated, because %3$s.', 'sitechorus' ), $language, $original, $reason )
			/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""Planning the beds"", 3: Why, such as "1 more decision is open". */
			: sprintf( __( 'The %1$s translation of %2$s then stays outdated, because %3$s.', 'sitechorus' ), $language, $original, $reason );
	}

	/**
	 * Where a settled part stands: its state against the original, whether
	 * it is locked, and what the next change of the original does to it.
	 *
	 * @param string    $resolution `keep`, `text` or `take`.
	 * @param PartState $decided    The decision as it was.
	 * @param SyncState $after      The translation's state afterwards.
	 * @return array{part_state:string|null,locked:bool,next_change:string}
	 */
	private static function outcome( string $resolution, PartState $decided, SyncState $after ): array {
		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $decided->decision;
		$part    = $removed ? null : $after->part( $decided->key );
		$locked  = null !== $part && null !== $part->lock;

		return array(
			'part_state'  => $part?->state,
			'locked'      => $locked,
			'next_change' => self::next_change( $removed, $locked, $removed && Conflicts::TAKE === $resolution, $after->adapted ),
		);
	}

	/**
	 * What a dry run expects: `keep` and `text` leave the part locked as
	 * edited by hand and answering the original's current version; for a
	 * part the original no longer has, the part leaves the tracking.
	 *
	 * @param string    $resolution `keep`, `text` or `take`.
	 * @param PartState $decided    The decision.
	 * @param bool      $adapted    Whether the translation is an adapted version.
	 * @return array{part_state:string|null,locked:bool,next_change:string}
	 */
	private static function expected_outcome( string $resolution, PartState $decided, bool $adapted ): array {
		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $decided->decision;

		return array(
			'part_state'  => $removed ? null : PartState::UNCHANGED,
			'locked'      => ! $removed,
			'next_change' => self::next_change( $removed, ! $removed, $removed && Conflicts::TAKE === $resolution, $adapted ),
		);
	}

	/**
	 * What the next change of the original does to a settled part.
	 *
	 * @param bool $removed     Whether the original no longer has the part.
	 * @param bool $locked      Whether the part stays locked.
	 * @param bool $was_removed Whether the part was removed from the translation.
	 * @param bool $adapted     Whether the translation is an adapted version.
	 * @return string
	 */
	private static function next_change( bool $removed, bool $locked, bool $was_removed, bool $adapted ): string {
		if ( $removed ) {
			return $was_removed
				? __( 'The part is removed from the translation, as the original no longer has it. Later changes of the original are tracked as usual.', 'sitechorus' )
				: __( 'The part stays in the translation as its own text and is no longer compared with the original, so later changes of the original leave it alone.', 'sitechorus' );
		}

		if ( $adapted ) {
			return __( 'Nothing updates an adapted version automatically. When the original changes this part again, it shows as outdated again.', 'sitechorus' );
		}

		return $locked
			? __( 'The part stays locked as edited by hand, so no update replaces it. When the original changes this part again, it needs a decision again.', 'sitechorus' )
			: __( 'The part is no longer locked, so the next change of the original updates it like any other part.', 'sitechorus' );
	}

	/**
	 * Apply or discard a pending update.
	 *
	 * @param Actor  $actor     Actor.
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Target edition ID.
	 * @param string $pending   `apply` or `discard`.
	 * @param bool   $dry_run   Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError When there is no pending update.
	 */
	public function handle_pending( Actor $actor, int $source_id, string $edition, string $pending, bool $dry_run ): array {
		$target_id = $this->translation( $source_id, $edition );
		$action    = self::PENDING_APPLY === $pending ? 'apply_pending' : 'discard_pending';

		if ( $dry_run ) {
			$this->policy->require_update_translation( $actor, $target_id );

			if ( null === $this->sync->pending( $actor, $target_id ) ) {
				$refusal = ServiceError::not_found( 'sitechorus_no_pending_update', __( 'This translation has no update waiting to be applied.', 'sitechorus' ), array( 'post' => $target_id ) );
				throw $refusal;
			}

			return $this->report( $action, $actor, $source_id, $edition, $target_id, $this->sync->state( $actor, $target_id ), true, true ) + array(
				'pending' => $pending,
				'summary' => array(
					self::PENDING_APPLY === $pending
						/* translators: %s: The translation, such as "the German translation of "About"". */
						? sprintf( __( 'Apply the update waiting for %s, if neither it nor its original changed since the update was prepared.', 'sitechorus' ), Labels::translation_of( $source_id, $edition ) )
						/* translators: %s: The translation, such as "the German translation of "About"". */
						: sprintf( __( 'Discard the update waiting for %s. The translation stays as it is.', 'sitechorus' ), Labels::translation_of( $source_id, $edition ) ),
				),
			);
		}

		if ( self::PENDING_APPLY === $pending ) {
			$this->sync->apply_pending( $actor, $target_id );
		} else {
			$this->sync->discard_pending( $actor, $target_id );
		}

		$record = $this->sync->tracking()->record( $target_id );

		if ( null !== $record ) {
			$post = Labels::object( ObjectRef::post( $target_id ) );

			$this->sync->record_activity(
				$actor,
				$record,
				self::PENDING_APPLY === $pending ? 'update_applied' : 'update_discarded',
				self::PENDING_APPLY === $pending
					/* translators: %s: Post, such as "the page "Kontakt"". */
					? sprintf( __( 'Applied the update waiting for %s.', 'sitechorus' ), $post )
					/* translators: %s: Post, such as "the page "Kontakt"". */
					: sprintf( __( 'Discarded the update waiting for %s.', 'sitechorus' ), $post ),
				array( 'pending' => $pending )
			);
		}

		return $this->report( $action, $actor, $source_id, $edition, $target_id, $this->sync->state( $actor, $target_id ), false, true ) + array( 'pending' => $pending );
	}

	/**
	 * The translation a write is about; it must exist.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Target edition ID.
	 * @return int
	 * @throws ServiceError `sitechorus_translation_missing` when the edition has none.
	 */
	private function translation( int $source_id, string $edition ): int {
		$member = $this->sync->member_for( $source_id, $edition );

		if ( null === $member ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_missing',
				/* translators: 1: Post ID, 2: Language ID. */
				sprintf( __( 'Post %1$d has no translation in "%2$s" yet.', 'sitechorus' ), $source_id, $edition ),
				array(
					'source'  => $source_id,
					'edition' => $edition,
				)
			);
			throw $refusal;
		}

		return $member->ref->id;
	}

	/**
	 * The report every sync write returns.
	 *
	 * @param string    $action    Action.
	 * @param Actor     $actor     Actor.
	 * @param int       $source_id Source post ID.
	 * @param string    $edition   Edition ID.
	 * @param int       $target_id Translation post ID.
	 * @param SyncState $state     State afterwards (now, for a dry run).
	 * @param bool      $dry_run   Whether it is a dry run.
	 * @param bool      $changed   Whether something changed or would change.
	 * @return array<string,mixed>
	 */
	private function report( string $action, Actor $actor, int $source_id, string $edition, int $target_id, SyncState $state, bool $dry_run, bool $changed ): array {
		return array(
			'action'       => $action,
			'dry_run'      => $dry_run,
			'changed'      => $changed,
			'source_id'    => $source_id,
			'edition'      => $edition,
			'status'       => $state->status,
			'needs_update' => $state->needs_update,
			'translation'  => $this->catalog->get( $actor, ObjectRef::post( $target_id ) ),
		);
	}

	/**
	 * What sending parts did, or for a dry run would do, in sentences: the
	 * new translation with its status, and the parts applied, kept,
	 * rejected, removed and moved, and the changes outside the texts carried
	 * over. A term's translation has no status, no
	 * locks and no structure. WP-CLI builds the one summary of its chunks
	 * from their joined counts with it.
	 *
	 * @param ObjectRef           $source  The post or term the translation is made from.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $counts  `created` (bool), the numbers of parts `applied`, `skipped`, `rejected`, `removed` and `moved`, of the changes outside the texts (`markup`), and `structure`.
	 * @phpstan-param array{created:bool,applied:int,skipped:int,rejected:int,removed:int,moved:int,markup:int,structure:string} $counts
	 * @param string|null         $status  For a new post translation: the status it got, or on a dry run would get.
	 * @param bool                $done    Whether the parts were applied (the real call): the sentences then say what was done.
	 * @param string|null         $only    The language the post was kept only in until these parts gave it a version (`PostRoles::only_in()`), or null.
	 * @return list<string>
	 */
	public static function parts_summary( ObjectRef $source, string $edition, array $counts, ?string $status, bool $done, ?string $only = null ): array {
		$lines = array();

		if ( $counts['created'] ) {
			$lines[] = $source->is_post() ? self::created_sentence( $source->id, $edition, $status, $done ) : self::created_term_sentence( $source->id, $edition, $done );
		}

		$applied = $counts['applied'];
		if ( $applied > 0 || 0 === $counts['skipped'] + $counts['rejected'] + $counts['removed'] + $counts['moved'] + $counts['markup'] ) {
			$lines[] = $done
				/* translators: %d: Number of parts. */
				? sprintf( _n( 'Applied %d part.', 'Applied %d parts.', $applied, 'sitechorus' ), $applied )
				/* translators: %d: Number of parts. */
				: sprintf( _n( 'Apply %d part.', 'Apply %d parts.', $applied, 'sitechorus' ), $applied );
		}

		$skipped = $counts['skipped'];
		if ( $skipped > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of parts. */
				? sprintf( _n( 'Kept %d part that was edited by hand.', 'Kept %d parts that were edited by hand.', $skipped, 'sitechorus' ), $skipped )
				/* translators: %d: Number of parts. */
				: sprintf( _n( 'Keep %d part that was edited by hand.', 'Keep %d parts that were edited by hand.', $skipped, 'sitechorus' ), $skipped );
		}

		$rejected = $counts['rejected'];
		if ( $rejected > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of parts. */
				? sprintf( _n( 'Rejected %d part; see rejected for why.', 'Rejected %d parts; see rejected for why.', $rejected, 'sitechorus' ), $rejected )
				/* translators: %d: Number of parts. */
				: sprintf( _n( 'Reject %d part; see rejected for why.', 'Reject %d parts; see rejected for why.', $rejected, 'sitechorus' ), $rejected );
		}

		$removed = $counts['removed'];
		if ( $removed > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of parts. */
				? sprintf( _n( 'Removed %d part the original no longer has.', 'Removed %d parts the original no longer has.', $removed, 'sitechorus' ), $removed )
				/* translators: %d: Number of parts. */
				: sprintf( _n( 'Remove %d part the original no longer has.', 'Remove %d parts the original no longer has.', $removed, 'sitechorus' ), $removed );
		}

		$moved = $counts['moved'];
		if ( $moved > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of parts. */
				? sprintf( _n( 'Moved %d part to where the original now has it.', 'Moved %d parts to where the original now has them.', $moved, 'sitechorus' ), $moved )
				/* translators: %d: Number of parts. */
				: sprintf( _n( 'Move %d part to where the original now has it.', 'Move %d parts to where the original now has them.', $moved, 'sitechorus' ), $moved );
		}

		$markup = $counts['markup'];
		if ( $markup > 0 ) {
			$lines[] = $done
				/* translators: %d: Number of changes. */
				? sprintf( _n( 'Carried over %d change outside the texts, such as to code, an image or the layout.', 'Carried over %d changes outside the texts, such as to code, images or the layout.', $markup, 'sitechorus' ), $markup )
				/* translators: %d: Number of changes. */
				: sprintf( _n( 'Carry over %d change outside the texts, such as to code, an image or the layout.', 'Carry over %d changes outside the texts, such as to code, images or the layout.', $markup, 'sitechorus' ), $markup );
		}

		if ( Sync::STRUCTURE_PENDING === $counts['structure'] ) {
			$lines[] = $done
				? __( 'Left what was removed, moved or changed outside the texts for later: send source_fingerprint to apply it.', 'sitechorus' )
				: __( 'Leave what was removed, moved or changed outside the texts for later: send source_fingerprint to apply it.', 'sitechorus' );
		} elseif ( Sync::STRUCTURE_STALE === $counts['structure'] ) {
			$lines[] = $done
				? __( 'Left what was removed, moved or changed outside the texts alone: the original changed since its parts were fetched.', 'sitechorus' )
				: __( 'Leave what was removed, moved or changed outside the texts alone: the original changed since its parts were fetched.', 'sitechorus' );
		}

		if ( $counts['created'] && null !== $only ) {
			$lines[] = PostRoles::versions_sentence( $only, $done );
		}

		return $lines;
	}

	/**
	 * The sentence about another status for a translation that was there.
	 *
	 * @param string $edition Edition ID.
	 * @param string $status  The status it got, or on a dry run would get.
	 * @param bool   $done    Whether it got it.
	 * @return string
	 */
	public static function status_sentence( string $edition, string $status, bool $done ): string {
		return sprintf(
			$done
				/* translators: 1: Language name, such as "Dutch", 2: Name of a publication status, such as "Published". */
				? __( 'Changed the status of the %1$s translation to "%2$s".', 'sitechorus' )
				/* translators: 1: Language name, such as "Dutch", 2: Name of a publication status, such as "Published". */
				: __( 'Change the status of the %1$s translation to "%2$s".', 'sitechorus' ),
			Labels::language( $edition ),
			(string) ( get_post_status_object( $status )->label ?? $status )
		);
	}

	/**
	 * The sentence about a new post translation, by the status it got or on a
	 * dry run would get. A status other than published or draft comes from
	 * the original (`InheritedStatus::capped()`), so the sentence names it
	 * with WordPress's label.
	 *
	 * @param int         $source_id Source post ID.
	 * @param string      $edition   Edition ID.
	 * @param string|null $status    Status it got, or on a dry run would get.
	 * @param bool        $done      Whether it was created.
	 * @return string
	 */
	private static function created_sentence( int $source_id, string $edition, ?string $status, bool $done ): string {
		$language = Labels::language( $edition );
		$original = Labels::title( ObjectRef::post( $source_id ) );

		if ( 'publish' === $status ) {
			return $done
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"". */
				? sprintf( __( 'Created a published %1$s translation of %2$s.', 'sitechorus' ), $language, $original )
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"". */
				: sprintf( __( 'Create a published %1$s translation of %2$s.', 'sitechorus' ), $language, $original );
		}

		$label = null === $status || 'draft' === $status ? null : get_post_status_object( $status );

		if ( ! $label instanceof \stdClass ) {
			return $done
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"". */
				? sprintf( __( 'Created a %1$s draft of %2$s and linked it as its translation.', 'sitechorus' ), $language, $original )
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"". */
				: sprintf( __( 'Create a %1$s draft of %2$s and link it as its translation.', 'sitechorus' ), $language, $original );
		}

		return sprintf(
			$done
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"", 3: Name of a publication status, such as "Private". */
				? __( 'Created a %1$s translation of %2$s and linked it as its translation. Its status is "%3$s", like its original.', 'sitechorus' )
				/* translators: 1: Language name, such as "Dutch", 2: Title of the original in quotes, such as ""Contact"", 3: Name of a publication status, such as "Private". */
				: __( 'Create a %1$s translation of %2$s and link it as its translation. Its status will be "%3$s", like its original.', 'sitechorus' ),
			$language,
			$original,
			is_string( $label->label ?? null ) ? $label->label : (string) $status
		);
	}

	/**
	 * The sentence about a new term translation.
	 *
	 * @param int    $source_id Source term ID.
	 * @param string $edition   Edition ID.
	 * @param bool   $done      Whether it was created.
	 * @return string
	 */
	private static function created_term_sentence( int $source_id, string $edition, bool $done ): string {
		return $done
			/* translators: 1: Language name, such as "German", 2: The original term, such as "the category "Garden"". */
			? sprintf( __( 'Created a %1$s translation of %2$s and linked it.', 'sitechorus' ), Labels::language( $edition ), Labels::object( ObjectRef::term( $source_id ) ) )
			/* translators: 1: Language name, such as "German", 2: The original term, such as "the category "Garden"". */
			: sprintf( __( 'Create a %1$s translation of %2$s and link it.', 'sitechorus' ), Labels::language( $edition ), Labels::object( ObjectRef::term( $source_id ) ) );
	}

	/**
	 * The sentence for a dry run of settling a decision.
	 *
	 * @param string    $resolution  Resolution.
	 * @param PartState $part        Decided part.
	 * @param string    $translation The translation, such as "the German translation of "About"".
	 * @return string
	 */
	private static function resolution_sentence( string $resolution, PartState $part, string $translation ): string {
		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision;

		return match ( true ) {
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::KEEP === $resolution && $removed => sprintf( __( 'Keep this part in %s as the translation\'s own text, although the original no longer has it.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::KEEP === $resolution => sprintf( __( 'Keep the text of this part in %s as it is and accept the original\'s new version.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::TEXT === $resolution => sprintf( __( 'Save the text sent for this part in %s as the person\'s own text.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			default => sprintf( __( 'Remove this part from %s, as the original no longer has it.', 'sitechorus' ), $translation ),
		};
	}

	/**
	 * The sentence for a settled decision.
	 *
	 * @param string    $resolution  Resolution.
	 * @param PartState $part        Decided part.
	 * @param string    $translation The translation, such as "the German translation of "About"".
	 * @return string
	 */
	private static function resolved_sentence( string $resolution, PartState $part, string $translation ): string {
		$removed = PartState::DECISION_REMOVED_IN_ORIGINAL === $part->decision;

		return match ( true ) {
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::KEEP === $resolution && $removed => sprintf( __( 'Kept this part in %s as the translation\'s own text.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::KEEP === $resolution => sprintf( __( 'Kept the text of this part in %s as it is and accepted the original\'s new version.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			Conflicts::TEXT === $resolution => sprintf( __( 'Saved the text sent for this part in %s as the person\'s own text.', 'sitechorus' ), $translation ),
			/* translators: %s: The translation, such as "the German translation of "About"". */
			default => sprintf( __( 'Removed this part from %s, as the original no longer has it.', 'sitechorus' ), $translation ),
		};
	}

	/**
	 * A skipped part as the response lists it.
	 *
	 * @param array<string,mixed> $entry Skipped part.
	 * @return array<string,mixed>
	 */
	public static function skipped_entry( array $entry ): array {
		return array(
			'key'     => (string) ( $entry['key'] ?? '' ),
			'code'    => (string) ( $entry['code'] ?? 'sitechorus_segment_locked' ),
			'message' => (string) ( $entry['message'] ?? '' ),
			'text'    => $entry['text'] ?? null,
		);
	}

	/**
	 * A rejected part as the response lists it: key, code and message, with
	 * the details (such as `current_hash` or `problems`) beside them.
	 *
	 * @param array<string,mixed> $entry Rejected part.
	 * @return array<string,mixed>
	 */
	public static function rejected_entry( array $entry ): array {
		$details = is_array( $entry['details'] ?? null ) ? $entry['details'] : array();
		unset( $details['key'], $details['next_step'] );

		return array(
			'key'     => (string) ( $entry['key'] ?? '' ),
			'code'    => (string) ( $entry['code'] ?? '' ),
			'message' => (string) ( $entry['message'] ?? '' ),
		) + $details;
	}
}
