<?php
/**
 * Estimates, starts, lists and cancels translation runs.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\RemoteEstimate;
use SiteChorus\Sources\RemoteJobSource;
use SiteChorus\Sources\RemoteRequests;
use SiteChorus\Sources\Source;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobRequestsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;

/**
 * The service behind `POST /jobs/estimate`, `POST /jobs`, the one-post
 * runs (translate a post or a term, update now, take) and WP-CLI.
 *
 * An estimate is stored as a job in state `estimated`, valid for one hour
 * and bound to the caller (user and connection), the source, the editions,
 * the operation (with the part of a `take`), the creation status and the
 * resolved items with each source's state. Starting a paid run needs it:
 *
 * 1. without `confirm_estimate`: `sitechorus_estimate_required` (unless the
 *    site setting runs paid jobs without confirmation); after an hour:
 *    `sitechorus_estimate_expired`;
 * 2. every bound input must match: else `sitechorus_estimate_mismatch`;
 * 3. the selection is resolved again: when any item's source changed, the
 *    items differ or other texts of earlier runs are reused (after a change
 *    of the notes, for example), `sitechorus_estimate_changed` with a new
 *    estimate;
 * 4. the estimate is consumed atomically into the queued run, so a second
 *    use answers `sitechorus_estimate_used`.
 *
 * The run's estimate is then reserved against the source's monthly cap.
 * A dry run with a paid source stores an estimate and changes nothing
 * else; it is the one exception to "dry runs change nothing".
 *
 * A source that prices whole requests at its provider
 * (`Sources\RemoteJobSource`, such as UnSpar) is planned the same way;
 * then each item's batch (its ID as `batch_id`, without the parts longer
 * than the provider accepts) is priced at the provider once per request
 * (`estimate_requests()`), because a person or tool asked for a price:
 * `POST /jobs/estimate`, `preview()` and a dry run of `POST /jobs`. The
 * requests stay within the provider's limits and byte budget; a request
 * its server still refuses as too large is split while the run is
 * estimated, and a page too large even alone is planned as skipped with a
 * note that names it. The stored estimate keeps the requests (`remote`:
 * per request the item IDs, the provider's `estimate_id`, credits,
 * billable and free words, the expiry and the request's fingerprint, and
 * the pages left out as too large), and the run's cost is their sum. A
 * start with `confirm_estimate` makes no call to the provider: it plans
 * again, compares the binding (the planned items and the run options,
 * never the provider's `estimate_id`), and takes over the stored
 * requests and item IDs, which the runner then submits, and skips the
 * pages left out as too large again, so they are never sent. Items of such a
 * run carry no money of their own; the run's `reserved` and `spent` do.
 * When the account cannot pay the whole run but its free words cover a
 * part, the estimate offers that part (`free_run`) with its own stored
 * estimate.
 *
 * @phpstan-type Prepared array{source:Source,editions:list<string>,creation_status:string,items:list<PlannedItem>,skipped_unsupported:int,estimate:array<string,mixed>,binding:string,amount:int,options:array<string,string>,ids:array<string,string>,remote:RemoteEstimate|null}
 */
final class JobService {

	/**
	 * How long an estimate can confirm a run, in seconds.
	 */
	public const ESTIMATE_LIFETIME = HOUR_IN_SECONDS;

	public const ACTION = 'start_run';

	/**
	 * How a request is priced: locally, without contacting a provider (a
	 * confirmed start); at the provider after the source's real readiness
	 * check (estimates, previews, dry runs, starts without confirmation);
	 * or at the provider without another readiness check (the subsets of
	 * a free run, priced right after the full estimate).
	 */
	public const PRICE_LOCAL  = 'local';
	public const PRICE_REMOTE = 'remote';
	public const PRICE_QUIET  = 'quiet';

	/**
	 * How many times a free run's subset is made smaller when the provider
	 * still asks credits for it.
	 */
	public const FREE_RUN_RETRIES = 3;

	/**
	 * Most items an estimate lists among those it leaves out; the others
	 * are counted in `left_out_more`.
	 */
	public const LEFT_OUT_LIMIT = 50;

	/**
	 * The order in which an estimate lists the items it leaves out.
	 */
	public const LEFT_OUT_ORDER = array( JobItem::FAILED, JobItem::KEPT_FOR_DECISION, JobItem::LEFT_OUTDATED, JobItem::SKIPPED );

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
	 * Item planner.
	 *
	 * @var ItemPlanner
	 */
	private ItemPlanner $planner;

	/**
	 * Selection resolver.
	 *
	 * @var SelectionResolver
	 */
	private SelectionResolver $resolver;

	/**
	 * Spending caps.
	 *
	 * @var SpendingCaps
	 */
	private SpendingCaps $caps;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Runs as data.
	 *
	 * @var JobView
	 */
	private JobView $view;

	/**
	 * The runner, for scheduling and finishing.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Create the service.
	 *
	 * @param JobsTable|null         $jobs     Jobs.
	 * @param JobItemsTable|null     $items    Job items.
	 * @param Registry|null          $sources  Sources.
	 * @param ItemPlanner|null       $planner  Item planner.
	 * @param SpendingCaps|null      $caps     Spending caps.
	 * @param Policy|null            $policy   Permission policy.
	 * @param SettingsStore|null     $settings Settings.
	 * @param Runner|null            $runner   Runner.
	 * @param SelectionResolver|null $resolver Selection resolver.
	 */
	public function __construct( ?JobsTable $jobs = null, ?JobItemsTable $items = null, ?Registry $sources = null, ?ItemPlanner $planner = null, ?SpendingCaps $caps = null, ?Policy $policy = null, ?SettingsStore $settings = null, ?Runner $runner = null, ?SelectionResolver $resolver = null ) {
		$this->jobs     = $jobs ?? new JobsTable();
		$this->items    = $items ?? new JobItemsTable();
		$this->sources  = $sources ?? new Registry();
		$this->policy   = $policy ?? new Policy();
		$this->planner  = $planner ?? new ItemPlanner( null, null, $this->policy );
		$this->settings = $settings ?? new SettingsStore();
		$this->caps     = $caps ?? new SpendingCaps( $this->jobs, $this->settings );
		$this->editions = new EditionRegistry();
		$this->activity = new ActivityLog();
		$this->view     = new JobView( $this->editions, $this->sources, $this->policy, $this->items );
		$this->runner   = $runner ?? new Runner( $this->jobs, $this->items, $this->sources );
		$this->resolver = $resolver ?? new SelectionResolver( null, $this->jobs, $this->items );
	}

	/**
	 * `POST /jobs/estimate`: what a run would send and cost, stored for an
	 * hour so a start can confirm it.
	 *
	 * @param Actor      $actor   Who asks.
	 * @param RunRequest $request Request.
	 * @return array<string,mixed>
	 */
	public function estimate( Actor $actor, RunRequest $request ): array {
		$this->policy->require_run_translations( $actor );

		$request  = $this->with_retried_operation( $request );
		$prepared = $this->prepare( $actor, $request, self::PRICE_REMOTE );
		$prepared = $this->with_remote_offers( $actor, $request, $prepared );
		$job      = $this->store_estimate( $actor, $request, $prepared );

		return $this->view->estimate( $job, $actor );
	}

	/**
	 * What an estimate would say, without storing it (a dry run of
	 * `POST /jobs/estimate`).
	 *
	 * @param Actor      $actor   Who asks.
	 * @param RunRequest $request Request.
	 * @return array<string,mixed>
	 */
	public function preview( Actor $actor, RunRequest $request ): array {
		$this->policy->require_run_translations( $actor );

		$request  = $this->with_retried_operation( $request );
		$prepared = $this->prepare( $actor, $request, self::PRICE_REMOTE );
		$estimate = $this->unstored_estimate( $actor, $request, $prepared );

		return $estimate + array( 'summary' => $this->dry_run_summary( $prepared, $prepared['source']->capabilities()->paid, $estimate, $request->operation ) );
	}

	/**
	 * Start a run: `POST /jobs` and the one-post runs. A dry run returns the
	 * estimate (stored when the source is paid) and starts nothing.
	 *
	 * @param Actor      $actor   Who starts it.
	 * @param RunRequest $request Request.
	 * @param bool       $dry_run Only estimate.
	 * @param bool       $single  Whether one post is translated: a refused item refuses the request, and nothing to do starts no run.
	 * @return array<string,mixed>
	 * @throws ServiceError When the run cannot start.
	 */
	public function start( Actor $actor, RunRequest $request, bool $dry_run, bool $single = false ): array {
		$this->policy->require_run_translations( $actor );

		$request   = $this->with_retried_operation( $request );
		$automatic = $request->is_automatic() && null === $request->confirm_estimate;

		// A confirmed start only compares with the stored estimate, so it asks no provider for a price.
		$prepared = $this->prepare( $actor, $request, null !== $request->confirm_estimate && ! $dry_run ? self::PRICE_LOCAL : self::PRICE_REMOTE );
		$source   = $prepared['source'];
		$paid     = $source->capabilities()->paid;
		$work     = array_values( array_filter( $prepared['items'], static fn ( PlannedItem $item ): bool => $item->is_work() ) );

		// An automatic run that the account cannot pay would only fail at the provider.
		if ( $automatic && array() !== $work && (int) ( $prepared['estimate']['credits_missing'] ?? 0 ) > 0 ) {
			$refusal = ServiceError::refused(
				'sitechorus_insufficient_credits',
				RunRequest::AUTOMATIC_NEW === $request->automatic
					/* translators: %s: Source name. */
					? sprintf( __( 'There are not enough credits at %s for this translation, so it was not started.', 'sitechorus' ), $source->label() )
					/* translators: %s: Source name. */
					: sprintf( __( 'There are not enough credits at %s for this update, so it was not started.', 'sitechorus' ), $source->label() ),
				array(
					'source'          => $source->id(),
					'credits_missing' => (int) $prepared['estimate']['credits_missing'],
					'purchase_url'    => $prepared['estimate']['purchase_url'] ?? null,
				)
			);
			throw $refusal;
		}

		$item = $single ? ( $prepared['items'][0] ?? null ) : null;

		if ( null !== $item && null !== $item->error ) {
			throw $item->error;
		}

		$confirmed = null;

		// An estimate's ID binds every source to exactly the estimate's items; it is checked before the answer that there is nothing to do, so an estimate whose items were done since answers that it changed.
		if ( null !== $request->confirm_estimate && ! $dry_run ) {
			$confirmed = $this->confirmed_estimate( $actor, $request, $prepared );
			$prepared  = $this->take_over_requests( $confirmed, $prepared );
			$work      = array_values( array_filter( $prepared['items'], static fn ( PlannedItem $item ): bool => $item->is_work() ) );
		}

		if ( array() === $prepared['items'] ) {
			return $this->nothing_to_do( $actor, $request, $prepared, $dry_run, JobView::nothing_matches() );
		}

		// A post that is up to date still has its images filled, as in every run that translates posts.
		if ( null !== $item && ! $item->is_work() && array() === $work ) {
			return $this->nothing_to_do( $actor, $request, $prepared, $dry_run, $item->note );
		}

		if ( $dry_run ) {
			$estimate = $paid ? $this->view->estimate( $this->store_estimate( $actor, $request, $this->with_remote_offers( $actor, $request, $prepared ) ), $actor ) : $this->unstored_estimate( $actor, $request, $prepared );

			return array(
				'action'   => self::ACTION,
				'dry_run'  => true,
				'changed'  => array() !== $work,
				'job'      => null,
				'estimate' => $estimate,
				'reserved' => $paid ? $prepared['amount'] : 0,
				'cost'     => null,
				'summary'  => $this->dry_run_summary( $prepared, $paid, $estimate, $request->operation ),
			);
		}

		// Without an estimate's ID, only a paid source with something to translate needs one. An automatic run needs none: turning its feature on confirmed it.
		if ( null === $confirmed && $paid && ! $automatic && ! self::sends_nothing( $work ) && ! $this->settings->get()->run_paid_jobs_without_confirmation ) {
			$refusal = JobErrors::estimate_required( $source->id() );
			throw $refusal;
		}

		if ( $automatic ) {
			// Which feature started it, so its title and Activity lines tell an update from a new translation.
			$prepared['estimate']['automatic'] = $request->automatic;
		}

		$job_id = $confirmed ?? Ulid::generate()->to_string();
		$create = function () use ( $actor, $request, $prepared, $confirmed, $job_id ): void {
			$columns = array(
				'reserved'        => $prepared['amount'],
				'estimate'        => $prepared['estimate'],
				'creation_status' => $prepared['creation_status'],
				'selection'       => $request->selection->to_array(),
			);

			if ( null !== $confirmed ) {
				if ( ! $this->jobs->consume_estimate( $job_id, $columns ) ) {
					$refusal = self::estimate_used( $job_id );
					throw $refusal;
				}

				return;
			}

			$this->jobs->insert( $this->new_job( $actor, $request, $prepared, $job_id, Job::QUEUED ) );
		};

		if ( $paid ) {
			$this->caps->reserve( $source->id(), $prepared['amount'], $source->capabilities()->unit, $create );
		} else {
			$create();
		}

		$this->items->insert_all( self::job_items( $job_id, $prepared['items'], $paid && ! $source instanceof RemoteJobSource, $prepared['ids'] ) );

		$job = $this->jobs->find( $job_id );

		if ( null === $job ) {
			$refusal = JobErrors::not_found( $job_id );
			throw $refusal;
		}

		$title = $this->view->title( $job, count( $prepared['items'] ) );

		$this->activity->record(
			$actor,
			'run_started',
			// An automatic run's title says what started it, and the Activity screen adds who turned it on.
			Actor::CHANNEL_AUTOMATIC === $actor->channel
				/* translators: %s: Run title, such as "Automatic update of "Pricking out" in German with WordPress AI". */
				? sprintf( __( '%s.', 'sitechorus' ), $title )
				/* translators: %s: Run title, such as "12 posts into German with WordPress AI". */
				: sprintf( __( 'Started a run: %s.', 'sitechorus' ), $title ),
			null,
			implode( ',', $prepared['editions'] ),
			'',
			array(
				'job'      => $job->id,
				'source'   => $job->source,
				'items'    => count( $prepared['items'] ),
				'words'    => (int) $prepared['estimate']['words'],
				'reserved' => $prepared['amount'],
			)
		);

		// Nobody chose By hand for one update that needs no new text, so the next translation does not start with it.
		if ( ! $automatic && ! ( $single && ManualSource::ID === $source->id() && JobItem::ACTION_UPDATE === $work[0]->action ) ) {
			RunChoices::remember( $actor->user_id, $source->id(), $prepared['editions'], ManualSource::ID === $source->id() ? null : $prepared['creation_status'] );
		}

		// A run that translates a language again settles its offer to translate it again.
		if ( $request->is_again() ) {
			foreach ( $prepared['editions'] as $edition ) {
				TranslateAgainOffers::forget( $edition );
			}
		}

		if ( array() === $work ) {
			$this->runner->finish( $job );
		} else {
			Runner::schedule( $job->id );
			// A remote source answers later: its first request goes out now, not with the next WP-Cron.
			QueueKick::maybe_dispatch( $job, $this->sources );
		}

		$job = $this->jobs->find( $job_id ) ?? $job;

		return array(
			'action'   => self::ACTION,
			'dry_run'  => false,
			'changed'  => true,
			'job'      => $this->view->job( $job, $this->items->counts( $job->id ), null, $actor ),
			'estimate' => $this->view->estimate( $job, $actor ),
			'reserved' => $job->reserved,
			'cost'     => $job->cost,
		);
	}

	/**
	 * An estimate as the answers show it, without storing it: no ID and no
	 * expiry, with the title of the run it describes.
	 *
	 * @param Actor      $actor    Who asks.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Resolved request.
	 * @phpstan-param Prepared $prepared
	 * @return array<string,mixed>
	 */
	private function unstored_estimate( Actor $actor, RunRequest $request, array $prepared ): array {
		$estimate               = $this->view->estimate( $this->new_job( $actor, $request, $prepared, '', Job::ESTIMATED ), $actor );
		$estimate['id']         = null;
		$estimate['expires_at'] = null;

		return $estimate;
	}

	/**
	 * The answer when a request starts no run.
	 *
	 * @param Actor      $actor    Who asks.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Resolved request.
	 * @phpstan-param Prepared $prepared
	 * @param bool       $dry_run  Whether it is a dry run.
	 * @param string     $note     Why, in a sentence.
	 * @return array<string,mixed>
	 */
	private function nothing_to_do( Actor $actor, RunRequest $request, array $prepared, bool $dry_run, string $note ): array {
		// The estimate says why too, as one from `POST /jobs/estimate` does.
		$estimate         = $this->unstored_estimate( $actor, $request, $prepared );
		$estimate['note'] = $note;

		return array(
			'action'   => self::ACTION,
			'dry_run'  => $dry_run,
			'changed'  => false,
			'job'      => null,
			'estimate' => $estimate,
			'reserved' => 0,
			'cost'     => null,
			'note'     => $note,
			'summary'  => array( $note ),
		);
	}

	/**
	 * `GET /jobs`: runs, newest first.
	 *
	 * @param Actor       $actor  Who reads.
	 * @param string|null $status Only runs with this status.
	 * @param int         $limit  Page size.
	 * @param string|null $before The last run of the previous page.
	 * @return array{items:list<array<string,mixed>>,next:string|null}
	 * @throws ServiceError For an unknown status.
	 */
	public function list( Actor $actor, ?string $status, int $limit, ?string $before ): array {
		$this->policy->require_run_translations( $actor );

		if ( null !== $status && ( ! in_array( $status, Job::STATUSES, true ) || Job::ESTIMATED === $status ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Filter runs by queued, running, done, cancelled or failed.', 'sitechorus' ),
				array( 'params' => array( 'status' => __( 'Not a run status.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		return $this->page( $actor, null === $status ? array() : array( $status ), $limit, $before );
	}

	/**
	 * Runs with one of several statuses, newest first: the Jobs screen's
	 * "Running" lists queued and running runs.
	 *
	 * @param Actor       $actor    Who reads.
	 * @param array       $statuses Run statuses; empty for every run.
	 * @phpstan-param list<string> $statuses
	 * @param int         $limit    Page size.
	 * @param string|null $before   The last run of the previous page, null for the first page.
	 * @return array{items:list<array<string,mixed>>,next:string|null}
	 */
	public function page( Actor $actor, array $statuses, int $limit, ?string $before ): array {
		$this->policy->require_run_translations( $actor );

		$limit = max( 1, min( 200, $limit ) );
		$jobs  = $this->jobs->page( array_values( array_intersect( $statuses, Job::STATUSES ) ), $limit + 1, $before );
		$next  = null;

		if ( count( $jobs ) > $limit ) {
			array_pop( $jobs );
			$next = end( $jobs )->id;
		}

		return array(
			'items' => array_map( fn ( Job $job ): array => $this->view->job( $job, $this->items->counts( $job->id ), null, $actor ), $jobs ),
			'next'  => $next,
		);
	}

	/**
	 * `GET /jobs/{id}`: a run with its items.
	 *
	 * @param Actor  $actor  Who reads.
	 * @param string $job_id Run ID.
	 * @return array<string,mixed>
	 */
	public function get( Actor $actor, string $job_id ): array {
		$this->policy->require_run_translations( $actor );

		$stored = $this->jobs->find( $job_id );

		// A stored estimate is shown only to whoever made it, so estimates never leak between tools.
		if ( null !== $stored && Job::ESTIMATED === $stored->status ) {
			if ( ! $stored->belongs_to( $actor ) ) {
				$refusal = JobErrors::not_found( $job_id );
				throw $refusal;
			}

			return $this->view->job( $stored, array(), array(), $actor );
		}

		$job = $this->find( $job_id );

		// Someone watches a run that waits for its provider: start the queue, so its next poll is not late.
		QueueKick::maybe_dispatch( $job, $this->sources );

		return $this->view->job( $job, $this->items->counts( $job->id ), $this->items->for_job( $job->id ), $actor );
	}

	/**
	 * `POST /jobs/{id}/cancel`: stop every item that has not started. An item
	 * that is running finishes; the run then ends as cancelled.
	 *
	 * @param Actor  $actor   Who stops it.
	 * @param string $job_id  Run ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError When the run already ended.
	 */
	public function cancel( Actor $actor, string $job_id, bool $dry_run ): array {
		$this->policy->require_run_translations( $actor );

		$job = $this->find( $job_id );

		if ( $job->is_finished() ) {
			$refusal = ServiceError::refused(
				'sitechorus_job_finished',
				/* translators: %s: Run status. */
				sprintf( __( 'This run already ended (%s), so there is nothing to stop.', 'sitechorus' ), $job->status ),
				array(
					'job'    => $job->id,
					'status' => $job->status,
				)
			);
			throw $refusal;
		}

		$counts = $this->items->counts( $job->id );

		if ( $dry_run ) {
			return array(
				'action'  => 'cancel_run',
				'dry_run' => true,
				'changed' => true,
				'job'     => $this->view->job( $job, $counts, null, $actor ),
				'summary' => array(
					/* translators: %d: Number of items. */
					sprintf( _n( 'Stop %d item that has not started. Items already translated stay.', 'Stop %d items that have not started. Items already translated stay.', $counts[ JobItem::WAITING ], 'sitechorus' ), $counts[ JobItem::WAITING ] ),
				),
			);
		}

		$this->jobs->update( $job->id, array( 'cancel_requested' => 1 ) );
		$stopped = $this->items->cancel_waiting( $job->id );

		$this->activity->record(
			$actor,
			'run_cancelled',
			sprintf(
				/* translators: 1: Run title, such as "12 posts into German with WordPress AI", 2: Number of items stopped. */
				_n( 'Stopped a run: %1$s. %2$s item that had not started was stopped.', 'Stopped a run: %1$s. %2$s items that had not started were stopped.', $stopped, 'sitechorus' ),
				$this->view->title( $job, array_sum( $counts ) ),
				number_format_i18n( $stopped )
			),
			null,
			implode( ',', $job->editions ),
			'',
			array(
				'job'     => $job->id,
				'stopped' => $stopped,
			)
		);

		$job = $this->find( $job_id );

		$in_flight = ( new JobRequestsTable() )->in_flight( $job->id );

		if ( 0 === $this->items->counts( $job->id )[ JobItem::RUNNING ] && null === $in_flight ) {
			$this->runner->finish( $job );
			$job = $this->find( $job_id );
		} elseif ( null !== $in_flight ) {
			// A request the provider works on is cancelled there by the run's next action, which starts now.
			Runner::schedule( $job->id, 0, false );
		}

		return array(
			'action'  => 'cancel_run',
			'dry_run' => false,
			'changed' => true,
			'job'     => $this->view->job( $job, $this->items->counts( $job->id ), null, $actor ),
		);
	}

	/**
	 * `POST /jobs/{id}/dismiss`: remove a run's row from Needs attention, for
	 * everyone, as long as the row would last (seven days after the run
	 * ended). The run, its items and Retry stay as they are. A run without a
	 * row (its items are in order, it is older, still working or already
	 * dismissed) changes nothing: "Nothing to dismiss."
	 *
	 * @param Actor  $actor   Who dismisses it.
	 * @param string $job_id  Run ID.
	 * @param bool   $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,job:array<string,mixed>,summary:list<string>}
	 * @throws ServiceError When the actor may not translate, or the run does not exist.
	 */
	public function dismiss( Actor $actor, string $job_id, bool $dry_run ): array {
		$this->policy->require_run_translations( $actor );

		$job      = $this->find( $job_id );
		$row      = ( new RunProblems( $this->jobs, $this->items ) )->row_of( $job );
		$language = Labels::language_list( array_map( static fn ( string $id ): string => Labels::language( $id ), $job->editions ) );
		$answer   = array(
			'action'  => 'dismiss_run',
			'dry_run' => $dry_run,
			'changed' => null !== $row,
			'job'     => $this->view->job( $job, $this->items->counts( $job->id ), null, $actor ),
			'summary' => array( __( 'Nothing to dismiss.', 'sitechorus' ) ),
		);

		if ( null === $row ) {
			return $answer;
		}

		$answer['summary'] = array(
			$dry_run
				/* translators: %s: Language names, such as "English". */
				? sprintf( __( 'Remove the row about this run into %s from Needs attention, for everyone. The run and its failed items stay, and they can still be retried.', 'sitechorus' ), $language )
				/* translators: %s: Language names, such as "English". */
				: sprintf( __( 'Removed the row about this run into %s from Needs attention, for everyone. The run and its failed items stay, and they can still be retried.', 'sitechorus' ), $language ),
		);

		if ( $dry_run ) {
			return $answer;
		}

		DismissedRuns::add( $job->id );

		$this->activity->record(
			$actor,
			'run_dismissed',
			/* translators: %s: Language names, such as "English". */
			sprintf( __( 'Dismissed the failed items of a run into %s.', 'sitechorus' ), $language ),
			null,
			implode( ',', $job->editions ),
			'',
			array(
				'job'    => $job->id,
				'failed' => $row,
			)
		);

		return $answer;
	}

	/**
	 * A run.
	 *
	 * @param string $job_id Run ID.
	 * @return Job
	 * @throws ServiceError `sitechorus_job_not_found`.
	 */
	public function find( string $job_id ): Job {
		$job = $this->jobs->find( $job_id );

		if ( null === $job || Job::ESTIMATED === $job->status ) {
			$refusal = JobErrors::not_found( $job_id );
			throw $refusal;
		}

		return $job;
	}

	/**
	 * A request whose retry of failed items takes the operation of the run
	 * it retries, so a retry of a run that translated again translates again
	 * too, with the same treatment of parts edited by hand; `again` sent
	 * with a retry is ignored. Other retries run as `run`, as before.
	 *
	 * @param RunRequest $request Request.
	 * @return RunRequest
	 */
	private function with_retried_operation( RunRequest $request ): RunRequest {
		if ( Selection::FAILED_OF !== $request->selection->kind ) {
			return $request;
		}

		$earlier   = $this->jobs->find( $request->selection->failed_of );
		$operation = null !== $earlier && $earlier->is_again() ? $earlier->operation : Job::OPERATION_RUN;

		return $operation === $request->operation ? $request : $request->with_operation( $operation );
	}

	/**
	 * Refuse to translate again with a source that does not translate:
	 * By hand copies pages. The refusal names the sources that can.
	 *
	 * @param Source $source Source.
	 * @throws ServiceError `sitechorus_again_unsupported`.
	 */
	private function require_translating_again( Source $source ): void {
		if ( ManualSource::ID !== $source->id() ) {
			return;
		}

		$able = array();

		foreach ( $this->sources->all() as $other ) {
			if ( ManualSource::ID !== $other->id() && $other->capabilities()->runnable ) {
				$able[] = $other;
			}
		}

		$names   = array_map( static fn ( Source $other ): string => $other->label(), $able );
		$refusal = ServiceError::refused(
			'sitechorus_again_unsupported',
			__( 'By hand copies pages, so it cannot translate them again. Choose a source that translates.', 'sitechorus' ),
			array(
				'source'    => $source->id(),
				'sources'   => array_map( static fn ( Source $other ): string => $other->id(), $able ),
				'next_step' => array(
					'text' => array() === $names
						? __( 'Set up WordPress AI or connect UnSpar under Settings, Translation sources, then translate again with it.', 'sitechorus' )
						/* translators: %s: Source names, such as "WordPress AI and UnSpar". */
						: sprintf( __( 'Choose a source that translates: %s.', 'sitechorus' ), wp_sprintf_l( '%l', $names ) ),
				),
			)
		);
		throw $refusal;
	}

	/**
	 * Resolve and plan a request, and add up its estimate. A remote job
	 * source is priced at its provider unless `$pricing` is local.
	 *
	 * @param Actor      $actor   Who asks.
	 * @param RunRequest $request Request.
	 * @param string     $pricing `local`, `remote` or `quiet` (`PRICE_*`).
	 * @return Prepared
	 * @throws ServiceError When the source or an edition does not exist, the source cannot run, or its provider refused the estimate.
	 */
	private function prepare( Actor $actor, RunRequest $request, string $pricing = self::PRICE_REMOTE ): array {
		$source_id      = $request->source;
		$status         = $request->status;
		$editions       = $request->editions;
		$source_options = $request->source_options;

		if ( Selection::FAILED_OF === $request->selection->kind ) {
			// A retry runs with the same source and options as the run it retries, unless told otherwise.
			$earlier   = $this->find( $request->selection->failed_of );
			$source_id = '' === $source_id ? $earlier->source : $source_id;
			$status  ??= $earlier->creation_status;
			$editions = array() === $editions ? $earlier->editions : $editions;

			if ( array() === $source_options && $source_id === $earlier->source ) {
				$source_options = self::stored_options( $earlier );
			}
		}

		$source = $this->sources->get( $source_id );

		// Translating again needs a source that translates, before anything is planned.
		if ( $request->is_again() ) {
			$this->require_translating_again( $source );
		}

		// Texts of the theme and plugins need a source that takes them, before anything else about it.
		if ( $request->selection->is_strings() ) {
			$this->require_strings( $source );
		}

		// So do images selected on their own.
		if ( $request->selection->names_media() ) {
			$this->require_media( $source );
		}

		if ( ! $source->capabilities()->runnable ) {
			$details = array( 'source' => $source->id() );
			$object  = $request->selection->refs()[0] ?? null;
			$edition = $request->editions[0] ?? null;

			if ( AgentSource::ID === $source->id() && null !== $object && null !== $edition ) {
				$details['next_step'] = array(
					'text' => ObjectRef::TERM === $object->kind
						/* translators: 1: Term ID, 2: Language ID. */
						? sprintf( __( 'Fetch the parts with "sitechorus segments get %1$d --kind term --edition %2$s --json", translate them and send them back.', 'sitechorus' ), $object->id, $edition )
						/* translators: 1: Post ID, 2: Language ID. */
						: sprintf( __( 'Fetch the parts with "sitechorus segments get %1$d --edition %2$s --json", translate them and send them back.', 'sitechorus' ), $object->id, $edition ),
				);
			}

			$refusal = ServiceError::refused(
				'sitechorus_source_not_runnable',
				AgentSource::ID === $source->id()
					/* translators: %s: Source name. */
					? sprintf( __( '%s cannot be used for a run, because the agent itself is the translator. Translate the parts through the segments workflow instead.', 'sitechorus' ), $source->label() )
					/* translators: %s: Source name. */
					: sprintf( __( '%s cannot be used for a run yet. Choose another source.', 'sitechorus' ), $source->label() ),
				$details
			);
			throw $refusal;
		}//end if

		$options = $this->run_options( $source, $source_options );
		$remote  = $source instanceof RemoteJobSource ? $source : null;

		// Refused before any call to the provider, for every source that names its languages.
		$this->require_languages( $source, $editions );

		// An estimate or a start is an action a person asked for, so the real check may run; a confirmed start of a remote source asks its provider nothing.
		$readiness = $source->is_ready( null === $remote || self::PRICE_REMOTE === $pricing );

		if ( false === $readiness->ready ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_unavailable',
				/* translators: %s: Source name. */
				sprintf( __( '%s is not ready, so nothing was started.', 'sitechorus' ), $source->label() ),
				array(
					'source'    => $source->id(),
					'reason'    => $readiness->reason,
					'next_step' => array( 'text' => $readiness->next_step ),
				)
			);
			throw $refusal;
		}

		$creation = ManualSource::ID === $source->id() ? 'draft' : ( $status ?? 'publish' );

		foreach ( $request->editions as $edition ) {
			$this->editions->get( $edition );
		}

		// A run that translates whole posts takes their images along when the source translates image texts; "Translate this part" stays about the part.
		$images   = $source->capabilities()->media && ( Job::OPERATION_RUN === $request->operation || $request->is_again() );
		$resolved = $this->resolver->resolve( $actor, $request->selection, $request->editions, $images, $request->is_again(), $request->is_automatic() );
		$retried  = Selection::FAILED_OF === $request->selection->kind ? $request->selection->failed_of : null;
		$items    = array();
		$editions = array();

		// A retry of failed items may hold texts and images too.
		if ( in_array( JobItem::KIND_STRING, array_column( $resolved['pairs'], 'kind' ), true ) ) {
			$this->require_strings( $source );
		}

		if ( in_array( JobItem::KIND_MEDIA, array_column( $resolved['pairs'], 'kind' ), true ) ) {
			$this->require_media( $source );
		}

		// Reuse never crosses to a higher quality than the run's own.
		$planner = $this->planner->at_quality( $options['quality'] ?? null );

		foreach ( $resolved['pairs'] as $pair ) {
			$items[] = match ( $pair['kind'] ) {
				ObjectRef::TERM => $planner->plan_term( $actor, $source, $pair['id'], $pair['edition'], $pair['depth'], $request->is_again() ),
				JobItem::KIND_STRING => $planner->plan_string( $actor, $source, $pair['id'], $pair['edition'] ),
				JobItem::KIND_MEDIA => $planner->plan_media( $actor, $source, $pair['id'], $pair['edition'], $pair['post'] ?? 0 ),
				default => $planner->plan( $actor, $source, $pair['id'], $pair['edition'], $creation, $request->operation, $request->key, $request->automatic, $retried ),
			};
			$editions[ $pair['edition'] ] = true;
		}

		$editions = array() === $request->editions ? array_keys( $editions ) : $request->editions;
		$summary  = self::summary( $source, $items, $resolved['skipped_unsupported'], $resolved['unpublished'], $request->operation );
		$binding  = self::binding( $items, $options );
		$amount   = $source->capabilities()->paid ? array_sum( array_map( static fn ( PlannedItem $item ): int => $item->is_work() ? $item->amount() : 0, $items ) ) : 0;
		$ids      = array();
		$priced   = null;

		if ( null !== $remote ) {
			$ids = self::item_ids( $items );

			if ( self::PRICE_LOCAL !== $pricing ) {
				$remote_part = $this->price_remotely( $remote, $items, $ids, $options );
				$priced      = $remote_part['estimate'];
				$too_large   = self::too_large_notes( $remote, $items, $ids, $priced->too_large );

				if ( array() !== $too_large ) {
					// A page too large for one request even alone is left out, like an item with nothing to do; the binding stays the planned one.
					$items   = self::skip_too_large( $items, $ids, $too_large );
					$summary = self::summary( $source, $items, $resolved['skipped_unsupported'], $resolved['unpublished'], $request->operation );
				}

				$summary = self::remote_summary( $remote, $summary, $priced, $ids, array_diff_key( $remote_part['too_long'], $too_large ), $too_large, $options, $binding, $editions, $request->operation );
				$amount  = $priced->cost();
			}
		}

		return array(
			'source'              => $source,
			'editions'            => array_values( array_map( 'strval', $editions ) ),
			'creation_status'     => $creation,
			'items'               => $items,
			'skipped_unsupported' => $resolved['skipped_unsupported'],
			'estimate'            => $summary,
			'binding'             => $binding,
			'amount'              => $amount,
			'options'             => $options,
			'ids'                 => $ids,
			'remote'              => $priced,
		);
	}

	/**
	 * The run options of a source, checked, with the source's defaults for
	 * those not given. Sources that take no options refuse any.
	 *
	 * @param Source               $source  Source.
	 * @param array<string,string> $options Options sent.
	 * @return array<string,string>
	 * @throws ServiceError `sitechorus_invalid_parameter` for an option or value the source does not take.
	 */
	private function run_options( Source $source, array $options ): array {
		$known = $source instanceof RemoteJobSource ? $source->run_options() : array();

		foreach ( $options as $name => $value ) {
			if ( ! isset( $known[ $name ] ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					array() === $known
						/* translators: %s: Source name. */
						? sprintf( __( '%s takes no source_options. Leave them out.', 'sitechorus' ), $source->label() )
						/* translators: 1: Source name, 2: Option names, such as "quality". */
						: sprintf( __( '%1$s takes these source_options: %2$s.', 'sitechorus' ), $source->label(), implode( ', ', array_keys( $known ) ) ),
					array( 'params' => array( 'source_options.' . $name => __( 'Not an option of this source.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			if ( ! in_array( $value, $known[ $name ], true ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: 1: Option name, such as "quality", 2: Allowed values, such as "economy, standard". */
					sprintf( __( 'Send source_options.%1$s as one of %2$s.', 'sitechorus' ), $name, implode( ', ', $known[ $name ] ) ),
					array( 'params' => array( 'source_options.' . $name => 'enum' ) )
				);
				throw $refusal;
			}
		}//end foreach

		if ( ! $source instanceof RemoteJobSource ) {
			return array();
		}

		$resolved = $options + $source->default_run_options();
		ksort( $resolved );

		return $resolved;
	}

	/**
	 * Refuse editions whose base language the source does not translate,
	 * before any call to its provider: every source whose capabilities name
	 * its languages (UnSpar's fixed list, DeepL's from the last key check);
	 * a source that names none translates into any.
	 *
	 * @param Source $source   Source.
	 * @param array  $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @throws ServiceError `sitechorus_unsupported_language`.
	 */
	private function require_languages( Source $source, array $editions ): void {
		$languages = $source->capabilities()->languages;

		if ( null === $languages ) {
			return;
		}

		$names = array();
		$ids   = array();

		foreach ( $editions as $id ) {
			$edition = $this->editions->find( $id );

			if ( null === $edition ) {
				continue;
			}

			$base = strtolower( (string) strtok( str_replace( '_', '-', $edition->language ), '-' ) );

			if ( ! in_array( $base, $languages, true ) ) {
				$names[] = $edition->name;
				$ids[]   = $edition->id;
			}
		}

		if ( array() === $names ) {
			return;
		}

		$refusal = ServiceError::refused(
			'sitechorus_unsupported_language',
			UnSparSource::ID === $source->id()
				? UnSparSource::unsupported_sentence( $names )
				/* translators: 1: Source name, 2: Language names. */
				: sprintf( __( '%1$s does not translate into %2$s.', 'sitechorus' ), $source->label(), wp_sprintf_l( '%l', $names ) ),
			array(
				'source'    => $source->id(),
				'editions'  => $ids,
				'languages' => $languages,
			)
		);
		throw $refusal;
	}

	/**
	 * The ID every planned item gets as a job item, by its pair. A remote
	 * source's batch carries it as `batch_id`, so the provider's estimate
	 * and the submission name the same batches.
	 *
	 * @param array $items Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @return array<string,string>
	 */
	private static function item_ids( array $items ): array {
		$ids = array();

		foreach ( $items as $item ) {
			$ids[ self::pair_key( $item ) ] = Ulid::generate()->to_string();
		}

		return $ids;
	}

	/**
	 * A planned item's pair, as the key of its ID.
	 *
	 * @param PlannedItem $item Item.
	 * @return string
	 */
	private static function pair_key( PlannedItem $item ): string {
		return $item->object_kind . ':' . $item->source_post . ':' . $item->edition;
	}

	/**
	 * Price the work items at the provider: each item's batch with its ID,
	 * without the parts longer than the provider accepts (those fail when
	 * the run reaches them, and the rest goes ahead). This is the run's
	 * estimate, so a request the provider's server refuses as too large is
	 * split, and a batch too large even alone comes back in the estimate's
	 * `too_large`.
	 *
	 * @param RemoteJobSource      $source  Source.
	 * @param array                $items   Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @param array<string,string> $ids     Item IDs by pair.
	 * @param array<string,string> $options Run options.
	 * @return array{estimate:RemoteEstimate,too_long:array<string,list<string>>}
	 * @throws ServiceError When the provider refused or did not answer.
	 */
	private function price_remotely( RemoteJobSource $source, array $items, array $ids, array $options ): array {
		$limits   = $source->request_limits();
		$batches  = array();
		$too_long = array();

		foreach ( $items as $item ) {
			if ( ! $item->is_work() || null === $item->batch || $item->batch->is_empty() ) {
				continue;
			}

			$id   = $ids[ self::pair_key( $item ) ];
			$long = RemoteRequests::too_long( $item->batch, $limits['characters'] );

			if ( array() !== $long ) {
				$too_long[ $id ] = $long;
			}

			$batch = $item->batch->with_id( $id )->without( $long );

			if ( ! $batch->is_empty() ) {
				$batches[] = $batch;
			}
		}

		if ( array() === $batches ) {
			return array(
				'estimate' => new RemoteEstimate( array(), null, 0, null, $options['quality'] ?? '', null ),
				'too_long' => $too_long,
			);
		}

		try {
			$estimate = $source->estimate_requests( $batches, $options, true );
		} catch ( SourceFailure $failure ) {
			$refusal = ServiceError::refused( $failure->error_code, $failure->getMessage(), array( 'source' => $source->id() ) + $failure->details );
			throw $refusal;
		}

		return array(
			'estimate' => $estimate,
			'too_long' => $too_long,
		);
	}

	/**
	 * The note of each item the provider's server did not take even alone,
	 * by item ID: the page's title and what to do instead.
	 *
	 * @param RemoteJobSource      $source    Source.
	 * @param array                $items     Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @param array<string,string> $ids       Item IDs by pair.
	 * @param array                $too_large IDs of the items too large for one request.
	 * @phpstan-param list<string> $too_large
	 * @return array<string,string>
	 */
	private static function too_large_notes( RemoteJobSource $source, array $items, array $ids, array $too_large ): array {
		if ( array() === $too_large ) {
			return array();
		}

		$wanted = array_flip( $too_large );
		$notes  = array();

		foreach ( $items as $item ) {
			$id = $ids[ self::pair_key( $item ) ] ?? '';

			if ( isset( $wanted[ $id ] ) ) {
				$notes[ $id ] = ObjectRef::POST === $item->object_kind
					/* translators: 1: Title of the page in quotes, such as ""Insulin pumps compared"", 2: Source name, such as "UnSpar". */
					? sprintf( __( 'The page %1$s is too large for %2$s to take in one request, so it is left out of this run. Split it into shorter pages, or translate it another way.', 'sitechorus' ), Labels::title( ObjectRef::post( $item->source_post ) ), $source->label() )
					/* translators: %s: Source name, such as "UnSpar". */
					: sprintf( __( 'This item is too large for %s to take in one request, so it is left out of this run. Translate it another way.', 'sitechorus' ), $source->label() );
			}
		}

		return $notes;
	}

	/**
	 * The planned items with those too large for one request skipped with
	 * their note: they are never sent, and nothing offers a retry that
	 * cannot help.
	 *
	 * @param array                $items Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @param array<string,string> $ids   Item IDs by pair.
	 * @param array<string,string> $notes Notes by item ID.
	 * @return list<PlannedItem>
	 */
	private static function skip_too_large( array $items, array $ids, array $notes ): array {
		$planned = array();

		foreach ( $items as $item ) {
			$note      = $notes[ $ids[ self::pair_key( $item ) ] ?? '' ] ?? null;
			$planned[] = null === $note ? $item : new PlannedItem( $item->source_post, $item->edition, $item->target_post, JobItem::ACTION_NONE, JobItem::SKIPPED, $item->fingerprint, $item->plan, null, null, 0, null, $note, $item->object_kind );
		}

		return $planned;
	}

	/**
	 * A remote source's estimate: the local summary with the provider's
	 * price and account facts (`cost`, `available`, `free_words`,
	 * `memory_words`, `credits_missing`, `purchase_url`, `quality`), the
	 * sentence in its terms, and the stored requests (`remote`), with the
	 * items left out as too large for one request (`too_large`, their notes
	 * by item ID) next to the parts left out as too long (`too_long`).
	 *
	 * @param RemoteJobSource            $source    Source.
	 * @param array<string,mixed>        $summary   Local summary.
	 * @param RemoteEstimate             $priced    The provider's estimate.
	 * @param array<string,string>       $ids       Item IDs by pair.
	 * @param array<string,list<string>> $too_long  Parts left out per item ID.
	 * @param array<string,string>       $too_large Notes of the items too large for one request, by item ID.
	 * @param array<string,string>       $options   Run options.
	 * @param string                     $binding   The estimate's binding.
	 * @param array                      $editions  Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @param string                     $operation The run's operation, for the sentence about parts edited by hand.
	 * @return array<string,mixed>
	 */
	private static function remote_summary( RemoteJobSource $source, array $summary, RemoteEstimate $priced, array $ids, array $too_long, array $too_large, array $options, string $binding, array $editions, string $operation = Job::OPERATION_RUN ): array {
		$cost     = $priced->cost();
		$words    = $priced->source_words();
		$memory   = max( 0, $words - $priced->billable_words() );
		$missing  = $priced->credits_missing;
		$long     = array_sum( array_map( 'count', $too_long ) );
		$quality  = '' === $priced->quality ? ( $options['quality'] ?? null ) : $priced->quality;
		$what     = self::what_runs( $summary );
		$requests = array();

		foreach ( $priced->requests as $request ) {
			$requests[] = array(
				'items'          => $request['batches'],
				'credits'        => $request['credits'],
				'source_words'   => $request['source_words'],
				'billable_words' => $request['billable_words'],
				'free_words'     => $request['free_words'],
				'estimate_id'    => $request['estimate_id'],
				'expires_at'     => $request['expires_at'],
				'fingerprint'    => $request['fingerprint'],
			);
		}

		$changed = self::updates_only( (array) $summary['items'], (int) $summary['media_items'], $operation );

		return array_merge(
			$summary,
			array(
				// The provider's own count is its own field; `words` stays SiteChorus's count, the same on every screen.
				'source_words'    => $words,
				'cost'            => $cost,
				'available'       => $priced->available,
				'free_words'      => $priced->free_words(),
				'memory_words'    => $memory,
				'credits_missing' => $missing,
				'purchase_url'    => $missing > 0 ? $priced->purchase_url : null,
				'quality'         => $quality,
				'free_run'        => null,
				'price_change'    => null,
				'sentence'        => ( $changed && 0 === (int) $summary['segments']
					? self::no_texts_sentence( $what, (int) $summary['kept'], is_array( $summary['reused'] ?? null ) )
					: self::remote_sentence( $source, $what, (int) $summary['words'], $words, $memory, $priced->free_words(), $cost, $priced->available, $quality, (int) $summary['kept'], $long, (int) $summary['edited_by_hand'], $operation, $changed, $priced->free_words_left ) ) . ( is_array( $summary['reused'] ?? null ) ? ' ' . $summary['reused']['sentence'] : '' ),
				'remote'          => array(
					'options'   => $options,
					'quality'   => $quality,
					'rate'      => $priced->rate,
					'requests'  => $requests,
					'items'     => $ids,
					'too_long'  => $too_long,
					'too_large' => $too_large,
					'inputs'    => array(
						'binding'  => $binding,
						'glossary' => self::glossary_fingerprint( $editions ),
						'quality'  => $quality,
						'billable' => $priced->billable_words(),
						'free'     => $priced->free_words(),
					),
				),
			)
		);
	}

	/**
	 * A fingerprint of what the glossary and the translation notes send for
	 * the editions: the glossary and the lines of each edition
	 * (`TranslationNotes::lines()`, which its notes, its tag and its market
	 * details make), so an estimate can say the price changed because the
	 * glossary or the translation notes changed, also after a change of a
	 * language's market details.
	 *
	 * @param array $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @return string
	 */
	private static function glossary_fingerprint( array $editions ): string {
		$settings = ( new SettingsStore() )->get();
		$document = ( new EditionRegistry() )->document();
		$lines    = array();

		foreach ( $editions as $edition ) {
			$target            = $document->find( $edition );
			$lines[ $edition ] = null === $target ? array() : TranslationNotes::lines( $settings->translation_note( $edition ), $target );
		}

		return hash( 'sha256', (string) wp_json_encode( array( $settings->glossary, $lines ) ) );
	}

	/**
	 * A remote source's estimate in one sentence: "12 pages, about 9,800
	 * words. UnSpar counts 9,812 words: 4 credits of your 25. 1,900 words
	 * were translated before and are free. Economy quality (one pass)."
	 * The first word count is SiteChorus's, the same as on every screen;
	 * the provider's own count appears only in its sentence. With no
	 * credits, or with free words left that a Standard run cannot use, the
	 * credits get a sentence of their own that says so
	 * (`credits_needed_sentence()`).
	 *
	 * @param RemoteJobSource $source    Source.
	 * @param string          $what      What is translated, such as "12 pages".
	 * @param int             $words     Words, as SiteChorus counts them.
	 * @param int             $counted   Words, as the provider counts them.
	 * @param int             $memory    Words translated before, free.
	 * @param int             $free      Words the free allowance covers.
	 * @param int             $cost      Credits.
	 * @param int|null        $available The account's credits.
	 * @param string|null     $quality   Quality.
	 * @param int             $kept      Parts whose decision is open, which are kept.
	 * @param int             $too_long  Parts longer than the provider accepts.
	 * @param int             $edited    Parts edited by hand, for a run that translates again.
	 * @param string          $operation The run's operation.
	 * @param bool            $changed   Whether the run only updates translations, so its words are those that changed.
	 * @param int|null        $free_left Free words of the starting allowance left, null when unknown.
	 * @return string
	 */
	private static function remote_sentence( RemoteJobSource $source, string $what, int $words, int $counted, int $memory, int $free, int $cost, ?int $available, ?string $quality, int $kept, int $too_long, int $edited = 0, string $operation = Job::OPERATION_RUN, bool $changed = false, ?int $free_left = null ): string {
		/* translators: 1: What is translated, such as "12 pages", 2: Number of words, such as "about 9,800 words". */
		$sentences = array( sprintf( __( '%1$s, %2$s.', 'sitechorus' ), $what, $changed ? Labels::about_changed_words( $words ) : Labels::about_words( $words ) ) );
		$outside   = self::outside_free_start( $quality, $free, $cost, $free_left );
		$needs     = $outside || ( 0 === $available && $cost > 0 );

		if ( $needs ) {
			/* translators: 1: Source name, such as "UnSpar", 2: Number of words. */
			$sentences[] = sprintf( _n( '%1$s counts %2$s word.', '%1$s counts %2$s words.', $counted, 'sitechorus' ), $source->label(), number_format_i18n( $counted ) );
		} else {
			$sentences[] = null === $available
				/* translators: 1: Source name, such as "UnSpar", 2: Number of words, 3: Credits, such as "4 credits". */
				? sprintf( _n( '%1$s counts %2$s word: %3$s.', '%1$s counts %2$s words: %3$s.', $counted, 'sitechorus' ), $source->label(), number_format_i18n( $counted ), Labels::amount( $cost, 'credits' ) )
				/* translators: 1: Source name, such as "UnSpar", 2: Number of words, 3: Credits, such as "4 credits", 4: The account's credits, such as "25". */
				: sprintf( _n( '%1$s counts %2$s word: %3$s of your %4$s.', '%1$s counts %2$s words: %3$s of your %4$s.', $counted, 'sitechorus' ), $source->label(), number_format_i18n( $counted ), Labels::amount( $cost, 'credits' ), number_format_i18n( $available ) );
		}

		if ( $memory > 0 ) {
			/* translators: %s: Number of words. */
			$sentences[] = sprintf( _n( '%s word was translated before and is free.', '%s words were translated before and are free.', $memory, 'sitechorus' ), number_format_i18n( $memory ) );
		}

		if ( $free > 0 ) {
			/* translators: %s: Number of words. */
			$sentences[] = sprintf( _n( 'Your free start covers %s word.', 'Your free start covers %s words.', $free, 'sitechorus' ), number_format_i18n( $free ) );
		}

		if ( $needs ) {
			$sentences[] = self::credits_needed_sentence( $cost, $available, $outside );
		}

		if ( 'standard' === $quality ) {
			$sentences[] = __( 'Standard quality (adds a review pass).', 'sitechorus' );
		} elseif ( 'economy' === $quality ) {
			$sentences[] = __( 'Economy quality (one pass).', 'sitechorus' );
		}

		$hand = self::hand_edits_sentence( $kept, $edited, $operation );

		if ( '' !== $hand ) {
			$sentences[] = $hand;
		}

		if ( $too_long > 0 ) {
			/* translators: 1: Number of parts, 2: Source name. */
			$sentences[] = sprintf( _n( '%1$s part is longer than %2$s accepts and is left out.', '%1$s parts are longer than %2$s accepts and are left out.', $too_long, 'sitechorus' ), number_format_i18n( $too_long ), $source->label() );
		}

		return implode( ' ', $sentences );
	}

	/**
	 * Whether a run pays in credits although free words of the starting
	 * allowance are left: UnSpar applies them to Economy only, so a
	 * Standard run that uses none of them says why.
	 *
	 * @param string|null $quality   Quality.
	 * @param int         $free      Words the free allowance covers in this run.
	 * @param int         $cost      Credits.
	 * @param int|null    $free_left Free words of the starting allowance left, null when unknown.
	 * @return bool
	 */
	public static function outside_free_start( ?string $quality, int $free, int $cost, ?int $free_left ): bool {
		return 'standard' === $quality && 0 === $free && $cost > 0 && null !== $free_left && $free_left > 0;
	}

	/**
	 * The credits a run needs when the account has none, or when the free
	 * start does not apply to it: "This run needs 1 credit. You have none."
	 * and "Standard is not part of the free start, so this run needs 1
	 * credit. You have none." The Translate page wraps the credits in
	 * `<strong>`, as the dialog does.
	 *
	 * @param int      $cost      Credits.
	 * @param int|null $available The account's credits, null when unknown.
	 * @param bool     $outside   Whether free words are left that the run cannot use (`outside_free_start()`).
	 * @param bool     $html      Whether to return HTML, with the credits in `<strong>`.
	 * @return string
	 */
	public static function credits_needed_sentence( int $cost, ?int $available, bool $outside, bool $html = false ): string {
		$plain   = static fn ( string $text ): string => $text;
		$escape  = $html ? 'esc_html' : $plain;
		$credits = $html ? '<strong>' . esc_html( Labels::amount( $cost, 'credits' ) ) . '</strong>' : Labels::amount( $cost, 'credits' );
		$needs   = $outside
			/* translators: %s: Credits, such as "1 credit". */
			? sprintf( $escape( __( 'Standard is not part of the free start, so this run needs %s.', 'sitechorus' ) ), $credits )
			/* translators: %s: Credits, such as "1 credit". */
			: sprintf( $escape( __( 'This run needs %s.', 'sitechorus' ) ), $credits );

		if ( null === $available ) {
			return $needs;
		}

		return $needs . ' ' . $escape(
			0 === $available
				? __( 'You have none.', 'sitechorus' )
				/* translators: %s: Number of credits. */
				: sprintf( _n( 'You have %s credit.', 'You have %s credits.', $available, 'sitechorus' ), number_format_i18n( $available ) )
		);
	}

	/**
	 * A confirmed start of a remote source takes over the stored estimate:
	 * its requests, its item IDs and its cost, which the run reserves, and
	 * the items it left out as too large for one request, which are
	 * skipped again with the same note, so the run never sends them.
	 * Nothing asks the provider again.
	 *
	 * @param string $estimate_id The confirmed estimate.
	 * @param array  $prepared    The request planned again.
	 * @phpstan-param Prepared $prepared
	 * @return Prepared
	 */
	private function take_over_requests( string $estimate_id, array $prepared ): array {
		if ( ! $prepared['source'] instanceof RemoteJobSource ) {
			return $prepared;
		}

		$stored = $this->jobs->find( $estimate_id );
		$remote = null === $stored ? null : ( $stored->estimate['remote'] ?? null );

		if ( null === $stored || ! is_array( $remote ) ) {
			return $prepared;
		}

		$ids = array();

		foreach ( is_array( $remote['items'] ?? null ) ? $remote['items'] : array() as $pair => $id ) {
			if ( is_string( $id ) ) {
				$ids[ (string) $pair ] = $id;
			}
		}

		$notes = array();

		foreach ( is_array( $remote['too_large'] ?? null ) ? $remote['too_large'] : array() as $id => $note ) {
			if ( is_string( $note ) ) {
				$notes[ (string) $id ] = $note;
			}
		}

		$prepared['estimate'] = $stored->estimate;
		$prepared['amount']   = (int) ceil( (float) ( $stored->estimate['cost'] ?? 0 ) );
		$prepared['ids']      = $ids + $prepared['ids'];

		if ( array() !== $notes ) {
			$prepared['items'] = self::skip_too_large( $prepared['items'], $prepared['ids'], $notes );
		}

		return $prepared;
	}

	/**
	 * What a remote source's stored estimate adds after pricing: why the
	 * price changed since the estimate it replaces, and the free part of
	 * the run when the account cannot pay all of it.
	 *
	 * @param Actor      $actor    Who asks.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Request planned and priced.
	 * @phpstan-param Prepared $prepared
	 * @return Prepared
	 */
	private function with_remote_offers( Actor $actor, RunRequest $request, array $prepared ): array {
		if ( null === $prepared['remote'] ) {
			return $prepared;
		}

		$prepared['estimate']['price_change'] = $this->price_change( $actor, $request, $prepared );
		$prepared['estimate']['free_run']     = $this->free_run( $actor, $request, $prepared );

		return $prepared;
	}

	/**
	 * Why the price differs from the estimate this one replaces, in one
	 * sentence where it can tell; null when it did not change or there is
	 * no earlier estimate of this caller.
	 *
	 * @param Actor      $actor    Who asks.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Request planned and priced.
	 * @phpstan-param Prepared $prepared
	 * @return array{reason:string,sentence:string}|null
	 */
	private function price_change( Actor $actor, RunRequest $request, array $prepared ): ?array {
		$previous = null === $request->previous_estimate ? null : $this->jobs->find( $request->previous_estimate );

		if ( null === $previous || ! $previous->belongs_to( $actor ) || ! is_array( $previous->estimate['remote']['inputs'] ?? null ) ) {
			return null;
		}

		$cost = (int) $prepared['estimate']['cost'];

		if ( (int) ceil( (float) ( $previous->estimate['cost'] ?? 0 ) ) === $cost ) {
			return null;
		}

		$before = $previous->estimate['remote']['inputs'];
		$now    = is_array( $prepared['estimate']['remote']['inputs'] ?? null ) ? $prepared['estimate']['remote']['inputs'] : array();
		$reason = 'unknown';

		foreach ( array(
			'quality'   => 'quality',
			'glossary'  => 'glossary',
			'content'   => 'binding',
			'rate'      => 'rate',
			'allowance' => 'free',
			'memory'    => 'billable',
		) as $why => $field ) {
			$old   = 'rate' === $field ? ( $previous->estimate['remote']['rate'] ?? null ) : ( $before[ $field ] ?? null );
			$fresh = 'rate' === $field ? ( $prepared['estimate']['remote']['rate'] ?? null ) : ( $now[ $field ] ?? null );

			if ( $old !== $fresh ) {
				$reason = $why;
				break;
			}
		}

		$new = Labels::amount( $cost, (string) $prepared['estimate']['unit'] );

		$sentence = match ( $reason ) {
			/* translators: %s: The new price, such as "5 credits". */
			'quality'   => sprintf( __( 'The price changed because the quality changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			'glossary'  => sprintf( __( 'The price changed because the glossary or the translation notes changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			'content'   => sprintf( __( 'The price changed because the content changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			'rate'      => sprintf( __( 'The price changed because the rate per word changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			'allowance' => sprintf( __( 'The price changed because the free words left changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			'memory'    => sprintf( __( 'The price changed because the words translated before changed. The new estimate is %s.', 'sitechorus' ), $new ),
			/* translators: %s: The new price, such as "5 credits". */
			default     => sprintf( __( 'The price changed. The new estimate is %s.', 'sitechorus' ), $new ),
		};

		return array(
			'reason'   => $reason,
			'sentence' => $sentence,
		);
	}

	/**
	 * The free part of a run the account cannot pay all of: its posts in
	 * the order of their original's publication date, newest first, while
	 * their words fit the free words left; that subset is priced at the
	 * provider and, when it still costs credits (memory and rounding differ
	 * from the plugin's count), made one post smaller, at most three times.
	 * Terms and texts of themes and plugins are never part of it. Null when
	 * no subset comes out free.
	 *
	 * @param Actor      $actor    Who asks.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Request planned and priced.
	 * @phpstan-param Prepared $prepared
	 * @return array<string,mixed>|null
	 */
	private function free_run( Actor $actor, RunRequest $request, array $prepared ): ?array {
		$priced = $prepared['remote'];

		if ( null === $priced || $priced->credits_missing <= 0 || $priced->free_words() <= 0 || null === $priced->free_words_left || $priced->free_words_left <= 0 ) {
			return null;
		}

		$words = array();

		foreach ( $prepared['items'] as $item ) {
			// An image counts with the post that brought it, so the free part stays within the free words.
			$post = match ( $item->object_kind ) {
				ObjectRef::POST => $item->source_post,
				JobItem::KIND_MEDIA => is_int( $item->plan[ JobItem::MEDIA_POST ] ?? null ) ? $item->plan[ JobItem::MEDIA_POST ] : 0,
				default => 0,
			};

			if ( $post > 0 && $item->is_work() ) {
				$words[ $post ] = ( $words[ $post ] ?? 0 ) + ( $item->estimate->words ?? 0 );
			}
		}

		$total = count( $words );
		$dates = array();

		foreach ( array_keys( $words ) as $post_id ) {
			$dates[ $post_id ] = get_post( $post_id )->post_date_gmt ?? '';
		}

		$picked = RemoteRules::free_subset( $words, $dates, $priced->free_words_left );

		for ( $attempt = 0; $attempt <= self::FREE_RUN_RETRIES && array() !== $picked; ++$attempt ) {
			$subset = $request->for_selection( Selection::objects( array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $picked ) ) );

			try {
				$part = $this->prepare( $actor, $subset, self::PRICE_QUIET );
			} catch ( ServiceError $error ) {
				unset( $error );
				return null;
			}

			if ( 0 === $part['amount'] && null !== $part['remote'] && array() !== $part['remote']->requests ) {
				$job      = $this->store_estimate( $actor, $subset, $part );
				$estimate = $this->view->estimate( $job, $actor );

				return array(
					'items'     => count( $picked ),
					'words'     => (int) $part['estimate']['words'],
					'total'     => $total,
					'selection' => $subset->selection->to_array(),
					'sentence'  => $this->free_run_sentence( $prepared, $part, count( $picked ), $total, $priced->free_words_left ),
					'estimate'  => $estimate,
				);
			}

			array_pop( $picked );
		}//end for

		return null;
	}

	/**
	 * "9,800 words. Your free start covers 5,000 words, enough for 6 pages,
	 * the newest first. The other 6 pages need 3 credits." One post has a
	 * sentence of its own, with its words as the provider counts them:
	 * "54 words. Your free start covers the newest post (27 words). The
	 * other post needs 1 credit."
	 *
	 * @param array $prepared The whole run.
	 * @phpstan-param Prepared $prepared
	 * @param array $part     The free part.
	 * @phpstan-param Prepared $part
	 * @param int   $count    Posts in the free part.
	 * @param int   $total    Posts in the run.
	 * @param int   $left     Free words left.
	 * @return string
	 */
	private function free_run_sentence( array $prepared, array $part, int $count, int $total, int $left ): string {
		$by_type   = is_array( $part['estimate']['post_types'] ?? null ) ? $part['estimate']['post_types'] : (array) ( $part['estimate']['post_types'] ?? array() );
		$all_types = is_array( $prepared['estimate']['post_types'] ?? null ) ? $prepared['estimate']['post_types'] : (array) ( $prepared['estimate']['post_types'] ?? array() );
		$rest      = array();

		foreach ( $all_types as $type => $number ) {
			$rest[ (string) $type ] = max( 0, (int) $number - (int) ( $by_type[ $type ] ?? 0 ) );
		}

		// The free start is measured in the provider's words, so its sentence counts them.
		$words     = (int) ( $prepared['estimate']['source_words'] ?? $prepared['estimate']['words'] );
		$credits   = Labels::amount( (int) $prepared['estimate']['credits_missing'], 'credits' );
		$sentences = array(
			/* translators: %s: Number of words, such as "9,800". */
			sprintf( _n( '%s word.', '%s words.', $words, 'sitechorus' ), number_format_i18n( $words ) ),
		);

		if ( 1 === $count ) {
			$free        = (int) ( $part['estimate']['source_words'] ?? $part['estimate']['words'] );
			$sentences[] = self::is_page( $by_type )
				/* translators: %s: Number of words, such as "40 words". */
				? sprintf( __( 'Your free start covers the newest page (%s).', 'sitechorus' ), Labels::amount( $free, 'words' ) )
				/* translators: %s: Number of words, such as "40 words". */
				: sprintf( __( 'Your free start covers the newest post (%s).', 'sitechorus' ), Labels::amount( $free, 'words' ) );
		} else {
			/* translators: 1: Number of free words, such as "5,000", 2: What they cover, such as "6 pages". */
			$sentences[] = sprintf( __( 'Your free start covers %1$s words, enough for %2$s, the newest first.', 'sitechorus' ), number_format_i18n( $left ), JobView::count_phrase( $count, 0, JobView::tally( $by_type ), array() ) );
		}

		if ( 1 === $total - $count ) {
			$sentences[] = self::is_page( $rest )
				/* translators: %s: Credits, such as "1 credit". */
				? sprintf( __( 'The other page needs %s.', 'sitechorus' ), $credits )
				/* translators: %s: Credits, such as "1 credit". */
				: sprintf( __( 'The other post needs %s.', 'sitechorus' ), $credits );
		} elseif ( $total > $count ) {
			$sentences[] = sprintf(
				/* translators: 1: What is left, such as "6 pages", 2: Credits, such as "3 credits". */
				_n( 'The other %1$s needs %2$s.', 'The other %1$s need %2$s.', $total - $count, 'sitechorus' ),
				JobView::count_phrase( $total - $count, 0, JobView::tally( array_filter( $rest ) ), array() ),
				$credits
			);
		}

		if ( (int) ( $prepared['estimate']['terms'] ?? 0 ) > 0 || (int) ( $prepared['estimate']['strings'] ?? 0 ) > 0 ) {
			$sentences[] = __( 'Categories, tags and the texts of themes and plugins are not part of the free start.', 'sitechorus' );
		}

		return implode( ' ', $sentences );
	}

	/**
	 * Whether a breakdown by post type holds pages only, so one of them is
	 * "page"; any other type reads "post", as in `JobView::count_phrase()`.
	 *
	 * @param array<mixed> $by_type Count by post type.
	 * @return bool
	 */
	private static function is_page( array $by_type ): bool {
		return array( 'page' ) === array_keys( JobView::tally( $by_type ) );
	}

	/**
	 * Refuse a source that does not translate theme and plugin texts, naming
	 * the sources that do.
	 *
	 * @param Source $source Source.
	 * @throws ServiceError `sitechorus_strings_unsupported`.
	 */
	private function require_strings( Source $source ): void {
		if ( $source->capabilities()->strings ) {
			return;
		}

		$able = array();

		foreach ( $this->sources->all() as $other ) {
			if ( $other->capabilities()->strings && $other->capabilities()->runnable ) {
				$able[] = $other;
			}
		}

		$names   = array_map( static fn ( Source $other ): string => $other->label(), $able );
		$refusal = ServiceError::refused(
			'sitechorus_strings_unsupported',
			__( 'This source does not translate theme and plugin texts.', 'sitechorus' ),
			array(
				'source'    => $source->id(),
				'sources'   => array_map( static fn ( Source $other ): string => $other->id(), $able ),
				'next_step' => array(
					'text' => array() === $names
						? __( 'Translate the texts by hand under SiteChorus → Strings.', 'sitechorus' )
						/* translators: %s: Source names, such as "WordPress AI". */
						: sprintf( __( 'Choose a source that translates them: %s.', 'sitechorus' ), wp_sprintf_l( '%l', $names ) ),
				),
			)
		);
		throw $refusal;
	}

	/**
	 * Refuse a source that does not translate the texts of images, naming
	 * the sources that do.
	 *
	 * @param Source $source Source.
	 * @throws ServiceError `sitechorus_media_unsupported`.
	 */
	private function require_media( Source $source ): void {
		if ( $source->capabilities()->media ) {
			return;
		}

		$able = array();

		foreach ( $this->sources->all() as $other ) {
			if ( $other->capabilities()->media && $other->capabilities()->runnable ) {
				$able[] = $other;
			}
		}

		$names   = array_map( static fn ( Source $other ): string => $other->label(), $able );
		$refusal = ServiceError::refused(
			'sitechorus_media_unsupported',
			__( 'This source does not translate the texts of images.', 'sitechorus' ),
			array(
				'source'    => $source->id(),
				'sources'   => array_map( static fn ( Source $other ): string => $other->id(), $able ),
				'next_step' => array(
					'text' => array() === $names
						? __( 'Write the texts of the image on its page in the media library, in the Languages box.', 'sitechorus' )
						/* translators: %s: Source names, such as "WordPress AI". */
						: sprintf( __( 'Choose a source that translates them: %s.', 'sitechorus' ), wp_sprintf_l( '%l', $names ) ),
				),
			)
		);
		throw $refusal;
	}

	/**
	 * The estimate a start confirms, after checking it was made for this
	 * request and nothing changed since.
	 *
	 * @param Actor      $actor    Who starts.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared The request resolved again.
	 * @phpstan-param Prepared $prepared
	 * @return string The estimate ID.
	 * @throws ServiceError When the estimate does not confirm this run.
	 */
	private function confirmed_estimate( Actor $actor, RunRequest $request, array $prepared ): string {
		$id  = (string) $request->confirm_estimate;
		$job = $this->jobs->find( $id );

		if ( null === $job ) {
			$refusal = ServiceError::not_found(
				'sitechorus_estimate_not_found',
				/* translators: %s: Estimate ID. */
				sprintf( __( 'There is no estimate with the ID "%s". Get a new estimate.', 'sitechorus' ), $id ),
				array( 'estimate' => $id )
			);
			throw $refusal;
		}

		if ( ! $job->belongs_to( $actor ) ) {
			$refusal = self::mismatch( $id, array( 'caller' ) );
			throw $refusal;
		}

		if ( Job::ESTIMATED !== $job->status ) {
			$refusal = self::estimate_used( $id );
			throw $refusal;
		}

		if ( null !== $job->expires_at && $job->expires_at < gmdate( 'Y-m-d H:i:s' ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_estimate_expired',
				__( 'The estimate is older than an hour. Get a new estimate; it is valid for an hour.', 'sitechorus' ),
				array(
					'estimate'   => $id,
					'expired_at' => JobView::time( $job->expires_at ),
				)
			);
			throw $refusal;
		}

		$mismatched = array();
		$editions   = $prepared['editions'];
		$stored     = $job->editions;
		sort( $editions );
		sort( $stored );

		foreach (
			array(
				'source'          => $job->source === $prepared['source']->id(),
				'editions'        => $stored === $editions,
				'operation'       => $job->operation === $request->operation && $job->part_key === $request->key,
				'creation_status' => $job->creation_status === $prepared['creation_status'],
				'source_options'  => self::stored_options( $job ) === $prepared['options'],
			) as $field => $same
		) {
			if ( ! $same ) {
				$mismatched[] = $field;
			}
		}

		if ( array() !== $mismatched ) {
			$refusal = self::mismatch( $id, $mismatched );
			throw $refusal;
		}

		if ( ! hash_equals( $job->binding, $prepared['binding'] ) ) {
			// The new estimate of a remote source needs its provider's price, since a person asked to start.
			$fresh_prepared = $prepared['source'] instanceof RemoteJobSource && null === $prepared['remote'] ? $this->prepare( $actor, $request, self::PRICE_REMOTE ) : $prepared;
			$fresh          = $this->store_estimate( $actor, $request, $this->with_remote_offers( $actor, $request, $fresh_prepared ) );
			$estimate       = $this->view->estimate( $fresh, $actor );
			$work           = array_filter( $fresh_prepared['items'], static fn ( PlannedItem $item ): bool => $item->is_work() );

			$refusal = ServiceError::refused(
				'sitechorus_estimate_changed',
				array() === $work
					? __( 'Nothing the estimate covered is left to translate, so nothing was started.', 'sitechorus' )
					: sprintf(
						/* translators: %s: Number of words, such as "about 790 words". */
						__( 'The content or the notes changed since the estimate, so nothing was started. The new estimate is %s; confirm it to start the run.', 'sitechorus' ),
						Labels::about_words( (int) $estimate['words'] )
					),
				array(
					'estimate'     => $id,
					'new_estimate' => $estimate,
				)
			);
			throw $refusal;
		}//end if

		return $id;
	}

	/**
	 * The run options an estimate was made with.
	 *
	 * @param Job $job Estimate.
	 * @return array<string,string>
	 */
	private static function stored_options( Job $job ): array {
		return $job->run_options();
	}

	/**
	 * Store an estimate for an hour.
	 *
	 * @param Actor      $actor    Who asked.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Resolved request.
	 * @phpstan-param Prepared $prepared
	 * @return Job
	 */
	private function store_estimate( Actor $actor, RunRequest $request, array $prepared ): Job {
		$job = $this->new_job( $actor, $request, $prepared, Ulid::generate()->to_string(), Job::ESTIMATED );
		$this->jobs->insert( $job );

		return $job;
	}

	/**
	 * A job row for a request.
	 *
	 * @param Actor      $actor    Who asked.
	 * @param RunRequest $request  Request.
	 * @param array      $prepared Resolved request.
	 * @phpstan-param Prepared $prepared
	 * @param string     $job_id   ID.
	 * @param string     $status   `estimated` or `queued`.
	 * @return Job
	 */
	private function new_job( Actor $actor, RunRequest $request, array $prepared, string $job_id, string $status ): Job {
		$capabilities = $prepared['source']->capabilities();
		$now          = time();

		return new Job(
			$job_id,
			Job::KIND_TRANSLATE,
			$request->operation,
			$request->key,
			$status,
			$prepared['source']->id(),
			$prepared['editions'],
			$request->selection->to_array(),
			$prepared['creation_status'],
			$prepared['binding'],
			$prepared['estimate'],
			$capabilities->unit,
			$capabilities->paid,
			Job::ESTIMATED === $status ? 0 : $prepared['amount'],
			0,
			null,
			'',
			0,
			'',
			$actor->user_id,
			$actor->channel,
			$actor->client,
			$actor->connection,
			false,
			gmdate( 'Y-m-d H:i:s', $now ),
			gmdate( 'Y-m-d H:i:s', $now + self::ESTIMATE_LIFETIME ),
			null,
			null
		);
	}

	/**
	 * Job items from planned items, each with its share of the reservation.
	 *
	 * @param string               $job_id  Run ID.
	 * @param array                $planned Planned items.
	 * @phpstan-param list<PlannedItem> $planned
	 * @param bool                 $paid    Whether items reserve a share: a paid source that prices per item (a remote job source prices whole requests, so its items carry none).
	 * @param array<string,string> $ids Item IDs by pair, given to a remote source's batches at the estimate.
	 * @return list<JobItem>
	 */
	private static function job_items( string $job_id, array $planned, bool $paid, array $ids = array() ): array {
		$items = array();

		foreach ( $planned as $item ) {
			$error = null === $item->error ? null : array(
				'code'    => $item->error->error_code,
				'message' => $item->error->getMessage(),
				'details' => array_diff_key( $item->error->details, array( 'next_step' => true ) ),
			);

			$items[] = new JobItem(
				$ids[ self::pair_key( $item ) ] ?? Ulid::generate()->to_string(),
				$job_id,
				$item->source_post,
				$item->edition,
				$item->target_post,
				$item->action,
				$item->status,
				$item->fingerprint,
				$item->plan,
				$item->batch?->words() ?? 0,
				null === $item->batch ? 0 : count( $item->batch->keys() ),
				$item->kept,
				$paid && $item->is_work() ? $item->amount() : 0,
				0,
				array(),
				array(),
				0,
				null,
				0,
				JobItem::KEPT_FOR_DECISION === $item->status ? $item->kept : 0,
				$error,
				$item->note,
				'',
				'',
				$item->object_kind
			);
		}//end foreach

		return $items;
	}

	/**
	 * The estimate of planned items.
	 *
	 * @param Source $source      Source.
	 * @param array  $items       Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @param int    $unsupported Objects that matched and that runs do not translate.
	 * @param int    $unpublished Originals a filter left out because they are not published.
	 * @param string $operation   The run's operation, for the sentence about parts edited by hand.
	 * @return array<string,mixed>
	 */
	private static function summary( Source $source, array $items, int $unsupported, int $unpublished = 0, string $operation = Job::OPERATION_RUN ): array {
		$capabilities = $source->capabilities();
		$words        = 0;
		$characters   = 0;
		$segments     = 0;
		$kept         = 0;
		$edited       = 0;
		$existing     = 0;
		$adapted      = 0;
		$cost         = 0.0;
		$priced       = true;
		$posts        = array();
		$terms        = array();
		$strings      = array();
		$media        = array();
		$media_items  = 0;
		$worked       = array();
		$languages    = array();
		$left_out     = array();
		$reused       = null;
		$outside      = array(
			'site_parts'  => array(),
			'unpublished' => array(),
			'images'      => array(),
			'words'       => 0,
		);
		$counts       = array(
			'total'                    => count( $items ),
			JobItem::ACTION_CREATE     => 0,
			JobItem::ACTION_UPDATE     => 0,
			JobItem::SKIPPED           => 0,
			JobItem::FAILED            => 0,
			JobItem::LEFT_OUTDATED     => 0,
			JobItem::KEPT_FOR_DECISION => 0,
		);

		foreach ( $items as $item ) {
			// The parts edited by hand in the selected translations, the pairs that have a version already, and the adapted versions left to a person.
			$edited   += $item->edited_by_hand;
			$existing += $item->has_version() ? 1 : 0;
			$adapted  += $item->adapted ? 1 : 0;

			if ( ObjectRef::TERM === $item->object_kind ) {
				$terms[ $item->source_post ] = is_string( $item->plan[ JobItem::TERM_TAXONOMY ] ?? null ) ? $item->plan[ JobItem::TERM_TAXONOMY ] : '';
			} elseif ( JobItem::KIND_STRING === $item->object_kind ) {
				$strings[ $item->source_post ] = true;
			} elseif ( JobItem::KIND_MEDIA === $item->object_kind ) {
				$media[ $item->source_post ] = true;
			} else {
				$posts[ $item->source_post ] = (string) get_post_type( $item->source_post );
			}

			if ( $item->is_work() ) {
				++$counts[ $item->action ];
				$kept  += $item->kept;
				$reused = self::add_reused( $reused, $item->reused );

				if ( JobItem::KIND_MEDIA === $item->object_kind ) {
					++$media_items;
				}

				// What the run works on of the selection, whatever the number of languages, so the dialog names "60 posts into 3 languages". The images a run takes along with its posts are not what the person selected; the dialog names them in a sentence of their own.
				if ( JobItem::KIND_MEDIA !== $item->object_kind || ( $item->plan[ JobItem::MEDIA_POST ] ?? 0 ) < 1 ) {
					$worked[ $item->object_kind . ':' . $item->source_post ] = true;
				}

				$languages[ $item->edition ] = true;

				// What the coverage counts leave out: site parts, originals that are not published, and the texts of images (coverage counts images, not their words).
				$outside_kind = match ( $item->object_kind ) {
					ObjectRef::POST => self::outside_coverage_kind( $item->source_post, $posts[ $item->source_post ] ?? '' ),
					JobItem::KIND_MEDIA => 'images',
					default => null,
				};

				if ( null !== $outside_kind ) {
					$outside[ $outside_kind ][ $item->source_post ] = true;
					$outside['words']                              += $item->estimate->words ?? 0;
				}

				if ( null === $item->estimate ) {
					continue;
				}

				$words      += $item->estimate->words;
				$characters += $item->estimate->characters;
				$segments   += $item->estimate->segments;

				if ( null === $item->estimate->cost ) {
					$priced = false;
				} else {
					$cost += $item->estimate->cost;
				}
			} else {
				++$counts[ $item->status ];
				$kept      += $item->kept;
				$left_out[] = $item;
			}//end if
		}//end foreach

		$by_type     = JobView::tally( array_count_values( array_filter( $posts ) ) );
		$by_taxonomy = JobView::tally( array_count_values( array_filter( $terms ) ) );
		$counted     = 'characters' === $capabilities->unit ? $characters : null;
		$allowance   = $source instanceof KeyedSource ? $source->allowance() : null;
		$reuse       = self::reused( $source, $reused );
		$what        = self::what_runs(
			array(
				'posts'        => count( $posts ),
				'terms'        => count( $terms ),
				'strings'      => count( $strings ),
				'media'        => count( $media ),
				'media_items'  => $media_items,
				'post_types'   => $by_type,
				'taxonomies'   => $by_taxonomy,
				'work_objects' => count( $worked ),
			)
		);
		$changed     = self::updates_only( $counts, $media_items, $operation );
		$sentence    = match ( true ) {
			array() !== $strings => self::sentence( $source, $what, $words, 0, Job::OPERATION_RUN, 0, $characters, $allowance ),
			$changed && 0 === $segments => self::no_texts_sentence( $what, $kept, null !== $reuse ),
			default => self::sentence( $source, $what, $words, $kept, $operation, $edited, $characters, $allowance, $changed ),
		};

		return array(
			'words'                => $words,
			'characters'           => $counted,
			'allowance'            => $allowance,
			'segments'             => $segments,
			'cost'                 => $priced && $capabilities->paid ? $cost : null,
			'unit'                 => $capabilities->unit,
			'paid'                 => $capabilities->paid,
			'kept'                 => $kept,
			'edited_by_hand'       => $edited,
			'existing'             => $existing,
			'posts'                => count( $posts ),
			'terms'                => count( $terms ),
			'strings'              => count( $strings ),
			'media'                => count( $media ),
			'media_items'          => $media_items,
			'post_types'           => (object) $by_type,
			'taxonomies'           => (object) $by_taxonomy,
			'items'                => $counts,
			'work_objects'         => count( $worked ),
			'work_editions'        => count( $languages ),
			'skipped_unsupported'  => $unsupported,
			'unpublished_left_out' => $unpublished,
			'adapted_left_out'     => $adapted,
			'indirect_left_out'    => IndirectTranslations::stored( $left_out ),
		) + self::left_out( $left_out ) + array(
			'outside_coverage' => self::outside_coverage( count( $outside['site_parts'] ), count( $outside['unpublished'] ), $outside['words'], count( $outside['images'] ) ),
			'reused'           => $reuse,
			'sentence'         => null === $reuse ? $sentence : $sentence . ' ' . $reuse['sentence'],
		);
	}

	/**
	 * What a run works on, at the start of an estimate's sentence, with the
	 * number of the dialog's button: "3 pages", "6 items", "4 texts"
	 * (`JobView::selection_phrase()`).
	 *
	 * @param array<string,mixed> $summary The counts of an estimate.
	 * @return string
	 */
	private static function what_runs( array $summary ): string {
		if ( (int) $summary['strings'] < 1 ) {
			return JobView::selection_phrase( $summary );
		}

		$texts = JobView::worked_of( $summary, (int) $summary['strings'] );

		/* translators: %s: Number of texts. */
		return sprintf( _n( '%s text', '%s texts', $texts, 'sitechorus' ), number_format_i18n( $texts ) );
	}

	/**
	 * What two items reuse of earlier runs, together.
	 *
	 * @param array|null $sum  So far.
	 * @phpstan-param array{parts:int,words:int,since:string,latest:string}|null $sum
	 * @param array|null $item An item's.
	 * @phpstan-param array{parts:int,words:int,since:string,latest:string}|null $item
	 * @return array{parts:int,words:int,since:string,latest:string}|null
	 */
	private static function add_reused( ?array $sum, ?array $item ): ?array {
		if ( null === $item || null === $sum ) {
			return $item ?? $sum;
		}

		return array(
			'parts'  => $sum['parts'] + $item['parts'],
			'words'  => $sum['words'] + $item['words'],
			'since'  => min( $sum['since'], $item['since'] ),
			'latest' => max( $sum['latest'], $item['latest'] ),
		);
	}

	/**
	 * What an estimate reuses of texts the same source sent for earlier
	 * runs, which cost nothing: the parts, their words (which the
	 * estimate's own `words` leave out), the day (UTC) the oldest of them
	 * arrived, and a sentence: "186 parts use texts UnSpar sent on 23
	 * November for an earlier run. They cost nothing." Null when it reuses
	 * nothing.
	 *
	 * @param Source     $source Source.
	 * @param array|null $reused What the items reuse.
	 * @phpstan-param array{parts:int,words:int,since:string,latest:string}|null $reused
	 * @return array{parts:int,words:int,since:string,sentence:string}|null
	 */
	public static function reused( Source $source, ?array $reused ): ?array {
		if ( null === $reused || $reused['parts'] < 1 ) {
			return null;
		}

		return array(
			'parts'    => $reused['parts'],
			'words'    => $reused['words'],
			'since'    => $reused['since'],
			'sentence' => self::reused_sentence( $source->label(), $reused['parts'], $reused['since'], $reused['latest'] ),
		);
	}

	/**
	 * The sentence of reused texts. The days are UTC, as stored.
	 *
	 * @param string $source Source name, such as "UnSpar".
	 * @param int    $parts  Parts reused.
	 * @param string $since  Day the oldest arrived (`Y-m-d`).
	 * @param string $latest Day the newest arrived (`Y-m-d`).
	 * @return string
	 */
	public static function reused_sentence( string $source, int $parts, string $since, string $latest ): string {
		$when = strtotime( $since . ' 00:00:00 UTC' );
		$utc  = new \DateTimeZone( 'UTC' );
		$date = false === $when ? '' : (string) wp_date( gmdate( 'Y' ) === gmdate( 'Y', $when ) ? 'j F' : 'j F Y', $when, $utc );
		$cost = _n( 'It costs nothing.', 'They cost nothing.', $parts, 'sitechorus' );

		if ( '' === $date ) {
			/* translators: 1: Number of parts, 2: Source name, such as "UnSpar". */
			return sprintf( _n( '%1$s part uses a text %2$s sent for an earlier run.', '%1$s parts use texts %2$s sent for earlier runs.', $parts, 'sitechorus' ), number_format_i18n( $parts ), $source ) . ' ' . $cost;
		}

		if ( $since === $latest ) {
			/* translators: 1: Number of parts, 2: Source name, such as "UnSpar", 3: Day, such as "23 November". */
			return sprintf( _n( '%1$s part uses a text %2$s sent on %3$s for an earlier run.', '%1$s parts use texts %2$s sent on %3$s for an earlier run.', $parts, 'sitechorus' ), number_format_i18n( $parts ), $source, $date ) . ' ' . $cost;
		}

		/* translators: 1: Number of parts, 2: Source name, such as "UnSpar", 3: Day, such as "23 November". */
		return sprintf( __( '%1$s parts use texts %2$s sent for earlier runs since %3$s.', 'sitechorus' ), number_format_i18n( $parts ), $source, $date ) . ' ' . $cost;
	}

	/**
	 * Whether a post an estimate takes is one the coverage counts leave
	 * out: `site_parts` for a template, template part, synced pattern or
	 * navigation menu (`TranslatableTypes::counts_as_content()`),
	 * `unpublished` for another original that is not published (coverage
	 * counts published originals only), null for what coverage counts.
	 *
	 * @param int    $post_id Original.
	 * @param string $type    Its post type.
	 * @return string|null
	 */
	private static function outside_coverage_kind( int $post_id, string $type ): ?string {
		if ( ! TranslatableTypes::counts_as_content( $type ) ) {
			return 'site_parts';
		}

		return 'publish' === get_post_status( $post_id ) ? null : 'unpublished';
	}

	/**
	 * What an estimate counts that `GET /coverage` leaves out: how many
	 * site parts and unpublished originals it takes, how many of its words
	 * they hold (over every language, as `words` counts them), and a
	 * sentence in the site's language when it takes any. Images count here
	 * too: coverage counts the images that need texts, but not their words.
	 * Terms and theme and plugin texts never count here.
	 *
	 * @param int $site_parts  Site parts with work.
	 * @param int $unpublished Unpublished originals with work.
	 * @param int $words       Their estimated words.
	 * @param int $images      Images with work.
	 * @return array{site_parts:int,unpublished:int,images:int,words:int,sentence:string|null}
	 */
	private static function outside_coverage( int $site_parts, int $unpublished, int $words, int $images = 0 ): array {
		/* translators: %s: Number of site parts. */
		$parts = sprintf( _n( '%s site part', '%s site parts', $site_parts, 'sitechorus' ), number_format_i18n( $site_parts ) );
		/* translators: %s: Number of originals that are not published. */
		$originals = sprintf( _n( '%s unpublished original', '%s unpublished originals', $unpublished, 'sitechorus' ), number_format_i18n( $unpublished ) );

		$sentence = match ( true ) {
			/* translators: 1: Number of words, such as "about 650 words", 2: Site parts, such as "5 site parts", 3: Unpublished originals, such as "1 unpublished original". */
			$site_parts > 0 && $unpublished > 0 => sprintf( __( 'Of these, %1$s are in %2$s and %3$s, which the coverage counts leave out.', 'sitechorus' ), Labels::about_words( $words ), $parts, $originals ),
			/* translators: 1: Number of words, such as "about 35 words", 2: Site parts, such as "5 site parts". */
			$site_parts > 0 => sprintf( __( 'Of these, %1$s are in %2$s, such as templates and menus, which the coverage counts leave out.', 'sitechorus' ), Labels::about_words( $words ), $parts ),
			/* translators: 1: Number of words, such as "about 610 words", 2: Unpublished originals, such as "1 unpublished original". */
			$unpublished > 0 => sprintf( __( 'Of these, %1$s are in %2$s, which the coverage counts leave out.', 'sitechorus' ), Labels::about_words( $words ), $originals ),
			default => null,
		};

		if ( $images > 0 ) {
			/* translators: %s: Number of images. */
			$texts  = sprintf( _n( 'the texts of %s image', 'the texts of %s images', $images, 'sitechorus' ), number_format_i18n( $images ) );
			$others = array_values( array_filter( array( $site_parts > 0 ? $parts : '', $unpublished > 0 ? $originals : '' ) ) );

			$sentence = array() === $others
				/* translators: 1: Number of words, such as "about 40 words", 2: Images, such as "the texts of 2 images". */
				? sprintf( __( 'Of these, %1$s are in %2$s, whose words the coverage counts leave out.', 'sitechorus' ), Labels::about_words( $words ), $texts )
				/* translators: 1: Number of words, such as "about 650 words", 2: Site parts and unpublished originals, such as "5 site parts", 3: Images, such as "the texts of 2 images". */
				: sprintf( __( 'Of these, %1$s are in %2$s and %3$s, which the coverage counts leave out.', 'sitechorus' ), Labels::about_words( $words ), wp_sprintf_l( '%l', $others ), $texts );
		}

		return array(
			'site_parts'  => $site_parts,
			'unpublished' => $unpublished,
			'images'      => $images,
			'words'       => $words,
			'sentence'    => $sentence,
		);
	}

	/**
	 * The planned items an estimate leaves out (failed, kept for a
	 * decision, left outdated or skipped), so a stored estimate can say
	 * which and why before any run exists: at most `LEFT_OUT_LIMIT`, failed
	 * ones first in the order of `LEFT_OUT_ORDER`, then by object and
	 * language, and the number of the others. IDs, notes and error codes
	 * only; the reader's titles are added when the estimate is shown
	 * (`JobView::estimate()`).
	 *
	 * @param array $items Planned items that are not work.
	 * @phpstan-param list<PlannedItem> $items
	 * @return array{left_out:list<array{object:array{kind:string,id:int},edition:string,status:string,note:string|null,error:array{code:string,message:string}|null}>,left_out_more:int}
	 */
	private static function left_out( array $items ): array {
		$order = array_flip( self::LEFT_OUT_ORDER );

		usort(
			$items,
			static fn ( PlannedItem $a, PlannedItem $b ): int => array( $order[ $a->status ] ?? count( $order ), $a->object_kind, $a->source_post, $a->edition ) <=> array( $order[ $b->status ] ?? count( $order ), $b->object_kind, $b->source_post, $b->edition )
		);

		$listed = array();

		foreach ( array_slice( $items, 0, self::LEFT_OUT_LIMIT ) as $item ) {
			$listed[] = array(
				'object'  => array(
					'kind' => $item->object_kind,
					'id'   => $item->source_post,
				),
				'edition' => $item->edition,
				'status'  => $item->status,
				'note'    => '' === $item->note ? null : $item->note,
				'error'   => null === $item->error ? null : array(
					'code'    => $item->error->error_code,
					'message' => $item->error->getMessage(),
				),
			);
		}

		return array(
			'left_out'      => $listed,
			'left_out_more' => max( 0, count( $items ) - self::LEFT_OUT_LIMIT ),
		);
	}

	/**
	 * Whether a run only updates translations, so the words it sends are
	 * only those of the parts that changed: it has updates, and nothing to
	 * create but the texts of images (which make no translation). A run
	 * that translates again sends every part, so it is not one.
	 *
	 * @param array<string,int> $counts      The estimate's item counts by action and status.
	 * @param int               $media_items Items that fill the texts of an image.
	 * @param string            $operation   The run's operation.
	 * @return bool
	 */
	private static function updates_only( array $counts, int $media_items, string $operation ): bool {
		return ! Job::translates_again( $operation ) && (int) ( $counts[ JobItem::ACTION_UPDATE ] ?? 0 ) > 0 && (int) ( $counts[ JobItem::ACTION_CREATE ] ?? 0 ) <= $media_items;
	}

	/**
	 * The estimate in one sentence, as the Translate dialog says it: "12
	 * posts, about 9,800 words." Words are rounded, since they are an
	 * estimate. It names no number of parts: parts are SiteChorus's own
	 * bookkeeping, and the words already say how much there is.
	 *
	 * @param Source                                                                $source   Source.
	 * @param string                                                                $what     What is translated, such as "3 posts and 2 categories" or "4 texts".
	 * @param int                                                                   $words    Words.
	 * @param int                                                                   $kept     Parts edited by hand that are kept.
	 * @param string                                                                $operation The run's operation.
	 * @param int                                                                   $edited   Parts edited by hand, for a run that translates again.
	 * @param int                                                                   $characters Characters, for a source that counts them.
	 * @param array{used:int,limit:int,left:int,unit:string,checked_at:string}|null $allowance What is left on the provider's plan.
	 * @param bool                                                                  $changed   Whether the run only updates translations, so its words are those that changed.
	 * @return string
	 */
	private static function sentence( Source $source, string $what, int $words, int $kept, string $operation = Job::OPERATION_RUN, int $edited = 0, int $characters = 0, ?array $allowance = null, bool $changed = false ): string {
		// An update sends only the parts that changed, so its words say so.
		$about = $changed ? Labels::about_changed_words( $words ) : Labels::about_words( $words );

		if ( $source->capabilities()->paid && 'characters' === $source->capabilities()->unit ) {
			$sentence = self::characters_sentence( $source, $what, $words, $characters, $allowance, $changed );
		} elseif ( $source->capabilities()->paid ) {
			$sentence = sprintf(
				/* translators: 1: What is translated, such as "3 posts and 2 categories", 2: Number of words, such as "about 790 words", 3: Source name. */
				__( '%1$s, %2$s. Runs with your key; %3$s does not report a price.', 'sitechorus' ),
				$what,
				$about,
				$source->label()
			);
		} else {
			/* translators: 1: What is translated, such as "3 posts and 2 categories", 2: Number of words, such as "about 790 words". */
			$sentence = sprintf( __( '%1$s, %2$s.', 'sitechorus' ), $what, $about );

			if ( ManualSource::ID === $source->id() ) {
				$sentence .= ' ' . __( 'Nothing is sent anywhere.', 'sitechorus' );
			}
		}

		$hand = self::hand_edits_sentence( $kept, $edited, $operation );

		return '' === $hand ? $sentence : $sentence . ' ' . $hand;
	}

	/**
	 * The estimate of an update that needs no text: parts moved or went, or
	 * something outside the texts changed, such as an image. Or an earlier
	 * run has the texts that changed already.
	 *
	 * @param string $what   What is updated, such as "3 posts".
	 * @param int    $kept   Parts edited by hand that are kept.
	 * @param bool   $reuses Whether it uses texts of an earlier run.
	 * @return string
	 */
	private static function no_texts_sentence( string $what, int $kept, bool $reuses ): string {
		$sentence = $reuses
			/* translators: %s: What is updated, such as "3 posts and 2 pages". */
			? __( '%s. Nothing has to be translated.', 'sitechorus' )
			/* translators: %s: What is updated, such as "3 posts and 2 pages". */
			: __( '%s. None of the texts changed, so nothing has to be translated and it costs nothing.', 'sitechorus' );

		return trim( sprintf( $sentence, $what ) . ' ' . self::hand_edits_sentence( $kept, 0, Job::OPERATION_RUN ) );
	}

	/**
	 * The estimate of a source that counts characters against the site's
	 * plan, such as DeepL: "12 pages, 9,800 words, about 61,000 characters.
	 * DeepL counts characters against your plan.", then what is left on the
	 * plan when the check of this estimate found it ("Your DeepL plan has
	 * 480,000 characters left."), or, when the run needs more than that,
	 * the warning (the run may still start): "This run needs about 61,000
	 * characters, but your DeepL plan has 12,000 left. DeepL stops
	 * translating when they run out."
	 *
	 * @param Source                                                                $source     Source.
	 * @param string                                                                $what       What is translated, such as "12 pages".
	 * @param int                                                                   $words      Words.
	 * @param int                                                                   $characters Characters.
	 * @param array{used:int,limit:int,left:int,unit:string,checked_at:string}|null $allowance What is left on the plan.
	 * @param bool                                                                  $changed   Whether the run only updates translations, so its words are those that changed.
	 * @return string
	 */
	private static function characters_sentence( Source $source, string $what, int $words, int $characters, ?array $allowance, bool $changed = false ): string {
		$sentence = sprintf(
			/* translators: 1: What is translated, such as "12 pages", 2: Number of words, such as "9,800 words", 3: Number of characters, such as "about 61,000 characters", 4: Source name. */
			__( '%1$s, %2$s, %3$s. %4$s counts characters against your plan.', 'sitechorus' ),
			$what,
			$changed ? Labels::about_changed_words( $words ) : Labels::amount( $words, 'words' ),
			Labels::about_characters( $characters ),
			$source->label()
		);

		if ( null === $allowance ) {
			return $sentence;
		}

		if ( $characters > $allowance['left'] ) {
			return $sentence . ' ' . sprintf(
				/* translators: 1: Number of characters, such as "about 61,000 characters", 2: Source name, 3: Characters left, such as "12,000". */
				__( 'This run needs %1$s, but your %2$s plan has %3$s left. %2$s stops translating when they run out.', 'sitechorus' ),
				Labels::about_characters( $characters ),
				$source->label(),
				number_format_i18n( $allowance['left'] )
			);
		}

		/* translators: 1: Source name, 2: Characters left, such as "480,000 characters". */
		return $sentence . ' ' . sprintf( __( 'Your %1$s plan has %2$s left.', 'sitechorus' ), $source->label(), Labels::amount( $allowance['left'], 'characters' ) );
	}

	/**
	 * What an estimate says about parts edited by hand: for a run that
	 * translates again, how many stay as they are ("12 parts you edited by
	 * hand stay as they are.") or are translated again too, with
	 * `include_edited`; for every other run, the parts kept for a decision
	 * ("…are kept and not counted."). Empty when there are none.
	 *
	 * @param int    $kept      Parts whose decision is open.
	 * @param int    $edited    Parts locked as edited by hand.
	 * @param string $operation The run's operation.
	 * @return string
	 */
	public static function hand_edits_sentence( int $kept, int $edited, string $operation ): string {
		if ( Job::translates_again( $operation ) ) {
			if ( $edited <= 0 ) {
				return '';
			}

			return Job::OPERATION_AGAIN_ALL === $operation
				/* translators: %s: Number of parts. */
				? sprintf( _n( '%s part you edited by hand is translated again too.', '%s parts you edited by hand are translated again too.', $edited, 'sitechorus' ), number_format_i18n( $edited ) )
				/* translators: %s: Number of parts. */
				: sprintf( _n( '%s part you edited by hand stays as it is.', '%s parts you edited by hand stay as they are.', $edited, 'sitechorus' ), number_format_i18n( $edited ) );
		}

		if ( $kept <= 0 ) {
			return '';
		}

		/* translators: %s: Number of parts. */
		return sprintf( _n( '%s part you edited by hand is kept and not counted.', '%s parts you edited by hand are kept and not counted.', $kept, 'sitechorus' ), number_format_i18n( $kept ) );
	}

	/**
	 * What an estimate is bound to of the items: each pair, its action and
	 * the source's state.
	 *
	 * @param array                $items   Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @param array<string,string> $options The source's run options, part of the binding.
	 * @return string
	 */
	private static function binding( array $items, array $options = array() ): string {
		$lines = array_map( static fn ( PlannedItem $item ): string => $item->binding(), $items );
		sort( $lines );

		if ( array() !== $options ) {
			$lines[] = 'options|' . (string) wp_json_encode( $options );
		}

		return hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * Whether nothing of what a run does is sent to its source: parts only
	 * moved or went, only something outside the texts changed, or texts
	 * that arrived before are used again. There is no price to confirm.
	 *
	 * @param PlannedItem[] $work Items with work.
	 * @return bool
	 */
	private static function sends_nothing( array $work ): bool {
		return array() === array_filter( $work, static fn ( PlannedItem $item ): bool => null === $item->batch || ! $item->batch->is_empty() );
	}

	/**
	 * The plain sentences of a dry run.
	 *
	 * @param array  $prepared Resolved request.
	 * @phpstan-param Prepared $prepared
	 * @param bool   $paid      Whether the source is paid.
	 * @param array  $estimate  The estimate as the reader sees it, with titles.
	 * @phpstan-param array<string,mixed> $estimate
	 * @param string $operation The run's operation.
	 * @return list<string>
	 */
	private function dry_run_summary( array $prepared, bool $paid, array $estimate, string $operation = Job::OPERATION_RUN ): array {
		$counts  = $prepared['estimate']['items'];
		$lines   = array( (string) $prepared['estimate']['sentence'] );
		$work    = $counts[ JobItem::ACTION_CREATE ] + $counts[ JobItem::ACTION_UPDATE ];
		$outside = $prepared['estimate']['outside_coverage']['sentence'] ?? null;
		// Image items fill texts on the image itself: they make no translation.
		$images = count( array_filter( $prepared['items'], static fn ( PlannedItem $item ): bool => JobItem::KIND_MEDIA === $item->object_kind && $item->is_work() ) );
		$create = $counts[ JobItem::ACTION_CREATE ] - $images;

		// What the estimate counts beyond coverage, right after its own sentence.
		if ( is_string( $outside ) ) {
			$lines[] = $outside;
		}

		if ( (int) ( $prepared['estimate']['strings'] ?? 0 ) > 0 ) {
			if ( $work > 0 ) {
				/* translators: %d: Number of texts and languages. */
				$lines[] = sprintf( _n( 'Translate %d text; it shows on the site when the run ends.', 'Translate %d texts; they show on the site when the run ends.', $work, 'sitechorus' ), $work );
			}
		} elseif ( $create > 0 ) {
			$lines[] = 'draft' === $prepared['creation_status']
				/* translators: %d: Number of translations. */
				? sprintf( _n( 'Create %d translation as a draft.', 'Create %d translations as drafts.', $create, 'sitechorus' ), $create )
				/* translators: %d: Number of translations. */
				: sprintf( _n( 'Create and publish %d translation.', 'Create and publish %d translations.', $create, 'sitechorus' ), $create );
		}

		if ( $images > 0 ) {
			/* translators: %d: Number of images and languages. */
			$lines[] = sprintf( _n( 'Fill the missing texts of %d image; texts that are already there stay as they are.', 'Fill the missing texts of %d images; texts that are already there stay as they are.', $images, 'sitechorus' ), $images );
		}

		if ( $counts[ JobItem::ACTION_UPDATE ] > 0 && Job::translates_again( $operation ) ) {
			$lines[] = self::again_sentence( $prepared['items'] );
		} elseif ( $counts[ JobItem::ACTION_UPDATE ] > 0 && 0 === (int) ( $prepared['estimate']['strings'] ?? 0 ) ) {
			/* translators: %d: Number of translations. */
			$lines[] = sprintf( _n( 'Update %d translation; it keeps its publication state.', 'Update %d translations; they keep their publication state.', $counts[ JobItem::ACTION_UPDATE ], 'sitechorus' ), $counts[ JobItem::ACTION_UPDATE ] );
		}

		$left    = $counts[ JobItem::SKIPPED ] + $counts[ JobItem::LEFT_OUTDATED ] + $counts[ JobItem::FAILED ] + $counts[ JobItem::KEPT_FOR_DECISION ];
		$lines   = array_merge( $lines, self::left_out_sentences( $left, $estimate['left_out'] ) );
		$adapted = self::adapted_sentence( $prepared['estimate'] );

		if ( '' !== $adapted ) {
			$lines[] = $adapted;
		}

		// Up to three items are named one by one above, each with its reason.
		if ( $left > 3 && null !== $estimate['indirect_left_out'] ) {
			$lines[] = $estimate['indirect_left_out']['sentence'];
		}

		if ( $paid && ! self::sends_nothing( array_filter( $prepared['items'], static fn ( PlannedItem $item ): bool => $item->is_work() ) ) ) {
			$lines[] = __( 'Confirm the estimate with confirm_estimate to start the run.', 'sitechorus' );
		}

		return $lines;
	}

	/**
	 * "1 adapted version is left to you.", for a run whose selection holds
	 * adapted versions with changes; empty when it holds none.
	 *
	 * @param array<string,mixed> $estimate An estimate.
	 * @return string
	 */
	public static function adapted_sentence( array $estimate ): string {
		$adapted = (int) ( $estimate['adapted_left_out'] ?? 0 );

		return $adapted < 1
			? ''
			/* translators: %s: Number of adapted versions. */
			: sprintf( _n( '%s adapted version is left to you.', '%s adapted versions are left to you.', $adapted, 'sitechorus' ), number_format_i18n( $adapted ) );
	}

	/**
	 * What a run that translates again does, in a dry run's words:
	 * "Translate 26 posts into English again; they keep their addresses and
	 * publication state."
	 *
	 * @param array $items Planned items.
	 * @phpstan-param list<PlannedItem> $items
	 * @return string
	 */
	private static function again_sentence( array $items ): string {
		$posts     = array();
		$languages = array();

		foreach ( $items as $item ) {
			if ( ObjectRef::POST === $item->object_kind && JobItem::ACTION_UPDATE === $item->action && $item->is_work() ) {
				$posts[ $item->source_post ] = (string) get_post_type( $item->source_post );
				$languages[ $item->edition ] = Labels::language( $item->edition );
			}
		}

		$phrase = JobView::count_phrase( count( $posts ), 0, JobView::tally( array_count_values( array_filter( $posts ) ) ) );

		return 1 === count( $posts )
			/* translators: 1: What is translated, such as "1 post", 2: Languages, such as "English". */
			? sprintf( __( 'Translate %1$s into %2$s again; it keeps its address and publication state.', 'sitechorus' ), $phrase, Labels::language_list( array_values( $languages ) ) )
			/* translators: 1: What is translated, such as "26 posts", 2: Languages, such as "English". */
			: sprintf( __( 'Translate %1$s into %2$s again; they keep their addresses and publication state.', 'sitechorus' ), $phrase, Labels::language_list( array_values( $languages ) ) );
	}

	/**
	 * What an estimate leaves out, in words: up to three items one by one
	 * with their reason, "Leave out "Privacy Policy" in French: Already up
	 * to date.", else how many and that the estimate lists them, the first
	 * `LEFT_OUT_LIMIT` when there are more. An item the reader may not read
	 * is named by nothing but its language. No run exists yet, so the
	 * sentences point to the estimate, never to a run.
	 *
	 * @param int   $left     Items left out.
	 * @param array $left_out The estimate's `left_out` as the reader sees it.
	 * @phpstan-param list<array<string,mixed>> $left_out
	 * @return list<string>
	 */
	private static function left_out_sentences( int $left, array $left_out ): array {
		if ( $left < 1 ) {
			return array();
		}

		if ( $left > self::LEFT_OUT_LIMIT ) {
			return array(
				/* translators: 1: Number of items, 2: Number of items the estimate lists. */
				sprintf( __( 'Leave out %1$s items. The estimate lists the first %2$s with the reason, failed ones first.', 'sitechorus' ), number_format_i18n( $left ), number_format_i18n( self::LEFT_OUT_LIMIT ) ),
			);
		}

		if ( $left > 3 || count( $left_out ) !== $left ) {
			return array(
				/* translators: %s: Number of items. */
				sprintf( _n( 'Leave out %s item. The estimate lists it with the reason.', 'Leave out %s items. The estimate lists each one with the reason.', $left, 'sitechorus' ), number_format_i18n( $left ) ),
			);
		}

		$lines = array();

		foreach ( $left_out as $entry ) {
			$object = is_array( $entry['object'] ?? null ) ? $entry['object'] : array();

			if ( null === ( $object['id'] ?? null ) ) {
				/* translators: %s: Language name, such as "German". */
				$lines[] = sprintf( __( 'Leave out one item in %s that you may not see.', 'sitechorus' ), Labels::language( (string) ( $entry['edition'] ?? '' ) ) );
				continue;
			}

			$title   = is_string( $entry['title'] ?? null ) && '' !== $entry['title'] ? $entry['title'] : null;
			$named   = null === $title ? self::unnamed( (string) ( $object['kind'] ?? ObjectRef::POST ), (int) $object['id'] ) : sprintf( /* translators: %s: Title of a page, post, category or tag. */ __( '"%s"', 'sitechorus' ), $title );
			$reason  = is_string( $entry['note'] ?? null ) && '' !== $entry['note'] ? $entry['note'] : ( is_string( $entry['error']['message'] ?? null ) ? $entry['error']['message'] : '' );
			$lines[] = '' === $reason
				/* translators: 1: Title in quotes, such as ""Privacy Policy"", 2: Language name. */
				? sprintf( __( 'Leave out %1$s in %2$s.', 'sitechorus' ), $named, Labels::language( (string) ( $entry['edition'] ?? '' ) ) )
				/* translators: 1: Title in quotes, such as ""Privacy Policy"", 2: Language name, 3: Why, a sentence such as "Already up to date.". */
				: sprintf( __( 'Leave out %1$s in %2$s: %3$s', 'sitechorus' ), $named, Labels::language( (string) ( $entry['edition'] ?? '' ) ), $reason );
		}

		return $lines;
	}

	/**
	 * An item that is gone or has no title, named by its kind and ID:
	 * "post 12", "term 8" or "text 412".
	 *
	 * @param string $kind `post`, `term`, `string` or `media`.
	 * @param int    $id   ID.
	 * @return string
	 */
	private static function unnamed( string $kind, int $id ): string {
		if ( JobItem::KIND_STRING === $kind ) {
			/* translators: %d: ID of a theme or plugin text. */
			return sprintf( __( 'text %d', 'sitechorus' ), $id );
		}

		if ( JobItem::KIND_MEDIA === $kind ) {
			/* translators: %d: Attachment ID of an image. */
			return sprintf( __( 'image %d', 'sitechorus' ), $id );
		}

		return ( ObjectRef::TERM === $kind ? ObjectRef::term( $id ) : ObjectRef::post( $id ) )->label();
	}

	/**
	 * The refusal of an estimate made for another request.
	 *
	 * @param string $id     Estimate ID.
	 * @param array  $fields What differs.
	 * @phpstan-param list<string> $fields
	 * @return ServiceError
	 */
	private static function mismatch( string $id, array $fields ): ServiceError {
		return ServiceError::refused(
			'sitechorus_estimate_mismatch',
			/* translators: %s: Differing fields, such as "source, editions". */
			sprintf( __( 'The estimate was made for another request (%s differ). Get an estimate for this request.', 'sitechorus' ), implode( ', ', $fields ) ),
			array(
				'estimate'   => $id,
				'mismatched' => $fields,
			)
		);
	}

	/**
	 * The refusal of an estimate that already started a run.
	 *
	 * @param string $id Estimate ID.
	 * @return ServiceError
	 */
	private static function estimate_used( string $id ): ServiceError {
		return ServiceError::refused(
			'sitechorus_estimate_used',
			__( 'This estimate already started a run, and one estimate starts one run. Get a new estimate for another run.', 'sitechorus' ),
			array(
				'estimate' => $id,
				'job'      => $id,
			)
		);
	}
}
