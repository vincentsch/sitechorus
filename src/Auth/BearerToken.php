<?php
/**
 * Reads the bearer token of a request.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use WP_REST_Request;

/**
 * Finds `Authorization: Bearer ...` wherever the web server put it:
 * WordPress's parsed headers, `HTTP_AUTHORIZATION`,
 * `REDIRECT_HTTP_AUTHORIZATION`, `getallheaders()`, and the fallback header
 * `X-SiteChorus-Authorization` for hosts that strip `Authorization`.
 */
final class BearerToken {

	public const FALLBACK_HEADER = 'X-SiteChorus-Authorization';

	/**
	 * The bearer token of a request, null when it sends none.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return string|null
	 */
	public static function from_request( WP_REST_Request $request ): ?string {
		$values = self::authorization_values( $request );

		$fallback = $request->get_header( 'x_sitechorus_authorization' );
		if ( is_string( $fallback ) && '' !== $fallback ) {
			$values[] = $fallback;
		}

		foreach ( $values as $value ) {
			if ( 1 === preg_match( '/^Bearer\s+(\S+)\s*$/i', trim( $value ), $match ) ) {
				return $match[1];
			}
		}

		return null;
	}

	/**
	 * Whether the request's `Authorization` header reached WordPress.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return bool
	 */
	public static function authorization_arrived( WP_REST_Request $request ): bool {
		return array() !== self::authorization_values( $request );
	}

	/**
	 * Every `Authorization` value the request carries.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return list<string>
	 */
	private static function authorization_values( WP_REST_Request $request ): array {
		$values = array();
		$header = $request->get_header( 'authorization' );

		if ( is_string( $header ) && '' !== $header ) {
			$values[] = $header;
		}

		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) && '' !== $_SERVER[ $key ] ) {
				$values[] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) && is_string( $value ) && '' !== $value ) {
					$values[] = sanitize_text_field( $value );
				}
			}
		}

		return array_values( array_unique( $values ) );
	}
}
