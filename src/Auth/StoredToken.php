<?php
/**
 * A stored token.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * What the server knows about a token: never the token itself, only its
 * hash, its connection, user, client, scopes and times.
 */
final class StoredToken {

	public const KIND_ACCESS   = 'access';
	public const KIND_REFRESH  = 'refresh';
	public const KIND_PERSONAL = 'personal';

	/**
	 * Create a record.
	 *
	 * @param int      $row_id        Row ID.
	 * @param string   $kind          `access`, `refresh` or `personal`.
	 * @param string   $connection_id Connection ULID.
	 * @param int      $user_id       User ID.
	 * @param string   $client_id     Client ID, empty for personal access tokens.
	 * @param string[] $scopes        Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $created_at    Creation time.
	 * @param int      $expires_at    Expiry.
	 * @param int|null $rotated_at    When a refresh token was exchanged, null before.
	 * @param int|null $last_used_at  Last use.
	 * @param string   $last_used_ip  Address of the last use.
	 * @param string   $last_used_user_agent User agent of the last use.
	 */
	public function __construct(
		public readonly int $row_id,
		public readonly string $kind,
		public readonly string $connection_id,
		public readonly int $user_id,
		public readonly string $client_id,
		public readonly array $scopes,
		public readonly int $created_at,
		public readonly int $expires_at,
		public readonly ?int $rotated_at,
		public readonly ?int $last_used_at,
		public readonly string $last_used_ip,
		public readonly string $last_used_user_agent
	) {
	}

	/**
	 * Whether the token has expired.
	 *
	 * @param int $now Current time.
	 * @return bool
	 */
	public function is_expired( int $now ): bool {
		return $now >= $this->expires_at;
	}
}
