<?php
/**
 * Where UnSpar is.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

/**
 * UnSpar's base address: `https://app.unspar.com`, or the constant
 * `SITECHORUS_UNSPAR_URL` (set in `wp-config.php` or a mu-plugin) for a
 * local UnSpar or the lab's fake. Any other address than the production
 * one counts as non-production: only there may the plugin's redirect
 * address be plain `http`.
 */
final class Address {

	public const PRODUCTION = 'https://app.unspar.com';

	/**
	 * Base address without a trailing slash.
	 *
	 * @var string
	 */
	public readonly string $base;

	/**
	 * Create the address.
	 *
	 * @param string|null $base Base address; the configured one when null.
	 */
	public function __construct( ?string $base = null ) {
		$this->base = rtrim( $base ?? self::configured(), '/' );
	}

	/**
	 * The configured base address.
	 *
	 * @return string
	 */
	public static function configured(): string {
		$configured = defined( 'SITECHORUS_UNSPAR_URL' ) ? constant( 'SITECHORUS_UNSPAR_URL' ) : null;

		return is_string( $configured ) && 1 === preg_match( '#^https?://[^/\s]+#', $configured ) ? $configured : self::PRODUCTION;
	}

	/**
	 * Whether this is the production UnSpar.
	 *
	 * @return bool
	 */
	public function is_production(): bool {
		return self::PRODUCTION === $this->base;
	}

	/**
	 * An address below the base.
	 *
	 * @param string $path Path starting with a slash.
	 * @return string
	 */
	public function url( string $path ): string {
		return $this->base . $path;
	}

	/**
	 * The API resource the tokens are for (`{base}/api/v1`).
	 *
	 * @return string
	 */
	public function resource(): string {
		return $this->base . '/api/v1';
	}

	/**
	 * An API address.
	 *
	 * @param string $path Path below `/api/v1`, starting with a slash.
	 * @return string
	 */
	public function api( string $path ): string {
		return $this->resource() . $path;
	}

	/**
	 * The host and port of the base, such as `app.unspar.com`.
	 *
	 * @return string
	 */
	public function host(): string {
		$host = (string) wp_parse_url( $this->base, PHP_URL_HOST );
		$port = wp_parse_url( $this->base, PHP_URL_PORT );

		return null === $port ? $host : $host . ':' . $port;
	}

	/**
	 * Whether an address lies on UnSpar's scheme and host (and port).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public function owns( string $url ): bool {
		return self::origin( $url ) === self::origin( $this->base );
	}

	/**
	 * Scheme, host and port of an address, lowercase.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function origin( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( (string) $parts['host'] ) . ':' . $port;
	}

	/**
	 * The host of an address and its port when that is not 80 or 443,
	 * lowercase, without trailing dots and without the scheme, such as
	 * `www.example.com` or `localhost:8080`: the way UnSpar compares a
	 * site's address with the host a connection was approved for
	 * (`ConnectedSiteUrl::matchesApprovedHost()`). Empty for an address
	 * without a host.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function authority( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}

		$host = rtrim( strtolower( (string) $parts['host'] ), '.' );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;

		return null === $port || 80 === $port || 443 === $port ? $host : $host . ':' . $port;
	}
}
