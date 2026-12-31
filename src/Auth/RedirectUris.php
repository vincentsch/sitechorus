<?php
/**
 * Redirect URI rules.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Which redirect URIs clients may use: `https` addresses, and loopback
 * addresses on `http://127.0.0.1` or `http://[::1]` with any port. No
 * fragments, no user names or passwords.
 */
final class RedirectUris {

	/**
	 * Whether a redirect URI is allowed at all.
	 *
	 * @param string $uri Redirect URI.
	 * @return bool
	 */
	public static function is_allowed( string $uri ): bool {
		$parts = self::parse( $uri );

		if ( null === $parts || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		return 'https' === $parts['scheme'] || self::is_loopback( $uri );
	}

	/**
	 * Whether a redirect URI is a loopback address.
	 *
	 * @param string $uri Redirect URI.
	 * @return bool
	 */
	public static function is_loopback( string $uri ): bool {
		$parts = self::parse( $uri );

		return null !== $parts && 'http' === $parts['scheme'] && in_array( $parts['host'], array( '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * The URI with its port removed, for matching loopback redirects.
	 *
	 * @param string $uri Redirect URI.
	 * @return string
	 */
	public static function without_port( string $uri ): string {
		return (string) preg_replace( '#^(https?://(?:\[[^\]]+\]|[^/:?]+)):\d+#i', '$1', $uri );
	}

	/**
	 * Scheme, host and the other parts of a URI, null when it is not a full address.
	 *
	 * @param string $uri URI.
	 * @return array{scheme:string,host:string,port?:int,user?:string,pass?:string,path?:string,query?:string,fragment?:string}|null
	 */
	private static function parse( string $uri ): ?array {
		if ( '' === $uri || strlen( $uri ) > 2000 || 1 === preg_match( '/[\s\x00-\x1F\x7F]/', $uri ) ) {
			return null;
		}

		$parts = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, also used without WordPress.

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || '' === $parts['host'] ) {
			return null;
		}

		$parts['scheme'] = strtolower( $parts['scheme'] );
		$parts['host']   = strtolower( $parts['host'] );

		return $parts;
	}
}
