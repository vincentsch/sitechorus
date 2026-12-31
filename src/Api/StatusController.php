<?php
/**
 * `GET /status`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\SiteStatus;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Where the site stands, from the same service as the Overview and
 * `wp sitechorus status`.
 */
final class StatusController {

	/**
	 * `GET /status`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		return Payload::respond( ( new SiteStatus() )->status( $caller->actor() ) );
	}
}
