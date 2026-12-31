<?php
/**
 * Segments and sync routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Jobs\PostRuns;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\SegmentPages;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncReport;
use SiteChorus\Sync\TermParts;
use SiteChorus\Sync\TranslationActions;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The agent workflow: a post's parts page by page, applying translated
 * parts, the sync state, marking as up to date, settling decisions and
 * handling a pending update. Every route names the source a translation
 * tracks (`{id}`) and the target edition.
 */
final class SyncController {

	public const CURSOR = 'segments';

	/**
	 * `GET /content/{kind}/{id}/segments`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the cursor is not one of this batch's.
	 */
	public function segments( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$ref     = self::ref( $request );
		$id      = $ref->id;
		$edition = Payload::string( $request, 'edition' );
		// A term's cursor names the kind too, so it never passes for a post's with the same ID.
		$subject = $ref->is_post() ? $id : $ref->key();
		$only    = Payload::string( $request, 'only' );

		if ( '' === $edition ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Name the language to translate into with "edition".', 'sitechorus' ),
				array( 'params' => array( 'edition' => __( 'This parameter is required.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}
		$cursor = Payload::string( $request, 'cursor' );
		$after  = null;

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::CURSOR, array( 'b', 'f', 'n', 's', 'p', 'e', 'o' ) );

			if ( $position['p'] !== $subject || $position['e'] !== $edition || $position['o'] !== $only || ! is_int( $position['n'] ) || ! is_bool( $position['s'] ) || ! is_string( $position['b'] ) || ! is_string( $position['f'] ) ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$after = array(
				'batch'       => $position['b'],
				'fingerprint' => $position['f'],
				'index'       => $position['n'],
				'slug'        => $position['s'],
			);
		}

		$page  = $ref->is_post()
			? ( new SegmentPages() )->page( $caller->actor(), $id, $edition, '' === $only ? null : $only, Payload::limit( $request ), $after )
			: ( new TermParts() )->page( $caller->actor(), $id, $edition, '' === $only ? null : $only, Payload::limit( $request ), $after );
		$batch = $page['batch'];
		$next  = $page['next'];

		$batch['next_cursor'] = null === $next ? null : Cursor::encode(
			self::CURSOR,
			array(
				'b' => $next['batch'],
				'f' => $next['fingerprint'],
				'n' => $next['index'],
				's' => $next['slug'],
				'p' => $subject,
				'e' => $edition,
				'o' => $only,
			)
		);

		return Payload::respond( $batch );
	}

	/**
	 * `PUT /content/{kind}/{id}/translations/{edition}/segments`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the request is malformed or nothing could be applied.
	 */
	public function apply( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$ref     = self::ref( $request );
		$id      = $ref->id;
		$edition = self::url_param( $request, 'edition' );
		$body    = Payload::body( $request );

		self::check_apply_body( $body );

		$context = RestApi::context( $request );

		try {
			$report = $ref->is_post()
				? ( new TranslationActions() )->apply_segments( $caller->actor(), $id, $edition, $body, $dry_run )
				: ( new TermParts() )->apply_segments( $caller->actor(), $id, $edition, $body, $dry_run );
		} catch ( ServiceError $error ) {
			if ( 'sitechorus_segments_rejected' !== $error->error_code ) {
				throw $error;
			}

			$details = $error->details;

			foreach ( array( 'skipped', 'rejected' ) as $list ) {
				$details[ $list ] = NextStep::for_entries( is_array( $details[ $list ] ?? null ) ? $details[ $list ] : array(), $context );
			}

			$refusal = new ServiceError( $error->error_code, $error->getMessage(), $error->kind, $details );
			throw $refusal;
		}

		$report['skipped']  = NextStep::for_entries( $report['skipped'], $context );
		$report['rejected'] = NextStep::for_entries( $report['rejected'], $context );

		return Payload::respond( $report );
	}

	/**
	 * `GET /content/{kind}/{id}/sync`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function sync( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$id      = self::post_id( $request );
		$edition = Payload::string( $request, 'edition' );
		$reports = new SyncReport();

		return Payload::respond( '' === $edition ? $reports->for_all( $caller->actor(), $id ) : $reports->for_edition( $caller->actor(), $id, $edition ) );
	}

	/**
	 * `POST /content/{kind}/{id}/mark-up-to-date`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function mark_up_to_date( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		return Payload::respond( ( new TranslationActions() )->mark_up_to_date( $caller->actor(), self::post_id( $request ), (string) $body['edition'], $dry_run ) );
	}

	/**
	 * `POST /content/{kind}/{id}/conflicts`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function resolve( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		if ( Conflicts::TAKE === ( $body['resolution'] ?? null ) ) {
			return JobsController::started(
				( new PostRuns() )->take(
					$caller->actor(),
					self::post_id( $request ),
					(string) $body['edition'],
					(string) $body['key'],
					is_string( $body['source'] ?? null ) ? $body['source'] : null,
					is_string( $body['confirm_estimate'] ?? null ) ? $body['confirm_estimate'] : null,
					$dry_run,
					RunRequest::source_options( $body['source_options'] ?? null )
				)
			);
		}

		return Payload::respond(
			( new TranslationActions() )->resolve_conflict(
				$caller->actor(),
				self::post_id( $request ),
				(string) $body['edition'],
				(string) $body['key'],
				(string) $body['resolution'],
				is_string( $body['text'] ?? null ) ? $body['text'] : null,
				$dry_run
			)
		);
	}

	/**
	 * `POST /content/{kind}/{id}/sync`: apply or discard a pending update,
	 * or, without `pending`, update the translation now as a one-post run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$id      = self::post_id( $request );
		$body    = Payload::body( $request );
		$pending = is_string( $body['pending'] ?? null ) ? $body['pending'] : null;

		if ( null === $pending ) {
			return JobsController::started(
				( new PostRuns() )->update(
					$caller->actor(),
					$id,
					(string) $body['edition'],
					is_string( $body['source'] ?? null ) ? $body['source'] : null,
					is_string( $body['confirm_estimate'] ?? null ) ? $body['confirm_estimate'] : null,
					$dry_run
				)
			);
		}

		return Payload::respond( ( new TranslationActions() )->handle_pending( $caller->actor(), $id, (string) $body['edition'], $pending, $dry_run ) );
	}

	/**
	 * The scope `POST …/conflicts` needs: `take` may run a translation
	 * source, so it needs `translate`; `keep` and `text` need `write`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return Scope
	 */
	public static function resolve_scope( WP_REST_Request $request ): Scope {
		return 'take' === ( Payload::body( $request )['resolution'] ?? null ) ? Scope::Translate : Scope::Write;
	}

	/**
	 * The scope `POST …/sync` needs: handling a pending update needs
	 * `write`; updating with a translation source needs `translate`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return Scope
	 */
	public static function update_scope( WP_REST_Request $request ): Scope {
		return isset( Payload::body( $request )['pending'] ) ? Scope::Write : Scope::Translate;
	}

	/**
	 * Before a stored answer of applying parts is replayed: the caller must
	 * still be allowed to change the translation, or, when there is none,
	 * to create it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_apply( WP_REST_Request $request, Caller $caller ): void {
		$this->recheck( $request, $caller, self::url_param( $request, 'edition' ) );
	}

	/**
	 * Before a stored answer of a sync write is replayed: the caller must
	 * still be allowed to change the translation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_write( WP_REST_Request $request, Caller $caller ): void {
		$edition = Payload::body( $request )['edition'] ?? null;

		$this->recheck( $request, $caller, is_string( $edition ) ? $edition : '' );
	}

	/**
	 * Check the caller may still change the translation, or create it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param string          $edition Edition ID.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	private function recheck( WP_REST_Request $request, Caller $caller, string $edition ): void {
		$ref = self::ref( $request );

		if ( ! $ref->is_post() ) {
			$this->recheck_term( $ref, $caller, $edition );
			return;
		}

		$id     = $ref->id;
		$source = ( new ContentObjects() )->find( ObjectRef::post( $id ) );

		if ( null === $source || '' === $edition ) {
			return;
		}

		try {
			$member = ( new Sync() )->member_for_creation( $id, $edition );
		} catch ( ServiceError $error ) {
			// The translation moved on; there is nothing left to protect.
			unset( $error );
			return;
		}

		$policy = new Policy();

		// A version in the trash does not count: the parts create a translation in its place.
		if ( null === $member || TrashedVersions::in_trash( $member ) ) {
			$policy->require_copy( $caller->actor(), $id, $source->type, self::is_publish( Payload::body( $request )['status'] ?? null ) );
		} else {
			$policy->require_update_translation( $caller->actor(), $member->ref->id );
		}
	}

	/**
	 * Check the caller may still change a term's translation, or create it.
	 *
	 * @param ObjectRef $ref     Source term.
	 * @param Caller    $caller  Caller.
	 * @param string    $edition Edition ID.
	 * @throws ServiceError When the caller lost access.
	 */
	private function recheck_term( ObjectRef $ref, Caller $caller, string $edition ): void {
		$source = ( new ContentObjects() )->find( $ref );

		if ( null === $source || '' === $edition ) {
			return;
		}

		try {
			$member = ( new TermParts() )->member_for( $ref->id, $edition );
		} catch ( ServiceError $error ) {
			// The translation moved on; there is nothing left to protect.
			unset( $error );
			return;
		}

		$policy = new Policy();

		if ( null === $member ) {
			$policy->require_copy_term( $caller->actor(), $ref->id, $source->type );
		} else {
			$policy->require_update_translation( $caller->actor(), $member->ref->id, ObjectRef::TERM );
		}
	}

	/**
	 * Whether a requested status publishes.
	 *
	 * @param mixed $status Requested status.
	 * @return bool
	 */
	private static function is_publish( mixed $status ): bool {
		return 'publish' === $status;
	}

	/**
	 * Check the body of `PUT …/segments`: at most 200 parts, then the
	 * request itself. Every problem is listed in `details.errors`, and
	 * nothing is checked part by part then.
	 *
	 * @param array<string,mixed> $body Body.
	 * @throws ServiceError `sitechorus_too_many_segments` or `sitechorus_invalid_parameter`.
	 */
	private static function check_apply_body( array $body ): void {
		$segments = $body['segments'] ?? null;

		if ( is_array( $segments ) && array_is_list( $segments ) && count( $segments ) > SegmentPages::LIMIT_MAX ) {
			$refusal = ServiceError::invalid(
				'sitechorus_too_many_segments',
				/* translators: 1: Most parts per request, 2: Parts sent. */
				sprintf( __( 'Send at most %1$d parts in one request; this one has %2$d. Send the rest in another request with the same batch_id.', 'sitechorus' ), SegmentPages::LIMIT_MAX, count( $segments ) ),
				array(
					'limit' => SegmentPages::LIMIT_MAX,
					'sent'  => count( $segments ),
				)
			);
			throw $refusal;
		}

		TranslationActions::check_request( $body );
	}

	/**
	 * A parameter of the address, which a body field of the same name never replaces.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return string
	 */
	private static function url_param( WP_REST_Request $request, string $name ): string {
		$value = $request->get_url_params()[ $name ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The object a request names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return ObjectRef
	 */
	private static function ref( WP_REST_Request $request ): ObjectRef {
		return new ObjectRef( self::url_param( $request, 'kind' ), (int) self::url_param( $request, 'id' ) );
	}

	/**
	 * The post a request names, for the routes that need tracking. Terms are
	 * translated once and then edited directly, so they have no sync state,
	 * decisions or updates.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return int
	 * @throws ServiceError `sitechorus_segments_unsupported` for a term.
	 */
	private static function post_id( WP_REST_Request $request ): int {
		$ref = self::ref( $request );

		if ( ! $ref->is_post() ) {
			$refusal = ServiceError::refused(
				'sitechorus_segments_unsupported',
				__( 'Terms are translated once and then edited directly, so they have no sync state, decisions or updates.', 'sitechorus' ),
				$ref->to_array()
			);
			throw $refusal;
		}

		return $ref->id;
	}
}
