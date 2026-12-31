<?php
/**
 * Issues, checks and revokes tokens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Storage\OAuthTokensTable;
use SiteChorus\Storage\Ulid;
use WP_User;

/**
 * The token side of the OAuth server: connections and their tokens.
 *
 * - A login creates a connection and an access and refresh token.
 * - A refresh rotates the refresh token. A repeat within 30 seconds of the
 *   rotation returns another new pair in the same connection; a later
 *   repeat revokes the whole connection and is recorded in the activity log.
 * - Tokens are stored only as hashes. Plain tokens exist only in the
 *   response that issues them.
 */
final class TokenIssuer {

	/**
	 * Uses closer together than this are not recorded again.
	 */
	private const TOUCH_INTERVAL = 60;

	/**
	 * Tokens.
	 *
	 * @var OAuthTokensTable
	 */
	private OAuthTokensTable $tokens;

	/**
	 * Connections.
	 *
	 * @var OAuthConnectionsTable
	 */
	private OAuthConnectionsTable $connections;

	/**
	 * Registered clients.
	 *
	 * @var OAuthClientsTable
	 */
	private OAuthClientsTable $clients;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Create the issuer.
	 *
	 * @param OAuthTokensTable|null      $tokens      Tokens.
	 * @param OAuthConnectionsTable|null $connections Connections.
	 * @param OAuthClientsTable|null     $clients     Registered clients.
	 * @param ActivityLog|null           $activity    Activity log.
	 */
	public function __construct( ?OAuthTokensTable $tokens = null, ?OAuthConnectionsTable $connections = null, ?OAuthClientsTable $clients = null, ?ActivityLog $activity = null ) {
		$this->tokens      = $tokens ?? new OAuthTokensTable();
		$this->connections = $connections ?? new OAuthConnectionsTable();
		$this->clients     = $clients ?? new OAuthClientsTable();
		$this->activity    = $activity ?? new ActivityLog();
	}

	/**
	 * Start a connection after an approved login and issue its first pair.
	 *
	 * @param int      $user_id User the tool acts for.
	 * @param Client   $client  Client.
	 * @param string[] $scopes  Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $name    Device name, or the client's name.
	 * @return TokenPair
	 */
	public function start_login( int $user_id, Client $client, array $scopes, string $name ): TokenPair {
		$now           = time();
		$connection_id = Ulid::generate()->to_string();
		$name          = '' === $name ? $client->name : $name;

		$this->connections->insert( $connection_id, Connection::KIND_OAUTH, $user_id, $client->id, $name, $scopes, $now, Lifetimes::refresh_expiry( $now, $now ) );

		if ( ! $client->builtin ) {
			$this->clients->mark_logged_in( $client->id, $now );
		}

		$pair = $this->issue_pair( $connection_id, $user_id, $client->id, $scopes, $now, $now );

		$this->activity->record(
			Actor::client( $user_id, $client->id, $connection_id ),
			'tool_connected',
			/* translators: %s: Name of the tool, such as "SiteChorus CLI". */
			sprintf( __( 'Connected the tool "%s".', 'sitechorus' ), $client->name ),
			null,
			'',
			'',
			array(
				'connection' => $connection_id,
				'client'     => $client->id,
				'scopes'     => $scopes,
			)
		);

		return $pair;
	}

	/**
	 * Exchange a refresh token for a new pair.
	 *
	 * @param string $refresh_token Refresh token.
	 * @param Client $client        Client making the request.
	 * @return TokenPair
	 * @throws OAuthError `invalid_grant` when the token is unknown, expired, of another client or reused.
	 */
	public function refresh( string $refresh_token, Client $client ): TokenPair {
		$now    = time();
		$stored = StoredToken::KIND_REFRESH === Secrets::kind( $refresh_token ) ? $this->tokens->find( Secrets::hash( $refresh_token ) ) : null;

		if ( null === $stored || StoredToken::KIND_REFRESH !== $stored->kind || $stored->is_expired( $now ) || ! hash_equals( $stored->client_id, $client->id ) ) {
			throw self::invalid_grant();
		}

		$connection = $this->connections->find( $stored->connection_id );

		if ( null === $connection || ! self::user_exists( $connection->user_id ) ) {
			throw self::invalid_grant();
		}

		$use = Lifetimes::refresh_use( $stored->rotated_at, $now );

		// Two requests rotating the same token at once: the one that loses counts as a repeat.
		if ( Lifetimes::REFRESH_ROTATE === $use && ! $this->tokens->mark_rotated( $stored->row_id, $now ) ) {
			$use = Lifetimes::REFRESH_GRACE_REPEAT;
		}

		if ( Lifetimes::REFRESH_REUSED === $use ) {
			$this->end(
				$connection,
				Actor::client( $connection->user_id, $connection->client_id, $connection->id ),
				'refresh_token_reused',
				/* translators: %s: Name of the tool or device. */
				sprintf( __( 'Ended the connection "%s" because an old login token was used again. Connect the tool again if this was you.', 'sitechorus' ), $connection->name )
			);

			throw self::invalid_grant();
		}

		return $this->issue_pair( $connection->id, $connection->user_id, $connection->client_id, $connection->scopes, $now, $connection->created_at );
	}

	/**
	 * Create a personal access token. The caller has checked the policy.
	 *
	 * @param int      $user_id User the token acts for.
	 * @param string   $name    Name the person gave it.
	 * @param string[] $scopes  Scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $days    Days until it expires, 1 to 365.
	 * @param Actor    $actor   Who creates it.
	 * @return array{token:string,connection:Connection}
	 */
	public function create_personal( int $user_id, string $name, array $scopes, int $days, Actor $actor ): array {
		$now           = time();
		$connection_id = Ulid::generate()->to_string();
		$expires_at    = Lifetimes::personal_expiry( $now, $days );
		$token         = Secrets::generate( Secrets::PERSONAL_PREFIX );

		$this->connections->insert( $connection_id, Connection::KIND_PERSONAL, $user_id, '', $name, $scopes, $now, $expires_at );
		$this->tokens->insert( Secrets::hash( $token ), StoredToken::KIND_PERSONAL, $connection_id, $user_id, '', $scopes, $now, $expires_at );

		$connection = $this->connections->find( $connection_id );
		assert( null !== $connection );

		$this->activity->record(
			$actor,
			'personal_token_created',
			/* translators: %s: Name of the personal access token. */
			sprintf( __( 'Created the personal access token "%s".', 'sitechorus' ), $name ),
			null,
			'',
			'',
			array(
				'connection' => $connection_id,
				'scopes'     => $scopes,
				'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $expires_at ),
			)
		);

		return array(
			'token'      => $token,
			'connection' => $connection,
		);
	}

	/**
	 * Who an access token or personal access token acts for. Records the
	 * use (time, address, user agent) at most once a minute.
	 *
	 * @param string $token Bearer token from the request.
	 * @return TokenLogin|null Null when the token is not valid.
	 */
	public function authenticate( string $token ): ?TokenLogin {
		$kind = Secrets::kind( $token );

		if ( StoredToken::KIND_ACCESS !== $kind && StoredToken::KIND_PERSONAL !== $kind ) {
			return null;
		}

		$now    = time();
		$stored = $this->tokens->find( Secrets::hash( $token ) );

		if ( null === $stored || $stored->kind !== $kind || $stored->is_expired( $now ) || ! self::user_exists( $stored->user_id ) ) {
			return null;
		}

		$ip    = RequestOrigin::ip();
		$agent = RequestOrigin::user_agent();

		if ( null === $stored->last_used_at || $now - $stored->last_used_at >= self::TOUCH_INTERVAL || $ip !== $stored->last_used_ip || $agent !== $stored->last_used_user_agent ) {
			$this->tokens->touch( $stored->row_id, $now, $ip, $agent );
			$this->connections->touch( $stored->connection_id, $now, $ip, $agent );
		}

		return new TokenLogin( $stored->user_id, $stored->scopes, $stored->client_id, $stored->connection_id, $stored->expires_at, $stored->kind );
	}

	/**
	 * Revoke a token (RFC 7009): its whole connection ends. Unknown tokens
	 * and tokens of other clients are ignored, as the RFC asks.
	 *
	 * @param string      $token  Token.
	 * @param Client|null $client Client making the request, null for personal access tokens.
	 */
	public function revoke( string $token, ?Client $client ): void {
		$stored = null === Secrets::kind( $token ) ? null : $this->tokens->find( Secrets::hash( $token ) );

		if ( null === $stored ) {
			return;
		}

		if ( StoredToken::KIND_PERSONAL !== $stored->kind && ( null === $client || ! hash_equals( $stored->client_id, $client->id ) ) ) {
			return;
		}

		$connection = $this->connections->find( $stored->connection_id );

		if ( null !== $connection ) {
			$this->end(
				$connection,
				Actor::client( $connection->user_id, $connection->client_id, $connection->id ),
				'tool_disconnected',
				/* translators: %s: Name of the tool, device or personal access token. */
				sprintf( __( 'Disconnected "%s". The tool signed out.', 'sitechorus' ), $connection->name )
			);
		}
	}

	/**
	 * End a connection: remove its tokens and record why.
	 *
	 * @param Connection $connection Connection.
	 * @param Actor      $actor      Who ended it.
	 * @param string     $action     Activity action.
	 * @param string     $message    Plain sentence for the activity log.
	 */
	public function end( Connection $connection, Actor $actor, string $action, string $message ): void {
		$this->tokens->delete_for_connection( $connection->id );

		if ( ! $this->connections->delete( $connection->id ) ) {
			return;
		}

		$this->activity->record(
			$actor,
			$action,
			$message,
			null,
			'',
			'',
			array(
				'connection' => $connection->id,
				'client'     => $connection->client_id,
				'user_id'    => $connection->user_id,
			)
		);
	}

	/**
	 * Remove expired tokens and codes, connections without a valid token
	 * and registrations that never completed a login.
	 */
	public function prune(): void {
		$now = time();

		$this->tokens->prune( $now );

		foreach ( $this->connections->expired_ids( $now ) as $connection_id ) {
			$this->tokens->delete_for_connection( $connection_id );
			$this->connections->delete( $connection_id );
		}

		( new OAuthCodesTable() )->prune( $now - DAY_IN_SECONDS );

		foreach ( $this->clients->prune_unused( $now - Lifetimes::UNUSED_REGISTRATION ) as $client_id ) {
			( new OAuthCodesTable() )->delete_for_client( $client_id );
		}
	}

	/**
	 * Issue an access and refresh token in a connection.
	 *
	 * @param string   $connection_id Connection ULID.
	 * @param int      $user_id       User ID.
	 * @param string   $client_id     Client ID.
	 * @param string[] $scopes        Scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $now           Current time.
	 * @param int      $login_at      When the login started.
	 * @return TokenPair
	 */
	private function issue_pair( string $connection_id, int $user_id, string $client_id, array $scopes, int $now, int $login_at ): TokenPair {
		$access          = Secrets::generate( Secrets::ACCESS_PREFIX );
		$refresh         = Secrets::generate( Secrets::REFRESH_PREFIX );
		$access_expires  = Lifetimes::access_expiry( $now, $login_at );
		$refresh_expires = Lifetimes::refresh_expiry( $now, $login_at );

		$this->tokens->insert( Secrets::hash( $access ), StoredToken::KIND_ACCESS, $connection_id, $user_id, $client_id, $scopes, $now, $access_expires );
		$this->tokens->insert( Secrets::hash( $refresh ), StoredToken::KIND_REFRESH, $connection_id, $user_id, $client_id, $scopes, $now, $refresh_expires );
		$this->connections->extend( $connection_id, $refresh_expires );

		return new TokenPair( $access, $refresh, $access_expires - $now, $scopes, $connection_id );
	}

	/**
	 * Whether a user still exists.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function user_exists( int $user_id ): bool {
		return $user_id > 0 && get_userdata( $user_id ) instanceof WP_User;
	}

	/**
	 * The error for a refresh token or code that cannot be used.
	 *
	 * @return OAuthError
	 */
	private static function invalid_grant(): OAuthError {
		return new OAuthError( 'invalid_grant', __( 'The token or code is not valid, has expired or was already used. Log in again.', 'sitechorus' ) );
	}
}
