<?php
/**
 * The authorization code grant with PKCE.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Api\Scope;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Storage\OAuthTime;
use SiteChorus\Support\ServiceError;

/**
 * Authorization code with PKCE for apps with a browser: S256 only, codes
 * valid for 60 seconds and usable once, `state` passed back, loopback
 * redirects on any port and exact matches for other redirect URIs.
 */
final class AuthorizationCodes {

	/**
	 * Codes.
	 *
	 * @var OAuthCodesTable
	 */
	private OAuthCodesTable $codes;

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
	 * Create the grant.
	 *
	 * @param OAuthCodesTable|null $codes   Codes.
	 * @param Clients|null         $clients Clients.
	 * @param TokenIssuer|null     $issuer  Token issuer.
	 * @param Policy|null          $policy  Permission policy.
	 */
	public function __construct( ?OAuthCodesTable $codes = null, ?Clients $clients = null, ?TokenIssuer $issuer = null, ?Policy $policy = null ) {
		$this->codes   = $codes ?? new OAuthCodesTable();
		$this->clients = $clients ?? new Clients();
		$this->issuer  = $issuer ?? new TokenIssuer();
		$this->policy  = $policy ?? new Policy();
	}

	/**
	 * Check the parameters of a consent request.
	 *
	 * @param array<string,string> $params Query parameters.
	 * @return AuthorizationRequest
	 * @throws ServiceError|AuthorizationRedirect A ServiceError when the client or redirect URI is wrong (the screen shows it and never redirects); an AuthorizationRedirect when another parameter is wrong (the error goes back to the redirect URI).
	 */
	public function parse( array $params ): AuthorizationRequest {
		$client = $this->clients->find( $params['client_id'] ?? '' );

		if ( null === $client ) {
			$refusal = ServiceError::invalid( 'sitechorus_unknown_client', __( 'This tool is not known to the site. Ask its developer to register it, then try again.', 'sitechorus' ) );
			throw $refusal;
		}

		$redirect_uri = $params['redirect_uri'] ?? '';

		if ( ! $client->accepts_redirect( $redirect_uri ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_redirect', __( 'The tool asked to return to an address it has not registered, so the request was stopped.', 'sitechorus' ) );
			throw $refusal;
		}

		$request = new AuthorizationRequest( $client, $redirect_uri, array(), mb_substr( $params['state'] ?? '', 0, 500 ), $params['code_challenge'] ?? '' );

		if ( 'code' !== ( $params['response_type'] ?? '' ) ) {
			$redirect = new AuthorizationRedirect( $request->redirect( array( 'error' => 'unsupported_response_type' ) ) );
			throw $redirect;
		}

		if ( ! $client->allows_grant( Clients::GRANT_AUTHORIZATION_CODE ) ) {
			$redirect = new AuthorizationRedirect( $request->redirect( array( 'error' => 'unauthorized_client' ) ) );
			throw $redirect;
		}

		if ( Pkce::METHOD !== ( $params['code_challenge_method'] ?? '' ) || ! Pkce::is_valid_challenge( $request->code_challenge ) ) {
			$redirect = new AuthorizationRedirect(
				$request->redirect(
					array(
						'error'             => 'invalid_request',
						'error_description' => 'PKCE with code_challenge_method=S256 is required.',
					)
				)
			);
			throw $redirect;
		}

		$scopes = Scopes::parse( $params['scope'] ?? '' );

		if ( null === $scopes ) {
			$redirect = new AuthorizationRedirect( $request->redirect( array( 'error' => 'invalid_scope' ) ) );
			throw $redirect;
		}

		return new AuthorizationRequest( $client, $redirect_uri, array() === $scopes ? Scope::names() : $scopes, $request->state, $request->code_challenge );
	}

	/**
	 * Approve a request: issue a code and return the address to send the
	 * person back to.
	 *
	 * @param Actor                $actor   Person approving.
	 * @param AuthorizationRequest $request Checked request.
	 * @param string[]             $chosen  Scopes the person left selected.
	 * @phpstan-param list<string> $chosen
	 * @return string Redirect address with `code` and `state`.
	 * @throws ServiceError When the person may not connect tools or chose no scope.
	 */
	public function approve( Actor $actor, AuthorizationRequest $request, array $chosen ): string {
		$this->policy->require_connect_tools( $actor );

		$scopes = array_values( array_intersect( $request->scopes, Scopes::normalize( $chosen ), Scopes::grantable( $actor ) ) );

		if ( array() === $scopes ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_scope', __( 'Choose at least one thing the tool may do.', 'sitechorus' ) );
			throw $refusal;
		}

		$now  = time();
		$code = Secrets::generate();

		$this->codes->insert(
			Secrets::hash( $code ),
			array(
				'kind'               => PendingCode::KIND_AUTHORIZATION,
				'client_id'          => $request->client->id,
				'user_id'            => $actor->user_id,
				'scopes'             => Scopes::to_string( $request->scopes ),
				'granted_scopes'     => Scopes::to_string( $scopes ),
				'status'             => PendingCode::STATUS_APPROVED,
				'redirect_uri'       => $request->redirect_uri,
				'code_challenge'     => $request->code_challenge,
				'request_ip'         => RequestOrigin::ip(),
				'request_user_agent' => RequestOrigin::user_agent(),
				'created_at'         => OAuthTime::format( $now ),
				'expires_at'         => OAuthTime::format( $now + Lifetimes::AUTHORIZATION_CODE ),
			)
		);

		return $request->redirect( array( 'code' => $code ) );
	}

	/**
	 * The address to send the person back to after they denied.
	 *
	 * @param AuthorizationRequest $request Checked request.
	 * @return string
	 */
	public function deny( AuthorizationRequest $request ): string {
		return $request->redirect( array( 'error' => 'access_denied' ) );
	}

	/**
	 * Exchange a code for tokens. A code used twice also ends the connection
	 * its first use created.
	 *
	 * @param string $code          Authorization code.
	 * @param string $redirect_uri  Redirect URI, as sent to the consent screen.
	 * @param string $code_verifier PKCE verifier.
	 * @param Client $client        Client making the request.
	 * @return TokenPair
	 * @throws OAuthError `invalid_grant` or `invalid_request`.
	 */
	public function exchange( string $code, string $redirect_uri, string $code_verifier, Client $client ): TokenPair {
		if ( '' === $code_verifier ) {
			$refusal = new OAuthError( 'invalid_request', __( 'code_verifier is required.', 'sitechorus' ) );
			throw $refusal;
		}

		$stored  = '' === $code ? null : $this->codes->find( Secrets::hash( $code ), PendingCode::KIND_AUTHORIZATION );
		$invalid = new OAuthError( 'invalid_grant', __( 'The authorization code is not valid, has expired or was already used.', 'sitechorus' ) );

		if ( null === $stored || ! hash_equals( $stored->client_id, $client->id ) ) {
			throw $invalid;
		}

		if ( PendingCode::STATUS_USED === $stored->status ) {
			$this->end_first_use( $stored );
			throw $invalid;
		}

		if ( $stored->is_expired( time() ) || $stored->redirect_uri !== $redirect_uri || ! Pkce::verify( $code_verifier, $stored->code_challenge ) ) {
			throw $invalid;
		}

		if ( ! $this->codes->transition( $stored->row_id, PendingCode::STATUS_APPROVED, array( 'status' => PendingCode::STATUS_USED ) ) ) {
			throw $invalid;
		}

		$pair = $this->issuer->start_login( $stored->user_id, $client, $stored->granted_scopes, '' );

		$this->codes->transition(
			$stored->row_id,
			PendingCode::STATUS_USED,
			array(
				'status'        => PendingCode::STATUS_USED,
				'connection_id' => $pair->connection_id,
			)
		);

		return $pair;
	}

	/**
	 * End the connection a reused code created.
	 *
	 * @param PendingCode $stored Used code.
	 */
	private function end_first_use( PendingCode $stored ): void {
		if ( '' === $stored->connection_id ) {
			return;
		}

		$connection = ( new OAuthConnectionsTable() )->find( $stored->connection_id );

		if ( null !== $connection ) {
			$this->issuer->end(
				$connection,
				Actor::client( $connection->user_id, $connection->client_id, $connection->id ),
				'authorization_code_reused',
				/* translators: %s: Name of the tool. */
				sprintf( __( 'Ended the connection "%s" because its login code was used twice.', 'sitechorus' ), $connection->name )
			);
		}
	}
}
