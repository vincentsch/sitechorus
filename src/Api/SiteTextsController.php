<?php
/**
 * Site text routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Options\SiteTextsService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/site-texts`: the site title, the tagline and other registered texts in
 * every edition.
 */
final class SiteTextsController {

	/**
	 * Site texts service.
	 *
	 * @var SiteTextsService
	 */
	private SiteTextsService $texts;

	/**
	 * Create the controller.
	 *
	 * @param SiteTextsService|null $texts Site texts service.
	 */
	public function __construct( ?SiteTextsService $texts = null ) {
		$this->texts = $texts ?? new SiteTextsService();
	}

	/**
	 * `GET /site-texts`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		$texts          = $this->texts->get( $caller->actor() );
		$texts['texts'] = self::json( $texts['texts'] );

		return Payload::respond( $texts );
	}

	/**
	 * `PUT /site-texts/{edition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function update( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$report          = $this->texts->update( $caller->actor(), Payload::string( $request, 'edition' ), Payload::body( $request ), $dry_run );
		$report['texts'] = is_array( $report['texts'] ?? null ) ? self::json( $report['texts'] ) : $report['texts'];

		return Payload::respond( $report );
	}

	/**
	 * Texts as JSON: `editions` stays an object when there are no other editions.
	 *
	 * @param array<int,mixed> $texts Texts.
	 * @return list<mixed>
	 */
	private static function json( array $texts ): array {
		return array_values(
			array_map(
				static function ( mixed $text ): mixed {
					if ( is_array( $text ) && is_array( $text['editions'] ?? null ) ) {
						$text['editions'] = (object) $text['editions'];
					}

					return $text;
				},
				$texts
			)
		);
	}
}
