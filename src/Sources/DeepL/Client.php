<?php
/**
 * Every call to DeepL's API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

use SiteChorus\Auth\RedirectUris;
use WP_Error;

/**
 * The one transport to DeepL: `wp_remote_request()` with JSON bodies, a
 * 30-second timeout, the user agent `SiteChorus/{version}; {home host}` and
 * DeepL's header authentication (`Authorization: DeepL-Auth-Key …`). Keys
 * that end in `:fx` are Free keys and go to `https://api-free.deepl.com`,
 * every other key to `https://api.deepl.com`. The constant
 * `SITECHORUS_DEEPL_URL` (in `wp-config.php` or a mu-plugin) overrides the
 * base for both, for the lab's fake DeepL and for local testing: any
 * `https` address, and `http` only on this computer (`base_with()`). Tests
 * answer through `pre_http_request`; there is no second HTTP path.
 *
 * It answers with the status, the decoded JSON body (null when the body is
 * not JSON) and the one header anything needs, `retry-after`, when DeepL
 * sent it, or with the `WP_Error` of a request that got no answer. What a
 * status means is the caller's business.
 *
 * @phpstan-type Response array{status:int,data:mixed,headers:array<string,string>}
 */
final class Client {

	public const FREE_URL = 'https://api-free.deepl.com';
	public const PAID_URL = 'https://api.deepl.com';

	/**
	 * Seconds a call may take.
	 */
	public const TIMEOUT = 30;

	/**
	 * The base address for a key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function base_for( string $key ): string {
		return self::base_with( $key, defined( 'SITECHORUS_DEEPL_URL' ) ? constant( 'SITECHORUS_DEEPL_URL' ) : null );
	}

	/**
	 * The base address for a key with an override as `SITECHORUS_DEEPL_URL`
	 * gives it: any `https` address, and an `http` one only on this
	 * computer (a loopback address as `RedirectUris::is_loopback()` decides
	 * it, or `localhost`), as a lab's fake DeepL has it. Any other override
	 * is ignored, so a mistake in `wp-config.php` never sends the key in
	 * clear text: DeepL's own `https` host takes the call instead.
	 *
	 * @param string $key        Key.
	 * @param mixed  $configured The override, null for none.
	 * @return string
	 */
	public static function base_with( string $key, mixed $configured ): string {
		if ( is_string( $configured ) && self::accepts_override( $configured ) ) {
			return rtrim( $configured, '/' );
		}

		return Account::is_free_key( $key ) ? self::FREE_URL : self::PAID_URL;
	}

	/**
	 * Whether an address may stand in for DeepL's: `https` anywhere, `http`
	 * only on this computer.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	private static function accepts_override( string $url ): bool {
		if ( 1 !== preg_match( '#^https?://[^/\s]+#i', $url ) ) {
			return false;
		}

		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, also used without WordPress.
		$host   = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, also used without WordPress.

		return 'https' === $scheme || ( 'http' === $scheme && ( RedirectUris::is_loopback( $url ) || 'localhost' === $host ) );
	}

	/**
	 * Call DeepL.
	 *
	 * @param string                   $key    Key.
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path such as `/v2/usage`.
	 * @param array<string,mixed>|null $body   JSON body, or null for none.
	 * @param array<string,string>     $query  Query parameters.
	 * @return Response|WP_Error
	 */
	public function request( string $key, string $method, string $path, ?array $body = null, array $query = array() ): array|WP_Error {
		$url     = self::base_for( $key ) . $path . ( array() === $query ? '' : '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
		$headers = array(
			'Authorization' => 'DeepL-Auth-Key ' . $key,
			'Accept'        => 'application/json',
			'User-Agent'    => self::user_agent(),
		);
		$args    = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = self::encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		$raw   = (string) wp_remote_retrieve_body( $response );
		$after = wp_remote_retrieve_header( $response, 'retry-after' );

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'data'    => '' === $raw ? null : json_decode( $raw, true ),
			'headers' => is_string( $after ) && '' !== $after ? array( 'retry-after' => $after ) : array(),
		);
	}

	/**
	 * Whether a request without an answer may have reached DeepL: false
	 * only when it surely never left (the name did not resolve, or the
	 * connection was refused or never made), so a translation call that
	 * timed out or broke later counts as maybe made.
	 *
	 * @param WP_Error $error The error of the request.
	 * @return bool
	 */
	public static function may_have_arrived( WP_Error $error ): bool {
		$message = strtolower( $error->get_error_message() );

		foreach ( array( 'curl error 6:', 'curl error 7:', 'curl error 35:', 'curl error 60:', 'could not resolve', 'failed to connect', 'connection refused', 'resolving timed out', 'connection timed out after', 'ssl connect error' ) as $before_sending ) {
			if ( str_contains( $message, $before_sending ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * `SiteChorus/{version}; {home host}`.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'SiteChorus/' . ( defined( 'SITECHORUS_VERSION' ) ? (string) SITECHORUS_VERSION : '0' ) . '; ' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * JSON as DeepL takes it.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	public static function encode( mixed $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
