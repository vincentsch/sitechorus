<?php
/**
 * A new access and refresh token.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Tokens issued by the token endpoint. They exist in plain text only in the
 * one response that hands them out.
 */
final class TokenPair {

	/**
	 * Create a pair.
	 *
	 * @param string   $access_token  Access token.
	 * @param string   $refresh_token Refresh token.
	 * @param int      $expires_in    Seconds the access token is valid.
	 * @param string[] $scopes        Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $connection_id Connection ULID.
	 */
	public function __construct(
		public readonly string $access_token,
		public readonly string $refresh_token,
		public readonly int $expires_in,
		public readonly array $scopes,
		public readonly string $connection_id
	) {
	}
}
