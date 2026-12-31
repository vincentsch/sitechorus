<?php
/**
 * A connection.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Storage\OAuthTime;

/**
 * One login of a tool (one family of rotating tokens) or one personal access
 * token. People see and end connections; ending one removes its tokens.
 */
final class Connection {

	public const KIND_OAUTH    = 'oauth';
	public const KIND_PERSONAL = 'personal';

	/**
	 * Create a connection.
	 *
	 * @param int      $row_id               Row ID, for stable list order.
	 * @param string   $id                   Public ULID.
	 * @param string   $kind                 `oauth` or `personal`.
	 * @param int      $user_id              User the connection acts for.
	 * @param string   $client_id            Client ID, empty for personal access tokens.
	 * @param string   $name                 Device name or token name.
	 * @param string[] $scopes               Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param int      $created_at           Login or creation time.
	 * @param int|null $expires_at           Time after which no token of the connection is valid.
	 * @param int|null $last_used_at         Last use of one of its tokens.
	 * @param string   $last_used_ip         Address of the last use.
	 * @param string   $last_used_user_agent User agent of the last use.
	 */
	public function __construct(
		public readonly int $row_id,
		public readonly string $id,
		public readonly string $kind,
		public readonly int $user_id,
		public readonly string $client_id,
		public readonly string $name,
		public readonly array $scopes,
		public readonly int $created_at,
		public readonly ?int $expires_at,
		public readonly ?int $last_used_at,
		public readonly string $last_used_ip,
		public readonly string $last_used_user_agent
	) {
	}

	/**
	 * Whether this is a personal access token.
	 *
	 * @return bool
	 */
	public function is_personal(): bool {
		return self::KIND_PERSONAL === $this->kind;
	}

	/**
	 * The connection as the API returns it. Never contains a token.
	 *
	 * @param Client|null $client The connection's client.
	 * @return array<string,mixed>
	 */
	public function to_array( ?Client $client ): array {
		return array(
			'id'             => $this->id,
			'kind'           => $this->kind,
			'name'           => $this->name,
			'user_id'        => $this->user_id,
			'client'         => null === $client ? null : array(
				'id'   => $client->id,
				'name' => $client->name,
			),
			'scopes'         => $this->scopes,
			'created_at'     => OAuthTime::iso( $this->created_at ),
			'expires_at'     => OAuthTime::iso( $this->expires_at ),
			'last_used_at'   => OAuthTime::iso( $this->last_used_at ),
			'last_used_from' => null === $this->last_used_at ? null : array(
				'ip'         => $this->last_used_ip,
				'user_agent' => $this->last_used_user_agent,
			),
		);
	}
}
