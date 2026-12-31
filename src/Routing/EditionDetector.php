<?php
/**
 * Finds the edition of a request.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;

/**
 * Decides the request edition from the request alone, first match wins:
 *
 * 1. the request's host is an edition's domain;
 * 2. the first path segment after the home path is an edition's prefix
 *    (pretty permalinks only);
 * 3. the `edition` URL argument, or its alias `lang`, names an edition. Only
 *    when neither a domain nor a prefix matched, and never for core REST
 *    requests, whose lists are not filtered by URL arguments;
 * 4. the main edition.
 *
 * Whether the visitor may see a hidden edition is decided later, once the
 * user is known (`CurrentRequest`).
 */
final class EditionDetector {

	/**
	 * URL arguments that name an edition, in order.
	 */
	public const QUERY_ARGS = array( 'edition', 'lang' );

	/**
	 * Detect the edition of a request.
	 *
	 * @param EditionsDocument $document    Editions.
	 * @param string           $home        The site's home address, as stored.
	 * @param string           $host        The request's host, with or without a port.
	 * @param string           $request_uri The request's path and query string.
	 * @param array<mixed>     $query       The request's URL arguments.
	 * @param bool             $pretty      Whether the site uses pretty permalinks.
	 * @param string           $rest_prefix First path segment of core REST addresses.
	 * @return RequestEdition
	 */
	public static function detect( EditionsDocument $document, string $home, string $host, string $request_uri, array $query, bool $pretty, string $rest_prefix = 'wp-json' ): RequestEdition {
		$segments = self::segments( $home, $request_uri );
		$at_home  = array() === $segments;
		$host     = self::host_name( $host );

		if ( '' !== $host ) {
			foreach ( $document->all() as $edition ) {
				if ( EditionAddress::DOMAIN === $edition->address->mode && strtolower( (string) $edition->address->domain ) === $host ) {
					return new RequestEdition( $edition->id, RequestEdition::DOMAIN, $at_home );
				}
			}
		}

		$first = $segments[0] ?? '';

		if ( $pretty && '' !== $first ) {
			foreach ( $document->all() as $edition ) {
				if ( EditionAddress::PREFIX === $edition->address->mode && $edition->address->prefix === $first ) {
					return new RequestEdition( $edition->id, RequestEdition::PREFIX, ! isset( $segments[1] ) );
				}
			}
		}

		$is_rest = isset( $query['rest_route'] ) || ( '' !== $first && $first === $rest_prefix );

		if ( ! $is_rest ) {
			foreach ( self::QUERY_ARGS as $name ) {
				$value = $query[ $name ] ?? null;

				if ( is_string( $value ) && $document->has( $value ) ) {
					return new RequestEdition( $value, RequestEdition::QUERY, $at_home );
				}
			}
		}

		return new RequestEdition( $document->main()->id, RequestEdition::MAIN, $at_home );
	}

	/**
	 * Path segments of a request after the home path.
	 *
	 * @param string $home        Home address.
	 * @param string $request_uri Path and query string.
	 * @return list<string>
	 */
	public static function segments( string $home, string $request_uri ): array {
		$path      = trim( explode( '?', explode( '#', $request_uri, 2 )[0], 2 )[0], '/' );
		$home_path = trim( EditionUrls::path_of( $home ), '/' );

		if ( '' !== $home_path ) {
			if ( $path === $home_path ) {
				$path = '';
			} elseif ( str_starts_with( $path, $home_path . '/' ) ) {
				$path = substr( $path, strlen( $home_path ) + 1 );
			}
		}

		$path = trim( $path, '/' );

		return '' === $path ? array() : explode( '/', $path );
	}

	/**
	 * A host name in lowercase, without a port.
	 *
	 * @param string $host Host, possibly with a port.
	 * @return string
	 */
	private static function host_name( string $host ): string {
		$host = strtolower( trim( $host ) );

		if ( str_starts_with( $host, '[' ) ) {
			return $host;
		}

		return explode( ':', $host, 2 )[0];
	}
}
