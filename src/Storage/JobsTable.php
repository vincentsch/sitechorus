<?php
/**
 * The jobs table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\RunPause;
use wpdb;

/**
 * `sitechorus_jobs`: one row per translation run or stored estimate, with
 * who started it, what it translates, the money it reserved and spent, and
 * its pause while its source is down (`paused`, `Jobs\RunPause` as JSON).
 * What a run spent is never added to: it is derived from its items and
 * requests (`recount_spent()`).
 */
final class JobsTable {

	public const SUFFIX = 'jobs';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
job_id varchar(26) NOT NULL,
kind varchar(20) NOT NULL DEFAULT 'translate',
operation varchar(10) NOT NULL DEFAULT 'run',
part_key varchar(191) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT '',
source varchar(64) NOT NULL DEFAULT '',
editions text NOT NULL,
selection longtext NOT NULL,
creation_status varchar(10) NOT NULL DEFAULT 'publish',
binding varchar(64) NOT NULL DEFAULT '',
estimate longtext NULL,
unit varchar(20) NOT NULL DEFAULT '',
paid tinyint(1) unsigned NOT NULL DEFAULT 0,
reserved bigint(20) unsigned NOT NULL DEFAULT 0,
spent bigint(20) unsigned NOT NULL DEFAULT 0,
cost double NULL,
external_ref varchar(191) NOT NULL DEFAULT '',
attempts int(10) unsigned NOT NULL DEFAULT 0,
error_code varchar(80) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
channel varchar(20) NOT NULL DEFAULT '',
client varchar(100) NOT NULL DEFAULT '',
connection varchar(26) NOT NULL DEFAULT '',
cancel_requested tinyint(1) unsigned NOT NULL DEFAULT 0,
paused longtext NULL,
created_at datetime NOT NULL,
expires_at datetime NULL,
started_at datetime NULL,
finished_at datetime NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY job_id (job_id),
KEY status_source (status, source),
KEY created_at (created_at)";

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the table access.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::SUFFIX;
	}

	/**
	 * Store a new job.
	 *
	 * @param Job $job Job.
	 */
	public function insert( Job $job ): void {
		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own jobs table.
		$this->db->insert(
			$this->name(),
			array(
				'job_id'           => $job->id,
				'kind'             => $job->kind,
				'operation'        => $job->operation,
				'part_key'         => $job->part_key,
				'status'           => $job->status,
				'source'           => $job->source,
				'editions'         => (string) wp_json_encode( $job->editions ),
				'selection'        => (string) wp_json_encode( (object) $job->selection ),
				'creation_status'  => $job->creation_status,
				'binding'          => $job->binding,
				'estimate'         => (string) wp_json_encode( (object) $job->estimate ),
				'unit'             => $job->unit,
				'paid'             => $job->paid ? 1 : 0,
				'reserved'         => $job->reserved,
				'spent'            => $job->spent,
				'cost'             => $job->cost,
				'external_ref'     => $job->external_ref,
				'attempts'         => $job->attempts,
				'error_code'       => $job->error_code,
				'user_id'          => $job->user_id,
				'channel'          => $job->channel,
				'client'           => $job->client,
				'connection'       => $job->connection,
				'cancel_requested' => $job->cancel_requested ? 1 : 0,
				'created_at'       => '' === $job->created_at ? $now : $job->created_at,
				'expires_at'       => $job->expires_at,
				'started_at'       => $job->started_at,
				'finished_at'      => $job->finished_at,
				'updated_at'       => $now,
			)
		);
	}

	/**
	 * A job by its ID.
	 *
	 * @param string $job_id Job ULID.
	 * @return Job|null
	 */
	public function find( string $job_id ): ?Job {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table; a run changes it constantly.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE job_id = %s', $this->name(), $job_id ), ARRAY_A ) );

		return is_array( $row ) ? self::job( $row ) : null;
	}

	/**
	 * Turn a stored estimate into the queued run, atomically: only one of two
	 * concurrent starts with the same estimate succeeds.
	 *
	 * @param string              $job_id  Estimate ID.
	 * @param array<string,mixed> $columns Columns to set once it is consumed.
	 * @return bool Whether this call consumed the estimate.
	 */
	public function consume_estimate( string $job_id, array $columns ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional statement, so a second start finds the estimate used.
		$changed = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE job_id = %s AND status = %s', $this->name(), Job::QUEUED, gmdate( 'Y-m-d H:i:s' ), $job_id, Job::ESTIMATED ) );

		if ( 1 !== $changed ) {
			return false;
		}

		$this->update( $job_id, $columns );

		return true;
	}

	/**
	 * Whether runs can pause on this site: the table has `paused`. The
	 * column is missing until the migration that adds it has run (for
	 * example while an upgrade that failed waits to be tried again); a
	 * source that is down then fails the items after the usual retries, as
	 * before runs could pause.
	 *
	 * @return bool
	 */
	public function can_pause(): bool {
		return ( new SchemaManager( null, null, $this->db ) )->has_column( self::SUFFIX, 'paused' );
	}

	/**
	 * Change columns of a job. `paused` is left out where the table does
	 * not have it yet, so the other columns are still written.
	 *
	 * @param string              $job_id  Job ULID.
	 * @param array<string,mixed> $columns Columns.
	 */
	public function update( string $job_id, array $columns ): void {
		if ( array_key_exists( 'paused', $columns ) && ! $this->can_pause() ) {
			unset( $columns['paused'] );
		}

		foreach ( array( 'editions', 'selection', 'estimate' ) as $json ) {
			if ( isset( $columns[ $json ] ) && is_array( $columns[ $json ] ) ) {
				$columns[ $json ] = (string) wp_json_encode( 'editions' === $json ? $columns[ $json ] : (object) $columns[ $json ] );
			}
		}

		if ( ( $columns['paused'] ?? null ) instanceof RunPause ) {
			$columns['paused'] = (string) wp_json_encode( $columns['paused']->to_array() );
		}

		$columns['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own jobs table.
		$this->db->update( $this->name(), $columns, array( 'job_id' => $job_id ) );
	}

	/**
	 * Change a job's status only while it is queued or running, atomically,
	 * so a run ends once.
	 *
	 * @param string              $job_id  Job ULID.
	 * @param bool                $queued_only Whether it must still be queued (the runner starting it).
	 * @param string              $to      New status.
	 * @param array<string,mixed> $columns More columns, set once the status changed.
	 * @return bool Whether it changed.
	 */
	public function transition( string $job_id, bool $queued_only, string $to, array $columns = array() ): bool {
		$now = gmdate( 'Y-m-d H:i:s' );

		if ( $queued_only ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional statement.
			$changed = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE job_id = %s AND status = %s', $this->name(), $to, $now, $job_id, Job::QUEUED ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional statement.
			$changed = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE job_id = %s AND status IN (%s, %s)', $this->name(), $to, $now, $job_id, Job::QUEUED, Job::RUNNING ) );
		}

		if ( ! is_int( $changed ) || $changed < 1 ) {
			return false;
		}

		if ( array() !== $columns ) {
			$this->update( $job_id, $columns );
		}

		return true;
	}

	/**
	 * Set what a run spent from what is stored about it, in one statement:
	 * its items' `spent` (the amounts of their chunks, which the runner
	 * stores with the chunks; chunks of remote requests carry 0), plus each
	 * of its remote requests' `charged` once it is set and its `reserved`
	 * until then (a request in flight, or one whose outcome is unclear,
	 * counts with its reservation). Nothing is added to the column, so an
	 * action that stopped between two writes leaves no change counted twice
	 * or never: the next recount makes it right.
	 *
	 * @param string $job_id Job ULID.
	 */
	public function recount_spent( string $job_id ): void {
		$items    = $this->db->prefix . SchemaManager::TABLE_PREFIX . JobItemsTable::SUFFIX;
		$requests = $this->db->prefix . SchemaManager::TABLE_PREFIX . JobRequestsTable::SUFFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own jobs table in one statement from its items and requests.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET spent = (SELECT COALESCE(SUM(i.spent), 0) FROM %i AS i WHERE i.job_id = %s) + (SELECT COALESCE(SUM(COALESCE(r.charged, r.reserved)), 0) FROM %i AS r WHERE r.job_id = %s), updated_at = %s WHERE job_id = %s', $this->name(), $items, $job_id, $requests, $job_id, gmdate( 'Y-m-d H:i:s' ), $job_id ) );
	}

	/**
	 * This month's use of a source's cap: everything spent by runs created
	 * since the start of the month, plus what queued and running runs still
	 * reserve.
	 *
	 * @param string $source      Source ID.
	 * @param string $month_start Start of the month (UTC, MySQL format).
	 * @return array{spent:int,reserved:int}
	 */
	public function usage( string $source, string $month_start ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table under the cap lock; must be current.
		$row = $this->quietly(
			fn () => $this->db->get_row(
				$this->db->prepare(
					'SELECT COALESCE(SUM(CASE WHEN created_at >= %s THEN spent ELSE 0 END), 0) AS spent, COALESCE(SUM(CASE WHEN status IN (%s, %s) AND reserved > spent THEN reserved - spent ELSE 0 END), 0) AS reserved FROM %i WHERE source = %s AND status IN (%s, %s, %s, %s, %s)',
					$month_start,
					Job::QUEUED,
					Job::RUNNING,
					$this->name(),
					$source,
					Job::QUEUED,
					Job::RUNNING,
					Job::DONE,
					Job::CANCELLED,
					Job::FAILED
				),
				ARRAY_A
			)
		);

		return array(
			'spent'    => is_array( $row ) ? (int) $row['spent'] : 0,
			'reserved' => is_array( $row ) ? (int) $row['reserved'] : 0,
		);
	}

	/**
	 * Runs, newest first.
	 *
	 * @param string|list<string>|null $status Only runs with this status, or one of these.
	 * @param int                      $limit  Most rows.
	 * @param string|null              $before Only runs older than this job ID.
	 * @return list<Job>
	 */
	public function page( string|array|null $status, int $limit, ?string $before = null ): array {
		$statuses = null === $status ? array() : (array) $status;
		$matches  = array() === $statuses ? '' : 'status IN (' . implode( ', ', array_map( fn ( string $value ): string => (string) $this->db->prepare( '%s', $value ), $statuses ) ) . ')';

		if ( in_array( Job::FAILED, $statuses, true ) && ! in_array( Job::DONE, $statuses, true ) ) {
			// A run that finished with failed items is found among the failed runs too.
			$matches = '(' . $matches . ' OR ' . $this->done_with_failures() . ')';
		}

		$sql = $this->db->prepare( 'SELECT * FROM %i WHERE status <> %s', $this->name(), Job::ESTIMATED )
			. ( '' === $matches ? '' : ' AND ' . $matches )
			. ( null === $before ? '' : $this->db->prepare( ' AND job_id < %s', $before ) )
			. $this->db->prepare( ' ORDER BY job_id DESC LIMIT %d', $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table.
		$rows = $this->quietly( fn () => $this->db->get_results( $sql, ARRAY_A ) );

		return array_map( array( self::class, 'job' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Number of runs per status, estimates left out.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own jobs table for the Jobs screen's filters.
		$rows   = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE status <> %s GROUP BY status', $this->name(), Job::ESTIMATED ), ARRAY_A ) );
		$counts = array_fill_keys( array_diff( Job::STATUSES, array( Job::ESTIMATED ) ), 0 );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Number of runs that finished as done with at least one failed item,
	 * which the Jobs screen's Failed filter lists beside the failed runs.
	 *
	 * @return int
	 */
	public function done_with_failed_items(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own jobs tables.
		$count = $this->quietly( fn () => $this->db->get_var( 'SELECT COUNT(*) FROM ' . $this->db->prepare( '%i', $this->name() ) . ' WHERE ' . $this->done_with_failures() ) );

		return (int) $count;
	}

	/**
	 * The condition of a run that is done with at least one failed item.
	 *
	 * @return string
	 */
	private function done_with_failures(): string {
		$items = $this->db->prefix . SchemaManager::TABLE_PREFIX . JobItemsTable::SUFFIX;

		return (string) $this->db->prepare( '(status = %s AND EXISTS (SELECT 1 FROM %i AS failed_items WHERE failed_items.job_id = %i.job_id AND failed_items.status = %s))', Job::DONE, $items, $this->name(), JobItem::FAILED );
	}

	/**
	 * Number of runs started since a time.
	 *
	 * @param string $since Time (UTC, MySQL format).
	 * @return int
	 */
	public function started_since( string $since ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own jobs table for the Overview.
		$count = $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s AND started_at >= %s', $this->name(), Job::ESTIMATED, $since ) ) );

		return (int) $count;
	}

	/**
	 * Runs that finished since a time, newest first.
	 *
	 * @param string $since Time (UTC, MySQL format).
	 * @param int    $limit Most rows.
	 * @return list<Job>
	 */
	public function finished_since( string $since, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table for the Overview.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE status IN (%s, %s, %s) AND finished_at >= %s ORDER BY job_id DESC LIMIT %d', $this->name(), Job::DONE, Job::CANCELLED, Job::FAILED, $since, $limit ), ARRAY_A ) );

		return array_map( array( self::class, 'job' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Runs that finished since a time and stopped, or that have failed
	 * items, newest first: the runs Needs attention may have a row for.
	 *
	 * @param string $since Time (UTC, MySQL format).
	 * @return list<Job>
	 */
	public function with_problems_since( string $since ): array {
		$items = ( new JobItemsTable( $this->db ) )->name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs tables for Needs attention.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT j.* FROM %i AS j WHERE j.status IN (%s, %s, %s) AND j.finished_at >= %s AND (j.status = %s OR EXISTS (SELECT 1 FROM %i AS i WHERE i.job_id = j.job_id AND i.status = %s)) ORDER BY j.job_id DESC', $this->name(), Job::DONE, Job::CANCELLED, Job::FAILED, $since, Job::FAILED, $items, JobItem::FAILED ), ARRAY_A ) );

		return array_map( array( self::class, 'job' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Running runs that are paused because their source is down, by
	 * source, the source with the newest paused run first; runs someone
	 * stopped are left out. Each source has its newest paused run, how
	 * many runs are paused, and the language they all go into, null when
	 * they go into several.
	 *
	 * @return list<array{source:string,runs:int,edition:string|null,newest:Job}>
	 */
	public function paused_by_source(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table for Needs attention.
		$rows    = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT source, COUNT(*) AS runs, MIN(editions) AS lowest, MAX(editions) AS highest, MAX(job_id) AS newest FROM %i WHERE status = %s AND paused IS NOT NULL AND cancel_requested = 0 GROUP BY source ORDER BY newest DESC', $this->name(), Job::RUNNING ), ARRAY_A ) );
		$by_runs = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$newest = $this->find( (string) $row['newest'] );

			if ( null === $newest ) {
				continue;
			}

			// The same languages in every run: the lowest and highest stored lists are one.
			$editions  = $row['lowest'] === $row['highest'] ? json_decode( (string) $row['lowest'], true ) : null;
			$by_runs[] = array(
				'source'  => (string) $row['source'],
				'runs'    => (int) $row['runs'],
				'edition' => is_array( $editions ) && 1 === count( $editions ) && is_string( $editions[0] ?? null ) ? $editions[0] : null,
				'newest'  => $newest,
			);
		}

		return $by_runs;
	}

	/**
	 * IDs of runs that are queued or running.
	 *
	 * @return list<string>
	 */
	public function active_ids(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hourly upkeep of SiteChorus's own jobs table.
		$ids = $this->quietly( fn () => $this->db->get_col( $this->db->prepare( 'SELECT job_id FROM %i WHERE status IN (%s, %s) ORDER BY job_id', $this->name(), Job::QUEUED, Job::RUNNING ) ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * IDs of estimates that expired before a time.
	 *
	 * @param string $before Time (UTC, MySQL format).
	 * @return list<string>
	 */
	public function expired_estimates( string $before ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hourly upkeep of SiteChorus's own jobs table.
		$ids = $this->quietly( fn () => $this->db->get_col( $this->db->prepare( 'SELECT job_id FROM %i WHERE status = %s AND expires_at < %s LIMIT 500', $this->name(), Job::ESTIMATED, $before ) ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Runs one person started or that ran for them, estimates left out,
	 * oldest first: for the export of their personal data.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most runs.
	 * @param int $offset  Runs of the person to skip.
	 * @return list<Job>
	 */
	public function for_user( int $user_id, int $limit, int $offset = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE user_id = %d AND status <> %s ORDER BY id ASC LIMIT %d OFFSET %d', $this->name(), $user_id, Job::ESTIMATED, $limit, $offset ), ARRAY_A ) );

		return array_map( array( self::class, 'job' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Number of runs one person started or that ran for them, estimates
	 * left out.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function count_for_user( int $user_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table.
		return (int) $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND status <> %s', $this->name(), $user_id, Job::ESTIMATED ) ) );
	}

	/**
	 * IDs of one person's runs with one of these statuses, oldest first.
	 *
	 * @param int      $user_id  User ID.
	 * @param string[] $statuses Statuses.
	 * @phpstan-param list<string> $statuses
	 * @param int      $limit    Most IDs; 0 for all.
	 * @return list<string>
	 */
	public function ids_for_user( int $user_id, array $statuses, int $limit = 0 ): array {
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT job_id FROM %i WHERE user_id = %d AND status IN ($placeholders) ORDER BY id", array_merge( array( $this->name(), $user_id ), $statuses ) );
		$sql         .= $limit > 0 ? $this->db->prepare( ' LIMIT %d', $limit ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own jobs table.
		$ids = $this->quietly( fn () => $this->db->get_col( (string) $sql ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Remove one person from some of their runs: no user, tool or
	 * connection is left, the channel stays. Runs that no longer name the
	 * person are left as they are.
	 *
	 * @param int      $user_id User ID.
	 * @param string[] $job_ids Run IDs.
	 * @phpstan-param list<string> $job_ids
	 * @return int Runs changed.
	 */
	public function forget_user( int $user_id, array $job_ids ): int {
		if ( array() === $job_ids ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare( "UPDATE %i SET user_id = 0, client = '', connection = '' WHERE user_id = %d AND job_id IN ($placeholders)", array_merge( array( $this->name(), $user_id ), $job_ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own jobs table.
		$changed = $this->db->query( (string) $sql );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Remove a job.
	 *
	 * @param string $job_id Job ULID.
	 */
	public function delete( string $job_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own jobs table.
		$this->db->delete( $this->name(), array( 'job_id' => $job_id ), array( '%s' ) );
	}

	/**
	 * Run a query without printing a database error into a page, for example
	 * while the table is missing because an upgrade has not run yet.
	 *
	 * @template T
	 * @param callable():T $query Query.
	 * @return T
	 */
	private function quietly( callable $query ): mixed {
		$suppressed = $this->db->suppress_errors( true );

		try {
			return $query();
		} finally {
			$this->db->suppress_errors( $suppressed );
		}
	}

	/**
	 * A job from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Job
	 */
	private static function job( array $row ): Job {
		$editions  = json_decode( (string) $row['editions'], true );
		$selection = json_decode( (string) $row['selection'], true );
		$estimate  = json_decode( (string) ( $row['estimate'] ?? '' ), true );

		return new Job(
			(string) $row['job_id'],
			(string) $row['kind'],
			(string) $row['operation'],
			(string) $row['part_key'],
			(string) $row['status'],
			(string) $row['source'],
			is_array( $editions ) ? array_values( array_map( 'strval', $editions ) ) : array(),
			is_array( $selection ) ? $selection : array(),
			(string) $row['creation_status'],
			(string) $row['binding'],
			is_array( $estimate ) ? $estimate : array(),
			(string) $row['unit'],
			(bool) (int) $row['paid'],
			(int) $row['reserved'],
			(int) $row['spent'],
			null === $row['cost'] ? null : (float) $row['cost'],
			(string) $row['external_ref'],
			(int) $row['attempts'],
			(string) $row['error_code'],
			(int) $row['user_id'],
			(string) $row['channel'],
			(string) $row['client'],
			(string) $row['connection'],
			(bool) (int) $row['cancel_requested'],
			(string) $row['created_at'],
			null === $row['expires_at'] ? null : (string) $row['expires_at'],
			null === $row['started_at'] ? null : (string) $row['started_at'],
			null === $row['finished_at'] ? null : (string) $row['finished_at'],
			// Absent until the upgrade that adds the column has run.
			RunPause::from_stored( json_decode( (string) ( $row['paused'] ?? '' ), true ) )
		);
	}
}
