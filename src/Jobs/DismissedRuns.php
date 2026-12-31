<?php
/**
 * Runs whose Needs attention row someone dismissed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

/**
 * The runs whose row in Needs attention someone dismissed, for everyone,
 * with the time: the option `sitechorus_dismissed_runs` (not autoloaded),
 * `{ "<run ID>": <Unix time> }`. A run's row lasts seven days after it
 * finished, so a dismissal is kept for seven days and then pruned. The run,
 * its items and Retry stay as they are.
 */
final class DismissedRuns {

	/**
	 * The option.
	 */
	public const OPTION = 'sitechorus_dismissed_runs';

	/**
	 * How long a dismissal is kept, in seconds: the lifetime of the row.
	 */
	public const LIFETIME = 7 * DAY_IN_SECONDS;

	/**
	 * The runs dismissed within the last seven days.
	 *
	 * @return array<string,int> Time of the dismissal by run ID.
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$after  = time() - self::LIFETIME;
		$runs   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $job_id => $time ) {
			if ( is_string( $job_id ) && is_numeric( $time ) && (int) $time > $after ) {
				$runs[ $job_id ] = (int) $time;
			}
		}

		return $runs;
	}

	/**
	 * Whether a run's row was dismissed.
	 *
	 * @param string $job_id Run ID.
	 * @return bool
	 */
	public static function has( string $job_id ): bool {
		return isset( self::all()[ $job_id ] );
	}

	/**
	 * Dismiss a run's row, pruning dismissals older than seven days.
	 *
	 * @param string $job_id Run ID.
	 */
	public static function add( string $job_id ): void {
		$runs            = self::all();
		$runs[ $job_id ] = time();

		update_option( self::OPTION, $runs, false );
	}
}
