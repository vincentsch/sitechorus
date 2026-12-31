<?php
/**
 * When a request to a remote job source is polled next.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

/**
 * The polling rhythm of a request a remote provider works on: after 1, 2
 * and 3 seconds, then every 3 seconds until its first batch is complete
 * or a minute has passed; then 5, 10, 20 and 30 seconds, and at most every
 * 60 seconds. Any progress (a newly complete batch) sets it back to 3
 * seconds. So the first page of a run is applied right after the provider
 * finished it, and a long job is not polled more than once a minute.
 */
final class PollSchedule {

	/**
	 * Most seconds between two polls.
	 */
	public const MAX = 60;

	/**
	 * Seconds after which a request without a complete batch slows down.
	 */
	public const FAST_PHASE = 60;

	/**
	 * Seconds until the next poll.
	 *
	 * @param int        $polls          Polls made so far (0 right after the submission).
	 * @param float      $since_submit   Seconds since the provider accepted the request.
	 * @param float|null $since_progress Seconds since the last progress, null when there was none yet.
	 * @param bool       $progress_now   Whether this poll found a newly complete batch.
	 * @return int
	 */
	public static function delay( int $polls, float $since_submit, ?float $since_progress, bool $progress_now ): int {
		if ( $progress_now ) {
			return 3;
		}

		if ( null === $since_progress && $since_submit < self::FAST_PHASE ) {
			return min( 3, $polls + 1 );
		}

		// Idle time since the last progress, or since the fast phase ended.
		$idle = $since_progress ?? ( $since_submit - self::FAST_PHASE );

		if ( $idle < 5 ) {
			return 5;
		}

		if ( $idle < 15 ) {
			return 10;
		}

		if ( $idle < 35 ) {
			return 20;
		}

		return $idle < 65 ? 30 : self::MAX;
	}
}
