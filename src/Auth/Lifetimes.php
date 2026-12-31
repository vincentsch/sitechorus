<?php
/**
 * How long tokens and codes live.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Lifetimes and the refresh-token rules:
 *
 * - access tokens live one hour;
 * - refresh tokens rotate on every refresh and expire after 30 days unused,
 *   and at the latest 90 days after the login;
 * - a refresh token used again within 30 seconds of its rotation returns
 *   another new pair in the same connection (parallel calls of one tool);
 *   used again later, it revokes the whole connection;
 * - device codes live ten minutes and are polled every five seconds;
 *   authorization codes live 60 seconds;
 * - personal access tokens live up to one year.
 */
final class Lifetimes {

	public const ACCESS_TOKEN          = 3600;
	public const REFRESH_TOKEN_UNUSED  = 30 * 86400;
	public const LOGIN_MAX             = 90 * 86400;
	public const REFRESH_GRACE         = 30;
	public const DEVICE_CODE           = 600;
	public const DEVICE_INTERVAL       = 5;
	public const SLOW_DOWN_STEP        = 5;
	public const AUTHORIZATION_CODE    = 60;
	public const PERSONAL_MAX_DAYS     = 365;
	public const PERSONAL_DEFAULT_DAYS = 90;
	public const UNUSED_REGISTRATION   = 86400;

	public const REFRESH_ROTATE       = 'rotate';
	public const REFRESH_GRACE_REPEAT = 'grace';
	public const REFRESH_REUSED       = 'reused';

	/**
	 * End of a login: 90 days after it started.
	 *
	 * @param int $login_at Login time.
	 * @return int
	 */
	public static function login_end( int $login_at ): int {
		return $login_at + self::LOGIN_MAX;
	}

	/**
	 * Expiry of a new access token.
	 *
	 * @param int $now      Current time.
	 * @param int $login_at Login time.
	 * @return int
	 */
	public static function access_expiry( int $now, int $login_at ): int {
		return min( $now + self::ACCESS_TOKEN, self::login_end( $login_at ) );
	}

	/**
	 * Expiry of a new refresh token: 30 days from now, never after the
	 * login's end.
	 *
	 * @param int $now      Current time.
	 * @param int $login_at Login time.
	 * @return int
	 */
	public static function refresh_expiry( int $now, int $login_at ): int {
		return min( $now + self::REFRESH_TOKEN_UNUSED, self::login_end( $login_at ) );
	}

	/**
	 * What a refresh request with a valid refresh token does.
	 *
	 * @param int|null $rotated_at When the token was exchanged before, null if never.
	 * @param int      $now        Current time.
	 * @return string `rotate` (first use), `grace` (repeat within 30 seconds) or `reused` (revoke the connection).
	 */
	public static function refresh_use( ?int $rotated_at, int $now ): string {
		if ( null === $rotated_at ) {
			return self::REFRESH_ROTATE;
		}

		return $now - $rotated_at <= self::REFRESH_GRACE ? self::REFRESH_GRACE_REPEAT : self::REFRESH_REUSED;
	}

	/**
	 * Expiry of a personal access token.
	 *
	 * @param int $now  Current time.
	 * @param int $days Days the person picked, 1 to 365.
	 * @return int
	 */
	public static function personal_expiry( int $now, int $days ): int {
		return $now + max( 1, min( self::PERSONAL_MAX_DAYS, $days ) ) * 86400;
	}
}
