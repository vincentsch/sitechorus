<?php
/**
 * A request authenticated with a token.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Who a valid access token or personal access token acts for, and what it
 * may do.
 */
final class TokenLogin {

	/**
	 * Create a login.
	 *
	 * @param int      $user_id       User ID.
	 * @param string[] $scopes        Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $client_id     Client ID, empty for personal access tokens.
	 * @param string   $connection_id Connection ULID.
	 * @param int      $expires_at    Expiry of the token.
	 * @param string   $kind          `access` or `personal`.
	 */
	public function __construct(
		public readonly int $user_id,
		public readonly array $scopes,
		public readonly string $client_id,
		public readonly string $connection_id,
		public readonly int $expires_at,
		public readonly string $kind
	) {
	}
}
