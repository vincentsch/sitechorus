<?php
/**
 * Logs requests in with bearer tokens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Api\Authentication;
use SiteChorus\Api\Errors;
use SiteChorus\Api\RestApi;
use SiteChorus\Routing\RequestLocale;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Bearer tokens log a request in only for SiteChorus resource routes of
 * `sitechorus/v1`, just before WordPress dispatches the route. They are not
 * a general WordPress login: every other route, page and screen ignores
 * them. The OAuth protocol endpoints do their own client authentication.
 *
 * A request that asks for the user's language (`_locale=user`, as the
 * `sitechorus` CLI sends on every request) gets the token user's locale:
 * sentences, numbers and dates follow that person, not the site. WordPress
 * set the request's locale while it loaded, before the token was known, so
 * the login switches to the user's locale itself, just before it sets the
 * user. The order matters: for a JSON request with `_locale=user`,
 * WordPress's `determine_locale()` answers the current user's locale, so
 * once that user is set the locale switcher sees no change and keeps the
 * site's number format. `forget()` switches back.
 *
 * The login lasts for the token's own request. Any later request in the
 * same process, to whatever route, starts by forgetting it, so a route that
 * treats the current user as a WordPress login (the abilities and MCP
 * routes) never runs as the token's user. Only a request dispatched from
 * inside the token's own request, between `rest_request_before_callbacks`
 * and `rest_request_after_callbacks` (a nested `rest_do_request()`), keeps
 * it. An ability that a plugin runs while the login is current runs for
 * nobody (`Authentication::caller()`).
 *
 * A callback that throws ends the token's request without
 * `rest_request_after_callbacks`: WordPress catches nothing there and has no
 * hook for it. So the count of `enter()` and `leave()` alone is not
 * believed. A later request keeps the login only while the call that
 * dispatches the token's request is still on PHP's call stack
 * (`inside_token_request()`); a count left over from a request that failed
 * is forgotten with its login.
 */
final class BearerLogin {

	/**
	 * The request the token logged in.
	 *
	 * @var WP_REST_Request<array<string,mixed>>|null
	 */
	private static ?WP_REST_Request $token_request = null;

	/**
	 * How many times WordPress is inside the callbacks of the token's own
	 * request: more than 0 while a request dispatched from there runs, and
	 * also after a callback threw, which `inside_token_request()` tells
	 * apart.
	 *
	 * @var int
	 */
	private static int $inside = 0;

	/**
	 * User who was logged in before the token login, restored afterwards.
	 *
	 * @var int
	 */
	private static int $previous_user = 0;

	/**
	 * Whether the token login switched to the user's locale, switched back
	 * by `forget()`.
	 *
	 * @var bool
	 */
	private static bool $switched_locale = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'authenticate' ), 5, 3 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter' ), -1000, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave' ), 1000, 3 );
	}

	/**
	 * Note that WordPress runs the callbacks of the token's own request.
	 *
	 * @param mixed           $response Response so far.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed The response, unchanged.
	 */
	public static function enter( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		if ( $request === self::$token_request ) {
			++self::$inside;
		}

		return $response;
	}

	/**
	 * Note that the callbacks of the token's own request have finished.
	 *
	 * @param mixed           $response Response.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed The response, unchanged.
	 */
	public static function leave( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		if ( $request === self::$token_request && self::$inside > 0 ) {
			--self::$inside;
		}

		return $response;
	}

	/**
	 * Log the request in with its bearer token, or refuse an invalid one.
	 *
	 * @param mixed           $result  Response so far; null to dispatch.
	 * @param mixed           $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function authenticate( mixed $result, mixed $server, WP_REST_Request $request ): mixed {
		// A request dispatched from inside the token's own request keeps its login; a WordPress ability runs its route as the WordPress user, even when the outer request carries a token. The token's own request, dispatched once more after it failed, is on the stack itself: it logs in again, so its token is checked again.
		if ( ( $request !== self::$token_request && self::inside_token_request() ) || Authentication::is_wordpress_login_only() ) {
			return $result;
		}

		self::forget();
		$route = $request->get_route();

		if ( ! RestApi::is_own_route( $route ) || RestApi::is_protocol_route( $route ) ) {
			return $result;
		}

		$token = BearerToken::from_request( $request );

		if ( null === $token || null !== $result ) {
			return $result;
		}

		if ( ! RequestOrigin::is_secure() ) {
			return Errors::error( 'sitechorus_https_required', __( 'Tokens only work over HTTPS. Use the https address of the site.', 'sitechorus' ), 403 );
		}

		$login = ( new TokenIssuer() )->authenticate( $token );

		if ( null === $login ) {
			return self::invalid_token();
		}

		self::$previous_user = get_current_user_id();
		// Before the user is set: afterwards WordPress already reports the user's locale for this request, so the switch would change nothing.
		self::$switched_locale = RequestLocale::asks_user_locale() && switch_to_user_locale( $login->user_id );
		wp_set_current_user( $login->user_id );
		Authentication::use_token( $login );
		self::$token_request = $request;

		return $result;
	}

	/**
	 * Whether WordPress is running the callbacks of the token's own request
	 * right now, so the request that starts was dispatched from inside it.
	 *
	 * The count says so only while the token's request did not fail: a
	 * callback that throws skips `leave()`. PHP's call stack cannot be left
	 * behind that way, so the count is believed only while a method of the
	 * REST server that was called with the token's request is on it. That
	 * is read only for a request that starts while the count is above 0: one
	 * dispatched from inside the token's request, or the first one after it
	 * failed. Where the host turned `debug_backtrace()` off, and for a
	 * request dispatched from inside a Fiber, whose stack is its own, the
	 * answer is no: the login is forgotten, the safe side.
	 *
	 * @return bool
	 */
	private static function inside_token_request(): bool {
		if ( self::$inside < 1 || null === self::$token_request || ! function_exists( 'debug_backtrace' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Not for debugging: the call stack is the only thing that says whether the token's request still runs after a callback threw.
		foreach ( debug_backtrace( 0 ) as $frame ) {
			if ( isset( $frame['class'], $frame['args'] ) && is_a( $frame['class'], WP_REST_Server::class, true ) && in_array( self::$token_request, $frame['args'], true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Forget the token login of an earlier request in the same process,
	 * and switch back from the user's locale, so the next request starts
	 * from the site's.
	 */
	public static function forget(): void {
		self::$token_request = null;
		self::$inside        = 0;

		if ( null !== Authentication::token() ) {
			Authentication::use_token( null );
			wp_set_current_user( self::$previous_user );
			self::$previous_user = 0;
		}

		if ( self::$switched_locale ) {
			self::$switched_locale = false;
			restore_previous_locale();
		}
	}

	/**
	 * The error for a token that is not valid.
	 *
	 * @return WP_Error
	 */
	private static function invalid_token(): WP_Error {
		return Errors::error( 'sitechorus_invalid_token', __( 'The token is not valid. It may have expired or been disconnected. Log in again.', 'sitechorus' ), 401 );
	}
}
