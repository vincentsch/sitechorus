<?php
/**
 * Settings routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Settings\SettingsService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/settings`: read and change the settings document.
 */
final class SettingsController {

	/**
	 * Settings service.
	 *
	 * @var SettingsService
	 */
	private SettingsService $service;

	/**
	 * Create the controller.
	 *
	 * @param SettingsService|null $service Settings service.
	 */
	public function __construct( ?SettingsService $service = null ) {
		$this->service = $service ?? new SettingsService();
	}

	/**
	 * `GET /settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->service->get( $caller->actor() ) );
	}

	/**
	 * `PATCH /settings` with the fields to change.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$changes = Payload::body( $request );

		return Payload::respond( $this->service->update( $caller->actor(), $changes, $dry_run ) );
	}
}
