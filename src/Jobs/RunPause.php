<?php
/**
 * The pause of a run whose source cannot translate right now.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

/**
 * Since when a run is paused, when it tries again, why, for which source,
 * and how many times it has paused in a row (`tries`, which picks the next
 * wait). Stored with the run (`sitechorus_jobs.paused`) and gone once the
 * run goes on or ends.
 *
 * A run pauses instead of failing item after item while its source is down
 * and charges nothing. It tries again after 5, 15, 30 and 60 minutes, then
 * every hour, and never earlier than the source asked for. After a day it
 * gives up.
 */
final class RunPause {

	/**
	 * The source is down or cannot be reached.
	 */
	public const REASON_SOURCE_UNAVAILABLE = 'source_unavailable';

	/**
	 * Minutes until the first, second and third try, and between all later ones.
	 */
	public const WAITS = array( 5, 15, 30, 60 );

	/**
	 * Seconds a run stays paused at most: the first try after that is the last.
	 */
	public const LONGEST = DAY_IN_SECONDS;

	/**
	 * Create a pause.
	 *
	 * @param string $since       When the run paused first (UTC, MySQL format).
	 * @param string $next_try_at When it tries again (UTC, MySQL format).
	 * @param string $reason      Why: `source_unavailable`.
	 * @param string $source      The source it waits for.
	 * @param int    $tries       How many times in a row it has paused, from 1.
	 */
	public function __construct(
		public readonly string $since,
		public readonly string $next_try_at,
		public readonly string $reason,
		public readonly string $source,
		public readonly int $tries
	) {
	}

	/**
	 * A run pauses for the first time.
	 *
	 * @param string $source      The source that cannot translate.
	 * @param int    $now         Unix time.
	 * @param int    $retry_after Seconds the source asked to wait, 0 when it named none.
	 * @return self
	 */
	public static function start( string $source, int $now, int $retry_after = 0 ): self {
		return new self( gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + self::wait( 1, $retry_after ) ), self::REASON_SOURCE_UNAVAILABLE, $source, 1 );
	}

	/**
	 * The pause goes on because a try failed the same way; null once the run
	 * has been paused for a day, when it gives up.
	 *
	 * @param int $now         Unix time.
	 * @param int $retry_after Seconds the source asked to wait, 0 when it named none.
	 * @return self|null
	 */
	public function again( int $now, int $retry_after = 0 ): ?self {
		if ( $now - self::unix( $this->since ) >= self::LONGEST ) {
			return null;
		}

		return new self( $this->since, gmdate( 'Y-m-d H:i:s', $now + self::wait( $this->tries + 1, $retry_after ) ), $this->reason, $this->source, $this->tries + 1 );
	}

	/**
	 * Seconds until the next try: 5, 15, 30 and 60 minutes, then an hour
	 * each time, or longer when the source asked for it (a day at most).
	 *
	 * @param int $tries       How many times in a row the run has paused, this time included.
	 * @param int $retry_after Seconds the source asked to wait, 0 when it named none.
	 * @return int
	 */
	public static function wait( int $tries, int $retry_after = 0 ): int {
		$minutes = self::WAITS[ max( 0, min( count( self::WAITS ) - 1, $tries - 1 ) ) ];

		return max( $minutes * MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, $retry_after ) );
	}

	/**
	 * Seconds until the next try, 0 once its time has come.
	 *
	 * @param int $now Unix time.
	 * @return int
	 */
	public function seconds_left( int $now ): int {
		return max( 0, self::unix( $this->next_try_at ) - $now );
	}

	/**
	 * Whether a request was sent as a try, after the run paused. The
	 * request that made the run pause was sent before.
	 *
	 * @param string $sent_at When it was sent (UTC, MySQL format).
	 * @return bool
	 */
	public function began_before( string $sent_at ): bool {
		return $sent_at > $this->since;
	}

	/**
	 * Whether a request is the try this pause waits for. A try that made
	 * the pause longer already was sent before its new time.
	 *
	 * @param string $sent_at When it was sent (UTC, MySQL format).
	 * @return bool
	 */
	public function waits_for( string $sent_at ): bool {
		return $sent_at >= $this->next_try_at;
	}

	/**
	 * The pause as the jobs table stores it.
	 *
	 * @return array{since:string,next_try_at:string,reason:string,source:string,tries:int}
	 */
	public function to_array(): array {
		return array(
			'since'       => $this->since,
			'next_try_at' => $this->next_try_at,
			'reason'      => $this->reason,
			'source'      => $this->source,
			'tries'       => $this->tries,
		);
	}

	/**
	 * A stored pause, null when the run is not paused.
	 *
	 * @param mixed $stored The decoded column.
	 * @return self|null
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || ! is_string( $stored['since'] ?? null ) || ! is_string( $stored['next_try_at'] ?? null ) ) {
			return null;
		}

		return new self(
			$stored['since'],
			$stored['next_try_at'],
			is_string( $stored['reason'] ?? null ) ? $stored['reason'] : self::REASON_SOURCE_UNAVAILABLE,
			is_string( $stored['source'] ?? null ) ? $stored['source'] : '',
			max( 1, (int) ( $stored['tries'] ?? 1 ) )
		);
	}

	/**
	 * A stored time as a Unix time.
	 *
	 * @param string $time Time (UTC, MySQL format).
	 * @return int
	 */
	private static function unix( string $time ): int {
		return (int) strtotime( $time . ' UTC' );
	}
}
