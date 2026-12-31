<?php
/**
 * Request and response helpers for the API controllers.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Reads request bodies and builds list responses the same way everywhere.
 */
final class Payload {

	/**
	 * The JSON (or form) body without the `dry_run` flag.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return array<string,mixed>
	 */
	public static function body( WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		$body = array_filter( is_array( $json ) ? $json : $request->get_body_params(), 'is_string', ARRAY_FILTER_USE_KEY );

		unset( $body['dry_run'] );

		return $body;
	}

	/**
	 * A string query parameter, or an empty string.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return string
	 */
	public static function string( WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The page size, 50 unless the request names one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return int
	 */
	public static function limit( WP_REST_Request $request ): int {
		$limit = $request->get_param( 'limit' );

		return is_numeric( $limit ) ? max( 1, min( 200, (int) $limit ) ) : 50;
	}

	/**
	 * A response.
	 *
	 * @param array<string,mixed> $data   Data.
	 * @param int                 $status HTTP status.
	 * @return WP_REST_Response
	 */
	public static function respond( array $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * A list page: `{ "items": [...], "next_cursor": ... }`.
	 *
	 * @param list<array<string,mixed>> $items       Items.
	 * @param string|null               $next_cursor Cursor of the next page, null on the last.
	 * @return WP_REST_Response
	 */
	public static function page( array $items, ?string $next_cursor ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'items'       => $items,
				'next_cursor' => $next_cursor,
			),
			200
		);
	}
}
