<?php
/**
 * Export route.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Export\Exporter;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /export`: the document of `Export\Exporter` as it is, the same one
 * "Download the export" and `wp sitechorus export` give.
 */
final class ExportController {

	/**
	 * `GET /export`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function export( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( ( new Exporter() )->export( $caller->actor() ) );
	}
}
