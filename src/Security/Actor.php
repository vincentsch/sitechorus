<?php
/**
 * Who performs an action.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

/**
 * The person or process behind a service call. Every service checks the
 * actor against the permission policy, and the activity log records it.
 *
 * A trusted actor skips the permission checks: WP-CLI without `--user`
 * (the person at the server's command line is trusted, as with every other
 * WP-CLI command) and SiteChorus's own background work.
 */
final class Actor {

	public const CHANNEL_ADMIN  = 'admin';
	public const CHANNEL_CLI    = 'cli';
	public const CHANNEL_API    = 'api';
	public const CHANNEL_SYSTEM = 'system';

	/**
	 * An automatic run: a run SiteChorus started by itself, for the person
	 * who turned the feature on, after an original changed (an automatic
	 * update) or a page or post was published (an automatic translation).
	 */
	public const CHANNEL_AUTOMATIC = 'automatic';

	/**
	 * Create an actor.
	 *
	 * @param int    $user_id    WordPress user ID, 0 for none.
	 * @param bool   $trusted    Whether permission checks are skipped.
	 * @param string $channel    Where the action came from: admin, cli, api, system or automatic.
	 * @param string $client     Client that acted for the user, filled in for tokens.
	 * @param string $connection Connection (token family) ID, filled in for tokens.
	 */
	private function __construct(
		public readonly int $user_id,
		public readonly bool $trusted,
		public readonly string $channel,
		public readonly string $client = '',
		public readonly string $connection = ''
	) {
	}

	/**
	 * A WordPress user. Every permission check applies.
	 *
	 * @param int    $user_id User ID.
	 * @param string $channel Where the action came from.
	 * @return self
	 */
	public static function user( int $user_id, string $channel = self::CHANNEL_ADMIN ): self {
		return new self( $user_id, false, $channel );
	}

	/**
	 * A user acting through a client, such as a tool holding a token.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $client     Client ID.
	 * @param string $connection Connection ID.
	 * @return self
	 */
	public static function client( int $user_id, string $client, string $connection = '' ): self {
		return new self( $user_id, false, self::CHANNEL_API, $client, $connection );
	}

	/**
	 * The current WordPress user.
	 *
	 * @param string $channel Where the action came from.
	 * @return self
	 */
	public static function current( string $channel = self::CHANNEL_ADMIN ): self {
		return self::user( get_current_user_id(), $channel );
	}

	/**
	 * WP-CLI: the user named with `--user`, or the trusted command line.
	 *
	 * @return self
	 */
	public static function command_line(): self {
		$user_id = get_current_user_id();

		return $user_id > 0 ? self::user( $user_id, self::CHANNEL_CLI ) : new self( 0, true, self::CHANNEL_CLI );
	}

	/**
	 * The person who started a translation run, for the runner that works in
	 * the background on their behalf. Every permission check applies again.
	 * Only a run started on the trusted command line (WP-CLI without
	 * `--user`) runs as the trusted command line.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $channel    Where the run was started from.
	 * @param string $client     Client of a token login.
	 * @param string $connection Connection of a token login.
	 * @return self
	 */
	public static function initiator( int $user_id, string $channel, string $client = '', string $connection = '' ): self {
		if ( 0 === $user_id && self::CHANNEL_CLI === $channel ) {
			return new self( 0, true, self::CHANNEL_CLI );
		}

		return new self( $user_id, false, $channel, $client, $connection );
	}

	/**
	 * The person an automatic run runs for: an automatic update, or an
	 * automatic translation of new pages and posts. Every permission check
	 * applies, as for any run.
	 *
	 * @param int $user_id User who turned the automatic feature on.
	 * @return self
	 */
	public static function automatic( int $user_id ): self {
		return new self( $user_id, false, self::CHANNEL_AUTOMATIC );
	}

	/**
	 * SiteChorus itself, for background work and cleanup WordPress triggers.
	 *
	 * @return self
	 */
	public static function system(): self {
		return new self( 0, true, self::CHANNEL_SYSTEM );
	}

	/**
	 * Whether the actor has a capability, optionally on an object.
	 *
	 * @param string $capability Capability or meta capability.
	 * @param mixed  ...$args    Object ID for meta capabilities.
	 * @return bool
	 */
	public function can( string $capability, mixed ...$args ): bool {
		if ( $this->trusted ) {
			return true;
		}

		return $this->user_id > 0 && user_can( $this->user_id, $capability, ...$args );
	}
}
