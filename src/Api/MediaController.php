<?php
/**
 * Media routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ContentObject;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/media/{id}/texts`: the alt text, caption, title and description of a
 * media file in every language. `/media/{id}/versions`: the image each
 * language's pages show instead of an image.
 */
final class MediaController {

	/**
	 * Media texts service.
	 *
	 * @var MediaTextsService
	 */
	private MediaTextsService $texts;

	/**
	 * Image versions service.
	 *
	 * @var MediaVersionsService
	 */
	private MediaVersionsService $versions;

	/**
	 * Create the controller.
	 *
	 * @param MediaTextsService|null    $texts    Media texts service.
	 * @param MediaVersionsService|null $versions Image versions service.
	 */
	public function __construct( ?MediaTextsService $texts = null, ?MediaVersionsService $versions = null ) {
		$this->texts    = $texts ?? new MediaTextsService();
		$this->versions = $versions ?? new MediaVersionsService();
	}

	/**
	 * `GET /media/{id}/texts`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function texts( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( self::json( $this->texts->get( $caller->actor(), (int) $request->get_param( 'id' ) ) ) );
	}

	/**
	 * `PUT /media/{id}/texts/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$report = $this->texts->update(
			$caller->actor(),
			(int) $request->get_param( 'id' ),
			Payload::string( $request, 'edition' ),
			Payload::body( $request ),
			$dry_run
		);

		$report['media'] = is_array( $report['media'] ?? null ) ? self::json( $report['media'] ) : $report['media'];

		return Payload::respond( $report );
	}

	/**
	 * Before a stored answer is replayed: the caller must still be allowed
	 * to edit the file. A file that no longer exists has nothing to protect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_update( WP_REST_Request $request, Caller $caller ): void {
		$id = (int) $request->get_param( 'id' );

		if ( 'attachment' === get_post_type( $id ) ) {
			( new Policy() )->require_update_media_texts( $caller->actor(), $id );
		}
	}

	/**
	 * `GET /media/{id}/versions`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function versions( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->versions->get( $caller->actor(), (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * `PUT /media/{id}/versions/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function set_version( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body = Payload::body( $request );

		return Payload::respond(
			$this->versions->set(
				$caller->actor(),
				(int) $request->get_param( 'id' ),
				Payload::string( $request, 'edition' ),
				$body['image'] ?? null,
				$dry_run
			)
		);
	}

	/**
	 * `DELETE /media/{id}/versions/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function remove_version( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( $this->versions->remove( $caller->actor(), (int) $request->get_param( 'id' ), Payload::string( $request, 'edition' ), $dry_run ) );
	}

	/**
	 * Before a stored answer about a version is replayed: the caller must
	 * still be allowed to change the image, and still see the version it
	 * set. Files that no longer exist have nothing to protect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param mixed           $stored  The stored answer.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @throws ServiceError When the caller lost access.
	 */
	public function recheck_version( WP_REST_Request $request, Caller $caller, mixed $stored = null ): void {
		unset( $stored );

		$id = (int) $request->get_param( 'id' );

		if ( 'attachment' !== get_post_type( $id ) ) {
			return;
		}

		$policy = new Policy();
		$policy->require_update_media_texts( $caller->actor(), $id );

		$body    = Payload::body( $request );
		$version = is_numeric( $body['image'] ?? null ) ? get_post( (int) $body['image'] ) : null;

		if ( $version instanceof WP_Post && 'attachment' === $version->post_type && ! $policy->can_read( $caller->actor(), new ContentObject( ObjectRef::post( $version->ID ), $version->post_type, $version->post_title, (string) get_post_status( $version ), $version->post_date ) ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				__( 'You do not have permission to see the image you chose as the version.', 'sitechorus' ),
				array( 'objects' => array( ObjectRef::post( $version->ID )->to_array() ) )
			);
			throw $refusal;
		}
	}

	/**
	 * The texts as JSON: `editions` stays an object when there are none.
	 *
	 * @param array<string,mixed> $media Texts of a media file.
	 * @return array<string,mixed>
	 */
	private static function json( array $media ): array {
		$media['editions'] = (object) ( is_array( $media['editions'] ?? null ) ? $media['editions'] : array() );

		return $media;
	}
}
