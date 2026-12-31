<?php
/**
 * OAuth clients.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\Ulid;

/**
 * The built-in clients and the ones tools register for themselves
 * (RFC 7591). Every client is public: no secret, PKCE for the code flow.
 * Redirect URIs must be `https` or loopback.
 */
final class Clients {

	public const CLI = 'sitechorus-cli';
	public const MCP = 'sitechorus-mcp';

	public const GRANT_AUTHORIZATION_CODE = 'authorization_code';
	public const GRANT_REFRESH_TOKEN      = 'refresh_token';
	public const GRANT_DEVICE_CODE        = 'urn:ietf:params:oauth:grant-type:device_code';

	public const GRANT_TYPES = array( self::GRANT_AUTHORIZATION_CODE, self::GRANT_REFRESH_TOKEN, self::GRANT_DEVICE_CODE );

	/**
	 * Registered clients.
	 *
	 * @var OAuthClientsTable
	 */
	private OAuthClientsTable $table;

	/**
	 * Create the service.
	 *
	 * @param OAuthClientsTable|null $table Registered clients.
	 */
	public function __construct( ?OAuthClientsTable $table = null ) {
		$this->table = $table ?? new OAuthClientsTable();
	}

	/**
	 * The built-in clients, which cannot be removed.
	 *
	 * @return list<Client>
	 */
	public static function builtin(): array {
		return array(
			new Client( self::CLI, 'SiteChorus CLI', true, array(), self::GRANT_TYPES ),
			new Client( self::MCP, 'SiteChorus MCP server', true, array(), self::GRANT_TYPES ),
		);
	}

	/**
	 * A client by its ID.
	 *
	 * @param string $client_id Client ID.
	 * @return Client|null
	 */
	public function find( string $client_id ): ?Client {
		foreach ( self::builtin() as $client ) {
			if ( $client->id === $client_id ) {
				return $client;
			}
		}

		if ( '' === $client_id || strlen( $client_id ) > 64 ) {
			return null;
		}

		return $this->table->find( $client_id );
	}

	/**
	 * Register a public client (RFC 7591).
	 *
	 * @param array<string,mixed> $metadata   Client metadata from the request.
	 * @param string              $ip         Address of the request.
	 * @param string              $user_agent User agent of the request.
	 * @return Client
	 * @throws OAuthError `invalid_redirect_uri` or `invalid_client_metadata`.
	 */
	public function register( array $metadata, string $ip, string $user_agent ): Client {
		$method = $metadata['token_endpoint_auth_method'] ?? 'none';

		if ( 'none' !== $method ) {
			$refusal = new OAuthError( 'invalid_client_metadata', __( 'Only public clients can register: token_endpoint_auth_method must be "none".', 'sitechorus' ) );
			throw $refusal;
		}

		$name = $metadata['client_name'] ?? '';
		$name = is_string( $name ) ? trim( sanitize_text_field( $name ) ) : '';

		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			$refusal = new OAuthError( 'invalid_client_metadata', __( 'client_name is required and can have at most 100 characters.', 'sitechorus' ) );
			throw $refusal;
		}

		$grant_types = $metadata['grant_types'] ?? array( self::GRANT_AUTHORIZATION_CODE, self::GRANT_REFRESH_TOKEN );

		if ( ! is_array( $grant_types ) || array() === $grant_types || array() !== array_diff( $grant_types, self::GRANT_TYPES ) ) {
			$refusal = new OAuthError( 'invalid_client_metadata', __( 'grant_types may only list authorization_code, refresh_token and the device code grant.', 'sitechorus' ) );
			throw $refusal;
		}

		$response_types = $metadata['response_types'] ?? array( 'code' );

		if ( ! is_array( $response_types ) || array() !== array_diff( $response_types, array( 'code' ) ) ) {
			$refusal = new OAuthError( 'invalid_client_metadata', __( 'The only response type is "code".', 'sitechorus' ) );
			throw $refusal;
		}

		$uris = $metadata['redirect_uris'] ?? array();

		if ( ! is_array( $uris ) || count( $uris ) > 10 ) {
			$refusal = new OAuthError( 'invalid_redirect_uri', __( 'redirect_uris must be a list of at most 10 addresses.', 'sitechorus' ) );
			throw $refusal;
		}

		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! RedirectUris::is_allowed( $uri ) ) {
				$refusal = new OAuthError( 'invalid_redirect_uri', __( 'Redirect URIs must use https, or http on 127.0.0.1 or [::1], without a fragment.', 'sitechorus' ) );
				throw $refusal;
			}
		}

		$grant_types = array_values( array_intersect( self::GRANT_TYPES, $grant_types ) );

		if ( in_array( self::GRANT_AUTHORIZATION_CODE, $grant_types, true ) && array() === $uris ) {
			$refusal = new OAuthError( 'invalid_redirect_uri', __( 'The authorization code grant needs at least one redirect URI.', 'sitechorus' ) );
			throw $refusal;
		}

		$client = new Client(
			id: Ulid::generate()->to_string(),
			name: $name,
			builtin: false,
			redirect_uris: array_values( array_unique( array_map( 'strval', $uris ) ) ),
			grant_types: $grant_types,
			created_at: time()
		);

		$this->table->insert( $client, $ip, $user_agent );

		return $client;
	}

	/**
	 * Built-in clients, then registered ones in the order they registered.
	 *
	 * @param int      $limit Maximum number.
	 * @param int|null $after Position the previous page ended at, null for the first page.
	 * @return array{clients:list<Client>,next:?int} Clients and the position to continue after, null on the last page.
	 */
	public function page( int $limit, ?int $after = null ): array {
		$builtin = self::builtin();
		$items   = array();

		// Built-in clients have the positions -2 and -1, registered ones their row ID.
		foreach ( $builtin as $index => $client ) {
			$position = $index - count( $builtin );

			if ( null === $after || $position > $after ) {
				$items[] = array( $position, $client );
			}
		}

		$registered = $this->table->page( $limit + 1, max( 0, $after ?? 0 ) );

		foreach ( $registered['clients'] as $index => $client ) {
			$items[] = array( $registered['positions'][ $index ], $client );
		}

		$page = array_slice( $items, 0, $limit );
		$last = end( $page );

		return array(
			'clients' => array_values( array_map( static fn ( array $item ): Client => $item[1], $page ) ),
			'next'    => count( $items ) > $limit && false !== $last ? $last[0] : null,
		);
	}
}
