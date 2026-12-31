<?php
/**
 * The OAuth tokens table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Auth\StoredToken;
use wpdb;

/**
 * `sitechorus_oauth_tokens`: access, refresh and personal access tokens,
 * stored only as SHA-256 hashes, with their connection, user, client,
 * scopes, expiry and last use.
 */
final class OAuthTokensTable {

	public const SUFFIX = 'oauth_tokens';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
token_hash char(64) NOT NULL,
kind varchar(20) NOT NULL DEFAULT '',
connection_id char(26) NOT NULL,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
client_id varchar(64) NOT NULL DEFAULT '',
scopes varchar(100) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
expires_at datetime NOT NULL,
rotated_at datetime NULL,
last_used_at datetime NULL,
last_used_ip varchar(45) NOT NULL DEFAULT '',
last_used_user_agent varchar(255) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
KEY connection_id (connection_id),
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
	 * Store a token's hash.
	 *
	 * @param string   $token_hash    SHA-256 hash of the token.
	 * @param string   $kind          `access`, `refresh` or `personal`.
	 * @param string   $connection_id Connection ULID.
	 * @param int      $user_id       User ID.
	 * @param string   $client_id     Client ID.
	 * @param string[] $scopes        Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $created_at    Creation time.
	 * @param int      $expires_at    Expiry.
	 */
	public function insert( string $token_hash, string $kind, string $connection_id, int $user_id, string $client_id, array $scopes, int $created_at, int $expires_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own OAuth table.
		$this->db->insert(
			$this->name(),
			array(
				'token_hash'    => $token_hash,
				'kind'          => $kind,
				'connection_id' => $connection_id,
				'user_id'       => $user_id,
				'client_id'     => $client_id,
				'scopes'        => implode( ' ', $scopes ),
				'created_at'    => OAuthTime::format( $created_at ),
				'expires_at'    => OAuthTime::format( $expires_at ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * A token by its hash.
	 *
	 * @param string $token_hash SHA-256 hash of the token.
	 * @return StoredToken|null
	 */
	public function find( string $token_hash ): ?StoredToken {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own OAuth table; the value changes between requests.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE token_hash = %s', $this->name(), $token_hash ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return new StoredToken(
			row_id: (int) $row['id'],
			kind: (string) $row['kind'],
			connection_id: (string) $row['connection_id'],
			user_id: (int) $row['user_id'],
			client_id: (string) $row['client_id'],
			scopes: array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) ),
			created_at: OAuthTime::parse( (string) $row['created_at'] ) ?? 0,
			expires_at: OAuthTime::parse( (string) $row['expires_at'] ) ?? 0,
			rotated_at: OAuthTime::parse( is_string( $row['rotated_at'] ) ? $row['rotated_at'] : '' ),
			last_used_at: OAuthTime::parse( is_string( $row['last_used_at'] ) ? $row['last_used_at'] : '' ),
			last_used_ip: (string) $row['last_used_ip'],
			last_used_user_agent: (string) $row['last_used_user_agent']
		);
	}

	/**
	 * Mark a refresh token as exchanged, only if it was not exchanged yet.
	 *
	 * @param int $row_id Row ID.
	 * @param int $now    Current time.
	 * @return bool Whether this request exchanged it.
	 */
	public function mark_rotated( int $row_id, int $now ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table; the condition makes the exchange atomic.
		return 1 === $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET rotated_at = %s WHERE id = %d AND rotated_at IS NULL', $this->name(), OAuthTime::format( $now ), $row_id ) );
	}

	/**
	 * Record a use.
	 *
	 * @param int    $row_id     Row ID.
	 * @param int    $now        Current time.
	 * @param string $ip         Address.
	 * @param string $user_agent User agent.
	 */
	public function touch( int $row_id, int $now, string $ip, string $user_agent ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->update(
			$this->name(),
			array(
				'last_used_at'         => OAuthTime::format( $now ),
				'last_used_ip'         => $ip,
				'last_used_user_agent' => $user_agent,
			),
			array( 'id' => $row_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Remove every token of a connection.
	 *
	 * @param string $connection_id Connection ULID.
	 */
	public function delete_for_connection( string $connection_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$this->db->delete( $this->name(), array( 'connection_id' => $connection_id ), array( '%s' ) );
	}

	/**
	 * Remove expired tokens.
	 *
	 * @param int $now Current time.
	 * @return int Number removed.
	 */
	public function prune( int $now ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own OAuth table.
		$removed = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE expires_at < %s', $this->name(), OAuthTime::format( $now ) ) );

		return is_int( $removed ) ? $removed : 0;
	}
}
