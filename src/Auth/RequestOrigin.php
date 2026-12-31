<?php
/**
 * Where a request comes from.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * The address and user agent of the current request, and whether tokens
 * may travel over its connection: HTTPS, or a development host
 * (`localhost`, `127.0.0.1`, `*.test`, `*.local`).
 */
final class RequestOrigin {

	/**
	 * The client's IP address. Only `REMOTE_ADDR` is trusted; sites behind a
	 * proxy can pass the real address through the `sitechorus_client_ip` filter.
	 *
	 * @return string
	 */
	public static function ip(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$address = false === filter_var( $address, FILTER_VALIDATE_IP ) ? '' : $address;

		/**
		 * Filters the IP address SiteChorus records and rate-limits OAuth requests by.
		 *
		 * @param string $address `REMOTE_ADDR`, or empty when it is not an IP address.
		 */
		$filtered = apply_filters( 'sitechorus_client_ip', $address );

		return is_string( $filtered ) && false !== filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $address;
	}

	/**
	 * The client's user agent, shortened to 255 characters.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return mb_substr( $agent, 0, 255 );
	}

	/**
	 * Whether a host is a development host, where plain HTTP is accepted.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_development_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );

		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || str_ends_with( $host, '.test' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.localhost' );
	}

	/**
	 * Whether tokens and codes may be sent over the current connection.
	 *
	 * @return bool
	 */
	public static function is_secure(): bool {
		if ( is_ssl() ) {
			return true;
		}

		return self::is_development_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}
}
