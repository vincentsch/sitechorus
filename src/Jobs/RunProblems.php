<?php
/**
 * The runs Needs attention has a row for.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;

/**
 * The runs that finished in the last seven days and stopped, or still have
 * failed items that are not settled (`FailedItems`), newest first, without
 * the ones someone dismissed (`DismissedRuns`). Every such run of the seven
 * days counts, not only the newest ones: automatic translation makes several
 * runs a day, which would push a real failure out of a short list.
 */
final class RunProblems {

	/**
	 * How many days a run's row lasts after the run finished.
	 */
	public const DAYS = 7;

	/**
	 * Most rows.
	 */
	public const MOST = 10;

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
	 * The settled rule.
	 *
	 * @var FailedItems
	 */
	private FailedItems $failed;

	/**
	 * Create the reader.
	 *
	 * @param JobsTable|null     $jobs   Jobs.
	 * @param JobItemsTable|null $items  Job items.
	 * @param FailedItems|null   $failed The settled rule.
	 */
	public function __construct( ?JobsTable $jobs = null, ?JobItemsTable $items = null, ?FailedItems $failed = null ) {
		$this->jobs   = $jobs ?? new JobsTable();
		$this->items  = $items ?? new JobItemsTable();
		$this->failed = $failed ?? new FailedItems( $this->items );
	}

	/**
	 * The runs with a row, newest first, with the number of their failed
	 * items that are not settled (0 for a run that stopped without one).
	 *
	 * @param int $most Most rows.
	 * @return list<array{job:Job,failed:int}>
	 */
	public function open( int $most = self::MOST ): array {
		$candidates = $this->jobs->with_problems_since( self::since() );

		if ( array() === $candidates ) {
			return array();
		}

		$dismissed  = DismissedRuns::all();
		$candidates = array_values( array_filter( $candidates, static fn ( Job $job ): bool => ! isset( $dismissed[ $job->id ] ) ) );
		$rows       = array();

		foreach ( $this->counted( $candidates ) as $row ) {
			$rows[] = $row;

			if ( count( $rows ) >= $most ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * The row of one run: the number of its failed items that are not
	 * settled, or null when it has no row (it finished more than seven days
	 * ago, its items are in order, or someone dismissed it).
	 *
	 * @param Job $job Run.
	 * @return int|null
	 */
	public function row_of( Job $job ): ?int {
		if ( ! in_array( $job->status, array( Job::DONE, Job::CANCELLED, Job::FAILED ), true ) || null === $job->finished_at || $job->finished_at < self::since() || DismissedRuns::has( $job->id ) ) {
			return null;
		}

		$row = $this->counted( array( $job ) );

		return array() === $row ? null : $row[0]['failed'];
	}

	/**
	 * The runs among some that keep a row, with their failed items that are
	 * not settled.
	 *
	 * @param Job[] $jobs Runs, newest first.
	 * @phpstan-param list<Job> $jobs
	 * @return list<array{job:Job,failed:int}>
	 */
	private function counted( array $jobs ): array {
		if ( array() === $jobs ) {
			return array();
		}

		$counts  = $this->items->count_with_status( array_map( static fn ( Job $job ): string => $job->id, $jobs ), JobItem::FAILED );
		$settled = $this->failed->settled_in( array_keys( array_filter( $counts ) ) );
		$rows    = array();

		foreach ( $jobs as $job ) {
			$count = $counts[ $job->id ] ?? 0;
			$open  = max( 0, $count - count( $settled[ $job->id ] ?? array() ) );

			// A run whose failed items are all in order needs nothing more, also one that stopped.
			if ( ( $count > 0 && $open < 1 ) || ( Job::FAILED !== $job->status && $open < 1 ) ) {
				continue;
			}

			$rows[] = array(
				'job'    => $job,
				'failed' => $open,
			);
		}

		return $rows;
	}

	/**
	 * The oldest finish time that still has a row (UTC, MySQL format).
	 *
	 * @return string
	 */
	private static function since(): string {
		return gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
	}
}
