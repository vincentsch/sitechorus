<?php
/**
 * Coverage route.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\Coverage;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /coverage`: how far each language is translated.
 */
final class CoverageController {

	/**
	 * `GET /coverage`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$by = Payload::string( $request, 'by' );
		$by = '' === $by ? Coverage::BY_EDITION : $by;

		$coverage = new Coverage();

		return Payload::respond(
			array(
				'by'      => $by,
				'items'   => $coverage->rows( $caller->actor(), $by ),
				'counted' => $coverage->counted(),
				'media'   => $coverage->media( $caller->actor() ),
			)
		);
	}
}
