<?php
/**
 * Runs translation runs in the background.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use ActionScheduler;
use ActionScheduler_Abstract_Schedule;
use ActionScheduler_Action;
use ActionScheduler_Store;
use Closure;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Content\WaitingTerms;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaParts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\RequestLocale;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\RemoteJob;
use SiteChorus\Sources\RemoteJobSource;
use SiteChorus\Sources\RemoteRequests;
use SiteChorus\Sources\Source;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobRequestsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\StringParts;
use SiteChorus\Strings\StringsService;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Applier;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\InstructionsFingerprint;
use SiteChorus\Sync\LostHtml;
use SiteChorus\Sync\Placeholders;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\SourceMarkup;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncHooks;
use SiteChorus\Sync\TermParts;
use Throwable;
use WP_Post;
use WP_Term;

/**
 * Works through a run on Action Scheduler (hook `sitechorus_run_job`,
 * group `sitechorus`), as the person who started it: each item checks
 * their rights again before it changes anything, and an item they lost
 * the right to fails with `sitechorus_forbidden`.
 *
 * Each action stops starting new items or chunks after about 20 seconds
 * and schedules the next action; a chunk already sent runs until its
 * answer or its 60-second timeout. Per item:
 *
 * 1. plan with the sync engine (the update rule "Only mark as outdated"
 *    stops here); an item that now needs more than its reserved share
 *    fails with `sitechorus_estimate_changed` and spends nothing;
 * 2. mark each chunk `dispatching` (its amount counts as spent), call the
 *    source, store the received texts and mark the chunk `received`;
 * 3. apply through the sync engine, which takes the lock and rechecks both
 *    posts; the baseline or pending update it writes carries the item as
 *    its receipt. A concurrent edit fails the item instead of overwriting;
 *    the received texts stay, so a later run reuses them without paying;
 * 4. record the result.
 *
 * What a run spent is never added to: right after the write a change of
 * it belongs to (a chunk stored or taken back, a request stored, submitted,
 * refused or settled) and at the start of every action it is counted again
 * from its items' chunks and its requests (`JobsTable::recount_spent()`),
 * so an action that stops between two writes counts nothing twice.
 *
 * An update never writes into a translation that is more public than its
 * original (`InheritedStatus::why_more_public()`): the item is checked again
 * once its translation is found, before anything is planned, reused, sent
 * or handed to a remote request, and ends `skipped` with
 * `sitechorus_original_not_public`, as does a refusal of the write itself.
 *
 * Only uncharged rate limits and "service unavailable" answers are retried,
 * with backoff and at most three attempts; an unclear outcome is never
 * resubmitted. After a crash, an item found running is settled by its
 * evidence: a receipt means done, a chunk caught dispatching fails as
 * unclear, received texts are applied after planning again, and an item
 * that never dispatched runs normally.
 *
 * A source that translates whole requests at its provider
 * (`Sources\RemoteJobSource`, such as UnSpar) splits an item's work into
 * "send" and "apply". When no request of the run is in flight, the next
 * request of the stored estimate is built from its waiting items (each
 * planned as above; an item with nothing left to send finishes at once),
 * stored in `sitechorus_job_requests` as `dispatching` with its body and
 * `Idempotency-Key`, its credits counted as the run's spent amount, and
 * submitted: with the stored `estimate_id` while it is valid and the
 * batches are the ones estimated, else with a fresh estimate of exactly
 * these batches when it costs no more than the request's share of the
 * confirmed estimate (otherwise the items fail with
 * `sitechorus_estimate_changed` and nothing is reserved). Its items wait
 * `running` with their chunk `submitted`. The run's action is then
 * scheduled for the request's next poll (`PollSchedule`); each poll reads
 * the provider's job once, stores the results of every newly complete
 * batch on its item (checked with `Placeholders::check()`) and applies the
 * items through the same paths as every source, within the action's
 * budget. Once the job settled, the run's spent amount for the request
 * becomes what was charged, the account facts are read again and the
 * stored body is deleted. Requests run one after the other; a run ends
 * when all its items and requests have ended.
 *
 * Recovery for such requests: a request found `dispatching` (the process
 * died while submitting, or the answer was lost) is sent again with the
 * same body and the same `Idempotency-Key`, once; the provider returns the
 * original job when the first submission arrived and never reserves
 * twice. When that resend is refused or the replay window (a day) has
 * passed, its items fail with `sitechorus_outcome_unclear` and the credits
 * stay counted. A request found `submitted` is polled. Items waiting for a
 * request are left alone by the recovery of items: they count no attempt
 * and are never planned again until their request settles. After a day
 * without progress the provider's job is cancelled, what finished is
 * applied and the rest fails with `sitechorus_source_failed`.
 *
 * A run whose source is down pauses once instead of failing item after item
 * (`RunPause`, stored with the run): when the source could translate
 * nothing of an item because it was unavailable, at no charge, the item
 * goes back to `waiting` and nothing more is sent before the next try,
 * whichever action asks. A try is the run's ordinary next call: one request
 * of a remote job source, or one item with a single attempt. Anything
 * translated ends the pause; the same failure again makes it longer; after
 * a day the waiting items fail with `sitechorus_source_failed`. A request
 * already at the provider is still read to its end, so what it translated
 * is applied. An unclear or charged outcome never pauses a run.
 *
 * Term items (create only) send the term's parts the same way and create
 * the translation with `TermParts::apply_parts()`, which stores the item ID
 * in the new term's meta as its receipt (`TermCopier::find_by_receipt()`).
 * Items run in stages (`JobItem::stage()`): terms by depth, then posts. No
 * item starts while an item of an earlier stage of the run is waiting
 * (also for its retry time) or running; the action then waits until that
 * item may run. A term that failed or was cancelled blocks nothing: its
 * children are created at the top level and posts leave it off, and the
 * item's note says so.
 */
final class Runner {

	public const HOOK = 'sitechorus_run_job';

	/**
	 * Seconds after which an action starts no new item or chunk.
	 */
	public const BUDGET = 20;

	/**
	 * Most attempts of an item, the first included.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Seconds to wait before the second and the third attempt.
	 */
	public const BACKOFF = array( 10, 60 );

	/**
	 * Most seconds an action waits itself for the next poll of a remote
	 * request instead of scheduling the next action.
	 */
	public const POLL_WAIT = 3;

	/**
	 * The code of a part WordPress removed HTML from when it saved a new
	 * translation (`Sync::create_from_parts()`).
	 */
	public const HTML_REMOVED = 'sitechorus_html_removed';

	/**
	 * Jobs.
	 *
	 * @var JobsTable
	 */
	private JobsTable $jobs;

	/**
	 * Job items.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Sources.
	 *
	 * @var Registry
	 */
	private Registry $sources;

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
	 * The clock, in seconds.
	 *
	 * @var Closure():float
	 */
	private Closure $clock;

	/**
	 * Seconds after which an action starts nothing new.
	 *
	 * @var float
	 */
	private float $budget;

	/**
	 * Lock per run.
	 *
	 * @var NamedLock
	 */
	private NamedLock $lock;

	/**
	 * Requests to remote job sources.
	 *
	 * @var JobRequestsTable
	 */
	private JobRequestsTable $requests;

	/**
	 * While a request to a remote job source is built: the batch of each
	 * item that has parts to send, by item ID, in order. Null otherwise.
	 *
	 * @var array<string,TranslationBatch>|null
	 */
	private ?array $collector = null;

	/**
	 * Create the runner.
	 *
	 * @param JobsTable|null     $jobs    Jobs.
	 * @param JobItemsTable|null $items   Job items.
	 * @param Registry|null      $sources Sources.
	 * @param Sync|null          $sync    Sync services.
	 * @param Closure|null       $clock   The clock in seconds, for tests.
	 * @param float|null         $budget  Seconds per action, for tests.
	 * @phpstan-param (Closure():float)|null $clock
	 */
	public function __construct( ?JobsTable $jobs = null, ?JobItemsTable $items = null, ?Registry $sources = null, ?Sync $sync = null, ?Closure $clock = null, ?float $budget = null ) {
		$this->jobs     = $jobs ?? new JobsTable();
		$this->items    = $items ?? new JobItemsTable();
		$this->sources  = $sources ?? new Registry();
		$this->sync     = $sync ?? new Sync();
		$this->policy   = new Policy();
		$this->clock    = $clock ?? static fn (): float => microtime( true );
		$this->budget   = $budget ?? (float) self::BUDGET;
		$this->lock     = new NamedLock( 'job', 0 );
		$this->requests = new JobRequestsTable();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 1 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 10, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'resume_failed_action' ), 10, 1 );
		add_action( 'action_scheduler_unexpected_shutdown', array( self::class, 'resume_failed_action' ), 10, 1 );
		add_action( 'action_scheduler_failed_action', array( self::class, 'resume_failed_action' ), 10, 1 );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $job_id Run ID.
	 */
	public static function run_scheduled( mixed $job_id ): void {
		if ( is_string( $job_id ) && '' !== $job_id ) {
			( new self() )->run( $job_id );
		}
	}

	/**
	 * Schedule the next action of a run. Waits for Action Scheduler when it
	 * is not ready on this site yet (the hourly upkeep schedules it then);
	 * nothing runs inline.
	 *
	 * @param string $job_id Run ID.
	 * @param int    $delay  Seconds to wait.
	 * @param bool   $unique Whether to skip it when one is already waiting.
	 */
	public static function schedule( string $job_id, int $delay = 0, bool $unique = true ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		if ( $unique && false !== as_next_scheduled_action( self::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP ) ) {
			return;
		}

		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP );
		}
	}

	/**
	 * Hourly upkeep: drop estimates that expired a day ago, and give every
	 * queued or running run without a waiting action a new one, for example
	 * after its action was lost.
	 */
	public static function upkeep(): void {
		$jobs  = new JobsTable();
		$items = new JobItemsTable();

		foreach ( $jobs->expired_estimates( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) as $job_id ) {
			$items->delete_for_job( $job_id );
			$jobs->delete( $job_id );
		}

		foreach ( $jobs->active_ids() as $job_id ) {
			self::schedule( $job_id );
		}
	}

	/**
	 * When an action of a run failed (a fatal error, a timeout), schedule
	 * the next one in a minute; it settles the interrupted item by its
	 * evidence.
	 *
	 * @param mixed $action_id Action Scheduler action ID.
	 */
	public static function resume_failed_action( mixed $action_id ): void {
		if ( ! is_numeric( $action_id ) || ! class_exists( ActionScheduler::class, false ) ) {
			return;
		}

		try {
			$action = ActionScheduler::store()->fetch_action( (string) $action_id );
		} catch ( Throwable $error ) {
			unset( $error );
			return;
		}

		$args = $action->get_args();

		if ( self::HOOK === $action->get_hook() && is_string( $args[0] ?? null ) ) {
			self::schedule( $args[0], MINUTE_IN_SECONDS, false );
		}
	}

	/**
	 * Work on a run for one action. A run is background work: whether
	 * WP-Cron, WP-CLI or Action Scheduler's asynchronous request without a
	 * logged-in user carries the action, it sees hidden editions, so the
	 * translations it makes in a hidden one get their terms
	 * (`RequestContext::in_background()`).
	 *
	 * @param string $job_id Run ID.
	 */
	public function run( string $job_id ): void {
		// Another action already works on this run.
		if ( ! $this->lock->acquire( $job_id ) ) {
			return;
		}

		try {
			RequestContext::in_background( fn () => $this->work( $job_id ) );
		} finally {
			$this->lock->release( $job_id );
		}
	}

	/**
	 * End a run: every item is final. Its unused reservation is released
	 * (what it dispatched stays counted) and the activity log records the
	 * counts.
	 *
	 * @param Job $job Run.
	 */
	public function finish( Job $job ): void {
		$fresh  = $this->jobs->find( $job->id ) ?? $job;
		$counts = $this->items->counts( $fresh->id );
		$total  = array_sum( $counts );
		$failed = $counts[ JobItem::FAILED ];

		if ( $fresh->cancel_requested ) {
			$status = Job::CANCELLED;
		} elseif ( $total > 0 && $failed === $total ) {
			$status = Job::FAILED;
		} else {
			$status = Job::DONE;
		}

		$columns = array( 'finished_at' => gmdate( 'Y-m-d H:i:s' ) );

		if ( $this->jobs->can_pause() ) {
			$columns['paused'] = null;
		}

		if ( null === $fresh->started_at ) {
			$columns['started_at'] = $columns['finished_at'];
		}

		if ( ! $this->jobs->transition( $fresh->id, false, $status, $columns ) ) {
			return;
		}

		$this->compile_strings( $fresh );

		// A page whose original changed while the run worked on it gets its automatic update next, and what an automatic run got no answer for is tried once more.
		if ( $failed > 0 ) {
			$items = $this->items->for_job( $fresh->id );

			( new AutoUpdates() )->requeue_failed( $fresh, $items );
			( new AutoTranslations() )->requeue_failed( $fresh, $items );
		}

		$done     = $counts[ JobItem::DONE ] + $counts[ JobItem::KEPT_FOR_DECISION ] + $counts[ JobItem::PENDING_UPDATE ];
		$view     = new JobView( null, $this->sources, null, $this->items );
		$left     = $total - $done - $failed;
		$activity = new ActivityLog();

		// A run that finished says per language what it did; a stopped run keeps its own line.
		if ( Job::CANCELLED !== $status ) {
			$ended = $this->jobs->find( $fresh->id ) ?? $fresh;

			foreach ( ( new RunActivity( null, $this->sources, $view ) )->lines( $ended, $this->items->for_job( $fresh->id ), $status ) as $line ) {
				$activity->record( $fresh->initiator(), 'run_finished', $line['message'], null, $line['edition'], '', $line['details'] );
			}

			return;
		}

		$activity->record(
			$fresh->initiator(),
			'run_cancelled',
			sprintf(
				/* translators: 1: Run title, such as "12 posts into German with WordPress AI", 2: Items done, such as "3 done", 3: Items failed, such as "1 failed", 4: Items left out, such as "0 left out". */
				__( 'Finished a run: %1$s. %2$s, %3$s, %4$s.', 'sitechorus' ),
				$view->title( $fresh, $total ),
				/* translators: %s: Number of items done. */
				sprintf( _n( '%s done', '%s done', $done, 'sitechorus' ), number_format_i18n( $done ) ),
				/* translators: %s: Number of items that failed. */
				sprintf( _n( '%s failed', '%s failed', $failed, 'sitechorus' ), number_format_i18n( $failed ) ),
				/* translators: %s: Number of items left out. */
				sprintf( _n( '%s left out', '%s left out', $left, 'sitechorus' ), number_format_i18n( $left ) )
			),
			null,
			implode( ',', $fresh->editions ),
			'',
			array(
				'job'      => $fresh->id,
				'status'   => $status,
				'counts'   => array_filter( $counts ),
				'reserved' => $fresh->reserved,
				'spent'    => $fresh->spent,
			)
		);
	}

	/**
	 * Work on a run while the budget lasts.
	 *
	 * @param string $job_id Run ID.
	 */
	private function work( string $job_id ): void {
		$job = $this->jobs->find( $job_id );

		if ( null === $job || ! in_array( $job->status, Job::ACTIVE, true ) ) {
			return;
		}

		if ( Job::QUEUED === $job->status ) {
			$this->jobs->transition( $job->id, true, Job::RUNNING, array( 'started_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}

		$source = $this->sources->find( $job->source );

		$this->recover( $job, $source );

		if ( $source instanceof RemoteJobSource ) {
			$this->work_remote( $job_id, $source );
			return;
		}

		$start   = ( $this->clock )();
		$started = false;

		while ( true ) {
			$job = $this->jobs->find( $job_id );

			if ( null === $job ) {
				return;
			}

			if ( $job->cancel_requested ) {
				$this->items->cancel_waiting( $job->id );
			}

			$held = self::held_back( $job );

			if ( $held > 0 ) {
				// Paused while the source is down: nothing is sent before the next try, whichever action asks.
				self::schedule_next( $job->id, $held );
				return;
			}

			$waiting = $this->items->with_status( $job->id, JobItem::WAITING );
			$stage   = self::first_stage( array_merge( $waiting, $this->items->with_status( $job->id, JobItem::RUNNING ) ) );
			$now     = gmdate( 'Y-m-d H:i:s' );
			$next    = null;
			$later   = null;

			foreach ( $waiting as $item ) {
				// An earlier stage that is not finished, even an item waiting for its retry time, holds this one back.
				if ( $item->stage() > $stage ) {
					continue;
				}

				if ( null === $item->not_before || $item->not_before <= $now ) {
					$next = $item;
					break;
				}

				$later = null === $later || $item->not_before < $later ? $item->not_before : $later;
			}

			if ( null === $next ) {
				if ( null !== $later ) {
					self::schedule( $job->id, max( 1, (int) strtotime( $later . ' UTC' ) - time() ), false );
					return;
				}

				if ( array() !== $waiting ) {
					// Held back by an item another action still runs.
					self::schedule( $job->id, self::BACKOFF[0], false );
					return;
				}

				$this->finish( $job );
				return;
			}

			// Every action works on at least one item, so a run always moves on.
			if ( $started && ( $this->clock )() - $start >= $this->budget ) {
				self::schedule( $job->id, 0, false );
				return;
			}

			$started = true;

			if ( null === $source ) {
				$this->fail( $next, 'sitechorus_source_not_found', __( 'The translation source of this run is no longer installed.', 'sitechorus' ) );
				continue;
			}

			if ( ! $this->process( $job, $source, $next, $start ) ) {
				// The budget ran out between chunks; the item continues in the next action.
				self::schedule( $job->id, 0, false );
				return;
			}
		}//end while
	}

	/**
	 * Settle the items an interrupted action left running, by their
	 * evidence, after counting what the run spent again from its items and
	 * requests: a number an action left wrong when it stopped between two
	 * writes is right again as soon as the run moves on.
	 *
	 * @param Job         $job    Run.
	 * @param Source|null $source Source.
	 */
	private function recover( Job $job, ?Source $source ): void {
		$this->jobs->recount_spent( $job->id );

		$receipts = new BaselinesTable();
		// Items waiting for a request to a remote source are settled by that request, never here.
		$running = array_values( array_filter( $this->items->with_status( $job->id, JobItem::RUNNING ), static fn ( JobItem $item ): bool => '' === $item->waiting_request() ) );

		if ( array() !== $running ) {
			$this->jobs->update( $job->id, array( 'attempts' => $job->attempts + 1 ) );
		}

		foreach ( $running as $item ) {
			if ( $item->is_term() ) {
				$created = $this->created_term( $item );

				if ( null !== $created ) {
					$this->items->update(
						$item->id,
						array(
							'status'      => JobItem::DONE,
							'target_post' => $created,
							'received'    => array(),
							'note'        => __( 'Created before the run was interrupted.', 'sitechorus' ),
						)
					);
					continue;
				}
			} elseif ( ! $item->is_string() && ! $item->is_media() && $receipts->has_receipt( $item->id ) ) {
				$this->items->update(
					$item->id,
					array(
						'status'   => JobItem::DONE,
						'received' => array(),
						'note'     => __( 'Applied before the run was interrupted.', 'sitechorus' ),
					)
				);
				continue;
			}//end if

			if ( $item->has_dispatching_chunk() ) {
				$this->fail_unclear( $item );
				continue;
			}

			if ( $item->attempts >= self::MAX_ATTEMPTS || null === $source ) {
				$this->fail( $item, 'sitechorus_run_interrupted', __( 'The run was interrupted while working on this item several times, so it was stopped. Nothing was sent twice.', 'sitechorus' ) );
				continue;
			}

			// Received texts are applied after planning again; an item that never dispatched runs normally.
			$this->items->update( $item->id, array( 'status' => JobItem::WAITING ) );
		}//end foreach
	}

	/**
	 * Work on one item.
	 *
	 * @param Job     $job    Run.
	 * @param Source  $source Source.
	 * @param JobItem $item   Item.
	 * @param float   $start  When this action started.
	 * @return bool False when the budget ran out between chunks.
	 */
	private function process( Job $job, Source $source, JobItem $item, float $start ): bool {
		$actor = $job->initiator();

		$this->items->update(
			$item->id,
			array(
				'status'     => JobItem::RUNNING,
				'attempts'   => $item->attempts + 1,
				'not_before' => null,
			)
		);
		$item = $this->items->find( $item->id ) ?? $item;

		try {
			// The run's own lines say what it did per language, so its items write none of their own.
			return ActivityLog::for_run_item(
				function () use ( $job, $source, $actor, $item, $start ): bool {
					if ( $item->is_string() ) {
						return $this->translate_string( $job, $source, $actor, $item, $start );
					}

					if ( $item->is_media() ) {
						return $this->translate_media( $job, $source, $actor, $item, $start );
					}

					if ( ManualSource::ID === $source->id() && JobItem::ACTION_UPDATE !== $item->action ) {
						if ( $item->is_term() ) {
							$this->copy_term_by_hand( $actor, $item );
						} else {
							$this->copy_by_hand( $actor, $item );
						}

						return true;
					}

					return $item->is_term()
						? $this->translate_term( $job, $source, $actor, $item, $start )
						: $this->translate( $job, $source, $actor, $item, $start );
				}
			);
		} catch ( ServiceError $error ) {
			if ( InheritedStatus::NOT_PUBLIC === $error->error_code ) {
				// Not a failure: the translation keeps its text and stays outdated, and the item says why.
				$this->skip_with( $item, $error );
				return true;
			}

			$this->fail_with( $item, $error );
			return true;
		}//end try
	}

	/**
	 * By hand: copy a missing translation as a draft, which writes its
	 * baseline with the item as receipt.
	 *
	 * @param Actor   $actor Who runs it.
	 * @param JobItem $item  Item.
	 * @throws ServiceError When the copy is refused.
	 */
	private function copy_by_hand( Actor $actor, JobItem $item ): void {
		$member = $this->sync->member_for_creation( $item->source_post, $item->edition );

		// A version in the trash does not count: the copy takes its place.
		if ( null !== $member && ! TrashedVersions::in_trash( $member ) ) {
			$this->changed_meanwhile();
		}

		$only = PostRoles::only_in( ObjectRef::post( $item->source_post ) );
		$copy = ( new PostCopier() )->copy( $actor, $item->source_post, $item->edition, 'draft', false, true, $item->id );
		$note = $this->left_off_sentence( $copy['terms']['left_off'], $item->edition );

		if ( null !== $copy['unlinked_id'] ) {
			$note .= ' ' . TrashedVersions::replaced_note( $item->edition, (string) get_post_type( $item->source_post ) );
		}

		$note .= self::versions_sentence( $only );
		$this->items->update( $item->id, array( 'target_post' => (int) $copy['post_id'] ) );

		if ( null !== $copy['html_removed'] ) {
			// The copy is there, but someone else has to put in what WordPress took from it.
			$context = self::removed_context( array( array( 'details' => array( 'filtered' => true ) + $copy['html_removed'] ) ), $item->edition, $actor );
			$details = array(
				'parts'    => array(),
				'tags'     => $context['tags'],
				'filtered' => true,
				'removed'  => 0,
				'locale'   => determine_locale(),
			);

			$this->fail( $item, self::HTML_REMOVED, self::html_removed_sentence( 0, $context ) . $note, $details );
			return;
		}

		$this->items->update(
			$item->id,
			array(
				'status' => JobItem::DONE,
				'note'   => __( 'Copied as a draft. Translate it in the editor.', 'sitechorus' ) . $note,
			)
		);
	}

	/**
	 * By hand: copy a missing term translation with the original's texts,
	 * linked with the item as its receipt.
	 *
	 * @param Actor   $actor Who runs it.
	 * @param JobItem $item  Item.
	 * @throws ServiceError When the copy is refused.
	 */
	private function copy_term_by_hand( Actor $actor, JobItem $item ): void {
		if ( null !== ( new TermParts() )->member_for( $item->source_post, $item->edition ) ) {
			$this->changed_meanwhile();
		}

		$copy = ( new TermCopier() )->create( $actor, $item->source_post, $item->edition, array(), GroupMeta::ORIGIN_HUMAN, false, $item->id );
		$note = __( 'Copied with the original\'s texts. Translate it in WordPress.', 'sitechorus' );

		if ( $copy['parent']['missing_translation'] ) {
			$note .= $this->parent_sentence( $copy['taxonomy'], $item->edition );
		}

		$note .= self::waiting_sentence( $copy['waiting_posts'], $item->edition );

		$this->items->update(
			$item->id,
			array(
				'status'      => JobItem::DONE,
				'target_post' => (int) $copy['term_id'],
				'note'        => $note,
			)
		);
	}

	/**
	 * Translate one item with a source.
	 *
	 * @param Job     $job    Run.
	 * @param Source  $source Source.
	 * @param Actor   $actor  Who runs it.
	 * @param JobItem $item   Item.
	 * @param float   $start  When this action started.
	 * @return bool False when the budget ran out between chunks.
	 * @throws ServiceError When planning or applying is refused.
	 */
	private function translate( Job $job, Source $source, Actor $actor, JobItem $item, float $start ): bool {
		$post = get_post( $item->source_post );

		if ( ! $post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The post no longer exists.', 'sitechorus' ), array( 'post' => $item->source_post ) );
			throw $refusal;
		}

		$plan   = null;
		$update = null;
		$member = $this->sync->member_for_creation( $item->source_post, $item->edition );

		if ( JobItem::ACTION_CREATE === $item->action ) {
			if ( null !== $member ) {
				if ( ! TrashedVersions::in_trash( $member ) ) {
					$this->changed_meanwhile();
				}

				// A version in the trash does not count: the new translation takes its place. Whether the person may do that is checked before anything is sent.
				$this->policy->require_replace_trashed( $actor, $member->ref, $item->edition );
				$member = null;
			}

			$this->policy->require_copy( $actor, $post->ID, $post->post_type, 'publish' === $job->creation_status );
			$segmented = ( new PostSegmenter() )->segment( $post, true );
			$needed    = $segmented->segments();
		} else {
			if ( null === $member ) {
				$this->changed_meanwhile();
			}

			if ( TrashedVersions::adapted_in_trash( $member ) ) {
				// An adapted version in the trash is still the person's: nothing is planned, sent or written, also for a decided part, and texts that arrived for it are not kept.
				$this->leave_adapted( $item );
				return true;
			}

			if ( TrashedVersions::in_trash( $member ) ) {
				$this->leave_in_trash( $item, $post );
				return true;
			}

			$target      = $member->ref->id;
			$translation = get_post( $target );

			if ( $translation instanceof WP_Post ) {
				// The original may have stopped being public since the run was planned: nothing is planned, sent or written then.
				InheritedStatus::require_not_more_public( $translation, $post );
			}

			$plan = Job::OPERATION_TAKE === $job->operation
				? ( new Conflicts( $this->sync ) )->plan_take( $actor, $target, $job->part_key )
				: $this->sync->plan_update( $actor, $target, true, $job->operation );

			if ( $plan->adapted ) {
				$this->leave_adapted( $item );
				return true;
			}

			if ( $plan->left_outdated ) {
				$this->items->update(
					$item->id,
					array(
						'status' => JobItem::LEFT_OUTDATED,
						'note'   => $job->is_again() ? ItemPlanner::left_outdated_again( $item->edition ) : __( 'This language only marks updates as outdated, so nothing was sent.', 'sitechorus' ),
					)
				);
				return true;
			}

			$segmented = $this->sync->tracking()->snapshot( $post );
			$needed    = array_values( array_filter( array_map( static fn ( string $key ): ?Segment => $segmented->segment( $key ), $plan->translate ) ) );

			if ( ManualSource::ID === $source->id() && array() !== $needed ) {
				// The original got a new text after the run was planned.
				$this->items->update(
					$item->id,
					array(
						'status' => JobItem::LEFT_OUTDATED,
						'note'   => ItemPlanner::by_hand(),
					)
				);
				return true;
			}

			$record = Job::OPERATION_TAKE === $job->operation || $job->is_again() ? null : $this->sync->tracking()->record( $target );
			// An update sends the translation's current text of each part with it, as its estimate did; translating again asks for a fresh translation.
			$update = null === $record ? null : $this->sync->tracking()->state( $record, $segmented );
		}//end if

		$planner  = ( new ItemPlanner( $this->sync ) )->at_quality( self::quality( $job, $source ) );
		$received = $planner->reusable( $job->source, $item->source_post, $item->edition, $needed, $item->received, ObjectRef::POST, $job->operation, $job->retried(), null === $member ? 0 : $member->ref->id );
		$answered = self::answered_unusably( $item, $needed );
		$to_send  = array_values( array_filter( $needed, static fn ( Segment $segment ): bool => ! isset( $received[ $segment->key ] ) && ! isset( $answered[ $segment->key ] ) ) );
		$batch    = $planner->batch( $post, $segmented, $item->edition, $to_send, $update );
		$columns  = array(
			'received'    => $received,
			'target_post' => null === $member ? 0 : $member->ref->id,
			'plan'        => null === $plan ? array() : $plan->to_array(),
		);

		if ( $source instanceof RemoteJobSource ) {
			$remote = $this->hand_off( $source, $item, $batch, $answered );
			$this->items->update( $item->id, $columns );

			if ( null === $remote ) {
				return true;
			}

			$answers = SourceMarkup::answers( $received, $segmented->segments() );
			$this->apply( $job, $actor, $item, $post, $segmented, $plan, $answers['texts'], array_merge( $remote['rejected'], $answers['refused'] ), $received );

			return $this->stopped_parts( $item, $remote['stopped'] );
		}

		if ( $this->over_share( $job, $source, $item, $batch ) ) {
			return true;
		}

		$this->items->update( $item->id, $columns );

		$rejected = $this->send_all( $job, $source, $item, $batch, $start, $received, array_values( $answered ) );

		if ( ! is_array( $rejected ) ) {
			return $rejected;
		}

		$answers = SourceMarkup::answers( $received, $segmented->segments() );

		return $this->apply( $job, $actor, $item, $post, $segmented, $plan, $answers['texts'], array_merge( $rejected, $answers['refused'] ), $received );
	}

	/**
	 * Translate one term item with a source: send its parts (name, slug,
	 * description), then create the translation from them with the item as
	 * its receipt.
	 *
	 * @param Job     $job    Run.
	 * @param Source  $source Source.
	 * @param Actor   $actor  Who runs it.
	 * @param JobItem $item   Item.
	 * @param float   $start  When this action started.
	 * @return bool False when the budget ran out between chunks.
	 * @throws ServiceError When the term is gone, already translated, or may not be copied.
	 */
	private function translate_term( Job $job, Source $source, Actor $actor, JobItem $item, float $start ): bool {
		$term = get_term( $item->source_post );

		if ( ! $term instanceof WP_Term ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The term no longer exists.', 'sitechorus' ), ObjectRef::term( $item->source_post )->to_array() );
			throw $refusal;
		}

		$parts = new TermParts();

		if ( null !== $parts->member_for( $item->source_post, $item->edition ) ) {
			$this->changed_meanwhile();
		}

		$this->policy->require_copy_term( $actor, $item->source_post, $term->taxonomy );

		$segmented = $parts->segment( $term, true );
		$needed    = $segmented->segments();
		$planner   = ( new ItemPlanner( $this->sync ) )->at_quality( self::quality( $job, $source ) );
		$received  = $planner->reusable( $job->source, $item->source_post, $item->edition, $needed, $item->received, ObjectRef::TERM );
		$answered  = self::answered_unusably( $item, $needed );
		$to_send   = array_values( array_filter( $needed, static fn ( Segment $segment ): bool => ! isset( $received[ $segment->key ] ) && ! isset( $answered[ $segment->key ] ) ) );
		$batch     = $planner->term_batch( $term, $item->edition, $to_send );

		if ( $source instanceof RemoteJobSource ) {
			$remote = $this->hand_off( $source, $item, $batch, $answered );
			$this->items->update( $item->id, array( 'received' => $received ) );

			if ( null === $remote ) {
				return true;
			}

			$this->apply_term( $job, $actor, $item, $term, $segmented, $received, $remote['rejected'] );

			return $this->stopped_parts( $item, $remote['stopped'] );
		}

		if ( $this->over_share( $job, $source, $item, $batch ) ) {
			return true;
		}

		$this->items->update( $item->id, array( 'received' => $received ) );

		$rejected = $this->send_all( $job, $source, $item, $batch, $start, $received, array_values( $answered ) );

		if ( ! is_array( $rejected ) ) {
			return $rejected;
		}

		return $this->apply_term( $job, $actor, $item, $term, $segmented, $received, $rejected );
	}

	/**
	 * Translate one theme or plugin text with a source: send its part (or
	 * one per plural form), then store the translation in the catalogue
	 * with the origin `run`. A text a person translated meanwhile is kept.
	 *
	 * @param Job     $job    Run.
	 * @param Source  $source Source.
	 * @param Actor   $actor  Who runs it.
	 * @param JobItem $item   Item.
	 * @param float   $start  When this action started.
	 * @return bool False when the budget ran out between chunks.
	 * @throws ServiceError When the text is gone or the person may not translate.
	 */
	private function translate_string( Job $job, Source $source, Actor $actor, JobItem $item, float $start ): bool {
		$strings = new StringsService();
		$entry   = $strings->string( $item->source_post );

		$this->policy->require_translate_strings( $actor );

		if ( $this->kept_by_person( $item, $entry ) ) {
			return true;
		}

		$parts    = new StringParts();
		$needed   = $parts->segments( $entry, $item->edition );
		$planner  = ( new ItemPlanner( $this->sync ) )->at_quality( self::quality( $job, $source ) );
		$received = $planner->reusable( $job->source, $item->source_post, $item->edition, $needed, $item->received, JobItem::KIND_STRING );
		$answered = self::answered_unusably( $item, $needed );
		$to_send  = array_values( array_filter( $needed, static fn ( Segment $segment ): bool => ! isset( $received[ $segment->key ] ) && ! isset( $answered[ $segment->key ] ) ) );
		$batch    = $parts->batch( $entry, $item->edition, $to_send, $strings->source_name( $entry->source_kind, $entry->source_slug ) );

		if ( $source instanceof RemoteJobSource ) {
			$remote = $this->hand_off( $source, $item, $batch, $answered );
			$this->items->update( $item->id, array( 'received' => $received ) );

			if ( null === $remote ) {
				return true;
			}

			$rejected = $remote['rejected'];
		} else {
			if ( $this->over_share( $job, $source, $item, $batch ) ) {
				return true;
			}

			$this->items->update( $item->id, array( 'received' => $received ) );

			$rejected = $this->send_all( $job, $source, $item, $batch, $start, $received, array_values( $answered ) );

			if ( ! is_array( $rejected ) ) {
				return $rejected;
			}
		}//end if

		$answers  = SourceMarkup::answers( $received, $needed );
		$rejected = array_merge( $rejected, $answers['refused'] );
		$forms    = $parts->forms( $entry, $item->edition, $answers['texts'] );

		if ( null === $forms ) {
			if ( array() !== $answers['refused'] ) {
				// A refused text is never reused: a retry asks the source again.
				$this->items->update( $item->id, array( 'received' => array_diff_key( $received, array_flip( array_column( $answers['refused'], 'key' ) ) ) ) );
			}

			$this->fail(
				$item,
				(string) ( $rejected[0]['code'] ?? 'sitechorus_invalid_answer' ),
				self::rejected_sentence( 0, max( 1, count( $rejected ) ), (string) ( $rejected[0]['code'] ?? '' ) ),
				array( 'parts' => array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ) ) + self::reason_of( $rejected[0] ?? array() )
			);
			return true;
		}

		if ( ! $strings->apply_run( $actor, $entry, $item->edition, $forms ) ) {
			$this->kept_by_person( $item, $entry );
			return true;
		}

		$this->items->update(
			$item->id,
			array(
				'status'        => JobItem::DONE,
				'parts_updated' => count( $forms ),
				'received'      => array(),
				'note'          => __( 'Translated. It shows on the site when the run ends.', 'sitechorus' ),
			)
		);

		return true;
	}

	/**
	 * Translate the texts of an image into an edition: the fields its plan
	 * names, sent as parts like a theme text's, then written only where the
	 * image has no text in that language yet (`MediaTextsService::apply_run()`),
	 * so a text someone stored in the meantime is kept and named in the
	 * note. A failed image fails alone and never changes its post.
	 *
	 * @param Job     $job    Run.
	 * @param Source  $source Source.
	 * @param Actor   $actor  Who the run is for.
	 * @param JobItem $item   Item.
	 * @param float   $start  When this action started.
	 * @return bool False when the budget ran out between chunks.
	 * @throws ServiceError When the image is gone.
	 */
	private function translate_media( Job $job, Source $source, Actor $actor, JobItem $item, float $start ): bool {
		$attachment = get_post( $item->source_post );

		if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
			$refusal = ServiceError::not_found(
				'sitechorus_object_not_found',
				/* translators: %d: Attachment ID. */
				sprintf( __( 'There is no media file with the ID %d.', 'sitechorus' ), $item->source_post ),
				ObjectRef::post( max( 1, $item->source_post ) )->to_array()
			);
			throw $refusal;
		}

		if ( ! $actor->can( 'edit_post', $attachment->ID ) ) {
			$this->items->update(
				$item->id,
				array(
					'status'   => JobItem::SKIPPED,
					'received' => array(),
					'note'     => __( 'You may not change the texts of this image.', 'sitechorus' ),
				)
			);
			return true;
		}

		$fields   = $item->media_fields();
		$parts    = new MediaParts();
		$needed   = $parts->segments( $attachment, $fields );
		$planner  = ( new ItemPlanner( $this->sync ) )->at_quality( self::quality( $job, $source ) );
		$received = $planner->reusable( $job->source, $item->source_post, $item->edition, $needed, $item->received, JobItem::KIND_MEDIA );
		$answered = self::answered_unusably( $item, $needed );
		$to_send  = array_values( array_filter( $needed, static fn ( Segment $segment ): bool => ! isset( $received[ $segment->key ] ) && ! isset( $answered[ $segment->key ] ) ) );
		$batch    = $parts->batch( $attachment, $item->edition, $to_send );

		if ( $source instanceof RemoteJobSource ) {
			$remote = $this->hand_off( $source, $item, $batch, $answered );
			$this->items->update( $item->id, array( 'received' => $received ) );

			if ( null === $remote ) {
				return true;
			}

			$rejected = $remote['rejected'];
		} else {
			if ( $this->over_share( $job, $source, $item, $batch ) ) {
				return true;
			}

			$this->items->update( $item->id, array( 'received' => $received ) );

			$rejected = $this->send_all( $job, $source, $item, $batch, $start, $received, array_values( $answered ) );

			if ( ! is_array( $rejected ) ) {
				return $rejected;
			}
		}//end if

		$answers  = SourceMarkup::answers( $received, $needed );
		$rejected = array_merge( $rejected, $answers['refused'] );
		$built    = $parts->texts( $attachment, $fields, $answers['texts'] );
		$written  = ( new MediaTextsService() )->apply_run( $actor, (int) $attachment->ID, $item->edition, $built['texts'] );
		$failed   = array_merge( $built['failed'], $written['failed'] );
		$note     = trim( self::media_sentence( $written['written'], $written['kept'] ) . ' ' . self::media_too_long( $attachment, $item->edition ) );

		if ( array() !== $failed || array() !== $built['missing'] ) {
			$first = $failed[0] ?? null;
			$code  = null === $first ? (string) ( $rejected[0]['code'] ?? 'sitechorus_invalid_answer' ) : $first['code'];
			$names = wp_sprintf_l( '%l', array_map( array( MediaTextsService::class, 'label' ), array_merge( array_column( $failed, 'field' ), $built['missing'] ) ) );

			$this->items->update(
				$item->id,
				array(
					'parts_updated' => count( $written['written'] ),
					'received'      => array(),
				)
			);
			$this->fail(
				$item,
				$code,
				/* translators: 1: Texts, such as "caption", 2: What was written, such as "Translated the alt text." */
				trim( sprintf( __( 'The %1$s could not be translated. %2$s', 'sitechorus' ), $names, $note ) ),
				array(
					'fields' => array_values( array_unique( array_merge( array_column( $failed, 'field' ), $built['missing'] ) ) ),
					'parts'  => array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ),
				) + ( null === $first ? self::reason_of( $rejected[0] ?? array() ) : array() )
			);
			return true;
		}//end if

		$this->items->update(
			$item->id,
			array(
				'status'        => JobItem::DONE,
				'parts_updated' => count( $written['written'] ),
				'received'      => array(),
				'note'          => $note,
			)
		);

		return true;
	}

	/**
	 * The note of an image item: what it translated and what someone filled
	 * in the meantime, which it kept.
	 *
	 * @param array $written Fields written.
	 * @phpstan-param list<string> $written
	 * @param array $kept    Fields filled in the meantime and kept.
	 * @phpstan-param list<string> $kept
	 * @return string
	 */
	private static function media_sentence( array $written, array $kept ): string {
		$names    = static fn ( array $fields ): string => wp_sprintf_l( '%l', array_map( array( MediaTextsService::class, 'label' ), $fields ) );
		$sentence = array() === $written
			? ''
			/* translators: %s: Texts, such as "alt text and title". */
			: sprintf( __( 'Translated the %s.', 'sitechorus' ), $names( $written ) );

		if ( array() !== $kept ) {
			/* translators: %s: Texts, such as "caption". */
			$sentence .= ' ' . sprintf( __( 'Kept the %s, which someone wrote in the meantime.', 'sitechorus' ), $names( $kept ) );
		}

		return trim( $sentence );
	}

	/**
	 * The sentences naming the image's texts that no run fills in the
	 * edition because they are too long for a translation, empty when there
	 * are none.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param string  $edition    Edition ID.
	 * @return string
	 */
	private static function media_too_long( WP_Post $attachment, string $edition ): string {
		$fields = MediaParts::too_long( $attachment, $edition );

		return array() === $fields ? '' : ItemPlanner::media_too_long( $fields );
	}

	/**
	 * Skip a text a person translated: runs never overwrite it.
	 *
	 * @param JobItem         $item   Item.
	 * @param CatalogueString $entry Text.
	 * @return bool Whether it was skipped.
	 */
	private function kept_by_person( JobItem $item, CatalogueString $entry ): bool {
		$current = ( new Catalogue() )->translation( $entry, $item->edition );

		if ( null === $current || ! $current->by_person() ) {
			return false;
		}

		$this->items->update(
			$item->id,
			array(
				'status'   => JobItem::SKIPPED,
				'received' => array(),
				'note'     => ItemPlanner::kept_by_person(),
			)
		);

		return true;
	}

	/**
	 * Write the compiled files of the texts a run translated, once at its end.
	 *
	 * @param Job $job Run.
	 */
	private function compile_strings( Job $job ): void {
		$ids = array();

		foreach ( $this->items->for_job( $job->id ) as $item ) {
			if ( $item->is_string() && JobItem::DONE === $item->status ) {
				$ids[] = $item->source_post;
			}
		}

		if ( array() !== $ids ) {
			( new StringsService() )->compile_for( $ids, $job->editions );
		}
	}

	/**
	 * Fail an item that now needs more than its share of the estimate. What
	 * it already spent counts too, so a resumed item never passes its share.
	 *
	 * @param Job              $job    Run.
	 * @param Source           $source Source.
	 * @param JobItem          $item   Item.
	 * @param TranslationBatch $batch  Parts still to send.
	 * @return bool Whether the item failed.
	 */
	private function over_share( Job $job, Source $source, JobItem $item, TranslationBatch $batch ): bool {
		$amount = $source->estimate( $batch )->amount();

		if ( ! $job->paid || $item->spent + $amount <= $item->reserved ) {
			return false;
		}

		$this->fail(
			$item,
			'sitechorus_estimate_changed',
			__( 'The original grew after the run started, so this item needs more than its share of the estimate. Nothing more was sent for it; start a new run to translate the rest.', 'sitechorus' ),
			array(
				'reserved' => $item->reserved,
				'spent'    => $item->spent,
				'needed'   => $amount,
			)
		);

		return true;
	}

	/**
	 * Send a batch chunk by chunk while the budget lasts.
	 *
	 * @param Job              $job      Run.
	 * @param Source           $source   Source.
	 * @param JobItem          $item     Item.
	 * @param TranslationBatch $batch    Parts to send.
	 * @param float            $start    When this action started.
	 * @param array            $received Received texts, extended.
	 * @phpstan-param array<string,array{hash:string,text:string,fingerprint:string,received_at:string}> $received
	 * @param array            $rejected Parts answered unusably in an earlier action: reported, never sent again.
	 * @phpstan-param list<array<string,mixed>> $rejected
	 * @return list<array<string,mixed>>|bool The parts answered unusably once every chunk was sent; false when the budget ran out between chunks (the item waits for the next action); true when the item stopped.
	 */
	private function send_all( Job $job, Source $source, JobItem $item, TranslationBatch $batch, float $start, array &$received, array $rejected ): array|bool {
		$chunks = $item->chunks;
		$sent   = false;

		foreach ( $batch->chunks( max( 1, $source->capabilities()->max_batch ), max( 1, $source->capabilities()->max_characters ) ) as $chunk ) {
			if ( $sent && ( $this->clock )() - $start >= $this->budget ) {
				// A pause for the next action is not a failed attempt.
				$this->items->update(
					$item->id,
					array(
						'status'   => JobItem::WAITING,
						'attempts' => max( 0, $item->attempts - 1 ),
					)
				);
				return false;
			}

			$outcome = $this->send( $job, $source, $item, $chunk, $chunks, $received );
			$sent    = true;

			if ( null === $outcome ) {
				return true;
			}

			$rejected = array_merge( $rejected, $outcome );
		}//end foreach

		return $rejected;
	}

	/**
	 * Create a term's translation from the received texts and record the
	 * result. The same step that links the new term stores the item ID in
	 * its meta, so a crash afterwards is settled by that receipt.
	 *
	 * @param Job           $job       Run.
	 * @param Actor         $actor     Who runs it.
	 * @param JobItem       $item      Item.
	 * @param WP_Term       $term      Source term.
	 * @param SegmentedPost $segmented The source's parts.
	 * @param array         $received  Received texts with their source hashes.
	 * @phpstan-param array<string,array{hash:string,text:string,fingerprint:string,received_at:string}> $received
	 * @param array         $rejected  Parts the source answered unusably.
	 * @phpstan-param list<array<string,mixed>> $rejected
	 * @return bool
	 */
	private function apply_term( Job $job, Actor $actor, JobItem $item, WP_Term $term, SegmentedPost $segmented, array $received, array $rejected ): bool {
		$parts    = array();
		$answers  = SourceMarkup::answers( $received, $segmented->segments() );
		$rejected = array_merge( $rejected, $answers['refused'] );

		foreach ( $segmented->segments() as $segment ) {
			if ( isset( $answers['texts'][ $segment->key ] ) ) {
				$parts[] = array(
					'key'  => $segment->key,
					'hash' => $segment->hash,
					'text' => $answers['texts'][ $segment->key ],
				);
			}
		}

		if ( array() === $parts ) {
			if ( array() !== $answers['refused'] ) {
				// A refused text is never reused: a retry asks the source again.
				$this->items->update( $item->id, array( 'received' => array_diff_key( $received, array_flip( array_column( $answers['refused'], 'key' ) ) ) ) );
			}

			// Nothing usable came back: no term is created with the original's texts instead.
			$this->fail(
				$item,
				(string) ( $rejected[0]['code'] ?? 'sitechorus_invalid_answer' ),
				self::rejected_sentence( 0, max( 1, count( $rejected ) ), (string) ( $rejected[0]['code'] ?? '' ), array( 'lost' => self::lost_in( $segmented, $rejected ) ) ),
				array( 'parts' => array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ) ) + self::reason_of( $rejected[0] ?? array() )
			);
			return true;
		}

		$result = ( new TermParts() )->apply_parts(
			$actor,
			$item->source_post,
			$item->edition,
			$parts,
			array(
				'source'           => 'machine:' . $job->source,
				'job_item'         => $item->id,
				'expect_no_member' => true,
			)
		);

		$target   = (int) ( $result['term_id'] ?? 0 );
		$applied  = count( $result['applied'] );
		$rejected = array_merge( $rejected, $result['rejected'] );
		$columns  = array(
			'target_post'   => $target,
			'parts_updated' => $applied,
			'parts_kept'    => 0,
			'received'      => array(),
		);

		if ( array() !== $rejected ) {
			$this->items->update( $item->id, $columns );
			$this->fail(
				$item,
				(string) $rejected[0]['code'],
				self::rejected_sentence( $applied, count( $rejected ), (string) $rejected[0]['code'], array( 'lost' => self::lost_in( $segmented, $rejected ) ) ),
				array( 'parts' => array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ) ) + self::reason_of( $rejected[0] )
			);
			return true;
		}

		$note    = __( 'Translated.', 'sitechorus' );
		$created = get_term( $target, $term->taxonomy );

		if ( (int) $term->parent > 0 && $created instanceof WP_Term && 0 === (int) $created->parent ) {
			$note .= $this->parent_sentence( $term->taxonomy, $item->edition );
		}

		$note .= self::waiting_sentence( $result['waiting_posts'], $item->edition );

		$this->items->update(
			$item->id,
			$columns + array(
				'status' => JobItem::DONE,
				'note'   => $note,
			)
		);

		return true;
	}

	/**
	 * The term a term item created, found by its receipt.
	 *
	 * @param JobItem $item Term item.
	 * @return int|null
	 */
	private function created_term( JobItem $item ): ?int {
		$taxonomy = $item->taxonomy();

		if ( '' === $taxonomy ) {
			$term     = get_term( $item->source_post );
			$taxonomy = $term instanceof WP_Term ? $term->taxonomy : '';
		}

		return '' === $taxonomy ? null : TermCopier::find_by_receipt( $taxonomy, $item->id );
	}

	/**
	 * The lowest stage among unfinished items.
	 *
	 * @param array $items Waiting and running items.
	 * @phpstan-param list<JobItem> $items
	 * @return int
	 */
	private static function first_stage( array $items ): int {
		$stage = JobItem::STAGE_POSTS;

		foreach ( $items as $item ) {
			$stage = min( $stage, $item->stage() );
		}

		return $stage;
	}

	/**
	 * A language's name.
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private function language( string $edition ): string {
		return ( new EditionRegistry() )->find( $edition )->name ?? $edition;
	}

	/**
	 * The sentence for a term created at the top level because its parent
	 * has no translation in the edition, with a leading space.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $edition  Edition ID.
	 * @return string
	 */
	private function parent_sentence( string $taxonomy, string $edition ): string {
		$type     = get_taxonomy( $taxonomy );
		$singular = false === $type ? __( 'term', 'sitechorus' ) : strtolower( (string) $type->labels->singular_name );

		/* translators: 1: Taxonomy name in the singular, such as "category", 2: Language name. */
		return ' ' . sprintf( __( 'Its parent %1$s has no %2$s version yet, so it was created at the top level.', 'sitechorus' ), $singular, $this->language( $edition ) );
	}

	/**
	 * The sentence for terms a new translation left off because they have
	 * no translation in the edition, with a leading space; empty when none:
	 * "Left off the categories Garden and Beds, which have no German version
	 * yet." Categories and tags are named as such; terms of other
	 * taxonomies by their names only.
	 *
	 * @param array  $left_off Terms left off, with their `taxonomy` and `name`.
	 * @phpstan-param list<array<string,mixed>> $left_off
	 * @param string $edition  Edition ID.
	 * @return string
	 */
	private function left_off_sentence( array $left_off, string $edition ): string {
		if ( array() === $left_off ) {
			return '';
		}

		$groups = array();

		foreach ( $left_off as $term ) {
			$groups[ (string) ( $term['taxonomy'] ?? '' ) ][] = wp_strip_all_tags( (string) ( $term['name'] ?? '' ) );
		}

		$phrases = array();

		foreach ( $groups as $taxonomy => $names ) {
			$list  = wp_sprintf_l( '%l', $names );
			$first = array() === $phrases;

			// The first phrase starts the sentence.
			$phrases[] = match ( $taxonomy ) {
				'category' => $first
					/* translators: %s: Names of categories, such as "Garden and Beds", at the start of a sentence. */
					? sprintf( _n( 'The category %s', 'The categories %s', count( $names ), 'sitechorus' ), $list )
					/* translators: %s: Names of categories, such as "Garden and Beds". */
					: sprintf( _n( 'the category %s', 'the categories %s', count( $names ), 'sitechorus' ), $list ),
				'post_tag' => $first
					/* translators: %s: Names of tags, such as "Garden and Beds", at the start of a sentence. */
					? sprintf( _n( 'The tag %s', 'The tags %s', count( $names ), 'sitechorus' ), $list )
					/* translators: %s: Names of tags, such as "Garden and Beds". */
					: sprintf( _n( 'the tag %s', 'the tags %s', count( $names ), 'sitechorus' ), $list ),
				default    => $list,
			};
		}

		/* translators: 1: What has no version, such as "The categories Garden and Beds", 2: Language name. */
		return ' ' . sprintf( _n( '%1$s has no %2$s version yet. The post gets it as soon as it has one.', '%1$s have no %2$s version yet. The post gets them as soon as they have one.', count( $left_off ), 'sitechorus' ), wp_sprintf_l( '%l', $phrases ), $this->language( $edition ) );
	}

	/**
	 * The sentence a term item's note ends with when its new translation
	 * was added to posts that waited for it, with a leading space; empty
	 * when there were none.
	 *
	 * @param int    $count   Posts.
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private static function waiting_sentence( int $count, string $edition ): string {
		$sentence = WaitingTerms::sentence( $count, $edition, true );

		return '' === $sentence ? '' : ' ' . $sentence;
	}

	/**
	 * Send one chunk: mark it dispatching (its amount counts as spent), call
	 * the source, store what came back and mark it received.
	 *
	 * @param Job              $job      Run.
	 * @param Source           $source   Source.
	 * @param JobItem          $item     Item.
	 * @param TranslationBatch $chunk    Chunk.
	 * @param array            $chunks   Chunk states, extended.
	 * @phpstan-param list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}> $chunks
	 * @param array            $received Received texts, extended.
	 * @phpstan-param array<string,array{hash:string,text:string,fingerprint:string,received_at:string}> $received
	 * @return list<array{key:string,code:string,message:string,details:array<string,mixed>}>|null Parts answered unusably, or null when the item stopped.
	 */
	private function send( Job $job, Source $source, JobItem $item, TranslationBatch $chunk, array &$chunks, array &$received ): ?array {
		$amount = $job->paid ? $source->estimate( $chunk )->amount() : 0;
		$index  = count( $chunks );
		// The source answers within the call, so its texts carry the instructions of this very batch.
		$instructions = InstructionsFingerprint::of_document( $chunk->document );
		$chunks[]     = array(
			'keys'        => $chunk->keys(),
			'amount'      => $amount,
			'state'       => JobItem::CHUNK_DISPATCHING,
			'rejected'    => array(),
			'request'     => '',
			'fingerprint' => $instructions,
		);

		$this->items->update(
			$item->id,
			array(
				'chunks' => $chunks,
				'spent'  => self::spent( $chunks ),
			)
		);
		// The chunk's amount counts against the cap from the moment it is stored.
		$this->jobs->recount_spent( $job->id );

		try {
			$submission = $source->submit( $chunk );
		} catch ( SourceFailure $failure ) {
			// The run as it is now: an earlier chunk may have ended its pause, or someone stopped it meanwhile.
			$run = $this->jobs->find( $job->id ) ?? $job;
			// Where runs cannot pause yet, a source that is down fails the item after the usual retries.
			$down = $failure->is_unavailable() && ! $run->cancel_requested && $this->jobs->can_pause();

			if ( ! $down ) {
				$this->go_on( $run );
			}

			if ( ! $failure->counts_as_spent() ) {
				// Refused before any work: nothing was spent.
				array_splice( $chunks, $index, 1 );
				$this->items->update(
					$item->id,
					array(
						'chunks'   => $chunks,
						'spent'    => self::spent( $chunks ),
						'received' => $received,
					)
				);
				$this->jobs->recount_spent( $job->id );

				$current = $this->items->find( $item->id ) ?? $item;
				// A paused run tries again with one item and a single attempt.
				$trying = $down && null !== $run->paused;

				if ( $failure->retryable && ! $trying && $current->attempts < self::MAX_ATTEMPTS ) {
					$this->items->update(
						$item->id,
						array(
							'status'     => JobItem::WAITING,
							'not_before' => gmdate( 'Y-m-d H:i:s', time() + self::BACKOFF[ max( 0, min( count( self::BACKOFF ) - 1, $current->attempts - 1 ) ) ] ),
							'note'       => $failure->getMessage(),
						)
					);
					return null;
				}

				if ( $trying || ( $down && array() === $chunks ) ) {
					// Nothing of the item was translated or charged: it waits until the source is back.
					$this->items->update( $item->id, array( 'status' => JobItem::WAITING ) );
					$this->pause( $run, (int) ( $failure->details['retry_after'] ?? 0 ) );
					return null;
				}

				$this->fail_from_source( $item, $failure, $chunk );
				return null;
			}//end if

			// Unclear or paid for: it stays counted and is never sent again.
			$chunks[ $index ] = self::with_state( $chunks[ $index ], SourceFailure::CHARGED_UNCLEAR === $failure->charged ? JobItem::CHUNK_UNCLEAR : JobItem::CHUNK_RECEIVED );
			$this->items->update(
				$item->id,
				array(
					'chunks'   => $chunks,
					'received' => $received,
				)
			);

			$this->fail_from_source( $item, $failure, $chunk );
			return null;
		}//end try

		// The source answered.
		$this->go_on( $job );

		if ( ! $submission->is_complete() ) {
			$chunks[ $index ] = self::with_state( $chunks[ $index ], JobItem::CHUNK_UNCLEAR );
			$this->items->update( $item->id, array( 'chunks' => $chunks ) );
			$this->fail( $item, 'sitechorus_source_failed', __( 'The source answers later, which runs do not support yet. Its answer will not be collected.', 'sitechorus' ) );
			return null;
		}

		$arrived = gmdate( 'Y-m-d H:i:s' );

		foreach ( $submission->texts as $key => $text ) {
			$segment = $chunk->segment( (string) $key );

			if ( null !== $segment ) {
				$received[ $segment->key ] = array(
					'hash'        => $segment->hash,
					'text'        => $text,
					'fingerprint' => $instructions,
					'received_at' => $arrived,
				);
			}
		}

		$chunks[ $index ] = self::with_state( $chunks[ $index ], JobItem::CHUNK_RECEIVED );
		$unusable         = array();

		foreach ( $submission->rejected as $entry ) {
			$segment = $chunk->segment( $entry['key'] );

			if ( null !== $segment ) {
				$unusable[] = array(
					'key'     => $segment->key,
					'hash'    => $segment->hash,
					'code'    => $entry['code'],
					'message' => $entry['message'],
				);
			}
		}

		$chunks[ $index ]['rejected'] = $unusable;

		// Paid work and its unusable parts are stored before anything is applied, so a crash or a pause never loses them.
		$this->items->update(
			$item->id,
			array(
				'chunks'   => $chunks,
				'received' => $received,
			)
		);

		return $submission->rejected;
	}

	/**
	 * Apply the received texts through the sync engine and record the result.
	 *
	 * @param Job                  $job       Run.
	 * @param Actor                $actor     Who runs it.
	 * @param JobItem              $item      Item.
	 * @param WP_Post              $post      Source post.
	 * @param SegmentedPost        $segmented The source as planned.
	 * @param Plan|null            $plan      The update plan, null for a new translation.
	 * @param array<string,string> $texts     Texts by source key.
	 * @param array                $rejected  Parts the source answered unusably.
	 * @phpstan-param list<array<string,mixed>> $rejected
	 * @param array                $received  Received texts with their source hashes.
	 * @phpstan-param array<string,array{hash:string,text:string,fingerprint:string,received_at:string}> $received
	 * @return bool
	 */
	private function apply( Job $job, Actor $actor, JobItem $item, WP_Post $post, SegmentedPost $segmented, ?Plan $plan, array $texts, array $rejected, array $received ): bool {
		$adapted = null !== $plan && Sync::is_adapted_now( $plan->target_id );

		if ( $adapted && Job::OPERATION_TAKE !== $job->operation ) {
			// Someone made it an adapted version while its texts were being translated: nothing is written into it.
			$this->leave_adapted( $item );
			return true;
		}

		$status   = JobItem::DONE;
		$applied  = 0;
		$kept     = 0;
		$target   = $item->target_post;
		$left_out = array();
		$carried  = false;
		$drafted  = false;
		$beside   = null;
		$replaced = '';
		// Creating the version ends that the post was kept only in its own language.
		$only = null === $plan ? PostRoles::only_in( ObjectRef::post( $post->ID ) ) : null;

		if ( null === $plan ) {
			$parts = array();

			foreach ( $segmented->segments() as $segment ) {
				if ( isset( $texts[ $segment->key ] ) ) {
					$parts[] = array(
						'key'  => $segment->key,
						'hash' => $segment->hash,
						'text' => $texts[ $segment->key ],
					);
				}
			}

			// A new translation with a part the source could not translate is never published.
			$result = $this->sync->apply_parts(
				$actor,
				$post->ID,
				$item->edition,
				$parts,
				array(
					'status'           => array() === $rejected ? $job->creation_status : 'draft',
					'source'           => $job->source,
					'job_item'         => $item->id,
					'expect_no_member' => true,
				)
			);

			$target   = (int) $result['post_id'];
			$applied  = count( $result['applied'] );
			$rejected = array_merge( $rejected, $result['rejected'] );
			$beside   = $result['html_removed'];
			$kept     = null === $result['state'] ? 0 : $result['state']->open_decisions();
			$replaced = null === $result['unlinked_id'] ? '' : ' ' . TrashedVersions::replaced_note( $item->edition, $post->post_type );

			if ( ( array() !== $rejected || null !== $beside ) && $target > 0 ) {
				// A new translation gets its status only once it is whole, so it stays a draft; without the failed parts, or what WordPress took from it, the run would have given it a more public one.
				$drafted = 'draft' !== InheritedStatus::capped( $job->creation_status, $post->post_status ) && 'draft' === get_post_status( $target );
			}
		} else {
			// A retry of a translation kept as a draft never writes a part whose HTML the person's save would remove again: WordPress would strip it from the draft that the retry then publishes. Those parts keep their texts for someone who may publish that HTML.
			$stripped = $this->retries_a_drafted_translation( $item, $job ) ? $this->sync->html_a_save_would_remove( $actor, $post, array_map( 'strval', array_keys( $texts ) ), $item->edition ) : array();
			$writable = array_diff_key( $texts, array_flip( array_column( $stripped, 'key' ) ) );
			$result   = array(
				'applied'  => array(),
				'rejected' => array(),
				'missing'  => array(),
				'pending'  => false,
			);

			if ( array() === $stripped || array() !== $writable ) {
				try {
					$result = $this->sync->apply(
						$actor,
						$plan,
						$writable,
						array(
							'source'   => $job->source,
							'job_item' => $item->id,
							'use_rule' => true,
						)
					);
				} catch ( ServiceError $error ) {
					if ( self::HTML_REMOVED !== $error->error_code ) {
						throw $error;
					}

					$this->leave_filtered( $item, $actor, $error );
					return true;
				}
			}//end if

			$result['rejected'] = array_merge( $stripped, $result['rejected'] );
			$carried            = 0 < ( $result['removed'] ?? 0 ) + ( $result['moved'] ?? 0 ) + ( $result['markup'] ?? 0 );
			$applied            = count( $result['applied'] );
			$rejected           = array_merge( $rejected, $result['rejected'] );
			// The other parts of an adapted version, which only a one-part run writes, wait for no decision.
			$kept = $adapted ? 0 : count( $plan->parts_with( Plan::CONFLICT ) );

			if ( $result['pending'] ) {
				$status = JobItem::PENDING_UPDATE;
			} else {
				// Texts the translation could not take stay with the item, so a retry applies them without paying again.
				$left_out = array_values( array_diff( array_intersect( array_keys( $texts ), $plan->translate ), $result['applied'], array_column( $result['rejected'], 'key' ), $result['missing'] ) );
			}
		}//end if

		if ( JobItem::DONE === $status && $kept > 0 ) {
			$status = JobItem::KEPT_FOR_DECISION;
		}

		$columns = array(
			'target_post'   => $target,
			'parts_updated' => JobItem::PENDING_UPDATE === $status ? count( $texts ) : $applied,
			'parts_kept'    => $kept,
			'received'      => array(),
		);

		if ( array() !== $left_out ) {
			// Translating again plans every part anew, also in a retry, so the texts this run wrote stay with the item too and the retry pays only for the rest. Never the texts of parts that failed, a refused text among them, as with the failed parts below: the retry asks the source again for those.
			$unusable = array_map( static fn ( array $entry ): string => (string) $entry['key'], array_filter( $rejected, static fn ( array $entry ): bool => self::HTML_REMOVED !== ( $entry['code'] ?? '' ) ) );
			$this->items->update( $item->id, array( 'received' => $job->is_again() ? array_diff_key( $received, array_flip( $unusable ) ) : array_intersect_key( $received, array_flip( $left_out ) ) ) + $columns );
			$this->fail(
				$item,
				'sitechorus_parts_not_applied',
				self::left_out_sentence( $applied, count( $left_out ) ),
				array( 'parts' => $left_out )
			);
			return true;
		}

		if ( array() !== $rejected || null !== $beside ) {
			$removed = array_values( array_filter( $rejected, static fn ( array $entry ): bool => self::HTML_REMOVED === ( $entry['code'] ?? '' ) ) );
			// What WordPress took decides the item: someone else has to retry it.
			$first   = $removed[0] ?? $beside ?? $rejected[0];
			$details = array( 'parts' => array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ) ) + self::reason_of( $first );
			$context = array( 'lost' => self::lost_in( $segmented, $rejected ) );

			// None when it took something from the page outside its parts: the sentence is about the whole page then.
			$count = null === $beside ? count( $removed ) : 0;

			if ( self::HTML_REMOVED === $first['code'] ) {
				$context         = self::removed_context( null === $beside ? $removed : array( ...$removed, array( 'details' => array( 'filtered' => true ) + $beside ) ), $item->edition, $actor ) + $context;
				$details['tags'] = $context['tags'];
				// Enough to build the sentence again without the person's name when their data is erased; never their user ID, which API readers would get.
				$details['filtered'] = $context['filtered'];
				$details['removed']  = $count;
				// The language the note is written in, which an erasure in someone else's language builds it again in.
				$details['locale'] = determine_locale();
				// The texts the source delivered for those parts stay with the item, so a retry by someone who may publish that HTML pays nothing again.
				$columns['received'] = array_intersect_key( $received, array_flip( array_map( static fn ( array $entry ): string => (string) $entry['key'], $removed ) ) );
			}

			if ( $job->is_again() ) {
				// Translating again plans every part anew, also in a retry: the texts this run received stay with the item, so the retry pays only for the parts that failed.
				$unusable            = array_diff( array_map( static fn ( array $entry ): string => (string) $entry['key'], $rejected ), array_keys( $columns['received'] ) );
				$columns['received'] = array_diff_key( $received, array_flip( $unusable ) );
			}

			$message = self::rejected_sentence( $applied, self::HTML_REMOVED === $first['code'] ? $count : count( $rejected ), (string) $first['code'], $context );

			if ( $drafted ) {
				// The retry that translates these parts gives the translation the status the run asked for.
				$details[ JobItem::SAVED_AS_DRAFT ] = true;

				if ( self::HTML_REMOVED !== $first['code'] ) {
					/* translators: %d: Number of parts. */
					$message .= ' ' . sprintf( _n( 'Saved as a draft because %d part could not be translated.', 'Saved as a draft because %d parts could not be translated.', count( $rejected ), 'sitechorus' ), count( $rejected ) );
				}
			}

			$this->items->update( $item->id, $columns );
			$this->fail( $item, (string) $first['code'], $message . $replaced, $details );
			return true;
		}//end if

		$note = self::result_sentence( $status, $applied, $kept, JobItem::ACTION_CREATE === $item->action, (string) get_post_status( $target ), $post->post_status, $carried );

		try {
			if ( null !== $plan && JobItem::DONE === $status && $this->finish_drafted_translation( $job, $actor, $item, $post, $target ) ) {
				$note .= ' ' . __( 'Every part is translated now, so the translation got the status the first run asked for.', 'sitechorus' );
			}
		} catch ( ServiceError $error ) {
			// The page is whole, as someone else put back what WordPress would take again now. Nothing is left to retry.
			$context = self::removed_context( array( array( 'details' => $error->details ) ), $item->edition, $actor );
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
			$note .= ' ' . sprintf( __( 'It stays a draft: if this run published the %2$s page, WordPress would remove %1$s, because the person the run is for may not publish that HTML. Someone who may publish any HTML can publish it.', 'sitechorus' ), HtmlFiltering::named( $context['tags'] ), $context['language'] );
		}

		if ( null === $plan && $target > 0 ) {
			$note .= $this->left_off_sentence( ( new PostCopier() )->terms_left_off( $post, $item->edition ), $item->edition ) . $replaced . self::versions_sentence( $only );
		}

		$this->items->update(
			$item->id,
			$columns + array(
				'status' => $status,
				'note'   => $note,
			)
		);

		return true;
	}

	/**
	 * End an item whose update WordPress would have removed HTML in, because
	 * the person the run is for may not publish it. Nothing was written, and
	 * the texts received stay with the item, so a retry by someone who may
	 * pays nothing again.
	 *
	 * @param JobItem      $item  Item.
	 * @param Actor        $actor Who the run is for.
	 * @param ServiceError $error The refusal.
	 */
	private function leave_filtered( JobItem $item, Actor $actor, ServiceError $error ): void {
		$context = self::removed_context( array( array( 'details' => $error->details ) ), $item->edition, $actor );
		$details = array(
			'tags'            => $context['tags'],
			'filtered'        => true,
			'nothing_written' => true,
			// The language the note is written in, which an erasure in someone else's language builds it again in.
			'locale'          => determine_locale(),
		);

		$this->fail( $item, $error->error_code, self::html_removed_sentence( 0, array( 'kept' => true ) + $context ), $details );
	}

	/**
	 * The sentence a note adds when the run gave a post its first version
	 * and the post was kept only in its own language until then; empty
	 * otherwise.
	 *
	 * @param string|null $only Edition ID it was kept only in, or null.
	 * @return string
	 */
	private static function versions_sentence( ?string $only ): string {
		return null === $only ? '' : ' ' . PostRoles::versions_sentence( $only, true );
	}

	/**
	 * Leave an adapted version to a person: the item ends as left outdated
	 * with the reason, and nothing is written.
	 *
	 * @param JobItem $item Item.
	 */
	private function leave_adapted( JobItem $item ): void {
		$this->items->update(
			$item->id,
			array(
				'status'   => JobItem::LEFT_OUTDATED,
				'received' => array(),
				'note'     => ItemPlanner::left_adapted( $item->edition ),
			)
		);
	}

	/**
	 * Refuse an item whose translation appeared or went away since planning.
	 *
	 * @return never
	 * @throws ServiceError `sitechorus_translation_changed`.
	 */
	private function changed_meanwhile(): never {
		$refusal = ServiceError::refused( 'sitechorus_translation_changed', __( 'The translation was created or removed after the run was planned, so nothing was changed. Start a new run.', 'sitechorus' ) );
		throw $refusal;
	}

	/**
	 * Fail an item caught dispatching: its outcome is unclear, it may have
	 * been paid for, and it is never sent again.
	 *
	 * @param JobItem $item Item.
	 */
	private function fail_unclear( JobItem $item ): void {
		$chunks = $item->chunks;

		foreach ( $chunks as $index => $chunk ) {
			if ( JobItem::CHUNK_DISPATCHING === $chunk['state'] ) {
				$chunks[ $index ] = self::with_state( $chunk, JobItem::CHUNK_UNCLEAR );
			}
		}

		$this->items->update( $item->id, array( 'chunks' => $chunks ) );
		$this->fail( $item, 'sitechorus_outcome_unclear', __( 'The run was interrupted while this item was being translated. The translation may have been made and paid for, so it is not sent again. Retry the item to translate it anew.', 'sitechorus' ) );
	}

	/**
	 * Fail an item with a source failure. When every part of one call lost
	 * its markup, the source refuses the call in the words of
	 * `Placeholders::check()`, which name markers and a part's key; the
	 * item says it as a partial answer does instead ("A link in 1 part got
	 * lost in the translation.", `rejected_sentence()`).
	 *
	 * @param JobItem               $item    Item.
	 * @param SourceFailure         $failure Failure.
	 * @param TranslationBatch|null $chunk   The parts the call sent, when it was a call.
	 */
	private function fail_from_source( JobItem $item, SourceFailure $failure, ?TranslationBatch $chunk = null ): void {
		$details  = $failure->details + array( 'charged' => $failure->charged );
		$rejected = is_array( $failure->details['rejected'] ?? null ) ? array_values( $failure->details['rejected'] ) : array();
		$message  = 'sitechorus_placeholder_mismatch' === $failure->error_code && array() !== $rejected
			? self::rejected_sentence( 0, count( $rejected ), $failure->error_code, array( 'lost' => null === $chunk ? '' : self::lost_in( $chunk, $rejected ) ) )
			: $failure->getMessage();
		unset( $details['rejected'] );

		$this->fail( $item, $failure->error_code, $message, $details );
	}

	/**
	 * Fail an item with a refusal; a missing permission is `sitechorus_forbidden`.
	 *
	 * @param JobItem      $item  Item.
	 * @param ServiceError $error Refusal.
	 */
	private function fail_with( JobItem $item, ServiceError $error ): void {
		$code = ErrorKind::Forbidden === $error->kind ? 'sitechorus_forbidden' : $error->error_code;

		$this->fail( $item, $code, $error->getMessage(), array_diff_key( $error->details, array( 'next_step' => true ) ) );
	}

	/**
	 * Skip an item that may not write into its translation, because the
	 * translation is more public than its original: the code, the sentence
	 * and the reason, as for any item with a code, and the sentence as its
	 * note. Texts it received stay on it and are not written.
	 *
	 * @param JobItem      $item  Item.
	 * @param ServiceError $error The refusal (`sitechorus_original_not_public`).
	 */
	private function skip_with( JobItem $item, ServiceError $error ): void {
		$this->items->update(
			$item->id,
			array(
				'status' => JobItem::SKIPPED,
				'error'  => array(
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
					'details' => array_diff_key( $error->details, array( 'next_step' => true ) ),
				),
				'note'   => $error->getMessage(),
			)
		);
	}

	/**
	 * End an update whose translation was moved to the trash after the run
	 * was planned: nothing is sent or written. It is skipped with the note
	 * of every item that only updates (`TrashedVersions::update_note()`),
	 * and like them without a translation. Texts that arrived for it
	 * already are dropped: they are an update's, only the changed parts and
	 * made with the old translation as their context, so they never fill
	 * the parts of a new translation.
	 *
	 * @param JobItem $item Item.
	 * @param WP_Post $post The original.
	 */
	private function leave_in_trash( JobItem $item, WP_Post $post ): void {
		$this->items->update(
			$item->id,
			array(
				'target_post' => 0,
				'status'      => JobItem::SKIPPED,
				'note'        => TrashedVersions::update_note( $item->edition, $post->post_type ),
				'received'    => array(),
			)
		);
	}

	/**
	 * The `reason` a failed item keeps from the part that decides its code:
	 * `answer_size` when a source's text was refused unread for its size,
	 * so its next step tells a retry apart from a text a person has to
	 * shorten to the part's limit. Empty for every other part.
	 *
	 * @param array<mixed> $entry The deciding rejection, with `code` and `details`.
	 * @return array<string,string>
	 */
	private static function reason_of( array $entry ): array {
		$details = is_array( $entry['details'] ?? null ) ? $entry['details'] : array();

		return SourceMarkup::TOO_LONG === ( $entry['code'] ?? null ) && SourceMarkup::ANSWER_SIZE === ( $details['reason'] ?? null ) ? array( 'reason' => SourceMarkup::ANSWER_SIZE ) : array();
	}

	/**
	 * Fail an item. Received texts stay, so a later run can reuse them.
	 *
	 * @param JobItem             $item    Item.
	 * @param string              $code    Catalogue code.
	 * @param string              $message Sentence.
	 * @param array<string,mixed> $details Details.
	 */
	private function fail( JobItem $item, string $code, string $message, array $details = array() ): void {
		if ( empty( $details[ JobItem::SAVED_AS_DRAFT ] ) && $this->retries_a_drafted_translation( $item ) ) {
			// A retry that failed again keeps the reason the translation is a draft, so the next retry still finishes it.
			$details[ JobItem::SAVED_AS_DRAFT ] = true;
		}

		$this->items->update(
			$item->id,
			array(
				'status' => JobItem::FAILED,
				'error'  => array(
					'code'    => $code,
					'message' => $message,
					'details' => $details,
				),
				'note'   => $message,
			)
		);
	}

	/**
	 * Pause a run whose source cannot translate right now, or make its
	 * pause longer when a try failed the same way. The items the source
	 * could not translate are back to `waiting` already. Activity says so
	 * once per pause. Once the run has been paused for a day, its waiting
	 * items fail instead, with the sentence of a day without progress, and
	 * the run ends as usual.
	 *
	 * @param Job $job         Run, as it is now.
	 * @param int $retry_after Seconds the source asked to wait, 0 when it named none.
	 */
	private function pause( Job $job, int $retry_after = 0 ): void {
		$now   = time();
		$pause = null === $job->paused ? RunPause::start( $job->source, $now, $retry_after ) : $job->paused->again( $now, $retry_after );

		if ( null === $pause ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_failed', $this->day_sentence( $job ), false, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) );

			foreach ( $this->items->with_status( $job->id, JobItem::WAITING ) as $item ) {
				// What the source sent before is applied, not failed.
				if ( ! $item->has_results() ) {
					$this->fail_from_source( $item, $failure );
				}
			}

			// The run no longer waits for its source: a request still in flight ends as it comes back.
			$this->go_on( $job );
			return;
		}

		$this->jobs->update( $job->id, array( 'paused' => $pause ) );
		// What the items tried while the source was down does not count once it is back.
		$this->items->restart_waiting( $job->id );

		if ( null === $job->paused ) {
			$line = ( new RunActivity( null, $this->sources ) )->paused( $job );
			( new ActivityLog() )->record( $job->initiator(), 'run_paused', $line['message'], null, $line['edition'], '', $line['details'] );
		}
	}

	/**
	 * A paused run goes on as usual: its source answered.
	 *
	 * @param Job $job Run.
	 */
	private function go_on( Job $job ): void {
		if ( null !== $job->paused ) {
			$this->jobs->update( $job->id, array( 'paused' => null ) );
		}
	}

	/**
	 * Seconds until a paused run may try again; 0 when nothing holds it
	 * back, because it is not paused, its time has come or someone stopped
	 * it.
	 *
	 * @param Job $job Run.
	 * @return int
	 */
	private static function held_back( Job $job ): int {
		return null === $job->paused || $job->cancel_requested ? 0 : $job->paused->seconds_left( time() );
	}

	/**
	 * A chunk with another state.
	 *
	 * @param array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string} $chunk Chunk.
	 * @param string                                                                                                                                                     $state State.
	 * @return array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}
	 */
	private static function with_state( array $chunk, string $state ): array {
		return array(
			'keys'        => $chunk['keys'],
			'amount'      => $chunk['amount'],
			'state'       => $state,
			'rejected'    => $chunk['rejected'],
			'request'     => $chunk['request'],
			'fingerprint' => $chunk['fingerprint'],
		);
	}

	/**
	 * The parts this item's earlier chunks were answered unusably for (paid
	 * for, so never sent again automatically), while the parts are unchanged,
	 * as rejections to report.
	 *
	 * @param JobItem $item   Item.
	 * @param array   $needed Parts that need a text.
	 * @phpstan-param list<Segment> $needed
	 * @return array<string,array{key:string,code:string,message:string,details:array<string,mixed>}>
	 */
	private static function answered_unusably( JobItem $item, array $needed ): array {
		$hashes = array();
		foreach ( $needed as $segment ) {
			$hashes[ $segment->key ] = $segment->hash;
		}

		$answered = array();
		foreach ( $item->chunks as $chunk ) {
			foreach ( $chunk['rejected'] as $entry ) {
				if ( isset( $hashes[ $entry['key'] ] ) && hash_equals( $hashes[ $entry['key'] ], $entry['hash'] ) ) {
					$answered[ $entry['key'] ] = array(
						'key'     => $entry['key'],
						'code'    => $entry['code'],
						'message' => $entry['message'],
						'details' => array(),
					);
				}
			}
		}

		return $answered;
	}

	/**
	 * The amount spent on an item's chunks.
	 *
	 * @param array $chunks Chunks.
	 * @phpstan-param list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}> $chunks
	 * @return int
	 */
	private static function spent( array $chunks ): int {
		return array_sum( array_column( $chunks, 'amount' ) );
	}

	/**
	 * Whether an item belongs to a retry (`job_items_failed_of`) of a failed
	 * item whose new translation was saved as a draft only because of its
	 * failed parts. A retry that fails again carries that on, so a retry of
	 * the retry still knows.
	 *
	 * @param JobItem  $item Item.
	 * @param Job|null $job  Its run, when known.
	 * @return bool
	 */
	private function retries_a_drafted_translation( JobItem $item, ?Job $job = null ): bool {
		$job ??= $this->jobs->find( $item->job_id );

		if ( null === $job || Selection::FAILED_OF !== (string) array_key_first( $job->selection ) ) {
			return false;
		}

		$earlier = $this->items->failed_pair( (string) $job->selection[ Selection::FAILED_OF ], $item->object_kind, $item->source_post, $item->edition );

		return null !== $earlier && ! empty( $earlier->error['details'][ JobItem::SAVED_AS_DRAFT ] );
	}

	/**
	 * After a retry translated every part an earlier run could not, give
	 * the translation the status that run asked for, when it was saved as a
	 * draft only because of those parts and is still a draft. The status is
	 * read from the run (a retry has its creation status), never more public
	 * than the original. A run that asked for drafts leaves drafts, and so
	 * does one whose translation still lacks what WordPress took from it. A
	 * translation without a password of its own whose original has one gets
	 * the original's in the same write.
	 *
	 * The status is written through `FormatWriter`, so the save that
	 * filters the whole content again gets the HTML filtering of the person
	 * the retry runs for, whoever runs the queue.
	 *
	 * @param Job     $job    The retry.
	 * @param Actor   $actor  Who the retry runs for.
	 * @param JobItem $item   Its item, done.
	 * @param WP_Post $post   The original.
	 * @param int     $target The translation.
	 * @return bool Whether the status changed.
	 * @throws ServiceError `sitechorus_html_removed` when the save would take HTML from the page.
	 */
	private function finish_drafted_translation( Job $job, Actor $actor, JobItem $item, WP_Post $post, int $target ): bool {
		if ( $target < 1 || 'draft' !== get_post_status( $target ) || ! $this->retries_a_drafted_translation( $item, $job ) ) {
			return false;
		}

		$status      = InheritedStatus::capped( $job->creation_status, $post->post_status );
		$translation = get_post( $target );

		if ( 'draft' === $status || ! $translation instanceof WP_Post ) {
			return false;
		}

		try {
			$this->policy->require_publish_translation( $job->initiator(), $translation->post_type );
		} catch ( ServiceError $error ) {
			unset( $error );
			return false;
		}

		$record = $this->sync->tracking()->record( $target );

		if ( null !== $record && $this->sync->tracking()->state( $record )->lacks_markup() && array() !== LostHtml::of( Actor::user( 0 ), $post ) ) {
			// It still lacks something WordPress may have taken, such as an embed that has no place in what a person made of the draft.
			return false;
		}

		$fields   = array( 'post_status' => $status );
		$password = InheritedStatus::password_for( $status, $translation, $post );

		if ( null !== $password ) {
			// The original got its password after the draft was made: the translation is never public without it.
			$fields['post_password'] = $password;
		}

		Applier::require_whole( $actor, $target, $item->edition, null, $fields );

		try {
			SyncHooks::without_tracking( $target, static fn () => ( new FormatWriter() )->save( $actor, $target, ( new FormatDetector() )->declared( $translation ), $fields ) );
		} catch ( ServiceError $error ) {
			// The translation stays a draft; the next retry tries again.
			unset( $error );
			return false;
		}

		// The record caches the translation's status: store it as it is now.
		$record = $this->sync->tracking()->record( $target );

		if ( null !== $record ) {
			$this->sync->tracking()->refresh( $record, null, true );
		}

		return get_post_status( $target ) === $status;
	}

	/**
	 * The note of a finished item.
	 *
	 * @param string $status   Status.
	 * @param int    $applied  Parts written.
	 * @param int    $kept     Parts kept for a decision.
	 * @param bool   $created  Whether the translation was created.
	 * @param string $translation The translation's post status now.
	 * @param string $original The original's post status.
	 * @param bool   $carried  Whether something without a text was updated: parts moved or went, or the original changed outside its texts.
	 * @return string
	 */
	private static function result_sentence( string $status, int $applied, int $kept, bool $created, string $translation, string $original = 'publish', bool $carried = false ): string {
		if ( JobItem::PENDING_UPDATE === $status ) {
			return __( 'The update waits for you to apply it, because this language saves updates as drafts.', 'sitechorus' );
		}

		if ( $created ) {
			return match ( $translation ) {
				'publish' => __( 'Translated and published.', 'sitechorus' ),
				'future'  => __( 'Translated and scheduled for the same moment as the original.', 'sitechorus' ),
				'private' => __( 'Translated and published privately, as the original is.', 'sitechorus' ),
				'pending' => __( 'Translated and saved as pending review, as the original is.', 'sitechorus' ),
				default   => InheritedStatus::is_published( $original ) ? __( 'Translated and saved as a draft.', 'sitechorus' ) : __( 'Translated and saved as a draft, because the original is not published.', 'sitechorus' ),
			};
		}

		if ( 0 === $applied && 0 === $kept && $carried ) {
			return __( 'Updated. Nothing had to be translated.', 'sitechorus' );
		}

		/* translators: %d: Number of parts. */
		$sentence = sprintf( _n( '%d part updated', '%d parts updated', $applied, 'sitechorus' ), $applied );

		if ( $kept > 0 ) {
			/* translators: %d: Number of parts. */
			$sentence .= ', ' . sprintf( _n( '%d kept for your decision', '%d kept for your decision', $kept, 'sitechorus' ), $kept );
		}

		return $sentence . '.';
	}

	/**
	 * The note of an item whose translation could not take some received texts.
	 *
	 * @param int $applied  Parts written.
	 * @param int $left_out Parts whose texts are kept for a retry.
	 * @return string
	 */
	private static function left_out_sentence( int $applied, int $left_out ): string {
		/* translators: %d: Number of parts. */
		$sentence = sprintf( _n( '%d translated part did not fit the translation as it is now, so it was not applied. Its text is kept: retry the item to apply it without translating it again.', '%d translated parts did not fit the translation as it is now, so they were not applied. Their texts are kept: retry the item to apply them without translating them again.', $left_out, 'sitechorus' ), $left_out );

		if ( $applied > 0 ) {
			/* translators: %d: Number of parts. */
			$sentence .= ' ' . sprintf( _n( '%d part was updated.', '%d parts were updated.', $applied, 'sitechorus' ), $applied );
		}

		return $sentence;
	}

	/**
	 * What the markers of the parts a translation did not keep stand for,
	 * so the item's note names it ("A link in 1 part got lost in the
	 * translation."): one kind for all of them, or empty.
	 *
	 * @param SegmentedPost|TranslationBatch $segmented The original's parts, or the parts one call sent.
	 * @param list<array<string,mixed>>      $rejected  Parts not usable.
	 * @return string
	 */
	private static function lost_in( SegmentedPost|TranslationBatch $segmented, array $rejected ): string {
		$kinds = array();

		foreach ( $rejected as $entry ) {
			if ( 'sitechorus_placeholder_mismatch' === ( $entry['code'] ?? '' ) ) {
				$kinds[ Placeholders::kind_of( $segmented->segment( (string) $entry['key'] ) ) ] = true;
			}
		}

		return 1 === count( $kinds ) ? (string) array_key_first( $kinds ) : '';
	}

	/**
	 * The note of an item whose source answered some parts unusably, in the
	 * words of the first problem.
	 *
	 * @param int                 $applied  Parts written.
	 * @param int                 $rejected Parts not usable.
	 * @param string              $code     Code of the first problem.
	 * @param array<string,mixed> $context  For `sitechorus_html_removed`: the `tags` WordPress removed, the `language` of the page, the `person` the run is for and whether WordPress `filtered` the save by their rights. For `sitechorus_placeholder_mismatch`: what the parts' markers stand for (`lost`, `lost_in()`).
	 * @return string
	 */
	private static function rejected_sentence( int $applied, int $rejected, string $code = '', array $context = array() ): string {
		$sentence = match ( $code ) {
			self::HTML_REMOVED                => self::html_removed_sentence( $rejected, $context ),
			/* translators: %d: Number of parts. */
			'sitechorus_placeholder_mismatch' => Labels::lost_sentence( (string) ( $context['lost'] ?? '' ), $rejected ),
			'sitechorus_part_too_long'        => __( 'One part of this page is longer than UnSpar accepts. Split it in the editor, or translate it by hand.', 'sitechorus' ),
			/* translators: %d: Number of parts. */
			'sitechorus_source_failed'        => sprintf( _n( '%d part could not be translated this time. Retry failed items to send it again; it was not charged.', '%d parts could not be translated this time. Retry failed items to send them again; they were not charged.', $rejected, 'sitechorus' ), $rejected ),
			/* translators: %d: Number of parts. */
			'sitechorus_translation_changed'  => sprintf( _n( 'The original changed while it was translated, so %d part has no translation yet. Retry the item to translate it.', 'The original changed while it was translated, so %d parts have no translation yet. Retry the item to translate them.', $rejected, 'sitechorus' ), $rejected ),
			/* translators: %d: Number of parts. */
			SourceMarkup::REFUSED             => sprintf( _n( 'The translation of %d part could run code where a theme shows it, so it was not written.', 'The translations of %d parts could run code where a theme shows them, so they were not written.', $rejected, 'sitechorus' ), $rejected ),
			/* translators: %d: Number of parts. */
			'sitechorus_part_not_kept'        => sprintf( _n( '%d translated part did not read back as one part of the page, so it still counts as not translated. Fix it side by side.', '%d translated parts did not read back as one part of the page each, so they still count as not translated. Fix them side by side.', $rejected, 'sitechorus' ), $rejected ),
			/* translators: %d: Number of parts. */
			default                           => sprintf( _n( 'The translation of %d part lost links or formatting, or was too long, so it was not applied.', 'The translations of %d parts lost links or formatting, or were too long, so they were not applied.', $rejected, 'sitechorus' ), $rejected ),
		};

		if ( $applied > 0 && self::HTML_REMOVED !== $code ) {
			/* translators: %d: Number of parts. */
			$sentence .= ' ' . sprintf( _n( '%d part was updated.', '%d parts were updated.', $applied, 'sitechorus' ), $applied );
		}

		return $sentence;
	}

	/**
	 * What the item's sentence names about parts WordPress stripped: the
	 * tags it removed, the page's language, the person the run is for and
	 * whether WordPress filtered the save by that person's rights.
	 *
	 * @param list<array<string,mixed>> $removed Rejections with `sitechorus_html_removed`.
	 * @param string                    $edition The translation's edition.
	 * @param Actor                     $actor   Who the run is for.
	 * @return array{tags:list<string>,language:string,person:string,filtered:bool}
	 */
	private static function removed_context( array $removed, string $edition, Actor $actor ): array {
		$tags     = array();
		$filtered = false;

		foreach ( $removed as $entry ) {
			$details = is_array( $entry['details'] ?? null ) ? $entry['details'] : array();

			foreach ( is_array( $details['tags'] ?? null ) ? $details['tags'] : array() as $tag ) {
				$tags[ (string) $tag ] = true;
			}

			$filtered = $filtered || ! empty( $details['filtered'] );
		}

		$user = $actor->user_id > 0 ? get_userdata( $actor->user_id ) : false;

		return array(
			'tags'     => array_keys( $tags ),
			'language' => Labels::language( $edition ),
			'person'   => false === $user ? self::unnamed_person() : $user->display_name,
			'filtered' => $filtered,
		);
	}

	/**
	 * How an item's sentence names the person a run is for when it cannot
	 * name them: they no longer exist, or their personal data was erased.
	 *
	 * @return string
	 */
	public static function unnamed_person(): string {
		return __( 'the person this run is for', 'sitechorus' );
	}

	/**
	 * The note of an item WordPress removed HTML from, without the name of
	 * the person the run is for. The sentence that named them is built
	 * again from the item's details with "the person this run is for" and
	 * replaces the stored one; a sentence that followed it stays. A note
	 * that named nobody comes back as it is.
	 *
	 * The sentence is built in the language the note was written in, which
	 * the details keep (`locale`), as the erasure may run in another
	 * person's language. For a note from before they kept it, the site's
	 * language is tried first, then every language installed. Notes from
	 * before the details kept `filtered` named nobody when they start with
	 * the sentence built without the filter; any other is built again as
	 * filtered, with the number of its `parts`. A stored sentence whose end
	 * cannot be found in any of those languages (such as one written before
	 * the page's language was renamed) is replaced as a whole, in the note's
	 * language or else the site's.
	 *
	 * @param string              $note    The stored note or error message.
	 * @param array<string,mixed> $details The item's error details.
	 * @param string              $edition The translation's edition.
	 * @return string
	 */
	public static function unnamed_note( string $note, array $details, string $edition ): string {
		if ( array_key_exists( 'filtered', $details ) && empty( $details['filtered'] ) ) {
			return $note;
		}

		$stored  = is_string( $details['locale'] ?? null ) && '' !== $details['locale'] ? $details['locale'] : null;
		$locales = null !== $stored ? array( $stored ) : array_values( array_unique( array_merge( array( RequestLocale::site_locale(), 'en_US' ), get_available_languages() ) ) );

		foreach ( $locales as $locale ) {
			$unnamed = self::in_locale( $locale, static fn (): ?string => self::unnamed_in_current_locale( $note, $details, $edition, false ) );

			if ( null !== $unnamed ) {
				return $unnamed;
			}
		}

		return (string) self::in_locale( $stored ?? RequestLocale::site_locale(), static fn (): ?string => self::unnamed_in_current_locale( $note, $details, $edition, true ) );
	}

	/**
	 * `unnamed_note()` in the current language: the note without the
	 * person's name, the note itself when it named nobody, or null when the
	 * note was not written in this language and need not be replaced whole.
	 *
	 * @param string              $note    The stored note or error message.
	 * @param array<string,mixed> $details The item's error details.
	 * @param string              $edition The translation's edition.
	 * @param bool                $whole   Whether a note whose sentence is not found is replaced whole.
	 * @return string|null
	 */
	private static function unnamed_in_current_locale( string $note, array $details, string $edition, bool $whole ): ?string {
		$parts   = is_array( $details['parts'] ?? null ) ? max( 1, count( $details['parts'] ) ) : 1;
		$context = array(
			'tags'     => is_array( $details['tags'] ?? null ) ? array_values( array_map( 'strval', $details['tags'] ) ) : array(),
			'language' => Labels::language( $edition ),
			'filtered' => true,
			'kept'     => ! empty( $details['nothing_written'] ),
		);

		if ( array_key_exists( 'filtered', $details ) ) {
			$count = is_int( $details['removed'] ?? null ) ? $details['removed'] : $parts;
		} else {
			for ( $count = 1; $count <= $parts; ++$count ) {
				if ( str_starts_with( $note, self::html_removed_sentence( $count, array( 'filtered' => false ) + $context ) ) ) {
					return $note;
				}
			}

			$count = $parts;
		}

		// The sentence ends with what follows the person's name; a marker where the name goes shows what that is.
		$marker  = "\u{E000}";
		$named   = explode( $marker, self::html_removed_sentence( $count, array( 'person' => $marker ) + $context ), 2 );
		$after   = $named[1] ?? '';
		$unnamed = self::html_removed_sentence( $count, array( 'person' => self::unnamed_person() ) + $context );
		$end     = '' === $after ? false : strpos( $note, $after );

		if ( false !== $end ) {
			return $unnamed . substr( $note, $end + strlen( $after ) );
		}

		return $whole ? $unnamed : null;
	}

	/**
	 * Call something with WordPress's translations in a language, then go
	 * back to the language before. A language that is not installed leaves
	 * the current one.
	 *
	 * @template T
	 * @param string       $locale Locale, such as `de_DE`.
	 * @param callable():T $call  Call.
	 * @return T
	 */
	private static function in_locale( string $locale, callable $call ): mixed {
		$switched = determine_locale() !== $locale && switch_to_locale( $locale );

		try {
			return $call();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * The note of a new translation whose parts lost HTML when WordPress
	 * saved it: what was removed, why, and who can retry. For an update
	 * WordPress would remove HTML in, that nothing was changed.
	 *
	 * @param int                 $parts   Parts that lost HTML; 0 when the page lost some outside its parts.
	 * @param array<string,mixed> $context What `removed_context()` gives.
	 * @return string
	 */
	private static function html_removed_sentence( int $parts, array $context ): string {
		$names    = HtmlFiltering::named( is_array( $context['tags'] ?? null ) ? array_map( 'strval', $context['tags'] ) : array() );
		$language = is_string( $context['language'] ?? null ) ? $context['language'] : '';

		if ( ! empty( $context['kept'] ) ) {
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name, 3: Display name of the person the run is for, such as "Lena Hartmann". */
			return sprintf( __( 'WordPress would remove %1$s from the %2$s page, because %3$s may not publish that HTML, so it was not updated. Someone who may publish any HTML can retry it.', 'sitechorus' ), $names, $language, is_string( $context['person'] ?? null ) ? $context['person'] : '' );
		}

		if ( 0 === $parts ) {
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name, 3: Display name of the person the run is for, such as "Lena Hartmann". */
			return sprintf( __( 'WordPress removed %1$s when it saved the %2$s page, because %3$s may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', 'sitechorus' ), $names, $language, is_string( $context['person'] ?? null ) ? $context['person'] : '' );
		}

		if ( empty( $context['filtered'] ) ) {
			/* translators: 1: HTML tags, such as "<input>", 2: Number of parts, 3: Language name. */
			return sprintf( _n( 'WordPress removed %1$s from %2$d part when it saved the %3$s page, so it stays a draft.', 'WordPress removed %1$s from %2$d parts when it saved the %3$s page, so it stays a draft.', $parts, 'sitechorus' ), $names, $parts, $language );
		}

		return sprintf(
			/* translators: 1: HTML tags, such as "<input>", 2: Number of parts, 3: Language name, 4: Display name of the person the run is for, such as "Lena Hartmann". */
			_n( 'WordPress removed %1$s from %2$d part when it saved the %3$s page, because %4$s may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', 'WordPress removed %1$s from %2$d parts when it saved the %3$s page, because %4$s may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $parts, 'sitechorus' ),
			$names,
			$parts,
			$language,
			is_string( $context['person'] ?? null ) ? $context['person'] : ''
		);
	}

	/**
	 * End the runs of a remote source before it is disconnected: waiting
	 * items are cancelled, every submitted request is cancelled at the
	 * provider and read once more, what it finished is applied (it is paid
	 * for), and the run ends. Items the provider still works on are stopped
	 * here; what it finishes afterwards is not applied.
	 *
	 * @param string $source_id Source ID.
	 * @return int Runs stopped.
	 */
	public function stop_source_runs( string $source_id ): int {
		$source = $this->sources->find( $source_id );

		if ( ! $source instanceof RemoteJobSource ) {
			return 0;
		}

		$stopped = 0;

		foreach ( $this->jobs->active_ids() as $job_id ) {
			$job = $this->jobs->find( $job_id );

			if ( null === $job || $job->source !== $source_id ) {
				continue;
			}

			$this->jobs->update( $job->id, array( 'cancel_requested' => 1 ) );
			$this->items->cancel_waiting( $job->id );

			// An action working on the run right now finishes the stop itself.
			if ( ! $this->lock->acquire( $job->id ) ) {
				continue;
			}

			try {
				foreach ( $this->requests->for_job( $job->id ) as $request ) {
					if ( $request->in_flight() ) {
						$this->stop_for_disconnect( $job, $source, $request );
					}
				}

				$this->finish( $job );
				++$stopped;
			} finally {
				$this->lock->release( $job->id );
			}
		}//end foreach

		return $stopped;
	}

	/**
	 * Work on a run of a remote job source for one action: poll or resend
	 * the request in flight, else send the next one, while the budget
	 * lasts; then schedule the action for the next piece of work.
	 *
	 * @param string          $job_id Run ID.
	 * @param RemoteJobSource $source Source.
	 */
	private function work_remote( string $job_id, RemoteJobSource $source ): void {
		$start  = ( $this->clock )();
		$worked = false;

		while ( true ) {
			$job = $this->jobs->find( $job_id );

			if ( null === $job ) {
				return;
			}

			if ( $job->cancel_requested ) {
				$this->items->cancel_waiting( $job->id );
			}

			$now     = gmdate( 'Y-m-d H:i:s' );
			$request = $this->requests->in_flight( $job->id );

			if ( null !== $request ) {
				if ( $job->cancel_requested && '' === $request->stop ) {
					$this->requests->update(
						$request->id,
						array(
							'stop'             => JobRequest::STOP_RUN,
							'last_progress_at' => $now,
							'next_poll_at'     => null,
						)
					);
					continue;
				}

				if ( ! $request->is_due( $now ) ) {
					$wait = (int) strtotime( (string) $request->next_poll_at . ' UTC' ) - time();

					// The first polls come seconds apart: the action waits for them itself while its budget lasts, so the first page does not wait for the queue to start again.
					if ( JobRequest::SUBMITTED === $request->status && $wait <= self::POLL_WAIT && ( $this->clock )() - $start + $wait < $this->budget && self::waits_for_polls() ) {
						sleep( max( 1, $wait ) );
						continue;
					}

					self::schedule_next( $job->id, $wait );
					return;
				}

				if ( $worked && ( $this->clock )() - $start >= $this->budget ) {
					self::schedule_next( $job->id, 0 );
					return;
				}

				$worked = true;

				if ( JobRequest::DISPATCHING === $request->status ) {
					$this->resend( $job, $source, $request );
					continue;
				}

				if ( ! $this->poll_remote( $job, $source, $request, $start ) ) {
					self::schedule_next( $job->id, 0 );
					return;
				}

				continue;
			}//end if

			$waiting = $this->items->with_status( $job->id, JobItem::WAITING );

			if ( array() === $waiting ) {
				$this->settle_strays( $job );
				$this->finish( $job );
				return;
			}

			$held = self::held_back( $job );

			if ( $held > 0 ) {
				// Paused while the source is down: what it sent before is applied, and nothing new goes out before the next try.
				self::schedule_next( $job->id, $this->apply_waiting( $job, $source, $waiting, $start ) ? $held : 0 );
				return;
			}

			$due   = array();
			$later = null;

			foreach ( $waiting as $item ) {
				if ( null === $item->not_before || $item->not_before <= $now ) {
					$due[] = $item;
				} else {
					$later = null === $later || $item->not_before < $later ? $item->not_before : $later;
				}
			}

			if ( array() === $due ) {
				self::schedule_next( $job->id, max( 1, (int) strtotime( (string) $later . ' UTC' ) - time() ) );
				return;
			}

			if ( $worked && ( $this->clock )() - $start >= $this->budget ) {
				self::schedule_next( $job->id, 0 );
				return;
			}

			$worked = true;
			$this->send_next( $job, $source, $due, $start );
		}//end while
	}

	/**
	 * Whether an action waits for a poll due within a few seconds (filter
	 * `sitechorus_runner_waits_for_polls`, on by default; the integration
	 * tests turn it off and move the poll time instead).
	 *
	 * @return bool
	 */
	private static function waits_for_polls(): bool {
		return (bool) apply_filters( 'sitechorus_runner_waits_for_polls', true );
	}

	/**
	 * Schedule a run's next action in so many seconds, unless one already
	 * waits that comes as soon; one that comes later is moved to then, so
	 * a run never has two chains of actions.
	 *
	 * @param string $job_id Run ID.
	 * @param int    $delay  Seconds.
	 */
	private static function schedule_next( string $job_id, int $delay ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		$at      = time() + max( 0, $delay );
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $job_id ),
				'group'    => ScheduledEvents::ACTION_GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 10,
			),
			'objects'
		);

		foreach ( is_array( $pending ) ? $pending : array() as $action ) {
			$schedule = $action instanceof ActionScheduler_Action ? $action->get_schedule() : null;
			$date     = $schedule instanceof ActionScheduler_Abstract_Schedule ? $schedule->get_date() : null;

			// An action that waits already and comes as soon (an async one has no date and comes at once).
			if ( null === $date || $date->getTimestamp() <= $at ) {
				return;
			}
		}

		if ( array() !== $pending ) {
			as_unschedule_all_actions( self::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP );
		}

		self::schedule( $job_id, max( 0, $delay ), false );
	}

	/**
	 * Build and send the next request: the waiting items of the next
	 * request of the stored estimate that was not sent yet, else (items the
	 * estimate did not plan, or whose request was refused before anything
	 * was reserved) the waiting items up to one request, grouped by the
	 * source's limits and byte budget as an estimate groups them
	 * (`RemoteRequests::group()`). Each item is planned as for every
	 * source; an item with nothing left to send finishes at once, and the
	 * first item whose batch would not fit the request waits for the next
	 * one, as if it had not been planned.
	 *
	 * @param Job             $job    Run.
	 * @param RemoteJobSource $source Source.
	 * @param array           $due    Waiting items that may run now.
	 * @phpstan-param list<JobItem> $due
	 * @param float           $start  When this action started.
	 */
	private function send_next( Job $job, RemoteJobSource $source, array $due, float $start ): void {
		$planned = self::planned_requests( $job );
		$sent    = array();
		$by_id   = array();

		foreach ( $this->requests->for_job( $job->id ) as $row ) {
			$sent[ $row->seq ] = true;
		}

		foreach ( $due as $item ) {
			$by_id[ $item->id ] = $item;
		}

		$group = array();
		$plan  = null;
		$seq   = 0;

		foreach ( $planned as $index => $request ) {
			$ids = array_values( array_filter( $request['items'], static fn ( string $id ): bool => isset( $by_id[ $id ] ) ) );

			if ( ! isset( $sent[ $index + 1 ] ) && array() !== $ids ) {
				$group = $ids;
				$plan  = $request;
				$seq   = $index + 1;
				break;
			}
		}

		$share = 0;

		if ( null === $plan ) {
			$group = array_keys( $by_id );
			$seq   = max( count( $planned ), array() === $sent ? 0 : max( array_keys( $sent ) ) ) + 1;

			// What the confirmed estimate still covers once the requests it planned and not sent yet are paid.
			$unsent = 0;
			foreach ( $planned as $index => $request ) {
				$unsent += isset( $sent[ $index + 1 ] ) ? 0 : $request['credits'];
			}

			$share = max( 0, $job->reserved - $job->spent - $unsent );
		} else {
			$share = $plan['credits'];
		}

		$this->collector = array();
		$limits          = $source->request_limits();
		$sizes           = array();
		$measure         = static function ( TranslationBatch $batch ) use ( $source, &$sizes ): int {
			$sizes[ $batch->id() ] ??= $source->batch_bytes( $batch );

			return $sizes[ $batch->id() ];
		};

		$held = null;

		try {
			foreach ( $group as $id ) {
				$this->process( $job, $source, $by_id[ $id ], $start );

				if ( null === $plan && count( RemoteRequests::group( array_values( $this->collected() ), $limits, $measure ) ) > 1 ) {
					$held = $id;
					break;
				}
			}

			$collected = $this->collected();
		} finally {
			$this->collector = null;
		}

		if ( null !== $held ) {
			// Its batch would take the request past a limit: it waits for the next request, without counting an attempt.
			unset( $collected[ $held ] );
			$this->items->update(
				$held,
				array(
					'status'   => JobItem::WAITING,
					'attempts' => $by_id[ $held ]->attempts,
				)
			);
		}

		if ( array() !== $collected ) {
			$this->dispatch( $job, $source, $collected, $plan, $share, $seq );
		}
	}

	/**
	 * The batches the items handed to the request being built.
	 *
	 * @return array<string,TranslationBatch>
	 */
	private function collected(): array {
		return $this->collector ?? array();
	}

	/**
	 * The requests the run's stored estimate planned, in order.
	 *
	 * @param Job $job Run.
	 * @return list<array{items:list<string>,credits:int,estimate_id:string,expires_at:string,fingerprint:string}>
	 */
	private static function planned_requests( Job $job ): array {
		$requests = array();

		foreach ( is_array( $job->estimate['remote']['requests'] ?? null ) ? $job->estimate['remote']['requests'] : array() as $request ) {
			if ( ! is_array( $request ) || ! is_array( $request['items'] ?? null ) ) {
				continue;
			}

			$requests[] = array(
				'items'       => array_values( array_map( 'strval', $request['items'] ) ),
				'credits'     => (int) ( $request['credits'] ?? 0 ),
				'estimate_id' => (string) ( $request['estimate_id'] ?? '' ),
				'expires_at'  => (string) ( $request['expires_at'] ?? '' ),
				'fingerprint' => (string) ( $request['fingerprint'] ?? '' ),
			);
		}

		return $requests;
	}

	/**
	 * The run options of a run of a remote source: those it was estimated
	 * with, else the source's.
	 *
	 * @param Job             $job    Run.
	 * @param RemoteJobSource $source Source.
	 * @return array<string,string>
	 */
	private static function run_options( Job $job, RemoteJobSource $source ): array {
		$options = $job->estimate['remote']['options'] ?? null;

		return is_array( $options ) && array() !== $options ? array_map( 'strval', $options ) : $source->default_run_options();
	}

	/**
	 * The quality a run translates at, read as its requests read it
	 * (`run_options()`): which earlier texts may fill it follows the same
	 * quality as what it asks the source for. Null for a source without
	 * qualities.
	 *
	 * @param Job    $job    Run.
	 * @param Source $source Its source.
	 * @return string|null
	 */
	private static function quality( Job $job, Source $source ): ?string {
		$quality = ( $source instanceof RemoteJobSource ? self::run_options( $job, $source ) : $job->run_options() )['quality'] ?? null;

		return null === $quality || '' === $quality ? null : $quality;
	}

	/**
	 * Store one request as `dispatching` and submit it: with the stored
	 * `estimate_id` while it is valid and the batches are the ones
	 * estimated, else with a fresh estimate of exactly these batches when
	 * it costs no more than the request's share of the confirmed estimate.
	 *
	 * @param Job                            $job       Run.
	 * @param RemoteJobSource                $source    Source.
	 * @param array<string,TranslationBatch> $collected Batches by item ID, in order.
	 * @param array|null                     $plan      The request as estimated, null for one the estimate did not plan.
	 * @phpstan-param array{items:list<string>,credits:int,estimate_id:string,expires_at:string,fingerprint:string}|null $plan
	 * @param int                            $share     Credits the confirmed estimate gives this request.
	 * @param int                            $seq       Its place in the run.
	 */
	private function dispatch( Job $job, RemoteJobSource $source, array $collected, ?array $plan, int $share, int $seq ): void {
		$options = self::run_options( $job, $source );
		$batches = array_values( $collected );
		$plain   = $source->request_body( $batches, null, $options );
		if ( RemoteRules::stored_estimate_usable( $plan, hash( 'sha256', $plain ), time() ) && null !== $plan ) {
			$estimate_id = $plan['estimate_id'];
			$credits     = $plan['credits'];
		} else {
			$fresh = $this->fresh_estimate( $job, $source, $collected, $options, $share );

			if ( null === $fresh ) {
				return;
			}

			$estimate_id = $fresh['estimate_id'];
			$credits     = $fresh['credits'];
		}

		$keys = array();

		foreach ( $collected as $item_id => $batch ) {
			$keys[ $item_id ] = $batch->keys();
		}

		$request = new JobRequest(
			Ulid::generate()->to_string(),
			$job->id,
			$seq,
			$source->id(),
			$keys,
			wp_generate_uuid4(),
			$source->request_body( $batches, '' === $estimate_id ? null : $estimate_id, $options ),
			$estimate_id,
			'',
			JobRequest::DISPATCHING,
			$credits,
			null,
			1,
			null,
			0,
			null,
			null,
			'',
			false,
			gmdate( 'Y-m-d H:i:s' ),
			gmdate( 'Y-m-d H:i:s' )
		);

		$this->requests->insert( $request );
		// The request's credits count against the cap from the moment it is stored to be sent.
		$this->jobs->recount_spent( $job->id );

		foreach ( $keys as $item_id => $item_keys ) {
			$item = $this->items->find( $item_id );

			if ( null !== $item ) {
				$chunks   = $item->chunks;
				$chunks[] = array(
					'keys'        => $item_keys,
					'amount'      => 0,
					'state'       => JobItem::CHUNK_DISPATCHING,
					'rejected'    => array(),
					'request'     => $request->id,
					// UnSpar answers hours later; its texts carry the instructions this request gave, never the settings of the time they arrive.
					'fingerprint' => InstructionsFingerprint::of_document( $collected[ $item_id ]->document ),
				);
				$this->items->update( $item_id, array( 'chunks' => $chunks ) );
			}
		}

		$this->submit_request( $job, $source, $request, null !== $plan );
	}

	/**
	 * A fresh estimate of exactly these batches, when it costs no more than
	 * the request's share; otherwise its items fail with
	 * `sitechorus_estimate_changed` and nothing is reserved. Nothing splits
	 * inside a running run: a fresh estimate the provider's server refuses
	 * as too large fails these items (`details.reason` `too_large`), so a
	 * body that got 413 is never sent.
	 *
	 * @param Job                            $job       Run.
	 * @param RemoteJobSource                $source    Source.
	 * @param array<string,TranslationBatch> $collected Batches by item ID.
	 * @param array<string,string>           $options   Run options.
	 * @param int                            $share     Credits the request may cost.
	 * @return array{estimate_id:string,credits:int}|null
	 */
	private function fresh_estimate( Job $job, RemoteJobSource $source, array $collected, array $options, int $share ): ?array {
		try {
			$estimate = $source->estimate_requests( array_values( $collected ), $options, false );
		} catch ( SourceFailure $failure ) {
			if ( null !== $job->paused && $failure->is_unavailable() ) {
				// A paused run could not even ask for the price: the pause goes on.
				foreach ( array_keys( $collected ) as $item_id ) {
					$this->items->update( $item_id, array( 'status' => JobItem::WAITING ) );
				}

				$this->pause( $job, (int) ( $failure->details['retry_after'] ?? 0 ) );
				return null;
			}

			$this->fail_remote_items( $job, array_keys( $collected ), $failure, '' );
			return null;
		}

		if ( ! RemoteRules::fresh_estimate_fits( $estimate, $share, $job->paid ) ) {
			foreach ( array_keys( $collected ) as $item_id ) {
				$item = $this->items->find( $item_id );

				if ( null !== $item ) {
					$this->fail(
						$item,
						'sitechorus_estimate_changed',
						__( 'The price for these items rose since the estimate. Retry failed items to see the new price.', 'sitechorus' ),
						array(
							'share'  => $share,
							'needed' => $estimate->cost(),
						)
					);
				}
			}

			return null;
		}

		return array(
			'estimate_id' => $estimate->requests[0]['estimate_id'],
			'credits'     => $estimate->cost(),
		);
	}

	/**
	 * Submit a stored request and record what came of it.
	 *
	 * @param Job             $job         Run.
	 * @param RemoteJobSource $source      Source.
	 * @param JobRequest      $request     Request.
	 * @param bool            $may_requeue Whether a refused estimate sends its items again with a fresh one.
	 */
	private function submit_request( Job $job, RemoteJobSource $source, JobRequest $request, bool $may_requeue ): void {
		try {
			$remote = $source->send_request( $request->body, $request->idempotency_key );
		} catch ( SourceFailure $failure ) {
			$this->submit_failed( $job, $request, $failure, $may_requeue );
			return;
		}

		$this->requests->update(
			$request->id,
			array(
				'status'       => JobRequest::SUBMITTED,
				'reference'    => $remote->reference,
				'reserved'     => $remote->reserved,
				'submitted_at' => gmdate( 'Y-m-d H:i:s' ),
				'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + PollSchedule::delay( 0, 0, null, false ) ),
				'polls'        => 0,
			)
		);
		// The provider's own reservation is what counts now.
		$this->jobs->recount_spent( $job->id );
		$this->set_chunks( $request, JobItem::CHUNK_SUBMITTED );
	}

	/**
	 * A submission that failed. Refusals reserve nothing at the provider,
	 * so the request's credits are released; an answer that did not come
	 * (a timeout, a server error) leaves the request `dispatching` for the
	 * one identical resend; a rate limit waits and sends the same again.
	 *
	 * @param Job           $job         Run.
	 * @param JobRequest    $request     Request.
	 * @param SourceFailure $failure     Failure.
	 * @param bool          $may_requeue Whether a refused estimate sends its items again with a fresh one.
	 */
	private function submit_failed( Job $job, JobRequest $request, SourceFailure $failure, bool $may_requeue ): void {
		if ( 'sitechorus_rate_limited' === $failure->error_code ) {
			// Refused before any work: this send does not count as one whose outcome is unknown.
			$this->requests->update(
				$request->id,
				array(
					'sends'        => max( 0, $request->sends - 1 ),
					'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + max( 1, (int) ( $failure->details['retry_after'] ?? 30 ) ) ),
				)
			);
			return;
		}

		if ( $failure->retryable || SourceFailure::REASON_NO_ANSWER === $failure->reason() ) {
			// The provider may have received it; the same body with the same key goes again.
			$this->requests->update( $request->id, array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + self::BACKOFF[0] ) ) );
			return;
		}

		if ( SourceFailure::CHARGED_NO !== $failure->charged ) {
			$this->end_request( $request, JobRequest::FAILED, null );
			$this->fail_remote_items( $job, array_keys( $request->items ), $failure, $request->id );
			return;
		}

		// Nothing was reserved: the credits are released.
		$this->end_request( $request, JobRequest::FAILED, 0 );
		$this->jobs->recount_spent( $job->id );

		if ( 'sitechorus_estimate_changed' === $failure->error_code && $may_requeue ) {
			// The provider refused the estimate (expired, other inputs, exceeded): the items go again with a fresh one.
			foreach ( array_keys( $request->items ) as $item_id ) {
				$item = $this->items->find( $item_id );

				if ( null !== $item ) {
					$this->items->update(
						$item_id,
						array(
							'status' => JobItem::WAITING,
							'chunks' => self::without_request( $item->chunks, $request->id ),
						)
					);
				}
			}

			return;
		}

		$this->fail_remote_items( $job, array_keys( $request->items ), $failure, $request->id );

		// Missing credits or an ended connection stop the rest of the run too.
		if ( in_array( $failure->error_code, array( 'sitechorus_insufficient_credits', 'sitechorus_source_unavailable' ), true ) ) {
			$this->fail_remote_items( $job, array_map( static fn ( JobItem $item ): string => $item->id, $this->items->with_status( $job->id, JobItem::WAITING ) ), $failure, '' );
		}
	}

	/**
	 * The one safe resend of a request found `dispatching`: the same body
	 * with the same `Idempotency-Key`, so the provider returns its first
	 * answer when the first submission arrived. Once that was tried, or the
	 * replay window has passed, the items fail as unclear.
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param JobRequest      $request Request.
	 */
	private function resend( Job $job, RemoteJobSource $source, JobRequest $request ): void {
		$window = (int) strtotime( $request->created_at . ' UTC' ) + DAY_IN_SECONDS - HOUR_IN_SECONDS;

		if ( $request->sends >= 2 || '' === $request->body || time() > $window ) {
			$this->end_request( $request, JobRequest::FAILED, null );
			$this->fail_remote_items(
				$job,
				array_keys( $request->items ),
				SourceFailure::unclear( __( 'The run was interrupted while these items were sent, and they could not be sent again safely. They may have been translated and paid for, so they are not sent again. Retry the items to translate them anew.', 'sitechorus' ) ),
				$request->id
			);

			// A try of a paused run that ended unclear ends the pause: nothing tells whether the source is back, and the run no longer waits for this try.
			$run = $this->jobs->find( $job->id ) ?? $job;

			if ( null !== $run->paused && $run->paused->began_before( $request->created_at ) ) {
				$this->go_on( $run );
			}

			return;
		}

		$this->requests->update( $request->id, array( 'sends' => $request->sends + 1 ) );

		$this->submit_request( $job, $source, $this->requests->find( $request->id ) ?? $request, true );
	}

	/**
	 * Poll a submitted request once: store the results of every newly
	 * complete batch, apply the items whose results are in while the budget
	 * lasts, settle the request once the provider's job settled, and
	 * schedule the next poll. A request that made no progress for a day is
	 * cancelled at the provider first. One that did not settle within a day
	 * after it was stopped, because the provider does not answer or never
	 * finishes, is given up (`give_up_request()`).
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param JobRequest      $request Request.
	 * @param float           $start   When this action started.
	 * @return bool False when the budget ran out while applying.
	 */
	private function poll_remote( Job $job, RemoteJobSource $source, JobRequest $request, float $start ): bool {
		$now   = time();
		$since = (int) strtotime( (string) ( $request->last_progress_at ?? $request->submitted_at ?? $request->created_at ) . ' UTC' );
		$over  = '' !== $request->stop && $now - $since > DAY_IN_SECONDS;

		if ( '' === $request->stop && $now - $since > DAY_IN_SECONDS ) {
			$this->requests->update(
				$request->id,
				array(
					'stop'             => JobRequest::STOP_TIMEOUT,
					'last_progress_at' => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);
			$request = $this->requests->find( $request->id ) ?? $request;
		}

		try {
			if ( '' !== $request->stop && ! $request->stop_sent ) {
				$remote = $source->cancel_request( $request->reference );
				$this->requests->update( $request->id, array( 'stop_sent' => true ) );
			} else {
				$remote = $source->poll_request( $request->reference );
			}
		} catch ( SourceFailure $failure ) {
			$this->poll_failed( $job, $request, $failure, $over );
			return true;
		}

		$request  = $this->requests->find( $request->id ) ?? $request;
		$progress = $this->take_results( $job, $request, $remote );
		$applied  = $this->apply_received( $job, $source, $request, $start );

		if ( $remote->is_settled() ) {
			$this->settle( $job, $source, $request, $remote );
			return $applied;
		}

		if ( $over && $applied && ! $progress ) {
			$this->give_up_request( $job, $request );
			return true;
		}

		$submitted = (int) strtotime( (string) ( $request->submitted_at ?? $request->created_at ) . ' UTC' );
		$delay     = $remote->has_ended() ? 3 : PollSchedule::delay(
			$request->polls + 1,
			(float) ( $now - $submitted ),
			null === $request->last_progress_at ? null : (float) ( $now - (int) strtotime( $request->last_progress_at . ' UTC' ) ),
			$progress
		);

		$this->requests->update(
			$request->id,
			array(
				'polls'            => $request->polls + 1,
				'next_poll_at'     => gmdate( 'Y-m-d H:i:s', $now + $delay ),
				'last_progress_at' => $progress ? gmdate( 'Y-m-d H:i:s', $now ) : $request->last_progress_at,
			)
		);

		return $applied;
	}

	/**
	 * A poll or a cancel that failed. A request the provider no longer
	 * knows fails its items as unclear; with the connection ended, the
	 * waiting items fail and the request is polled again once the site is
	 * connected again; otherwise the next action tries again. Once a day
	 * passed after it was stopped, or without a connection to stop it with,
	 * it is given up.
	 *
	 * @param Job           $job     Run.
	 * @param JobRequest    $request Request.
	 * @param SourceFailure $failure Failure.
	 * @param bool          $over    Whether it was stopped a day ago or longer.
	 */
	private function poll_failed( Job $job, JobRequest $request, SourceFailure $failure, bool $over ): void {
		if ( SourceFailure::CHARGED_UNCLEAR === $failure->charged ) {
			$this->end_request( $request, JobRequest::FAILED, null );
			$this->fail_remote_items( $job, array_keys( $request->items ), $failure, $request->id );
			return;
		}

		$ended = 'sitechorus_source_unavailable' === $failure->error_code;

		if ( $ended ) {
			$this->fail_remote_items( $job, array_map( static fn ( JobItem $item ): string => $item->id, $this->items->with_status( $job->id, JobItem::WAITING ) ), $failure, '' );
		}

		if ( $over || ( $ended && JobRequest::STOP_TIMEOUT === $request->stop ) ) {
			$this->give_up_request( $job, $request );
			return;
		}

		$wait = $ended ? 5 * MINUTE_IN_SECONDS : max( self::BACKOFF[0], (int) ( $failure->details['retry_after'] ?? 30 ) );

		$this->requests->update( $request->id, array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + $wait ) ) );
	}

	/**
	 * Give up a request that can be neither collected nor cancelled: what
	 * the provider still does with it cannot be known and may be charged. Its
	 * items fail as unclear and are never sent again by themselves, what it
	 * reserved stays counted as spent, and the run goes on or ends. Items
	 * whose results are in are applied.
	 *
	 * @param Job        $job     Run.
	 * @param JobRequest $request Request.
	 */
	private function give_up_request( Job $job, JobRequest $request ): void {
		$open = array();

		foreach ( array_keys( $request->items ) as $item_id ) {
			$item  = $this->items->find( $item_id );
			$index = null === $item ? null : self::chunk_of( $item, $request->id );

			if ( null !== $item && null !== $index && JobItem::CHUNK_RECEIVED !== $item->chunks[ $index ]['state'] ) {
				$open[] = $item_id;
			}
		}

		$this->end_request( $request, JobRequest::FAILED, null );
		$this->fail_remote_items( $job, $open, new SourceFailure( 'sitechorus_source_failed', $this->day_sentence( $job ), SourceFailure::CHARGED_UNCLEAR, false, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) ), $request->id );
	}

	/**
	 * Store the results of every batch of the request that is complete and
	 * not stored yet: translated parts become received texts (checked like
	 * every source's answer), failed parts are recorded on the chunk so the
	 * item reports them. An item whose parts were all cancelled before
	 * anything was translated ends `cancelled`. An item whose parts all came
	 * back because the provider was unavailable goes back to `waiting`,
	 * without its share of this request, and the run pauses. A batch that
	 * misses parts that were sent stays submitted until the request
	 * settled, which says what was charged (`settle()`); then only what was
	 * translated of it is taken.
	 *
	 * @param Job        $job     Run.
	 * @param JobRequest $request Request.
	 * @param RemoteJob  $remote  The provider's job.
	 * @return bool Whether a batch was newly complete.
	 */
	private function take_results( Job $job, JobRequest $request, RemoteJob $remote ): bool {
		$progress = false;
		$answered = false;
		$down     = false;
		$arrived  = gmdate( 'Y-m-d H:i:s' );

		foreach ( array_keys( $request->items ) as $item_id ) {
			$item  = $this->items->find( $item_id );
			$batch = $remote->batch( $item_id );
			$index = null === $item ? null : self::chunk_of( $item, $request->id );

			if ( null === $item || null === $index || $item->is_final() || null === $batch || ! $batch['complete'] || JobItem::CHUNK_SUBMITTED !== $item->chunks[ $index ]['state'] ) {
				continue;
			}

			$sent    = $item->chunks[ $index ]['keys'];
			$missing = array_diff( $sent, array_column( $batch['parts'], 'key' ) );

			if ( array() !== $missing && ( ! $remote->is_settled() || ! in_array( RemoteJob::PART_TRANSLATED, array_column( $batch['parts'], 'status' ), true ) ) ) {
				continue;
			}

			if ( '' === $request->stop && RemoteRules::all_unavailable( $batch['parts'] ) && $this->jobs->can_pause() ) {
				// Decided per item and at once: such parts are never charged, so there is no need to wait for the request to settle.
				$this->items->update(
					$item_id,
					array(
						'status' => JobItem::WAITING,
						'chunks' => self::without_request( $item->chunks, $request->id ),
					)
				);
				$down     = true;
				$progress = true;
				continue;
			}

			$answered   = true;
			$segments   = $this->current_segments( $item );
			$received   = $item->received;
			$rejected   = array();
			$translated = 0;
			$cancelled  = 0;
			$uncharged  = 0;
			$left       = 0;

			foreach ( $batch['parts'] as $part ) {
				$segment = $segments[ $part['key'] ] ?? null;

				if ( RemoteJob::PART_TRANSLATED === $part['status'] && null !== $part['text'] ) {
					if ( null !== $segment && hash_equals( $segment->hash, $part['hash'] ) ) {
						$problems = Placeholders::problems( $segment, $part['text'] );

						if ( array() !== $problems ) {
							$rejected[] = array(
								'key'     => $part['key'],
								'hash'    => $part['hash'],
								'code'    => 'sitechorus_placeholder_mismatch',
								'message' => Labels::lost_sentence( Placeholders::kind_of( $segment ) ),
							);
							continue;
						}
					}

					// A text for an older version of the part is kept with its hash; planning never reuses it for the new one. It carries the instructions the request was built with.
					$received[ $part['key'] ] = array(
						'hash'        => $part['hash'],
						'text'        => $part['text'],
						'fingerprint' => $item->chunks[ $index ]['fingerprint'],
						'received_at' => $arrived,
					);
					++$translated;
					continue;
				}//end if

				if ( RemoteJob::PART_ERROR !== $part['status'] ) {
					$left += RemoteJob::PART_SKIPPED === $part['status'] ? 1 : 0;
					continue;
				}

				$code = RemoteRules::part_code( (string) $part['code'], JobRequest::STOP_TIMEOUT === $request->stop );

				if ( 'cancelled' === $code ) {
					++$cancelled;
				}

				if ( in_array( $part['code'], array( 'cancelled', RemoteRules::UNAVAILABLE ), true ) ) {
					++$uncharged;
				}

				$rejected[] = array(
					'key'     => $part['key'],
					'hash'    => $part['hash'],
					'code'    => $code,
					'message' => RemoteRules::part_message( $code ),
				);
			}//end foreach

			foreach ( $missing as $key ) {
				if ( isset( $segments[ $key ] ) ) {
					$rejected[] = array(
						'key'     => $key,
						'hash'    => $segments[ $key ]->hash,
						'code'    => 'sitechorus_invalid_answer',
						'message' => RemoteRules::part_message( 'sitechorus_invalid_answer' ),
					);
				}
			}

			$chunks                       = $item->chunks;
			$chunks[ $index ]             = self::with_state( $chunks[ $index ], JobItem::CHUNK_RECEIVED );
			$chunks[ $index ]['rejected'] = $rejected;
			$columns                      = array(
				'chunks'   => $chunks,
				'received' => $received,
			);

			if ( 0 === $translated && JobRequest::STOP_TIMEOUT === $request->stop ) {
				// Stopped after a day without progress, with nothing of it translated. The provider never charges parts it was stopped at or could not translate; any other part may have been charged.
				$spared = $uncharged > 0 && count( $sent ) === $uncharged + $left;
				$this->items->update( $item_id, $spared ? array( 'chunks' => self::without_request( $chunks, $request->id ) ) + $columns : $columns );
				$this->fail( $this->items->find( $item_id ) ?? $item, 'sitechorus_source_failed', $this->day_sentence( $job ), array( 'reason' => SourceFailure::REASON_NO_ANSWER ) + ( $spared ? array( 'charged' => SourceFailure::CHARGED_NO ) : array() ) );
				$progress = true;
				continue;
			}

			if ( 0 === $translated && $cancelled > 0 && count( $sent ) === $cancelled + $left ) {
				$columns = array(
					'status' => JobItem::CANCELLED,
					'chunks' => self::without_request( $chunks, $request->id ),
					'note'   => __( 'Stopped before it was translated. It was not charged.', 'sitechorus' ),
				) + $columns;
			}

			$this->items->update( $item_id, $columns );
			$progress = true;
		}//end foreach

		if ( $answered || $down ) {
			$this->follow_outage( $job, $request, $answered, $down );
		}

		return $progress;
	}

	/**
	 * End, start or extend the run's pause after a poll. A try that brought
	 * anything back ends it, and one try makes it longer once. The request
	 * that made the run pause was sent before, so whatever it still brings
	 * back changes nothing.
	 *
	 * @param Job        $job      Run.
	 * @param JobRequest $request  The request polled.
	 * @param bool       $answered Whether an item came back with an answer.
	 * @param bool       $down     Whether an item came back because the provider was unavailable.
	 */
	private function follow_outage( Job $job, JobRequest $request, bool $answered, bool $down ): void {
		$job = $this->jobs->find( $job->id ) ?? $job;

		if ( $answered && null !== $job->paused && $job->paused->began_before( $request->created_at ) ) {
			$this->go_on( $job );
			$job = $this->jobs->find( $job->id ) ?? $job;
		}

		if ( $down && ! $job->cancel_requested && ( null === $job->paused || $job->paused->waits_for( $request->created_at ) ) ) {
			$this->pause( $job );
		}
	}

	/**
	 * Apply the items of a request whose results are stored, in the order
	 * they were sent, through the same paths as every source, while the
	 * budget lasts.
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param JobRequest      $request Request.
	 * @param float           $start   When this action started.
	 * @return bool False when the budget ran out first.
	 */
	private function apply_received( Job $job, RemoteJobSource $source, JobRequest $request, float $start ): bool {
		foreach ( array_keys( $request->items ) as $item_id ) {
			$item  = $this->items->find( $item_id );
			$index = null === $item ? null : self::chunk_of( $item, $request->id );

			if ( null === $item || null === $index || $item->is_final() || JobItem::CHUNK_RECEIVED !== $item->chunks[ $index ]['state'] ) {
				continue;
			}

			if ( ( $this->clock )() - $start >= $this->budget ) {
				// What is left is applied by the next action.
				$this->items->update( $item->id, array( 'status' => JobItem::WAITING ) );
				return false;
			}

			$this->process( $job, $source, $item, $start );
		}

		return true;
	}

	/**
	 * Apply the waiting items whose results are in already, because an
	 * earlier action's budget ran out before them, while the run is paused.
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param array           $waiting Waiting items.
	 * @phpstan-param list<JobItem> $waiting
	 * @param float           $start   When this action started.
	 * @return bool False when the budget ran out again.
	 */
	private function apply_waiting( Job $job, RemoteJobSource $source, array $waiting, float $start ): bool {
		$applied = false;

		foreach ( $waiting as $item ) {
			if ( ! $item->has_results() ) {
				continue;
			}

			if ( $applied && ( $this->clock )() - $start >= $this->budget ) {
				return false;
			}

			$this->process( $job, $source, $item, $start );
			$applied = true;
		}

		return true;
	}

	/**
	 * Settle a request whose job settled at the provider: items it did not
	 * hand back fail, uncharged only when it charged nothing for the whole
	 * request, the run's spent amount for the request becomes what was
	 * charged (the rest is released), the account facts are read again and
	 * the stored body is deleted.
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param JobRequest      $request Request.
	 * @param RemoteJob       $remote  The provider's job.
	 */
	private function settle( Job $job, RemoteJobSource $source, JobRequest $request, RemoteJob $remote ): void {
		$paid = (int) $remote->charged > 0 || (int) $remote->free_used > 0;

		foreach ( array_keys( $request->items ) as $item_id ) {
			$item  = $this->items->find( $item_id );
			$index = null === $item ? null : self::chunk_of( $item, $request->id );

			if ( null !== $item && null !== $index && ! $item->is_final() && JobItem::CHUNK_SUBMITTED === $item->chunks[ $index ]['state'] ) {
				$this->fail_remote_items(
					$job,
					array( $item_id ),
					new SourceFailure(
						'sitechorus_source_failed',
						JobRequest::STOP_TIMEOUT === $request->stop ? $this->day_sentence( $job ) : __( 'The source ended the request without translating this item. Retry failed items.', 'sitechorus' ),
						$paid ? SourceFailure::CHARGED_UNCLEAR : SourceFailure::CHARGED_NO,
						false,
						array( 'reason' => SourceFailure::REASON_NO_ANSWER )
					),
					$request->id
				);
			}
		}

		$charged = (int) $remote->charged;

		$this->end_request(
			$request,
			RemoteJob::CANCELLED === $remote->status ? JobRequest::CANCELLED : ( RemoteJob::FAILED === $remote->status ? JobRequest::FAILED : JobRequest::FINISHED ),
			$charged
		);
		// What was charged replaces the reservation; the rest is released.
		$this->jobs->recount_spent( $job->id );

		$run = $this->jobs->find( $job->id ) ?? $job;

		if ( null !== $run->paused && $run->paused->waits_for( $request->created_at ) ) {
			// A try that ended without saying the source is still down.
			$this->go_on( $run );
		}

		$source->after_settlement();
	}

	/**
	 * Stop a request while the source is disconnected: cancel it at the
	 * provider, read it once more, apply what it finished, and stop the
	 * items it still works on.
	 *
	 * @param Job             $job     Run.
	 * @param RemoteJobSource $source  Source.
	 * @param JobRequest      $request Request.
	 */
	private function stop_for_disconnect( Job $job, RemoteJobSource $source, JobRequest $request ): void {
		if ( JobRequest::DISPATCHING === $request->status ) {
			$this->end_request( $request, JobRequest::FAILED, null );
			$this->fail_remote_items( $job, array_keys( $request->items ), SourceFailure::unclear( __( 'The source was disconnected while these items were sent. They may have been translated and paid for, so they are not sent again. Retry the items to translate them anew.', 'sitechorus' ) ), $request->id );
			return;
		}

		$this->requests->update( $request->id, array( 'stop' => JobRequest::STOP_DISCONNECT ) );
		$remote = null;

		try {
			$remote = $source->cancel_request( $request->reference );
			$this->requests->update( $request->id, array( 'stop_sent' => true ) );

			if ( ! $remote->is_settled() ) {
				$remote = $source->poll_request( $request->reference );
			}
		} catch ( SourceFailure $failure ) {
			unset( $failure );
		}

		$request = $this->requests->find( $request->id ) ?? $request;

		if ( null !== $remote ) {
			$this->take_results( $job, $request, $remote );
			$this->apply_received( $job, $source, $request, ( $this->clock )() );
		}

		if ( null !== $remote && $remote->is_settled() ) {
			$this->settle( $job, $source, $request, $remote );
			return;
		}

		foreach ( array_keys( $request->items ) as $item_id ) {
			$item = $this->items->find( $item_id );

			if ( null !== $item && ! $item->is_final() ) {
				$this->items->update(
					$item_id,
					array(
						'status' => JobItem::CANCELLED,
						'chunks' => self::close_chunk( $item->chunks, $request->id, JobItem::CHUNK_UNCLEAR ),
						'note'   => __( 'Stopped when the source was disconnected. What it finished afterwards is not applied.', 'sitechorus' ),
					)
				);
			}
		}

		// What it reserved stays counted: the provider settles it without this site.
		$this->end_request( $request, JobRequest::CANCELLED, null );
	}

	/**
	 * Items left running without a request in flight (a request that ended
	 * before they were applied) are applied by the next pass; any other
	 * item still running is settled here, so the run can end.
	 *
	 * @param Job $job Run.
	 */
	private function settle_strays( Job $job ): void {
		foreach ( $this->items->with_status( $job->id, JobItem::RUNNING ) as $item ) {
			$this->fail( $item, 'sitechorus_run_interrupted', __( 'The run was interrupted while working on this item several times, so it was stopped. Nothing was sent twice.', 'sitechorus' ) );
		}
	}

	/**
	 * End a request: its final status, what was charged (null leaves the
	 * reserved credits counted), no next poll and no stored body.
	 *
	 * @param JobRequest $request Request.
	 * @param string     $status  `finished`, `failed` or `cancelled`.
	 * @param int|null   $charged Credits charged.
	 */
	private function end_request( JobRequest $request, string $status, ?int $charged ): void {
		$this->requests->update(
			$request->id,
			array(
				'status'       => $status,
				'charged'      => $charged,
				'body'         => '',
				'next_poll_at' => null,
			)
		);
	}

	/**
	 * Fail items of a remote request with a source failure, in SiteChorus's
	 * run codes: an ended connection is `sitechorus_source_connection_ended`.
	 * The chunk of the request is closed: unclear when the outcome may have
	 * been paid for, else removed.
	 *
	 * @param Job           $job        Run.
	 * @param array         $item_ids   Items.
	 * @phpstan-param list<string> $item_ids
	 * @param SourceFailure $failure    Failure.
	 * @param string        $request_id The request, empty when the items were not sent.
	 */
	private function fail_remote_items( Job $job, array $item_ids, SourceFailure $failure, string $request_id ): void {
		unset( $job );

		$code    = 'sitechorus_source_unavailable' === $failure->error_code ? 'sitechorus_source_connection_ended' : $failure->error_code;
		$message = 'sitechorus_source_connection_ended' === $code && UnSparSource::REASON_NOT_CONNECTED === $failure->reason() ? __( 'The UnSpar connection stopped working.', 'sitechorus' ) : $failure->getMessage();
		$details = $failure->details + array( 'charged' => $failure->charged );

		foreach ( $item_ids as $item_id ) {
			$item = $this->items->find( $item_id );

			if ( null === $item || $item->is_final() ) {
				continue;
			}

			// An item that went back to waiting is no longer part of the request.
			if ( '' !== $request_id && null === self::chunk_of( $item, $request_id ) ) {
				continue;
			}

			if ( '' !== $request_id ) {
				$this->items->update( $item_id, array( 'chunks' => self::close_chunk( $item->chunks, $request_id, SourceFailure::CHARGED_NO === $failure->charged ? null : JobItem::CHUNK_UNCLEAR ) ) );
				$item = $this->items->find( $item_id ) ?? $item;
			}

			$this->fail( $item, $code, $message, $details );
		}
	}

	/**
	 * Give the chunks of a request's items another state.
	 *
	 * @param JobRequest $request Request.
	 * @param string     $state   State.
	 */
	private function set_chunks( JobRequest $request, string $state ): void {
		foreach ( array_keys( $request->items ) as $item_id ) {
			$item  = $this->items->find( $item_id );
			$index = null === $item ? null : self::chunk_of( $item, $request->id );

			if ( null !== $item && null !== $index ) {
				$chunks           = $item->chunks;
				$chunks[ $index ] = self::with_state( $chunks[ $index ], $state );
				$this->items->update( $item_id, array( 'chunks' => $chunks ) );
			}
		}
	}

	/**
	 * The index of an item's chunk of a request, null when it has none.
	 *
	 * @param JobItem $item       Item.
	 * @param string  $request_id Request ID.
	 * @return int|null
	 */
	private static function chunk_of( JobItem $item, string $request_id ): ?int {
		foreach ( $item->chunks as $index => $chunk ) {
			if ( $request_id === $chunk['request'] ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * The chunks with a request's chunk closed: another state, or removed.
	 *
	 * @param array       $chunks     Chunks.
	 * @phpstan-param list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}> $chunks
	 * @param string      $request_id Request ID.
	 * @param string|null $state      New state, null to remove the chunk.
	 * @return list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}>
	 */
	private static function close_chunk( array $chunks, string $request_id, ?string $state ): array {
		$closed = array();

		foreach ( $chunks as $chunk ) {
			if ( $request_id !== $chunk['request'] || JobItem::CHUNK_RECEIVED === $chunk['state'] ) {
				$closed[] = $chunk;
			} elseif ( null !== $state ) {
				$closed[] = self::with_state( $chunk, $state );
			}
		}

		return $closed;
	}

	/**
	 * The chunks without a request's chunk.
	 *
	 * @param array  $chunks     Chunks.
	 * @phpstan-param list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}> $chunks
	 * @param string $request_id Request ID.
	 * @return list<array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}>
	 */
	private static function without_request( array $chunks, string $request_id ): array {
		return array_values( array_filter( $chunks, static fn ( array $chunk ): bool => $request_id !== $chunk['request'] ) );
	}

	/**
	 * Hand an item's batch to the request being built, or, when its results
	 * are in, say what to report with them: parts longer than the provider
	 * accepts (`sitechorus_part_too_long`, never sent), parts the request
	 * did not answer because the original changed meanwhile, and parts
	 * stopped before they were translated (counted apart, not failures).
	 *
	 * @param RemoteJobSource  $source   Source.
	 * @param JobItem          $item     Item.
	 * @param TranslationBatch $batch   Parts that still need a text.
	 * @param array            $answered Parts answered unusably before, by key.
	 * @phpstan-param array<string,array{key:string,code:string,message:string,details:array<string,mixed>}> $answered
	 * @return array{rejected:list<array<string,mixed>>,stopped:int}|null Null when the batch went into the request.
	 */
	private function hand_off( RemoteJobSource $source, JobItem $item, TranslationBatch $batch, array $answered ): ?array {
		$long = RemoteRequests::too_long( $batch, $source->request_limits()['characters'] );
		$rest = $batch->without( $long );

		if ( null !== $this->collector && ! $rest->is_empty() ) {
			$this->collector[ $item->id ] = $rest->with_id( $item->id );
			return null;
		}

		$rejected = array();
		$stopped  = 0;

		foreach ( $answered as $entry ) {
			if ( 'cancelled' === $entry['code'] ) {
				++$stopped;
				continue;
			}

			$rejected[] = $entry;
		}

		foreach ( $long as $key ) {
			$rejected[] = array(
				'key'     => $key,
				'code'    => 'sitechorus_part_too_long',
				'message' => RemoteRules::part_message( 'sitechorus_part_too_long' ),
				'details' => array(),
			);
		}

		foreach ( $rest->keys() as $key ) {
			$rejected[] = array(
				'key'     => $key,
				'code'    => 'sitechorus_translation_changed',
				'message' => RemoteRules::part_message( 'sitechorus_translation_changed' ),
				'details' => array(),
			);
		}

		return array(
			'rejected' => $rejected,
			'stopped'  => $stopped,
		);
	}

	/**
	 * After an item of a cancelled request was applied: when parts were
	 * stopped before they were translated, a finished item ends `cancelled`
	 * with a note that says what was applied.
	 *
	 * @param JobItem $item    Item.
	 * @param int     $stopped Parts stopped.
	 * @return bool Always true: the item is done for this action.
	 */
	private function stopped_parts( JobItem $item, int $stopped ): bool {
		$current = $this->items->find( $item->id );

		if ( $stopped > 0 && null !== $current && in_array( $current->status, array( JobItem::DONE, JobItem::KEPT_FOR_DECISION, JobItem::PENDING_UPDATE ), true ) ) {
			$this->items->update(
				$item->id,
				array(
					'status' => JobItem::CANCELLED,
					'note'   => sprintf(
						/* translators: 1: Number of parts applied, 2: Number of parts stopped. */
						_n( 'Stopped. %1$d part was translated and applied; %2$d part was not translated and not charged.', 'Stopped. %1$d parts were translated and applied; %2$d parts were not translated and not charged.', $stopped, 'sitechorus' ),
						$current->parts_updated,
						$stopped
					),
				)
			);
		}

		return true;
	}

	/**
	 * The source's parts of an item as they are now, by key, to check what
	 * came back against.
	 *
	 * @param JobItem $item Item.
	 * @return array<string,Segment>
	 */
	private function current_segments( JobItem $item ): array {
		try {
			if ( $item->is_string() ) {
				$segments = ( new StringParts() )->segments( ( new StringsService() )->string( $item->source_post ), $item->edition );
			} elseif ( $item->is_media() ) {
				$attachment = get_post( $item->source_post );
				$segments   = $attachment instanceof WP_Post ? ( new MediaParts() )->segments( $attachment, $item->media_fields() ) : array();
			} elseif ( $item->is_term() ) {
				$term     = get_term( $item->source_post );
				$segments = $term instanceof WP_Term ? ( new TermParts() )->segment( $term, true )->segments() : array();
			} else {
				$post     = get_post( $item->source_post );
				$segments = ! $post instanceof WP_Post ? array() : ( JobItem::ACTION_CREATE === $item->action ? ( new PostSegmenter() )->segment( $post, true )->segments() : $this->sync->tracking()->snapshot( $post )->segments() );
			}
		} catch ( Throwable $error ) {
			unset( $error );
			return array();
		}

		$by_key = array();

		foreach ( $segments as $segment ) {
			$by_key[ $segment->key ] = $segment;
		}

		return $by_key;
	}

	/**
	 * "UnSpar did not finish these items within a day. Retry failed items."
	 *
	 * @param Job $job Run.
	 * @return string
	 */
	private function day_sentence( Job $job ): string {
		/* translators: %s: Source name, such as "UnSpar". */
		return sprintf( __( '%s did not finish these items within a day. Retry failed items.', 'sitechorus' ), $this->sources->find( $job->source )?->label() ?? $job->source );
	}
}
