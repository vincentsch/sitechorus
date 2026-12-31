<?php
/**
 * Edition routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/editions`: list, read, create, update, launch, hide, reorder and delete
 * editions through the editions service.
 */
final class EditionsController {

	public const CURSOR = 'editions';

	/**
	 * Editions service.
	 *
	 * @var EditionService
	 */
	private EditionService $service;

	/**
	 * Create the controller.
	 *
	 * @param EditionService|null $service Editions service.
	 */
	public function __construct( ?EditionService $service = null ) {
		$this->service = $service ?? new EditionService();
	}

	/**
	 * `GET /editions`, in display order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$data     = $this->service->list( $caller->actor() );
		$editions = array_map(
			static fn ( array $edition ): array => $edition + array( 'main' => $edition['id'] === $data['main_edition'] ),
			$data['editions']
		);

		usort( $editions, static fn ( array $a, array $b ): int => array( $a['order'], $a['id'] ) <=> array( $b['order'], $b['id'] ) );

		$cursor = Payload::string( $request, 'cursor' );
		if ( '' !== $cursor ) {
			$after    = Cursor::decode( $cursor, self::CURSOR, array( 'order', 'id' ) );
			$editions = array_values( array_filter( $editions, static fn ( array $edition ): bool => array( $edition['order'], $edition['id'] ) > array( $after['order'], $after['id'] ) ) );
		}

		$limit = Payload::limit( $request );
		$page  = array_slice( $editions, 0, $limit );
		$last  = end( $page );
		$next  = count( $editions ) > $limit && false !== $last
			? Cursor::encode(
				self::CURSOR,
				array(
					'order' => $last['order'],
					'id'    => $last['id'],
				)
			)
			: null;

		return Payload::page( $page, $next );
	}

	/**
	 * `GET /editions/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->service->get( $caller->actor(), Payload::string( $request, 'id' ) ) );
	}

	/**
	 * `POST /editions`. New editions start hidden.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function create( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$input = Payload::body( $request );

		return Payload::respond( $this->service->create( $caller->actor(), $input, $dry_run ), $dry_run ? 200 : 201 );
	}

	/**
	 * `PATCH /editions/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$changes = Payload::body( $request );

		return Payload::respond( $this->service->update( $caller->actor(), Payload::string( $request, 'id' ), $changes, $dry_run ) );
	}

	/**
	 * `POST /editions/{id}/launch`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function launch( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->service->launch( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `POST /editions/{id}/hide`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function hide( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->service->hide( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `PUT /editions/{id}/market`: set the market details of an edition.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function set_market( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->service->set_market( $caller->actor(), Payload::string( $request, 'id' ), Payload::body( $request ), $dry_run ) );
	}

	/**
	 * `DELETE /editions/{id}/market`: remove the market details of an
	 * edition.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function remove_market( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->service->remove_market( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `POST /editions/{id}/dismiss-offer`: "Not now" on the offer to
	 * translate the edition again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @return WP_REST_Response
	 */
	public function dismiss_offer( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( ( new TranslateAgainOffers() )->dismiss( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `POST /editions/reorder` with `{ "editions": [...] }`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function reorder( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );
		$ids  = is_array( $body['editions'] ?? null ) ? array_values( array_map( 'strval', $body['editions'] ) ) : array();

		return Payload::respond( $this->service->reorder( $caller->actor(), $ids, $dry_run ) );
	}

	/**
	 * `DELETE /editions/{id}?reassign_to=...` or `?delete_content=true`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function delete( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$reassign_to = Payload::string( $request, 'reassign_to' );
		$report      = $this->service->delete(
			$caller->actor(),
			Payload::string( $request, 'id' ),
			'' === $reassign_to ? null : $reassign_to,
			true === $request->get_param( 'delete_content' ),
			$dry_run
		);

		// The main edition is never deleted.
		$report['edition'] = (array) $report['edition'] + array( 'main' => false );

		return Payload::respond( $report );
	}

	/**
	 * Before a stored delete report is replayed: the caller must still be
	 * allowed to edit every object it moved and delete every post it sent to
	 * the trash, as a fresh delete would check. Deleted terms are gone.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param mixed           $stored  Stored response data.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_delete( WP_REST_Request $request, Caller $caller, mixed $stored ): void {
		$report = is_array( $stored ) ? $stored : array();

		( new Policy() )->require_delete_edition( $caller->actor(), self::existing( $report['moved'] ?? null ), self::existing( $report['trashed'] ?? null ) );
	}

	/**
	 * Objects of a report list that still exist.
	 *
	 * @param mixed $entries Report entries with `kind` and `id`.
	 * @return list<ObjectRef>
	 */
	private static function existing( mixed $entries ): array {
		$objects = new ContentObjects();
		$refs    = array();

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! is_array( $entry ) || ! in_array( $entry['kind'] ?? null, ObjectRef::KINDS, true ) ) {
				continue;
			}

			$ref = new ObjectRef( (string) $entry['kind'], (int) ( $entry['id'] ?? 0 ) );

			if ( null !== $objects->find( $ref ) ) {
				$refs[] = $ref;
			}
		}

		return $refs;
	}
}
