<?php
/**
 * Group routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/groups`: link existing posts or terms as translations of each other,
 * and unlink one again, through the translation group service.
 */
final class GroupsController {

	/**
	 * Group service.
	 *
	 * @var TranslationGroups
	 */
	private TranslationGroups $groups;

	/**
	 * Create the controller.
	 *
	 * @param TranslationGroups|null $groups Group service.
	 */
	public function __construct( ?TranslationGroups $groups = null ) {
		$this->groups = $groups ?? new TranslationGroups();
	}

	/**
	 * `POST /groups` with `{ "members": [{ "kind", "id", "edition"? }] }`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the members mix posts and terms.
	 */
	public function link( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body    = Payload::body( $request );
		$entries = is_array( $body['members'] ?? null ) ? array_values( $body['members'] ) : array();
		$kinds   = array_values( array_unique( array_map( static fn ( mixed $entry ): string => is_array( $entry ) ? (string) ( $entry['kind'] ?? '' ) : '', $entries ) ) );

		if ( count( $kinds ) > 1 ) {
			$refusal = ServiceError::refused(
				'sitechorus_group_type_mismatch',
				__( 'Only posts of the same post type, or terms of the same taxonomy, can be translations of each other.', 'sitechorus' ),
				array( 'kinds' => $kinds )
			);
			throw $refusal;
		}

		$members = array();
		foreach ( $entries as $entry ) {
			$members[] = array(
				'id'      => (int) ( $entry['id'] ?? 0 ),
				'edition' => isset( $entry['edition'] ) && is_string( $entry['edition'] ) ? $entry['edition'] : null,
			);
		}

		$result = $this->groups->link( $caller->actor(), $kinds[0] ?? ObjectRef::POST, $members, $dry_run );

		return Payload::respond( $result, ! $dry_run && $result['changed'] && $result['new_group'] ? 201 : 200 );
	}

	/**
	 * `DELETE /groups/{group}/members/{kind}/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function unlink( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$ref = new ObjectRef( Payload::string( $request, 'kind' ), (int) $request->get_param( 'id' ) );

		return Payload::respond( $this->groups->unlink( $caller->actor(), $ref, $dry_run, strtoupper( Payload::string( $request, 'group' ) ) ) );
	}

	/**
	 * Before a stored link response is replayed: the caller must still be
	 * allowed to edit every member that still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_link( WP_REST_Request $request, Caller $caller ): void {
		$body    = Payload::body( $request );
		$objects = new ContentObjects();
		$refs    = array();

		foreach ( is_array( $body['members'] ?? null ) ? $body['members'] : array() as $entry ) {
			$kind = is_array( $entry ) ? ( $entry['kind'] ?? null ) : null;

			if ( ! in_array( $kind, ObjectRef::KINDS, true ) ) {
				continue;
			}

			$ref = new ObjectRef( (string) $kind, (int) ( $entry['id'] ?? 0 ) );

			if ( null !== $objects->find( $ref ) ) {
				$refs[] = $ref;
			}
		}

		if ( array() !== $refs ) {
			( new Policy() )->require_link( $caller->actor(), $refs );
		}
	}

	/**
	 * Before a stored unlink response is replayed: the caller must still be
	 * allowed to edit the member, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_unlink( WP_REST_Request $request, Caller $caller ): void {
		$ref = new ObjectRef( Payload::string( $request, 'kind' ), (int) $request->get_param( 'id' ) );

		if ( null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_unlink( $caller->actor(), $ref );
		}
	}
}
