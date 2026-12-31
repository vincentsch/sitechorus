<?php
/**
 * Starting Action Scheduler while someone watches background work.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use ActionScheduler;
use ActionScheduler_AsyncRequest_QueueRunner;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\RemoteJobSource;
use Throwable;

/**
 * Action Scheduler runs due actions about once a minute through WP-Cron,
 * which is too slow for a run that polls its provider every few seconds.
 * While a run of a remote job source has its next action due, a read of that run by someone who may see it
 * (`GET /jobs/{id}`, which the Translate dialog and the Job screen call
 * every few seconds) starts Action Scheduler's asynchronous queue runner,
 * and so does the start of such a run (`maybe_dispatch()`). The read itself never
 * contacts the provider and applies nothing.
 *
 * Other background work someone waits for goes through
 * `maybe_dispatch_hook()` with its action's hook and arguments: the SEO
 * check, when it starts over the API and while `GET /seo/check` follows
 * it. Without this, a check on a site without WP-Cron would wait until
 * someone opens the admin, because REST requests start no queue.
 *
 * It calls `ActionScheduler_AsyncRequest_QueueRunner::maybe_dispatch()`
 * on a new instance built from Action Scheduler's store. Action
 * Scheduler's own admin path does not fit: it runs only when `is_admin()`
 * is true, which REST requests are not, and it holds its lock for a
 * minute. `maybe_dispatch()` skips that lock but still does nothing when
 * the most concurrent batches run or no action is due, and it honours the
 * filter `action_scheduler_allow_async_request_runner` (the integration
 * tests turn it off). The dispatch is a loopback request from the site to
 * itself, never to an outside service. A transient per run, or per check,
 * allows one dispatch every two seconds.
 */
final class QueueKick {

	/**
	 * Prefix of the transient per run or other background work.
	 */
	public const TRANSIENT_PREFIX = 'sitechorus_kick_';

	/**
	 * Seconds between two dispatches for the same work.
	 */
	public const SECONDS = 2;

	/**
	 * Start the queue runner when the run waits for a remote provider and
	 * its next action is due.
	 *
	 * @param Job           $job     Run.
	 * @param Registry|null $sources Sources.
	 * @return bool Whether a dispatch was asked for.
	 */
	public static function maybe_dispatch( Job $job, ?Registry $sources = null ): bool {
		if ( ! in_array( $job->status, Job::ACTIVE, true ) || ! ( $sources ?? new Registry() )->find( $job->source ) instanceof RemoteJobSource ) {
			return false;
		}

		return self::maybe_dispatch_hook( Runner::HOOK, array( $job->id ) );
	}

	/**
	 * Start the queue runner when an action of SiteChorus's group is due:
	 * the same rules for any hook, with at most one dispatch every two
	 * seconds for the same arguments.
	 *
	 * @param string $hook The action's hook.
	 * @param array  $args The action's arguments, as scheduled; the first one names the work (a run's or a check's ID).
	 * @phpstan-param list<string> $args
	 * @return bool Whether a dispatch was asked for.
	 */
	public static function maybe_dispatch_hook( string $hook, array $args ): bool {
		if ( ! ScheduledEvents::action_scheduler_ready() || ! class_exists( ActionScheduler_AsyncRequest_QueueRunner::class ) ) {
			return false;
		}

		$next = as_next_scheduled_action( $hook, $args, ScheduledEvents::ACTION_GROUP );

		// `true` is an async action (due at once) or one that runs right now; Action Scheduler does nothing for the second. False means none waits.
		if ( false === $next || ( is_int( $next ) && $next > time() ) ) {
			return false;
		}

		$key = self::TRANSIENT_PREFIX . ( $args[0] ?? $hook );

		if ( false !== get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, 1, self::SECONDS );

		try {
			( new ActionScheduler_AsyncRequest_QueueRunner( ActionScheduler::store() ) )->maybe_dispatch();
		} catch ( Throwable $error ) {
			unset( $error );
			return false;
		}

		return true;
	}
}
