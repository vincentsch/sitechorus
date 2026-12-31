<?php
/**
 * The registered OAuth clients table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Auth\Client;
use wpdb;

/**
 * `sitechorus_oauth_clients`: public clients registered through dynamic
 * client registration. The built-in clients live in code, not here.
 */
final class OAuthClientsTable {

	public const SUFFIX = 'oauth_clients';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
client_id varchar(64) NOT NULL,
name varchar(200) NOT NULL DEFAULT '',
redirect_uris text NULL,
grant_types varchar(255) NOT NULL DEFAULT '',
registered_ip varchar(45) NOT NULL DEFAULT '',
registered_user_agent varchar(255) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
first_login_at datetime NULL,
PRIMARY KEY  (id),
UNIQUE KEY client_id (client_id),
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
	 * Store a new client.
	 *
	 * @param Client $client     Client.
	 * @param string $ip         Address the registration came from.
	 * @param string $user_agent User agent of the registration.
	 */
	public function insert( Client $client, string $ip, string $user_agent ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own OAuth table.
		$this->db->insert(
			$this->name(),
			array(
				'client_id'             => $client->id,
				'name'                  => $client->name,
				'redirect_uris'         => (string) wp_json_encode( $client->redirect_uris ),
				'grant_types'           => implode( ' ', $client->grant_types ),
				'registered_ip'         => $ip,
				'registered_user_agent' => $user_agent,
				'created_at'            => OAuthTime::format( $client->created_at ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * A registered client.
	 *
	 * @param string $client_id Client ID.
	 * @return Client|null
	 */
	public function find( string $client_id ): ?Client {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE client_id = %s', $this->name(), $client_id ), ARRAY_A );

		return is_array( $row ) ? self::client( $row ) : null;
	}

	/**
	 * Every registered client, oldest first.
	 *
	 * @param int $limit Maximum number.
	 * @param int $after Position of the last client of the previous page, 0 for the first.
	 * @return array{clients:list<Client>,positions:list<int>}
	 */
	public function page( int $limit, int $after = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$rows      = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->name(), $after, $limit ), ARRAY_A );
		$clients   = array();
		$positions = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$clients[]   = self::client( $row );
			$positions[] = (int) $row['id'];
		}

		return array(
			'clients'   => $clients,
			'positions' => $positions,
		);
	}

	/**
	 * Note that a client completed its first login, so it is kept.
	 *
	 * @param string $client_id Client ID.
	 * @param int    $now       Current time.
	 */
	public function mark_logged_in( string $client_id, int $now ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET first_login_at = %s WHERE client_id = %s AND first_login_at IS NULL', $this->name(), OAuthTime::format( $now ), $client_id ) );
	}

	/**
	 * Forget where registrations came from (their IP address and browser or
	 * tool); the registrations stay.
	 *
	 * @param string[] $client_ids Client IDs.
	 * @phpstan-param list<string> $client_ids
	 * @return int Registrations changed.
	 */
	public function forget_origin( array $client_ids ): int {
		if ( array() === $client_ids ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $client_ids ), '%s' ) );
		$sql          = $this->db->prepare( "UPDATE %i SET registered_ip = '', registered_user_agent = '' WHERE client_id IN ($placeholders) AND ( registered_ip <> '' OR registered_user_agent <> '' )", array_merge( array( $this->name() ), $client_ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$changed = $this->db->query( (string) $sql );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Forget where up to `$limit` registrations came from (their IP address
	 * and browser or tool) once no tool login or token uses them any more:
	 * they completed a first login, and none of their logins is left. The
	 * registrations stay. Call it until it changes fewer than `$limit`.
	 *
	 * @param int $limit Most registrations changed by this one statement.
	 * @return int Registrations changed.
	 */
	public function forget_unused_origins( int $limit ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own OAuth table in batches.
		$changed = $this->db->query( (string) $this->db->prepare( "UPDATE %i AS clients SET registered_ip = '', registered_user_agent = '' WHERE first_login_at IS NOT NULL AND ( registered_ip <> '' OR registered_user_agent <> '' ) AND NOT EXISTS ( SELECT 1 FROM %i AS logins WHERE logins.client_id = clients.client_id ) LIMIT %d", $this->name(), ( new OAuthConnectionsTable( $this->db ) )->name(), $limit ) );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Remove a client.
	 *
	 * @param string $client_id Client ID.
	 * @return bool Whether a client was removed.
	 */
	public function delete( string $client_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		return 1 === $this->db->delete( $this->name(), array( 'client_id' => $client_id ), array( '%s' ) );
	}

	/**
	 * Remove registrations that never completed a login.
	 *
	 * @param int $registered_before Registrations before this time are removed.
	 * @return list<string> IDs of the removed clients.
	 */
	public function prune_unused( int $registered_before ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT client_id FROM %i WHERE first_login_at IS NULL AND created_at < %s', $this->name(), OAuthTime::format( $registered_before ) ) );
		$ids = array_values( array_map( 'strval', is_array( $ids ) ? $ids : array() ) );

		foreach ( $ids as $client_id ) {
			$this->delete( $client_id );
		}

		return $ids;
	}

	/**
	 * A client from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Client
	 */
	private static function client( array $row ): Client {
		$uris = json_decode( (string) $row['redirect_uris'], true );

		return new Client(
			id: (string) $row['client_id'],
			name: (string) $row['name'],
			builtin: false,
			redirect_uris: is_array( $uris ) ? array_values( array_map( 'strval', $uris ) ) : array(),
			grant_types: array_values( array_filter( explode( ' ', (string) $row['grant_types'] ) ) ),
			created_at: OAuthTime::parse( (string) $row['created_at'] ) ?? 0,
			first_login_at: OAuthTime::parse( is_string( $row['first_login_at'] ) ? $row['first_login_at'] : '' ),
			registered_ip: (string) $row['registered_ip'],
			registered_user_agent: (string) $row['registered_user_agent']
		);
	}
}
