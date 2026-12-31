<?php
/**
 * Translation run routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Admin\Screens;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Sources\Registry;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Estimating, starting, listing and stopping translation runs. Item errors
 * carry their next step, filled with the item's post and edition, with a
 * link into wp-admin where a person can act on the failure.
 */
final class JobsController {

	public const CURSOR = 'jobs';

	/**
	 * `POST /jobs/estimate`. A dry run computes the estimate without storing it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only compute.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function estimate( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$service = new JobService();
		$run     = RunRequest::from_body( Payload::body( $request ) );

		if ( $dry_run ) {
			return Payload::respond( $service->preview( $caller->actor(), $run ) );
		}

		return Payload::respond( $service->estimate( $caller->actor(), $run ), 201 );
	}

	/**
	 * `POST /jobs`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only estimate.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function start( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return self::started( ( new JobService() )->start( $caller->actor(), RunRequest::from_body( Payload::body( $request ) ), $dry_run ) );
	}

	/**
	 * `GET /jobs`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the cursor is not one of this list's.
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$status = Payload::string( $request, 'status' );
		$cursor = Payload::string( $request, 'cursor' );
		$before = null;

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::CURSOR, array( 'job' ) );

			if ( ! is_string( $position['job'] ) ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$before = $position['job'];
		}

		$page = ( new JobService() )->list( $caller->actor(), '' === $status ? null : $status, Payload::limit( $request ), $before );

		return Payload::page( $page['items'], null === $page['next'] ? null : Cursor::encode( self::CURSOR, array( 'job' => $page['next'] ) ) );
	}

	/**
	 * `GET /jobs/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$job = ( new JobService() )->get( $caller->actor(), Payload::string( $request, 'id' ) );

		$job['items'] = self::items_with_next_steps( $job );

		$response = Payload::respond( $job );
		$response->header( 'Cache-Control', 'private, max-age=1' );

		return $response;
	}

	/**
	 * `POST /jobs/{id}/cancel`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function cancel( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( ( new JobService() )->cancel( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * `POST /jobs/{id}/dismiss`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Dry run.
	 * @return WP_REST_Response
	 */
	public function dismiss( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		return Payload::respond( ( new JobService() )->dismiss( $caller->actor(), Payload::string( $request, 'id' ), $dry_run ) );
	}

	/**
	 * The answer of a run start: 202 when a run was queued, 200 for a dry
	 * run or when there was nothing to do.
	 *
	 * @param array<string,mixed> $result Result of the service.
	 * @return WP_REST_Response
	 */
	public static function started( array $result ): WP_REST_Response {
		return Payload::respond( $result, isset( $result['job'] ) ? 202 : 200 );
	}

	/**
	 * The items of a run, each failure with its next step.
	 *
	 * @param array<string,mixed> $job Run as `JobService::get()` describes it.
	 * @return list<array<string,mixed>>
	 */
	public static function items_with_next_steps( array $job ): array {
		$source = is_string( $job['source'] ?? null ) ? $job['source'] : '';
		$items  = is_array( $job['items'] ?? null ) ? $job['items'] : array();

		return array_values( array_map( static fn ( mixed $item ): array => self::item_with_next_step( $item, $source ), $items ) );
	}

	/**
	 * An item with the next step of its error, filled with its object and
	 * edition, and linked to the source's settings or to side by side where
	 * that is where the failure is solved. The Jobs screens show the same
	 * next step.
	 *
	 * @param mixed  $item   Item.
	 * @param string $source The run's source ID.
	 * @return array<string,mixed>
	 */
	public static function item_with_next_step( mixed $item, string $source = '' ): array {
		$item   = is_array( $item ) ? $item : array();
		$object = is_array( $item['object'] ?? null ) ? $item['object'] : array();

		if ( is_array( $item['error'] ?? null ) && is_string( $item['error']['code'] ?? null ) ) {
			$kind        = is_string( $object['kind'] ?? null ) ? $object['kind'] : ObjectRef::POST;
			$id          = is_int( $object['id'] ?? null ) ? $object['id'] : ( is_int( $item['post'] ?? null ) ? $item['post'] : null );
			$edition     = is_string( $item['edition'] ?? null ) ? $item['edition'] : null;
			$translation = is_int( $item['translation'] ?? null ) ? $item['translation'] : 0;
			$details     = $item['error']['details'] ?? array();
			$details     = is_object( $details ) ? get_object_vars( $details ) : ( is_array( $details ) ? $details : array() );
			$version     = ObjectRef::POST === $kind && null !== $id && null !== $edition && $translation > 0 ? array(
				'kind'    => ObjectRef::POST,
				'id'      => $id,
				'edition' => $edition,
			) : null;

			$item['error']['next_step'] = NextStep::for_item(
				$item['error']['code'],
				$details,
				array(
					'site'         => home_url(),
					'kind'         => $kind,
					'id'           => $id,
					'edition'      => $edition,
					'source_name'  => '' === $source ? null : ( new Registry() )->find( $source )?->label(),
					'settings_url' => Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) ),
					'compare_url'  => null === $version ? null : Screens::url( Screens::COMPARE, $version ),
					'changes_url'  => null === $version ? null : Screens::url( Screens::CHANGES, $version ),
					// The post a translation made from another one is addressed through.
					'source'       => is_int( $details['source'] ?? null ) ? $details['source'] : null,
				)
			);
		}//end if

		return $item;
	}
}
