<?php
/**
 * Blocks and records outgoing HTTP requests during tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use WP_Error;

/**
 * Every request made through the WordPress HTTP API is blocked and its URL recorded.
 */
final class HttpRecorder {

	/**
	 * URLs requested since the last reset.
	 *
	 * @var list<string>
	 */
	private static array $urls = array();

	/**
	 * The pre_http_request filter.
	 *
	 * @param mixed  $response Response so far.
	 * @param mixed  $args     Request arguments.
	 * @param string $url      Request URL.
	 * @return WP_Error
	 */
	public static function block_and_record( $response, $args, $url ): WP_Error {
		self::$urls[] = (string) $url;

		return new WP_Error( 'sitechorus_tests_http_blocked', 'Tests may not make HTTP requests.' );
	}

	/**
	 * Forget recorded requests.
	 */
	public static function reset(): void {
		self::$urls = array();
	}

	/**
	 * URLs requested since the last reset.
	 *
	 * @return list<string>
	 */
	public static function urls(): array {
		return self::$urls;
	}
}
