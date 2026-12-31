<?php
/**
 * Menu routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Menus\MenuVersionService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/menus`: classic menus, their versions per edition and the texts of
 * those versions.
 */
final class MenusController {

	/**
	 * Menu version service.
	 *
	 * @var MenuVersionService
	 */
	private MenuVersionService $menus;

	/**
	 * Create the controller.
	 *
	 * @param MenuVersionService|null $menus Menu version service.
	 */
	public function __construct( ?MenuVersionService $menus = null ) {
		$this->menus = $menus ?? new MenuVersionService();
	}

	/**
	 * `GET /menus`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function all( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		$menus = $this->menus->all( $caller->actor() )['menus'];

		return Payload::respond( array( 'menus' => array_map( array( self::class, 'json' ), $menus ) ) );
	}

	/**
	 * `POST /menus/{id}/translations`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function translate( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$body   = Payload::body( $request );
		$report = $this->menus->translate(
			$caller->actor(),
			(int) $request->get_param( 'id' ),
			is_string( $body['edition'] ?? null ) ? $body['edition'] : Payload::string( $request, 'edition' ),
			$dry_run
		);

		return Payload::respond( $report, $dry_run ? 200 : 201 );
	}

	/**
	 * `DELETE /menus/{id}/translations/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function unlink( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$report = $this->menus->unlink( $caller->actor(), (int) $request->get_param( 'id' ), Payload::string( $request, 'edition' ), $dry_run );

		foreach ( array( 'menu', 'version' ) as $field ) {
			$report[ $field ] = is_array( $report[ $field ] ?? null ) ? self::json( $report[ $field ] ) : $report[ $field ];
		}

		return Payload::respond( $report );
	}

	/**
	 * `PUT /menus/{id}/texts/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function texts( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$report = $this->menus->update_texts( $caller->actor(), (int) $request->get_param( 'id' ), Payload::string( $request, 'edition' ), Payload::body( $request ), $dry_run );

		$report['menu'] = is_array( $report['menu'] ?? null ) ? self::json( $report['menu'] ) : $report['menu'];

		return Payload::respond( $report );
	}

	/**
	 * A menu as JSON: `versions` stays an object when there are no other editions.
	 *
	 * @param array<string,mixed> $menu Menu.
	 * @return array<string,mixed>
	 */
	private static function json( array $menu ): array {
		if ( is_array( $menu['versions'] ?? null ) ) {
			$menu['versions'] = (object) $menu['versions'];
		}

		return $menu;
	}
}
