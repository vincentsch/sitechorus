<?php
/**
 * Redirects from earlier edition addresses.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;

/**
 * When an edition's prefix or domain changes, the previous one is kept on
 * the edition (`previous_addresses`). A front-end request under a previous
 * prefix that WordPress cannot serve otherwise (a 404), or any request on a
 * previous domain that still reaches the site, gets a 301 to the same path
 * at the edition's current address. Never for previews, and never to a
 * hidden edition for visitors who may not see it.
 */
final class OldAddresses {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'template_redirect', array( self::class, 'redirect' ), 0, 0 );
	}

	/**
	 * Redirect a request at a previous address.
	 */
	public static function redirect(): void {
		if ( ! RequestContext::is_front() || is_preview() || ! Router::is_read_request() ) {
			return;
		}

		$target = self::target(
			isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '',
			isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/',
			is_404()
		);

		if ( null !== $target ) {
			Router::redirect( $target, 301 );
		}
	}

	/**
	 * Where a request at a previous address goes, or null.
	 *
	 * @param string $host        Request host.
	 * @param string $request_uri Request path and query string.
	 * @param bool   $not_found   Whether WordPress found nothing at the address.
	 * @return string|null
	 */
	public static function target( string $host, string $request_uri, bool $not_found ): ?string {
		$urls    = EditionUrls::current();
		$request = CurrentRequest::request();

		if ( $request->matched_address() ) {
			return null;
		}

		$host      = strtolower( explode( ':', $host, 2 )[0] );
		$site_host = strtolower( (string) wp_parse_url( $urls->site_home(), PHP_URL_HOST ) );
		$parts     = explode( '?', $request_uri, 2 );
		$query     = isset( $parts[1] ) ? '?' . $parts[1] : '';
		$segments  = EditionDetector::segments( $urls->site_home(), $parts[0] );
		$trailing  = str_ends_with( $parts[0], '/' ) && array() !== $segments ? '/' : '';

		foreach ( $urls->document()->all() as $edition ) {
			foreach ( $edition->previous_addresses as $previous ) {
				$path = null;

				if ( EditionAddress::DOMAIN === $previous['mode'] && '' !== $host && $host !== $site_host && ( $previous['domain'] ?? '' ) === $host ) {
					$path = implode( '/', $segments );
				} elseif ( EditionAddress::PREFIX === $previous['mode'] && $not_found && $urls->is_pretty() && ( $segments[0] ?? '' ) === ( $previous['prefix'] ?? '' ) ) {
					$path = implode( '/', array_slice( $segments, 1 ) );
				}

				if ( null === $path || self::is_hidden_from_user( $edition ) ) {
					continue;
				}

				return $urls->home( $edition, '' === $path ? '/' : $path . $trailing ) . $query;
			}
		}

		return null;
	}

	/**
	 * Whether an edition is hidden and the current user may not see it.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	private static function is_hidden_from_user( Edition $edition ): bool {
		return ! $edition->is_live() && ! EditionUrls::current()->document()->is_main( $edition->id ) && ! RequestContext::can_see_hidden();
	}
}
