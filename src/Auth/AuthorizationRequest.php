<?php
/**
 * A request to the consent screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * A checked authorization request of the code flow with PKCE.
 */
final class AuthorizationRequest {

	/**
	 * Create a request.
	 *
	 * @param Client   $client         Client.
	 * @param string   $redirect_uri   Redirect URI, already checked against the client.
	 * @param string[] $scopes         Requested scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $state          Value passed back unchanged.
	 * @param string   $code_challenge S256 challenge.
	 */
	public function __construct(
		public readonly Client $client,
		public readonly string $redirect_uri,
		public readonly array $scopes,
		public readonly string $state,
		public readonly string $code_challenge
	) {
	}

	/**
	 * The redirect URI with parameters added.
	 *
	 * @param array<string,string> $params Parameters.
	 * @return string
	 */
	public function redirect( array $params ): string {
		if ( '' !== $this->state ) {
			$params['state'] = $this->state;
		}

		$separator = str_contains( $this->redirect_uri, '?' ) ? '&' : '?';

		return $this->redirect_uri . $separator . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}
}
