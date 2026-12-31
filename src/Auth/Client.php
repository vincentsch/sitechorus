<?php
/**
 * An OAuth client.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * A public client: one of the built-in tools, or a tool that registered
 * itself. Public clients have no secret; they identify themselves with
 * their ID and prove the code flow with PKCE.
 */
final class Client {

	/**
	 * Create a client.
	 *
	 * @param string   $id                    Client ID.
	 * @param string   $name                  Name shown to people.
	 * @param bool     $builtin               Whether the client is built in and cannot be removed.
	 * @param string[] $redirect_uris         Registered redirect URIs.
	 * @phpstan-param list<string> $redirect_uris
	 * @param string[] $grant_types           Grant types the client may use.
	 * @phpstan-param list<string> $grant_types
	 * @param int      $created_at            Registration time, 0 for built-in clients.
	 * @param int|null $first_login_at        First completed login, null before.
	 * @param string   $registered_ip         Address the registration came from.
	 * @param string   $registered_user_agent User agent of the registration.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly bool $builtin,
		public readonly array $redirect_uris,
		public readonly array $grant_types,
		public readonly int $created_at = 0,
		public readonly ?int $first_login_at = null,
		public readonly string $registered_ip = '',
		public readonly string $registered_user_agent = ''
	) {
	}

	/**
	 * Whether the client may use a grant type.
	 *
	 * @param string $grant_type Grant type.
	 * @return bool
	 */
	public function allows_grant( string $grant_type ): bool {
		if ( 'refresh_token' === $grant_type ) {
			return true;
		}

		return in_array( $grant_type, $this->grant_types, true );
	}

	/**
	 * Whether a redirect URI is one of the client's. Loopback redirect URIs
	 * match on any port; every other URI must match exactly. Built-in
	 * clients may use any loopback redirect.
	 *
	 * @param string $uri Redirect URI from the request.
	 * @return bool
	 */
	public function accepts_redirect( string $uri ): bool {
		if ( ! RedirectUris::is_allowed( $uri ) ) {
			return false;
		}

		if ( $this->builtin ) {
			return RedirectUris::is_loopback( $uri );
		}

		foreach ( $this->redirect_uris as $registered ) {
			if ( $registered === $uri || ( RedirectUris::is_loopback( $uri ) && RedirectUris::without_port( $registered ) === RedirectUris::without_port( $uri ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The client as the API returns it.
	 *
	 * @param int $connections Number of active connections.
	 * @return array<string,mixed>
	 */
	public function to_array( int $connections = 0 ): array {
		return array(
			'id'             => $this->id,
			'name'           => $this->name,
			'builtin'        => $this->builtin,
			'redirect_uris'  => $this->redirect_uris,
			'grant_types'    => $this->grant_types,
			'created_at'     => $this->builtin ? null : gmdate( 'Y-m-d\TH:i:s\Z', $this->created_at ),
			'first_login_at' => null === $this->first_login_at ? null : gmdate( 'Y-m-d\TH:i:s\Z', $this->first_login_at ),
			'connections'    => $connections,
		);
	}
}
