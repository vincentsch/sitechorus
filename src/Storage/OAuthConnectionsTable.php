<?php
/**
 * The OAuth connections table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Auth\Connection;
use wpdb;

/**
 * `sitechorus_oauth_connections`: one row per login of a tool (a family of
 * rotating tokens) or per personal access token, with its public ULID.
 */
final class OAuthConnectionsTable {

	public const SUFFIX = 'oauth_connections';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
connection_id char(26) NOT NULL,
kind varchar(20) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
client_id varchar(64) NOT NULL DEFAULT '',
name varchar(200) NOT NULL DEFAULT '',
scopes varchar(100) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
expires_at datetime NULL,
last_used_at datetime NULL,
last_used_ip varchar(45) NOT NULL DEFAULT '',
last_used_user_agent varchar(255) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY connection_id (connection_id),
KEY user_id (user_id),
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
	 * Store a new connection.
	 *
	 * @param string   $connection_id ULID.
	 * @param string   $kind          `oauth` or `personal`.
	 * @param int      $user_id       User ID.
	 * @param string   $client_id     Client ID.
	 * @param string   $name          Device or token name.
	 * @param string[] $scopes        Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $created_at    Creation time.
	 * @param int      $expires_at    Time after which no token is valid.
	 */
	public function insert( string $connection_id, string $kind, int $user_id, string $client_id, string $name, array $scopes, int $created_at, int $expires_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own OAuth table.
		$this->db->insert(
			$this->name(),
			array(
				'connection_id' => $connection_id,
				'kind'          => $kind,
				'user_id'       => $user_id,
				'client_id'     => $client_id,
				'name'          => $name,
				'scopes'        => implode( ' ', $scopes ),
				'created_at'    => OAuthTime::format( $created_at ),
				'expires_at'    => OAuthTime::format( $expires_at ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * A connection by its ULID.
	 *
	 * @param string $connection_id ULID.
	 * @return Connection|null
	 */
	public function find( string $connection_id ): ?Connection {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table; the value changes between requests.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %s', $this->name(), $connection_id ), ARRAY_A );

		return is_array( $row ) ? self::connection( $row ) : null;
	}

	/**
	 * Connections, newest first.
	 *
	 * @param int|null $user_id Only this user's, null for everyone's.
	 * @param int      $limit   Maximum number.
	 * @param int      $before  Row ID of the last connection of the previous page, 0 for the first page.
	 * @return list<Connection>
	 */
	public function page( ?int $user_id, int $limit, int $before = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE (%d = 0 OR user_id = %d) AND (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d',
				$this->name(),
				null === $user_id ? 0 : 1,
				(int) $user_id,
				$before,
				$before,
				$limit
			),
			ARRAY_A
		);

		return array_values( array_map( array( self::class, 'connection' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * The people who have a connection with a client.
	 *
	 * @param string $client_id Client ID.
	 * @return list<int> User IDs.
	 */
	public function user_ids_for_client( string $client_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT user_id FROM %i WHERE client_id = %s', $this->name(), $client_id ) );

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * IDs of the connections of a client.
	 *
	 * @param string $client_id Client ID.
	 * @return list<string>
	 */
	public function ids_for_client( string $client_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT connection_id FROM %i WHERE client_id = %s', $this->name(), $client_id ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * IDs of the connections of a user.
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	public function ids_for_user( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT connection_id FROM %i WHERE user_id = %d', $this->name(), $user_id ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Number of connections per client.
	 *
	 * @return array<string,int>
	 */
	public function count_by_client(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$rows   = $this->db->get_results( $this->db->prepare( 'SELECT client_id, COUNT(*) AS connections FROM %i GROUP BY client_id', $this->name() ), ARRAY_A );
		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['client_id'] ] = (int) $row['connections'];
		}

		return $counts;
	}

	/**
	 * Move the end of a connection later, when a new refresh token is issued.
	 *
	 * @param string $connection_id ULID.
	 * @param int    $expires_at    New end.
	 */
	public function extend( string $connection_id, int $expires_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET expires_at = %s WHERE connection_id = %s AND (expires_at IS NULL OR expires_at < %s)', $this->name(), OAuthTime::format( $expires_at ), $connection_id, OAuthTime::format( $expires_at ) ) );
	}

	/**
	 * Record a use.
	 *
	 * @param string $connection_id ULID.
	 * @param int    $now           Current time.
	 * @param string $ip            Address.
	 * @param string $user_agent    User agent.
	 */
	public function touch( string $connection_id, int $now, string $ip, string $user_agent ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->update(
			$this->name(),
			array(
				'last_used_at'         => OAuthTime::format( $now ),
				'last_used_ip'         => $ip,
				'last_used_user_agent' => $user_agent,
			),
			array( 'connection_id' => $connection_id ),
			array( '%s', '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Remove a connection.
	 *
	 * @param string $connection_id ULID.
	 * @return bool Whether it existed.
	 */
	public function delete( string $connection_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		return 1 === $this->db->delete( $this->name(), array( 'connection_id' => $connection_id ), array( '%s' ) );
	}

	/**
	 * Whether a connection still has a token that works: one without an end,
	 * or one that ends after `$now`. One query, however many connections
	 * there are.
	 *
	 * @param int $now Current time.
	 * @return bool
	 */
	public function has_live( int $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE expires_at IS NULL OR expires_at > %s LIMIT 1', $this->name(), OAuthTime::format( $now ) ) );
	}

	/**
	 * IDs of connections whose tokens have all expired.
	 *
	 * @param int $now Current time.
	 * @return list<string>
	 */
	public function expired_ids( int $now ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT connection_id FROM %i WHERE expires_at < %s', $this->name(), OAuthTime::format( $now ) ) );

		return array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * A connection from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Connection
	 */
	private static function connection( array $row ): Connection {
		return new Connection(
			row_id: (int) $row['id'],
			id: (string) $row['connection_id'],
			kind: (string) $row['kind'],
			user_id: (int) $row['user_id'],
			client_id: (string) $row['client_id'],
			name: (string) $row['name'],
			scopes: array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) ),
			created_at: OAuthTime::parse( (string) $row['created_at'] ) ?? 0,
			expires_at: OAuthTime::parse( is_string( $row['expires_at'] ) ? $row['expires_at'] : '' ),
			last_used_at: OAuthTime::parse( is_string( $row['last_used_at'] ) ? $row['last_used_at'] : '' ),
			last_used_ip: (string) $row['last_used_ip'],
			last_used_user_agent: (string) $row['last_used_user_agent']
		);
	}
}
