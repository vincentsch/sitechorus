<?php
/**
 * Import routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST /imports/polylang` previews (dry run, 200) or starts (202) an
 * import from Polylang; `GET /imports/{id}` follows it, as runs are followed
 * with `GET /jobs/{id}`.
 */
final class ImportsController {

	/**
	 * `POST /imports/polylang`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function polylang( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		$service  = new ImportService();
		$policies = self::content_policies( Payload::body( $request )['content_policies'] ?? array() );

		if ( $dry_run ) {
			$preview = $service->preview( $caller->actor(), $policies );

			return Payload::respond( $preview + array( 'summary' => $preview['report']['changes'] ) );
		}

		return Payload::respond( $service->start( $caller->actor(), true, $policies ), 202 );
	}

	/**
	 * The `content_policies` object of the body: language code => policy.
	 *
	 * @param mixed $value Body field.
	 * @return array<string,string>
	 * @throws ServiceError When it is not an object of language codes to strings.
	 */
	private static function content_policies( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			$refusal = self::invalid_policies();
			throw $refusal;
		}

		$policies = array();

		foreach ( $value as $code => $policy ) {
			if ( ! is_string( $code ) || ! is_string( $policy ) ) {
				$refusal = self::invalid_policies();
				throw $refusal;
			}

			$policies[ $code ] = $policy;
		}

		return $policies;
	}

	/**
	 * The refusal of a `content_policies` value that is not an object.
	 *
	 * @return ServiceError
	 */
	private static function invalid_policies(): ServiceError {
		return ServiceError::invalid(
			'sitechorus_invalid_content_policy',
			__( 'Send content_policies as an object of language codes, each with hide or fallback.', 'sitechorus' ),
			array( 'next_step' => array( 'text' => __( 'Send, for example, {"content_policies": {"de": "hide"}}.', 'sitechorus' ) ) )
		);
	}

	/**
	 * `GET /imports/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$response = Payload::respond( ( new ImportService() )->get( $caller->actor(), Payload::string( $request, 'id' ) ) );
		$response->header( 'Cache-Control', 'private, max-age=1' );

		return $response;
	}
}
