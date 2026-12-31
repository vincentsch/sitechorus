<?php
/**
 * Translation source routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\UnSparService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Listing, configuring and testing translation sources.
 */
final class SourcesController {

	/**
	 * `GET /sources`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		return Payload::respond( array( 'items' => ( new SourceService() )->list( $caller->actor() ) ) );
	}

	/**
	 * `GET /sources/{id}`: one source as `GET /sources` lists it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( ( new SourceService() )->get( $caller->actor(), Payload::string( $request, 'id' ) ) );
	}

	/**
	 * `PATCH /sources/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( ( new SourceService() )->update( $caller->actor(), Payload::string( $request, 'id' ), Payload::body( $request ), $dry_run ) );
	}

	/**
	 * `POST /sources/{id}/test`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function test( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( ( new SourceService() )->test( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `POST /sources/unspar/connect`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Unused: the route takes no dry run.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function connect_unspar( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		unset( $dry_run );

		return Payload::respond( ( new UnSparService() )->connect( $caller->actor(), Payload::body( $request )['return'] ?? null ) );
	}

	/**
	 * `GET /sources/unspar/balance`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function unspar_balance( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		$response = Payload::respond( ( new UnSparService() )->balance( $caller->actor() ) );
		$response->header( 'Cache-Control', 'no-store' );

		// Only the Translate dialog reads it, while it waits for a purchase in another tab.
		UnSparService::note_purchase_wait( $caller->actor()->user_id );

		return $response;
	}

	/**
	 * `DELETE /sources/unspar/connection`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function disconnect_unspar( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		unset( $request );

		return Payload::respond( ( new SourceService() )->disconnect_unspar( $caller->actor(), $dry_run ) );
	}
}
