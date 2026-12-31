<?php
/**
 * The OAuth protocol endpoints.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Api\Scope;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/oauth/metadata`, `/oauth/register`, `/oauth/device`, `/oauth/token` and
 * `/oauth/revoke`. They follow their RFCs instead of the conventions of the
 * resource routes: form-encoded requests (JSON where allowed), RFC responses
 * and errors, their own client authentication (public clients send
 * `client_id`), `Cache-Control: no-store` on everything that carries a
 * token or code, and no idempotency or dry runs.
 */
final class OAuthServer {

	public const NO_STORE_HEADERS = array(
		'Cache-Control' => 'no-store',
		'Pragma'        => 'no-cache',
	);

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
	 * Rate limits.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Create the server.
	 *
	 * @param Clients|null     $clients Clients.
	 * @param TokenIssuer|null $issuer  Token issuer.
	 * @param RateLimiter|null $limiter Rate limits.
	 */
	public function __construct( ?Clients $clients = null, ?TokenIssuer $issuer = null, ?RateLimiter $limiter = null ) {
		$this->clients = $clients ?? new Clients();
		$this->issuer  = $issuer ?? new TokenIssuer();
		$this->limiter = $limiter ?? new RateLimiter();
	}

	/**
	 * `GET /oauth/metadata`: RFC 8414 metadata.
	 *
	 * @return WP_REST_Response
	 */
	public function metadata(): WP_REST_Response {
		return new WP_REST_Response( Metadata::document(), 200 );
	}

	/**
	 * `POST /oauth/register`: dynamic client registration (RFC 7591), JSON only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function register( WP_REST_Request $request ): WP_REST_Response {
		return $this->run(
			function () use ( $request ): WP_REST_Response {
				$this->limiter->hit( RateLimiter::REGISTER, RequestOrigin::ip() );
				self::require_secure();

				$client = $this->clients->register( self::params( $request, true, false ), RequestOrigin::ip(), RequestOrigin::user_agent() );

				return self::no_store(
					array(
						'client_id'                  => $client->id,
						'client_id_issued_at'        => $client->created_at,
						'client_name'                => $client->name,
						'redirect_uris'              => $client->redirect_uris,
						'grant_types'                => $client->grant_types,
						'response_types'             => array( 'code' ),
						'token_endpoint_auth_method' => 'none',
					),
					201
				);
			}
		);
	}

	/**
	 * `POST /oauth/device`: start a device authorization (RFC 8628).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function device( WP_REST_Request $request ): WP_REST_Response {
		return $this->run(
			function () use ( $request ): WP_REST_Response {
				$params = self::params( $request, true, true );

				$this->limiter->hit( RateLimiter::DEVICE, RequestOrigin::ip(), $this->known_client_id( $params ) );
				self::require_secure();

				$client = $this->require_client( $params );

				if ( ! $client->allows_grant( Clients::GRANT_DEVICE_CODE ) ) {
					$refusal = new OAuthError( 'unauthorized_client', __( 'This client is not registered for the device flow.', 'sitechorus' ) );
					throw $refusal;
				}

				$scopes = self::requested_scopes( $params );
				$flow   = ( new DeviceFlow( null, $this->clients, $this->issuer ) )->start(
					$client,
					$scopes,
					sanitize_text_field( self::string( $params, 'device_name' ) ),
					sanitize_text_field( self::string( $params, 'client_version' ) ),
					RequestOrigin::ip(),
					RequestOrigin::user_agent()
				);

				return self::no_store(
					array(
						'device_code'               => $flow['device_code'],
						'user_code'                 => $flow['user_code'],
						'verification_uri'          => Metadata::verification_uri(),
						'verification_uri_complete' => add_query_arg( 'user_code', rawurlencode( $flow['user_code'] ), Metadata::verification_uri() ),
						'expires_in'                => $flow['expires_in'],
						'interval'                  => $flow['interval'],
					)
				);
			}
		);
	}

	/**
	 * `POST /oauth/token`: device code, authorization code and refresh
	 * token grants. Form-encoded.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function token( WP_REST_Request $request ): WP_REST_Response {
		return $this->run(
			function () use ( $request ): WP_REST_Response {
				$params = self::params( $request, false, true );

				$this->limiter->hit( RateLimiter::TOKEN, RequestOrigin::ip(), $this->known_client_id( $params ) );
				self::require_secure();

				$client     = $this->require_client( $params );
				$grant_type = self::string( $params, 'grant_type' );

				if ( ! in_array( $grant_type, Clients::GRANT_TYPES, true ) ) {
					$refusal = new OAuthError( 'unsupported_grant_type', __( 'Use the device code, authorization code or refresh token grant.', 'sitechorus' ) );
					throw $refusal;
				}

				if ( ! $client->allows_grant( $grant_type ) ) {
					$refusal = new OAuthError( 'unauthorized_client', __( 'This client is not registered for this grant type.', 'sitechorus' ) );
					throw $refusal;
				}

				$pair = match ( $grant_type ) {
					Clients::GRANT_DEVICE_CODE => ( new DeviceFlow( null, $this->clients, $this->issuer ) )->poll( self::string( $params, 'device_code' ), $client ),
					Clients::GRANT_AUTHORIZATION_CODE => ( new AuthorizationCodes( null, $this->clients, $this->issuer ) )->exchange(
						self::string( $params, 'code' ),
						self::string( $params, 'redirect_uri' ),
						self::string( $params, 'code_verifier' ),
						$client
					),
					default => $this->refresh( $params, $client ),
				};

				return self::no_store( self::token_response( $pair ) );
			}
		);
	}

	/**
	 * `POST /oauth/revoke`: revoke a token (RFC 7009). Ends its whole
	 * connection. Answers 200 also for unknown tokens.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response {
		return $this->run(
			function () use ( $request ): WP_REST_Response {
				$params = self::params( $request, false, true );

				$this->limiter->hit( RateLimiter::TOKEN, RequestOrigin::ip(), $this->known_client_id( $params ) );
				self::require_secure();

				$token = self::string( $params, 'token' );

				if ( '' === $token ) {
					$refusal = new OAuthError( 'invalid_request', __( 'token is required.', 'sitechorus' ) );
					throw $refusal;
				}

				// A personal access token is proof enough on its own; other tokens are revoked by their client.
				$client = StoredToken::KIND_PERSONAL === Secrets::kind( $token ) && '' === self::string( $params, 'client_id' ) ? null : $this->require_client( $params );

				$this->issuer->revoke( $token, $client );

				return self::no_store( array() );
			}
		);
	}

	/**
	 * The token response, with the site the token belongs to.
	 *
	 * @param TokenPair $pair Tokens.
	 * @return array<string,mixed>
	 */
	public static function token_response( TokenPair $pair ): array {
		return array(
			'access_token'  => $pair->access_token,
			'token_type'    => 'Bearer',
			'expires_in'    => $pair->expires_in,
			'refresh_token' => $pair->refresh_token,
			'scope'         => Scopes::to_string( $pair->scopes ),
			'site'          => Metadata::site(),
		);
	}

	/**
	 * Answer a refresh request.
	 *
	 * @param array<string,mixed> $params Parameters.
	 * @param Client              $client Client.
	 * @return TokenPair
	 */
	private function refresh( array $params, Client $client ): TokenPair {
		$scope = self::string( $params, 'scope' );

		if ( '' !== $scope ) {
			$scopes = Scopes::parse( $scope );

			if ( null === $scopes ) {
				$refusal = new OAuthError( 'invalid_scope', __( 'The scope names an unknown permission.', 'sitechorus' ) );
				throw $refusal;
			}
		}

		$pair = $this->issuer->refresh( self::string( $params, 'refresh_token' ), $client );

		if ( '' !== $scope && array() !== array_diff( (array) Scopes::parse( $scope ), $pair->scopes ) ) {
			$refusal = new OAuthError( 'invalid_scope', __( 'A refresh cannot add permissions. Log in again to ask for more.', 'sitechorus' ) );
			throw $refusal;
		}

		return $pair;
	}

	/**
	 * Run an endpoint and turn protocol errors into RFC error responses.
	 *
	 * @param callable(): WP_REST_Response $endpoint Endpoint.
	 * @return WP_REST_Response
	 */
	private function run( callable $endpoint ): WP_REST_Response {
		try {
			return $endpoint();
		} catch ( OAuthError $error ) {
			return $error->to_response();
		}
	}

	/**
	 * The client ID of the request when it names a known client, else empty,
	 * so made-up IDs never get rate-limit counters of their own.
	 *
	 * @param array<string,mixed> $params Parameters.
	 * @return string
	 */
	private function known_client_id( array $params ): string {
		$client = $this->clients->find( self::string( $params, 'client_id' ) );

		return null === $client ? '' : $client->id;
	}

	/**
	 * The client named in the request.
	 *
	 * @param array<string,mixed> $params Parameters.
	 * @return Client
	 * @throws OAuthError `invalid_client` when it is missing or unknown.
	 */
	private function require_client( array $params ): Client {
		$client = $this->clients->find( self::string( $params, 'client_id' ) );

		if ( null === $client ) {
			$refusal = new OAuthError( 'invalid_client', __( 'client_id is missing or unknown.', 'sitechorus' ), 401 );
			throw $refusal;
		}

		return $client;
	}

	/**
	 * Requested scopes; every scope when none are named.
	 *
	 * @param array<string,mixed> $params Parameters.
	 * @return list<string>
	 * @throws OAuthError `invalid_scope` for unknown scopes.
	 */
	private static function requested_scopes( array $params ): array {
		$scopes = Scopes::parse( self::string( $params, 'scope' ) );

		if ( null === $scopes ) {
			$refusal = new OAuthError( 'invalid_scope', __( 'The scope names an unknown permission. Use read, write, translate and manage.', 'sitechorus' ) );
			throw $refusal;
		}

		return array() === $scopes ? Scope::names() : $scopes;
	}

	/**
	 * Refuse requests over plain HTTP, except on development hosts.
	 *
	 * @throws OAuthError `invalid_request`.
	 */
	private static function require_secure(): void {
		if ( ! RequestOrigin::is_secure() ) {
			$refusal = new OAuthError( 'invalid_request', __( 'HTTPS is required. Use the https address of the site.', 'sitechorus' ) );
			throw $refusal;
		}
	}

	/**
	 * Request parameters from the body in an accepted encoding.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $json    Whether a JSON body is accepted.
	 * @param bool            $form    Whether a form-encoded body is accepted.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return array<string,mixed>
	 * @throws OAuthError `invalid_request` (`invalid_client_metadata` for registration) for another encoding.
	 */
	private static function params( WP_REST_Request $request, bool $json, bool $form ): array {
		$type = $request->get_content_type();
		$type = is_array( $type ) ? (string) $type['value'] : '';

		if ( $json && 'application/json' === $type ) {
			$params = $request->get_json_params();

			return is_array( $params ) ? $params : array();
		}

		if ( $form && 'application/x-www-form-urlencoded' === $type ) {
			return $request->get_body_params();
		}

		$refusal = new OAuthError(
			$form ? 'invalid_request' : 'invalid_client_metadata',
			$form && $json
				? __( 'Send the parameters form-encoded or as JSON.', 'sitechorus' )
				: ( $form ? __( 'Send the parameters form-encoded (application/x-www-form-urlencoded).', 'sitechorus' ) : __( 'Send the client metadata as JSON.', 'sitechorus' ) )
		);
		throw $refusal;
	}

	/**
	 * A string parameter, or an empty string.
	 *
	 * @param array<string,mixed> $params Parameters.
	 * @param string              $name   Name.
	 * @return string
	 */
	private static function string( array $params, string $name ): string {
		$value = $params[ $name ] ?? '';

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * A response that is never cached.
	 *
	 * @param array<string,mixed> $data   Data.
	 * @param int                 $status HTTP status.
	 * @return WP_REST_Response
	 */
	private static function no_store( array $data, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( array() === $data ? (object) array() : $data, $status );

		foreach ( self::NO_STORE_HEADERS as $name => $value ) {
			$response->header( $name, $value );
		}

		return $response;
	}
}
