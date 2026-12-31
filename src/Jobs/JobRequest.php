<?php
/**
 * One request of a run to a remote job source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

/**
 * One request a run sent (or is sending) to a source that translates
 * whole requests at its provider (`Sources\RemoteJobSource`, such as
 * UnSpar): the items it carries with the part keys sent for each, the
 * `Idempotency-Key` and the body exactly as sent (kept until the request
 * ends, so a resend after a crash is byte-identical), the provider's
 * estimate and job reference, its status, the credits it counts against
 * the run (`reserved`, and `charged` once it settled), and its polling
 * state.
 *
 * Statuses: `dispatching` (being sent; the outcome is not known yet),
 * `submitted` (the provider accepted it; polled until it settles),
 * `finished`, `failed` and `cancelled`.
 *
 * `sends` counts the submissions whose outcome was not known (the first
 * one, and the one identical resend a crash or a lost answer allows).
 * `stop` says why the provider was asked to stop the job (`run` when the
 * run was cancelled, `timeout` after a day without progress,
 * `disconnect` while the source was disconnected), and `stop_sent`
 * whether it acknowledged that.
 */
final class JobRequest {

	public const DISPATCHING = 'dispatching';
	public const SUBMITTED   = 'submitted';
	public const FINISHED    = 'finished';
	public const FAILED      = 'failed';
	public const CANCELLED   = 'cancelled';

	public const STATUSES = array( self::DISPATCHING, self::SUBMITTED, self::FINISHED, self::FAILED, self::CANCELLED );

	/**
	 * Statuses of a request that is still in flight.
	 */
	public const IN_FLIGHT = array( self::DISPATCHING, self::SUBMITTED );

	public const STOP_RUN        = 'run';
	public const STOP_TIMEOUT    = 'timeout';
	public const STOP_DISCONNECT = 'disconnect';

	/**
	 * Create a request.
	 *
	 * @param string                     $id               ULID.
	 * @param string                     $job_id           The run.
	 * @param int                        $seq              Its place in the run, from 1.
	 * @param string                     $source           Source ID.
	 * @param array<string,list<string>> $items            Item ID => the part keys sent, in request order.
	 * @param string                     $idempotency_key  `Idempotency-Key` of the submission.
	 * @param string                     $body             The body exactly as sent; empty once the request ended.
	 * @param string                     $estimate_id      The provider's estimate it was sent with, empty for none.
	 * @param string                     $reference        The provider's job ID, empty until it accepted.
	 * @param string                     $status           Status.
	 * @param int                        $reserved         Credits it counts against the run while it runs.
	 * @param int|null                   $charged          Credits the provider charged once it settled.
	 * @param int                        $sends            Submissions whose outcome was not known.
	 * @param string|null                $next_poll_at     When it is polled (or sent again) next, UTC.
	 * @param int                        $polls            Polls made.
	 * @param string|null                $last_progress_at Last time a poll found a newly completed batch, or when it was stopped since, UTC.
	 * @param string|null                $submitted_at     When the provider accepted it, UTC.
	 * @param string                     $stop             Why the provider was asked to stop it, empty for not.
	 * @param bool                       $stop_sent        Whether the provider acknowledged the stop.
	 * @param string                     $created_at       Creation time, UTC.
	 * @param string                     $updated_at       Last change, UTC.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $job_id,
		public readonly int $seq,
		public readonly string $source,
		public readonly array $items,
		public readonly string $idempotency_key,
		public readonly string $body,
		public readonly string $estimate_id,
		public readonly string $reference,
		public readonly string $status,
		public readonly int $reserved,
		public readonly ?int $charged,
		public readonly int $sends,
		public readonly ?string $next_poll_at,
		public readonly int $polls,
		public readonly ?string $last_progress_at,
		public readonly ?string $submitted_at,
		public readonly string $stop,
		public readonly bool $stop_sent,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Whether the request is still in flight.
	 *
	 * @return bool
	 */
	public function in_flight(): bool {
		return in_array( $this->status, self::IN_FLIGHT, true );
	}

	/**
	 * Whether it is due now: never scheduled, or its time has come.
	 *
	 * @param string $now Now, UTC in MySQL format.
	 * @return bool
	 */
	public function is_due( string $now ): bool {
		return null === $this->next_poll_at || $this->next_poll_at <= $now;
	}
}
