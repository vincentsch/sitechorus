<?php
/**
 * Content routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TermCopier;
use SiteChorus\Jobs\PostRuns;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/content`: posts and terms with their translation state, and new
 * translations made by copying a post or a term.
 */
final class ContentController {

	public const CURSOR = 'content';

	public const METHOD_COPY      = 'copy';
	public const METHOD_TRANSLATE = 'translate';

	/**
	 * Filters `GET /content` passes to the catalogue.
	 */
	public const FILTERS = array( 'kind', 'post_type', 'taxonomy', 'edition', 'status', 'conflicts', 'author', 'include', 'search', 'source_edition' );

	/**
	 * Content reader.
	 *
	 * @var ContentCatalog
	 */
	private ContentCatalog $catalog;

	/**
	 * Copy service.
	 *
	 * @var PostCopier
	 */
	private PostCopier $copier;

	/**
	 * Create the controller.
	 *
	 * @param ContentCatalog|null $catalog Content reader.
	 * @param PostCopier|null     $copier  Copy service.
	 */
	public function __construct( ?ContentCatalog $catalog = null, ?PostCopier $copier = null ) {
		$this->catalog = $catalog ?? new ContentCatalog();
		$this->copier  = $copier ?? new PostCopier();
	}

	/**
	 * `GET /content`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the cursor is not one of this list's.
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$filters = array();

		foreach ( self::FILTERS as $name ) {
			$filters[ $name ] = Payload::string( $request, $name );
		}

		$modified_after = Payload::string( $request, 'modified_after' );
		if ( '' !== $modified_after ) {
			// Keep the offset the caller gave; a time without one is UTC.
			$filters['modified_after'] = gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $modified_after ) );
		}

		$after  = null;
		$cursor = Payload::string( $request, 'cursor' );
		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::CURSOR, array( 'kind', 'id' ) );

			if ( ! in_array( $position['kind'], ObjectRef::KINDS, true ) || ! is_int( $position['id'] ) ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$after = array(
				'kind' => (string) $position['kind'],
				'id'   => (int) $position['id'],
			);
		}

		$page = $this->catalog->list( $caller->actor(), $filters, Payload::limit( $request ), $after );

		return Payload::page( $page['items'], null === $page['next'] ? null : Cursor::encode( self::CURSOR, $page['next'] ) );
	}

	/**
	 * `GET /content/{kind}/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->catalog->get( $caller->actor(), self::ref( $request ) ) );
	}

	/**
	 * `PATCH /content/{kind}/{id}` with `{ edition }`: change the language of
	 * an object that is not linked to translations.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		return Payload::respond( ( new EditionAssignments() )->change_unlinked( $caller->actor(), self::ref( $request ), (string) $body['edition'], $dry_run ) );
	}

	/**
	 * Before a stored language change is replayed: the caller must still be
	 * allowed to edit the object, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_update( WP_REST_Request $request, Caller $caller ): void {
		$ref = self::ref( $request );

		if ( null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_assign( $caller->actor(), $ref );
		}
	}

	/**
	 * `POST /content/{kind}/{id}/leave-untranslated` with `{ edition, left }`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function leave_untranslated( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		return Payload::respond( ( new LeftUntranslated() )->set( $caller->actor(), self::ref( $request ), (string) $body['edition'], true === $body['left'], $dry_run ) );
	}

	/**
	 * Before a stored change is replayed: the caller must still be allowed
	 * to edit the original, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_leave_untranslated( WP_REST_Request $request, Caller $caller ): void {
		$ref = self::ref( $request );

		if ( null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_leave_untranslated( $caller->actor(), $ref );
		}
	}

	/**
	 * `POST /content/post/{id}/market-page`: show an original as a market
	 * page in a market language again, or leave it out there.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the change is not allowed.
	 */
	public function market_page( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		return Payload::respond( ( new MarketPages() )->set_shown( $caller->actor(), new ObjectRef( ObjectRef::POST, (int) $request->get_param( 'id' ) ), (string) $body['edition'], true === $body['shown'], $dry_run ) );
	}

	/**
	 * Before a stored market-page change is replayed: the caller must still
	 * be allowed to edit the original, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_market_page( WP_REST_Request $request, Caller $caller ): void {
		$ref = new ObjectRef( ObjectRef::POST, (int) $request->get_param( 'id' ) );

		if ( null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_leave_untranslated( $caller->actor(), $ref );
		}
	}

	/**
	 * `POST /content/{kind}/{id}/role`: make a version an adapted version or
	 * a translation again, or keep a post only in its own language.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the change is not allowed.
	 */
	public function change_role( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$role = Payload::body( $request )['role'] ?? null;

		return Payload::respond( ( new PostRoles() )->set( $caller->actor(), self::ref( $request ), is_string( $role ) ? $role : null, $dry_run ) );
	}

	/**
	 * Before a stored change of role is replayed: the caller must still be
	 * allowed to edit the post, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_change_role( WP_REST_Request $request, Caller $caller ): void {
		$ref = self::ref( $request );

		if ( $ref->is_post() && null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_change_role( $caller->actor(), $ref );
		}
	}

	/**
	 * `PUT /content/{kind}/{id}/equivalents`: name the posts of other
	 * languages that stand for a post without being a version of it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the change is not allowed.
	 */
	public function set_equivalents( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$changes = array_map( static fn ( mixed $id ): ?int => is_numeric( $id ) ? (int) $id : null, Payload::body( $request ) );
		$report  = ( new Equivalents() )->set( $caller->actor(), self::ref( $request ), $changes, $dry_run );

		$report['equivalents'] = (object) $report['equivalents'];

		return Payload::respond( $report );
	}

	/**
	 * Before a stored change of equivalents is replayed: the caller must
	 * still be allowed to edit the post, if it still exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_set_equivalents( WP_REST_Request $request, Caller $caller ): void {
		$ref = self::ref( $request );

		if ( $ref->is_post() && null !== ( new ContentObjects() )->find( $ref ) ) {
			( new Policy() )->require_set_equivalents( $caller->actor(), $ref );
		}
	}

	/**
	 * `POST /content/{kind}/{id}/translations`: copy a post into an edition,
	 * as a translation or as an adapted version, or translate it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the copy is not possible.
	 */
	public function copy( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$ref     = self::ref( $request );
		$body    = Payload::body( $request );
		$method  = is_string( $body['method'] ?? null ) ? $body['method'] : self::METHOD_COPY;
		$adapted = GroupMeta::ROLE_ADAPTATION === ( $body['role'] ?? null );

		if ( $adapted && ! $ref->is_post() ) {
			$refusal = ServiceError::refused( 'sitechorus_posts_only', __( 'Only pages and posts have adapted versions. Categories, tags and other terms have none.', 'sitechorus' ), $ref->to_array() );
			throw $refusal;
		}

		if ( $adapted && self::METHOD_TRANSLATE === $method ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'An adapted version starts as a copy of the original. Translate it afterwards, or make a translation and change its role.', 'sitechorus' ),
				array( 'params' => array( 'role' => __( 'Not with "method": "translate".', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		if ( ! $ref->is_post() ) {
			return $this->copy_term( $ref, $body, $method, $caller, $dry_run );
		}

		if ( self::METHOD_TRANSLATE === $method ) {
			return JobsController::started(
				( new PostRuns() )->translate(
					$caller->actor(),
					$ref->id,
					(string) $body['edition'],
					self::source( $body ),
					is_string( $body['status'] ?? null ) ? $body['status'] : null,
					is_string( $body['confirm_estimate'] ?? null ) ? $body['confirm_estimate'] : null,
					$dry_run
				)
			);
		}//end if

		$report = $this->copier->copy(
			$caller->actor(),
			$ref->id,
			(string) $body['edition'],
			is_string( $body['status'] ?? null ) ? $body['status'] : 'draft',
			$dry_run,
			role: $adapted ? GroupMeta::ROLE_ADAPTATION : GroupMeta::ROLE_TRANSLATION
		);

		$post = null === $report['post_id'] ? null : $this->catalog->get( $caller->actor(), ObjectRef::post( $report['post_id'] ) );

		if ( $dry_run && ! $adapted && isset( $report['summary'] ) ) {
			// What the copy adds to say, after the sentences every dry run of a copy has.
			$report['summary'] = array_merge( DryRunSummary::of( $report ), $report['summary'] );
		}

		if ( ! $dry_run && ! $adapted ) {
			// A copy is a translation by hand: the Translate dialog offers By hand first next time.
			RunChoices::remember( $caller->actor()->user_id, ManualSource::ID, array( (string) $body['edition'] ), null );
		}

		return Payload::respond(
			array_merge(
				array(
					'action'  => $report['action'],
					'dry_run' => $report['dry_run'],
					'changed' => true,
				),
				$report,
				array( 'post' => $post )
			),
			$dry_run ? 200 : 201
		);
	}

	/**
	 * Copy a term into an edition, or translate it with a source as a
	 * one-term run (`method: "translate"`).
	 *
	 * @param ObjectRef           $ref     Source term.
	 * @param array<string,mixed> $body    Request body.
	 * @param string              $method  `copy` or `translate`.
	 * @param Caller              $caller  Caller.
	 * @param bool                $dry_run Only report.
	 * @return WP_REST_Response
	 * @throws ServiceError When the copy is not possible.
	 */
	private function copy_term( ObjectRef $ref, array $body, string $method, Caller $caller, bool $dry_run ): WP_REST_Response {
		if ( self::METHOD_TRANSLATE === $method ) {
			return JobsController::started(
				( new PostRuns() )->translate_term(
					$caller->actor(),
					$ref->id,
					(string) $body['edition'],
					self::source( $body ),
					is_string( $body['confirm_estimate'] ?? null ) ? $body['confirm_estimate'] : null,
					$dry_run
				)
			);
		}

		$report = ( new TermCopier() )->copy( $caller->actor(), $ref->id, (string) $body['edition'], $dry_run );
		$term   = null === $report['term_id'] ? null : $this->catalog->get( $caller->actor(), ObjectRef::term( $report['term_id'] ) );

		// The copy settles the posts waiting for the term too; its answer keeps its shape.
		unset( $report['waiting_posts'] );

		if ( ! $dry_run ) {
			RunChoices::remember( $caller->actor()->user_id, ManualSource::ID, array( (string) $body['edition'] ), null );
		}

		return Payload::respond(
			array_merge(
				array(
					'action'  => $report['action'],
					'dry_run' => $report['dry_run'],
					'changed' => true,
				),
				$report,
				array(
					'term'      => $term,
					// Terms have no drafts, so a term's copy leaves nothing to publish.
					'next_step' => null,
				)
			),
			$dry_run ? 200 : 201
		);
	}

	/**
	 * The translation source `method: "translate"` needs.
	 *
	 * @param array<string,mixed> $body Request body.
	 * @return string
	 * @throws ServiceError When it is missing.
	 */
	private static function source( array $body ): string {
		$source = $body['source'] ?? null;

		if ( ! is_string( $source ) || '' === $source ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Name the translation source with "source", for example "wordpress-ai".', 'sitechorus' ),
				array( 'params' => array( 'source' => __( 'This parameter is required with "method": "translate".', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		return $source;
	}

	/**
	 * The object a request names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return ObjectRef
	 */
	private static function ref( WP_REST_Request $request ): ObjectRef {
		return new ObjectRef( Payload::string( $request, 'kind' ), (int) $request->get_param( 'id' ) );
	}

	/**
	 * The scope `POST …/translations` needs: copying needs `write`;
	 * translating with a source needs `translate`, because it may spend
	 * money.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return Scope
	 */
	public static function translation_scope( WP_REST_Request $request ): Scope {
		return self::METHOD_TRANSLATE === ( Payload::body( $request )['method'] ?? null ) ? Scope::Translate : Scope::Write;
	}

	/**
	 * Before a stored copy response is replayed: the caller must still be
	 * allowed to copy the source, as a fresh request would check. A source
	 * that no longer exists has nothing left to protect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_copy( WP_REST_Request $request, Caller $caller ): void {
		$ref    = self::ref( $request );
		$source = ( new ContentObjects() )->find( $ref );

		if ( null === $source ) {
			return;
		}

		if ( ! $ref->is_post() ) {
			( new Policy() )->require_copy_term( $caller->actor(), $ref->id, $source->type );
			return;
		}

		$body   = Payload::body( $request );
		$status = $body['status'] ?? 'draft';

		( new Policy() )->require_copy( $caller->actor(), $ref->id, $source->type, 'publish' === $status );
	}
}
