<?php
/**
 * API errors.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Security\Actor;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Support\ServiceError;
use WP_Error;
use WP_REST_Response;

/**
 * Builds errors in WordPress's error shape with stable `sitechorus_*` codes:
 * `{ "code", "message", "data": { "status", "details" } }`. Errors that
 * WordPress itself raises for SiteChorus routes (invalid parameters, failed
 * logins, unknown routes) get a SiteChorus code too, and keep WordPress's
 * code in `details.wordpress_code`.
 */
final class Errors {

	/**
	 * An error.
	 *
	 * @param string              $code    Stable `sitechorus_*` code.
	 * @param string              $message Plain sentence.
	 * @param int                 $status  HTTP status.
	 * @param array<string,mixed> $details Extra data for programs.
	 * @return WP_Error
	 */
	public static function error( string $code, string $message, int $status, array $details = array() ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status'  => $status,
				'details' => (object) $details,
			)
		);
	}

	/**
	 * A service refusal as an error, without what names a post the caller
	 * may not see.
	 *
	 * @param ServiceError $error  Refusal.
	 * @param Actor        $reader Who asked.
	 * @return WP_Error
	 */
	public static function from_service( ServiceError $error, Actor $reader ): WP_Error {
		$error = ErrorForReader::of( $error, $reader );

		return self::error( $error->error_code, $error->getMessage(), $error->kind->http_status(), $error->details );
	}

	/**
	 * An error as a response.
	 *
	 * @param WP_Error $error Error.
	 * @return WP_REST_Response
	 */
	public static function response( WP_Error $error ): WP_REST_Response {
		return rest_convert_error_to_response( $error );
	}

	/**
	 * Whether an error code is already one of SiteChorus's.
	 *
	 * @param string $code Error code.
	 * @return bool
	 */
	public static function is_sitechorus_code( string $code ): bool {
		return str_starts_with( $code, 'sitechorus_' );
	}

	/**
	 * Give an error WordPress raised for a SiteChorus route a SiteChorus code.
	 *
	 * @param WP_Error $error Error from WordPress.
	 * @return WP_Error
	 */
	public static function from_wordpress( WP_Error $error ): WP_Error {
		$code = (string) $error->get_error_code();

		if ( self::is_sitechorus_code( $code ) ) {
			return $error;
		}

		$data   = $error->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$status = isset( $data['status'] ) && is_numeric( $data['status'] ) ? (int) $data['status'] : 500;

		if ( 'rest_invalid_param' === $code || 'rest_missing_callback_param' === $code ) {
			$params = self::parameter_problems( $data['params'] ?? array() );

			return self::error(
				'sitechorus_invalid_parameter',
				/* translators: %s: Parameter names, separated by commas. */
				sprintf( __( 'Some parameters are missing or not valid: %s.', 'sitechorus' ), implode( ', ', array_keys( $params ) ) ),
				400,
				array(
					'params'         => $params,
					'wordpress_code' => $code,
				)
			);
		}

		$mapped = match ( true ) {
			'rest_invalid_json' === $code => array( 'sitechorus_invalid_json', __( 'The request body is not valid JSON.', 'sitechorus' ), 400 ),
			'rest_cookie_invalid_nonce' === $code => array( 'sitechorus_invalid_nonce', __( 'The security check of your login expired. Reload the page and try again.', 'sitechorus' ), 403 ),
			'rest_no_route' === $code => array( 'sitechorus_route_not_found', __( 'There is no SiteChorus API route at this address with this method.', 'sitechorus' ), 404 ),
			401 === $status => array( 'sitechorus_authentication_failed', __( 'The login was not accepted. Check the user name and the application password.', 'sitechorus' ), 401 ),
			default => array( 'sitechorus_request_failed', $error->get_error_message(), $status ),
		};

		return self::error( $mapped[0], $mapped[1], $mapped[2], array( 'wordpress_code' => $code ) );
	}

	/**
	 * Parameter names with their problem, from WordPress's validation data.
	 *
	 * @param mixed $params `params` from WordPress: names (missing) or names to messages (invalid).
	 * @return array<string,string>
	 */
	private static function parameter_problems( mixed $params ): array {
		$problems = array();

		foreach ( is_array( $params ) ? $params : array() as $key => $value ) {
			if ( is_int( $key ) ) {
				$problems[ (string) $value ] = __( 'This parameter is required.', 'sitechorus' );
			} else {
				$problems[ (string) $key ] = is_string( $value ) ? $value : __( 'This value is not valid.', 'sitechorus' );
			}
		}

		return $problems;
	}
}
