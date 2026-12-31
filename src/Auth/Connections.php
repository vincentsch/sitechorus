<?php
/**
 * Connected tools.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Support\ServiceError;

/**
 * Listing and ending connections, creating personal access tokens and
 * removing registered clients. The profile page, the settings screen and the
 * API all use this service and its permission checks:
 *
 * - each person lists and ends their own connections;
 * - people with `sitechorus_manage` list and end everyone's, and manage
 *   registered clients;
 * - creating a personal access token needs `sitechorus_translate` or
 *   `sitechorus_manage` and HTTPS (except on development hosts), and its
 *   scopes never exceed what the person may grant.
 */
final class Connections {

	public const NAME_MAX = 100;

	/**
	 * Connections.
	 *
	 * @var OAuthConnectionsTable
	 */
	private OAuthConnectionsTable $connections;

	/**
	 * Clients.
	 *
	 * @var Clients
	 */
	private Clients $clients;

	/**
	 * Token issuer.
	 *
	 * @var TokenIssuer
	 */
	private TokenIssuer $issuer;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param OAuthConnectionsTable|null $connections Connections.
	 * @param Clients|null               $clients     Clients.
	 * @param TokenIssuer|null           $issuer      Token issuer.
	 * @param Policy|null                $policy      Permission policy.
	 */
	public function __construct( ?OAuthConnectionsTable $connections = null, ?Clients $clients = null, ?TokenIssuer $issuer = null, ?Policy $policy = null ) {
		$this->connections = $connections ?? new OAuthConnectionsTable();
		$this->clients     = $clients ?? new Clients();
		$this->issuer      = $issuer ?? new TokenIssuer();
		$this->policy      = $policy ?? new Policy();
	}

	/**
	 * A page of connections, newest first.
	 *
	 * @param Actor $actor  Who asks.
	 * @param bool  $all    Every user's connections instead of the actor's own.
	 * @param int   $limit  Page size.
	 * @param int   $before Row ID the previous page ended at, 0 for the first page.
	 * @return array{connections:list<Connection>,next:?int}
	 */
	public function page( Actor $actor, bool $all, int $limit, int $before = 0 ): array {
		$this->policy->require_own_connections( $actor );

		if ( $all ) {
			$this->policy->require_manage_connections( $actor );
		}

		$rows = $this->connections->page( $all ? null : $actor->user_id, $limit + 1, $before );
		$next = null;

		if ( count( $rows ) > $limit ) {
			$rows = array_slice( $rows, 0, $limit );
			$next = $rows[ $limit - 1 ]->row_id;
		}

		return array(
			'connections' => $rows,
			'next'        => $next,
		);
	}

	/**
	 * A connection as the API and the screens show it.
	 *
	 * @param Connection $connection Connection.
	 * @return array<string,mixed>
	 */
	public function describe( Connection $connection ): array {
		return $connection->to_array( '' === $connection->client_id ? null : $this->clients->find( $connection->client_id ) );
	}

	/**
	 * End a connection.
	 *
	 * @param Actor  $actor         Who ends it.
	 * @param string $connection_id Connection ULID.
	 * @param bool   $dry_run       Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,connection:array<string,mixed>,summary:list<string>}
	 * @throws ServiceError When it does not exist or the actor may not end it.
	 */
	public function end( Actor $actor, string $connection_id, bool $dry_run = false ): array {
		$connection = $this->require_visible( $actor, $connection_id );

		$this->policy->require_end_connection( $actor, $connection->user_id );

		$report = array(
			'action'     => 'disconnect',
			'dry_run'    => $dry_run,
			'changed'    => true,
			'connection' => $this->describe( $connection ),
			'summary'    => array(
				$dry_run
					/* translators: %s: Name of the connected tool or token. */
					? sprintf( __( 'Disconnect "%s". Its tokens stop working at once.', 'sitechorus' ), $connection->name )
					/* translators: %s: Name of the connected tool or token. */
					: sprintf( __( 'Disconnected "%s". Its tokens stopped working.', 'sitechorus' ), $connection->name ),
			),
		);

		if ( ! $dry_run ) {
			$this->issuer->end(
				$connection,
				$actor,
				'tool_disconnected',
				/* translators: %s: Name of the tool, device or personal access token. */
				sprintf( __( 'Disconnected "%s".', 'sitechorus' ), $connection->name )
			);
		}

		return $report;
	}

	/**
	 * The checks of ending a connection, run again before an idempotency replay.
	 *
	 * @param Actor $actor   Who ends it.
	 * @param int   $user_id Owner of the connection.
	 */
	public function recheck_end( Actor $actor, int $user_id ): void {
		$this->policy->require_own_connections( $actor );
		$this->policy->require_end_connection( $actor, $user_id );
	}

	/**
	 * Create a personal access token for the actor. The token is in the
	 * result and nowhere else.
	 *
	 * @param Actor         $actor         Who creates it, for themselves.
	 * @param string        $name          Name.
	 * @param string[]      $scopes        Scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int           $days          Days until it expires, 1 to 365.
	 * @param string[]|null $caller_scopes Scopes of the caller's own login, null for every scope.
	 * @phpstan-param list<string>|null $caller_scopes
	 * @return array{token:string,connection:Connection}
	 * @throws ServiceError When the actor may not create tokens, the connection is plain HTTP, or the input is wrong.
	 */
	public function create_personal( Actor $actor, string $name, array $scopes, int $days, ?array $caller_scopes = null ): array {
		$this->policy->require_connect_tools( $actor );

		// A long-lived credential never travels over plain HTTP, except on development hosts.
		if ( ! RequestOrigin::is_secure() ) {
			$refusal = ServiceError::forbidden( 'sitechorus_https_required', __( 'Personal access tokens can only be created over HTTPS. Use the https address of the site.', 'sitechorus' ) );
			throw $refusal;
		}

		$name = trim( $name );

		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_token_name', __( 'Give the token a name of at most 100 characters, so you recognise it later.', 'sitechorus' ), array( 'field' => 'name' ) );
			throw $refusal;
		}

		$allowed = Scopes::grantable( $actor );

		if ( null !== $caller_scopes ) {
			$allowed = array_values( array_intersect( $allowed, $caller_scopes ) );
		}

		if ( array() === $scopes || array() !== array_diff( $scopes, $allowed ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_scope',
				__( 'Choose at least one permission, and only permissions you have yourself.', 'sitechorus' ),
				array(
					'field'   => 'scopes',
					'allowed' => $allowed,
				)
			);
			throw $refusal;
		}

		if ( $days < 1 || $days > Lifetimes::PERSONAL_MAX_DAYS ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_expiry', __( 'A personal access token can last from 1 to 365 days.', 'sitechorus' ), array( 'field' => 'expires_in_days' ) );
			throw $refusal;
		}

		return $this->issuer->create_personal( $actor->user_id, $name, Scopes::normalize( $scopes ), $days, $actor );
	}

	/**
	 * A page of clients with their number of connections.
	 *
	 * @param Actor    $actor Who asks.
	 * @param int      $limit Page size.
	 * @param int|null $after Position the previous page ended at, null for the first page.
	 * @return array{clients:list<array<string,mixed>>,next:?int}
	 */
	public function clients( Actor $actor, int $limit, ?int $after = null ): array {
		$this->policy->require_manage_connections( $actor );

		$page   = $this->clients->page( $limit, $after );
		$counts = $this->connections->count_by_client();

		return array(
			'clients' => array_map( static fn ( Client $client ): array => $client->to_array( $counts[ $client->id ] ?? 0 ), $page['clients'] ),
			'next'    => $page['next'],
		);
	}

	/**
	 * Remove a registered client and end all its connections.
	 *
	 * @param Actor  $actor     Who removes it.
	 * @param string $client_id Client ID.
	 * @param bool   $dry_run   Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,client:array<string,mixed>,ended_connections:list<string>,summary:list<string>}
	 * @throws ServiceError When the client is built in or unknown.
	 */
	public function remove_client( Actor $actor, string $client_id, bool $dry_run = false ): array {
		$this->policy->require_manage_connections( $actor );

		$client = $this->clients->find( $client_id );

		if ( null === $client ) {
			$refusal = ServiceError::not_found( 'sitechorus_client_not_found', __( 'There is no registered tool with this ID.', 'sitechorus' ), array( 'client' => $client_id ) );
			throw $refusal;
		}

		if ( $client->builtin ) {
			$refusal = ServiceError::refused( 'sitechorus_builtin_client', __( 'The built-in SiteChorus tools cannot be removed. Disconnect their connections instead.', 'sitechorus' ), array( 'client' => $client_id ) );
			throw $refusal;
		}

		$ids    = $this->connections->ids_for_client( $client->id );
		$count  = count( $ids );
		$report = array(
			'action'            => 'remove_client',
			'dry_run'           => $dry_run,
			'changed'           => true,
			'client'            => $client->to_array( $count ),
			'ended_connections' => $ids,
			'summary'           => array(
				$dry_run
					/* translators: 1: Name of the tool, 2: Number of connections. */
					? sprintf( _n( 'Remove the tool "%1$s" and end its %2$d connection.', 'Remove the tool "%1$s" and end its %2$d connections.', $count, 'sitechorus' ), $client->name, $count )
					/* translators: 1: Name of the tool, 2: Number of connections. */
					: sprintf( _n( 'Removed the tool "%1$s" and ended its %2$d connection.', 'Removed the tool "%1$s" and ended its %2$d connections.', $count, 'sitechorus' ), $client->name, $count ),
			),
		);

		if ( $dry_run ) {
			return $report;
		}

		foreach ( $ids as $connection_id ) {
			$connection = $this->connections->find( $connection_id );

			if ( null !== $connection ) {
				$this->issuer->end(
					$connection,
					$actor,
					'tool_disconnected',
					/* translators: %s: Name of the tool or device. */
					sprintf( __( 'Disconnected "%s" because its tool was removed.', 'sitechorus' ), $connection->name )
				);
			}
		}

		( new OAuthCodesTable() )->delete_for_client( $client->id );
		( new OAuthClientsTable() )->delete( $client->id );

		( new ActivityLog() )->record(
			$actor,
			'oauth_client_removed',
			/* translators: %s: Name of the tool. */
			sprintf( __( 'Removed the registered tool "%s".', 'sitechorus' ), $client->name ),
			null,
			'',
			'',
			array(
				'client'            => $client->id,
				'ended_connections' => $ids,
			)
		);

		return $report;
	}

	/**
	 * Remove every connection and pending code of a deleted user, or of a
	 * person whose personal data is erased.
	 *
	 * @param int $user_id User ID.
	 * @return array{tools:int,personal:int} Connections ended: tool logins and personal access tokens.
	 */
	public function remove_user( int $user_id ): array {
		$ended = array(
			'tools'    => 0,
			'personal' => 0,
		);

		foreach ( $this->connections->ids_for_user( $user_id ) as $connection_id ) {
			$connection = $this->connections->find( $connection_id );

			if ( null !== $connection ) {
				$this->issuer->end(
					$connection,
					Actor::system(),
					'tool_disconnected',
					/* translators: %s: Name of the tool, device or personal access token. */
					sprintf( __( 'Disconnected "%s" because its user was removed.', 'sitechorus' ), $connection->name )
				);
				++$ended[ $connection->is_personal() ? 'personal' : 'tools' ];
			}
		}

		( new OAuthCodesTable() )->delete_for_user( $user_id );

		return $ended;
	}

	/**
	 * The sentence of an entry about a tool once the personal data of the
	 * person it belonged to is erased: the name of the tool's device or of
	 * the personal access token is gone. Null for actions whose sentence
	 * names no such thing.
	 *
	 * @param string $action   Activity action, such as `tool_disconnected`.
	 * @param bool   $personal Whether the entry is about a personal access token.
	 * @return string|null
	 */
	public static function erased_sentence( string $action, bool $personal ): ?string {
		return match ( $action ) {
			'tool_connected'            => __( 'Connected a tool.', 'sitechorus' ),
			'tool_disconnected'         => $personal ? __( 'Disconnected a personal access token.', 'sitechorus' ) : __( 'Disconnected a tool.', 'sitechorus' ),
			'refresh_token_reused'      => __( 'Ended the connection of a tool because an old login token was used again.', 'sitechorus' ),
			'authorization_code_reused' => __( 'Ended the connection of a tool because its login code was used twice.', 'sitechorus' ),
			'personal_token_created'    => __( 'Created a personal access token.', 'sitechorus' ),
			default                     => null,
		};
	}

	/**
	 * A connection the actor may see. Other people's connections are
	 * reported as not found to anyone who may not manage them.
	 *
	 * @param Actor  $actor         Who asks.
	 * @param string $connection_id Connection ULID.
	 * @return Connection
	 * @throws ServiceError When there is none.
	 */
	public function require_visible( Actor $actor, string $connection_id ): Connection {
		$this->policy->require_own_connections( $actor );

		$connection = $this->connections->find( $connection_id );

		if ( null === $connection || ( $connection->user_id !== $actor->user_id && ! $this->policy->can_manage_connections( $actor ) ) ) {
			$refusal = ServiceError::not_found( 'sitechorus_connection_not_found', __( 'There is no connection with this ID.', 'sitechorus' ), array( 'connection' => $connection_id ) );
			throw $refusal;
		}

		return $connection;
	}
}
