<?php
/**
 * The SEO check.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use ActionScheduler;
use Closure;
use SiteChorus\Admin\Labels;
use SiteChorus\Admin\SeoCheckScreen;
use SiteChorus\Content\Counterparts;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\QueueKick;
use SiteChorus\Jobs\Runner;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\RequestLocale;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use SiteChorus\Support\SuccessNextStep;
use Throwable;

/**
 * One check of what search engines may get wrong about the site's
 * languages, with one next step per finding, from what SiteChorus and the
 * SEO plugin store. The Search engines screen, `GET` and `POST /seo/check`
 * and `wp sitechorus seo check` all read and start the same one. It only
 * reads: it changes no content or setting, renders no page and asks no
 * other server.
 *
 * - It works on Action Scheduler (hook `sitechorus_seo_check` with the
 *   check's ID), in actions that stop after about 20 seconds and schedule
 *   the next one. `SeoCheckSteps` knows the work, `SeoCheckState` keeps it
 *   between actions, `SeoCheckFindings` writes the result. Every action
 *   runs as background work (`RequestContext::in_background()`), so it sees
 *   hidden languages whoever's request carries it, and in the site's
 *   language, which the stored findings are written in.
 * - Without a ready Action Scheduler nothing would run it, so a start over
 *   the API or the screen is refused (`sitechorus_seo_check_unavailable`)
 *   and the daily check stores nothing. WP-CLI checks in its own process.
 * - One check runs at a time: starting one while another is queued or
 *   running returns that one. WP-CLI runs a check at once in its own
 *   process and replaces the one queued or running, whose next action then
 *   stops.
 * - A check fails (`failed`) when a step throws, when Action Scheduler
 *   reports that its action failed, shut down unexpectedly or ran too long,
 *   when it goes without a step for half an hour while no action of it
 *   waits or runs, and, for one WP-CLI works through, when a step comes
 *   more than two minutes after the one before. A check whose action is
 *   only late goes on when it runs. A failed check is stored and final: a
 *   late action of it changes nothing. It then has a next step, and the
 *   last result stays readable. The next check that starts takes its
 *   place.
 * - Once a day, on the event `sitechorus_prune_baselines`, a check is
 *   queued when the site has a language besides the main one and the last
 *   result is older than 20 hours.
 * - Starting one over the API, and reading it while it is queued or
 *   running, starts Action Scheduler's queue (`Jobs\QueueKick`), so it also
 *   finishes on a site whose scheduled tasks are off. Reading it also
 *   schedules its next action again when that was lost.
 *
 * Everyone who may translate may read and start it. They may all see
 * hidden languages, so the stored result is answered as it is, apart from
 * the pages that are no longer published (`SeoCheckFindings::current()`).
 *
 * @phpstan-import-type State from SeoCheckState
 * @phpstan-import-type Running from SeoCheckState
 * @phpstan-import-type Progress from SeoCheckState
 * @phpstan-import-type Counts from SeoCheckState
 * @phpstan-import-type Finding from SeoCheckFindings
 * @phpstan-import-type Step from SeoCheckFindings
 * @phpstan-type View array{status:string,checked_at:string|null,started_at:string|null,progress:Progress|null,sentence:string,counts:Counts,findings:list<Finding>|null,next_step:Step|null}
 */
final class SeoCheck {

	/**
	 * Action Scheduler hook of a step; its argument is the check's ID.
	 */
	public const HOOK = 'sitechorus_seo_check';

	/**
	 * What the answer of `POST /seo/check` calls it.
	 */
	public const ACTION = 'check_seo';

	public const NEVER = 'never';
	public const DONE  = 'done';

	/**
	 * The refusal of a start while Action Scheduler, which runs the check,
	 * is not ready.
	 */
	public const UNAVAILABLE = 'sitechorus_seo_check_unavailable';

	/**
	 * The WP-CLI command that checks in its own process.
	 */
	public const CHECK_AGAIN = 'wp sitechorus seo check --again';

	/**
	 * What became of a step: work is left (`SeoCheckState::RUNNING`), the
	 * result is stored (`DONE`), or another check took over.
	 */
	public const REPLACED = 'replaced';

	/**
	 * Seconds one action works.
	 */
	public const BUDGET = Runner::BUDGET;

	/**
	 * Age of the last result, in seconds, after which the daily event
	 * queues a new check.
	 */
	public const DAILY_AFTER = 20 * HOUR_IN_SECONDS;

	/**
	 * Seconds between two saves of the progress within an action.
	 */
	private const SAVE_EVERY = 2.0;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Whether scheduled tasks run.
	 *
	 * @var ScheduledTasks
	 */
	private ScheduledTasks $tasks;

	/**
	 * The clock, in seconds.
	 *
	 * @var Closure():float
	 */
	private Closure $clock;

	/**
	 * Seconds per action.
	 *
	 * @var float
	 */
	private float $budget;

	/**
	 * Pages, terms or images looked at together.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Create the service.
	 *
	 * @param Policy|null         $policy Permission policy.
	 * @param ScheduledTasks|null $tasks  Whether scheduled tasks run.
	 * @param Closure|null        $clock  The clock, for tests.
	 * @phpstan-param (Closure():float)|null $clock
	 * @param float|null          $budget Seconds per action, for tests.
	 * @param int                 $batch  Pages, terms or images looked at together, for tests.
	 */
	public function __construct( ?Policy $policy = null, ?ScheduledTasks $tasks = null, ?Closure $clock = null, ?float $budget = null, int $batch = SeoCheckObjects::BATCH ) {
		$this->policy = $policy ?? new Policy();
		$this->tasks  = $tasks ?? new ScheduledTasks();
		$this->clock  = $clock ?? static fn (): float => microtime( true );
		$this->budget = $budget ?? (float) self::BUDGET;
		$this->batch  = $batch;
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 1 );
		add_action( ScheduledEvents::PRUNE_BASELINES, array( self::class, 'run_daily' ), 30, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'action_failed' ), 10, 1 );
		add_action( 'action_scheduler_unexpected_shutdown', array( self::class, 'action_failed' ), 10, 1 );
		add_action( 'action_scheduler_failed_action', array( self::class, 'action_timed_out' ), 10, 1 );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $id Check ID.
	 */
	public static function run_scheduled( mixed $id = null ): void {
		if ( is_string( $id ) && '' !== $id ) {
			( new self() )->step( $id );
		}
	}

	/**
	 * Action Scheduler gave up on an action of a check: it threw, or its
	 * process ended with a fatal error. The check fails, unless another one
	 * took its place.
	 *
	 * @param mixed $action_id Action Scheduler action ID.
	 */
	public static function action_failed( mixed $action_id ): void {
		$id = self::check_of( $action_id );

		if ( null !== $id ) {
			SeoCheckState::fail( $id );
		}
	}

	/**
	 * Action Scheduler marked an action of a check as failed because it ran
	 * for longer than it allows: its process was killed. The check fails,
	 * unless another action of it waits or runs, as one that following the
	 * check scheduled meanwhile. Action Scheduler reports each action once,
	 * so a check whose step died fails here and not half an hour later.
	 *
	 * @param mixed $action_id Action Scheduler action ID.
	 */
	public static function action_timed_out( mixed $action_id ): void {
		$id = self::check_of( $action_id );

		if ( null !== $id && false === as_next_scheduled_action( self::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP ) ) {
			SeoCheckState::fail( $id );
		}
	}

	/**
	 * The check an Action Scheduler action works on, or null for an action
	 * of something else.
	 *
	 * @param mixed $action_id Action ID.
	 * @return string|null
	 */
	private static function check_of( mixed $action_id ): ?string {
		if ( ! is_numeric( $action_id ) || ! class_exists( ActionScheduler::class, false ) ) {
			return null;
		}

		try {
			$action = ActionScheduler::store()->fetch_action( (string) $action_id );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}

		$args = $action->get_args();

		return self::HOOK === $action->get_hook() && is_string( $args[0] ?? null ) && '' !== $args[0] ? $args[0] : null;
	}

	/**
	 * The daily event: queue a check when the site has a language besides
	 * the main one, none is queued or running, the last result is older
	 * than 20 hours, or there is none, and Action Scheduler can run it.
	 */
	public static function run_daily(): void {
		$state = SeoCheckState::get();
		$last  = null === $state['last'] ? null : IndexNowState::time( $state['last']['checked_at'] );

		if ( count( ( new EditionRegistry() )->all() ) > 1 && ! SeoCheckState::is_busy( $state ) && ( null === $last || $last <= time() - self::DAILY_AFTER ) && ScheduledEvents::action_scheduler_ready() ) {
			( new self() )->start( Actor::system() );
		}
	}

	/**
	 * The stored check, for someone who may read it: what is running, and
	 * the last finished result.
	 *
	 * @param Actor $actor Who reads.
	 * @return View
	 * @throws ServiceError When the actor may not read content.
	 */
	public function read( Actor $actor ): array {
		$this->policy->require_read_content( $actor );

		return self::view( SeoCheckState::get() );
	}

	/**
	 * How many titles several pages of a language share, as the last
	 * finished check counted them, for the Overview: one option is read, and
	 * nothing about the pages themselves.
	 *
	 * @param Actor $actor Who reads.
	 * @return array<string,int> By edition ID; languages without one are left out.
	 * @throws ServiceError When the actor may not read content.
	 */
	public function shared_titles( Actor $actor ): array {
		$this->policy->require_read_content( $actor );

		$titles = array();

		foreach ( SeoCheckState::get()['last']['findings'] ?? array() as $finding ) {
			if ( SeoCheckFindings::TITLES_SHARED === $finding['code'] && null !== $finding['edition'] ) {
				$titles[ $finding['edition'] ] = $finding['count'];
			}
		}

		return $titles;
	}

	/**
	 * The stored check for someone who follows it: as `read()`, and while
	 * one is queued or running in the background, its next action is
	 * scheduled again when it was lost, and started.
	 *
	 * @param Actor $actor Who follows it.
	 * @return View
	 * @throws ServiceError When the actor may not read content.
	 */
	public function follow( Actor $actor ): array {
		$view  = $this->read( $actor );
		$state = SeoCheckState::get();

		if ( null !== $state['running'] && $state['running']['scheduled'] && SeoCheckState::is_busy( $state ) ) {
			self::schedule( $state['running']['id'], false );
		}

		self::kick( $state );

		return $view;
	}

	/**
	 * Queue a check; one that is queued or running goes on instead.
	 *
	 * @param Actor $actor Who starts it.
	 * @return bool Whether a new one was queued.
	 * @throws ServiceError When the actor may not translate, or Action Scheduler is not ready to run the check.
	 */
	public function start( Actor $actor ): bool {
		$this->policy->require_check_seo( $actor );
		self::require_background();

		$begun = SeoCheckState::begin( true, false );

		if ( $begun['running']['scheduled'] ) {
			// Also for the one that goes on, in case its action was lost.
			self::schedule( $begun['running']['id'], false );
		}

		return $begun['started'];
	}

	/**
	 * `POST /seo/check`: start a check and its queue, and answer what `GET`
	 * answers then. A dry run says whether a check would start. Both are
	 * refused while Action Scheduler is not ready, because nothing would
	 * run the check.
	 *
	 * @param Actor $actor   Who starts it.
	 * @param bool  $dry_run Whether only to say what would happen.
	 * @return array{action:string,dry_run:bool,changed:bool,summary?:list<string>,status:string,checked_at:string|null,started_at:string|null,progress:Progress|null,sentence:string,counts:Counts,findings:list<Finding>|null,next_step:Step|null}
	 * @throws ServiceError When the actor may not translate, or Action Scheduler is not ready to run the check.
	 */
	public function request( Actor $actor, bool $dry_run ): array {
		$this->policy->require_check_seo( $actor );
		self::require_background();

		$answer = array(
			'action'  => self::ACTION,
			'dry_run' => $dry_run,
		);

		if ( $dry_run ) {
			$state = SeoCheckState::get();
			$busy  = SeoCheckState::is_busy( $state );

			return $answer + array(
				'changed' => ! $busy,
				'summary' => array( $busy ? __( 'A check is already running.', 'sitechorus' ) : __( 'SiteChorus would check what search engines see.', 'sitechorus' ) ),
			) + self::view( $state );
		}

		$started = $this->start( $actor );
		$state   = SeoCheckState::get();

		self::kick( $state );

		return $answer + array( 'changed' => $started ) + self::view( $state );
	}

	/**
	 * Run a new check now, in this process, as WP-CLI does. It replaces one
	 * that is queued or running.
	 *
	 * @param Actor        $actor    Who runs it.
	 * @param Closure|null $progress Told what the check says about itself after each saved step.
	 * @phpstan-param (Closure(string):void)|null $progress
	 * @return string `DONE` when its result was stored, `SeoCheckState::FAILED` when a step threw or came more than two minutes after the one before, `REPLACED` when another check took its place meanwhile.
	 * @throws ServiceError When the actor may not translate.
	 */
	public function run( Actor $actor, ?Closure $progress = null ): string {
		$this->policy->require_check_seo( $actor );

		$id = SeoCheckState::begin( false, true )['running']['id'];

		do {
			$outcome = $this->step( $id, $progress );
		} while ( SeoCheckState::RUNNING === $outcome );

		return $outcome;
	}

	/**
	 * Work on a check while the budget lasts, then schedule the next action
	 * or store the result. Nothing happens when another check has replaced
	 * this one. When the work throws, the check fails, and what was thrown
	 * goes to the site's error log.
	 *
	 * @param string       $id       Check ID.
	 * @param Closure|null $progress Told what the check says about itself after each saved step.
	 * @phpstan-param (Closure(string):void)|null $progress
	 * @return string `SeoCheckState::RUNNING` when work is left, `DONE`, `SeoCheckState::FAILED` or `REPLACED`.
	 */
	public function step( string $id, ?Closure $progress = null ): string {
		$outcome = self::REPLACED;

		RequestContext::in_background(
			function () use ( $id, $progress, &$outcome ): void {
				// An action may also run in the request of a person with another admin language.
				$switched = switch_to_locale( RequestLocale::site_locale() );

				try {
					$outcome = $this->work( $id, $progress );
				} catch ( Throwable $error ) {
					$outcome = self::stopped( $id, $error );
				} finally {
					if ( $switched ) {
						restore_previous_locale();
					}
				}
			}
		);

		return $outcome;
	}

	/**
	 * A step threw: the check fails, unless another one took its place, and
	 * what was thrown goes to the site's error log, where the next step of
	 * the failed check sends whoever looks.
	 *
	 * @param string    $id    Check ID.
	 * @param Throwable $error What was thrown.
	 * @return string `SeoCheckState::FAILED`, or `REPLACED`.
	 */
	private static function stopped( string $id, Throwable $error ): string {
		$failed = SeoCheckState::fail( $id );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The failed check sends whoever looks to the site's error log.
		error_log( sprintf( 'SiteChorus: the SEO check stopped (%1$s): %2$s in %3$s:%4$d', get_class( $error ), $error->getMessage(), $error->getFile(), $error->getLine() ) );

		return $failed ? SeoCheckState::FAILED : self::REPLACED;
	}

	/**
	 * What became of a check this process can no longer go on with: it
	 * failed, for WP-CLI's own check (a step took too long), or another
	 * check or process took over. A late action of a background check that
	 * failed changes nothing, as for one that was replaced.
	 *
	 * @param string $id Check ID.
	 * @return string `SeoCheckState::FAILED` or `REPLACED`.
	 */
	private static function left_off( string $id ): string {
		return SeoCheckState::stopped_in_process( $id ) ? SeoCheckState::FAILED : self::REPLACED;
	}

	/**
	 * Refuse to start a check that nothing would run: Action Scheduler,
	 * which runs it in the background, is not ready.
	 *
	 * @throws ServiceError When Action Scheduler is not ready.
	 */
	private static function require_background(): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			$refusal = ServiceError::refused( self::UNAVAILABLE, __( 'SiteChorus cannot check this site in the background right now, because WordPress\'s background tasks are not ready here. Nothing was started.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * The work of one action: at least one piece of it, then as much as the
	 * budget allows.
	 *
	 * @param string       $id       Check ID.
	 * @param Closure|null $progress Told what the check says about itself after each saved step.
	 * @phpstan-param (Closure(string):void)|null $progress
	 * @return string `SeoCheckState::RUNNING`, `DONE`, `SeoCheckState::FAILED` or `REPLACED`.
	 */
	private function work( string $id, ?Closure $progress ): string {
		$running = SeoCheckState::running( $id );

		if ( null === $running ) {
			return self::left_off( $id );
		}

		$start  = ( $this->clock )();
		$steps  = new SeoCheckSteps( null, $this->tasks, $this->batch );
		$facts  = SeoCheckFacts::from_stored( $running['found'] );
		$units  = $running['units'] ?? $steps->plan();
		$done   = $running['progress']['done'] ?? 0;
		$total  = $running['progress']['total'] ?? (int) array_sum( array_column( $units, 'objects' ) );
		$saved  = null;
		$worked = false;

		while ( true ) {
			$now = ( $this->clock )();
			$out = $worked && $now - $start >= $this->budget;

			// The first save shows the plan; then about every two seconds, and at the end of the action.
			if ( null === $saved || $out || $now - $saved >= self::SAVE_EVERY ) {
				$running = SeoCheckState::step(
					array(
						'status'   => SeoCheckState::RUNNING,
						'step'     => $units[0]['step'] ?? $running['step'],
						'progress' => array(
							'done'  => min( $done, $total ),
							'total' => $total,
						),
						'units'    => $units,
						'found'    => $facts->to_array(),
					) + $running
				);

				if ( null === $running ) {
					return self::left_off( $id );
				}

				if ( null !== $progress ) {
					$progress( self::progress_sentence( $running ) );
				}

				$saved = $now;
			}//end if

			if ( array() === $units ) {
				break;
			}

			if ( $out ) {
				if ( $running['scheduled'] ) {
					self::schedule( $id, true );
				}

				return SeoCheckState::RUNNING;
			}

			$unit   = $units[0];
			$left   = $steps->work( $unit, $facts );
			$done  += $unit['objects'] - ( $left['objects'] ?? 0 );
			$worked = true;

			array_splice( $units, 0, 1, null === $left ? array() : array( $left ) );
			self::let_go();
		}//end while

		return SeoCheckState::finish( $running, ( new SeoCheckFindings( null, $this->tasks ) )->of( $facts ) ) ? self::DONE : self::left_off( $id );
	}

	/**
	 * What the API answers about the check: `never`, `queued`, `running`,
	 * `done` or `failed`. A failed check has a next step; the findings are
	 * always the last finished result's, without the pages that are no
	 * longer published.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 * @return View
	 */
	public static function view( array $state ): array {
		$last    = $state['last'];
		$running = SeoCheckState::is_busy( $state ) ? $state['running'] : null;
		$failed  = SeoCheckState::has_failed( $state ) ? $state['running'] : null;

		return array(
			'status'     => match ( true ) {
				null !== $running => $running['status'],
				null !== $failed  => SeoCheckState::FAILED,
				null !== $last    => self::DONE,
				default           => self::NEVER,
			},
			'checked_at' => $last['checked_at'] ?? null,
			'started_at' => ( $running ?? $failed )['started_at'] ?? null,
			'progress'   => $running['progress'] ?? null,
			'sentence'   => match ( true ) {
				null !== $running => self::progress_sentence( $running ),
				null !== $failed  => self::failed_sentence( $last['checked_at'] ?? null ),
				null !== $last    => self::result_sentence( $last['checked_at'], $last['counts'] ),
				default           => __( 'SiteChorus has not checked this site yet.', 'sitechorus' ),
			},
			'counts'     => $last['counts'] ?? SeoCheckFindings::counts( array() ),
			'findings'   => null === $last ? null : SeoCheckFindings::current( $last['findings'] ),
			'next_step'  => null === $failed ? null : self::failed_step(),
		);
	}

	/**
	 * A check that stopped before its end, in a sentence, with when the
	 * findings that are still shown were checked.
	 *
	 * @param string|null $checked_at When the last result was finished, or null without one.
	 * @return string
	 */
	public static function failed_sentence( ?string $checked_at ): string {
		$sentence = __( 'The last check stopped before it was done.', 'sitechorus' );

		return null === $checked_at ? $sentence : $sentence . ' ' . self::earlier_sentence( $checked_at );
	}

	/**
	 * The next step of a failed check: check again, in the background or
	 * from the server's command line, and look in the error log if it stops
	 * again.
	 *
	 * @return Step
	 */
	public static function failed_step(): array {
		return SuccessNextStep::of( __( 'Check again. If it stops again, look in the site\'s error log.', 'sitechorus' ), null, self::CHECK_AGAIN, 'POST', '/seo/check' ) + array(
			'docs' => SeoCheckFindings::DOCS . SeoCheckState::FAILED,
			'link' => array(
				'label' => __( 'Open the check', 'sitechorus' ),
				'url'   => SeoCheckScreen::url(),
			),
		);
	}

	/**
	 * When a check was finished, for the middle of a sentence: "today at
	 * 09:12", "yesterday at 09:12", "on 12 December 2026 at 09:12".
	 *
	 * @param string $checked_at ISO 8601 time.
	 * @return string
	 */
	public static function when( string $checked_at ): string {
		$time = IndexNowState::time( $checked_at ) ?? 0;
		$day  = wp_date( 'Y-m-d', $time );
		$at   = Labels::time_of_day( $checked_at );

		return match ( $day ) {
			/* translators: %s: Time of day, such as "09:12". Part of "Checked today at 09:12." */
			wp_date( 'Y-m-d' )                          => sprintf( __( 'today at %s', 'sitechorus' ), $at ),
			/* translators: %s: Time of day, such as "09:12". Part of "Checked yesterday at 09:12." */
			wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) => sprintf( __( 'yesterday at %s', 'sitechorus' ), $at ),
			/* translators: 1: Date, such as "12 December 2026", 2: Time of day, such as "09:12". Part of "Checked on 12 December 2026 at 09:12." */
			default                                     => sprintf( __( 'on %1$s at %2$s', 'sitechorus' ), (string) wp_date( (string) get_option( 'date_format' ), $time ), $at ),
		};
	}

	/**
	 * What stands above the last result while a new check is queued or
	 * running: that it is from the check before.
	 *
	 * @param string $checked_at ISO 8601 time.
	 * @return string
	 */
	public static function earlier_sentence( string $checked_at ): string {
		/* translators: %s: When, such as "today at 09:12" or "on 12 December 2026 at 09:12". */
		return sprintf( __( 'These findings are from the check before, %s.', 'sitechorus' ), self::when( $checked_at ) );
	}

	/**
	 * The last result in one sentence: "Checked today at 09:12: 2 problems,
	 * 3 to look at." What is only good to know is not counted there.
	 *
	 * @param string $checked_at When it was finished.
	 * @param array  $counts     Findings by severity.
	 * @phpstan-param Counts $counts
	 * @return string
	 */
	private static function result_sentence( string $checked_at, array $counts ): string {
		$parts = array();

		if ( $counts['error'] > 0 ) {
			/* translators: %s: Number of problems. */
			$parts[] = sprintf( _n( '%s problem', '%s problems', $counts['error'], 'sitechorus' ), number_format_i18n( $counts['error'] ) );
		}

		if ( $counts['warning'] > 0 ) {
			/* translators: %s: Number of findings worth a look, after "2 problems, ". */
			$parts[] = sprintf( _n( '%s to look at', '%s to look at', $counts['warning'], 'sitechorus' ), number_format_i18n( $counts['warning'] ) );
		}

		return array() === $parts
			/* translators: %s: When, such as "today at 09:12" or "on 12 December 2026 at 09:12". */
			? sprintf( __( 'No problems found. Checked %s.', 'sitechorus' ), self::when( $checked_at ) )
			/* translators: 1: When, such as "today at 09:12" or "on 12 December 2026 at 09:12", 2: What was found, such as "2 problems, 3 to look at". */
			: sprintf( __( 'Checked %1$s: %2$s.', 'sitechorus' ), self::when( $checked_at ), implode( ', ', $parts ) );
	}

	/**
	 * A check that is queued or running in one sentence: "Checking your
	 * pages… 120 of 930.", without numbers until they are known.
	 *
	 * @param array $running Check.
	 * @phpstan-param Running $running
	 * @return string
	 */
	private static function progress_sentence( array $running ): string {
		$progress = $running['progress'];

		return null === $progress || $progress['total'] < 1
			? __( 'Checking your pages…', 'sitechorus' )
			/* translators: 1: Number of pages looked at, 2: Number of pages to look at. */
			: sprintf( __( 'Checking your pages… %1$s of %2$s.', 'sitechorus' ), number_format_i18n( $progress['done'] ), number_format_i18n( $progress['total'] ) );
	}

	/**
	 * Start Action Scheduler's queue while the check's next action is due.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 */
	private static function kick( array $state ): void {
		if ( null !== $state['running'] && SeoCheckState::is_busy( $state ) ) {
			QueueKick::maybe_dispatch_hook( self::HOOK, array( $state['running']['id'] ) );
		}
	}

	/**
	 * Schedule the next action of a check.
	 *
	 * @param string $id        Check ID.
	 * @param bool   $from_step Whether an action that is running schedules it: Action Scheduler then still counts that one, so a waiting one is not looked for.
	 */
	private static function schedule( string $id, bool $from_step ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() || ( ! $from_step && false !== as_next_scheduled_action( self::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP ) ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP, ! $from_step );
	}

	/**
	 * Let go of the objects a batch loaded, so a check of a large site does
	 * not fill the memory.
	 */
	private static function let_go(): void {
		Counterparts::forget();

		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
