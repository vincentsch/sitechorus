<?php
/**
 * Who calls the API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Security\Actor;

/**
 * The login behind an API request: the user, how they logged in, and the
 * scopes they hold. A WordPress login holds every scope; a token login holds
 * the scopes granted to its connection.
 */
final class Caller {

	public const METHOD_NONE                 = '';
	public const METHOD_COOKIE               = 'cookie';
	public const METHOD_APPLICATION_PASSWORD = 'application_password';
	public const METHOD_WORDPRESS            = 'wordpress';
	public const METHOD_TOKEN                = 'token';

	/**
	 * Create a caller.
	 *
	 * @param int           $user_id    WordPress user ID, 0 when not logged in.
	 * @param string        $method     How the caller logged in.
	 * @param string[]|null $scopes     Granted scopes, null for every scope.
	 * @phpstan-param list<string>|null $scopes
	 * @param string        $client     Client ID for token logins.
	 * @param string        $connection Connection ID for token logins.
	 * @param int|null      $expires_at When the token expires, null for other logins.
	 */
	private function __construct(
		public readonly int $user_id,
		public readonly string $method,
		private readonly ?array $scopes,
		public readonly string $client = '',
		public readonly string $connection = '',
		public readonly ?int $expires_at = null
	) {
	}

	/**
	 * Nobody is logged in.
	 *
	 * @return self
	 */
	public static function anonymous(): self {
		return new self( 0, self::METHOD_NONE, array() );
	}

	/**
	 * A WordPress login: every scope, bounded by the user's capabilities.
	 *
	 * @param int    $user_id User ID.
	 * @param string $method  `cookie`, `application_password` or `wordpress` for another WordPress login.
	 * @return self
	 */
	public static function wordpress_login( int $user_id, string $method ): self {
		return new self( $user_id, $method, null );
	}

	/**
	 * A token login through a connected tool, holding only the granted scopes.
	 *
	 * @param int      $user_id    User ID.
	 * @param string[] $scopes     Granted scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $client     Client ID, empty for personal access tokens.
	 * @param string   $connection Connection ID.
	 * @param int|null $expires_at When the token expires.
	 * @return self
	 */
	public static function token( int $user_id, array $scopes, string $client, string $connection, ?int $expires_at = null ): self {
		return new self( $user_id, self::METHOD_TOKEN, array_values( array_intersect( Scope::names(), $scopes ) ), $client, $connection, $expires_at );
	}

	/**
	 * Whether the caller logged in with a token.
	 *
	 * @return bool
	 */
	public function is_token(): bool {
		return self::METHOD_TOKEN === $this->method;
	}

	/**
	 * Scopes of a token login, null for a WordPress login that holds every scope.
	 *
	 * @return list<string>|null
	 */
	public function token_scopes(): ?array {
		return $this->is_token() ? $this->scopes() : null;
	}

	/**
	 * Whether someone is logged in.
	 *
	 * @return bool
	 */
	public function is_logged_in(): bool {
		return $this->user_id > 0;
	}

	/**
	 * Whether the caller holds a scope.
	 *
	 * @param Scope $scope Scope.
	 * @return bool
	 */
	public function has_scope( Scope $scope ): bool {
		if ( ! $this->is_logged_in() ) {
			return false;
		}

		return null === $this->scopes || in_array( $scope->value, $this->scopes, true );
	}

	/**
	 * Scopes the caller holds.
	 *
	 * @return list<string>
	 */
	public function scopes(): array {
		if ( ! $this->is_logged_in() ) {
			return array();
		}

		return $this->scopes ?? Scope::names();
	}

	/**
	 * The actor the services check and the activity log records.
	 *
	 * @return Actor
	 */
	public function actor(): Actor {
		if ( '' !== $this->client || '' !== $this->connection ) {
			return Actor::client( $this->user_id, $this->client, $this->connection );
		}

		// A cookie login is the person in their browser: the admin screens and the Translate dialog.
		return Actor::user( $this->user_id, self::METHOD_COOKIE === $this->method ? Actor::CHANNEL_ADMIN : Actor::CHANNEL_API );
	}

	/**
	 * Owner of idempotency keys: the user, and the connection for token logins,
	 * so two callers never see each other's results.
	 *
	 * @return string
	 */
	public function idempotency_owner(): string {
		$owner = 'user:' . $this->user_id;

		return '' === $this->connection ? $owner : $owner . ':connection:' . $this->connection;
	}
}
