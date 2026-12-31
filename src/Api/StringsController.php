<?php
/**
 * String catalogue routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Strings\StringsService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/strings`: the texts of the active theme and plugins and of the site,
 * with their translations per edition, and the scan that collects them.
 */
final class StringsController {

	public const CURSOR = 'strings';

	/**
	 * Strings service.
	 *
	 * @var StringsService
	 */
	private StringsService $strings;

	/**
	 * Create the controller.
	 *
	 * @param StringsService|null $strings Strings service.
	 */
	public function __construct( ?StringsService $strings = null ) {
		$this->strings = $strings ?? new StringsService();
	}

	/**
	 * `GET /strings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$cursor = Payload::string( $request, 'cursor' );
		$after  = 0;

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::CURSOR, array( 'id' ) );

			if ( ! is_int( $position['id'] ) ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$after = $position['id'];
		}

		$limit = $request->get_param( 'limit' );
		$page  = $this->strings->list(
			$caller->actor(),
			array(
				'edition' => Payload::string( $request, 'edition' ),
				'status'  => '' === Payload::string( $request, 'status' ) ? 'all' : Payload::string( $request, 'status' ),
				'domain'  => Payload::string( $request, 'domain' ),
				'search'  => Payload::string( $request, 'search' ),
				'context' => Payload::string( $request, 'context' ),
				'shown'   => '' === Payload::string( $request, 'shown' ) ? 'all' : Payload::string( $request, 'shown' ),
			),
			is_numeric( $limit ) ? max( 1, min( 200, (int) $limit ) ) : StringsService::PAGE_SIZE,
			$after
		);

		return Payload::respond(
			array(
				'items'       => $page['items'],
				'next_cursor' => null === $page['next'] ? null : Cursor::encode( self::CURSOR, array( 'id' => $page['next'] ) ),
				'edition'     => $page['edition'],
				'counts'      => $page['counts'],
				'files'       => $this->strings->files(),
				'next_step'   => $page['next_step'],
			)
		);
	}

	/**
	 * `PUT /strings/{id}/translations/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->strings->set( $caller->actor(), (int) Payload::string( $request, 'id' ), Payload::string( $request, 'edition' ), Payload::body( $request ), $dry_run ) );
	}

	/**
	 * `POST /strings/scan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function scan( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		unset( $request );

		return Payload::respond( $this->strings->scan( $caller->actor(), $dry_run ), $dry_run ? 200 : 202 );
	}

	/**
	 * `GET /strings/scan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function scan_state( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		$response = Payload::respond( $this->strings->scan_state( $caller->actor() ) );
		$response->header( 'Cache-Control', 'private, max-age=1' );

		return $response;
	}
}
