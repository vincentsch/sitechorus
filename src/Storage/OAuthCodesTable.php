<?php
/**
 * The OAuth codes table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Auth\PendingCode;
use wpdb;

/**
 * `sitechorus_oauth_codes`: authorization codes and device codes, stored as
 * SHA-256 hashes. Device codes also keep the hash of their user code.
 */
final class OAuthCodesTable {

	public const SUFFIX = 'oauth_codes';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
code_hash char(64) NOT NULL,
kind varchar(20) NOT NULL DEFAULT '',
user_code_hash char(64) NOT NULL DEFAULT '',
client_id varchar(64) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
scopes varchar(100) NOT NULL DEFAULT '',
granted_scopes varchar(100) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT '',
redirect_uri text NULL,
code_challenge varchar(128) NOT NULL DEFAULT '',
device_name varchar(200) NOT NULL DEFAULT '',
client_version varchar(50) NOT NULL DEFAULT '',
request_ip varchar(45) NOT NULL DEFAULT '',
request_user_agent varchar(255) NOT NULL DEFAULT '',
connection_id varchar(26) NOT NULL DEFAULT '',
poll_interval smallint(5) unsigned NOT NULL DEFAULT 0,
last_polled_at datetime NULL,
created_at datetime NOT NULL,
expires_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY code_hash (code_hash),
KEY user_code_hash (user_code_hash),
KEY client_id (client_id),
KEY expires_at (expires_at)";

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
	 * Store a new code.
	 *
	 * @param string              $code_hash Hash of the code.
	 * @param array<string,mixed> $fields    Other columns.
	 * @return bool Whether the code was stored.
	 */
	public function insert( string $code_hash, array $fields ): bool {
		$fields = array( 'code_hash' => $code_hash ) + $fields;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own OAuth table.
		return 1 === $this->db->insert( $this->name(), $fields );
	}

	/**
	 * A code by its hash.
	 *
	 * @param string $code_hash Hash of the code.
	 * @param string $kind      `authorization` or `device`.
	 * @return PendingCode|null
	 */
	public function find( string $code_hash, string $kind ): ?PendingCode {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table; the value changes between requests.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE code_hash = %s AND kind = %s', $this->name(), $code_hash, $kind ), ARRAY_A );

		return is_array( $row ) ? self::code( $row ) : null;
	}

	/**
	 * The newest device code with a user code.
	 *
	 * @param string $user_code_hash Hash of the normalized user code.
	 * @return PendingCode|null
	 */
	public function find_by_user_code( string $user_code_hash ): ?PendingCode {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table; the value changes between requests.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE user_code_hash = %s AND kind = %s ORDER BY id DESC LIMIT 1', $this->name(), $user_code_hash, PendingCode::KIND_DEVICE ), ARRAY_A );

		return is_array( $row ) ? self::code( $row ) : null;
	}

	/**
	 * Whether an unexpired device code uses a user code.
	 *
	 * @param string $user_code_hash Hash of the normalized user code.
	 * @param int    $now            Current time.
	 * @return bool
	 */
	public function user_code_in_use( string $user_code_hash, int $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE user_code_hash = %s AND expires_at > %s LIMIT 1', $this->name(), $user_code_hash, OAuthTime::format( $now ) ) );
	}

	/**
	 * Change a code's status, only if it still has the expected one. The
	 * condition makes approval and exchange atomic: two requests never both
	 * succeed.
	 *
	 * @param int                 $row_id   Row ID.
	 * @param string              $expected Status the code must have.
	 * @param array<string,mixed> $fields   Columns to set, including `status`.
	 * @return bool Whether the code changed.
	 */
	public function transition( int $row_id, string $expected, array $fields ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		return 1 === $this->db->update(
			$this->name(),
			$fields,
			array(
				'id'     => $row_id,
				'status' => $expected,
			)
		);
	}

	/**
	 * Record a poll of a device code.
	 *
	 * @param int $row_id   Row ID.
	 * @param int $now      Current time.
	 * @param int $interval Seconds the tool must wait from now on.
	 */
	public function record_poll( int $row_id, int $now, int $interval ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->update(
			$this->name(),
			array(
				'last_polled_at' => OAuthTime::format( $now ),
				'poll_interval'  => $interval,
			),
			array( 'id' => $row_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Remove codes of a client.
	 *
	 * @param string $client_id Client ID.
	 */
	public function delete_for_client( string $client_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->delete( $this->name(), array( 'client_id' => $client_id ), array( '%s' ) );
	}

	/**
	 * The people who answered a login of a client that is still stored.
	 *
	 * @param string $client_id Client ID.
	 * @return list<int> User IDs.
	 */
	public function user_ids_for_client( string $client_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT user_id FROM %i WHERE client_id = %s AND user_id > 0', $this->name(), $client_id ) );

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Codes a user answered (approved, denied or used), oldest first: the
	 * logins they decided on that are still stored.
	 *
	 * @param int $user_id User ID.
	 * @return list<PendingCode>
	 */
	public function for_user( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', $this->name(), $user_id ), ARRAY_A );

		return array_values( array_map( array( self::class, 'code' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Remove codes a user approved.
	 *
	 * @param int $user_id User ID.
	 */
	public function delete_for_user( int $user_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->delete( $this->name(), array( 'user_id' => $user_id ), array( '%d' ) );
	}

	/**
	 * Remove codes that expired a while ago. Used codes are kept until then,
	 * so a second use of an authorization code is recognized.
	 *
	 * @param int $expired_before Codes that expired before this time are removed.
	 * @return int Number removed.
	 */
	public function prune( int $expired_before ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$removed = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE expires_at < %s', $this->name(), OAuthTime::format( $expired_before ) ) );

		return is_int( $removed ) ? $removed : 0;
	}

	/**
	 * A code from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return PendingCode
	 */
	private static function code( array $row ): PendingCode {
		return new PendingCode(
			row_id: (int) $row['id'],
			kind: (string) $row['kind'],
			client_id: (string) $row['client_id'],
			user_id: (int) $row['user_id'],
			scopes: self::scopes( (string) $row['scopes'] ),
			granted_scopes: self::scopes( (string) $row['granted_scopes'] ),
			status: (string) $row['status'],
			redirect_uri: (string) $row['redirect_uri'],
			code_challenge: (string) $row['code_challenge'],
			device_name: (string) $row['device_name'],
			client_version: (string) $row['client_version'],
			request_ip: (string) $row['request_ip'],
			request_user_agent: (string) $row['request_user_agent'],
			connection_id: (string) $row['connection_id'],
			poll_interval: (int) $row['poll_interval'],
			last_polled_at: OAuthTime::parse( is_string( $row['last_polled_at'] ) ? $row['last_polled_at'] : '' ),
			created_at: OAuthTime::parse( (string) $row['created_at'] ) ?? 0,
			expires_at: OAuthTime::parse( (string) $row['expires_at'] ) ?? 0
		);
	}

	/**
	 * Scopes from a column.
	 *
	 * @param string $value Space-separated scopes.
	 * @return list<string>
	 */
	private static function scopes( string $value ): array {
		return array_values( array_filter( explode( ' ', $value ) ) );
	}
}
