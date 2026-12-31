<?php
/**
 * Switcher routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Switcher\PlacementService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/switcher/placements`: where the language switcher is, and adding it to
 * the header or a menu in one step.
 */
final class SwitcherController {

	/**
	 * Placement service.
	 *
	 * @var PlacementService
	 */
	private PlacementService $placements;

	/**
	 * Create the controller.
	 *
	 * @param PlacementService|null $placements Placement service.
	 */
	public function __construct( ?PlacementService $placements = null ) {
		$this->placements = $placements ?? new PlacementService();
	}

	/**
	 * `GET /switcher/placements`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function placements( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		return Payload::respond( $this->placements->report( $caller->actor() ) );
	}

	/**
	 * `POST /switcher/placements`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function place( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );
		$menu = $body['menu_id'] ?? null;

		return Payload::respond(
			$this->placements->place(
				$caller->actor(),
				is_string( $body['placement'] ?? null ) ? $body['placement'] : '',
				is_int( $menu ) ? $menu : null,
				$dry_run
			)
		);
	}
}
