<?php
/**
 * The idempotency key table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use wpdb;

/**
 * `sitechorus_idempotency`: one row per idempotency key and caller. A row is
 * `running` from the moment a request claims the key until its response is
 * stored, then `done`. Keys are stored as a hash of the caller and the key.
 */
final class IdempotencyTable {

	public const SUFFIX = 'idempotency';

	public const STATE_RUNNING = 'running';
	public const STATE_DONE    = 'done';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
key_hash char(64) NOT NULL,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
connection_id varchar(26) NOT NULL DEFAULT '',
method varchar(10) NOT NULL DEFAULT '',
route varchar(255) NOT NULL DEFAULT '',
fingerprint char(64) NOT NULL DEFAULT '',
state varchar(10) NOT NULL DEFAULT '',
status_code smallint(5) unsigned NOT NULL DEFAULT 0,
response longtext NULL,
created_at datetime NOT NULL,
completed_at datetime NULL,
PRIMARY KEY  (id),
UNIQUE KEY key_hash (key_hash),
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
	 * Claim a key atomically. An expired record, or a claim abandoned by a
	 * request that never finished, is removed first.
	 *
	 * @param string $key_hash     Hash of the caller and the key.
	 * @param int    $user_id      User ID.
	 * @param string $connection   Connection ID, empty for WordPress logins.
	 * @param string $method       HTTP method.
	 * @param string $route        Route with its URL parameters.
	 * @param string $fingerprint  Hash of the effective request parameters.
	 * @param int    $retention    Seconds a record is kept.
	 * @param int    $abandon_after Seconds after which a running claim counts as abandoned.
	 * @return array{method:string,route:string,fingerprint:string,state:string,status_code:int,response:?string,created_at:string}|null Null when this request claimed the key, else the existing record.
	 */
	public function claim( string $key_hash, int $user_id, string $connection, string $method, string $route, string $fingerprint, int $retention, int $abandon_after ): ?array {
		$now = time();

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table.
			$this->db->query(
				(string) $this->db->prepare(
					'DELETE FROM %i WHERE key_hash = %s AND (created_at < %s OR (state = %s AND created_at < %s))',
					$this->name(),
					$key_hash,
					gmdate( 'Y-m-d H:i:s', $now - $retention ),
					self::STATE_RUNNING,
					gmdate( 'Y-m-d H:i:s', $now - $abandon_after )
				)
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table; the unique key makes the claim atomic.
			$claimed = $this->db->query(
				(string) $this->db->prepare(
					'INSERT IGNORE INTO %i (key_hash, user_id, connection_id, method, route, fingerprint, state, created_at) VALUES (%s, %d, %s, %s, %s, %s, %s, %s)',
					$this->name(),
					$key_hash,
					$user_id,
					$connection,
					$method,
					$route,
					$fingerprint,
					self::STATE_RUNNING,
					gmdate( 'Y-m-d H:i:s', $now )
				)
			);

			if ( 1 === $claimed ) {
				return null;
			}

			$existing = $this->find( $key_hash );

			if ( null !== $existing ) {
				return $existing;
			}
		}//end for

		// The record kept disappearing (pruned between the statements); go ahead without one.
		return null;
	}

	/**
	 * Store the response of a claimed key.
	 *
	 * @param string $key_hash    Hash of the caller and the key.
	 * @param int    $status_code HTTP status.
	 * @param string $response    Response body as JSON.
	 */
	public function complete( string $key_hash, int $status_code, string $response ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table.
		$this->db->update(
			$this->name(),
			array(
				'state'        => self::STATE_DONE,
				'status_code'  => $status_code,
				'response'     => $response,
				'completed_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'key_hash' => $key_hash ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Give a claimed key back, after the request failed unexpectedly.
	 *
	 * @param string $key_hash Hash of the caller and the key.
	 */
	public function release( string $key_hash ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table.
		$this->db->delete(
			$this->name(),
			array(
				'key_hash' => $key_hash,
				'state'    => self::STATE_RUNNING,
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * A key's record.
	 *
	 * @param string $key_hash Hash of the caller and the key.
	 * @return array{method:string,route:string,fingerprint:string,state:string,status_code:int,response:?string,created_at:string}|null
	 */
	public function find( string $key_hash ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own idempotency table; the value changes between requests.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT method, route, fingerprint, state, status_code, response, created_at FROM %i WHERE key_hash = %s', $this->name(), $key_hash ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'method'      => (string) $row['method'],
			'route'       => (string) $row['route'],
			'fingerprint' => (string) $row['fingerprint'],
			'state'       => (string) $row['state'],
			'status_code' => (int) $row['status_code'],
			'response'    => is_string( $row['response'] ) ? $row['response'] : null,
			'created_at'  => (string) $row['created_at'],
		);
	}

	/**
	 * Remove the stored answers of one person's requests.
	 *
	 * @param int $user_id User ID.
	 * @return int Records removed.
	 */
	public function delete_for_user( int $user_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table.
		$removed = $this->db->delete( $this->name(), array( 'user_id' => $user_id ), array( '%d' ) );

		return is_int( $removed ) ? $removed : 0;
	}

	/**
	 * Remove records older than the retention.
	 *
	 * @param int $retention Seconds a record is kept.
	 * @return int Number of records removed.
	 */
	public function prune( int $retention ): int {
		$suppressed = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own idempotency table.
		$removed = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->name(), gmdate( 'Y-m-d H:i:s', time() - $retention ) ) );

		$this->db->suppress_errors( $suppressed );

		return is_int( $removed ) ? $removed : 0;
	}
}
