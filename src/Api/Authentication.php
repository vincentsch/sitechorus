<?php
/**
 * Finds the caller of an API request.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\RequestOrigin;
use SiteChorus\Auth\TokenLogin;

/**
 * Turns the request's login into a caller: a bearer token (OAuth access
 * token or personal access token), or WordPress's own login (a cookie with a
 * REST nonce, or an application password). The scope and permission checks
 * are the same for every kind of login.
 */
final class Authentication {

	/**
	 * Token login of the current request, set by the bearer login.
	 *
	 * @var TokenLogin|null
	 */
	private static ?TokenLogin $token = null;

	/**
	 * Whether requests are dispatched for a WordPress ability right now.
	 *
	 * @var bool
	 */
	private static bool $wordpress_login_only = false;

	/**
	 * Dispatch as the WordPress user who is logged in, never with a token:
	 * a WordPress ability runs its route this way, so the person its
	 * permission check saw is the person the route serves, with the
	 * channel `api`, whatever the outer request carries. A token's login is
	 * not a WordPress login: while one is current (a plugin runs an ability
	 * during or after the token's request), the ability runs for nobody.
	 *
	 * @template T
	 * @param callable(): T $dispatch Dispatch.
	 * @return T
	 */
	public static function as_wordpress_login( callable $dispatch ): mixed {
		$previous                   = self::$wordpress_login_only;
		self::$wordpress_login_only = true;

		try {
			return $dispatch();
		} finally {
			self::$wordpress_login_only = $previous;
		}
	}

	/**
	 * Whether requests are dispatched as the WordPress user only, for an ability.
	 *
	 * @return bool
	 */
	public static function is_wordpress_login_only(): bool {
		return self::$wordpress_login_only;
	}

	/**
	 * Remember the token login of the current request, or forget it.
	 *
	 * @param TokenLogin|null $login Token login.
	 */
	public static function use_token( ?TokenLogin $login ): void {
		self::$token = $login;
	}

	/**
	 * Token login of the current request.
	 *
	 * @return TokenLogin|null
	 */
	public static function token(): ?TokenLogin {
		return self::$token;
	}

	/**
	 * The caller of the current request.
	 *
	 * @return Caller
	 */
	public static function caller(): Caller {
		$user_id = get_current_user_id();
		$token   = null !== self::$token && self::$token->user_id === $user_id ? self::$token : null;

		// An ability never runs as a token's login, which may be limited to reading.
		if ( $user_id <= 0 || ( self::$wordpress_login_only && null !== $token ) ) {
			return Caller::anonymous();
		}

		if ( self::$wordpress_login_only ) {
			return Caller::wordpress_login( $user_id, Caller::METHOD_WORDPRESS );
		}

		if ( null !== $token ) {
			return Caller::token( $user_id, $token->scopes, $token->client_id, $token->connection_id, $token->expires_at );
		}

		if ( null !== rest_get_authenticated_app_password() ) {
			return Caller::wordpress_login( $user_id, Caller::METHOD_APPLICATION_PASSWORD );
		}

		// WordPress sets this when the request's login came from a cookie with a valid REST nonce.
		$cookie = $GLOBALS['wp_rest_auth_cookie'] ?? null;

		return Caller::wordpress_login( $user_id, true === $cookie ? Caller::METHOD_COOKIE : Caller::METHOD_WORDPRESS );
	}

	/**
	 * Login methods the site accepts on the API. Tokens need HTTPS, except on
	 * development hosts.
	 *
	 * @return list<string>
	 */
	public static function methods(): array {
		$methods = RequestOrigin::is_secure() ? array( Caller::METHOD_TOKEN, Caller::METHOD_COOKIE ) : array( Caller::METHOD_COOKIE );

		if ( wp_is_application_passwords_available() ) {
			$methods[] = Caller::METHOD_APPLICATION_PASSWORD;
		}

		return $methods;
	}
}
