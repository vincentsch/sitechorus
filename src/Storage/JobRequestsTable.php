<?php
/**
 * The job requests table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Jobs\JobRequest;
use wpdb;

/**
 * `sitechorus_job_requests`: one row per request a run sends to a remote
 * job source (`Jobs\JobRequest`). The body is kept exactly as sent until
 * the request ends, so the one safe resend is byte-identical, and is then
 * deleted.
 */
final class JobRequestsTable {

	public const SUFFIX = 'job_requests';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
request_id varchar(26) NOT NULL,
job_id varchar(26) NOT NULL,
seq int(10) unsigned NOT NULL DEFAULT 0,
source varchar(64) NOT NULL DEFAULT '',
items longtext NOT NULL,
idempotency_key varchar(64) NOT NULL DEFAULT '',
body longtext NULL,
estimate_id varchar(191) NOT NULL DEFAULT '',
reference varchar(191) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT '',
reserved bigint(20) unsigned NOT NULL DEFAULT 0,
charged bigint(20) unsigned NULL,
sends int(10) unsigned NOT NULL DEFAULT 0,
next_poll_at datetime NULL,
polls int(10) unsigned NOT NULL DEFAULT 0,
last_progress_at datetime NULL,
submitted_at datetime NULL,
stop varchar(20) NOT NULL DEFAULT '',
stop_sent tinyint(1) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY request_id (request_id),
KEY job_status (job_id, status)";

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
	 * Store a new request.
	 *
	 * @param JobRequest $request Request.
	 */
	public function insert( JobRequest $request ): void {
		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own job requests table.
		$this->db->insert(
			$this->name(),
			array(
				'request_id'       => $request->id,
				'job_id'           => $request->job_id,
				'seq'              => $request->seq,
				'source'           => $request->source,
				'items'            => (string) wp_json_encode( (object) $request->items ),
				'idempotency_key'  => $request->idempotency_key,
				'body'             => '' === $request->body ? null : $request->body,
				'estimate_id'      => $request->estimate_id,
				'reference'        => $request->reference,
				'status'           => $request->status,
				'reserved'         => $request->reserved,
				'charged'          => $request->charged,
				'sends'            => $request->sends,
				'next_poll_at'     => $request->next_poll_at,
				'polls'            => $request->polls,
				'last_progress_at' => $request->last_progress_at,
				'submitted_at'     => $request->submitted_at,
				'stop'             => $request->stop,
				'stop_sent'        => $request->stop_sent ? 1 : 0,
				'created_at'       => '' === $request->created_at ? $now : $request->created_at,
				'updated_at'       => $now,
			)
		);
	}

	/**
	 * A request by its ID.
	 *
	 * @param string $request_id Request ULID.
	 * @return JobRequest|null
	 */
	public function find( string $request_id ): ?JobRequest {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job requests table; a run changes it constantly.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE request_id = %s', $this->name(), $request_id ), ARRAY_A ) );

		return is_array( $row ) ? self::request( $row ) : null;
	}

	/**
	 * Every request of a run, in order.
	 *
	 * @param string $job_id Run ULID.
	 * @return list<JobRequest>
	 */
	public function for_job( string $job_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job requests table.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE job_id = %s ORDER BY seq ASC, id ASC', $this->name(), $job_id ), ARRAY_A ) );

		return array_values( array_map( array( self::class, 'request' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * The run's request in flight (dispatching or submitted), the earliest
	 * first; null when none is.
	 *
	 * @param string $job_id Run ULID.
	 * @return JobRequest|null
	 */
	public function in_flight( string $job_id ): ?JobRequest {
		foreach ( $this->for_job( $job_id ) as $request ) {
			if ( $request->in_flight() ) {
				return $request;
			}
		}

		return null;
	}

	/**
	 * Change columns of a request.
	 *
	 * @param string              $request_id Request ULID.
	 * @param array<string,mixed> $columns    Columns; `items` as an array.
	 */
	public function update( string $request_id, array $columns ): void {
		if ( array_key_exists( 'items', $columns ) && is_array( $columns['items'] ) ) {
			$columns['items'] = (string) wp_json_encode( (object) $columns['items'] );
		}

		if ( array_key_exists( 'body', $columns ) && '' === $columns['body'] ) {
			$columns['body'] = null;
		}

		if ( array_key_exists( 'stop_sent', $columns ) ) {
			$columns['stop_sent'] = $columns['stop_sent'] ? 1 : 0;
		}

		$columns['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job requests table.
		$this->db->update( $this->name(), $columns, array( 'request_id' => $request_id ) );
	}

	/**
	 * Remove every request of a run.
	 *
	 * @param string $job_id Run ULID.
	 */
	public function delete_for_job( string $job_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job requests table.
		$this->db->delete( $this->name(), array( 'job_id' => $job_id ), array( '%s' ) );
	}

	/**
	 * Run a query without printing a database error into a page.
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
	 * A request from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return JobRequest
	 */
	private static function request( array $row ): JobRequest {
		$stored = json_decode( (string) ( $row['items'] ?? '' ), true );
		$items  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $item_id => $keys ) {
			$items[ (string) $item_id ] = is_array( $keys ) ? array_values( array_map( 'strval', $keys ) ) : array();
		}

		return new JobRequest(
			(string) $row['request_id'],
			(string) $row['job_id'],
			(int) $row['seq'],
			(string) $row['source'],
			$items,
			(string) $row['idempotency_key'],
			(string) ( $row['body'] ?? '' ),
			(string) $row['estimate_id'],
			(string) $row['reference'],
			(string) $row['status'],
			(int) $row['reserved'],
			null === $row['charged'] ? null : (int) $row['charged'],
			(int) $row['sends'],
			null === $row['next_poll_at'] ? null : (string) $row['next_poll_at'],
			(int) $row['polls'],
			null === $row['last_progress_at'] ? null : (string) $row['last_progress_at'],
			null === $row['submitted_at'] ? null : (string) $row['submitted_at'],
			(string) $row['stop'],
			1 === (int) $row['stop_sent'],
			(string) $row['created_at'],
			(string) $row['updated_at']
		);
	}
}
