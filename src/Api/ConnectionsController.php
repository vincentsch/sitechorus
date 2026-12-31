<?php
/**
 * Connected tools, personal access tokens and registered clients.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\Connections;
use SiteChorus\Auth\Lifetimes;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /connections`, `DELETE /connections/{id}`, `POST /tokens`,
 * `GET /oauth/clients` and `DELETE /oauth/clients/{id}`.
 */
final class ConnectionsController {

	public const CURSOR         = 'connections';
	public const CLIENTS_CURSOR = 'clients';

	/**
	 * Connections service.
	 *
	 * @var Connections
	 */
	private Connections $connections;

	/**
	 * Create the controller.
	 *
	 * @param Connections|null $connections Connections service.
	 */
	public function __construct( ?Connections $connections = null ) {
		$this->connections = $connections ?? new Connections();
	}

	/**
	 * `GET /connections`: the caller's own connections, or with `user=all`
	 * everyone's.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$before = $this->position( Payload::string( $request, 'cursor' ), self::CURSOR, 1 ) ?? 0;
		$page   = $this->connections->page( $caller->actor(), 'all' === Payload::string( $request, 'user' ), Payload::limit( $request ), $before );

		return Payload::page(
			array_map( array( $this->connections, 'describe' ), $page['connections'] ),
			null === $page['next'] ? null : Cursor::encode( self::CURSOR, array( 'position' => $page['next'] ) )
		);
	}

	/**
	 * `DELETE /connections/{id}`: end a connection. Ending your own needs the
	 * `write` scope, ending someone else's the `manage` scope.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function end( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$connection = $this->connections->require_visible( $caller->actor(), Payload::string( $request, 'id' ) );

		$this->require_scope_for( $caller, $connection->user_id );

		return Payload::respond( $this->connections->end( $caller->actor(), $connection->id, $dry_run ) );
	}

	/**
	 * Checks of `DELETE /connections/{id}`, again before a replay.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param mixed           $stored  Stored response data.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 */
	public function recheck_end( WP_REST_Request $request, Caller $caller, mixed $stored ): void {
		$user_id = is_array( $stored ) && isset( $stored['connection']['user_id'] ) && is_int( $stored['connection']['user_id'] ) ? $stored['connection']['user_id'] : 0;

		if ( 0 === $user_id ) {
			return;
		}

		$this->connections->recheck_end( $caller->actor(), $user_id );
		$this->require_scope_for( $caller, $user_id );
	}

	/**
	 * `POST /tokens`: create a personal access token for the caller. The
	 * token is in this response only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function create_token( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$body   = Payload::body( $request );
		$scopes = $body['scopes'] ?? array();
		$days   = $body['expires_in_days'] ?? Lifetimes::PERSONAL_DEFAULT_DAYS;

		$created = $this->connections->create_personal(
			$caller->actor(),
			is_string( $body['name'] ?? null ) ? sanitize_text_field( $body['name'] ) : '',
			is_array( $scopes ) ? array_values( array_map( 'strval', $scopes ) ) : array(),
			is_int( $days ) ? $days : 0,
			$caller->token_scopes()
		);

		return Payload::respond(
			array(
				'token'      => $created['token'],
				'token_type' => 'Bearer',
				'connection' => $this->connections->describe( $created['connection'] ),
			),
			201
		);
	}

	/**
	 * `GET /oauth/clients`: the built-in and registered clients.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function clients( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$after = $this->position( Payload::string( $request, 'cursor' ), self::CLIENTS_CURSOR, -2 );
		$page  = $this->connections->clients( $caller->actor(), Payload::limit( $request ), $after );

		return Payload::page( $page['clients'], null === $page['next'] ? null : Cursor::encode( self::CLIENTS_CURSOR, array( 'position' => $page['next'] ) ) );
	}

	/**
	 * `DELETE /oauth/clients/{id}`: remove a registered client and end its connections.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function remove_client( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->connections->remove_client( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * The scope ending a connection needs depends on whose it is: `write`
	 * for your own, `manage` for someone else's. The route itself declares
	 * no scope, so a `manage`-only token can end other people's connections.
	 *
	 * @param Caller $caller  Caller.
	 * @param int    $user_id Owner of the connection.
	 * @throws ServiceError When the caller lacks the scope.
	 */
	private function require_scope_for( Caller $caller, int $user_id ): void {
		$scope = $user_id === $caller->user_id ? Scope::Write : Scope::Manage;

		if ( ! $caller->has_scope( $scope ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_insufficient_scope',
				/* translators: %s: Scope name, such as "manage". */
				sprintf( __( 'Your login does not allow this. It needs the "%s" permission.', 'sitechorus' ), $scope->value ),
				array( 'scope' => $scope->value )
			);
			throw $refusal;
		}
	}

	/**
	 * The position in a cursor, null without a cursor.
	 *
	 * @param string $cursor Cursor.
	 * @param string $type   List.
	 * @param int    $min    Smallest valid position.
	 * @return int|null
	 * @throws ServiceError When the cursor is not one of this list's.
	 */
	private function position( string $cursor, string $type, int $min ): ?int {
		if ( '' === $cursor ) {
			return null;
		}

		$position = Cursor::decode( $cursor, $type, array( 'position' ) );

		if ( ! is_int( $position['position'] ) || $position['position'] < $min ) {
			$refusal = Cursor::invalid();
			throw $refusal;
		}

		return $position['position'];
	}
}
